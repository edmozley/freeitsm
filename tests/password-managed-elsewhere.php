<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * "Change password" for an account whose password is managed elsewhere (SSO or a directory).
 *
 * Every account signs in ONE way (its auth_provider_id). For an account on a provider the
 * FreeITSM password is never used, so My Account greys Change password out and says where
 * to change it, and both change-password endpoints refuse.
 *
 *   - passwordManagedElsewhere(): local -> null, OIDC -> 'sso', LDAP -> 'directory', a
 *     portal contact linked to CardDAV -> null (still signs in with a FreeITSM password)
 *   - the analyst endpoint refuses an SSO account with the My Account words; a LOCAL analyst
 *     still reaches the password check (control: "Current password is incorrect"); an SSO
 *     account flagged must_change_password is let through (the forced-change gate posts here)
 *   - the portal endpoint refuses an SSO user and lets a CardDAV-linked contact through
 *   - the screens: the analyst menu and the portal My Account show the message and a
 *     disabled form for an SSO account, and neither for a local one (control)
 *
 * ZZ fixtures (three disabled providers, analysts, portal users), all removed afterwards.
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_TEST_URL=http://localhost/freeitsm-prtest \
 *     php tests/password-managed-elsewhere.php
 *
 * @wiki Single-Sign-On
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/password_managed_elsewhere.php';

$pass = 0; $fail = 0;
/** Prints one PASS or FAIL line and counts it. */
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- " . substr($detail, 0, 300) : '') . "\n"; }
}

