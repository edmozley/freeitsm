<?php
/* 🔴 NEVER OVER THE WEB. A test writes to the real tables and only tidies up if it runs
   to the end. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * GH #614 (@acelr22): closing a PO, cost centres as billing locations, and the Dashboard by
 * cost centre.
 *
 *   - a cost centre's billing details (Bill to + address): set, cleaned, cleared, and used by a
 *     child with none of its own - name and address always from the SAME cost centre;
 *   - a PO's bill_to follows its cost centre;
 *   - Complete: offered from Approved to Delivered, moves to the company's Completed status,
 *     refused before approval and once finished;
 *   - the Dashboard's tiles and overview narrowed to one cost centre, and to the POs with none;
 *   - By cost centre: counts, open, approved, completed and value per currency, "none" last;
 *   - over HTTP (FREEITSM_TEST_URL): complete, by_cost_centre, a filtered dashboard, the pages.
 *
 * ZZ cost centres and purchase orders, removed in `finally`.
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<that install> php tests/purchase-order-cost-centre-billing.php
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/purchase_orders.php';
require_once __DIR__ . '/../includes/services/cost_centres.php';

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $expected !== $conn->query('SELECT DATABASE()')->fetchColumn()) {
    echo "SKIPPED: set FREEITSM_TEST_DATABASE to the throwaway database config.php uses.\n";
    exit(0);
}
if (!CostCentresService::billingReady($conn)) { echo "SKIPPED: run Database Verification first.\n"; exit(0); }
$url = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
$sessDir = rtrim(getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp', '/');

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? '  <- ' . (is_string($detail) ? $detail : json_encode($detail)) : '') . "\n"; }
}
function refused(callable $fn): string { try { $fn(); return ''; } catch (ServiceError $e) { return $e->getMessage(); } }
echo "\nPurchase orders: Complete, billing by cost centre, Dashboard by cost centre (GH #614)\n" . str_repeat('=', 78) . "\n";

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZ tester');
$tenant = (int)getActiveTenantId($conn, $admin);
$tag = 'ZZB' . strtoupper(bin2hex(random_bytes(2)));
$q = function (string $sql, array $a = []) use ($conn) { $s = $conn->prepare($sql); $s->execute($a); return $s->fetchColumn(); };
$status = fn(string $stage) => (int)$q("SELECT id FROM purchase_order_statuses WHERE stage = ? AND is_active = 1 ORDER BY display_order LIMIT 1", [$stage]);
$stageOf = fn(int $id) => (string)$q("SELECT s.stage FROM purchase_orders po JOIN purchase_order_statuses s ON s.id = po.status_id WHERE po.id = ?", [$id]);
$made = ['pos' => [], 'cc' => []]; $session = null;

try {
    echo "Billing details on a cost centre\n";
    $site = CostCentresService::create($conn, $ctx, $tenant, ['code' => "$tag-S", 'name' => "$tag Ohio site",
        'billing_name' => "  $tag Ohio Plant Ltd ", 'billing_address' => "1 Factory Road\r\nColumbus\tOH\r\n"]);
    $made['cc'][] = $site;
    $dept = CostCentresService::create($conn, $ctx, $tenant, ['code' => "$tag-D", 'name' => "$tag Maintenance", 'parent_id' => $site]);
    $made['cc'][] = $dept;
    $row = CostCentresService::load($conn, $ctx, $site);
    ok('the bill-to name is trimmed', $row['billing_name'] === "$tag Ohio Plant Ltd", $row['billing_name']);
    ok('the address keeps its lines (\\r\\n -> \\n), a tab becomes a space', $row['billing_address'] === "1 Factory Road\nColumbus OH", json_encode($row['billing_address']));
    $b = CostCentresService::billTo($conn, $dept);
    ok('a department with none uses its site\'s billing details', ($b['name'] ?? '') === "$tag Ohio Plant Ltd" && ($b['from_code'] ?? '') === "$tag-S", $b);
    CostCentresService::update($conn, $ctx, $dept, ['billing_address' => 'Building 7']);
    $b = CostCentresService::billTo($conn, $dept);
    ok('its own address wins - and the name comes from the same cost centre, never mixed with the site\'s',
        $b['address'] === 'Building 7' && $b['name'] === null && $b['from_code'] === "$tag-D", $b);
    CostCentresService::update($conn, $ctx, $dept, ['billing_address' => '']);
    ok('cleared, it uses the site\'s again', (CostCentresService::billTo($conn, $dept)['from_code'] ?? '') === "$tag-S");
    ok('a bill-to name longer than 150 is refused', refused(fn() => CostCentresService::update($conn, $ctx, $dept, ['billing_name' => str_repeat('x', 151)])) !== '');
    ok('a cost centre with none up the chain has no bill-to', CostCentresService::billTo($conn, null) === null);

    echo "\nA purchase order's Bill to\n";
    $mk = function (string $title, ?int $cc, string $stage, string $cur = 'GBP', string $total = '100') use ($conn, $ctx, $status, &$made) {
        $in = ['title' => $title, 'direction' => 'issued', 'party_type' => 'other', 'party_name' => 'ZZB Supplies', 'currency' => $cur, 'total' => $total];
        if ($cc) $in['cost_centre_id'] = $cc;
        $id = PurchaseOrdersService::save($conn, $ctx, $in);
        $made['pos'][] = $id;
        if ($stage && $stage !== 'new') PurchaseOrdersService::save($conn, $ctx, ['status_id' => $status($stage)], $id);
        return $id;
    };
    $poA = $mk("$tag A", $dept, 'approved');
    $po = PurchaseOrdersService::get($conn, $ctx, $poA);
    ok('a PO charged to the department is billed to the site', ($po['bill_to']['name'] ?? '') === "$tag Ohio Plant Ltd" && str_contains((string)$po['bill_to']['address'], 'Columbus'), $po['bill_to']);
    $poN = $mk("$tag N", null, 'new');
    ok('a PO with no cost centre has no bill-to', PurchaseOrdersService::get($conn, $ctx, $poN)['bill_to'] === null);

    echo "\nComplete\n";
    $done = PurchaseOrdersService::completeStatus($conn, $poA);
    ok('an approved PO can be completed, to the Completed status', ($done['id'] ?? 0) === $status('closed'), $done);
    ok('a new PO cannot', PurchaseOrdersService::completeStatus($conn, $poN) === null
        && str_contains(refused(fn() => PurchaseOrdersService::complete($conn, $ctx, $poN)), 'approved'));
    PurchaseOrdersService::complete($conn, $ctx, $poA);
    ok('Complete moves it to Completed', $stageOf($poA) === 'closed');
    ok('...with the change in its history', (bool)$q("SELECT COUNT(*) FROM purchase_order_audit WHERE purchase_order_id = ? AND field_name = 'status_id'", [$poA]));
    ok('a completed PO is not offered Complete again', PurchaseOrdersService::completeStatus($conn, $poA) === null);
    $poD = $mk("$tag D", $site, 'delivered', 'USD', '50');
    ok('a delivered PO can be completed', PurchaseOrdersService::completeStatus($conn, $poD) !== null);

    echo "\nThe Dashboard by cost centre\n";
    $tiles = function (array $f) use ($conn, $ctx) { $o = []; foreach (PurchaseOrdersService::dashboard($conn, $ctx, $f)['tiles'] as $t) $o[$t['key']] = $t['count']; return $o; };
    $t = $tiles(['cost_centre_id' => (string)$dept]);
    ok('narrowed to the department: its one completed PO', ($t['closed'] ?? null) === 1 && ($t['open'] ?? null) === 0, $t);
    $t = $tiles(['cost_centre_id' => (string)$site]);
    ok('narrowed to the site: its own delivered PO AND its department\'s completed one', ($t['delivered'] ?? null) === 1 && ($t['closed'] ?? 0) === 1, $t);
    $plain = array_column(PurchaseOrdersService::list($conn, $ctx, ['cost_centre_id' => $site]), 'id');
    $tree = array_column(PurchaseOrdersService::list($conn, $ctx, ['cost_centre_id' => $site, 'cc_children' => 1]), 'id');
    ok('the list (and the REST API) without cc_children: that cost centre alone', $plain === [$poD], $plain);
    ok('...with cc_children (the screens): the site and its department', count($tree) === 2 && in_array($poA, $tree, true), $tree);
    ok('the panel is headed with the cost centre', PurchaseOrdersService::overview($conn, $ctx, ['cost_centre_id' => (string)$site])['name'] === "$tag-S $tag Ohio site");
    $all = $tiles([]); $none = $tiles(['cost_centre_id' => 'none']);
    ok('"no cost centre" counts our new PO among them, and is never more than all', ($none['new'] ?? 0) >= 1 && ($none['new'] ?? 0) <= ($all['new'] ?? 0), [$none, $all]);
    $ov = PurchaseOrdersService::overview($conn, $ctx, ['cost_centre_id' => (string)$site]);
    $usd = array_values(array_filter($ov['money'] ?? [], fn($m) => $m['currency'] === 'USD'))[0] ?? null;
    ok('the overview narrowed to the site counts its USD 50', $usd && abs($usd['issued'][0] - 50) < 0.01, $ov['money'] ?? $ov);
    $rows = PurchaseOrdersService::byCostCentre($conn, $ctx)['rows'];
    $by = []; foreach ($rows as $r) $by[$r['cost_centre_id'] === null ? 'none' : $r['cost_centre_id']] = $r;
    ok('By cost centre: the department - 1 PO, 1 completed, GBP 100', ($by[$dept]['count'] ?? 0) === 1 && $by[$dept]['completed'] === 1
        && ($by[$dept]['value'][0]['currency'] ?? '') === 'GBP' && abs($by[$dept]['value'][0]['total'] - 100) < 0.01, $by[$dept] ?? null);
    ok('...the site - 1 PO, USD 50, named by code and name', ($by[$site]['count'] ?? 0) === 1 && $by[$site]['name'] === "$tag-S $tag Ohio site", $by[$site] ?? null);
    ok('...and "no cost centre" is the last row', end($rows)['cost_centre_id'] === null);

    if ($url === '') {
        echo "\n  SKIP  the HTTP checks (set FREEITSM_TEST_URL)\n";
    } else {
        echo "\nOver HTTP\n";
        $session = 'zzb' . bin2hex(random_bytes(6));
        file_put_contents("$sessDir/sess_$session", 'analyst_id|i:' . $admin . ';analyst_name|s:2:"zz";is_admin|i:1;csrf_token|s:1:"x";');
        $http = function (string $path, ?array $post = null) use ($url, $session) {
            $ch = curl_init("$url/$path");
            $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_COOKIE => "PHPSESSID=$session", CURLOPT_HTTPHEADER => ['X-CSRF-Token: x', 'Content-Type: application/json']];
            if ($post !== null) { $o[CURLOPT_POST] = true; $o[CURLOPT_POSTFIELDS] = json_encode($post); }
            curl_setopt_array($ch, $o);
            $b = (string)curl_exec($ch);
            return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), $b, json_decode($b, true)];
        };
        [, , $j] = $http("api/purchase-orders/po.php?action=get&id=$poD");
        ok('get offers Complete on a delivered PO, with where it goes', ($j['complete_status']['id'] ?? 0) === $status('closed'), $j['complete_status'] ?? $j);
        [, , $j] = $http('api/purchase-orders/po.php', ['action' => 'complete', 'id' => $poD]);
        ok('complete over HTTP', ($j['success'] ?? false) && $stageOf($poD) === 'closed', $j);
        [, , $j] = $http("api/purchase-orders/po.php?action=dashboard&cost_centre_id=$site");
        ok('a filtered dashboard over HTTP', ($j['success'] ?? false) && in_array('closed', array_column($j['tiles'] ?? [], 'key'), true), $j);
        [, , $j] = $http('api/purchase-orders/po.php?action=by_cost_centre');
        ok('by_cost_centre over HTTP', ($j['success'] ?? false) && in_array($site, array_column($j['rows'] ?? [], 'cost_centre_id'), true));
        [, , $j] = $http('api/system/cost_centres.php?action=list&company_id=' . $tenant);
        $mine = array_values(array_filter($j['cost_centres'] ?? [], fn($c) => $c['id'] === $site))[0] ?? null;
        ok('System -> Cost centres lists the billing details', ($j['billing'] ?? false) === true && ($mine['billing_name'] ?? '') === "$tag Ohio Plant Ltd", $mine ?? $j);
        foreach (['purchase-orders/dashboard.php' => 'poDashCc', "purchase-orders/view.php?id=$poA" => 'poView', 'system/cost-centres/' => 'ccBillAddress'] as $page => $marker) {
            [$code, $body] = $http($page);
            ok("page $page", $code === 200 && str_contains($body, $marker) && !preg_match('~<b>(Fatal error|Warning|Notice|Deprecated)</b>:|^(Fatal error|Warning|Notice|Deprecated): ~m', $body), "$code");
        }
    }
} finally {
    if ($session) @unlink("$sessDir/sess_$session");
    foreach ($made['pos'] as $id) { try { PurchaseOrdersService::delete($conn, $ctx, $id); } catch (Throwable $e) { echo "  note: cleanup PO $id " . $e->getMessage() . "\n"; } }
    foreach (array_reverse($made['cc']) as $id) { try { $conn->prepare("DELETE FROM cost_centres WHERE id = ?")->execute([$id]); } catch (Throwable $e) { echo "  note: cleanup CC $id " . $e->getMessage() . "\n"; } }
    $left = (int)$q("SELECT COUNT(*) FROM purchase_orders WHERE title LIKE ?", ["$tag%"]) + (int)$q("SELECT COUNT(*) FROM cost_centres WHERE code LIKE ?", ["$tag%"]);
    ok('nothing left behind', $left === 0, "$left rows");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
