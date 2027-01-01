<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Credentials changed - what ends when an account's password or second factor changes
 * (includes/credentials_changed.php).
 *
 *   1. Own password change: other sessions, kept sign-ins, trusted devices and unused
 *      reset links of the account end; THIS browser's session and kept sign-in stay.
 *   2. An administrator's reset: every session and kept sign-in of the account ends
 *      (the administrator's own session is untouched).
 *   3. A reset link: the account's other sessions and other links end.
 *   4. MFA turned off: trusted devices and unused reset links end.
 *   5. A portal user's password set by an analyst: their unused reset links end.
 *
 * The controls: each case checks the thing WOULD still work without the rule (the
 * row is still live), so a pass means the rule ended it.
 *
 * Writes to the database: run it against the test install only.
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_TEST_URL=http://localhost/freeitsm-prtest \
 *   FREEITSM_SESS_DIR=C:/wamp64/tmp php tests/credentials-changed.php      (from the prtest folder)
 * Everything it makes is tagged zzcc and removed at the end, also on failure.
 */

$root = dirname(__DIR__);
chdir($root);
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/password_recheck.php';
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db = (string)$conn->query('SELECT DATABASE()')->fetchColumn();
if ($db === '' || $db !== getenv('FREEITSM_TEST_DATABASE')) {
    echo "SKIPPED: set FREEITSM_TEST_DATABASE to the database this may write to (this one is $db).\n";
    exit(0);
}
$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if ($base === '' || !in_array(parse_url($base, PHP_URL_HOST), ['localhost', '127.0.0.1'], true)) {
    echo "SKIPPED: set FREEITSM_TEST_URL to the local install that uses $db.\n";
    exit(0);
}
$sessDir = rtrim((string)(getenv('FREEITSM_SESS_DIR') ?: ''), '/');
foreach (['analyst_sessions', 'analyst_login_tokens', 'trusted_devices', 'password_reset_tokens', 'user_password_reset_tokens'] as $t) {
    if (!$conn->query("SHOW TABLES LIKE '$t'")->fetchColumn()) { echo "SKIPPED: run Database Verification first ($t).\n"; exit(0); }
}
if ($sessDir === '') { echo "SKIPPED: set FREEITSM_SESS_DIR.\n"; exit(0); }

$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = '') { global $pass, $fail; if ($ok) { $pass++; echo "  [PASS] $what\n"; } else { $fail++; echo "  [FAIL] $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; } }
function post(string $url, array $json, array $cookies = [], string $tok = ''): array {
    $ch = curl_init($url);
    $h = ['Content-Type: application/json', 'User-Agent: FreeITSM-test/1.0 (credentials-changed)',
          'Origin: ' . parse_url($url, PHP_URL_SCHEME) . '://' . parse_url($url, PHP_URL_HOST)];
    if ($tok !== '') $h[] = "X-CSRF-Token: $tok";
    if ($cookies) $h[] = 'Cookie: ' . implode('; ', array_map(fn($k, $v) => "$k=$v", array_keys($cookies), $cookies));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($json), CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 30]);
    $body = (string)curl_exec($ch);
    $j = json_decode($body, true);
    return is_array($j) ? $j : ['raw' => substr($body, 0, 300)];
}

