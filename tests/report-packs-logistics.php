<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Report Packs: the Logistics blocks (#554) give the right figures, counted the way
 * includes/report_packs/blocks_logistics.php's header says:
 *   - created and closed by timestamp, dispatched and arrived by date;
 *   - arrived = delivered date, else received date (a hand-over is received, never delivered);
 *   - late = arrived after the Expected date, of those that had one;
 *   - days to arrive = calendar days from dispatched to arrived;
 *   - "in exception now" ignores the period (checked as a before/after difference).
 *
 * Seeds six ZZ shipments in March 2001 (so no real shipment falls in the period) inside one
 * transaction that is always rolled back. Every expected number is worked out by hand below.
 *   FREEITSM_TEST_DATABASE=<throwaway db> php tests/report-packs-logistics.php
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/i18n.php';
require_once __DIR__ . '/../includes/report_packs/design.php';
require_once __DIR__ . '/../includes/services/logistics.php';
I18n::setLocale('en');

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- {$detail}" : '') . "\n"; }
}

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at - this test writes shipments (rolled back).\n");
}
if (!LogisticsService::ready($conn)) exit("Run Database Verification first (Logistics tables).\n");
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$state = fn(string $m) => (int)$conn->query("SELECT id FROM logistics_states WHERE meaning = " . $conn->quote($m) . " AND is_active = 1 ORDER BY display_order LIMIT 1")->fetchColumn();
foreach (['draft', 'delivered', 'received', 'exception', 'closed'] as $m) if (!$state($m)) exit("Needs an active state meaning $m.\n");

// March 2001, UTC, every company the admin reaches (the company rule is the shared rpTenantClause()).
$range = ['preset' => 'custom', 'from_date' => '2001-03-01', 'to_date' => '2001-03-31', 'from_utc' => '2001-03-01 00:00:00', 'to_utc' => '2001-04-01 00:00:00', 'days' => 31, 'tz' => 'UTC'];
$tenant = 'all';
$tile = fn(array $k, string $label) => (string)(array_values(array_filter($k['tiles'], fn($t) => $t['label'] === $label))[0]['value'] ?? '?');
$excBefore = (int)$tile(rpLgxKpis($conn, $admin, [], $range, $tenant), 'In exception now');

