<?php
/* 🔴 NEVER OVER THE WEB - it writes to the database. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * MCP expansion Wave 1 - Software (wiki MCP-Expansion-Design): licence_status and
 * who_uses, over SoftwareSeats::licenceStatus() / forLicence() / machinesFor() - and the
 * Software screens' machine lists, which now share machinesFor(): every machine is
 * COUNTED, only the reader's companies' machines are NAMED (they used to name every
 * company's).
 *
 *   FREEITSM_TEST_DATABASE=<test db> FREEITSM_TEST_URL=http://localhost/<install> php tests/mcp-software-tools.php
 *
 * Two ZZ companies made FIRST (isMultiTenant() is cached for the run), ZZ analysts, a ZZ
 * application on a machine in each company, a ZZ licence with seats; all removed after.
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/tenancy.php';
require_once 'includes/mcp/tools.php';
require_once 'includes/services/software_seats.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    echo ($cond ? '  ok   ' : '  FAIL ') . $what . ($cond || $detail === '' ? '' : "  <- " . substr($detail, 0, 400)) . "\n";
    $cond ? $pass++ : $fail++;
}

$expected = getenv('FREEITSM_TEST_DATABASE');
$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: set FREEITSM_TEST_DATABASE to this install's database)\n"; exit(0); }

$tag = 'ZZMS' . strtoupper(bin2hex(random_bytes(2)));
$made = ['tenants' => [], 'analysts' => [], 'assets' => [], 'users' => [], 'apps' => [], 'licences' => []];
$sessions = [];
try {
    foreach (['A', 'B'] as $c) {
        $conn->prepare("INSERT INTO tenants (name, slug) VALUES (?, ?)")->execute(["$tag Company $c", strtolower("$tag-$c")]);
        $made['tenants'][$c] = (int)$conn->lastInsertId();
    }
    [$A, $B] = [$made['tenants']['A'], $made['tenants']['B']];
    ok('the install is multi-company for the run', isMultiTenant($conn));

    $mk = function (string $who, int $allTenants) use ($conn, $tag, &$made): int {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants, created_datetime)
                        VALUES (?, '!', ?, ?, 1, 0, 1, ?, UTC_TIMESTAMP())")->execute(["$tag$who", "ZZ $who", strtolower("$tag$who@example.invalid"), $allTenants]);
        return $made['analysts'][$who] = (int)$conn->lastInsertId();
    };
    $full  = $mk('full', 1);
    $onlyA = $mk('onlya', 0);
    $conn->prepare("INSERT INTO analyst_tenant_access (analyst_id, tenant_id, created_datetime) VALUES (?, ?, UTC_TIMESTAMP())")->execute([$onlyA, $A]);

    $conn->prepare("INSERT INTO software_inventory_apps (display_name, publisher) VALUES (?, 'ZZ Publisher')")->execute(["$tag Drawing App"]);
    $app = $made['apps'][] = (int)$conn->lastInsertId();
    foreach (['A' => $A, 'B' => $B] as $c => $tid) {
        $conn->prepare("INSERT INTO assets (hostname, tenant_id) VALUES (?, ?)")->execute(["$tag-PC-$c", $tid]);
        $made['assets'][$c] = (int)$conn->lastInsertId();
        $conn->prepare("INSERT INTO software_inventory_detail (host_id, app_id, display_version, last_seen) VALUES (?, ?, ?, UTC_TIMESTAMP())")->execute([$made['assets'][$c], $app, $c === 'A' ? '2.0' : '1.0']);
        $conn->prepare("INSERT INTO users (email, display_name, tenant_id, is_active, created_at) VALUES (?, ?, ?, 1, UTC_TIMESTAMP())")->execute([strtolower("$tag.$c@example.invalid"), "$tag Person $c", $tid]);
        $made['users'][$c] = (int)$conn->lastInsertId();
    }
    $conn->prepare("INSERT INTO software_licences (app_id, licence_type, quantity, renewal_date, status, created_by, created_at) VALUES (?, 'Per User', 1, ?, 'Active', ?, UTC_TIMESTAMP())")
         ->execute([$app, gmdate('Y-m-d', strtotime('+20 days')), $full]);
    $lic = $made['licences'][] = (int)$conn->lastInsertId();
    foreach (['A', 'B'] as $c) {
        $conn->prepare("INSERT INTO software_licence_assignments (licence_id, user_id, assigned_by_analyst_id, assigned_datetime) VALUES (?, ?, ?, UTC_TIMESTAMP())")->execute([$lic, $made['users'][$c], $full]);
    }

    echo "\nThe service: counted, not named\n";
    $m = SoftwareSeats::machinesFor($conn, ['analyst_id' => $onlyA, 'company_scope' => null], $app);
    ok('company A analyst: the A machine is named', in_array("$tag-PC-A", array_column($m['rows'], 'hostname'), true));
    ok('company A analyst: the B machine is not named', !in_array("$tag-PC-B", array_column($m['rows'], 'hostname'), true));
    ok('...but counted as hidden', $m['hidden'] === 1, (string)$m['hidden']);
    $m = SoftwareSeats::machinesFor($conn, ['analyst_id' => $full, 'company_scope' => null], $app);
    ok('POSITIVE CONTROL: all-companies analyst: both named, none hidden', count($m['rows']) === 2 && $m['hidden'] === 0);
    $m = SoftwareSeats::machinesFor($conn, ['analyst_id' => $full, 'company_scope' => [$A]], $app);
    ok('a key narrowed to A: the B machine is hidden', $m['hidden'] === 1 && count($m['rows']) === 1);
    $m = SoftwareSeats::machinesFor($conn, ['analyst_id' => $onlyA, 'company_scope' => [$A, $B]], $app);
    ok('a key naming A and B for an A-only analyst: still hidden (narrow, never widen)', $m['hidden'] === 1 && count($m['rows']) === 1);
    ok('by version: 2.0 is only the A machine', count(SoftwareSeats::machinesFor($conn, ['analyst_id' => $full, 'company_scope' => null], $app, '2.0')['rows']) === 1);

    echo "\nlicence_status\n";
    $r = mcpToolLicenceStatus($conn, ['app' => "$tag Drawing"], $full, []);
    ok('used of bought, and over', str_contains($r, '2 of 1 seats used - OVER by 1'), $r);
    ok('the renewal date', str_contains($r, 'renews'), $r);
    ok('over_only finds it', str_contains(mcpToolLicenceStatus($conn, ['app' => "$tag Drawing", 'over_only' => true], $full, []), "$tag Drawing App"));
    ok('renewing within 30 days finds it', str_contains(mcpToolLicenceStatus($conn, ['app' => "$tag Drawing", 'renewing_within' => 30], $full, []), "$tag Drawing App"));
    ok('renewing within 10 days does not', !str_contains(mcpToolLicenceStatus($conn, ['app' => "$tag Drawing", 'renewing_within' => 10], $full, []), "$tag Drawing App"));
    ok('names nobody', !str_contains($r, "$tag Person"), $r);
    ok('offered to a company-limited key (install-wide, names nobody)', mcpToolAllowed($conn, ['analyst_id' => $full, 'company_scope' => [$A], 'permissions' => ['mcp' => ['read']]], mcpTools()['licence_status']));

    echo "\nwho_uses\n";
    $r = mcpToolWhoUses($conn, ['app' => "$tag Drawing App"], $full, ['company_scope' => null]);
    ok('all-companies analyst: both seat holders named', str_contains($r, "$tag Person A") && str_contains($r, "$tag Person B"), $r);
    ok('...and both machines', str_contains($r, "$tag-PC-A") && str_contains($r, "$tag-PC-B"), $r);
    $r = mcpToolWhoUses($conn, ['app' => "$tag Drawing App"], $onlyA, ['company_scope' => [$A]]);
    ok('company A analyst: the B person is not named', !str_contains($r, "$tag Person B") && str_contains($r, "$tag Person A"), $r);
    ok('...nor the B machine', !str_contains($r, "$tag-PC-B") && str_contains($r, "$tag-PC-A"), $r);
    ok('...both are counted', substr_count($r, 'in companies you cannot see') === 2 && str_contains($r, 'Installed on 2 machines'), $r);
    ok('an unknown application: says so', str_contains(mcpToolWhoUses($conn, ['app' => "$tag Nothing Like It"], $full, []), "can't find"));
    ok('not offered to a key narrowed below its analyst', !mcpToolAllowed($conn, ['analyst_id' => $full, 'company_scope' => [$A], 'permissions' => ['mcp' => ['read']]], mcpTools()['who_uses']));

    echo "\nThe Software screens share the rule\n";
    if ($base === '') {
        echo "  (skipped: set FREEITSM_TEST_URL)\n";
    } else {
        $sid = 'zzms' . bin2hex(random_bytes(6));
        $dir = rtrim((string)(getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp'), '/');
        file_put_contents("$dir/sess_$sid", 'analyst_id|i:' . $onlyA . ';analyst_name|s:2:"ZZ";is_admin|i:0;');
        $sessions[] = "$dir/sess_$sid";
        $get = function (string $path) use ($base, $sid): array {
            $ch = curl_init("$base/api/software/$path");
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => ["Cookie: PHPSESSID=$sid"]]);
            return json_decode((string)curl_exec($ch), true) ?: [];
        };
        $d = $get("get_app_machines.php?app_id=$app");
        $hosts = array_column($d['machines'] ?? [], 'hostname');
        ok('the app\'s machine list: A named, B not', in_array("$tag-PC-A", $hosts, true) && !in_array("$tag-PC-B", $hosts, true), json_encode($d));
        ok('...and B counted as hidden', (int)($d['hidden'] ?? -1) === 1, json_encode($d));
        $w = (int)$conn->query("SELECT id FROM software_dashboard_widgets ORDER BY id LIMIT 1")->fetchColumn();
        if ($w) {
            $d = $get("get_software_drilldown.php?widget_id=$w&app_id=$app");
            $hosts = array_column($d['rows'] ?? [], 'hostname');
            ok('the dashboard drill-down: A named, B not, B counted', in_array("$tag-PC-A", $hosts, true) && !in_array("$tag-PC-B", $hosts, true) && (int)($d['hidden'] ?? -1) === 1, json_encode($d));
        } else {
            echo "  (drill-down skipped: no dashboard widget on this install)\n";
        }
    }
} catch (Throwable $e) {
    ok('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($sessions as $f) @unlink($f);
    foreach ($made['licences'] as $id) { $conn->prepare("DELETE FROM software_licence_assignments WHERE licence_id = ?")->execute([$id]); $conn->prepare("DELETE FROM software_licences WHERE id = ?")->execute([$id]); }
    foreach ($made['apps'] as $id) { $conn->prepare("DELETE FROM software_inventory_detail WHERE app_id = ?")->execute([$id]); $conn->prepare("DELETE FROM software_inventory_apps WHERE id = ?")->execute([$id]); }
    foreach ($made['assets'] as $id) $conn->prepare("DELETE FROM assets WHERE id = ?")->execute([$id]);
    foreach ($made['users'] as $id) $conn->prepare("DELETE FROM users WHERE id = ?")->execute([$id]);
    foreach ($made['analysts'] as $id) { $conn->prepare("DELETE FROM analyst_tenant_access WHERE analyst_id = ?")->execute([$id]); $conn->prepare("DELETE FROM analysts WHERE id = ?")->execute([$id]); }
    foreach ($made['tenants'] as $id) { try { $conn->prepare("DELETE FROM tenants WHERE id = ?")->execute([$id]); } catch (Throwable $e) { echo "  (company $id left: " . $e->getMessage() . ")\n"; } }
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
