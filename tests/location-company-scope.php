<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Which locations a company may see - the one rule, everywhere (includes/asset_locations.php).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<that install> php tests/location-company-scope.php
 *
 * The rule (decided 26 Dec 2026): a location with no company belongs to the Default company
 * only; a location marked Shared is every company's. So company B never sees the Default
 * company's private sites - not in a list, not as a parent in a path, not accepted for its
 * records, not resolved by name on import, not named on an older record that points there,
 * not in a search, a report or the reporting views - while it does see its own and the
 * shared ones, and the Default company keeps its full paths (the controls).
 *
 * Makes a ZZ company B (the install becomes multi-company for the run), locations, assets
 * and an API key; all removed in finally.
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/service_context.php';
require_once 'includes/asset_locations.php';
require_once 'includes/record_locations.php';
require_once 'includes/cmdb_record_refs.php';
require_once 'includes/services/assets.php';
require_once 'includes/services/asset_import.php';
require_once 'includes/services/forms.php';

$expected = getenv('FREEITSM_TEST_DATABASE');
$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if (!$expected || !$base) { echo "(skipped: set FREEITSM_TEST_DATABASE and FREEITSM_TEST_URL)\n"; exit(0); }
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: config.php does not use $expected)\n"; exit(0); }
if (!assetLocationsSharedReady($conn)) { echo "(skipped: run Database Verification first)\n"; exit(0); }

