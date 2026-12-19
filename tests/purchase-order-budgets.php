<?php
/* 🔴 NEVER OVER THE WEB. See tests/web-exposure-guard.php. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Purchase orders - budgets (7.0.0 stage 3, discussion #533; wiki Purchase-Orders-Design
 * "Stage 3").
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest php tests/purchase-order-budgets.php
 *
 * Checks the budget year (a custom start, a day past the month's end), budget ids from the
 * numbering builder - with a counter, and without one (BDGT-2026-SW_LIC) where a clash is
 * refused and nothing half-made is kept - which POs may use a budget (issued only, same
 * currency, open), the budget picked for a PO from its cost centre, committed / spent /
 * remaining (net or gross, approved or ordered, below zero allowed), and warn or block
 * at Send for approval. ZZ rows only, removed at the end.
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
function refused(callable $f, string $code = ''): bool {
    try { $f(); } catch (ServiceError $e) { return $code === '' || $e->errorCode === $code; }
    return false;
}

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if (!PurchaseOrderBudgets::ready($conn) || !PurchaseOrderTax::ready($conn)) { echo "Run Database Verification first.\n"; exit(2); }

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_admin = 1 AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
$ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZ tester');
$tenant = getActiveTenantId($conn, $admin);
$pf = PurchaseOrderBudgets::numberingProfile();
$made = ['po' => [], 'budget' => [], 'cc' => [], 'rate' => [], 'list' => [], 'settings' => []];
$keys = array_merge(array_keys($pf['defaults']), ['po_budget_year_month', 'po_budget_year_day', 'po_budget_over', 'po_budget_commit', 'po_budget_counts', 'po_amounts_entered', 'po_lines_enabled']);
foreach ($keys as $k) {
    $st = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
    $st->execute([$k]);
    $v = $st->fetchColumn();
    $made['settings'][$k] = $v === false ? null : $v;
}
$countersBefore = $conn->query("SELECT counter_key, next_value FROM purchase_order_budget_number_counters")->fetchAll(PDO::FETCH_KEY_PAIR);
$stage = function (string $s) use ($conn) { return (int)$conn->query("SELECT id FROM purchase_order_statuses WHERE stage = " . $conn->quote($s) . " ORDER BY display_order LIMIT 1")->fetchColumn(); };
$bud = function (array $in) use ($conn, $ctx, &$made) { $id = PurchaseOrderBudgets::save($conn, $ctx, $in + ['currency' => 'GBP']); $made['budget'][] = $id; return $id; };
$po = function (array $in) use ($conn, $ctx, &$made) {
    $id = PurchaseOrdersService::save($conn, $ctx, $in + ['party_type' => 'other', 'party_name' => 'ZZ Budget Org', 'direction' => 'issued', 'currency' => 'GBP', 'po_date' => '2026-07-01']);
    $made['po'][] = $id;
    return $id;
};
$fig = function (int $b) use ($conn, $ctx) { return PurchaseOrderBudgets::get($conn, $ctx, $b); };

try {
    PurchaseOrdersService::writeSettings($conn, ['po_lines_enabled' => '0', 'po_amounts_entered' => 'net', 'po_budget_over' => 'warn', 'po_budget_commit' => 'approved', 'po_budget_counts' => 'net']);
    $conn->exec("DELETE FROM system_settings WHERE setting_key LIKE 'po\\_budget\\_number\\_%'");   // the default format
    NumberingEngine::config($conn, $pf, true);

    echo "\nThe budget year\n" . str_repeat('=', 72) . "\n";
    ok('a year starting 1 June: 1 Jun 2026 to 31 May 2027', PurchaseOrderBudgets::yearBounds(2026, 6, 1) === ['2026-06-01', '2027-05-31']);
    ok('31 May 2027 is still in budget year 2026', PurchaseOrderBudgets::yearOf('2027-05-31', 6, 1) === 2026);
    ok('1 June 2027 starts budget year 2027', PurchaseOrderBudgets::yearOf('2027-06-01', 6, 1) === 2027);
    ok('the default (1 January) is the calendar year', PurchaseOrderBudgets::yearBounds(2026, 1, 1) === ['2026-01-01', '2026-12-31']);
    ok('a start on the 31st in a 30-day month is the month\'s last day', PurchaseOrderBudgets::yearBounds(2026, 4, 31)[0] === '2026-04-30');
    ok('a 30 February start is refused by Settings', refused(function () use ($conn) { PurchaseOrdersService::saveSettings($conn, ['budget_year_month' => 2, 'budget_year_day' => 30]); }));
    PurchaseOrdersService::saveSettings($conn, ['budget_year_month' => 6, 'budget_year_day' => 1]);

    echo "\nIds from the numbering builder\n" . str_repeat('=', 72) . "\n";
    $b1 = $bud(['name' => 'ZZ Software licences', 'budget_year' => 2026, 'amount' => '40000']);
    $g = $fig($b1);
    ok('a budget gets an id by default: BDGT-2026-NNNN', (bool)preg_match('/^BDGT-2026-\d{4}$/', (string)$g['code']), (string)$g['code']);
    ok('its dates are stamped from the year\'s start', $g['starts_on'] === '2026-06-01' && $g['ends_on'] === '2027-05-31', $g['starts_on'] . ' ' . $g['ends_on']);
    PurchaseOrdersService::saveSettings($conn, ['budget_year_month' => 1, 'budget_year_day' => 1]);
    ok('moving the year\'s start later never moves an old budget', $fig($b1)['starts_on'] === '2026-06-01');
    PurchaseOrdersService::saveSettings($conn, ['budget_year_month' => 6, 'budget_year_day' => 1]);

    $conn->prepare("INSERT INTO purchase_order_budget_number_lists (name, display_order) VALUES ('ZZ Pool', 10)")->execute();
    $list = (int)$conn->lastInsertId(); $made['list'][] = $list;
    $conn->prepare("INSERT INTO purchase_order_budget_number_list_values (list_id, code, display_order) VALUES (?, 'SW_LIC', 10), (?, 'HW', 20)")->execute([$list, $list]);
    $sw = (int)$conn->query("SELECT id FROM purchase_order_budget_number_list_values WHERE list_id = $list AND code = 'SW_LIC'")->fetchColumn();
    $noSeq = [['t' => 'text', 'v' => 'ZZB'], ['t' => 'year'], ['t' => 'list', 'id' => $list]];
    $okFormat = true;
    try { NumberingEngine::validate($conn, $pf, $noSeq, 'yearly'); } catch (InvalidArgumentException $e) { $okFormat = false; }
    ok('a budget format may leave the counter out (#533: BDGT-2026-SW_LIC)', $okFormat);
    $poRefused = false;
    try { NumberingEngine::validate($conn, PurchaseOrdersService::numberingProfile(), [['t' => 'text', 'v' => 'PO'], ['t' => 'year']], 'yearly'); } catch (InvalidArgumentException $e) { $poRefused = true; }
    ok('POSITIVE CONTROL: a PO number format still needs its counter', $poRefused);
    PurchaseOrdersService::writeSettings($conn, ['po_budget_number_format' => json_encode($noSeq)]);
    NumberingEngine::config($conn, $pf, true);
    $b2 = $bud(['name' => 'ZZ Pool budget', 'budget_year' => 2026, 'amount' => '500', 'numbering' => [$list => $sw]]);
    ok('a budget is numbered ZZB-2026-SW_LIC', $fig($b2)['code'] === 'ZZB-2026-SW_LIC', (string)$fig($b2)['code']);
    $before = (int)$conn->query("SELECT COUNT(*) FROM purchase_order_budgets")->fetchColumn();
    ok('a second ZZB-2026-SW_LIC is refused', refused(function () use ($bud, $list, $sw) { $bud(['name' => 'ZZ Clash', 'budget_year' => 2026, 'amount' => '1', 'numbering' => [$list => $sw]]); }, 'duplicate_number'));
    ok('...and not kept half-made', (int)$conn->query("SELECT COUNT(*) FROM purchase_order_budgets")->fetchColumn() === $before);
    $conn->exec("DELETE FROM system_settings WHERE setting_key = 'po_budget_number_format'");
    NumberingEngine::config($conn, $pf, true);

    echo "\nWhich POs may use a budget\n" . str_repeat('=', 72) . "\n";
    ok('a received PO cannot use a budget', refused(function () use ($po, $b2) { $po(['title' => 'ZZ bud received', 'direction' => 'received', 'budget_id' => $b2]); }));
    ok('a PO in another currency cannot use a GBP budget', refused(function () use ($po, $b2) { $po(['title' => 'ZZ bud eur', 'currency' => 'EUR', 'budget_id' => $b2]); }));
    $conn->prepare("INSERT INTO cost_centres (tenant_id, code, name, is_active) VALUES (?, 'ZZCC1', 'ZZ Budget CC', 1)")->execute([$tenant]);
    $cc = (int)$conn->lastInsertId(); $made['cc'][] = $cc;
    $b3 = $bud(['name' => 'ZZ CC budget', 'budget_year' => 2026, 'amount' => '1000', 'cost_centre_id' => $cc]);
    $auto = $po(['title' => 'ZZ bud auto', 'cost_centre_id' => $cc, 'total' => '100']);
    ok('an issued PO saved without a budget gets its cost centre\'s only budget', PurchaseOrdersService::get($conn, $ctx, $auto)['budget_id'] === $b3);
    $none = $po(['title' => 'ZZ bud chosen none', 'cost_centre_id' => $cc, 'total' => '100', 'budget_id' => '']);
    ok('...but "no budget" chosen on purpose stays no budget', PurchaseOrdersService::get($conn, $ctx, $none)['budget_id'] === null);

    echo "\nCommitted, spent and remaining\n" . str_repeat('=', 72) . "\n";
    $std = PurchaseOrderTax::saveRate($conn, ['name' => 'ZZ Bud 20', 'percent' => '20']);
    $made['rate'][] = $std;
    $a = $po(['title' => 'ZZ bud approved', 'budget_id' => $b2, 'total' => '1000', 'tax_rate_id' => $std, 'status_id' => $stage('approved')]);
    $g = $fig($b2);
    ok('an approved PO is committed at its net (1000, not 1200)', near($g['committed'], 1000), (string)$g['committed']);
    ok('remaining goes below zero (500 - 1000 = -500) and says so', near($g['remaining'], -500) && $g['over'] === true, (string)$g['remaining']);
    PurchaseOrdersService::writeSettings($conn, ['po_budget_counts' => 'gross']);
    ok('Budgets count gross: committed 1200', near($fig($b2)['committed'], 1200));
    PurchaseOrdersService::writeSettings($conn, ['po_budget_counts' => 'net', 'po_budget_commit' => 'ordered']);
    ok('Count once ordered: an approved PO is not committed yet', near($fig($b2)['committed'], 0));
    PurchaseOrdersService::writeSettings($conn, ['po_budget_commit' => 'approved']);
    $n = $po(['title' => 'ZZ bud new', 'budget_id' => $b2, 'total' => '50', 'status_id' => $stage('new')]);
    ok('a PO still being registered is not committed', near($fig($b2)['committed'], 1000));
    $rows = array_column($fig($b2)['purchase_orders'], 'counts_as', 'id');
    ok('the budget lists its POs and how each counts', ($rows[$a] ?? '') === 'committed' && ($rows[$n] ?? '') === 'pending', json_encode($rows));

    echo "\nGoing over\n" . str_repeat('=', 72) . "\n";
    $c = PurchaseOrderBudgets::checkPo($conn, $n);
    ok('the check: -500 left before it, -550 after', near($c['remaining_before'], -500) && near($c['remaining_after'], -550) && $c['over'], json_encode($c));
    ok('warn (the default): nothing is refused', !refused(function () use ($conn, $n) { PurchaseOrderBudgets::enforce($conn, $n); }));
    PurchaseOrdersService::writeSettings($conn, ['po_budget_over' => 'block']);
    ok('block: Send for approval is refused', refused(function () use ($conn, $ctx, $n) { PurchaseOrdersService::sendForApproval($conn, $ctx, $n); }, 'over_budget'));
    $fits = $po(['title' => 'ZZ bud fits', 'budget_id' => $b3, 'total' => '10']);
    ok('POSITIVE CONTROL: block lets a PO that fits through the budget check', !refused(function () use ($conn, $fits) { PurchaseOrderBudgets::enforce($conn, $fits); }));
    PurchaseOrdersService::writeSettings($conn, ['po_budget_over' => 'warn']);

    echo "\nClosing and deleting\n" . str_repeat('=', 72) . "\n";
    ok('a budget POs use cannot be deleted', refused(function () use ($conn, $ctx, $b2) { PurchaseOrderBudgets::delete($conn, $ctx, $b2); }, 'in_use'));
    PurchaseOrderBudgets::save($conn, $ctx, ['is_active' => 0], $b2);
    ok('a closed budget cannot be picked for another PO', refused(function () use ($po, $b2) { $po(['title' => 'ZZ bud closed', 'budget_id' => $b2, 'total' => '1']); }));
    ok('...but the PO that has it keeps it when edited', !refused(function () use ($conn, $ctx, $a, $b2) { PurchaseOrdersService::save($conn, $ctx, ['title' => 'ZZ bud approved (edited)', 'budget_id' => $b2], $a); }));
    ok('its currency cannot change while POs use it', refused(function () use ($conn, $ctx, $b2) { PurchaseOrderBudgets::save($conn, $ctx, ['currency' => 'EUR'], $b2); }));
    $empty = $bud(['name' => 'ZZ Empty', 'budget_year' => 2026, 'amount' => '1']);
    PurchaseOrderBudgets::delete($conn, $ctx, $empty);
    ok('an unused budget can be deleted', !(bool)$conn->query("SELECT 1 FROM purchase_order_budgets WHERE id = $empty")->fetchColumn());

    echo "\nOrdered, delivered and the actual cost (slice 3)\n" . str_repeat('=', 72) . "\n";
    ok('Ordered and Delivered statuses exist (Database Verification adds one each)', $stage('ordered') > 0 && $stage('delivered') > 0);
    PurchaseOrderBudgets::save($conn, $ctx, ['is_active' => 1, 'amount' => '5000'], $b2);
    // $a: net 1000 + 20% tax, committed on $b2.
    PurchaseOrdersService::save($conn, $ctx, ['status_id' => $stage('ordered')], $a);
    ok('Ordered still counts as committed', near($fig($b2)['committed'], 1000) && near($fig($b2)['spent'], 0));
    PurchaseOrdersService::save($conn, $ctx, ['status_id' => $stage('delivered')], $a);
    $p = PurchaseOrdersService::get($conn, $ctx, $a);
    ok('Delivered stamps the day', $p['delivered_date'] === gmdate('Y-m-d'), (string)$p['delivered_date']);
    $g = $fig($b2);
    ok('Delivered moves it from committed to spent (net 1000)', near($g['committed'], 0) && near($g['spent'], 1000), $g['committed'] . '/' . $g['spent']);
    PurchaseOrdersService::save($conn, $ctx, ['actual_cost' => '900'], $a);   // typed net, like the PO
    $p = PurchaseOrdersService::get($conn, $ctx, $a);
    ok('the actual cost is kept net (900) and gross (1080, by the PO\'s own ratio)', near($p['actual_net'], 900) && near($p['actual_cost'], 1080), $p['actual_net'] . '/' . $p['actual_cost']);
    ok('spent is the actual cost (900), not the PO (1000)', near($fig($b2)['spent'], 900));
    $c2 = PurchaseOrderBudgets::checkPo($conn, $a);
    ok('the PO\'s own "left after this PO" uses its actual cost too (5000 - 900 = 4100)', near($c2['amount'], 900) && near($c2['remaining_after'], 4100), json_encode($c2));
    PurchaseOrdersService::writeSettings($conn, ['po_budget_counts' => 'gross']);
    ok('...or its gross (1080) when budgets count gross', near($fig($b2)['spent'], 1080));
    PurchaseOrdersService::writeSettings($conn, ['po_budget_counts' => 'net']);
    PurchaseOrdersService::save($conn, $ctx, ['status_id' => $stage('archived')], $a);
    ok('archiving a delivered PO keeps it spent', near($fig($b2)['spent'], 900) && PurchaseOrdersService::get($conn, $ctx, $a)['delivered_date'] !== null);
    PurchaseOrdersService::save($conn, $ctx, ['status_id' => $stage('approved')], $a);
    ok('moving it back to Approved takes the delivery off again', PurchaseOrdersService::get($conn, $ctx, $a)['delivered_date'] === null && near($fig($b2)['spent'], 0) && near($fig($b2)['committed'], 1000));
    PurchaseOrdersService::save($conn, $ctx, ['actual_cost' => ''], $a);
    ok('an emptied actual cost is gone', PurchaseOrdersService::get($conn, $ctx, $a)['actual_cost'] === null);
    $hist = $conn->query("SELECT field_name FROM purchase_order_audit WHERE purchase_order_id = $a")->fetchAll(PDO::FETCH_COLUMN);
    ok('history shows the actual cost, not the worked-out net', in_array('actual_cost', $hist, true) && !in_array('actual_net', $hist, true));

    // Block at Ordered: $b2 has 5000 - 1000 committed = 4000 left.
    PurchaseOrdersService::writeSettings($conn, ['po_budget_over' => 'block']);
    $big = $po(['title' => 'ZZ bud big', 'budget_id' => $b2, 'total' => '4500', 'status_id' => $stage('approved')]);
    ok('block: marking a PO Ordered that would take its budget over is refused', refused(function () use ($conn, $ctx, $big, $stage) { PurchaseOrdersService::save($conn, $ctx, ['status_id' => $stage('ordered')], $big); }, 'over_budget'));
    PurchaseOrdersService::save($conn, $ctx, ['total' => '3500'], $big);
    ok('POSITIVE CONTROL: lowered to fit, it can be marked Ordered', !refused(function () use ($conn, $ctx, $big, $stage) { PurchaseOrdersService::save($conn, $ctx, ['status_id' => $stage('ordered')], $big); }));
    PurchaseOrdersService::writeSettings($conn, ['po_budget_over' => 'warn']);

    echo "\nHistory\n" . str_repeat('=', 72) . "\n";
    PurchaseOrdersService::save($conn, $ctx, ['budget_id' => $b3], $none);
    $h = $conn->query("SELECT new_value FROM purchase_order_audit WHERE purchase_order_id = $none AND field_name = 'budget_id'")->fetchColumn();
    ok('history names the budget', is_string($h) && strpos($h, 'ZZ CC budget') !== false, (string)$h);
} finally {
    foreach ($made['po'] as $id) $conn->exec("DELETE FROM purchase_orders WHERE id = " . (int)$id);
    foreach ($made['budget'] as $id) $conn->exec("DELETE FROM purchase_order_budgets WHERE id = " . (int)$id);
    foreach ($made['list'] as $id) $conn->exec("DELETE FROM purchase_order_budget_number_lists WHERE id = " . (int)$id);
    foreach ($made['rate'] as $id) $conn->exec("DELETE FROM purchase_order_tax_rates WHERE id = " . (int)$id);
    foreach ($made['cc'] as $id) $conn->exec("DELETE FROM cost_centres WHERE id = " . (int)$id);
    // The counters: back to what they were (a test must not move the install's next id).
    $conn->exec("DELETE FROM purchase_order_budget_number_counters");
    $ins = $conn->prepare("INSERT INTO purchase_order_budget_number_counters (counter_key, next_value) VALUES (?, ?)");
    foreach ($countersBefore as $k => $v) $ins->execute([$k, $v]);
    foreach ($made['settings'] as $k => $v) {
        if ($v === null) $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([$k]);
        else PurchaseOrdersService::writeSettings($conn, [$k => $v]);
    }
    $left = (int)$conn->query("SELECT COUNT(*) FROM purchase_orders WHERE title LIKE 'ZZ bud%'")->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM purchase_order_budgets WHERE name LIKE 'ZZ %'")->fetchColumn();
    ok('cleaned up', $left === 0, "$left left");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
