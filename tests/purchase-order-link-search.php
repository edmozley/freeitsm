<?php
/* 🔴 NEVER OVER THE WEB. See tests/web-exposure-guard.php. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * The Linked records search on a purchase order (7.0.0): PurchaseOrdersService::linkSearch()
 * and addLink() with a picked id.
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest php tests/purchase-order-link-search.php
 *
 * An asset is found by its tag, its hostname and its serial, with a second line to tell it apart;
 * an empty search gives the latest; a record already on the PO is not offered again; a pick
 * links exactly the record picked - even when another asset's TAG is the picked asset's id,
 * which the typed-reference path would have read as that other asset; a type that cannot be
 * linked by hand (a stock delivery) offers nothing; someone without the module is offered nothing.
 * ZZ rows only, removed in finally. No tickets are made (the inbox is real data).
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/rbac.php';
require_once __DIR__ . '/../includes/services/purchase_orders.php';

$expected = getenv('FREEITSM_TEST_DATABASE');
if ($expected && DB_NAME !== $expected) { fwrite(STDERR, "Refusing: connected to " . DB_NAME . ", expected $expected\n"); exit(2); }
$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  $what\n"; } else { $fail++; echo "  FAIL  $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; }
}
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if (!PurchaseOrdersService::ready($conn)) { echo "Run Database Verification first.\n"; exit(2); }
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_admin = 1 AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
$ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZ tester');
$tenant = getActiveTenantId($conn, $admin);
$made = ['po' => [], 'asset' => [], 'analyst' => []];
$poCounters = $conn->query("SELECT counter_key, next_value FROM purchase_order_number_counters")->fetchAll(PDO::FETCH_KEY_PAIR);
$ids = function (array $items) { return array_column($items, 'id'); };

try {
    $po = PurchaseOrdersService::save($conn, $ctx, ['title' => 'ZZLS link search', 'direction' => 'issued', 'party_type' => 'other', 'party_name' => 'ZZLS Org', 'currency' => 'GBP']);
    $made['po'][] = $po;
    $mk = function (string $host, string $tag, string $serial) use ($conn, $tenant, &$made) {
        $conn->prepare("INSERT INTO assets (hostname, asset_tag, service_tag, manufacturer, model, tenant_id) VALUES (?, ?, ?, 'ZZLS Make', 'ZZLS Model', ?)")->execute([$host, $tag, $serial, $tenant]);
        $id = (int)$conn->lastInsertId(); $made['asset'][] = $id; return $id;
    };
    $a = $mk('ZZLS-LAPTOP-01', 'ZZLS-TAG-01', 'ZZLSSER001');

    echo "\nFinding an asset\n" . str_repeat('=', 72) . "\n";
    $r = PurchaseOrdersService::linkSearch($conn, $ctx, $po, 'asset', 'ZZLS-TAG-01');
    ok('by its asset tag', in_array($a, $ids($r), true), json_encode($r));
    ok('by its hostname', in_array($a, $ids(PurchaseOrdersService::linkSearch($conn, $ctx, $po, 'asset', 'laptop-01')), true));
    ok('by its make or model (people type "toughbook")', in_array($a, $ids(PurchaseOrdersService::linkSearch($conn, $ctx, $po, 'asset', 'zzls model')), true));
    ok('by its serial', in_array($a, $ids(PurchaseOrdersService::linkSearch($conn, $ctx, $po, 'asset', 'ZZLSSER001')), true));
    $row = array_values(array_filter($r, function ($x) use ($a) { return $x['id'] === $a; }))[0] ?? [];
    ok('labelled by its tag, with the hostname, make and serial underneath', ($row['label'] ?? '') === 'ZZLS-TAG-01' && strpos($row['sub'] ?? '', 'ZZLS-LAPTOP-01') !== false && strpos($row['sub'] ?? '', 'ZZLSSER001') !== false, json_encode($row));
    ok('an empty search gives the latest', in_array($a, $ids(PurchaseOrdersService::linkSearch($conn, $ctx, $po, 'asset', '')), true));
    ok('a search that matches nothing gives nothing', PurchaseOrdersService::linkSearch($conn, $ctx, $po, 'asset', 'ZZLS-NOTHING-AT-ALL') === []);
    ok('a stock delivery cannot be linked by hand: nothing offered', PurchaseOrdersService::linkSearch($conn, $ctx, $po, 'consumable_delivery', '') === []);
    ok('an unknown type: nothing offered', PurchaseOrdersService::linkSearch($conn, $ctx, $po, 'zz_nonsense', '') === []);

    echo "\nPicking links exactly what was picked\n" . str_repeat('=', 72) . "\n";
    // A trap for the typed path: an asset whose TAG is the other asset's id.
    $b = $mk('ZZLS-DECOY-02', (string)$a, 'ZZLSSER002');
    $links = PurchaseOrdersService::addLink($conn, $ctx, $po, 'asset', '', $a);
    $linkedIds = array_map(function ($l) { return (int)$l['entity_id']; }, array_filter($links, function ($l) { return $l['type'] === 'asset'; }));
    // The CONTROL: the old typed path, given the same number, links the OTHER asset - which is why a pick sends its id.
    $po2 = PurchaseOrdersService::save($conn, $ctx, ['title' => 'ZZLS control', 'direction' => 'issued', 'party_type' => 'other', 'party_name' => 'ZZLS Org', 'currency' => 'GBP']);
    $made['po'][] = $po2;
    $typed = array_map(function ($l) { return (int)$l['entity_id']; }, PurchaseOrdersService::addLink($conn, $ctx, $po2, 'asset', (string)$a));
    ok('CONTROL: typing that number links the asset whose TAG it is (the decoy)', $typed === [$b], json_encode($typed));
    ok('the picked asset is linked, not the one whose tag is its id', in_array($a, $linkedIds, true) && !in_array($b, $linkedIds, true), json_encode($linkedIds));
    ok('once linked, it is not offered again', !in_array($a, $ids(PurchaseOrdersService::linkSearch($conn, $ctx, $po, 'asset', 'ZZLS')), true));
    ok('...while the other still is', in_array($b, $ids(PurchaseOrdersService::linkSearch($conn, $ctx, $po, 'asset', 'ZZLS')), true));
    $refused = null;
    try { PurchaseOrdersService::addLink($conn, $ctx, $po, 'asset', '', 999999999); } catch (ServiceError $e) { $refused = $e->errorCode; }
    ok('a picked id that does not exist is refused', $refused === 'not_found', (string)$refused);

    echo "\nTickets, changes, projects and licences answer too\n" . str_repeat('=', 72) . "\n";
    foreach (['ticket', 'change', 'project', 'software_licence'] as $t) {
        $r = PurchaseOrdersService::linkSearch($conn, $ctx, $po, $t, '');
        ok("$t: a list (possibly empty) of id, label and sub", is_array($r) && array_reduce($r, function ($c, $x) { return $c && is_int($x['id']) && is_string($x['label']) && is_string($x['sub']); }, true), json_encode(array_slice($r, 0, 2)));
    }

    echo "\nOnly for people who could link it\n" . str_repeat('=', 72) . "\n";
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules) VALUES ('zz_ls_po_only', 'x', 'ZZLS PO only', 'zzls@example.invalid', 1, 0, 0)")->execute();
    $only = (int)$conn->lastInsertId(); $made['analyst'][] = $only;
    $conn->prepare("INSERT INTO analyst_modules (analyst_id, module_key) VALUES (?, 'purchase-orders')")->execute([$only]);
    $octx = new ActorContext($only, null, 'ui', 'en', 'ZZLS PO only');
    ok('someone with Purchase orders but not Assets is offered no assets', PurchaseOrdersService::linkSearch($conn, $octx, $po, 'asset', 'ZZLS') === []);
} finally {
    foreach ($made['po'] as $id) $conn->exec("DELETE FROM purchase_orders WHERE id = " . (int)$id);
    foreach ($made['asset'] as $id) $conn->exec("DELETE FROM assets WHERE id = " . (int)$id);
    foreach ($made['analyst'] as $id) { $conn->exec("DELETE FROM analyst_modules WHERE analyst_id = " . (int)$id); $conn->exec("DELETE FROM analysts WHERE id = " . (int)$id); }
    $conn->exec("DELETE FROM purchase_order_number_counters");
    $ins = $conn->prepare("INSERT INTO purchase_order_number_counters (counter_key, next_value) VALUES (?, ?)");
    foreach ($poCounters as $k => $v) $ins->execute([$k, $v]);
    $left = (int)$conn->query("SELECT COUNT(*) FROM assets WHERE hostname LIKE 'ZZLS-%'")->fetchColumn() + (int)$conn->query("SELECT COUNT(*) FROM purchase_orders WHERE title LIKE 'ZZLS%'")->fetchColumn();
    ok('cleaned up', $left === 0, "$left left");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
