<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Account re-checks - what a signed-in session can do to its own account's sign-in.
 *
 *   1. While MFA is on, no new authenticator can be enrolled (setup_mfa / verify_mfa
 *      refuse): replacing it means turning MFA off first, which asks for the password.
 *   2. Wrong current passwords are counted per ACCOUNT across change password and
 *      turn-off-MFA; after 5 the re-check is refused for a while - even the right
 *      password - and a right answer before that starts the count again.
 *   3. The same for a portal user's change password.
 *
 * The controls: each case names what happens WITHOUT the rule (the enrolment goes
 * through; the sixth guess is checked).
 *
 * Writes to the database: run it against the test install only.
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_TEST_URL=http://localhost/freeitsm-prtest \
 *   FREEITSM_SESS_DIR=C:/wamp64/tmp php tests/account-rechecks.php      (from the prtest folder)
 * Everything it makes is tagged zzar and removed at the end, also on failure.
 */

$root = dirname(__DIR__);
chdir($root);
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/totp.php';
require_once 'includes/encryption.php';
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
if ($sessDir === '' || !rateGuardReady($conn)) {
    echo "SKIPPED: set FREEITSM_SESS_DIR and run Database Verification first.\n";
    exit(0);
}

$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = '') { global $pass, $fail; if ($ok) { $pass++; echo "  [PASS] $what\n"; } else { $fail++; echo "  [FAIL] $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; } }
function post(string $url, array $json, array $cookies, string $tok): array {
    $ch = curl_init($url);
    $h = ['Content-Type: application/json', 'User-Agent: FreeITSM-test/1.0 (account-rechecks)', "X-CSRF-Token: $tok",
          'Origin: ' . parse_url($url, PHP_URL_SCHEME) . '://' . parse_url($url, PHP_URL_HOST),
          'Cookie: ' . implode('; ', array_map(fn($k, $v) => "$k=$v", array_keys($cookies), $cookies))];
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($json), CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 30]);
    $body = (string)curl_exec($ch);
    $j = json_decode($body, true);
    return is_array($j) ? $j : ['raw' => substr($body, 0, 300)];
}

$tag = 'zzar' . bin2hex(random_bytes(3));
$password = 'Zz-' . bin2hex(random_bytes(8)) . '!3c';
$sessions = [];
/** A forged signed-in session; $vars are extra session values (name => PHP-serialised value). */
$forge = function (string $vars) use ($sessDir, &$sessions): array {
    $sid = 'zzar' . bin2hex(random_bytes(10));
    $tok = bin2hex(random_bytes(16));
    file_put_contents("$sessDir/sess_$sid", $vars . CSRF_SESSION_KEY . '|s:' . strlen($tok) . ':"' . $tok . '";');
    $sessions[] = "$sessDir/sess_$sid";
    return [['PHPSESSID' => $sid], $tok, "$sessDir/sess_$sid"];
};
$analystId = 0; $userId = 0;

