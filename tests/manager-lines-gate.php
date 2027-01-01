<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * A person's Manager field is a management line when portal managers are on and
 * "AD manager = manager" is ticked - so Tickets -> Managers' "who may set up lines"
 * holds for it too (api/tickets/save_user.php).
 *
 *   - managers on, lines for administrators: a non-administrator cannot change it
 *     (without the rule: saved, and the new manager sees the person's tickets);
 *   - ...an administrator can; leaving it unchanged is not a change;
 *   - "people editors" may set lines: a non-administrator can;
 *   - managers off: the field is only a directory detail, as before.
 *
 * Writes to the database: run it against the test install only.
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_TEST_URL=http://localhost/freeitsm-prtest \
 *   FREEITSM_SESS_DIR=C:/wamp64/tmp php tests/manager-lines-gate.php      (from the prtest folder)
 * Everything it makes is tagged zzml and removed at the end; the settings are put back.
 */

$root = dirname(__DIR__);
chdir($root);
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/tenancy.php';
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

$tag = 'zzml' . bin2hex(random_bytes(3));
$keys = ['managers_enabled', 'managers_directory', 'managers_edit_by'];
$was = [];
foreach ($keys as $k) { $s = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?"); $s->execute([$k]); $was[$k] = $s->fetchColumn(); }
$set = function (string $k, ?string $v) use ($conn) {
    if ($v === null || $v === false) { $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([$k]); return; }
    $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$k, $v]);
};
$sessions = []; $users = []; $analysts = [];
$forge = function (int $aid) use ($sessDir, &$sessions): array {
    $sid = 'zzml' . bin2hex(random_bytes(10)); $tok = bin2hex(random_bytes(16));
    file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $aid . ';' . CSRF_SESSION_KEY . '|s:' . strlen($tok) . ':"' . $tok . '";');
    $sessions[] = "$sessDir/sess_$sid";
    return [$sid, $tok];
};
$save = function (array $who, int $userId, ?int $mgr) use ($base): array {
    [$sid, $tok] = $who;
    $ch = curl_init("$base/api/tickets/save_user.php");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 30, CURLOPT_POSTFIELDS => json_encode(['id' => $userId, 'manager_id' => $mgr]),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', "X-CSRF-Token: $tok", "Cookie: PHPSESSID=$sid", 'Origin: ' . parse_url($base, PHP_URL_SCHEME) . '://' . parse_url($base, PHP_URL_HOST)]]);
    $j = json_decode((string)curl_exec($ch), true);
    return is_array($j) ? $j : [];
};
$managerOf = fn(int $u) => $conn->query("SELECT manager_id FROM users WHERE id = $u")->fetchColumn();

try {
    $analyst = function (string $n, int $admin) use ($conn, $tag, &$analysts): int {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_tenants, can_access_all_modules) VALUES (?, 'x', ?, ?, 1, ?, 1, 1)")
             ->execute([$tag . $n, "ZZ $n", "$tag.$n@example.invalid", $admin]);
        return $analysts[] = (int)$conn->lastInsertId();
    };
    $person = function (string $n) use ($conn, $tag, &$users): int {
        $conn->prepare("INSERT INTO users (email, display_name, is_active, tenant_id) VALUES (?, ?, 1, ?)")->execute(["$tag.$n@example.invalid", "ZZ $n", getDefaultTenantId($conn)]);
        return $users[] = (int)$conn->lastInsertId();
    };
    $plain = $forge($analyst('plain', 0));
    $admin = $forge($analyst('admin', 1));
    $emp = $person('employee'); $boss = $person('boss'); $snoop = $person('snoop');
    $conn->exec("UPDATE users SET manager_id = $boss WHERE id = $emp");

    echo "\nPortal managers on, lines for administrators\n" . str_repeat('=', 60) . "\n";
    $set('managers_enabled', '1'); $set('managers_directory', '1'); $set('managers_edit_by', 'admins');
    $j = $save($plain, $emp, $snoop);
    check('a non-administrator cannot change the manager (without the rule: saved)', empty($j['success']) && (int)$managerOf($emp) === $boss, json_encode($j));
    $j = $save($plain, $emp, null);
    check('...nor clear it', empty($j['success']) && (int)$managerOf($emp) === $boss, json_encode($j));
    $j = $save($plain, $emp, $boss);
    check('the same manager sent back is not a change: the save goes through', !empty($j['success']), json_encode($j));
    $j = $save($admin, $emp, $snoop);
    check('an administrator can change it', !empty($j['success']) && (int)$managerOf($emp) === $snoop, json_encode($j));

    echo "\nPeople editors may set lines\n" . str_repeat('=', 60) . "\n";
    $set('managers_edit_by', 'people_editors');
    $j = $save($plain, $emp, $boss);
    check('a non-administrator can change it', !empty($j['success']) && (int)$managerOf($emp) === $boss, json_encode($j));

    echo "\nPortal managers off\n" . str_repeat('=', 60) . "\n";
    $set('managers_edit_by', 'admins'); $set('managers_enabled', '0');
    $j = $save($plain, $emp, $snoop);
    check('the field is a directory detail: a non-administrator can change it, as before', !empty($j['success']) && (int)$managerOf($emp) === $snoop, json_encode($j));
    $set('managers_enabled', '1'); $set('managers_directory', '0');
    $j = $save($plain, $emp, $boss);
    check('...and with "AD manager = manager" off', !empty($j['success']) && (int)$managerOf($emp) === $boss, json_encode($j));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($keys as $k) $set($k, $was[$k]);
    foreach ($sessions as $f) @unlink($f);
    if ($users) { $in = implode(',', $users); $conn->exec("UPDATE users SET manager_id = NULL WHERE id IN ($in)"); $conn->exec("DELETE FROM users WHERE id IN ($in)"); }
    foreach ($analysts as $id) { $conn->prepare("DELETE FROM analyst_sessions WHERE analyst_id = ?")->execute([$id]); $conn->prepare("DELETE FROM analysts WHERE id = ?")->execute([$id]); }
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
