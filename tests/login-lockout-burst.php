<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Sign-in lockout under a burst: "Lock after N wrong passwords" must mean N, even when
 * the guesses arrive in parallel (the attempt is TAKEN before the password is checked,
 * in one statement - auth/login.php for analysts, rateGuardTake() for the portal).
 *
 *   1. Analyst sign-in: 12 wrong passwords at once with "Lock after 3" - exactly 3 are
 *      checked, the rest are told the account is locked; the account is locked after.
 *   2. The same for the portal sign-in.
 *   3. After the lock ends, the right password works and the count starts again.
 *
 * The control: counted AFTER a wrong answer, a burst gets (nearly) every guess checked.
 *
 * Writes to the database: run it against the test install only.
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_TEST_URL=http://localhost/freeitsm-prtest \
 *   php tests/login-lockout-burst.php      (from the prtest folder)
 * Everything it makes is tagged zzlb and removed; the settings and this machine's
 * address ban are put back as they were.
 */

$root = dirname(__DIR__);
chdir($root);
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/tenancy.php';
require_once 'includes/rate_guard.php';
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db = (string)$conn->query('SELECT DATABASE()')->fetchColumn();
if ($db === '' || $db !== getenv('FREEITSM_TEST_DATABASE')) { echo "SKIPPED: set FREEITSM_TEST_DATABASE (this one is $db).\n"; exit(0); }
$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if ($base === '' || !in_array(parse_url($base, PHP_URL_HOST), ['localhost', '127.0.0.1'], true)) { echo "SKIPPED: set FREEITSM_TEST_URL.\n"; exit(0); }
if (!rateGuardReady($conn)) { echo "SKIPPED: run Database Verification first.\n"; exit(0); }