try {
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_tenants, can_access_all_modules) VALUES (?, ?, 'ZZ Rechecks', ?, 1, 0, 1, 1)")
         ->execute([$tag, password_hash($password, PASSWORD_BCRYPT), "$tag@example.invalid"]);
    $analystId = (int)$conn->lastInsertId();
    $secret = generateTotpSecret();
    $conn->prepare("UPDATE analysts SET totp_secret = ?, totp_enabled = 1 WHERE id = ?")->execute([encryptValue($secret), $analystId]);

    echo "\n1. No second authenticator while MFA is on\n" . str_repeat('=', 60) . "\n";
    [$ck, $tok, $file] = $forge('analyst_id|i:' . $analystId . ';analyst_username|s:' . strlen($tag) . ':"' . $tag . '";');
    $j = post("$base/api/myaccount/setup_mfa.php", [], $ck, $tok);
    check('setup is refused while MFA is on (without the rule it hands out a new secret)', empty($j['success']) && empty($j['secret']), json_encode($j));
    // A pending secret planted in the session, as an earlier setup call would have left it.
    $mine = generateTotpSecret();
    file_put_contents($file, file_get_contents($file) . 'pending_totp_secret|s:' . strlen($mine) . ':"' . $mine . '";');
    $j = post("$base/api/myaccount/verify_mfa.php", ['code' => getTotpCode($mine)], $ck, $tok);
    check('verify is refused too (without the rule the account gets the caller\'s authenticator)', empty($j['success']), json_encode($j));
    $now = $conn->query("SELECT totp_secret FROM analysts WHERE id = $analystId")->fetchColumn();
    check('... and the enrolled secret is unchanged', decryptValue($now) === $secret);
    $conn->prepare("UPDATE analysts SET totp_secret = NULL, totp_enabled = 0 WHERE id = ?")->execute([$analystId]);
    $j = post("$base/api/myaccount/setup_mfa.php", [], $ck, $tok);
    check('POSITIVE CONTROL: with MFA off, setup works as before', !empty($j['success']) && !empty($j['secret']), json_encode($j));

    echo "\n2. Wrong current passwords are counted per account\n" . str_repeat('=', 60) . "\n";
    rateGuardClear($conn, 'password_recheck', "analyst:$analystId");
    $newPw = 'Zz-' . bin2hex(random_bytes(8)) . '!4d';
    // A successful change rotates the session id (the old cookie stops working), so each call uses the current session.
    $cp = function (string $cur) use ($base, &$newPw, &$ck, &$tok) { return post("$base/api/myaccount/change_password.php", ['current_password' => $cur, 'new_password' => $newPw, 'confirm_password' => $newPw], $ck, $tok); };
    $fresh = function () use ($forge, $analystId, $tag, &$ck, &$tok) { [$ck, $tok] = $forge('analyst_id|i:' . $analystId . ';analyst_username|s:' . strlen($tag) . ':"' . $tag . '";'); };
    $j = $cp('wrong-1');
    check('a wrong current password is refused as before', empty($j['success']) && str_contains((string)($j['error'] ?? ''), 'incorrect'), json_encode($j));
    $j = $cp($password);
    check('a right answer goes through', !empty($j['success']), json_encode($j));
    $password = $newPw; $fresh();
    $newPw = 'Zz-' . bin2hex(random_bytes(8)) . '!5e';
    for ($i = 1; $i <= 3; $i++) $cp("wrong-$i");
    for ($i = 4; $i <= 5; $i++) post("$base/api/myaccount/disable_mfa.php", ['password' => "wrong-$i"], $ck, $tok);   // the same count
    $j = $cp($password);
    check('after 5 wrong answers (across change password and turn off MFA) even the right password is refused', empty($j['success']) && str_contains((string)($j['error'] ?? ''), 'Too many'), json_encode($j));
    $still = $conn->query("SELECT password_hash FROM analysts WHERE id = $analystId")->fetchColumn();
    check('... and the password did not change (without the rule it would have)', password_verify($password, $still));
    $j = post("$base/api/myaccount/disable_mfa.php", ['password' => $password], $ck, $tok);
    check('turning off MFA is refused while blocked', empty($j['success']) && str_contains((string)($j['error'] ?? ''), 'Too many'), json_encode($j));
    rateGuardClear($conn, 'password_recheck', "analyst:$analystId");
    for ($i = 1; $i <= 4; $i++) $cp("wrong-$i");
    $j = $cp($password);
    check('4 wrong then the right one: goes through, and the count starts again', !empty($j['success']), json_encode($j));
    $password = $newPw;
    $left = $conn->query("SELECT COUNT(*) FROM rate_guard WHERE scope = 'password_recheck' AND subject = 'analyst:$analystId'")->fetchColumn();
    check('... nothing is left counted', (int)$left === 0);

    echo "\n3. The portal's change password\n" . str_repeat('=', 60) . "\n";
    $conn->prepare("INSERT INTO users (email, display_name, password_hash, created_at) VALUES (?, 'ZZ Rechecks', ?, UTC_TIMESTAMP())")
         ->execute(["$tag.user@example.invalid", password_hash($password, PASSWORD_BCRYPT)]);
    $userId = (int)$conn->lastInsertId();
    $email = "$tag.user@example.invalid";
    [$uck, $utok] = $forge('ss_user_id|i:' . $userId . ';ss_user_email|s:' . strlen($email) . ':"' . $email . '";');
    $ucp = fn(string $cur) => post("$base/api/self-service/change_password.php", ['current_password' => $cur, 'new_password' => $newPw, 'confirm_password' => $newPw], $uck, $utok);
    for ($i = 1; $i <= 5; $i++) $ucp("wrong-$i");
    $j = $ucp($password);
    check('after 5 wrong answers the right password is refused', empty($j['success']) && str_contains((string)($j['error'] ?? ''), 'Too many'), json_encode($j));
    check('... the analyst with the same id number is not affected (counted per account type)',
          $conn->query("SELECT COUNT(*) FROM rate_guard WHERE scope = 'password_recheck' AND subject = 'analyst:$userId'")->fetchColumn() == 0);
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($sessions as $f) @unlink($f);
    if ($analystId) {
        $conn->prepare("DELETE FROM rate_guard WHERE scope = 'password_recheck' AND subject = ?")->execute(["analyst:$analystId"]);
        $conn->prepare("DELETE FROM analysts WHERE id = ?")->execute([$analystId]);
    }
    if ($userId) {
        $conn->prepare("DELETE FROM rate_guard WHERE scope = 'password_recheck' AND subject = ?")->execute(["user:$userId"]);
        $conn->prepare("DELETE FROM users WHERE id = ?")->execute([$userId]);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
