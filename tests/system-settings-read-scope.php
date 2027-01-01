<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * api/settings/get_system_settings.php gives the whole settings table only to an
 * administrator or someone with System; a module's analyst gets that module's keys.
 *
 *   - Tickets only: the Tickets keys its settings page reads, not the integration or
 *     security settings (without the rule: all of them);
 *   - Assets only: the Assets keys (vCenter included - its own settings page shows them),
 *     not the Tickets ones nor the security policy;
 *   - an administrator: everything (positive control).
 *
 * Writes to the database: run it against the test install only.
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_TEST_URL=http://localhost/freeitsm-prtest \
 *   FREEITSM_SESS_DIR=C:/wamp64/tmp php tests/system-settings-read-scope.php      (from the prtest folder)
 * ZZ analysts and sessions are removed; the settings it sets are put back.
 */

$root = dirname(__DIR__);
chdir($root);
require_once 'config.php';
require_once 'includes/functions.php';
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

$tag = 'zzss' . bin2hex(random_bytes(3));
$want = ['ticket_category_picker' => 'levels', 'vcenter_server' => 'zz-vcenter.example.invalid', 'max_failed_logins' => '7', 'software_renewal_surface' => 'dashboard'];
$was = [];
foreach (array_keys($want) as $k) { $s = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?"); $s->execute([$k]); $was[$k] = $s->fetchColumn(); }
$set = function (string $k, $v) use ($conn) {
    if ($v === false || $v === null) { $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([$k]); return; }
    $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$k, $v]);
};
$made = []; $files = [];
try {
    foreach ($want as $k => $v) $set($k, $v);
    $analyst = function (string $n, int $admin, array $modules) use ($conn, $tag, &$made): int {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants) VALUES (?, 'x', ?, ?, 1, ?, ?, 1)")
             ->execute([$tag . $n, "ZZ $n", "$tag.$n@example.invalid", $admin, $admin]);
        $id = $made[] = (int)$conn->lastInsertId();
        foreach ($modules as $m) $conn->prepare("INSERT INTO analyst_modules (analyst_id, module_key) VALUES (?, ?)")->execute([$id, $m]);
        return $id;
    };
    $read = function (int $aid) use ($base, $sessDir, &$files): array {
        $sid = 'zzss' . bin2hex(random_bytes(10));
        file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $aid . ';' . CSRF_SESSION_KEY . '|s:32:"' . bin2hex(random_bytes(16)) . '";');
        $files[] = "$sessDir/sess_$sid";
        $ch = curl_init("$base/api/settings/get_system_settings.php");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => ["Cookie: PHPSESSID=$sid"]]);
        $j = json_decode((string)curl_exec($ch), true);
        return is_array($j['settings'] ?? null) ? $j['settings'] : [];
    };

    $t = $read($analyst('tickets', 0, ['tickets']));
    check('Tickets only: its settings page\'s keys come back', ($t['ticket_category_picker'] ?? null) === 'levels', json_encode(array_keys($t)));
    check('...not the vCenter account nor the security policy (without the rule: every setting)', !array_key_exists('vcenter_server', $t) && !array_key_exists('max_failed_logins', $t), json_encode(array_keys($t)));
    $a = $read($analyst('assets', 0, ['assets']));
    check('Assets only: the Assets keys, vCenter included (its own settings page shows them)', ($a['vcenter_server'] ?? null) === 'zz-vcenter.example.invalid', json_encode(array_keys($a)));
    check('...not the Tickets keys nor the security policy', !array_key_exists('ticket_category_picker', $a) && !array_key_exists('max_failed_logins', $a), json_encode(array_keys($a)));
    $s = $read($analyst('software', 0, ['software']));
    check('Software only: its renewal setting, and nothing of Assets', ($s['software_renewal_surface'] ?? null) === 'dashboard' && !array_key_exists('vcenter_server', $s), json_encode(array_keys($s)));
    $all = $read($analyst('admin', 1, []));
    check('POSITIVE CONTROL: an administrator gets everything', ($all['max_failed_logins'] ?? null) === '7' && isset($all['vcenter_server'], $all['ticket_category_picker']), json_encode(array_keys($all)));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($was as $k => $v) $set($k, $v);
    foreach ($files as $f) @unlink($f);
    foreach ($made as $id) {
        foreach (['analyst_modules', 'analyst_sessions'] as $tb) $conn->prepare("DELETE FROM $tb WHERE analyst_id = ?")->execute([$id]);
        $conn->prepare("DELETE FROM analysts WHERE id = ?")->execute([$id]);
    }
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