$tag = 'ZZRP' . bin2hex(random_bytes(2));
$conn->beginTransaction();
try {
    $conn->exec("INSERT INTO suppliers (legal_name, is_active) VALUES ('$tag Couriers Ltd', 1)");
    $sup = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO logistics_services (supplier_id, name, is_active) VALUES (?, 'Express', 1)")->execute([$sup]);
    $svc = (int)$conn->lastInsertId();
    $conn->exec("INSERT INTO logistics_purposes (name, direction, needs_ack, display_order) VALUES ('$tag New joiner', 'out', 0, 999)");
    $purpose = (int)$conn->lastInsertId();
    $mk = function (array $f) use ($conn, $tag): int {
        $f += ['tenant_id' => null, 'service_id' => null, 'supplier_id' => null, 'purpose_id' => null, 'dispatched_date' => null, 'expected_date' => null,
               'delivered_date' => null, 'received_date' => null, 'closed_datetime' => null];
        $f['title'] = "$tag " . $f['title'];
        $cols = array_keys($f);
        $conn->prepare("INSERT INTO logistics_shipments (" . implode(', ', $cols) . ") VALUES (" . implode(', ', array_fill(0, count($cols), '?')) . ")")->execute(array_values($f));
        return (int)$conn->lastInsertId();
    };
    // S1: on time (arrived 4th, expected 5th), 1 day, closed in the period.
    $s1 = $mk(['title' => 'S1', 'direction' => 'out', 'service_id' => $svc, 'state_id' => $state('closed'), 'created_datetime' => '2001-03-02 09:00:00',
               'dispatched_date' => '2001-03-03', 'expected_date' => '2001-03-05', 'delivered_date' => '2001-03-04', 'received_date' => '2001-03-06', 'closed_datetime' => '2001-03-07 10:00:00']);
    // S2: late (arrived 15th, expected 12th), 5 days, delivered not received.
    $s2 = $mk(['title' => 'S2', 'direction' => 'out', 'service_id' => $svc, 'state_id' => $state('delivered'), 'created_datetime' => '2001-03-10 09:00:00',
               'dispatched_date' => '2001-03-10', 'expected_date' => '2001-03-12', 'delivered_date' => '2001-03-15']);
    // S3: handed over in person - received, never delivered; no expected date (not judged); 0 days; no courier.
    $s3 = $mk(['title' => 'S3', 'direction' => 'in', 'state_id' => $state('received'), 'created_datetime' => '2001-03-12 09:00:00',
               'dispatched_date' => '2001-03-12', 'received_date' => '2001-03-12']);
    // S4: a transfer in exception, not arrived.
    $s4 = $mk(['title' => 'S4', 'direction' => 'transfer', 'service_id' => $svc, 'state_id' => $state('exception'), 'created_datetime' => '2001-03-20 09:00:00',
               'dispatched_date' => '2001-03-21']);
    // S5: created BEFORE the period, dispatched and arrived in it, late (arrived 3rd, expected 2nd), 2 days, no courier.
    $s5 = $mk(['title' => 'S5', 'direction' => 'out', 'state_id' => $state('received'), 'created_datetime' => '2001-02-27 09:00:00',
               'dispatched_date' => '2001-03-01', 'expected_date' => '2001-03-02', 'received_date' => '2001-03-03']);
    // S6: a draft with a purpose, expected long ago - overdue now.
    $s6 = $mk(['title' => 'S6', 'direction' => 'out', 'purpose_id' => $purpose, 'state_id' => $state('draft'), 'created_datetime' => '2001-03-25 09:00:00',
               'expected_date' => '2001-03-30']);
    $ref = fn(int $id) => 'SHP-' . str_pad((string)$id, 5, '0', STR_PAD_LEFT);

    echo "Logistics summary\n";
    $k = rpLgxKpis($conn, $admin, [], $range, $tenant);
    ok('created in the period: S1 S2 S3 S4 S6 (not S5, created in February)', $tile($k, 'Created') === '5', $tile($k, 'Created'));
    ok('dispatched in the period: S1 S2 S3 S4 S5', $tile($k, 'Dispatched') === '5', $tile($k, 'Dispatched'));
    ok('arrived: S1 S2 S5 by delivered or received date, S3 by received (hand-over)', $tile($k, 'Arrived') === '4', $tile($k, 'Arrived'));
    ok('closed in the period: S1', $tile($k, 'Closed') === '1', $tile($k, 'Closed'));
    ok('late: S2 and S5 of the three that had an Expected date', $tile($k, 'Late') === '2 / 3', $tile($k, 'Late'));
    ok('average days to arrive: (1 + 5 + 0 + 2) / 4 = 2', $tile($k, 'Average days to arrive') === '2', $tile($k, 'Average days to arrive'));
    ok('in exception now goes up by one (S4), whatever the period', (int)$tile($k, 'In exception now') === $excBefore + 1, $tile($k, 'In exception now'));

    echo "Courier performance\n";
    $c = rpLgxCouriers($conn, $admin, [], $range, $tenant);
    $row = fn(string $courier) => array_values(array_filter($c['rows'], fn($r) => $r['courier'] === $courier))[0] ?? null;
    $x = $row("$tag Couriers Ltd - Express");
    ok('the courier service: 3 dispatched, 2 arrived, 1 late of 2, 1 in exception, 3 days on average',
        $x && $x['shipments'] === '3' && $x['arrived'] === '2' && $x['late'] === '1 / 2' && $x['exceptions'] === '1' && $x['days'] === '3', json_encode($x));
    $none = $row('-');
    ok('no courier: S3 and S5, 1 late of 1, 1 day on average', $none && $none['shipments'] === '2' && $none['late'] === '1 / 1' && $none['days'] === '1', json_encode($none));

    echo "Shipments by purpose / direction\n";
    $b = rpLgxBreakdown($conn, $admin, ['by' => 'purpose', 'chart' => 'hbar', 'limit' => 12], $range, $tenant);
    $val = fn(array $d, string $label) => ($i = array_search($label, $d['labels'], true)) === false ? null : $d['series'][0]['values'][$i];
    ok('the purpose is named with its direction', $val($b, "$tag New joiner (Out)") === 1, json_encode($b['labels']));
    ok('...and the rest are "No purpose" per direction: Out S1 S2', $val($b, 'No purpose (Out)') === 2);
    $b = rpLgxBreakdown($conn, $admin, ['by' => 'direction', 'chart' => 'bar', 'limit' => 12], $range, $tenant);
    ok('by direction: Out 3, In 1, Transfer 1', $val($b, 'Out') === 3 && $val($b, 'In') === 1 && $val($b, 'Transfer') === 1, json_encode($b));

    echo "Shipments over time\n";
    $t = rpLgxTrend($conn, $admin, ['grouping' => 'week', 'chart' => 'bar'], $range, $tenant);
    $sum = array_combine(array_column($t['series'], 'name'), array_map(fn($s) => array_sum($s['values']), $t['series']));
    ok('one series per direction, adding up to the period: Out 3, In 1, Transfer 1', $sum === ['Out' => 3, 'In' => 1, 'Transfer' => 1], json_encode($sum));

    echo "Delivery times\n";
    $d = rpLgxDeliveryTimes($conn, $admin, [], $range, $tenant);
    $byRef = [];
    foreach ($d['rows'] as $r) $byRef[substr($r['shipment'], 0, 9)] = $r;
    ok('the four that arrived, newest first', array_keys($byRef) === [$ref($s2), $ref($s3), $ref($s1), $ref($s5)], json_encode(array_keys($byRef)));
    ok('S1 on time, 1 day; S2 late, 5 days; S5 late, 2 days', $byRef[$ref($s1)]['result'] === 'On time' && $byRef[$ref($s1)]['days'] === '1'
        && $byRef[$ref($s2)]['result'] === 'Late' && $byRef[$ref($s2)]['days'] === '5' && $byRef[$ref($s5)]['days'] === '2');
    ok('S3 had no Expected date: not judged', $byRef[$ref($s3)]['result'] === '-' && $byRef[$ref($s3)]['days'] === '0');

    echo "Shipments list\n";
    $l = rpLgxList($conn, $admin, ['which' => 'created', 'limit' => 500], $range, $tenant);
    $refs = array_map(fn($r) => substr($r['shipment'], 0, 9), $l['rows']);
    ok('created in the period: the five, not S5', count(array_intersect($refs, [$ref($s1), $ref($s2), $ref($s3), $ref($s4), $ref($s6)])) === 5 && !in_array($ref($s5), $refs, true), json_encode($refs));
    $refsOf = fn(string $which) => array_map(fn($r) => substr($r['shipment'], 0, 9), rpLgxList($conn, $admin, ['which' => $which, 'limit' => 1000], $range, $tenant)['rows']);
    ok('in exception now: S4, and not S2', in_array($ref($s4), $refsOf('exception'), true) && !in_array($ref($s2), $refsOf('exception'), true));
    ok('past their expected date now: the draft S6, not the delivered S2', in_array($ref($s6), $refsOf('overdue'), true) && !in_array($ref($s2), $refsOf('overdue'), true));
    ok('open now leaves out the closed S1', in_array($ref($s2), $refsOf('open'), true) && !in_array($ref($s1), $refsOf('open'), true));

    echo "In the builder\n";
    $items = rpToolboxItems();
    // Every area the toolbox uses must be one the designer draws (its AREAS list) - else its blocks never show.
    preg_match('/const AREAS = (\[.*?\]);/s', (string)file_get_contents(__DIR__ . '/../assets/js/report-packs/designer.js'), $am);
    preg_match_all("/\\['([a-z_]+)',/", $am[1] ?? '', $an);
    $missing = array_diff(array_unique(array_column($items, 'area')), $an[1]);
    ok('every toolbox area is in the designer\'s AREAS list (else its blocks never show)', !$missing && $an[1], implode(', ', $missing));
    foreach (['lgx_kpis', 'lgx_couriers', 'lgx_by_purpose', 'lgx_trend', 'lgx_delivery_times', 'lgx_list'] as $key) {
        $title = t("reporting.packs.tool.$key.title");
        ok("$key is in the toolbox under Logistics, with a title", ($items[$key]['area'] ?? '') === 'logistics' && strpos($title, 'reporting.') !== 0, $title);
    }
} catch (Throwable $e) {
    ok('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if ($conn->inTransaction()) $conn->rollBack();
    $left = (int)$conn->query("SELECT COUNT(*) FROM logistics_shipments WHERE title LIKE '$tag%'")->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM suppliers WHERE legal_name LIKE '$tag%'")->fetchColumn();
    ok('rolled back - nothing left', $left === 0, "$left left");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
