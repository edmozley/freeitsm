<?php
/* 🔴 NEVER OVER THE WEB. See tests/web-exposure-guard.php. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Observers on a cost centre in the export, the import and the REST API (31 Dec 2026) -
 * so a long observer list can be kept up to date from a spreadsheet or another system.
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_TEST_URL=http://localhost/freeitsm-prtest php tests/cost-centre-observers-import-api.php
 *
 * CostCentresService::sync() with an `observers` key (the import and POST /cost-centres/sync):
 *   - "A; B" sets both; the same list again is unchanged; no key leaves them; blank clears them;
 *   - a name with a comma in it is one group (split on ; only);
 *   - an unknown name refuses the WHOLE sync and writes nothing;
 *   - a switched-off group may stay where it already observes, but cannot be added;
 *   - a code new in the same list gets its observers.
 * Over HTTP (with FREEITSM_TEST_URL): the export's Observers column, an import that sets
 * them, and the REST API - GET shows them, PATCH by name and by id, a bad name is 422 and
 * changes nothing, POST creates with them, the sync sets them, and the observe-all list
 * (a company-limited key may not change it).
 * ZZOBX rows, deleted in finally; the observe-all setting put back.
 */
chdir(__DIR__ . '/..');
$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = ''): void { global $pass, $fail; echo ($ok ? '  [PASS] ' : '  [FAIL] ') . $what . ($ok || $detail === '' ? '' : "  <- $detail") . "\n"; $ok ? $pass++ : $fail++; }

$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected) { echo "(skipped: set FREEITSM_TEST_DATABASE)\n"; exit(0); }
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/services/cost_centres.php';
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: config.php does not use $expected)\n"; exit(0); }
if (!CostCentresService::observersReady($conn)) { echo "(skipped: run Database Verification first)\n"; exit(1); }

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_admin = 1 AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
$_SESSION = ['analyst_id' => $admin, 'analyst_name' => 'ZZOBX', 'is_admin' => 1];
$actor = ActorContext::fromSession($conn);
$tenant = (int)getDefaultTenantId($conn);
$tag = strtoupper(bin2hex(random_bytes(2)));
$groups = []; $keys = []; $otherTenant = 0;
$settingBefore = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'cost_centre_observe_all_groups'")->fetchColumn();
$code = fn(string $c) => "ZZOBX-$c-$tag";
$ccId = function (string $c) use ($conn, $tenant, $code) { $st = $conn->prepare("SELECT id FROM cost_centres WHERE tenant_id = ? AND code = ?"); $st->execute([$tenant, $code($c)]); return (int)$st->fetchColumn(); };
$obsOf = function (int $id) use ($conn) { $ids = array_column(CostCentresService::observers($conn, [$id])[$id] ?? [], 'id'); sort($ids); return $ids; };
$sorted = function (array $a) { sort($a); return $a; };

