<?php
/* 🔴 NEVER OVER THE WEB. See tests/web-exposure-guard.php. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Purchase orders - tax (7.0.0 stage 3, wiki Purchase-Orders-Design "Stage 3").
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest php tests/purchase-order-tax.php
 *
 * Checks PurchaseOrderTax::split() (net and gross typing, the cent left over going to the
 * tax), the rates list (default, retire, delete only when unused), and PurchaseOrdersService
 * saving net, tax and gross: on the total and per line; the percent COPIED so editing a rate
 * never changes an old PO; "Amounts are entered" stamped per PO; changing only the rate
 * re-splitting the amount as it was typed; a retired rate refused on a new PO but kept on
 * the PO that has it; history naming the rate. ZZ rows only, removed at the end.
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
function near($a, $b): bool { return $a !== null && abs((float)$a - (float)$b) < 0.001; }

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if (!PurchaseOrdersService::ready($conn) || !PurchaseOrderTax::ready($conn)) { echo "Run Database Verification first.\n"; exit(2); }

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_admin = 1 AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
$ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZ tester');
$made = ['po' => [], 'rate' => [], 'settings' => []];
foreach (['po_lines_enabled', 'po_amounts_entered'] as $k) {
    $st = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
    $st->execute([$k]);
    $v = $st->fetchColumn();
    $made['settings'][$k] = $v === false ? null : $v;
}
$oldDefault = $conn->query("SELECT id FROM purchase_order_tax_rates WHERE is_default = 1")->fetchColumn();
$reg = function (array $in) use ($conn, $ctx, &$made) {
    $id = PurchaseOrdersService::save($conn, $ctx, $in + ['party_type' => 'other', 'party_name' => 'ZZ Tax Org', 'direction' => 'issued', 'currency' => 'GBP']);
    $made['po'][] = $id;
    return $id;
};
$get = function (int $id) use ($conn, $ctx) { return PurchaseOrdersService::get($conn, $ctx, $id); };

try {
    echo "\nThe split\n" . str_repeat('=', 72) . "\n";
    $s = PurchaseOrderTax::split(100, 20, false);
    ok('net 100 at 20% = tax 20, total 120', near($s['net'], 100) && near($s['tax'], 20) && near($s['gross'], 120));
    $s = PurchaseOrderTax::split(120, 20, true);
    ok('120 including 20% = net 100, tax 20', near($s['net'], 100) && near($s['tax'], 20) && near($s['gross'], 120));
    $s = PurchaseOrderTax::split(100, 20, true);
    ok('100 including 20%: net 83.33 + tax 16.67 adds up to exactly 100', near($s['net'], 83.33) && near($s['tax'], 16.67) && near($s['net'] + $s['tax'], 100));
    $s = PurchaseOrderTax::split(99.99, 0, false);
    ok('a 0% rate adds nothing', near($s['tax'], 0) && near($s['gross'], 99.99));
    $s = PurchaseOrderTax::split(10.005, null, false);
    ok('no rate: the amount, to the cent', near($s['gross'], 10.01) && near($s['tax'], 0), json_encode($s));

    echo "\nWithout a rate - as before stage 3\n" . str_repeat('=', 72) . "\n";
    PurchaseOrdersService::writeSettings($conn, ['po_lines_enabled' => '0', 'po_amounts_entered' => 'net']);
    $plain = $reg(['title' => 'ZZ tax plain', 'total' => '1000']);
    $p = $get($plain);
    ok('a PO saved with no rate keeps the total typed', near($p['total'], 1000));
    ok('...and every tax field empty', $p['total_net'] === null && $p['total_tax'] === null && $p['tax_rate_id'] === null && $p['prices_include_tax'] === null);

    echo "\nRates\n" . str_repeat('=', 72) . "\n";
    $std = PurchaseOrderTax::saveRate($conn, ['name' => 'ZZ Standard', 'percent' => '20', 'is_default' => 1]);
    $zero = PurchaseOrderTax::saveRate($conn, ['name' => 'ZZ Zero', 'percent' => '0']);
    $spare = PurchaseOrderTax::saveRate($conn, ['name' => 'ZZ Spare', 'percent' => '5,5']);
    $made['rate'] = [$std, $zero, $spare];
    $rates = array_column(PurchaseOrderTax::rates($conn), null, 'id');
    ok('a rate is saved with its percent', near($rates[$std]['percent'], 20));
    ok('a comma is read as the decimal point (5,5 = 5.5)', near($rates[$spare]['percent'], 5.5));
    ok('one default only', count(array_filter($rates, function ($r) { return $r['is_default']; })) === 1 && $rates[$std]['is_default']);
    $bad = null;
    try { PurchaseOrderTax::saveRate($conn, ['name' => 'ZZ Bad', 'percent' => '120']); } catch (ServiceError $e) { $bad = $e; }
    ok('a rate over 100% is refused', $bad !== null);
    $bad = null;
    try { PurchaseOrderTax::saveRate($conn, ['name' => 'ZZ Bad', 'percent' => 'abc']); } catch (ServiceError $e) { $bad = $e; }
    ok('a rate that is not a number is refused', $bad !== null);

    echo "\nOn the total (amounts typed net)\n" . str_repeat('=', 72) . "\n";
    $a = $reg(['title' => 'ZZ tax net', 'total' => '1000', 'tax_rate_id' => $std]);
    $p = $get($a);
    ok('net 1000 at 20%: total 1200', near($p['total'], 1200), (string)$p['total']);
    ok('net and tax are stored', near($p['total_net'], 1000) && near($p['total_tax'], 200));
    ok('the rate and its percent are on the PO', $p['tax_rate_id'] === $std && near($p['tax_percent'], 20) && $p['tax_rate'] === 'ZZ Standard', json_encode([$p['tax_rate_id'], $std, $p['tax_percent'], $p['tax_rate']]));
    ok('it is stamped as typed net', $p['prices_include_tax'] === false);

    PurchaseOrderTax::saveRate($conn, ['name' => 'ZZ Standard', 'percent' => '22', 'is_default' => 1], $std);
    $p = $get($a);
    ok('editing the rate (20 -> 22%) never changes the old PO', near($p['tax_percent'], 20) && near($p['total'], 1200), $p['tax_percent'] . ' / ' . $p['total']);
    PurchaseOrdersService::save($conn, $ctx, ['title' => 'ZZ tax net (renamed)'], $a);
    $p = $get($a);
    ok('changing only the title leaves the tax alone', near($p['total'], 1200) && near($p['tax_percent'], 20));
    PurchaseOrdersService::save($conn, $ctx, ['tax_rate_id' => $zero], $a);
    $p = $get($a);
    ok('changing only the rate re-splits the amount as typed (net 1000 at 0% = 1000, not 1200)', near($p['total'], 1000) && near($p['total_tax'], 0), (string)$p['total']);
    PurchaseOrdersService::save($conn, $ctx, ['tax_rate_id' => $std], $a);
    $p = $get($a);
    ok('...and back to Standard takes TODAY\'s percent (22%): 1220', near($p['total'], 1220) && near($p['tax_percent'], 22), (string)$p['total']);
    PurchaseOrdersService::save($conn, $ctx, ['tax_rate_id' => ''], $a);
    $p = $get($a);
    ok('No tax clears the tax fields and keeps the amount typed', near($p['total'], 1000) && $p['total_tax'] === null && $p['tax_rate_id'] === null, (string)$p['total']);

    echo "\nAmounts typed including tax\n" . str_repeat('=', 72) . "\n";
    PurchaseOrdersService::writeSettings($conn, ['po_amounts_entered' => 'gross']);
    PurchaseOrderTax::saveRate($conn, ['name' => 'ZZ Standard', 'percent' => '20', 'is_default' => 1], $std);
    $g = $reg(['title' => 'ZZ tax gross', 'total' => '1200', 'tax_rate_id' => $std]);
    $p = $get($g);
    ok('1200 including 20%: net 1000, tax 200, total 1200', near($p['total'], 1200) && near($p['total_net'], 1000) && near($p['total_tax'], 200));
    ok('it is stamped as typed including tax', $p['prices_include_tax'] === true);
    PurchaseOrdersService::writeSettings($conn, ['po_amounts_entered' => 'net']);
    PurchaseOrdersService::save($conn, $ctx, ['total' => '1200'], $g);
    $p = $get($g);
    ok('the setting changed later: the PO is still edited the way it was typed (1200 stays 1200)', near($p['total'], 1200) && near($p['total_net'], 1000), (string)$p['total']);
    PurchaseOrdersService::save($conn, $ctx, ['tax_rate_id' => $zero], $g);
    $p = $get($g);
    ok('changing only the rate of a gross-typed PO keeps the 1200 typed', near($p['total'], 1200) && near($p['total_tax'], 0), (string)$p['total']);

    echo "\nPer line\n" . str_repeat('=', 72) . "\n";
    PurchaseOrdersService::writeSettings($conn, ['po_lines_enabled' => '1']);
    $l = $reg(['title' => 'ZZ tax lines', 'lines' => [
        ['description' => 'ZZ laptop', 'quantity' => 2, 'unit_price' => 500, 'tax_rate_id' => $std],
        ['description' => 'ZZ book', 'quantity' => 10, 'unit_price' => 12.5, 'tax_rate_id' => ''],
    ]]);
    $p = $get($l);
    ok('lines: net 1125 + tax 200 = total 1325', near($p['total_net'], 1125) && near($p['total_tax'], 200) && near($p['total'], 1325), $p['total_net'] . '/' . $p['total_tax'] . '/' . $p['total']);
    ok('the header rate is empty - each line has its own', $p['tax_rate_id'] === null);
    $ln = $p['lines'];
    ok('a taxed line keeps its net, tax and percent', near($ln[0]['line_net'], 1000) && near($ln[0]['line_tax'], 200) && near($ln[0]['tax_percent'], 20));
    ok('an untaxed line has none', $ln[1]['tax_percent'] === null && $ln[1]['line_tax'] === null);
    ok('the line total is still quantity x price as typed', near($ln[0]['line_total'], 1000));
    $nl = $reg(['title' => 'ZZ tax lines none', 'lines' => [['description' => 'ZZ thing', 'quantity' => 3, 'unit_price' => 10]]]);
    $p = $get($nl);
    ok('lines with no rate add up as before (30, no tax fields)', near($p['total'], 30) && $p['total_tax'] === null);
    PurchaseOrdersService::writeSettings($conn, ['po_lines_enabled' => '0']);

    echo "\nRetiring and deleting\n" . str_repeat('=', 72) . "\n";
    $keep = $reg(['title' => 'ZZ tax keep', 'total' => '50', 'tax_rate_id' => $spare]);
    PurchaseOrderTax::saveRate($conn, ['name' => 'ZZ Spare', 'percent' => '5.5', 'is_active' => 0], $spare);
    $bad = null;
    try { $reg(['title' => 'ZZ tax retired', 'total' => '10', 'tax_rate_id' => $spare]); } catch (ServiceError $e) { $bad = $e; }
    ok('a retired rate cannot be put on a new PO', $bad !== null);
    $bad = null;
    try { PurchaseOrdersService::save($conn, $ctx, ['total' => '60', 'tax_rate_id' => $spare], $keep); } catch (ServiceError $e) { $bad = $e; }
    ok('...but the PO that has it keeps it when edited', $bad === null && near($get($keep)['total'], 63.3), $bad ? $bad->getMessage() : (string)$get($keep)['total']);
    ok('a retired rate is not offered (active list)', !in_array($spare, array_column(PurchaseOrderTax::rates($conn, true), 'id'), true));
    $bad = null;
    try { PurchaseOrderTax::deleteRate($conn, $std); } catch (ServiceError $e) { $bad = $e; }
    ok('a rate in use cannot be deleted', $bad !== null && $bad->errorCode === 'in_use');
    $unused = PurchaseOrderTax::saveRate($conn, ['name' => 'ZZ Unused', 'percent' => '1']);
    PurchaseOrderTax::deleteRate($conn, $unused);
    ok('POSITIVE CONTROL: an unused rate can be deleted', !(bool)$conn->query("SELECT 1 FROM purchase_order_tax_rates WHERE id = " . (int)$unused)->fetchColumn());

    echo "\nHistory\n" . str_repeat('=', 72) . "\n";
    $hist = $conn->query("SELECT field_name, new_value FROM purchase_order_audit WHERE purchase_order_id = " . (int)$a)->fetchAll(PDO::FETCH_ASSOC);
    $fields = array_column($hist, 'field_name');
    ok('history records the rate by name', (bool)array_filter($hist, function ($h) { return $h['field_name'] === 'tax_rate_id' && strpos((string)$h['new_value'], 'ZZ Zero (0%)') === 0; }), json_encode($hist));
    ok('...not the worked-out net and tax', !in_array('total_net', $fields, true) && !in_array('total_tax', $fields, true) && !in_array('tax_percent', $fields, true));
} finally {
    foreach ($made['po'] as $id) $conn->exec("DELETE FROM purchase_orders WHERE id = " . (int)$id);
    foreach ($made['rate'] as $id) $conn->exec("DELETE FROM purchase_order_tax_rates WHERE id = " . (int)$id);
    if ($oldDefault) $conn->exec("UPDATE purchase_order_tax_rates SET is_default = 1 WHERE id = " . (int)$oldDefault);
    foreach ($made['settings'] as $k => $v) {
        if ($v === null) $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([$k]);
        else PurchaseOrdersService::writeSettings($conn, [$k => $v]);
    }
    $left = (int)$conn->query("SELECT COUNT(*) FROM purchase_orders WHERE title LIKE 'ZZ tax%'")->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM purchase_order_tax_rates WHERE name LIKE 'ZZ %'")->fetchColumn();
    ok('cleaned up', $left === 0, "$left left");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
