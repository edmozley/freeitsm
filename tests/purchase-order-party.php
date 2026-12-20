<?php
/* 🔴 NEVER OVER THE WEB. See tests/web-exposure-guard.php. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * One organisation at a glance (7.0.0): the list filtered to one supplier, customer company or
 * one-off organisation, and PurchaseOrdersService::partySummary() above it.
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest php tests/purchase-order-party.php
 *
 * A ZZ supplier with POs this year and last, issued and received, in GBP and EUR, one rejected:
 * the counts (all, still open, waiting), the value issued and received this year and last - per
 * currency, never added across, the rejected PO never counted - the 12 months (this month's
 * value in this month's bar), the statuses; the list filters by supplier, by customer company
 * and by a one-off's exact name (not a near one); and someone without the module sees nothing.
 * ZZ rows only, removed in finally; the PO counters put back.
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
$made = ['po' => [], 'supplier' => [], 'analyst' => []];
$poCounters = $conn->query("SELECT counter_key, next_value FROM purchase_order_number_counters")->fetchAll(PDO::FETCH_KEY_PAIR);
$stage = function (string $s) use ($conn) { return (int)$conn->query("SELECT id FROM purchase_order_statuses WHERE stage = " . $conn->quote($s) . " ORDER BY display_order LIMIT 1")->fetchColumn(); };

try {
    $conn->prepare("INSERT INTO suppliers (legal_name, trading_name, is_active) VALUES ('ZZPP Harbour Supplies Ltd', 'ZZPP Harbour Supplies', 1)")->execute();
    $sup = (int)$conn->lastInsertId(); $made['supplier'][] = $sup;
    $y = (int)gmdate('Y'); $today = gmdate('Y-m-d'); $thisMonth = gmdate('Y-m');
    $po = function (array $in) use ($conn, $ctx, &$made) {
        $id = PurchaseOrdersService::save($conn, $ctx, $in + ['title' => 'ZZPP order', 'party_type' => 'supplier', 'currency' => 'GBP']);
        $made['po'][] = $id; return $id;
    };
    $po(['direction' => 'issued', 'supplier_id' => $sup, 'total' => '1000', 'po_date' => $today]);
    $po(['direction' => 'issued', 'supplier_id' => $sup, 'total' => '250', 'po_date' => $today]);
    $rej = $po(['direction' => 'issued', 'supplier_id' => $sup, 'total' => '9999', 'po_date' => $today]);
    PurchaseOrdersService::save($conn, $ctx, ['status_id' => $stage('rejected')], $rej);
    $po(['direction' => 'received', 'supplier_id' => $sup, 'total' => '400', 'po_date' => $today]);
    $po(['direction' => 'issued', 'supplier_id' => $sup, 'total' => '700', 'po_date' => ($y - 1) . '-06-15']);
    $po(['direction' => 'issued', 'supplier_id' => $sup, 'total' => '300', 'currency' => 'EUR', 'po_date' => $today]);
    $arch = $po(['direction' => 'issued', 'supplier_id' => $sup, 'total' => '50', 'po_date' => $today]);
    PurchaseOrdersService::save($conn, $ctx, ['status_id' => $stage('archived')], $arch);

    echo "\nThe summary\n" . str_repeat('=', 72) . "\n";
    $s = PurchaseOrdersService::partySummary($conn, $ctx, ['supplier_id' => $sup]);
    ok('named as the supplier', $s['name'] === 'ZZPP Harbour Supplies' && $s['kind'] === 'supplier', $s['name']);
    ok('every PO counted (7)', $s['count'] === 7, (string)$s['count']);
    ok('still open leaves out rejected and archived (5)', $s['open'] === 5, (string)$s['open']);
    ok('waiting counts the ones in a waiting status', $s['waiting'] === 5, (string)$s['waiting']);
    $gbp = array_values(array_filter($s['money'], function ($m) { return $m['currency'] === 'GBP'; }))[0] ?? null;
    $eur = array_values(array_filter($s['money'], function ($m) { return $m['currency'] === 'EUR'; }))[0] ?? null;
    ok('one money block per currency, never added together', $gbp && $eur && count($s['money']) === 2);
    ok('issued this year: 1000 + 250 + 50 (archived still counts), the rejected 9999 never', ($gbp['issued'][0] ?? 0) == 1300, json_encode($gbp['issued'] ?? null));
    ok('issued last year: 700', ($gbp['issued'][1] ?? 0) == 700);
    ok('received this year, on its own: 400', ($gbp['received'][0] ?? 0) == 400);
    ok('EUR on its own: 300', ($eur['issued'][0] ?? 0) == 300);
    $m = array_values(array_filter($gbp['months'] ?? [], function ($x) use ($thisMonth) { return $x['month'] === $thisMonth; }))[0] ?? null;
    ok('12 months, ending with this month, its bars holding this month\'s value', count($gbp['months']) === 12 && end($gbp['months'])['month'] === $thisMonth && ($m['issued'] ?? 0) == 1300 && ($m['received'] ?? 0) == 400, json_encode($m));
    $rejRow = array_values(array_filter($s['statuses'], function ($x) { return $x['stage'] === 'rejected'; }))[0] ?? null;
    ok('statuses counted, the rejected one included there', $rejRow && $rejRow['count'] === 1 && array_sum(array_column($s['statuses'], 'count')) === 7);
    ok('a link to the supplier\'s page in People', ($s['link'] ?? '') === 'people/supplier.php?id=' . $sup, (string)$s['link']);

    echo "\nThe list, filtered to one organisation\n" . str_repeat('=', 72) . "\n";
    ok('by supplier: its 7', count(PurchaseOrdersService::list($conn, $ctx, ['supplier_id' => $sup])) === 7);
    $o1 = $po(['direction' => 'received', 'party_type' => 'other', 'party_name' => 'ZZPP One-off Dental', 'total' => '80', 'po_date' => $today]);
    $po(['direction' => 'received', 'party_type' => 'other', 'party_name' => 'ZZPP One-off Dental Group', 'total' => '90', 'po_date' => $today]);
    $one = PurchaseOrdersService::list($conn, $ctx, ['party_name' => 'ZZPP One-off Dental']);
    ok('a one-off by its exact name - not one whose name only starts the same', count($one) === 1 && $one[0]['id'] === $o1, json_encode(array_column($one, 'party')));
    $s2 = PurchaseOrdersService::partySummary($conn, $ctx, ['party_name' => 'ZZPP One-off Dental']);
    ok('...its summary: no People link (no record behind it)', $s2['count'] === 1 && $s2['link'] === null && $s2['kind'] === 'other');
    $tenant = getActiveTenantId($conn, $admin);
    $c1 = $po(['direction' => 'received', 'party_type' => 'customer', 'customer_tenant_id' => $tenant, 'total' => '60', 'po_date' => $today]);
    $cust = PurchaseOrdersService::list($conn, $ctx, ['customer_tenant_id' => $tenant]);
    ok('a customer company: its POs as the customer (not ones merely in that company)', in_array($c1, array_column($cust, 'id'), true) && !array_filter($cust, function ($r) { return $r['party_type'] !== 'customer'; }));
    // 7.1: the list's cost centre filter - 'none' is the POs with no cost centre (the ZZPP ones have none).
    $noCc = PurchaseOrdersService::list($conn, $ctx, ['cost_centre_id' => 'none', 'q' => 'ZZPP', 'limit' => 500]);
    $withCc = (int)$conn->query("SELECT COUNT(*) FROM purchase_orders WHERE cost_centre_id IS NOT NULL")->fetchColumn();
    ok('cost centre filter "none": only POs with no cost centre, ours among them', $noCc && !array_filter($noCc, fn($r) => $r['cost_centre_id'] !== null) && in_array($o1, array_column($noCc, 'id'), true), (string)count($noCc));
    if ($withCc) {
        $one = (int)$conn->query("SELECT cost_centre_id FROM purchase_orders WHERE cost_centre_id IS NOT NULL LIMIT 1")->fetchColumn();
        $byCc = PurchaseOrdersService::list($conn, $ctx, ['cost_centre_id' => $one, 'limit' => 500]);
        ok('...and one cost centre: only its POs', $byCc && !array_filter($byCc, fn($r) => $r['cost_centre_id'] !== $one), (string)count($byCc));
    }
    $refused = null;
    try { PurchaseOrdersService::partySummary($conn, $ctx, []); } catch (ServiceError $e) { $refused = $e->errorCode; }
    ok('no organisation named: refused', $refused === 'invalid_field');

    echo "\nThe Dashboard: every PO at a glance (overview)\n" . str_repeat('=', 72) . "\n";
    $all = PurchaseOrdersService::overview($conn, $ctx);
    ok('every PO this person can see, not just one organisation', $all['kind'] === 'all' && $all['capped'] === false && $all['count'] === count(PurchaseOrdersService::list($conn, $ctx, ['limit' => 500])), (string)$all['count']);
    $agbp = array_values(array_filter($all['money'], function ($m) { return $m['currency'] === 'GBP'; }))[0] ?? ['top' => []];
    $mine = array_values(array_filter($agbp['top'], function ($o) use ($sup) { return ($o['party']['supplier_id'] ?? null) === $sup; }))[0] ?? null;
    ok('the busiest organisations: ours, last 12 months only - 1000 + 250 + 50 issued, 400 received (last year and the rejected left out)',
        $mine && $mine['name'] === 'ZZPP Harbour Supplies' && $mine['issued'] == 1300 && $mine['received'] == 400 && $mine['count'] === 4, json_encode($mine));
    $tops = array_map(function ($o) { return $o['issued'] + $o['received']; }, $agbp['top']);
    $sorted = $tops; rsort($sorted);
    ok('...busiest first, at most 8, each currency its own list', $tops === $sorted && count($tops) <= 8 && !array_filter($agbp['top'], function ($o) { return !isset($o['party']); }));

    echo "\nOnly what the person can see\n" . str_repeat('=', 72) . "\n";
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules) VALUES ('zz_pp_none', 'x', 'ZZPP None', 'zzpp@example.invalid', 1, 0, 0)")->execute();
    $none = (int)$conn->lastInsertId(); $made['analyst'][] = $none;
    $nctx = new ActorContext($none, null, 'ui', 'en', 'ZZPP None');
    $err = null;
    try { PurchaseOrdersService::partySummary($conn, $nctx, ['supplier_id' => $sup]); } catch (Throwable $e) { $err = get_class($e); }
    ok('someone without Purchase orders gets nothing', $err !== null, (string)$err);
    $err = null;
    try { PurchaseOrdersService::overview($conn, $nctx); } catch (Throwable $e) { $err = get_class($e); }
    ok('...and no Dashboard figures either', $err !== null, (string)$err);
} finally {
    foreach ($made['po'] as $id) $conn->exec("DELETE FROM purchase_orders WHERE id = " . (int)$id);
    foreach ($made['supplier'] as $id) $conn->exec("DELETE FROM suppliers WHERE id = " . (int)$id);
    foreach ($made['analyst'] as $id) $conn->exec("DELETE FROM analysts WHERE id = " . (int)$id);
    $conn->exec("DELETE FROM purchase_order_number_counters");
    $ins = $conn->prepare("INSERT INTO purchase_order_number_counters (counter_key, next_value) VALUES (?, ?)");
    foreach ($poCounters as $k => $v) $ins->execute([$k, $v]);
    $left = (int)$conn->query("SELECT COUNT(*) FROM purchase_orders WHERE title = 'ZZPP order'")->fetchColumn();
    ok('cleaned up', $left === 0, "$left left");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
