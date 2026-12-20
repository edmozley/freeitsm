<?php
/* 🔴 NEVER OVER THE WEB - see tests/README.md. Run against a TEST install: writes one ZZ
   identity provider and the log rows it causes, all removed in a finally. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * GH #586: single sign-on sign-ins in Reporting -> Logs -> User logins.
 *
 * loginLogWrite() writes the same row as a password sign-in plus method, provider and
 * reason. Through the real callback (api/auth/oidc_callback.php) with a forged session
 * that started a ZZ provider's sign-in: a refused sign-in (state mismatch) and one
 * cancelled at the provider are each logged as failed, with the provider's name and the
 * reason the person was shown; the portal's are marked portal. A successful sign-in
 * needs a live IdP, so its two writes (analyst and portal) are checked in the source.
 *
 * Run:  FREEITSM_TEST_DATABASE=<test db> FREEITSM_TEST_URL=<test install> php tests/sso-login-log.php
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/login_log.php';

$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $what\n"; } else { $fail++; echo "  FAIL  $what" . ($detail !== '' ? " - $detail" : '') . "\n"; }
}
$conn = connectToDatabase();
echo "\nSingle sign-on in the User logins log (#586)\n" . str_repeat('=', 78) . "\n";
$start = (int)$conn->query("SELECT COALESCE(MAX(id), 0) FROM system_logs")->fetchColumn();
$newRows = fn() => array_map(fn($r) => ['analyst_id' => $r['analyst_id'], 'd' => json_decode($r['details'], true)],
    $conn->query("SELECT analyst_id, details FROM system_logs WHERE log_type = 'login' AND id > $start ORDER BY id")->fetchAll(PDO::FETCH_ASSOC));
$prov = null;
try {
    echo "\nThe row:\n";
    loginLogWrite($conn, null, 'zz-sso@example.invalid', false, ['method' => 'sso', 'provider' => 'ZZ Entra', 'reason' => 'ZZ no analyst account']);
    $r = $newRows()[0] ?? null;
    check('written as a login row with method, provider and reason', $r && $r['d']['method'] === 'sso' && $r['d']['provider'] === 'ZZ Entra' && $r['d']['reason'] === 'ZZ no analyst account' && $r['d']['success'] === false, json_encode($r));
    check('...with the address and browser, like a password sign-in', $r && isset($r['d']['ip_address'], $r['d']['user_agent']) && !isset($r['d']['portal']));
    $conn->exec("DELETE FROM system_logs WHERE log_type = 'login' AND id > $start");

    $base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
    if ($base === '') {
        echo "\n  SKIP  the callback - set FREEITSM_TEST_URL\n";
    } else {
        echo "\nThrough the callback:\n";
        $conn->prepare("INSERT INTO auth_providers (display_name, protocol, issuer_url, client_id, enabled) VALUES ('ZZ586 Entra', 'oidc', 'https://zz586.example.invalid', 'zz', 1)")->execute();
        $prov = (int)$conn->lastInsertId();
        $sessDir = rtrim((string)(getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp'), '/');
        $call = function (string $query, string $portal) use ($base, $sessDir, $prov) {
            $sid = 'zzsso' . bin2hex(random_bytes(6));
            file_put_contents("$sessDir/sess_$sid", 'oidc_state|s:5:"right";oidc_nonce|s:1:"n";oidc_code_verifier|s:1:"v";oidc_provider_id|i:' . $prov . ';oidc_portal|s:' . strlen($portal) . ':"' . $portal . '";');
            $ch = curl_init("$base/api/auth/oidc_callback.php?$query");
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 30, CURLOPT_HEADER => true]);
            $out = (string)curl_exec($ch);
            @unlink("$sessDir/sess_$sid");
            return $out;
        };
        $resp = $call('code=x&state=wrong', 'analyst');
        $rows = $newRows();
        $r = end($rows) ?: null;
        check('a refused sign-in is still sent back to the login page', stripos($resp, 'Location:') !== false && stripos($resp, 'login.php') !== false);
        check('...and logged as failed, with the provider and the reason shown', $r && $r['d']['method'] === 'sso' && $r['d']['success'] === false && $r['d']['provider'] === 'ZZ586 Entra' && stripos((string)$r['d']['reason'], 'state mismatch') !== false, json_encode($r));
        check('...on the service desk (not marked portal)', $r && empty($r['d']['portal']));

        $call('error=access_denied&error_description=ZZ+cancelled', 'self-service');
        $rows = $newRows();
        $r = end($rows) ?: null;
        check('cancelled at the provider: logged, with the provider\'s words', $r && $r['d']['success'] === false && stripos((string)$r['d']['reason'], 'ZZ cancelled') !== false, json_encode($r));
        check('...marked portal when it was the portal\'s sign-in', $r && !empty($r['d']['portal']) && $r['analyst_id'] === null);
    }

    echo "\nSuccess (needs a live IdP - checked in the source):\n";
    $src = (string)file_get_contents('api/auth/oidc_callback.php');
    check('every refusal goes through ssoBail(), which logs it first', preg_match('/function ssoBail\(string \$msg\): void \{\s*ssoLogAttempt\(false, \$msg\);/', $src) === 1);
    check('an analyst signing in is logged, with their account', strpos($src, "ssoLogAttempt(true, '', false);") !== false && strpos($src, "\$ssoLog['analyst_id'] = (int)\$analystId;") !== false);
    check('a portal user signing in is logged, marked portal', strpos($src, "ssoLogAttempt(true, '', true);") !== false);
    $page = (string)file_get_contents('reporting/logs/includes/log_page.php');
    check('the User logins log shows single sign-on, its provider and the reason', strpos($page, "reporting.logs.sso_tag_provider") !== false && strpos($page, 'log-reason') !== false);
} finally {
    $conn->exec("DELETE FROM system_logs WHERE log_type = 'login' AND id > $start AND (details LIKE '%ZZ%' OR details LIKE '%zz-sso%' OR details LIKE '%state mismatch%')");
    if ($prov) $conn->prepare("DELETE FROM auth_providers WHERE id = ?")->execute([$prov]);
}
echo "\n" . str_repeat('-', 78) . "\n$pass passed, $fail failed\n\n";
exit($fail ? 1 : 0);