$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = '') { global $pass, $fail; if ($ok) { $pass++; echo "  [PASS] $what\n"; } else { $fail++; echo "  [FAIL] $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; } }

/** Fire $n requests at once; returns the bodies. */
function burst(string $url, int $n, callable $opts): array {
    $mh = curl_multi_init(); $hs = [];
    for ($i = 0; $i < $n; $i++) {
        $ch = curl_init($url);
        curl_setopt_array($ch, $opts($i) + [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60]);
        curl_multi_add_handle($mh, $ch); $hs[] = $ch;
    }
    do { curl_multi_exec($mh, $running); curl_multi_select($mh, 0.2); } while ($running > 0);
    $out = array_map(fn($ch) => (string)curl_multi_getcontent($ch), $hs);
    foreach ($hs as $ch) { curl_multi_remove_handle($mh, $ch); curl_close($ch); }
    curl_multi_close($mh);
    return $out;
}

$tag = 'zzlb' . bin2hex(random_bytes(3));
$keys = ['max_failed_logins', 'lockout_duration_minutes', 'max_ip_attempts'];
$was = [];
foreach ($keys as $k) { $s = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?"); $s->execute([$k]); $was[$k] = $s->fetchColumn(); }
$set = function (string $k, $v) use ($conn) {
    if ($v === null || $v === false) { $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([$k]); return; }
    $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$k, (string)$v]);
};
$here = "subject IN ('127.0.0.1', '::1')";
$ipRows = $conn->query("SELECT * FROM rate_guard WHERE scope IN ('login', 'portal_login') AND $here")->fetchAll(PDO::FETCH_ASSOC);
$aid = 0; $uid = 0;
$origin = 'Origin: ' . parse_url($base, PHP_URL_SCHEME) . '://' . parse_url($base, PHP_URL_HOST);

try {
    $set('max_failed_logins', 3); $set('lockout_duration_minutes', 30); $set('max_ip_attempts', 0);   // address bans off: this is about the account
    $pw = 'Zz-' . bin2hex(random_bytes(8)) . '!6f';

    echo "\n1. Analyst sign-in\n" . str_repeat('=', 60) . "\n";
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, failed_login_count) VALUES (?, ?, 'ZZ Burst', ?, 1, 0, 0)")
         ->execute([$tag, password_hash($pw, PASSWORD_BCRYPT), "$tag@example.invalid"]);
    $aid = (int)$conn->lastInsertId();
    $bodies = burst("$base/auth/login.php", 12, fn($i) => [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query(['username' => $tag, 'password' => "wrong-$i"]),
                                                          CURLOPT_HTTPHEADER => [$origin, 'User-Agent: FreeITSM-test/1.0 (login-lockout-burst)']]);
    $checked = count(array_filter($bodies, fn($b) => str_contains($b, 'Invalid username or password')));
    $locked  = count(array_filter($bodies, fn($b) => str_contains($b, 'Account locked')));
    check('12 wrong passwords at once with "Lock after 3": exactly 3 are checked (without the rule: nearly all)', $checked === 3, "checked $checked, locked $locked");
    check('...the other 9 are told the account is locked', $locked === 9, "locked $locked");
    $row = $conn->query("SELECT failed_login_count, locked_until > UTC_TIMESTAMP() AS locked FROM analysts WHERE id = $aid")->fetch(PDO::FETCH_ASSOC);
    check('...and the account is locked', (int)$row['locked'] === 1, json_encode($row));
    $conn->exec("UPDATE analysts SET locked_until = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE id = $aid");   // the lock ends
    $b = burst("$base/auth/login.php", 1, fn($i) => [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query(['username' => $tag, 'password' => $pw]),
                                                    CURLOPT_HTTPHEADER => [$origin, 'User-Agent: FreeITSM-test/1.0 (login-lockout-burst)']])[0];
    $row = $conn->query("SELECT failed_login_count, locked_until FROM analysts WHERE id = $aid")->fetch(PDO::FETCH_ASSOC);
    check('after the lock, the right password works and the count starts again',
          !str_contains($b, 'Invalid username') && !str_contains($b, 'Account locked') && (int)$row['failed_login_count'] === 0, json_encode($row));

    echo "\n2. Portal sign-in\n" . str_repeat('=', 60) . "\n";
    $conn->prepare("INSERT INTO users (email, display_name, password_hash, is_active, tenant_id) VALUES (?, 'ZZ Burst', ?, 1, ?)")
         ->execute(["$tag.u@example.invalid", password_hash($pw, PASSWORD_BCRYPT), getDefaultTenantId($conn)]);
    $uid = (int)$conn->lastInsertId();
    $json = fn(string $p) => fn($i) => [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode(['identifier' => "$tag.u@example.invalid", 'password' => $p === '' ? "wrong-$i" : $p]),
                                       CURLOPT_HTTPHEADER => [$origin, 'Content-Type: application/json', 'User-Agent: FreeITSM-test/1.0 (login-lockout-burst)']];
    $bodies = burst("$base/api/self-service/login.php", 12, $json(''));
    $checked = count(array_filter($bodies, fn($b) => ($j = json_decode($b, true)) && empty($j['success']) && !str_contains((string)($j['error'] ?? ''), 'locked')));
    $locked  = count(array_filter($bodies, fn($b) => str_contains($b, 'locked')));
    check('12 wrong passwords at once with "Lock after 3": exactly 3 are checked', $checked === 3, "checked $checked, locked $locked");
    check('...the other 9 are told the account is locked', $locked === 9, "locked $locked");
    $conn->prepare("UPDATE rate_guard SET blocked_until = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE scope = 'portal_login_account' AND subject = ?")->execute(["$tag.u@example.invalid"]);
    $j = json_decode(burst("$base/api/self-service/login.php", 1, $json($pw))[0], true);
    check('after the lock, the right password works', is_array($j) && !empty($j['success']), json_encode($j));
    $left = (int)$conn->query("SELECT COUNT(*) FROM rate_guard WHERE scope = 'portal_login_account' AND subject = '$tag.u@example.invalid'")->fetchColumn();
    check('...and the count starts again', $left === 0);
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($keys as $k) $set($k, $was[$k]);
    if ($aid) {
        foreach (['analyst_sessions', 'analyst_login_tokens', 'trusted_devices'] as $t) $conn->prepare("DELETE FROM $t WHERE analyst_id = ?")->execute([$aid]);
        try { $conn->prepare("DELETE FROM login_attempts WHERE analyst_id = ?")->execute([$aid]); } catch (Throwable $e) {}
        $conn->prepare("DELETE FROM analysts WHERE id = ?")->execute([$aid]);
    }
    if ($uid) $conn->prepare("DELETE FROM users WHERE id = ?")->execute([$uid]);
    $conn->prepare("DELETE FROM rate_guard WHERE scope = 'portal_login_account' AND subject = ?")->execute(["$tag.u@example.invalid"]);
    // This machine's address: exactly as it was before the test.
    $conn->exec("DELETE FROM rate_guard WHERE scope IN ('login', 'portal_login') AND $here");
    foreach ($ipRows as $r) {
        $cols = array_keys($r);
        $conn->prepare("INSERT INTO rate_guard (" . implode(',', $cols) . ") VALUES (" . implode(',', array_fill(0, count($cols), '?')) . ")")->execute(array_values($r));
    }
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
