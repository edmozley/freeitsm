<?php
/* 🔴 NEVER OVER THE WEB. A test writes to the real tables and only tidies up if it runs
   to the end. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Discussion #637 (@acelr22): the purchase order Dashboard by financial year, and finding POs
 * between two dates.
 *
 *   - the value card counts the FINANCIAL year - the one budgets use (Settings -> Budgets,
 *     po_budget_year_month/_day) - and the year before; a PO dated before then is in neither;
 *   - the summary carries the year's dates (fy) and the newest dated PO (latest), and keeps a
 *     direction's card (has) when its POs are all from older years;
 *   - By cost centre: value (all years) and value_year (this financial year) per currency;
 *   - with the year starting 1 January the figures are the calendar year (the control: the same
 *     POs, two answers);
 *   - the list's From / To on the PO date, Expected delivery, Delivered and Registered; an
 *     unknown date_field falls back to the PO date and never reaches the SQL; a From that is
 *     not a date is ignored;
 *   - over HTTP (FREEITSM_TEST_URL): the list with date_field, overview's fy, the list page's
 *     date controls.
 *
 * ZZ cost centres and purchase orders, removed in `finally`; the financial year setting is
 * put back as it was.
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<that install> php tests/purchase-order-financial-year.php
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
if (!PurchaseOrdersService::deliveryReady($conn) || !PurchaseOrdersService::deliveryCostReady($conn)) { echo "SKIPPED: run Database Verification first.\n"; exit(0); }
$url = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
$sessDir = rtrim(getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp', '/');

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? '  <- ' . (is_string($detail) ? $detail : json_encode($detail)) : '') . "\n"; }
}
echo "\nPurchase orders: the financial year and finding POs between dates (discussion #637)\n" . str_repeat('=', 78) . "\n";

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZ tester');
$tenant = (int)getActiveTenantId($conn, $admin);
$tag = 'ZZF' . strtoupper(bin2hex(random_bytes(2)));
$q = function (string $sql, array $a = []) use ($conn) { $s = $conn->prepare($sql); $s->execute($a); return $s->fetchColumn(); };
$status = fn(string $stage) => (int)$q("SELECT id FROM purchase_order_statuses WHERE stage = ? AND is_active = 1 ORDER BY display_order LIMIT 1", [$stage]);
$made = ['pos' => [], 'cc' => []]; $session = null;

// The financial year setting, put back in `finally` exactly as it was (a row, or none).
$keys = ['po_budget_year_month', 'po_budget_year_day'];
$before = [];
foreach ($keys as $k) { $v = $q("SELECT setting_value FROM system_settings WHERE setting_key = ?", [$k]); $before[$k] = $v === false ? null : (string)$v; }
$setYear = function (int $m, int $d) use ($conn) {
    foreach (['po_budget_year_month' => $m, 'po_budget_year_day' => $d] as $k => $v) {
        $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$k, (string)$v]);
    }
};

try {
    // Dates worked out from today, so the test means the same thing on any day it runs.
    $today = gmdate('Y-m-d');
    $setYear(4, 1);
    $fy = PurchaseOrderBudgets::yearOf($today, 4, 1);
    [$fyStart, $fyEnd] = PurchaseOrderBudgets::yearBounds($fy, 4, 1);
    [$pyStart, $pyEnd] = PurchaseOrderBudgets::yearBounds($fy - 1, 4, 1);
    $inFy = $fyStart;                                                     // the first day of this financial year
    $lastFy = (new DateTimeImmutable($fyStart))->modify('-10 days')->format('Y-m-d');   // the year before
    $old = ($fy - 5) . '-07-19';                                          // years ago, like the 2021 PO in the thread

    $site = CostCentresService::create($conn, $ctx, $tenant, ['code' => "$tag-A", 'name' => "$tag Site A"]);
    $made['cc'][] = $site;
    $oldOnly = CostCentresService::create($conn, $ctx, $tenant, ['code' => "$tag-B", 'name' => "$tag Site B"]);
    $made['cc'][] = $oldOnly;
    $mk = function (string $title, int $cc, string $date, string $total, string $stage, array $extra = []) use ($conn, $ctx, $status, &$made) {
        $id = PurchaseOrdersService::save($conn, $ctx, ['title' => $title, 'direction' => 'issued', 'party_type' => 'other', 'party_name' => 'ZZF Supplies',
            'currency' => 'GBP', 'total' => $total, 'cost_centre_id' => $cc, 'po_date' => $date] + $extra);
        $made['pos'][] = $id;
        if ($stage !== 'new') PurchaseOrdersService::save($conn, $ctx, ['status_id' => $status($stage)], $id);
        return $id;
    };
    $a1 = $mk("$tag in this year", $site, $inFy, '1000', 'approved', ['expected_delivery_date' => '2031-02-14']);
    $a2 = $mk("$tag the year before", $site, $lastFy, '250', 'approved');
    $a3 = $mk("$tag years ago", $site, $old, '318', 'approved');
    $a4 = $mk("$tag rejected", $site, $inFy, '9999', 'rejected');
    $b1 = $mk("$tag only old", $oldOnly, $old, '520', 'approved');
    $conn->prepare("UPDATE purchase_orders SET delivered_date = '2031-03-01', created_datetime = '2031-03-05 10:00:00' WHERE id = ?")->execute([$a2]);

    echo "The value card counts the financial year\n";
    $ov = PurchaseOrdersService::overview($conn, $ctx, ['cost_centre_id' => (string)$site]);
    $gbp = array_values(array_filter($ov['money'], fn($m) => $m['currency'] === 'GBP'))[0] ?? null;
    ok('this financial year: 1000 (the rejected 9999 never, the old 318 not this year)', ($gbp['issued'][0] ?? null) == 1000, $gbp['issued'] ?? $ov);
    ok('the year before: 250', ($gbp['issued'][1] ?? null) == 250, $gbp['issued'] ?? null);
    ok('the year\'s dates are given, from the budget year setting', $ov['fy'] === ['start' => $fyStart, 'end' => $fyEnd, 'prev_start' => $pyStart, 'prev_end' => $pyEnd], $ov['fy'] ?? null);
    ok('the newest dated PO with a value is given', ($ov['latest'] ?? null) === $inFy, $ov['latest'] ?? null);

    $ovB = PurchaseOrdersService::overview($conn, $ctx, ['cost_centre_id' => (string)$oldOnly]);
    $gB = $ovB['money'][0] ?? null;
    ok('a cost centre with only an old PO: 0 this year...', ($gB['issued'][0] ?? null) == 0 && ($gB['issued'][1] ?? null) == 0, $gB);
    ok('...still has its Issued card (has.issued)', !empty($gB['has']['issued']), $gB['has'] ?? null);
    ok('...and says how old its newest PO is', ($ovB['latest'] ?? null) === $old, $ovB['latest'] ?? null);

    echo "\nBy cost centre\n";
    $by = array_column(PurchaseOrdersService::byCostCentre($conn, $ctx)['rows'], null, 'cost_centre_id');
    $vals = fn($list) => array_column($list ?? [], 'total', 'currency');
    ok('value, all years: 1000 + 250 + 318 (never the rejected)', ($vals($by[$site]['value'] ?? [])['GBP'] ?? null) == 1568, $by[$site] ?? null);
    ok('this financial year: 1000', ($vals($by[$site]['value_year'] ?? [])['GBP'] ?? null) == 1000, $by[$site]['value_year'] ?? null);
    ok('the old-only cost centre: 520 all years, nothing this year', ($vals($by[$oldOnly]['value'] ?? [])['GBP'] ?? null) == 520 && empty($by[$oldOnly]['value_year']), $by[$oldOnly] ?? null);

    echo "\nThe control: the same POs with the year starting 1 January\n";
    $setYear(1, 1);
    $ovJ = PurchaseOrdersService::overview($conn, $ctx, ['cost_centre_id' => (string)$site]);
    $gJ = array_values(array_filter($ovJ['money'], fn($m) => $m['currency'] === 'GBP'))[0] ?? null;
    $calY = (int)gmdate('Y');
    $expect = 0; $expectPrev = 0;
    foreach ([[$inFy, 1000], [$lastFy, 250], [$old, 318]] as [$d, $v]) { if ((int)substr($d, 0, 4) === $calY) $expect += $v; if ((int)substr($d, 0, 4) === $calY - 1) $expectPrev += $v; }
    ok("calendar year $calY: $expect, the year before: $expectPrev", ($gJ['issued'][0] ?? null) == $expect && ($gJ['issued'][1] ?? null) == $expectPrev, $gJ['issued'] ?? null);
    ok('...and the dates are 1 January to 31 December', ($ovJ['fy']['start'] ?? '') === "$calY-01-01" && ($ovJ['fy']['end'] ?? '') === "$calY-12-31", $ovJ['fy'] ?? null);
    $setYear(4, 1);

    echo "\nThe list between two dates\n";
    $ids = fn(array $f) => array_values(array_intersect(array_map(fn($r) => (int)$r['id'], PurchaseOrdersService::list($conn, $ctx, $f + ['cost_centre_id' => $site, 'limit' => 500])), $made['pos']));
    $sorted = function (array $a) { sort($a); return $a; };
    ok('PO date from the start of this year', $sorted($ids(['from' => $fyStart])) === $sorted([$a1, $a4]), $ids(['from' => $fyStart]));
    ok('PO date up to the day before it', $sorted($ids(['to' => $pyEnd])) === $sorted([$a2, $a3]), $ids(['to' => $pyEnd]));
    ok('PO date between two dates (the year before)', $ids(['from' => $pyStart, 'to' => $pyEnd]) === [$a2], $ids(['from' => $pyStart, 'to' => $pyEnd]));
    ok('one day: the same date in both', $sorted($ids(['from' => $old, 'to' => $old])) === [$a3], $ids(['from' => $old, 'to' => $old]));
    ok('Expected delivery', $ids(['date_field' => 'expected', 'from' => '2031-02-01', 'to' => '2031-02-28']) === [$a1]);
    ok('Delivered', $ids(['date_field' => 'delivered', 'from' => '2031-03-01', 'to' => '2031-03-01']) === [$a2]);
    ok('Registered (the day it was created)', $ids(['date_field' => 'created', 'from' => '2031-03-05', 'to' => '2031-03-05']) === [$a2]);
    $evil = $ids(['date_field' => 'po_date) OR 1=1 OR (po.po_date', 'from' => $pyStart, 'to' => $pyEnd]);
    ok('an unknown date field is the PO date - it never reaches the SQL', $evil === [$a2], $evil);
    ok('a From that is not a date is ignored, not "match nothing"', count($ids(['from' => 'last tuesday'])) === 4);   // Site A's four

    if ($url === '') {
        echo "\n  SKIP  the HTTP checks (set FREEITSM_TEST_URL)\n";
    } else {
        echo "\nOver HTTP\n";
        $session = 'zzf' . bin2hex(random_bytes(6));
        file_put_contents("$sessDir/sess_$session", 'analyst_id|i:' . $admin . ';analyst_name|s:2:"zz";is_admin|i:1;csrf_token|s:1:"x";');
        $http = function (string $path) use ($url, $session) {
            $ch = curl_init("$url/$path");
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_COOKIE => "PHPSESSID=$session"]);
            $b = (string)curl_exec($ch);
            return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), $b, json_decode($b, true)];
        };
        [, , $j] = $http("api/purchase-orders/po.php?action=list&cost_centre_id=$site&date_field=expected&from=2031-02-01&to=2031-02-28");
        ok('the list with a date field', ($j['success'] ?? false) && array_column($j['items'] ?? [], 'id') == [$a1], $j);
        [, , $j] = $http("api/purchase-orders/po.php?action=overview&cost_centre_id=$site");
        ok('overview says the financial year', ($j['summary']['fy']['start'] ?? '') === $fyStart, $j['summary']['fy'] ?? $j);
        [, , $j] = $http('api/purchase-orders/po.php?action=by_cost_centre');
        ok('by_cost_centre has this year\'s value', ($j['success'] ?? false) && array_key_exists('value_year', $j['rows'][0] ?? []) && isset($j['fy']['start']), $j['fy'] ?? $j);
        [$code, $body] = $http('purchase-orders/index.php');
        ok('the list page has the date controls', $code === 200 && str_contains($body, 'id="poDateField"') && str_contains($body, 'id="poFrom"') && str_contains($body, 'id="poTo"')
            && !preg_match('~<b>(Fatal error|Warning|Notice|Deprecated)</b>:~', $body), "$code");
        [$code, $body] = $http('purchase-orders/settings/?tab=budgets');
        ok('Settings -> Budgets calls it the financial year', $code === 200 && str_contains($body, 'The financial year starts on'), "$code");
    }
} finally {
    if ($session) @unlink("$sessDir/sess_$session");
    foreach ($made['pos'] as $id) { try { PurchaseOrdersService::delete($conn, $ctx, $id); } catch (Throwable $e) { echo "  note: cleanup PO $id " . $e->getMessage() . "\n"; } }
    foreach (array_reverse($made['cc']) as $id) { try { $conn->prepare("DELETE FROM cost_centres WHERE id = ?")->execute([$id]); } catch (Throwable $e) { echo "  note: cleanup CC $id " . $e->getMessage() . "\n"; } }
    foreach ($keys as $k) {
        if ($before[$k] === null) $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([$k]);
        else $conn->prepare("UPDATE system_settings SET setting_value = ? WHERE setting_key = ?")->execute([$before[$k], $k]);
    }
    $left = (int)$q("SELECT COUNT(*) FROM purchase_orders WHERE title LIKE ?", ["$tag%"]) + (int)$q("SELECT COUNT(*) FROM cost_centres WHERE code LIKE ?", ["$tag%"]);
    echo "\n  " . ($left === 0 ? 'clean: no ZZ rows left' : "LEFT BEHIND: $left ZZ rows") . "\n";
}
echo "\n" . str_repeat('-', 78) . "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