$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  [PASS] $what\n"; }
    else     { $fail++; echo "  [FAIL] $what" . ($detail !== '' ? " - " . substr($detail, 0, 300) : '') . "\n"; }
}
$tag = 'ZZLOC' . bin2hex(random_bytes(3));
$made = ['tenants' => [], 'locations' => [], 'assets' => [], 'keys' => [], 'analysts' => [], 'sessions' => []];
$sessDir = rtrim(getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp', '/');
try {
    $default = getDefaultTenantId($conn);
    $conn->prepare("INSERT INTO tenants (name) VALUES (?)")->execute(["$tag B"]);
    $B = $made['tenants'][] = (int)$conn->lastInsertId();
    $loc = function (string $name, ?int $tenant, int $shared, ?int $parent = null) use ($conn, $tag, &$made): int {
        $conn->prepare("INSERT INTO asset_locations (name, parent_id, tenant_id, is_shared) VALUES (?, ?, ?, ?)")->execute(["$tag $name", $parent, $tenant, $shared]);
        return $made['locations'][] = (int)$conn->lastInsertId();
    };
    $P  = $loc('DefaultPrivateParent', null, 0);
    $DC = $loc('DefaultPrivateChild', null, 0, $P);
    $S  = $loc('SharedChild', null, 1, $P);          // an older shape: shared, under a private parent
    $BL = $loc('BOwn', $B, 0);
    $SH = $loc('Shared', null, 1);
    $n = fn(string $x) => "$tag $x";

    echo "\nThe rule\n";
    $tB = assetLocationVisibleTree($conn, [$B]);
    check("company B sees its own and the shared ones", isset($tB[$BL], $tB[$SH], $tB[$S]));
    check("... and never the Default company's private ones", !isset($tB[$P]) && !isset($tB[$DC]));
    check("a shared child's path for B stops at the private parent, unnamed", assetLocationPathIn($tB, $S) === $n('SharedChild'), (string)assetLocationPathIn($tB, $S));
    check('control: the Default company sees the full path', assetLocationPathIn(assetLocationVisibleTree($conn, [$default]), $S) === $n('DefaultPrivateParent') . ' › ' . $n('SharedChild'));

    echo "\nRecords\n";
    check("recordLocationPath: B's record pointing at a Default-private site shows nothing", recordLocationPath($conn, $DC, $B) === null);
    check('... the same for a Default record shows the path (control)', recordLocationPath($conn, $DC, null) === $n('DefaultPrivateParent') . ' > ' . $n('DefaultPrivateChild'));
    check('recordLocationRef for B: the shared child alone', (recordLocationRef($conn, $S, $B)['path'] ?? '') === $n('SharedChild'));
    check('CMDB references follow the viewer\'s companies', cmdbLocationPath($conn, $S, [$B]) === $n('SharedChild') && cmdbLocationPath($conn, $DC, [$B]) === null);

    echo "\nAssets\n";
    $admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
    $ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZ');
    $err = '';
    try { $made['assets'][] = AssetsService::createAsset($conn, $ctx, ['hostname' => "$tag-bad", 'location_id' => $DC], 'ZZ', $B); }
    catch (ServiceError $e) { $err = $e->getMessage(); }
    check("creating B's asset at a Default-private location is refused like an unknown id", $err === "Unknown location id: $DC", $err);
    check('... and left no asset', (int)$conn->query("SELECT COUNT(*) FROM assets WHERE hostname = " . $conn->quote("$tag-bad"))->fetchColumn() === 0);
    $a = $made['assets'][] = AssetsService::createAsset($conn, $ctx, ['hostname' => "$tag-ok", 'location_id' => $BL], 'ZZ', $B);
    check("... at its own location it is created (control)", $a > 0);
    $err = '';
    try { AssetsService::updateFields($conn, $ctx, $a, ['location_id' => $DC]); } catch (ServiceError $e) { $err = $e->errorCode; }
    $still = (int)$conn->query("SELECT location_id FROM assets WHERE id = $a")->fetchColumn();
    check('moving it to a Default-private location is refused, the location unchanged', $err === 'invalid_field' && $still === $BL, "$err $still");
    AssetsService::updateFields($conn, $ctx, $a, ['location_id' => $SH]);
    check('... moving it to a shared one works (control)', (int)$conn->query("SELECT location_id FROM assets WHERE id = $a")->fetchColumn() === $SH);
    // An older row that already points at a private site (written before the rule held).
    $conn->prepare("INSERT INTO assets (hostname, tenant_id, location_id) VALUES (?, ?, ?)")->execute(["$tag-legacy", $B, $DC]);
    $legacy = $made['assets'][] = (int)$conn->lastInsertId();

    $resolve = new ReflectionMethod('AssetImportService', 'resolveLookups');
    $resolve->setAccessible(true);
    $msg = '';
    try { $r = $resolve->invoke(null, $conn, ['location_id' => $n('DefaultPrivateChild')], $B); $msg = json_encode($r); }
    catch (ServiceError $e) { $msg = $e->getMessage(); }
    check("import for B: a Default-private name is answered as if it did not exist", strpos($msg, 'No location called') === 0, $msg);
    $r = $resolve->invoke(null, $conn, ['location_id' => $n('Shared')], $B);
    check('... a shared name does (control)', (int)($r['location_id'] ?? 0) === $SH, json_encode($r));

    echo "\nForms\n";
    $hits = FormsService::lookupSearch($conn, 'location', $tag . ' SharedChild', [$B], 10);
    $lbl = array_column($hits, 'label', 'id');
    check("a location question for B labels the shared child alone", ($lbl[$S] ?? '') === $n('SharedChild'), json_encode($lbl));
    $hits = FormsService::lookupSearch($conn, 'location', $tag . ' SharedChild', null, 10);
    check('... unrestricted, with its parent (control)', (array_column($hits, 'label', 'id')[$S] ?? '') === $n('DefaultPrivateParent') . ' > ' . $n('SharedChild'));

    echo "\nREST API (a key for company B)\n";
    $k = 'fitsm_' . bin2hex(random_bytes(24));
    $conn->prepare('INSERT INTO api_keys (name, key_prefix, key_hash, analyst_id, permissions, company_ids, created_datetime) VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())')
         ->execute(["$tag key", substr($k, 0, 12), hash('sha256', $k), $admin, json_encode(['reference' => ['read'], 'assets' => ['read']]), json_encode([$B])]);
    $made['keys'][] = (int)$conn->lastInsertId();
    $rest = function (string $path) use ($base, $k): array {
        $ch = curl_init("$base/api/v1/index.php?path=" . rawurlencode($path));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $k]]);
        $raw = (string)curl_exec($ch);
        return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode($raw, true) ?: ['raw' => substr($raw, 0, 300)]];
    };
    [$c, $j] = $rest('/asset-locations');
    $ids = array_map('intval', array_column($j['data'] ?? [], 'id'));
    check('GET /asset-locations: B\'s own and the shared ones', $c === 200 && in_array($BL, $ids, true) && in_array($SH, $ids, true), "$c " . json_encode($j['error'] ?? null));
    check('... none of the Default company\'s private ones', !in_array($P, $ids, true) && !in_array($DC, $ids, true));
    $pathS = array_column($j['data'] ?? [], 'path', 'id')[$S] ?? null;
    check('... and the shared child\'s path does not name its private parent', $pathS === $n('SharedChild'), (string)$pathS);
    [$c, $j] = $rest("/asset-locations/$S");
    check('GET /asset-locations/{id}: the same path', $c === 200 && ($j['data']['path'] ?? '') === $n('SharedChild'), "$c " . json_encode($j['data'] ?? $j));
    [$c, $j] = $rest("/assets/$legacy");
    check("GET /assets/{id}: an older B asset at a private site shows no location", $c === 200 && array_key_exists('location', $j['data'] ?? []) && $j['data']['location'] === null, "$c " . json_encode($j['data']['location'] ?? $j));
    [$c, $j] = $rest("/assets/$a");
    check('... and one at a shared location shows it (control)', $c === 200 && (int)($j['data']['location']['id'] ?? 0) === $SH);

    echo "\nThe asset list (a company B analyst)\n";
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_tenants) VALUES (?, 'x', ?, ?, 1, 0, 0)")
         ->execute(["{$tag}b", "$tag b", "$tag.b@example.invalid"]);
    $ab = $made['analysts'][] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO analyst_tenant_access (analyst_id, tenant_id) VALUES (?, ?)")->execute([$ab, $B]);
    $sid = 'zzloc' . bin2hex(random_bytes(6));
    file_put_contents($made['sessions'][] = "$sessDir/sess_$sid", 'analyst_id|i:' . $ab . ';analyst_name|s:2:"zz";is_admin|i:0;active_tenant_id|i:' . $B . ';active_tenant_restored|i:' . $ab . ';');
    $get = function (string $q) use ($base, $sid): array {
        $ch = curl_init("$base/api/assets/get_assets.php?$q");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 60]);
        $raw = (string)curl_exec($ch);
        return json_decode($raw, true) ?: ['raw' => substr($raw, 0, 300)];
    };
    $j = $get('search=' . rawurlencode("$tag-legacy"));
    $row = null;
    foreach ($j['assets'] ?? [] as $x) if ((int)$x['id'] === $legacy) $row = $x;
    check('the older asset is listed, with no location named', $row !== null && $row['location_name'] === null && $row['location_path'] === null, json_encode($row ?? ($j['error'] ?? $j)));
    $j = $get('search=' . rawurlencode($n('DefaultPrivateChild')));
    check("searching a Default-private location's name does not find B's asset there", !in_array($legacy, array_map('intval', array_column($j['assets'] ?? [], 'id')), true));

    echo "\nReports\n";
    $v = $conn->prepare("SELECT location FROM reporting_assets WHERE asset_id = ?");
    try {
        $v->execute([$legacy]);
        check('reporting_assets: the older asset has no location', $v->fetchColumn() === null);
        $v->execute([$a]);
        check('... the other shows its shared one (control)', $v->fetchColumn() === $n('Shared'));
    } catch (PDOException $e) {
        check('reporting_assets is there (run Database Verification)', false, $e->getMessage());
    }
} finally {
    $in = fn(array $x) => $x ? implode(',', array_map('intval', $x)) : '0';
    $conn->exec("DELETE FROM api_keys WHERE id IN (" . $in($made['keys']) . ")");
    foreach (['asset_history', 'asset_audit'] as $tbl) { try { $conn->exec("DELETE FROM $tbl WHERE asset_id IN (" . $in($made['assets']) . ")"); } catch (Throwable $e) {} }
    try { $conn->exec("DELETE FROM search_documents WHERE source_type = 'asset' AND source_id IN (" . $in($made['assets']) . ")"); } catch (Throwable $e) {}
    $conn->exec("DELETE FROM assets WHERE id IN (" . $in($made['assets']) . ")");
    $conn->exec("UPDATE asset_locations SET parent_id = NULL WHERE id IN (" . $in($made['locations']) . ")");
    $conn->exec("DELETE FROM asset_locations WHERE id IN (" . $in($made['locations']) . ")");
    $conn->exec("DELETE FROM analyst_tenant_access WHERE analyst_id IN (" . $in($made['analysts']) . ")");
    $conn->exec("DELETE FROM analysts WHERE id IN (" . $in($made['analysts']) . ")");
    $conn->exec("DELETE FROM tenants WHERE id IN (" . $in($made['tenants']) . ")");
    foreach ($made['sessions'] as $f) @unlink($f);
    $left = (int)$conn->query("SELECT (SELECT COUNT(*) FROM tenants WHERE name LIKE '$tag%') + (SELECT COUNT(*) FROM asset_locations WHERE name LIKE '$tag%') + (SELECT COUNT(*) FROM assets WHERE hostname LIKE '$tag%')")->fetchColumn();
    check('everything it made is gone again', $left === 0, (string)$left);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
