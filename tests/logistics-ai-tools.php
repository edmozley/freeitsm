<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Logistics' AI tools (MCP and Talk - includes/mcp/tools.php, #554): which shipments a reader
 * sees. The screens show the company the analyst is working in; a tool reads every company
 * the reader may see, NARROWED by an API key's company scope (LogisticsService::companyWhere).
 *
 * Makes a second ZZ company FIRST - before anything has counted the companies (tenantCount()
 * caches) - so the install is multi-company for this run, and a shipment in each company.
 * Everything is in one transaction on this connection and rolled back.
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> php tests/logistics-ai-tools.php
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $expected !== $conn->query('SELECT DATABASE()')->fetchColumn()) {
    echo "SKIPPED: set FREEITSM_TEST_DATABASE to the throwaway database config.php uses.\n";
    exit(0);
}

$pass = 0; $fail = 0;
function ok(string $what, bool $good, string $detail = ''): void {
    global $pass, $fail;
    if ($good) { $pass++; echo "  PASS  $what\n"; }
    else { $fail++; echo "  FAIL  $what" . ($detail !== '' ? "\n        " . str_replace("\n", "\n        ", $detail) : '') . "\n"; }
}

$tag = 'ZZLA' . bin2hex(random_bytes(2));
$conn->beginTransaction();
try {
    // The second company, before tenantCount() is first asked.
    $conn->prepare("INSERT INTO tenants (name) VALUES (?)")->execute(["$tag company"]);
    $other = (int)$conn->lastInsertId();

    require_once __DIR__ . '/../includes/services/logistics.php';
    require_once __DIR__ . '/../includes/mcp/tools.php';
    if (!LogisticsService::ready($conn)) { echo "SKIPPED: run Database Verification first.\n"; $conn->rollBack(); exit(0); }
    $home = getDefaultTenantId($conn);
    ok('the install is multi-company for this run', isMultiTenant($conn));

    // An administrator reaches every company - the key's scope is what narrows.
    $admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
    $key = fn(?array $scope) => ['analyst_id' => $admin, 'company_scope' => $scope, 'permissions' => ['mcp' => ['read']], 'analyst_name' => 'ZZ'];
    $draft = (int)$conn->query("SELECT id FROM logistics_states WHERE meaning = 'draft' AND is_active = 1 ORDER BY is_default DESC, display_order LIMIT 1")->fetchColumn();
    $ship = function (int $tenant, string $title) use ($conn, $draft): int {
        $conn->prepare("INSERT INTO logistics_shipments (tenant_id, direction, title, state_id, created_datetime) VALUES (?, 'out', ?, ?, UTC_TIMESTAMP())")
             ->execute([$tenant, $title, $draft ?: null]);
        return (int)$conn->lastInsertId();
    };
    $homeShip = $ship($home, "$tag home");
    $otherShip = $ship($other, "$tag other");
    $homeRef = LogisticsService::reference($homeShip);
    $otherRef = LogisticsService::reference($otherShip);
    $found = fn(string $txt, string $ref) => strpos($txt, $ref) !== false;

    echo "Company scope\n";
    $all = mcpToolSearchShipments($conn, ['q' => $tag, 'filter' => 'all'], $admin, $key(null));
    ok('a key for every company sees both companies\' shipments', $found($all, $homeRef) && $found($all, $otherRef), $all);
    $one = mcpToolSearchShipments($conn, ['q' => $tag, 'filter' => 'all'], $admin, $key([$other]));
    ok('a key limited to one company sees only that company\'s', $found($one, $otherRef) && !$found($one, $homeRef), $one);
    ok('get_shipment refuses a shipment outside the key\'s companies', strpos(mcpToolGetShipment($conn, ['shipment' => $homeRef], $admin, $key([$other])), 'No shipment') === 0);
    ok('POSITIVE CONTROL: ...and reads one inside them', strpos(mcpToolGetShipment($conn, ['shipment' => $otherRef], $admin, $key([$other])), "Shipment $otherRef") === 0);
    ok('an empty company scope sees nothing (fails closed)', strpos(mcpToolSearchShipments($conn, ['filter' => 'all'], $admin, $key([])), 'No shipments') === 0);
    $att = mcpToolLogisticsAttention($conn, [], $admin, $key([]));
    ok('...and the attention counts are all nought', strpos($att, 'Logistics: 0 open') === 0, $att);

    echo "The screens are unchanged\n";
    $ui = new ActorContext($admin, null, 'ui', 'en', 'ZZ');
    $active = LogisticsService::tenantFor($conn, $ui);
    $ids = array_column(LogisticsService::listShipments($conn, $ui, ['q' => $tag]), 'id');
    $want = $active === $other ? $otherShip : $homeShip;
    ok('the list on screen shows only the company being worked in', in_array($want, $ids, true) && count($ids) === 1, json_encode($ids));

    echo "asset_lookup\n";
    $conn->prepare("INSERT INTO assets (hostname, tenant_id) VALUES (?, ?)")->execute(["$tag-LT1", $home]);
    $asset = (int)$conn->lastInsertId();
    $plain = warbotToolAssetLookup($conn, ['query' => "$tag-LT1"], $admin);
    ok('an asset in no shipment says nothing about one', strpos($plain, 'in shipment') === false, $plain);
    LogisticsService::addAssets($conn, $ui, $homeShip, [$asset]);
    $txt = warbotToolAssetLookup($conn, ['query' => "$tag-LT1"], $admin);
    ok('an asset in an open shipment names it', strpos($txt, "in shipment $homeRef (") !== false, $txt);
    ok('...and a draft is not called locked', strpos($txt, 'locked') === false, $txt);
    $transit = (int)$conn->query("SELECT id FROM logistics_states WHERE meaning = 'in_transit' AND is_active = 1 ORDER BY display_order LIMIT 1")->fetchColumn();
    $conn->prepare("UPDATE logistics_shipments SET state_id = ? WHERE id = ?")->execute([$transit, $homeShip]);
    $txt = warbotToolAssetLookup($conn, ['query' => "$tag-LT1"], $admin);
    ok('once under way it says the asset is locked', strpos($txt, 'locked while under way') !== false, $txt);
} catch (Throwable $e) {
    ok('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if ($conn->inTransaction()) $conn->rollBack();
    $left = (int)$conn->query("SELECT COUNT(*) FROM tenants WHERE name LIKE '$tag%'")->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM logistics_shipments WHERE title LIKE '$tag%'")->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM assets WHERE hostname LIKE '$tag%'")->fetchColumn();
    ok('rolled back - nothing left', $left === 0, "$left left");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