$tag = 'zzcc' . bin2hex(random_bytes(3));
$sessions = []; $analysts = []; $users = [];
$forge = function (string $vars) use ($sessDir, &$sessions): array {
    $sid = 'zzcc' . bin2hex(random_bytes(10));
    $tok = bin2hex(random_bytes(16));
    file_put_contents("$sessDir/sess_$sid", $vars . CSRF_SESSION_KEY . '|s:' . strlen($tok) . ':"' . $tok . '";');
    $sessions[] = "$sessDir/sess_$sid";
    return [['PHPSESSID' => $sid], $tok];
};
$newAnalyst = function (string $suffix, string $pw, int $admin = 0) use ($conn, $tag, &$analysts): int {
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_tenants, can_access_all_modules) VALUES (?, ?, ?, ?, 1, ?, 1, 1)")
         ->execute([$tag . $suffix, password_hash($pw, PASSWORD_BCRYPT), "ZZ $suffix", "$tag.$suffix@example.invalid", $admin]);
    return $analysts[] = (int)$conn->lastInsertId();
};
/** A signed-in device (session row + Keep me signed in token), a trusted device and a reset link. */
$equip = function (int $aid) use ($conn): array {
    $tok = function () use ($conn, $aid) {
        $conn->prepare("INSERT INTO analyst_login_tokens (analyst_id, selector, validator_hash, created_datetime, expires_datetime) VALUES (?, ?, ?, UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 7 DAY))")
             ->execute([$aid, substr(bin2hex(random_bytes(12)), 0, 24), hash('sha256', random_bytes(8))]);
        return (int)$conn->lastInsertId();
    };
    $row = function (?int $kept) use ($conn, $aid) {
        $conn->prepare("INSERT INTO analyst_sessions (analyst_id, kept_token_id, signed_in_datetime, last_seen_datetime) VALUES (?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())")->execute([$aid, $kept]);
        return (int)$conn->lastInsertId();
    };
    $hereTok = $tok(); $here = $row($hereTok);
    $otherTok = $tok(); $other = $row($otherTok);
    $closedTok = $tok();   // a kept sign-in whose browser is closed (no session row)
    $conn->prepare("INSERT INTO trusted_devices (analyst_id, device_token_hash, expires_datetime) VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 30 DAY))")->execute([$aid, hash('sha256', random_bytes(8))]);
    $conn->prepare("INSERT INTO password_reset_tokens (analyst_id, token_hash, expires_datetime, used) VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR), 0)")->execute([$aid, hash('sha256', random_bytes(8))]);
    return compact('hereTok', 'here', 'otherTok', 'other', 'closedTok');
};
$revoked  = fn(int $row) => $conn->query("SELECT revoked_datetime IS NOT NULL FROM analyst_sessions WHERE id = $row")->fetchColumn() == 1;
$tokenLive = fn(int $id) => (bool)$conn->query("SELECT COUNT(*) FROM analyst_login_tokens WHERE id = $id")->fetchColumn();
$trusted  = fn(int $aid) => (int)$conn->query("SELECT COUNT(*) FROM trusted_devices WHERE analyst_id = $aid")->fetchColumn();
$links    = fn(int $aid) => (int)$conn->query("SELECT COUNT(*) FROM password_reset_tokens WHERE analyst_id = $aid AND used = 0")->fetchColumn();
$sessVars = fn(int $aid, array $e) => 'analyst_id|i:' . $aid . ';session_row_id|i:' . $e['here'] . ';kept_token_id|i:' . $e['hereTok'] . ';';

