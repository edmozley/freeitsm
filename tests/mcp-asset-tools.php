<?php
/* 🔴 NEVER OVER THE WEB - it writes to the database. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * MCP expansion Wave 2 - Assets (wiki MCP-Expansion-Design): asset_summary and
 * warranty_expiring over AssetsService::findFor() / summaryFor() / warrantyExpiringFor().
 *
 *   FREEITSM_TEST_DATABASE=<test db> php tests/mcp-asset-tools.php
 *
 * Two ZZ companies made FIRST (isMultiTenant() is cached for the run), ZZ analysts, a ZZ
 * retired status, a ZZ person, ZZ assets and ZZ software; all removed after.
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/tenancy.php';
require_once 'includes/mcp/tools.php';
require_once 'includes/services/assets.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    echo ($cond ? '  ok   ' : '  FAIL ') . $what . ($cond || $detail === '' ? '' : '  <- ' . substr(is_string($detail) ? $detail : json_encode($detail), 0, 900)) . "\n";
    $cond ? $pass++ : $fail++;
}

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: set FREEITSM_TEST_DATABASE)\n"; exit(0); }

$tag = 'ZZMA' . strtoupper(bin2hex(random_bytes(2)));
$made = ['tenants' => [], 'analysts' => [], 'assets' => [], 'users' => [], 'status' => [], 'apps' => []];
try {
    foreach (['A', 'B'] as $x) {
        $conn->prepare("INSERT INTO tenants (name, slug) VALUES (?, ?)")->execute(["$tag Company $x", strtolower("$tag-$x")]);
        $made['tenants'][$x] = (int)$conn->lastInsertId();
    }
    [$A, $B] = [$made['tenants']['A'], $made['tenants']['B']];
    ok('the install is multi-company for the run', isMultiTenant($conn));
    $mk = function (string $who, int $all) use ($conn, $tag, &$made): int {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants, created_datetime)
                        VALUES (?, '!', ?, ?, 1, 0, 1, ?, UTC_TIMESTAMP())")->execute(["$tag$who", "ZZ $who", strtolower("$tag$who@example.invalid"), $all]);
        return $made['analysts'][$who] = (int)$conn->lastInsertId();
    };
    $full = $mk('full', 1);
    $onlyA = $mk('onlya', 0);
    $conn->prepare("INSERT INTO analyst_tenant_access (analyst_id, tenant_id, created_datetime) VALUES (?, ?, UTC_TIMESTAMP())")->execute([$onlyA, $A]);
    $conn->prepare("INSERT INTO asset_status_types (name, is_retired) VALUES (?, 1)")->execute(["$tag Disposed"]);
    $retired = $made['status'][] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO users (email, display_name, tenant_id) VALUES (?, ?, ?)")->execute([strtolower("$tag.person@example.invalid"), "$tag Person", $A]);
    $person = $made['users'][] = (int)$conn->lastInsertId();

    $d = fn(string $rel) => date('Y-m-d', strtotime($rel));
    $asset = function (string $host, int $tenant, array $x = []) use ($conn, &$made): int {
        $conn->prepare("INSERT INTO assets (hostname, asset_tag, service_tag, manufacturer, model, operating_system, memory, tenant_id, asset_status_id, warranty_expiry, lease_expiry, purchase_date, last_seen, logged_in_user)
                        VALUES (?, ?, ?, 'ZZ Make', 'ZZ Model', 'ZZ OS', 17179869184, ?, ?, ?, ?, ?, ?, ?)")
             ->execute([$host, $x['tag'] ?? null, $x['service'] ?? null, $tenant, $x['status'] ?? null, $x['warranty'] ?? null, $x['lease'] ?? null, $x['bought'] ?? null, $x['seen'] ?? null, $x['user'] ?? null]);
        return $made['assets'][$host] = (int)$conn->lastInsertId();
    };
    $lap = $asset("$tag-LAP01", $A, ['tag' => "$tag-T1", 'service' => "$tag-SVC1", 'warranty' => $d('+10 days'), 'bought' => $d('-3 years'), 'seen' => date('Y-m-d H:i:s'), 'user' => 'ZZDOMAIN\\zzuser']);
    $asset("$tag-LAP012", $A, ['warranty' => $d('+200 days')]);
    $asset("$tag-LEASE", $A, ['lease' => $d('+20 days')]);
    $asset("$tag-OLD", $A, ['warranty' => $d('+5 days'), 'status' => $retired]);
    $asset("$tag-ENDED", $A, ['warranty' => $d('-5 days')]);
    $asset("$tag-BLAP", $B, ['warranty' => $d('+3 days')]);
    $conn->prepare("INSERT INTO users_assets (user_id, asset_id, expected_return_date) VALUES (?, ?, ?)")->execute([$person, $lap, $d('+60 days')]);
    foreach (["$tag Office Suite", "$tag Browser"] as $app) {
        $conn->prepare("INSERT INTO software_inventory_apps (display_name) VALUES (?)")->execute([$app]);
        $made['apps'][] = $appId = (int)$conn->lastInsertId();
        $conn->prepare("INSERT INTO software_inventory_detail (host_id, app_id) VALUES (?, ?)")->execute([$lap, $appId]);
    }

    $key = fn(int $a, ?array $scope) => ['analyst_id' => $a, 'company_scope' => $scope, 'permissions' => ['mcp' => ['read']]];

    echo "\nasset_summary\n";
    $r = mcpToolAssetSummary($conn, ['asset' => "$tag-LAP01"], $onlyA, $key($onlyA, [$A]));
    ok('the exact hostname wins over the longer one that contains it', str_starts_with($r, "$tag-LAP01 - "), $r);
    ok('tags, company, make, OS, memory', str_contains($r, "Asset tag $tag-T1") && str_contains($r, "Company $tag Company A") && str_contains($r, 'ZZ Make ZZ Model') && str_contains($r, '16 GB memory'), $r);
    ok('the holder with the date it is due back', str_contains($r, "Held by $tag Person") && str_contains($r, 'due back'), $r);
    ok('last user, warranty until, software', str_contains($r, 'last user ZZDOMAIN\\zzuser') && str_contains($r, 'warranty until') && str_contains($r, "Software found (2): $tag Browser, $tag Office Suite"), $r);
    ok('by asset tag and by service tag', str_starts_with(mcpToolAssetSummary($conn, ['asset' => "$tag-T1"], $full, $key($full, null)), "$tag-LAP01 - ")
        && str_starts_with(mcpToolAssetSummary($conn, ['asset' => "$tag-SVC1"], $full, $key($full, null)), "$tag-LAP01 - "));
    ok('a partial match on several: asks which', str_contains(mcpToolAssetSummary($conn, ['asset' => "$tag-LAP"], $onlyA, $key($onlyA, [$A])), 'which one?'));
    ok('the retired status says so', str_contains(mcpToolAssetSummary($conn, ['asset' => "$tag-OLD"], $full, $key($full, null)), '(retired'));
    ok('ended warranty: ENDED', (bool)stripos(' ' . mcpToolAssetSummary($conn, ['asset' => "$tag-ENDED"], $full, $key($full, null)), 'warranty ENDED'));
    ok('a company B asset: not found for an A-only analyst', str_contains(mcpToolAssetSummary($conn, ['asset' => "$tag-BLAP"], $onlyA, $key($onlyA, [$A])), 'No asset you can see'));
    ok('POSITIVE CONTROL: found by one who sees B', str_starts_with(mcpToolAssetSummary($conn, ['asset' => "$tag-BLAP"], $full, $key($full, null)), "$tag-BLAP - "));
    ok('a key narrowed to A: not found', str_contains(mcpToolAssetSummary($conn, ['asset' => "$tag-BLAP"], $full, $key($full, [$A])), 'No asset you can see'));
    ok('a scope naming B for an A-only analyst does not widen', str_contains(mcpToolAssetSummary($conn, ['asset' => "$tag-BLAP"], $onlyA, $key($onlyA, [$B])), 'No asset you can see'));

    echo "\nwarranty_expiring\n";
    $r = mcpToolWarrantyExpiring($conn, [], $full, $key($full, null));
    ok('warranty in 10 days, with its holder', (bool)preg_match('/' . preg_quote("$tag-LAP01 tag $tag-T1", '/') . '.*warranty ends.*held by ' . preg_quote("$tag Person", '/') . '/', $r), $r);
    ok('the lease to hand back', (bool)preg_match('/' . preg_quote("$tag-LEASE", '/') . '.*LEASE ends.*to hand back.*not assigned/', $r), $r);
    ok('soonest first (B in 3 days before A in 10)', strpos($r, "$tag-BLAP") < strpos($r, "$tag-LAP01"), $r);
    ok('not the retired one, the ended one or the one in 200 days', !str_contains($r, "$tag-OLD") && !str_contains($r, "$tag-ENDED") && !str_contains($r, "$tag-LAP012"), $r);
    ok('days 250 includes the far one', str_contains(mcpToolWarrantyExpiring($conn, ['days' => 250], $full, $key($full, null)), "$tag-LAP012"));
    ok('a key narrowed to A: not company B', !str_contains(mcpToolWarrantyExpiring($conn, [], $full, $key($full, [$A])), "$tag-BLAP"));

    echo "\nWho is offered them\n";
    $t = mcpTools();
    foreach (['asset_summary', 'warranty_expiring'] as $n) {
        ok("$n: Assets, company safe, not sensitive, offered to a company-limited key and to Talk",
            ($t[$n]['module'] ?? '') === 'assets' && !empty($t[$n]['company_safe']) && empty($t[$n]['sensitive'])
            && mcpToolAllowed($conn, $key($full, [$A]), $t[$n]) && mcpToolAllowed($conn, mcpPersonContext($conn, $full), $t[$n]));
    }
} catch (Throwable $e) {
    ok('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($made['assets'] as $id) {
        $conn->prepare('DELETE FROM software_inventory_detail WHERE host_id = ?')->execute([$id]);
        $conn->prepare('DELETE FROM users_assets WHERE asset_id = ?')->execute([$id]);
        foreach (['asset_history', 'search_documents'] as $tbl) {
            try { $conn->prepare($tbl === 'search_documents' ? "DELETE FROM search_documents WHERE source_type = 'asset' AND source_id = ?" : "DELETE FROM $tbl WHERE asset_id = ?")->execute([$id]); } catch (Throwable $e) {}
        }
        $conn->prepare('DELETE FROM assets WHERE id = ?')->execute([$id]);
    }
    foreach ($made['apps'] as $id) $conn->prepare('DELETE FROM software_inventory_apps WHERE id = ?')->execute([$id]);
    foreach ($made['users'] as $id) $conn->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
    foreach ($made['status'] as $id) $conn->prepare('DELETE FROM asset_status_types WHERE id = ?')->execute([$id]);
    foreach ($made['analysts'] as $id) { $conn->prepare('DELETE FROM analyst_tenant_access WHERE analyst_id = ?')->execute([$id]); $conn->prepare('DELETE FROM analysts WHERE id = ?')->execute([$id]); }
    foreach ($made['tenants'] as $id) { try { $conn->prepare('DELETE FROM tenants WHERE id = ?')->execute([$id]); } catch (Throwable $e) { echo "  (company $id left: " . $e->getMessage() . ")\n"; } }
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
