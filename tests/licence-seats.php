<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Licence seats and software added to an asset by hand (GH #437) -
 * includes/services/software_seats.php, api/software/licence_seats.php,
 * api/assets/manual_software.php, api/self-service/get_my_assets.php.
 *
 * WHAT THIS PINS DOWN, through the real endpoints on a test install:
 *   Seats
 *     - Per User takes people and refuses an asset; Per Device takes assets and refuses a
 *       person; Site takes either
 *     - the same holder twice is refused
 *     - over the quantity is ALLOWED and reported as over (TRAP: never refused)
 *     - the licence list's seats_used agrees
 *     - removing a seat keeps it as history, and the count goes down
 *     - a person's licences include their own and those of a device they hold
 *     - deleting a licence takes its seats with it
 *   Software by hand
 *     - added software shows on the asset as source 'manual'; the same twice is refused
 *     - only a manual row can be removed: the agent's row stays (the control)
 *   The portal
 *     - with the setting off, My equipment sends no licences (the control); on, it sends
 *       the names - and never a licence key
 *   The analyst lifecycle knows both new *_by columns.
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_TEST_URL=http://localhost/freeitsm-prtest \
 *   FREEITSM_SESS_DIR=C:/wamp64/tmp php tests/licence-seats.php      (from the prtest folder)
 * Everything is tagged zzls and removed at the end, also on failure.
 *
 * @wiki Licence-Seats-Developer-Guide
 */

$root = dirname(__DIR__);
chdir($root);
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/services/software_seats.php';
require_once 'includes/analyst_lifecycle.php';
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db = (string)$conn->query('SELECT DATABASE()')->fetchColumn();
if ($db === '' || $db !== getenv('FREEITSM_TEST_DATABASE')) { echo "SKIPPED: set FREEITSM_TEST_DATABASE to the database this may write to (this one is $db).\n"; exit(0); }
$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if ($base === '' || !in_array(parse_url($base, PHP_URL_HOST), ['localhost', '127.0.0.1'], true)) { echo "SKIPPED: set FREEITSM_TEST_URL to the local install that uses $db.\n"; exit(0); }
$sessDir = rtrim((string)(getenv('FREEITSM_SESS_DIR') ?: ''), '/');
if ($sessDir === '' || !is_dir($sessDir)) { echo "SKIPPED: set FREEITSM_SESS_DIR.\n"; exit(0); }
if (!SoftwareSeats::ready($conn)) { echo "SKIPPED: run Database Verification first.\n"; exit(0); }

$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = '') { global $pass, $fail; if ($ok) { $pass++; echo "  [PASS] $what\n"; } else { $fail++; echo "  [FAIL] $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; } }
function req(string $method, string $url, ?array $json, string $sid, string $tok = ''): array {
    $ch = curl_init($url);
    $h = ['Cookie: PHPSESSID=' . $sid, 'X-CSRF-Token: ' . $tok, 'User-Agent: FreeITSM-test/1.0 (licence-seats)'];
    if ($json !== null) { $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json)); }
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $h]);
    $body = (string)curl_exec($ch);
    $j = json_decode($body, true);
    return is_array($j) ? $j : ['raw' => substr($body, 0, 300)];
}

