<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Portal active gate (includes/portal_active_gate.php) - a portal sign-in ends on its
 * next request, page or endpoint, when the requester has left or their password has
 * changed since it signed in.
 *
 *   1. A session from before this shipped (no fingerprint) keeps working and is given one.
 *   2. Marked as left: the portal's endpoints answer 401 and the session's portal
 *      identity is gone; the pages send them to sign in.
 *   3. The password changed elsewhere: the session ends.
 *   4. Their own change in this browser keeps this session (it gets the new fingerprint).
 *   5. An analyst session in the same browser is untouched.
 *
 * The controls: before each change the same request succeeds; without the gate the
 * endpoints go on answering a requester who has left (the finding).
 *
 * Writes to the database: run it against the test install only.
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_TEST_URL=http://localhost/freeitsm-prtest \
 *   FREEITSM_SESS_DIR=C:/wamp64/tmp php tests/portal-active-gate.php      (from the prtest folder)
 * Everything it makes is tagged zzpg and removed at the end, also on failure.
 */

$root = dirname(__DIR__);
chdir($root);
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/portal_active_gate.php';   // portalPasswordFingerprint()
require_once 'includes/credentials_changed.php';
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
if ($sessDir === '') { echo "SKIPPED: set FREEITSM_SESS_DIR.\n"; exit(0); }

$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = '') { global $pass, $fail; if ($ok) { $pass++; echo "  [PASS] $what\n"; } else { $fail++; echo "  [FAIL] $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; } }
function get(string $url, array $cookies): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => ['User-Agent: FreeITSM-test/1.0 (portal-active-gate)', 'Cookie: ' . implode('; ', array_map(fn($k, $v) => "$k=$v", array_keys($cookies), $cookies))]]);
    $body = (string)curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $loc = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
    $j = json_decode($body, true);
    return [$status, is_array($j) ? $j : substr($body, 0, 200), $loc];
}

$tag = 'zzpg' . bin2hex(random_bytes(3));
$sessions = []; $users = []; $analysts = [];
$forge = function (string $vars) use ($sessDir, &$sessions): array {
    $sid = 'zzpg' . bin2hex(random_bytes(10));
    file_put_contents("$sessDir/sess_$sid", $vars . CSRF_SESSION_KEY . '|s:32:"' . bin2hex(random_bytes(16)) . '";');
    return [['PHPSESSID' => $sid], $sessions[] = "$sessDir/sess_$sid"];
};
$portal = function (int $uid, string $email, ?string $fp = null, string $extra = '') use ($forge): array {
    return $forge($extra . 'ss_user_id|i:' . $uid . ';ss_user_email|s:' . strlen($email) . ':"' . $email . '";'
                  . ($fp !== null ? 'ss_pw_fp|s:' . strlen($fp) . ':"' . $fp . '";' : ''));
};
$hashOf = fn(int $uid) => $conn->query("SELECT password_hash FROM users WHERE id = $uid")->fetchColumn();
$profile = "$base/api/self-service/get_profile.php";