try {
    $group = function (string $name, int $active = 1) use ($conn, &$groups) {
        $conn->prepare("INSERT INTO knowledge_user_groups (name, is_active) VALUES (?, ?)")->execute([$name, $active]);
        return $groups[] = (int)$conn->lastInsertId();
    };
    $nResearch = "ZZOBX Research $tag"; $nFunding = "ZZOBX Funding $tag"; $nComma = "ZZOBX Research, Teaching $tag"; $nOld = "ZZOBX Old $tag"; $nControl = "ZZOBX Controlling $tag";
    $gResearch = $group($nResearch); $gFunding = $group($nFunding); $gComma = $group($nComma); $gOld = $group($nOld, 0); $gControl = $group($nControl);

    $sync = fn(array $rows) => CostCentresService::sync($conn, $actor, $tenant, $rows);
    echo "\nThe sync (import and POST /cost-centres/sync)\n";
    $r = $sync([['code' => $code('A'), 'name' => 'ZZOBX A', 'observers' => "$nResearch; " . strtolower($nFunding)]]);
    $a = $ccId('A');
    check('a new code gets its observers, names matched ignoring capitals', $r['applied'] && $obsOf($a) === $sorted([$gResearch, $gFunding]), json_encode([$r['errors'], $obsOf($a)]));
    $r = $sync([['code' => $code('A'), 'observers' => "$nFunding;$nResearch"]]);
    check('the same list again (any order) is unchanged', ($r['counts']['unchanged'] ?? 0) === 1, json_encode($r['rows']));
    $r = $sync([['code' => $code('A'), 'name' => 'ZZOBX A renamed']]);
    check('no observers key leaves them as they are', $obsOf($a) === $sorted([$gResearch, $gFunding]), json_encode($obsOf($a)));
    $r = $sync([['code' => $code('A'), 'observers' => $nComma]]);
    check('a group with a comma in its name is ONE group (split on ; only)', $obsOf($a) === [$gComma] && in_array('observers', $r['rows'][0]['changes'] ?? [], true), json_encode([$r['errors'], $obsOf($a)]));
    $r = $sync([['code' => $code('A'), 'observers' => '']]);
    check('a blank Observers cell clears them', $r['applied'] && $obsOf($a) === [], json_encode($obsOf($a)));

    $sync([['code' => $code('A'), 'observers' => $nResearch]]);
    $r = $sync([['code' => $code('B'), 'name' => 'ZZOBX B', 'observers' => $nFunding], ['code' => $code('A'), 'observers' => "$nResearch; ZZOBX Nobody $tag"]]);
    check('an unknown group name refuses the whole sync, with its line', !$r['applied'] && ($r['errors'][0]['line'] ?? 0) === 2 && stripos($r['errors'][0]['message'] ?? '', 'No People group is called') !== false, json_encode($r['errors']));
    check('...and nothing was written (no B, A unchanged)', $ccId('B') === 0 && $obsOf($a) === [$gResearch]);

    $r = $sync([['code' => $code('A'), 'observers' => "$nResearch; $nOld"]]);
    check('a switched-off group cannot be added', !$r['applied'] && stripos($r['errors'][0]['message'] ?? '', 'switched off') !== false, json_encode($r['errors']));
    $conn->prepare("INSERT INTO cost_centre_observers (cost_centre_id, group_id) VALUES (?, ?)")->execute([$a, $gOld]);
    $r = $sync([['code' => $code('A'), 'observers' => "$nResearch; $nOld"]]);
    check('...but one already there may stay (re-importing an export changes nothing)', $r['applied'] && ($r['counts']['unchanged'] ?? 0) === 1 && $obsOf($a) === $sorted([$gResearch, $gOld]), json_encode([$r['errors'], $r['counts']]));
    $r = CostCentresService::sync($conn, $actor, $tenant, [['code' => $code('A'), 'observers' => $nFunding]], ['dry_run' => true]);
    check('a dry run reports the change and writes nothing', !$r['applied'] && in_array('observers', $r['rows'][0]['changes'] ?? [], true) && $obsOf($a) === $sorted([$gResearch, $gOld]));

    $base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
    if ($base === '') { echo "\n(HTTP checks skipped: set FREEITSM_TEST_URL)\n"; }
    else {
        echo "\nExport and import (System -> Cost Centres)\n";
        $sessDir = rtrim((string)(getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp'), '/');
        $sid = 'zzobx' . bin2hex(random_bytes(6)); $tok = bin2hex(random_bytes(32));
        file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $admin . ';analyst_name|s:5:"ZZOBX";is_admin|i:1;csrf_token|s:64:"' . $tok . '";');
        $web = function (string $q, $post = null) use ($base, $sid, $tok) {
            $ch = curl_init("$base/api/system/cost_centres.php$q");
            $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_HTTPHEADER => ['X-CSRF-Token: ' . $tok], CURLOPT_TIMEOUT => 30];
            if ($post !== null) $o[CURLOPT_POSTFIELDS] = $post;
            curl_setopt_array($ch, $o);
            return (string)curl_exec($ch);
        };
        $csv = $web('?action=export&format=csv&company_id=' . $tenant);
        $lines = array_values(array_filter(preg_split('/\r?\n/', ltrim($csv, "\xEF\xBB\xBF"))));
        $head = str_getcsv($lines[0] ?? '', ',', '"', '\\');
        $rowA = null;
        foreach ($lines as $l) { $c = str_getcsv($l, ',', '"', '\\'); if (($c[0] ?? '') === $code('A')) $rowA = $c; }
        $col = array_search('Observers', $head, true);
        check('the export has an Observers column', $col !== false, json_encode($head));
        check('...listing the groups by name, "; " between them', $col !== false && $rowA && ($rowA[$col] ?? '') === implode('; ', [$nOld, $nResearch]), json_encode($rowA));

        $file = tempnam(sys_get_temp_dir(), 'zzobx') . '.csv';
        file_put_contents($file, "Code,Name,Observers\n" . $code('A') . ",ZZOBX A,\"$nFunding; $nComma\"\n" . $code('C') . ",ZZOBX C,$nResearch\n");
        $imp = json_decode($web('', ['action' => 'import', 'company_id' => $tenant, 'apply' => '1', 'file' => new CURLFile($file, 'text/csv', 'observers.csv')]), true) ?: [];
        @unlink($file);
        check('an import with an Observers column sets them', !empty($imp['success']) && !empty($imp['report']['applied']) && $obsOf($a) === $sorted([$gFunding, $gComma]) && $obsOf($ccId('C')) === [$gResearch], json_encode([$imp['report']['errors'] ?? $imp, $obsOf($a)]));
        check('...and the column is recognised as observers', in_array('observers', $imp['columns'] ?? [], true), json_encode($imp['columns'] ?? null));
        @unlink("$sessDir/sess_$sid");

        echo "\nThe REST API\n";
        $conn->prepare('INSERT INTO tenants (name, slug) VALUES (?, ?)')->execute(["ZZOBX co $tag", strtolower("zzobx-$tag")]);
        $otherTenant = (int)$conn->lastInsertId();   // two companies, so a company-limited key means something
        $mkKey = function (?array $companies) use ($conn, $admin, $tag, &$keys) {
            $key = 'fitsm_' . bin2hex(random_bytes(24));
            $conn->prepare('INSERT INTO api_keys (name, key_prefix, key_hash, analyst_id, permissions, company_ids, created_datetime) VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())')
                 ->execute(["ZZOBX $tag", substr($key, 0, 12), hash('sha256', $key), $admin, json_encode(['cost_centres' => ['read', 'create', 'update']]), $companies === null ? null : json_encode($companies)]);
            $keys[] = (int)$conn->lastInsertId();
            return $key;
        };
        $allKey = $mkKey(null); $oneKey = $mkKey([$tenant]);
        $api = function (string $method, string $path, ?array $json = null, ?string $key = null) use ($base, $allKey) {
            [$p, $qs] = array_pad(explode('?', $path, 2), 2, '');
            $ch = curl_init("$base/api/v1/index.php?path=" . rawurlencode($p) . ($qs !== '' ? "&$qs" : ''));
            $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . ($key ?? $allKey), 'Content-Type: application/json']];
            if ($json !== null) $o[CURLOPT_POSTFIELDS] = json_encode($json);
            curl_setopt_array($ch, $o);
            $body = json_decode((string)curl_exec($ch), true) ?: [];
            return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), $body];
        };
        [$st, $b] = $api('GET', "/cost-centres/$a");
        check('GET /cost-centres/{id} lists the observers by id and name', $st === 200 && array_column($b['data']['observers'] ?? [], 'name') === $sorted([$nFunding, $nComma]) && is_int($b['data']['observers'][0]['id'] ?? null), json_encode([$st, $b['data']['observers'] ?? $b]));
        [$st, $b] = $api('GET', '/cost-centres?q=' . rawurlencode("ZZOBX-A-$tag"));
        check('the list carries them too', $st === 200 && count($b['data'][0]['observers'] ?? []) === 2, json_encode([$st, $b['data'][0]['observers'] ?? $b]));
        [$st, $b] = $api('PATCH', "/cost-centres/$a", ['observers' => [$nResearch]]);
        check('PATCH observers by name replaces the list', $st === 200 && $obsOf($a) === [$gResearch] && ($b['data']['observers'][0]['id'] ?? 0) === $gResearch, json_encode([$st, $b]));
        [$st, $b] = $api('PATCH', "/cost-centres/$a", ['observer_group_ids' => [$gFunding, $gResearch]]);
        check('PATCH observer_group_ids by id', $st === 200 && $obsOf($a) === $sorted([$gFunding, $gResearch]), json_encode([$st, $b]));
        [$st, $b] = $api('PATCH', "/cost-centres/$a", ['name' => 'ZZOBX should not stick', 'observers' => ["ZZOBX Nobody $tag"]]);
        $nameNow = $conn->query("SELECT name FROM cost_centres WHERE id = $a")->fetchColumn();
        check('a bad group name is 422 and changes nothing (not even the name)', $st === 422 && $nameNow !== 'ZZOBX should not stick' && $obsOf($a) === $sorted([$gFunding, $gResearch]), json_encode([$st, $nameNow, $b['error'] ?? $b]));
        [$st, $b] = $api('PATCH', "/cost-centres/$a", ['observers' => []]);
        check('observers [] clears them', $st === 200 && $obsOf($a) === []);
        [$st, $b] = $api('POST', '/cost-centres', ['code' => $code('D'), 'name' => 'ZZOBX D', 'observers' => [$nControl]]);
        check('POST /cost-centres creates with observers', $st === 201 && $obsOf((int)($b['data']['id'] ?? 0)) === [$gControl], json_encode([$st, $b]));
        [$st, $b] = $api('POST', '/cost-centres/sync', ['company_id' => $tenant, 'cost_centres' => [['code' => $code('A'), 'observers' => [$nResearch, $nComma]], ['code' => $code('C'), 'observers' => "$nFunding; $nControl"]]]);
        check('POST /cost-centres/sync sets them (array or "A; B")', $st === 200 && $obsOf($a) === $sorted([$gResearch, $gComma]) && $obsOf($ccId('C')) === $sorted([$gFunding, $gControl]), json_encode([$st, $b]));

        echo "\nGroups who observe every cost centre\n";
        [$st, $b] = $api('PUT', '/cost-centres/observe-all', ['groups' => [$nControl]]);
        check('PUT /cost-centres/observe-all sets them by name', $st === 200 && CostCentresService::observeAllGroups($conn) === [$gControl] && ($b['data']['groups'][0]['name'] ?? '') === $nControl, json_encode([$st, $b]));
        [$st, $b] = $api('GET', '/cost-centres/observe-all');
        check('GET /cost-centres/observe-all lists them', $st === 200 && array_column($b['data']['groups'] ?? [], 'id') === [$gControl], json_encode([$st, $b]));
        [$st, $b] = $api('PUT', '/cost-centres/observe-all', ['groups' => []], $oneKey);
        check('a key limited to some companies may not change them (403)', $st === 403 && CostCentresService::observeAllGroups($conn) === [$gControl], json_encode([$st, $b['error'] ?? $b]));
        [$st, $b] = $api('PUT', '/cost-centres/observe-all', ['groups' => ["ZZOBX Nobody $tag"]]);
        check('an unknown name is 422 and the list is kept', $st === 422 && CostCentresService::observeAllGroups($conn) === [$gControl], json_encode([$st, $b['error'] ?? $b]));
        [$st, $b] = $api('PUT', '/cost-centres/observe-all', ['groups' => []]);
        check('[] clears them', $st === 200 && CostCentresService::observeAllGroups($conn) === []);
    }
} finally {
    $ids = $conn->query("SELECT id FROM cost_centres WHERE code LIKE 'ZZOBX-%'")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $id) $conn->exec("DELETE FROM cost_centre_observers WHERE cost_centre_id = " . (int)$id);
    $conn->exec("DELETE FROM cost_centres WHERE code LIKE 'ZZOBX-%'");
    foreach ($groups as $g) { $conn->exec("DELETE FROM cost_centre_observers WHERE group_id = " . (int)$g); $conn->exec("DELETE FROM knowledge_user_groups WHERE id = " . (int)$g); }
    foreach ($keys as $k) $conn->exec("DELETE FROM api_keys WHERE id = " . (int)$k);
    if ($otherTenant) $conn->exec("DELETE FROM tenants WHERE id = " . (int)$otherTenant);
    if ($settingBefore === false) $conn->exec("DELETE FROM system_settings WHERE setting_key = 'cost_centre_observe_all_groups'");
    else $conn->prepare("UPDATE system_settings SET setting_value = ? WHERE setting_key = 'cost_centre_observe_all_groups'")->execute([$settingBefore]);
    $left = (int)$conn->query("SELECT COUNT(*) FROM cost_centres WHERE code LIKE 'ZZOBX-%'")->fetchColumn() + (int)$conn->query("SELECT COUNT(*) FROM knowledge_user_groups WHERE name LIKE 'ZZOBX %'")->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM api_keys WHERE name LIKE 'ZZOBX %'")->fetchColumn();
    check('cleaned up', $left === 0, "$left left");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
