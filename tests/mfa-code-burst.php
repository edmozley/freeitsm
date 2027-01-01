<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * The second-factor step (api/myaccount/verify_login_otp.php, and the portal's):
 *
 *   1. A burst of wrong codes with "Lock after 3": exactly 3 are checked, whichever
 *      sessions they come from; the code step is locked after.
 *   2. A right code works once: the same code in a second session, inside its 30
 *      seconds, is refused (without the rule: a second sign-in).
 *   3. The same two for a portal user.
 *
 * Writes to the database: run it against the test install only.
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_TEST_URL=http://localhost/freeitsm-prtest \
 *   FREEITSM_SESS_DIR=C:/wamp64/tmp php tests/mfa-code-burst.php      (from the prtest folder)
 * Everything it makes is tagged zzmb and removed; the setting is put back.
 */

$root = dirname(__DIR__);
chdir($root);
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/tenancy.php';
require_once 'includes/totp.php';
require_once 'includes/encryption.php';
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db = (string)$conn->query('SELECT DATABASE()')->fetchColumn();
if ($db === '' || $db !== getenv('FREEITSM_TEST_DATABASE')) { echo "SKIPPED: set FREEITSM_TEST_DATABASE (this one is $db).\n"; exit(0); }
$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if ($base === '' || !in_array(parse_url($base, PHP_URL_HOST), ['localhost', '127.0.0.1'], true)) { echo "SKIPPED: set FREEITSM_TEST_URL.\n"; exit(0); }
$sessDir = rtrim((string)(getenv('FREEITSM_SESS_DIR') ?: ''), '/');
if ($sessDir === '') { echo "SKIPPED: set FREEITSM_SESS_DIR.\n"; exit(0); }

$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = '') { global $pass, $fail; if ($ok) { $pass++; echo "  [PASS] $what\n"; } else { $fail++; echo "  [FAIL] $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; } }
function burst(string $url, array $sessions, callable $code): array {
    $mh = curl_multi_init(); $hs = [];
    foreach ($sessions as $i => [$sid, $tok]) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode(['code' => $code($i)]),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', "X-CSRF-Token: $tok", "Cookie: PHPSESSID=$sid", 'User-Agent: FreeITSM-test/1.0 (mfa-code-burst)',
                                   'Origin: ' . parse_url($url, PHP_URL_SCHEME) . '://' . parse_url($url, PHP_URL_HOST)]]);
        curl_multi_add_handle($mh, $ch); $hs[] = $ch;
    }
    do { curl_multi_exec($mh, $running); curl_multi_select($mh, 0.2); } while ($running > 0);
    $out = array_map(fn($ch) => json_decode((string)curl_multi_getcontent($ch), true) ?: [], $hs);
    foreach ($hs as $ch) { curl_multi_remove_handle($mh, $ch); curl_close($ch); }
    curl_multi_close($mh);
    return $out;
}

$tag = 'zzmb' . bin2hex(random_bytes(3));
$s = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'max_failed_logins'"); $s->execute(); $was = $s->fetchColumn();
$files = []; $aid = 0; $uid = 0;
/** $n sessions waiting at the code step. */
$pending = function (int $n, string $vars) use ($sessDir, &$files): array {
    $out = [];
    for ($i = 0; $i < $n; $i++) {
        $sid = 'zzmb' . bin2hex(random_bytes(10)); $tok = bin2hex(random_bytes(16));
        file_put_contents("$sessDir/sess_$sid", $vars . CSRF_SESSION_KEY . '|s:' . strlen($tok) . ':"' . $tok . '";');
        $files[] = "$sessDir/sess_$sid"; $out[] = [$sid, $tok];
    }
    return $out;
};
// A wrong code that is certainly wrong: the right one plus one, last digit wrapped.
$wrong = fn(string $right) => substr($right, 0, 5) . (string)(((int)substr($right, 5)) + 1) % 10;

