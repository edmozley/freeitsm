<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Report Packs: the Major incidents blocks (includes/report_packs/blocks_major_incidents.php) -
 * the summary, over time and the list, counted one way: declared by declared_datetime, ended by
 * resolved_datetime, time to resolve only for those resolved in the period. And the toolbox:
 * the area is in the designer's AREAS list, every block has a title.
 *
 * March 2001, UTC, so no real major incident falls in the period. Everything is one
 * transaction on this connection and rolled back.
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> php tests/report-packs-major-incidents.php
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/i18n.php';
require_once __DIR__ . '/../includes/report_packs/design.php';
require_once __DIR__ . '/../includes/services/major_incidents.php';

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
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at - this test writes major incidents (rolled back).\n");
}
if (!MajorIncidentsService::ready($conn)) exit("Run Database Verification first (Major incidents tables).\n");
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$range = ['preset' => 'custom', 'from_date' => '2001-03-01', 'to_date' => '2001-03-31', 'from_utc' => '2001-03-01 00:00:00', 'to_utc' => '2001-04-01 00:00:00', 'days' => 31, 'tz' => 'UTC'];
$tenant = 'all';
$tile = fn(array $k, string $label) => (string)(array_values(array_filter($k['tiles'], fn($t) => $t['label'] === $label))[0]['value'] ?? '?');
$liveBefore = (int)$tile(rpMiKpis($conn, $admin, [], $range, $tenant), 'Live now');

$tag = 'ZZRM' . bin2hex(random_bytes(2));
$conn->beginTransaction();
try {
    $mk = function (string $status, string $declared, ?string $ended) use ($conn, $tag, $admin): int {
        static $n = 0; $n++;
        $conn->prepare("INSERT INTO tickets (ticket_number, subject, tenant_id, created_datetime) VALUES (?, ?, NULL, ?)")
             ->execute([substr("$tag-$n", 0, 20), "$tag ticket $n", $declared]);
        $t = (int)$conn->lastInsertId();
        $conn->prepare("INSERT INTO major_incidents (ticket_id, status, summary, declared_by, declared_datetime, resolved_datetime) VALUES (?, ?, ?, ?, ?, ?)")
             ->execute([$t, $status, "$tag MI $n", $admin, $declared, $ended]);
        return (int)$conn->lastInsertId();
    };
    // M1: declared and resolved in March, 2 hours.  M2: declared and resolved in March, 4 hours.
    $m1 = $mk('resolved', '2001-03-02 09:00:00', '2001-03-02 11:00:00');
    $m2 = $mk('resolved', '2001-03-20 10:00:00', '2001-03-20 14:00:00');
    // M3: declared in March, stood down in March (not averaged).  M4: declared in February, resolved in March, 30 hours.
    $m3 = $mk('stood_down', '2001-03-10 08:00:00', '2001-03-10 08:30:00');
    $m4 = $mk('resolved', '2001-02-27 12:00:00', '2001-02-28 18:00:00');
    $conn->exec("UPDATE major_incidents SET resolved_datetime = '2001-03-01 18:00:00' WHERE id = $m4");   // 54 hours, ended in March
    // M5: declared in March and still live.
    $m5 = $mk('active', '2001-03-28 16:00:00', null);
    $ref = fn(int $id) => MajorIncidentsService::reference($id);

    echo "Major incidents summary\n";
    $k = rpMiKpis($conn, $admin, [], $range, $tenant);
    ok('declared in March: M1 M2 M3 M5 (not M4, declared in February)', $tile($k, 'Declared') === '4', $tile($k, 'Declared'));
    ok('resolved in March: M1 M2 M4', $tile($k, 'Resolved') === '3', $tile($k, 'Resolved'));
    ok('stood down in March: M3', $tile($k, 'Stood down') === '1', $tile($k, 'Stood down'));
    ok('average time to resolve: (2 + 4 + 54) / 3 = 20 h - stood down not counted', $tile($k, 'Average time to resolve') === '20 h', $tile($k, 'Average time to resolve'));
    ok('live now goes up by one (M5), whatever the period', (int)$tile($k, 'Live now') === $liveBefore + 1, $tile($k, 'Live now'));

    echo "Major incidents over time\n";
    $t = rpMiTrend($conn, $admin, ['grouping' => 'week', 'chart' => 'bar'], $range, $tenant);
    ok('one series, adding up to the four declared in March', count($t['series']) === 1 && array_sum($t['series'][0]['values']) === 4, json_encode($t['series']));

    echo "Major incidents list\n";
    $l = rpMiList($conn, $admin, ['limit' => 200], $range, $tenant);
    $refs = array_map(fn($r) => substr($r['mi'], 0, strlen($ref($m1))), $l['rows']);
    ok('the four declared in March, newest first', array_slice(array_values(array_intersect($refs, [$ref($m1), $ref($m2), $ref($m3), $ref($m5)])), 0, 4) === [$ref($m5), $ref($m2), $ref($m3), $ref($m1)], json_encode($refs));
    $byRef = [];
    foreach ($l['rows'] as $r) $byRef[substr($r['mi'], 0, strlen($ref($m1)))] = $r;
    ok('how long each ran: M1 2 h, M3 30 min, M5 still live', $byRef[$ref($m1)]['ran'] === '2 h' && $byRef[$ref($m3)]['ran'] === '30 min' && $byRef[$ref($m5)]['ran'] === 'Still live',
        json_encode([$byRef[$ref($m1)]['ran'], $byRef[$ref($m3)]['ran'], $byRef[$ref($m5)]['ran']]));
    ok('its status in words', $byRef[$ref($m3)]['status'] === 'Stood down');

    echo "In the builder\n";
    $items = rpToolboxItems();
    preg_match('/const AREAS = (\[.*?\]);/s', (string)file_get_contents(__DIR__ . '/../assets/js/report-packs/designer.js'), $am);
    preg_match_all("/\\['([a-z_]+)',/", $am[1] ?? '', $an);
    ok('the major_incidents area is in the designer\'s AREAS list (else its blocks never show)', in_array('major_incidents', $an[1] ?? [], true));
    foreach (['mi_kpis', 'mi_trend', 'mi_list'] as $key) {
        $title = t("reporting.packs.tool.$key.title");
        ok("$key is in the toolbox under Major incidents, with a title", ($items[$key]['area'] ?? '') === 'major_incidents' && strpos($title, 'reporting.') !== 0, $title);
    }
} catch (Throwable $e) {
    ok('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if ($conn->inTransaction()) $conn->rollBack();
    $left = (int)$conn->query("SELECT COUNT(*) FROM tickets WHERE subject LIKE '$tag%'")->fetchColumn();
    ok('rolled back - nothing left', $left === 0, "$left left");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
