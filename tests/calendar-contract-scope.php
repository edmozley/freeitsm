<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Every calendar reader hides a contract's events from a reader who may not see the
 * contract (CalendarService::contractClause()): the Calendar page (get_events,
 * get_event), the subscription feed and the REST API.
 *
 * A contract of another (ZZ) company has an event; so does no contract at all.
 *   - an analyst who reaches only the Default company: the page, one event and the feed
 *     leave the other company's event out (without the rule: shown), the plain one stays;
 *   - a REST key limited to the Default company: list and get the same;
 *   - an analyst who reaches every company sees both (positive control).
 *
 * Writes to the database: run it against the test install only.
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_TEST_URL=http://localhost/freeitsm-prtest \
 *   FREEITSM_SESS_DIR=C:/wamp64/tmp php tests/calendar-contract-scope.php      (from the prtest folder)
 * Everything it makes is tagged zzcs and removed in finally.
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
function fetch(string $url, array $headers = []): string {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $headers]);
    return (string)curl_exec($ch);
}

$tag = 'zzcs' . bin2hex(random_bytes(3));
$made = ['tenant' => 0, 'contract' => 0, 'events' => [], 'analysts' => [], 'keys' => [], 'sessions' => [], 'prefs' => []];
try {
    $default = (int)getDefaultTenantId($conn);
    $conn->prepare("INSERT INTO tenants (name) VALUES (?)")->execute(["$tag other"]);
    $other = $made['tenant'] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO contracts (contract_number, title, tenant_id) VALUES (?, ?, ?)")->execute(["$tag-1", "$tag secret contract", $other]);
    $contract = $made['contract'] = (int)$conn->lastInsertId();
    $analyst = function (string $n, int $all) use ($conn, $tag, $default, &$made): int {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_tenants, can_access_all_modules) VALUES (?, 'x', ?, ?, 1, 0, ?, 1)")
             ->execute([$tag . $n, "ZZ $n", "$tag.$n@example.invalid", $all]);
        $id = $made['analysts'][] = (int)$conn->lastInsertId();
        if (!$all) $conn->prepare("INSERT INTO analyst_tenant_access (analyst_id, tenant_id) VALUES (?, ?)")->execute([$id, $default]);
        return $id;
    };
    $narrow = $analyst('narrow', 0);
    $wide = $analyst('wide', 1);
    $event = function (string $title, ?int $cid) use ($conn, $narrow, &$made): int {
        $conn->prepare("INSERT INTO calendar_events (title, start_datetime, end_datetime, all_day, contract_id, created_by) VALUES (?, DATE_ADD(NOW(), INTERVAL 1 DAY), DATE_ADD(NOW(), INTERVAL 25 HOUR), 0, ?, ?)")
             ->execute([$title, $cid, $narrow]);
        return $made['events'][] = (int)$conn->lastInsertId();
    };
    $secretEv = $event("$tag renewal of the secret contract", $contract);
    $plainEv = $event("$tag team lunch", null);
    $csrf = bin2hex(random_bytes(16));
    $forge = function (int $aid) use ($sessDir, $csrf, &$made): string {
        $sid = 'zzcs' . bin2hex(random_bytes(10));
        file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $aid . ';' . CSRF_SESSION_KEY . '|s:32:"' . $csrf . '";');
        $made['sessions'][] = "$sessDir/sess_$sid";
        return "Cookie: PHPSESSID=$sid";
    };
    $post = function (string $path, int $aid, array $json) use ($base, $forge, $csrf): string {
        $ch = curl_init("$base/$path");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($json),
            CURLOPT_HTTPHEADER => [$forge($aid), 'Content-Type: application/json', "X-CSRF-Token: $csrf", 'Origin: ' . parse_url($base, PHP_URL_SCHEME) . '://' . parse_url($base, PHP_URL_HOST)]]);
        return (string)curl_exec($ch);
    };
    $from = date('Y-m-d', strtotime('-1 day')); $to = date('Y-m-d', strtotime('+5 days'));
    $page = fn(int $aid) => fetch("$base/api/calendar/get_events.php?start=$from&end=$to", [$forge($aid)]);

    echo "\nThe Calendar page\n" . str_repeat('=', 60) . "\n";
    $body = $page($narrow);
    check('an analyst of the Default company: the other company\'s contract event is left out (without the rule: shown)', !str_contains($body, 'secret contract') && str_contains($body, 'team lunch'), substr($body, 0, 200));
    $one = fetch("$base/api/calendar/get_event.php?id=$secretEv", [$forge($narrow)]);
    check('...and opening it by id says not found', !str_contains($one, 'secret contract'), substr($one, 0, 200));
    $r = $post('api/calendar/save_event.php', $narrow, ['id' => $secretEv, 'title' => "$tag renamed", 'start_datetime' => date('Y-m-d 09:00:00', strtotime('+1 day')), 'end_datetime' => date('Y-m-d 10:00:00', strtotime('+1 day'))]);
    $title = $conn->query("SELECT title FROM calendar_events WHERE id = $secretEv")->fetchColumn();
    check('...nor can they edit it by id (without the rule: renamed)', $title === "$tag renewal of the secret contract", $r);
    $r = $post('api/calendar/delete_event.php', $narrow, ['id' => $secretEv]);
    check('...nor delete it', (bool)$conn->query("SELECT COUNT(*) FROM calendar_events WHERE id = $secretEv")->fetchColumn(), $r);
    $r = $post('api/calendar/save_event.php', $narrow, ['id' => $plainEv, 'title' => "$tag team lunch moved", 'start_datetime' => date('Y-m-d 12:00:00', strtotime('+1 day')), 'end_datetime' => date('Y-m-d 13:00:00', strtotime('+1 day'))]);
    check('an event with no contract they can still edit (positive control)', str_contains((string)$conn->query("SELECT title FROM calendar_events WHERE id = $plainEv")->fetchColumn(), 'moved'), $r);
    $body = $page($wide);
    check('POSITIVE CONTROL: an analyst of every company sees both', str_contains($body, 'secret contract') && str_contains($body, 'team lunch'), substr($body, 0, 200));

    echo "\nThe subscription feed\n" . str_repeat('=', 60) . "\n";
    $tok = bin2hex(random_bytes(16));
    $conn->prepare("INSERT INTO user_preferences (analyst_id, preference_key, preference_value) VALUES (?, 'calendar_feed_token', ?)")->execute([$narrow, $tok]);
    $ics = fetch("$base/api/calendar/feed.php?token=$tok");
    check('the feed leaves it out too', str_contains($ics, 'team lunch') && !str_contains($ics, 'secret contract'), substr($ics, 0, 200));

    echo "\nThe REST API\n" . str_repeat('=', 60) . "\n";
    $k = 'fitsm_' . bin2hex(random_bytes(24));
    $conn->prepare('INSERT INTO api_keys (name, key_prefix, key_hash, analyst_id, permissions, company_ids, created_datetime) VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())')
         ->execute(['ZZ cs key', substr($k, 0, 12), hash('sha256', $k), $wide, json_encode(['calendar_events' => ['read']]), json_encode([$default])]);
    $made['keys'][] = (int)$conn->lastInsertId();
    $auth = ['Authorization: Bearer ' . $k];
    $list = fetch("$base/api/v1/index.php?path=" . rawurlencode('/calendar/events') . "&from={$from}T00:00:00&to={$to}T00:00:00&per_page=100", $auth);
    check('a key limited to the Default company: the list leaves it out', str_contains($list, 'team lunch') && !str_contains($list, 'secret contract'), substr($list, 0, 200));
    $one = fetch("$base/api/v1/index.php?path=" . rawurlencode("/calendar/events/$secretEv"), $auth);
    check('...and getting it by id is not found', !str_contains($one, 'secret contract'), substr($one, 0, 200));

    echo "\nWatchtower's calendar card\n" . str_repeat('=', 60) . "\n";
    $conn->prepare("INSERT INTO contracts (contract_number, title, tenant_id) VALUES (?, ?, ?)")->execute(["$tag-2", "$tag home contract", $default]);
    $homeContract = $made['contract2'] = (int)$conn->lastInsertId();
    $today = function (string $title, int $cid) use ($conn, $narrow, &$made): int {
        $conn->prepare("INSERT INTO calendar_events (title, start_datetime, end_datetime, all_day, contract_id, created_by) VALUES (?, CONCAT(CURDATE(), ' 00:00:00'), NULL, 1, ?, ?)")
             ->execute([$title, $cid, $narrow]);
        return $made['events'][] = (int)$conn->lastInsertId();
    };
    $today("$tag today secret-contract", $contract);
    $today("$tag today home-contract", $homeContract);
    $wt = fn(int $aid) => fetch("$base/api/watchtower/get_dashboard.php", [$forge($aid)]);
    $body = $wt($narrow);
    check('an analyst of the Default company: the other company\'s contract event is not on Watchtower (before: listed)', !str_contains($body, 'today secret-contract') && str_contains($body, 'today home-contract'), substr($body, 0, 200));
    $body = $wt($wide);
    check('POSITIVE CONTROL: an analyst of every company sees both there', str_contains($body, 'today secret-contract') && str_contains($body, 'today home-contract'), substr($body, 0, 200));

    echo "\nContracts -> Settings: only people with Contracts see contract events\n" . str_repeat('=', 60) . "\n";
    $was = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'contracts_calendar_contracts_only'")->fetchColumn();
    $made['setting'] = $was === false ? null : (string)$was;
    $made['setting_touched'] = true;
    $wtWas = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'contracts_notice_watchtower'")->fetchColumn();
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_tenants, can_access_all_modules) VALUES (?, 'x', 'ZZ admin', ?, 1, 1, 1, 1)")
         ->execute([$tag . 'admin', "$tag.admin@example.invalid"]);
    $adminId = $made['analysts'][] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_tenants, can_access_all_modules) VALUES (?, 'x', 'ZZ calendar only', ?, 1, 0, 1, 0)")
         ->execute([$tag . 'calonly', "$tag.calonly@example.invalid"]);
    $calOnly = $made['analysts'][] = (int)$conn->lastInsertId();
    foreach (['calendar', 'watchtower'] as $m) $conn->prepare("INSERT INTO analyst_modules (analyst_id, module_key) VALUES (?, ?)")->execute([$calOnly, $m]);
    $made['modules'][] = $calOnly;

    $body = $page($calOnly);
    check('switched off (the default): Calendar without Contracts still sees its companies\' contract events', str_contains($body, 'today home-contract') && str_contains($body, 'team lunch'), substr($body, 0, 200));
    $r = $post('api/contracts/notice_settings.php', $adminId, ['calendar_contracts_only' => 1]);
    check('saved through Contracts -> Settings', (json_decode($r, true)['calendar_contracts_only'] ?? null) === true, $r);
    check('...and saving it alone leaves the Watchtower tick as it was', $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'contracts_notice_watchtower'")->fetchColumn() === $wtWas);
    $body = $page($calOnly);
    check('switched on: Calendar without Contracts no longer sees contract events', !str_contains($body, 'home-contract') && !str_contains($body, 'secret contract') && str_contains($body, 'team lunch'), substr($body, 0, 200));
    $body = $wt($calOnly);
    check('...nor on Watchtower', !str_contains($body, 'home-contract') && !str_contains($body, 'secret-contract'), substr($body, 0, 200));
    $tok2 = bin2hex(random_bytes(16));
    $conn->prepare("INSERT INTO user_preferences (analyst_id, preference_key, preference_value) VALUES (?, 'calendar_feed_token', ?)")->execute([$calOnly, $tok2]);
    $ics = fetch("$base/api/calendar/feed.php?token=$tok2");
    check('...nor in the feed', str_contains($ics, 'team lunch') && !str_contains($ics, 'home-contract'), substr($ics, 0, 200));
    $body = $page($wide);
    check('POSITIVE CONTROL: an analyst with Contracts still sees them', str_contains($body, 'today home-contract') && str_contains($body, 'secret contract'), substr($body, 0, 200));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($made['sessions'] as $f) @unlink($f);
    if (!empty($made['setting_touched'])) {
        $conn->exec("DELETE FROM system_settings WHERE setting_key = 'contracts_calendar_contracts_only'");
        if ($made['setting'] !== null) $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('contracts_calendar_contracts_only', ?)")->execute([$made['setting']]);
    }
    foreach ($made['modules'] ?? [] as $id) $conn->prepare("DELETE FROM analyst_modules WHERE analyst_id = ?")->execute([$id]);
    foreach ($made['keys'] as $id) $conn->prepare("DELETE FROM api_keys WHERE id = ?")->execute([$id]);
    foreach ($made['events'] as $id) $conn->prepare("DELETE FROM calendar_events WHERE id = ?")->execute([$id]);
    foreach ($made['analysts'] as $id) {
        foreach (['analyst_tenant_access', 'user_preferences', 'analyst_sessions'] as $t) $conn->prepare("DELETE FROM $t WHERE analyst_id = ?")->execute([$id]);
        $conn->prepare("DELETE FROM analysts WHERE id = ?")->execute([$id]);
    }
    if ($made['contract']) $conn->prepare("DELETE FROM contracts WHERE id = ?")->execute([$made['contract']]);
    if (!empty($made['contract2'])) $conn->prepare("DELETE FROM contracts WHERE id = ?")->execute([$made['contract2']]);
    if ($made['tenant']) $conn->prepare("DELETE FROM tenants WHERE id = ?")->execute([$made['tenant']]);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
