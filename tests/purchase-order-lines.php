<?php
/* 🔴 NEVER OVER THE WEB. See tests/web-exposure-guard.php. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Purchase orders - line items into assets and stock, and what arrived (7.0.0 stage 3
 * slice 5; wiki Purchase-Orders-Design "Stage 3").
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest php tests/purchase-order-lines.php
 *
 * Checks lines are saved IN PLACE (a line keeps its id, so what was made from it stays
 * attached; a removed line's assets stay on the PO), assets made from a line (one per unit,
 * carrying the PO number, supplier, cost, cost centre and serial, linked to the PO and the
 * line; a hostname in use refused), a line booked into consumable stock (a delivery naming
 * the PO, stock on hand up), and the received quantity per line (a setting; part delivered;
 * everything in = Delivered). ZZ rows only, removed at the end.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/rbac.php';
require_once __DIR__ . '/../includes/services/purchase_orders.php';
require_once __DIR__ . '/../includes/services/consumables.php';

$expected = getenv('FREEITSM_TEST_DATABASE');
if ($expected && DB_NAME !== $expected) { fwrite(STDERR, "Refusing: connected to " . DB_NAME . ", expected $expected\n"); exit(2); }

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  $what\n"; } else { $fail++; echo "  FAIL  $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; }
}
function refused(callable $f): bool { try { $f(); } catch (ServiceError $e) { return true; } return false; }

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if (!PurchaseOrdersService::linesReady($conn) || !ConsumablesService::ready($conn)) { echo "Run Database Verification first.\n"; exit(2); }

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_admin = 1 AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
$ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZ tester');
$tenant = getActiveTenantId($conn, $admin);
$made = ['po' => [], 'supplier' => [], 'cc' => [], 'item' => [], 'type' => [], 'settings' => []];
foreach (['po_lines_enabled', 'po_received_qty'] as $k) {
    $st = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
    $st->execute([$k]);
    $v = $st->fetchColumn();
    $made['settings'][$k] = $v === false ? null : $v;
}
$stage = function (string $s) use ($conn) { return (int)$conn->query("SELECT id FROM purchase_order_statuses WHERE stage = " . $conn->quote($s) . " ORDER BY display_order LIMIT 1")->fetchColumn(); };
$get = function (int $id) use ($conn, $ctx) { return PurchaseOrdersService::get($conn, $ctx, $id); };

try {
    PurchaseOrdersService::writeSettings($conn, ['po_lines_enabled' => '1', 'po_received_qty' => '0']);
    $conn->prepare("INSERT INTO suppliers (legal_name, is_active) VALUES ('ZZ Lines Supplier Ltd', 1)")->execute();
    $sup = (int)$conn->lastInsertId(); $made['supplier'][] = $sup;
    $conn->prepare("INSERT INTO cost_centres (tenant_id, code, name, is_active) VALUES (?, 'ZZLN', 'ZZ Lines CC', 1)")->execute([$tenant]);
    $cc = (int)$conn->lastInsertId(); $made['cc'][] = $cc;
    $po = PurchaseOrdersService::save($conn, $ctx, ['title' => 'ZZ lines PO', 'direction' => 'issued', 'party_type' => 'supplier', 'supplier_id' => $sup,
        'currency' => 'GBP', 'cost_centre_id' => $cc, 'lines' => [
            ['description' => 'ZZ laptop', 'quantity' => 2, 'unit_price' => 800],
            ['description' => 'ZZ toner', 'quantity' => 10, 'unit_price' => 45],
        ]]);
    $made['po'][] = $po;
    $p = $get($po);
    $number = $p['number'];
    [$laptop, $toner] = [$p['lines'][0], $p['lines'][1]];

    echo "\nLines saved in place\n" . str_repeat('=', 72) . "\n";
    ok('each line has an id', $laptop['id'] > 0 && $toner['id'] > 0);
    PurchaseOrdersService::save($conn, $ctx, ['lines' => [
        ['id' => $laptop['id'], 'description' => 'ZZ laptop 14"', 'quantity' => 2, 'unit_price' => 800],
        ['id' => $toner['id'], 'description' => 'ZZ toner', 'quantity' => 10, 'unit_price' => 45],
    ]], $po);
    $p = $get($po);
    ok('a line edited keeps its id', $p['lines'][0]['id'] === $laptop['id'] && $p['lines'][0]['description'] === 'ZZ laptop 14"');

    echo "\nAssets from a line\n" . str_repeat('=', 72) . "\n";
    $assets = PurchaseOrdersService::assetsFromLine($conn, $ctx, $po, $laptop['id'], [
        ['hostname' => "ZZLN-$po-1", 'serial' => 'ZZSERIAL1'], ['hostname' => "ZZLN-$po-2", 'serial' => ''],
    ], null, null);
    ok('one asset per item', count($assets) === 2);
    $a = $conn->query("SELECT * FROM assets WHERE id = " . (int)$assets[0])->fetch(PDO::FETCH_ASSOC);
    ok('it carries the PO number, supplier and cost centre', $a['order_number'] === $number && (int)$a['supplier_id'] === $sup && (int)$a['cost_centre_id'] === $cc, json_encode([$a['order_number'], $a['supplier_id'], $a['cost_centre_id']]));
    ok('...the unit cost, net', abs((float)$a['purchase_cost'] - 800) < 0.001 && $a['purchase_cost_basis'] === 'net');
    ok('...and the serial typed (what an inventory agent matches)', $a['service_tag'] === 'ZZSERIAL1');
    $p = $get($po);
    ok('the line says 2 assets were made', $p['lines'][0]['assets_made'] === 2);
    ok('the assets are linked to the PO', count(array_filter($p['links'], function ($l) { return $l['type'] === 'asset'; })) === 2, json_encode(array_column($p['links'], 'type')));
    ok('a hostname already in use is refused', refused(function () use ($conn, $ctx, $po, $laptop) { PurchaseOrdersService::assetsFromLine($conn, $ctx, $po, $laptop['id'], [['hostname' => "ZZLN-$po-1"]], null, null); }));
    ok('two of the same hostname in one go are refused', refused(function () use ($conn, $ctx, $po, $laptop) { PurchaseOrdersService::assetsFromLine($conn, $ctx, $po, $laptop['id'], [['hostname' => 'ZZLN-dup'], ['hostname' => 'zzln-DUP']], null, null); }));
    $rcv = PurchaseOrdersService::save($conn, $ctx, ['title' => 'ZZ lines received', 'direction' => 'received', 'party_type' => 'supplier', 'supplier_id' => $sup, 'currency' => 'GBP',
        'lines' => [['description' => 'ZZ x', 'quantity' => 1, 'unit_price' => 1]]]);
    $made['po'][] = $rcv;
    ok('a received PO\'s lines do not become assets', refused(function () use ($conn, $ctx, $rcv, $get) { PurchaseOrdersService::assetsFromLine($conn, $ctx, $rcv, $get($rcv)['lines'][0]['id'], [['hostname' => 'ZZLN-rcv']], null, null); }));

    echo "\nA line into consumable stock\n" . str_repeat('=', 72) . "\n";
    $type = ConsumablesService::saveType($conn, $ctx, ['name' => 'ZZ Lines Toner']); $made['type'][] = $type;
    $item = ConsumablesService::saveItem($conn, $ctx, ['name' => 'ZZ Lines HP 26A', 'type_id' => $type, 'unit' => 'each']); $made['item'][] = $item;
    $onHand = function () use ($conn, $ctx, $item) { return ConsumablesService::getItem($conn, $ctx, $item)['on_hand'] ?? null; };
    $before = (int)$onHand();
    $r = PurchaseOrdersService::stockFromLine($conn, $ctx, $po, $toner['id'], $item, 10);
    ok('it is booked in: 10 more on hand', (int)$onHand() === $before + 10, $before . ' -> ' . $onHand());
    $dl = $conn->query("SELECT order_ref, supplier_id FROM consumable_deliveries WHERE id = " . (int)$r['delivery_id'])->fetch(PDO::FETCH_ASSOC);
    ok('the delivery names the PO and its supplier', $dl['order_ref'] === $number && (int)$dl['supplier_id'] === $sup);
    $p = $get($po);
    ok('the line says 10 into stock', abs($p['lines'][1]['stock_booked'] - 10) < 0.001);
    ok('the delivery is linked to the PO', (bool)array_filter($p['links'], function ($l) { return $l['type'] === 'consumable_delivery'; }));
    ok('a part quantity is refused', refused(function () use ($conn, $ctx, $po, $toner, $item) { PurchaseOrdersService::stockFromLine($conn, $ctx, $po, $toner['id'], $item, 1.5); }));

    echo "\nRemoving a line\n" . str_repeat('=', 72) . "\n";
    PurchaseOrdersService::save($conn, $ctx, ['lines' => [['id' => $toner['id'], 'description' => 'ZZ toner', 'quantity' => 10, 'unit_price' => 45]]], $po);
    $p = $get($po);
    ok('the line is gone', count($p['lines']) === 1 && $p['lines'][0]['id'] === $toner['id']);
    ok('...its assets stay linked to the PO', count(array_filter($p['links'], function ($l) { return $l['type'] === 'asset'; })) === 2);
    ok('...the other line kept what was made from it', abs($p['lines'][0]['stock_booked'] - 10) < 0.001);

    echo "\nWhat arrived (received quantity per line)\n" . str_repeat('=', 72) . "\n";
    PurchaseOrdersService::save($conn, $ctx, ['lines' => [
        ['id' => $toner['id'], 'description' => 'ZZ toner', 'quantity' => 10, 'unit_price' => 45],
        ['description' => 'ZZ mouse', 'quantity' => 4, 'unit_price' => 12],
    ], 'status_id' => $stage('ordered')], $po);
    $p = $get($po);
    $mouse = $p['lines'][1]['id'];
    ok('with the setting off, Receive is refused', refused(function () use ($conn, $ctx, $po, $toner) { PurchaseOrdersService::receiveLines($conn, $ctx, $po, [$toner['id'] => 10]); }));
    PurchaseOrdersService::writeSettings($conn, ['po_received_qty' => '1']);
    $r = PurchaseOrdersService::receiveLines($conn, $ctx, $po, [$toner['id'] => 10, $mouse => 2], true);
    // Discussion #603: with a status that means Partially delivered (Database Verification adds
    // one), a part delivery moves the PO there; without one it stays Ordered, as before.
    $hasPart = (bool)$conn->query("SELECT 1 FROM purchase_order_statuses WHERE stage = 'part_delivered' AND is_active = 1 LIMIT 1")->fetchColumn();
    ok('part delivered: not everything is in - Partially delivered (or Ordered with no such status)', $r['all_received'] === false && $get($po)['stage'] === ($hasPart ? 'part_delivered' : 'ordered'));
    ok('more than ordered is refused', refused(function () use ($conn, $ctx, $po, $mouse) { PurchaseOrdersService::receiveLines($conn, $ctx, $po, [$mouse => 5]); }));
    $r = PurchaseOrdersService::receiveLines($conn, $ctx, $po, [$mouse => 4], true);
    ok('everything in, with "mark it delivered": Delivered', $r['all_received'] === true && $get($po)['stage'] === 'delivered' && $get($po)['delivered_date'] !== null);
    $h = $conn->query("SELECT new_value FROM purchase_order_audit WHERE purchase_order_id = $po AND field_name = 'received' ORDER BY id DESC LIMIT 1")->fetchColumn();
    ok('history says what arrived', is_string($h) && strpos($h, '4 of 4') === 0, (string)$h);
} finally {
    foreach ($made['po'] as $id) {
        $aids = $conn->query("SELECT entity_id FROM purchase_order_links WHERE purchase_order_id = " . (int)$id . " AND entity_type = 'asset'")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($aids as $aid) { $conn->exec("DELETE FROM asset_history WHERE asset_id = " . (int)$aid); $conn->exec("DELETE FROM assets WHERE id = " . (int)$aid . " AND hostname LIKE 'ZZLN-%'"); }
        $dids = $conn->query("SELECT entity_id FROM purchase_order_links WHERE purchase_order_id = " . (int)$id . " AND entity_type = 'consumable_delivery'")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($dids as $did) {
            $conn->exec("DELETE FROM consumable_audit WHERE delivery_id = " . (int)$did);
            $conn->exec("DELETE FROM consumable_movements WHERE delivery_id = " . (int)$did);
            $conn->exec("DELETE FROM consumable_deliveries WHERE id = " . (int)$did);
        }
        $conn->exec("DELETE FROM purchase_orders WHERE id = " . (int)$id);
    }
    foreach ($made['item'] as $id) {
        foreach (['consumable_audit', 'consumable_movements', 'consumable_stock', 'consumable_field_values'] as $t) { try { $conn->exec("DELETE FROM $t WHERE item_id = " . (int)$id); } catch (Throwable $e) {} }
        $conn->exec("DELETE FROM consumable_items WHERE id = " . (int)$id);
    }
    foreach ($made['type'] as $id) { try { $conn->exec("DELETE FROM consumable_audit WHERE type_id = " . (int)$id); } catch (Throwable $e) {} $conn->exec("DELETE FROM consumable_types WHERE id = " . (int)$id); }
    foreach ($made['cc'] as $id) $conn->exec("DELETE FROM cost_centres WHERE id = " . (int)$id);
    foreach ($made['supplier'] as $id) $conn->exec("DELETE FROM suppliers WHERE id = " . (int)$id);
    foreach ($made['settings'] as $k => $v) {
        if ($v === null) $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([$k]);
        else PurchaseOrdersService::writeSettings($conn, [$k => $v]);
    }
    $left = (int)$conn->query("SELECT COUNT(*) FROM purchase_orders WHERE title LIKE 'ZZ lines%'")->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM assets WHERE hostname LIKE 'ZZLN-%'")->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM consumable_items WHERE name LIKE 'ZZ Lines%'")->fetchColumn();
    ok('cleaned up', $left === 0, "$left left");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