try {
    $email = "$tag@example.invalid";
    $conn->prepare("INSERT INTO users (email, display_name, password_hash, is_active, created_at) VALUES (?, 'ZZ Gate', ?, 1, UTC_TIMESTAMP())")
         ->execute([$email, password_hash('Zz-' . bin2hex(random_bytes(6)), PASSWORD_BCRYPT)]);
    $u = $users[] = (int)$conn->lastInsertId();

    echo "\n1. A session from before this shipped\n" . str_repeat('=', 60) . "\n";
    [$ck, $file] = $portal($u, $email);
    [$s, $j] = get($profile, $ck);
    check('it keeps working', $s === 200 && is_array($j) && !empty($j['success']), "status $s " . json_encode($j));
    check('... and is given the fingerprint of the password it has', str_contains((string)file_get_contents($file), portalPasswordFingerprint($hashOf($u))));

    echo "\n2. Marked as left\n" . str_repeat('=', 60) . "\n";
    [$ck2, $file2] = $portal($u, $email, portalPasswordFingerprint($hashOf($u)));
    [$s, $j] = get($profile, $ck2);
    check('CONTROL: before they leave, the endpoint answers', $s === 200 && !empty($j['success']));
    $conn->prepare("UPDATE users SET is_active = 0 WHERE id = ?")->execute([$u]);
    [$s, $j] = get($profile, $ck2);
    check('after they leave, the endpoint answers 401 (without the gate it goes on answering)', $s === 401 && is_array($j) && empty($j['success']), "status $s " . json_encode($j));
    $sf = (string)file_get_contents($file2);
    check('... and the session no longer holds their portal identity', !str_contains($sf, 'ss_user_id'), $sf);
    check('... with a message for the sign-in page', str_contains($sf, 'no longer active'));
    [$ck3] = $portal($u, $email, portalPasswordFingerprint($hashOf($u)));
    [$s, , $loc] = get("$base/self-service/index.php", $ck3);
    check('a portal page sends them to sign in', $s === 302 && str_contains($loc, 'login.php'), "status $s location $loc");
    $conn->prepare("UPDATE users SET is_active = 1 WHERE id = ?")->execute([$u]);

    echo "\n3. The password changed elsewhere\n" . str_repeat('=', 60) . "\n";
    [$ck4, $file4] = $portal($u, $email, portalPasswordFingerprint($hashOf($u)));
    [$s] = get($profile, $ck4);
    check('CONTROL: before the change, the endpoint answers', $s === 200);
    $conn->prepare("UPDATE users SET password_hash = ? WHERE id = ?")->execute([password_hash('Zz-' . bin2hex(random_bytes(6)), PASSWORD_BCRYPT), $u]);
    [$s] = get($profile, $ck4);
    check('after a reset, the session ends', $s === 401, "status $s");
    check('... and says why', str_contains((string)file_get_contents($file4), 'password has been changed'));

    echo "\n4. Their own change keeps this session\n" . str_repeat('=', 60) . "\n";
    $_SESSION = ['ss_user_id' => $u, 'ss_pw_fp' => portalPasswordFingerprint($hashOf($u))];
    $conn->prepare("UPDATE users SET password_hash = ? WHERE id = ?")->execute([password_hash('Zz-' . bin2hex(random_bytes(6)), PASSWORD_BCRYPT), $u]);
    credentialsChanged($conn, 'user', $u, true);
    check('the session that made the change is given the new fingerprint', ($_SESSION['ss_pw_fp'] ?? '') === portalPasswordFingerprint($hashOf($u)));
    $_SESSION = [];

    echo "\n5. An analyst session in the same browser\n" . str_repeat('=', 60) . "\n";
    $conn->prepare("UPDATE users SET is_active = 0 WHERE id = ?")->execute([$u]);
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin) VALUES (?, 'x', 'ZZ Gate', ?, 1, 0)")->execute([$tag, "$tag.a@example.invalid"]);
    $aid = $analysts[] = (int)$conn->lastInsertId();
    [$ck5, $file5] = $portal($u, $email, portalPasswordFingerprint($hashOf($u)), "analyst_id|i:$aid;");
    get($profile, $ck5);
    $sf = (string)file_get_contents($file5);
    check('the portal identity ends, the analyst one stays', !str_contains($sf, 'ss_user_id') && str_contains($sf, "analyst_id|i:$aid"), $sf);
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($sessions as $f) @unlink($f);
    foreach ($users as $id) $conn->prepare("DELETE FROM users WHERE id = ?")->execute([$id]);
    foreach ($analysts as $id) {
        $conn->prepare("DELETE FROM analyst_sessions WHERE analyst_id = ?")->execute([$id]);
        $conn->prepare("DELETE FROM analysts WHERE id = ?")->execute([$id]);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