try {
    echo "\n1. Own password change\n" . str_repeat('=', 60) . "\n";
    $pw = 'Zz-' . bin2hex(random_bytes(8)) . '!1a';
    $a1 = $newAnalyst('own', $pw);
    $e = $equip($a1);
    check('CONTROL: before the change, the other device, its kept sign-in, a trusted device and a reset link are all live',
          !$revoked($e['other']) && $tokenLive($e['otherTok']) && $tokenLive($e['closedTok']) && $trusted($a1) === 1 && $links($a1) === 1);
    [$ck, $tok] = $forge($sessVars($a1, $e));
    $new = 'Zz-' . bin2hex(random_bytes(8)) . '!2b';
    $j = post("$base/api/myaccount/change_password.php", ['current_password' => $pw, 'new_password' => $new, 'confirm_password' => $new], $ck, $tok);
    check('the change goes through', !empty($j['success']), json_encode($j));
    check('the other device is signed out', $revoked($e['other']));
    check('... and its kept sign-in, and the one whose browser is closed, are gone', !$tokenLive($e['otherTok']) && !$tokenLive($e['closedTok']));
    check('the trusted device is trusted no longer', $trusted($a1) === 0);
    check('the unused reset link no longer works', $links($a1) === 0);
    check('THIS browser stays signed in (its row and its kept sign-in)', !$revoked($e['here']) && $tokenLive($e['hereTok']));

    echo "\n2. An administrator's reset\n" . str_repeat('=', 60) . "\n";
    $a2 = $newAnalyst('target', $pw);
    $e2 = $equip($a2);
    $adm = $newAnalyst('admin', $pw, 1);
    $admRow = $equip($adm);
    [$ack, $atok] = $forge($sessVars($adm, $admRow));
    $j = post("$base/api/tickets/reset_analyst_password.php", ['id' => $a2, 'password' => 'Zz-' . bin2hex(random_bytes(8)) . '!3c'], $ack, $atok);
    check('the reset goes through', !empty($j['success']), json_encode($j));
    check('every session of the account is signed out', $revoked($e2['here']) && $revoked($e2['other']));
    check('... every kept sign-in is gone', !$tokenLive($e2['hereTok']) && !$tokenLive($e2['otherTok']) && !$tokenLive($e2['closedTok']));
    check('... trusted devices and reset links too', $trusted($a2) === 0 && $links($a2) === 0);
    check('the administrator\'s own session is untouched', !$revoked($admRow['here']) && $tokenLive($admRow['hereTok']));

    echo "\n3. A reset link\n" . str_repeat('=', 60) . "\n";
    $a3 = $newAnalyst('link', $pw);
    $e3 = $equip($a3);
    $raw = bin2hex(random_bytes(32));
    $conn->prepare("INSERT INTO password_reset_tokens (analyst_id, token_hash, expires_datetime, used) VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR), 0)")->execute([$a3, hash('sha256', $raw)]);
    $new = 'Zz-' . bin2hex(random_bytes(8)) . '!4d';
    $j = post("$base/api/auth/reset_password.php", ['token' => $raw, 'new_password' => $new, 'confirm_password' => $new]);
    check('the reset goes through', !empty($j['success']), json_encode($j));
    check('every session and kept sign-in of the account ends', $revoked($e3['here']) && $revoked($e3['other']) && !$tokenLive($e3['hereTok']) && !$tokenLive($e3['closedTok']));
    check('the OTHER reset link no longer works', $links($a3) === 0);
    check('trusted devices end', $trusted($a3) === 0);

    echo "\n4. MFA turned off\n" . str_repeat('=', 60) . "\n";
    $a4 = $newAnalyst('mfa', $pw);
    $e4 = $equip($a4);
    $conn->prepare("UPDATE analysts SET totp_enabled = 1, totp_secret = 'x' WHERE id = ?")->execute([$a4]);
    rateGuardClear($conn, 'password_recheck', "analyst:$a4");
    [$mck, $mtok] = $forge($sessVars($a4, $e4));
    $j = post("$base/api/myaccount/disable_mfa.php", ['password' => $pw], $mck, $mtok);
    check('turning MFA off goes through', !empty($j['success']), json_encode($j));
    check('devices trusted to skip the code are trusted no longer', $trusted($a4) === 0);
    check('...and its unused reset link no longer works', $links($a4) === 0);

    echo "\n5. A portal user's password set by an analyst\n" . str_repeat('=', 60) . "\n";
    $conn->prepare("INSERT INTO users (email, display_name, created_at) VALUES (?, 'ZZ Portal', UTC_TIMESTAMP())")->execute(["$tag.portal@example.invalid"]);
    $u = $users[] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO user_password_reset_tokens (user_id, token_hash, expires_at) VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR))")->execute([$u, hash('sha256', random_bytes(8))]);
    $j = post("$base/api/tickets/save_user.php", ['id' => $u, 'password' => 'Zz-' . bin2hex(random_bytes(8)) . '!5e'], $ack, $atok);
    check('the save goes through', !empty($j['success']), json_encode($j));
    $left = (int)$conn->query("SELECT COUNT(*) FROM user_password_reset_tokens WHERE user_id = $u AND used = 0")->fetchColumn();
    check('their unused reset link no longer works', $left === 0);
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($sessions as $f) @unlink($f);
    foreach ($analysts as $id) {
        foreach (['analyst_sessions', 'analyst_login_tokens', 'trusted_devices', 'password_reset_tokens'] as $t) $conn->prepare("DELETE FROM $t WHERE analyst_id = ?")->execute([$id]);
        $conn->prepare("DELETE FROM rate_guard WHERE scope = 'password_recheck' AND subject = ?")->execute(["analyst:$id"]);
        $conn->prepare("DELETE FROM analysts WHERE id = ?")->execute([$id]);
    }
    foreach ($users as $id) {
        $conn->prepare("DELETE FROM user_password_reset_tokens WHERE user_id = ?")->execute([$id]);
        $conn->prepare("DELETE FROM users WHERE id = ?")->execute([$id]);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