try {
    $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('max_failed_logins', '3') ON DUPLICATE KEY UPDATE setting_value = '3'")->execute();
    $secret = generateTotpSecret();

    foreach ([['Analyst', 'analysts', "$base/api/myaccount/verify_login_otp.php"], ['Portal user', 'users', "$base/api/self-service/verify_login_otp.php"]] as [$who, $table, $url]) {
        echo "\n$who\n" . str_repeat('=', 60) . "\n";
        if ($table === 'analysts') {
            $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_tenants, can_access_all_modules, totp_secret, totp_enabled) VALUES (?, 'x', 'ZZ MFA', ?, 1, 0, 1, 1, ?, 1)")
                 ->execute([$tag, "$tag@example.invalid", encryptValue($secret)]);
            $id = $aid = (int)$conn->lastInsertId();
            $vars = 'mfa_pending_analyst_id|i:' . $id . ';mfa_pending_username|s:' . strlen($tag) . ':"' . $tag . '";mfa_pending_name|s:6:"ZZ MFA";';
        } else {
            $conn->prepare("INSERT INTO users (email, display_name, password_hash, is_active, tenant_id, totp_secret, totp_enabled) VALUES (?, 'ZZ MFA', 'x', 1, ?, ?, 1)")
                 ->execute(["$tag.u@example.invalid", getDefaultTenantId($conn), encryptValue($secret)]);
            $id = $uid = (int)$conn->lastInsertId();
            $em = "$tag.u@example.invalid";
            $vars = 'mfa_pending_ss_user_id|i:' . $id . ';mfa_pending_ss_email|s:' . strlen($em) . ':"' . $em . '";mfa_pending_ss_name|s:6:"ZZ MFA";';
        }
        $right = getTotpCode($secret);
        $r = burst($url, $pending(12, $vars), fn($i) => $wrong($right));
        // Every code that is checked counts once on the account; refused ones are not counted.
        // (The answers cannot tell them apart: the third wrong code says "Too many" too.)
        $checked = (int)$conn->query("SELECT mfa_failed_count FROM $table WHERE id = $id")->fetchColumn();
        $ok = count(array_filter($r, fn($j) => !empty($j['success'])));
        check('12 wrong codes at once, each from its own session, with "Lock after 3": exactly 3 are checked (without the rule: nearly all)', $checked === 3 && $ok === 0, "checked $checked");
        $lock = $conn->query("SELECT mfa_locked_until > UTC_TIMESTAMP() FROM $table WHERE id = $id")->fetchColumn();
        check('...and the code step is locked', (int)$lock === 1);

        $conn->exec("UPDATE $table SET mfa_failed_count = 0, mfa_locked_until = NULL WHERE id = $id");
        $right = getTotpCode($secret);
        [$first] = burst($url, $pending(1, $vars), fn($i) => $right);
        check('the right code signs in', !empty($first['success']), json_encode($first));
        [$again] = burst($url, $pending(1, $vars), fn($i) => $right);
        check('the same code again, in another session, is refused (without the rule: a second sign-in)', empty($again['success']), json_encode($again));
    }
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if ($was === false) $conn->exec("DELETE FROM system_settings WHERE setting_key = 'max_failed_logins'");
    else $conn->prepare("UPDATE system_settings SET setting_value = ? WHERE setting_key = 'max_failed_logins'")->execute([$was]);
    foreach ($files as $f) @unlink($f);
    $conn->exec("DELETE FROM rate_guard WHERE scope = 'totp_used' AND (subject LIKE 'analysts:$aid:%' OR subject LIKE 'users:$uid:%')");
    if ($aid) {
        foreach (['analyst_sessions', 'analyst_login_tokens', 'trusted_devices'] as $t) $conn->prepare("DELETE FROM $t WHERE analyst_id = ?")->execute([$aid]);
        try { $conn->prepare("DELETE FROM login_attempts WHERE analyst_id = ?")->execute([$aid]); } catch (Throwable $e) {}
        $conn->prepare("DELETE FROM analysts WHERE id = ?")->execute([$aid]);
    }
    if ($uid) $conn->prepare("DELETE FROM users WHERE id = ?")->execute([$uid]);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