$tag = 'zzls' . bin2hex(random_bytes(3));
$made = ['apps' => [], 'licences' => [], 'users' => [], 'assets' => [], 'sessions' => []];
$settingWas = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'self_service_show_my_licences'")->fetchColumn();
$assetsWas  = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'self_service_show_my_assets'")->fetchColumn();
$setSetting = function (string $k, $v) use ($conn) {
    if ($v === false || $v === null) { $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([$k]); return; }
    $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$k, (string)$v]);
};
echo "\nLicence seats and software by hand (GH #437)\n" . str_repeat('=', 70) . "\n";
try {
    $admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
    $sid = 'zzls' . bin2hex(random_bytes(10)); $tok = bin2hex(random_bytes(16));
    file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $admin . ';is_admin|i:1;' . CSRF_SESSION_KEY . '|s:' . strlen($tok) . ':"' . $tok . '";');
    $made['sessions'][] = "$sessDir/sess_$sid";

    $mkApp = function (string $n) use ($conn, $tag, &$made) {
        $conn->prepare("INSERT INTO software_inventory_apps (display_name, publisher, source) VALUES (?, 'ZZLS', 'manual')")->execute(['ZZLS ' . $n . ' ' . $tag]);
        return $made['apps'][] = (int)$conn->lastInsertId();
    };
    $mkLic = function (int $app, string $type, ?int $qty) use ($conn, &$made) {
        $conn->prepare("INSERT INTO software_licences (app_id, licence_type, quantity, licence_key, status) VALUES (?, ?, ?, 'ZZLS-SECRET-KEY', 'Active')")->execute([$app, $type, $qty]);
        return $made['licences'][] = (int)$conn->lastInsertId();
    };
    $mkUser = function (string $n) use ($conn, $tag, &$made) {
        $conn->prepare("INSERT INTO users (email, display_name, created_at) VALUES (?, ?, UTC_TIMESTAMP())")->execute([$tag . $n . '@example.invalid', 'ZZLS ' . $n]);
        return $made['users'][] = (int)$conn->lastInsertId();
    };
    $mkAsset = function (string $n) use ($conn, $tag, &$made) {
        $conn->prepare("INSERT INTO assets (hostname) VALUES (?)")->execute([strtoupper($tag) . '-' . $n]);
        return $made['assets'][] = (int)$conn->lastInsertId();
    };
    $appUser = $mkApp('office'); $appDev = $mkApp('cad'); $appSite = $mkApp('site');
    $perUser = $mkLic($appUser, 'Per User', 1); $perDev = $mkLic($appDev, 'Per Device', 5); $site = $mkLic($appSite, 'Site', null);
    $ann = $mkUser('ann'); $bob = $mkUser('bob');
    $laptop = $mkAsset('LAPTOP'); $server = $mkAsset('SERVER');
    $conn->prepare("INSERT INTO users_assets (user_id, asset_id) VALUES (?, ?)")->execute([$ann, $laptop]);
    $seat = fn(int $lic, string $kind, int $id) => req('POST', "$base/api/software/licence_seats.php", ['action' => 'assign', 'licence_id' => $lic, 'kind' => $kind, 'holder_id' => $id], $sid, $tok);

    echo "\nWho a licence takes:\n";
    $r = $seat($perUser, 'person', $ann);
    check('Per User: a person gets a seat', ($r['success'] ?? false) === true && ($r['over'] ?? true) === false, json_encode($r));
    check('Per User: an asset is refused', ($seat($perUser, 'asset', $laptop)['success'] ?? true) === false);
    check('Per Device: an asset gets a seat', ($seat($perDev, 'asset', $laptop)['success'] ?? false) === true);
    check('Per Device: a person is refused', ($seat($perDev, 'person', $bob)['success'] ?? true) === false);
    check('Site: a person gets a seat', ($seat($site, 'person', $bob)['success'] ?? false) === true);
    check('Site: an asset gets a seat too', ($seat($site, 'asset', $server)['success'] ?? false) === true);
    check('the same holder twice is refused', ($seat($perUser, 'person', $ann)['code'] ?? '') === 'conflict');

    echo "\nOver the quantity:\n";
    $r = $seat($perUser, 'person', $bob);
    check('TRAP: a seat past the quantity is given, not refused', ($r['success'] ?? false) === true, json_encode($r));
    check('...and reported as over', ($r['over'] ?? false) === true && ($r['used'] ?? 0) === 2);
    $list = req('GET', "$base/api/software/get_licences.php", null, $sid, $tok);
    $row = array_values(array_filter($list['licences'] ?? [], fn($l) => (int)$l['id'] === $perUser))[0] ?? null;
    check('the licence list says 2 used', (int)($row['seats_used'] ?? -1) === 2);

    echo "\nRemoving a seat:\n";
    $d = req('GET', "$base/api/software/licence_seats.php?licence_id=$perUser", null, $sid, $tok);
    check('the licence window lists both seats, and over', count($d['seats'] ?? []) === 2 && ($d['licence']['over'] ?? false) === true);
    $bobSeat = array_values(array_filter($d['seats'] ?? [], fn($s) => (int)$s['holder_id'] === $bob))[0]['id'] ?? 0;
    $r = req('POST', "$base/api/software/licence_seats.php", ['action' => 'remove', 'seat_id' => $bobSeat], $sid, $tok);
    $d = req('GET', "$base/api/software/licence_seats.php?licence_id=$perUser", null, $sid, $tok);
    check('a removed seat no longer counts', ($r['success'] ?? false) === true && ($d['licence']['used'] ?? -1) === 1 && ($d['licence']['over'] ?? true) === false);
    check('...and is kept as history', count($d['history'] ?? []) === 1 && (int)$d['history'][0]['holder_id'] === $bob);

    echo "\nA person's licences:\n";
    $mine = SoftwareSeats::forPerson($conn, $ann);
    $apps = array_column($mine, 'app');
    check('their own seat is listed', in_array('ZZLS office ' . $tag, $apps, true));
    check('the seat on the laptop they hold is listed too', in_array('ZZLS cad ' . $tag, $apps, true), json_encode($apps));

    echo "\nSoftware by hand:\n";
    $conn->prepare("INSERT INTO software_inventory_detail (host_id, app_id, display_version, source) VALUES (?, ?, '1.0', 'agent')")->execute([$laptop, $appSite]);
    $r = req('POST', "$base/api/assets/manual_software.php", ['action' => 'add', 'asset_id' => $laptop, 'app_id' => $appDev, 'version' => '2024'], $sid, $tok);
    check('software is added to the asset by hand', ($r['success'] ?? false) === true, json_encode($r));
    $sw = req('GET', "$base/api/assets/get_asset_software.php?asset_id=$laptop", null, $sid, $tok);
    $byApp = []; foreach ($sw['software'] ?? [] as $s) $byApp[(int)$s['app_id']] = $s['source'];
    check('...shown with source manual, beside the agent\'s row', ($byApp[$appDev] ?? '') === 'manual' && ($byApp[$appSite] ?? '') === 'agent');
    check('...and the asset lists its licence', in_array('ZZLS cad ' . $tag, array_column($sw['licences'] ?? [], 'app'), true));
    check('the same application twice by hand is refused', (req('POST', "$base/api/assets/manual_software.php", ['action' => 'add', 'asset_id' => $laptop, 'app_id' => $appDev], $sid, $tok)['code'] ?? '') === 'conflict');
    check('control: the agent\'s row cannot be removed by hand', (req('POST', "$base/api/assets/manual_software.php", ['action' => 'remove', 'asset_id' => $laptop, 'app_id' => $appSite], $sid, $tok)['success'] ?? true) === false);
    check('the manual row can be removed', (req('POST', "$base/api/assets/manual_software.php", ['action' => 'remove', 'asset_id' => $laptop, 'app_id' => $appDev], $sid, $tok)['success'] ?? false) === true);
    $left = $conn->query("SELECT source FROM software_inventory_detail WHERE host_id = $laptop ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    check('...leaving only the agent\'s', $left === ['agent'], json_encode($left));
    $conn->prepare("INSERT INTO software_inventory_detail (host_id, app_id, source) VALUES (?, ?, 'manual')")->execute([$laptop, $appDev]);

    echo "\nThe portal:\n";
    $psid = 'zzls' . bin2hex(random_bytes(10));
    file_put_contents("$sessDir/sess_$psid", 'ss_user_id|i:' . $ann . ';');
    $made['sessions'][] = "$sessDir/sess_$psid";
    $setSetting('self_service_show_my_assets', '1');
    $setSetting('self_service_show_my_licences', '0');
    $p = req('GET', "$base/api/self-service/get_my_assets.php", null, $psid);
    check('control: setting off - no licences sent', array_key_exists('licences', $p) && $p['licences'] === null, json_encode(array_keys($p)));
    $setSetting('self_service_show_my_licences', '1');
    $raw = '';
    $ch = curl_init("$base/api/self-service/get_my_assets.php");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Cookie: PHPSESSID=' . $psid]]);
    $raw = (string)curl_exec($ch);
    $p = json_decode($raw, true) ?: [];
    check('setting on: their licences are sent', in_array('ZZLS office ' . $tag, array_column($p['licences'] ?? [], 'app'), true), substr($raw, 0, 200));
    check('...with the software added by hand on their laptop', in_array('ZZLS cad ' . $tag, array_column($p['software'][$laptop] ?? [], 'name'), true));
    check('...and never a licence key', strpos($raw, 'ZZLS-SECRET-KEY') === false);

    echo "\nHousekeeping:\n";
    $cols = array_map(fn($r) => $r[1], array_filter(analystReferenceRegistry(), fn($r) => $r[0] === 'software_licence_assignments'));
    check('the analyst lifecycle knows both *_by columns', in_array('assigned_by_analyst_id', $cols, true) && in_array('removed_by_analyst_id', $cols, true));
    $conn->prepare("DELETE FROM software_licences WHERE id = ?")->execute([$site]);
    $n = (int)$conn->query("SELECT COUNT(*) FROM software_licence_assignments WHERE licence_id = $site")->fetchColumn();
    check('deleting a licence takes its seats with it', $n === 0);
} finally {
    $setSetting('self_service_show_my_licences', $settingWas);
    $setSetting('self_service_show_my_assets', $assetsWas);
    foreach ($made['assets'] as $a) {
        $conn->prepare("DELETE FROM software_inventory_detail WHERE host_id = ?")->execute([$a]);
        $conn->prepare("DELETE FROM users_assets WHERE asset_id = ?")->execute([$a]);
    }
    foreach ($made['licences'] as $l) $conn->prepare("DELETE FROM software_licences WHERE id = ?")->execute([$l]);
    foreach ($made['apps'] as $a) { try { $conn->prepare("DELETE FROM software_inventory_apps WHERE id = ?")->execute([$a]); } catch (Throwable $e) { echo "  (app left: " . $e->getMessage() . ")\n"; } }
    foreach ($made['assets'] as $a) { try { $conn->prepare("DELETE FROM assets WHERE id = ?")->execute([$a]); } catch (Throwable $e) { echo "  (asset left: " . $e->getMessage() . ")\n"; } }
    foreach ($made['users'] as $u) { try { $conn->prepare("DELETE FROM users WHERE id = ?")->execute([$u]); } catch (Throwable $e) {} }
    foreach ($made['sessions'] as $f) @unlink($f);
    $left = (int)$conn->query("SELECT COUNT(*) FROM software_inventory_apps WHERE display_name LIKE 'ZZLS %$tag'")->fetchColumn();
    check('cleanup removed everything it made', $left === 0, "$left left");
}
echo str_repeat('-', 70) . "\n  $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