echo "\nPassword managed elsewhere\n" . str_repeat('=', 70) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at - this test writes ZZ rows.\n");
}
$url = isset($argv[1]) ? rtrim($argv[1], '/') : rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
$sessDir = rtrim(getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp', '/');

$tag = 'zz' . bin2hex(random_bytes(3));
$made = ['auth_providers' => [], 'analysts' => [], 'users' => []];
$sessions = [];
try {
    // Disabled providers: they never appear on a sign-in page while the test runs.
    $prov = function (string $protocol) use ($conn, $tag, &$made): int {
        $conn->prepare("INSERT INTO auth_providers (display_name, protocol, issuer_url, client_id, enabled) VALUES (?, ?, 'https://zz.invalid', 'zz', 0)")
             ->execute(["ZZ $protocol $tag", $protocol]);
        return $made['auth_providers'][] = (int)$conn->lastInsertId();
    };
    $oidc = $prov('oidc'); $ldap = $prov('ldap'); $carddav = $prov('carddav');
    $hash = password_hash('ZZ-known-pass-1!', PASSWORD_DEFAULT);
    $analyst = function (string $n, ?int $provider, int $mustChange = 0) use ($conn, $tag, $hash, &$made): int {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, auth_provider_id, must_change_password) VALUES (?, ?, ?, ?, 1, ?, ?)")
             ->execute(["$n.$tag", $hash, "ZZ $n", "$n.$tag@example.invalid", $provider, $mustChange]);
        return $made['analysts'][] = (int)$conn->lastInsertId();
    };
    $user = function (string $n, ?int $provider) use ($conn, $tag, $hash, &$made): int {
        $conn->prepare("INSERT INTO users (email, username, display_name, password_hash, is_active, auth_provider_id) VALUES (?, ?, ?, ?, 1, ?)")
             ->execute(["$n.$tag@example.invalid", "$n.$tag", "ZZ $n", $hash, $provider]);
        return $made['users'][] = (int)$conn->lastInsertId();
    };
    $aLocal = $analyst('local', null); $aSso = $analyst('sso', $oidc); $aLdap = $analyst('ldap', $ldap);
    $aFlagged = $analyst('flagged', $oidc, 1);
    $uLocal = $user('ulocal', null); $uSso = $user('usso', $oidc); $uCard = $user('ucard', $carddav);

    echo "\nThe rule\n";
    ok('a local analyst: null (change it here)', passwordManagedElsewhere($conn, 'analyst', $aLocal) === null);
    ok('an analyst on OIDC: sso', passwordManagedElsewhere($conn, 'analyst', $aSso) === 'sso');
    ok('an analyst on LDAP: directory', passwordManagedElsewhere($conn, 'analyst', $aLdap) === 'directory');
    ok('a portal user on OIDC: sso; a local one: null', passwordManagedElsewhere($conn, 'user', $uSso) === 'sso' && passwordManagedElsewhere($conn, 'user', $uLocal) === null);
    ok('a CardDAV-linked contact still uses a FreeITSM password: null', passwordManagedElsewhere($conn, 'user', $uCard) === null);
    ok('a nonsense kind or id: null', passwordManagedElsewhere($conn, 'nobody', $aSso) === null && passwordManagedElsewhere($conn, 'analyst', 0) === null);

    if ($url === '') {
        echo "  SKIP  the endpoint and screen checks (set FREEITSM_TEST_URL)\n";
    } else {
        /** A request as one person: 'analyst' or 'user', with a forged session of its own. */
        $as = function (string $kind, int $id, string $path, ?array $post = null) use ($url, $sessDir, &$sessions): string {
            $key = "$kind:$id";
            if (!isset($sessions[$key])) {
                $sid = 'zzpme' . bin2hex(random_bytes(6)); $csrf = bin2hex(random_bytes(32));
                file_put_contents("$sessDir/sess_$sid", ($kind === 'analyst'
                    ? 'analyst_id|i:' . $id . ';analyst_name|s:2:"zz";'
                    : 'ss_user_id|i:' . $id . ';ss_user_name|s:2:"zz";') . 'csrf_token|s:64:"' . $csrf . '";');
                $sessions[$key] = [$sid, $csrf];
            }
            [$sid, $csrf] = $sessions[$key];
            $ch = curl_init("$url/$path");
            $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 30];
            if ($post !== null) $o += [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($post),
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf, 'Origin: ' . preg_replace('#^(https?://[^/]+).*$#', '$1', $url)]];
            curl_setopt_array($ch, $o);
            $body = (string)curl_exec($ch);
            curl_close($ch);
            return $body;
        };
        $wrong = ['current_password' => 'not-it', 'new_password' => 'ZZ-new-pass-22!', 'confirm_password' => 'ZZ-new-pass-22!'];

        echo "\nThe analyst endpoint\n";
        $r = json_decode($as('analyst', $aSso, 'api/myaccount/change_password.php', $wrong), true) ?: [];
        ok('an SSO analyst is refused, with the My Account words', ($r['success'] ?? null) === false && ($r['managed_elsewhere'] ?? '') === 'sso'
            && str_contains((string)($r['error'] ?? ''), 'single sign-on'), json_encode($r));
        $r = json_decode($as('analyst', $aLdap, 'api/myaccount/change_password.php', $wrong), true) ?: [];
        ok('an LDAP analyst is refused as directory', ($r['managed_elsewhere'] ?? '') === 'directory', json_encode($r));
        $r = json_decode($as('analyst', $aLocal, 'api/myaccount/change_password.php', $wrong), true) ?: [];
        ok('a local analyst still reaches the password check (control)', !isset($r['managed_elsewhere']) && ($r['error'] ?? '') === 'Current password is incorrect', json_encode($r));
        $r = json_decode($as('analyst', $aFlagged, 'api/myaccount/change_password.php', $wrong), true) ?: [];
        ok('an SSO account flagged must_change_password is let through (the forced-change gate)', !isset($r['managed_elsewhere']) && ($r['error'] ?? '') === 'Current password is incorrect', json_encode($r));
        $stored = $conn->query("SELECT password_hash FROM analysts WHERE id = $aSso")->fetchColumn();
        ok('the SSO analyst\'s stored hash did not change', $stored === $hash);

        echo "\nThe portal endpoint\n";
        $r = json_decode($as('user', $uSso, 'api/self-service/change_password.php', $wrong), true) ?: [];
        ok('an SSO portal user is refused, with the My Account words', ($r['managed_elsewhere'] ?? '') === 'sso' && str_contains((string)($r['error'] ?? ''), 'single sign-on'), json_encode($r));
        $r = json_decode($as('user', $uCard, 'api/self-service/change_password.php', $wrong), true) ?: [];
        ok('a CardDAV-linked contact still reaches the password check', !isset($r['managed_elsewhere']) && ($r['error'] ?? '') === 'Current password is incorrect', json_encode($r));

        echo "\nThe screens\n";
        $page = $as('analyst', $aSso, 'system/preferences/');
        ok('analyst menu (SSO): the message, the badge, and a disabled form', str_contains($page, 'id="pwElsewhere"')
            && preg_match('/id="pwCurrent"[^>]*disabled/', $page) && preg_match('/id="pwSaveBtn"[^>]*disabled/', $page)
            && str_contains($page, 'user-menu-item is-muted'), substr(strip_tags($page), 0, 200));
        $page = $as('analyst', $aLocal, 'system/preferences/');
        ok('analyst menu (local): none of it (control)', str_contains($page, 'id="pwCurrent"') && !str_contains($page, 'id="pwElsewhere"')
            && !preg_match('/id="pwCurrent"[^>]*disabled/', $page));
        $page = $as('user', $uSso, 'self-service/');
        ok('portal My Account (SSO): the message and a disabled form', str_contains($page, 'id="ssPwElsewhere"') && preg_match('/id="ssPwSaveBtn"[^>]*disabled/', $page), substr(strip_tags($page), 0, 200));
        $page = $as('user', $uLocal, 'self-service/');
        ok('portal My Account (local): none of it (control)', str_contains($page, 'id="ssPwCurrent"') && !str_contains($page, 'id="ssPwElsewhere"'));
    }
} finally {
    foreach ($sessions as [$sid]) @unlink("$sessDir/sess_$sid");
    foreach (['analysts', 'users', 'auth_providers'] as $t) {
        foreach ($made[$t] as $id) {
            try { $conn->prepare("DELETE FROM $t WHERE id = ?")->execute([$id]); } catch (Throwable) {}
        }
    }
}

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
