<?php
/* 🔴 NEVER OVER THE WEB. See tests/web-exposure-guard.php. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * A dashboard tile must filter the complete PO result before limit/offset is applied.
 *
 * The old list() sliced 200 rows in SQL and then filtered that page in PHP. On a busy
 * install an older matching PO was unreachable and the tile could show a non-zero count
 * beside an empty list. allRows() also stopped early when a filtered page had <500 rows.
 *
 * This creates 507 isolated ZZ rows: two old Ordered matches behind 505 newer New rows.
 * The first raw page therefore has no match at all. The same fixture checks the
 * list metadata and, through a 500-row test cap, both sides of the cap boundary.
 * Everything is removed in `finally`.
 *
 * Run: FREEITSM_TEST_DATABASE=freeitsm_prtest php tests/purchase-order-list-pagination.php
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/purchase_orders.php';

$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected) { echo "(skipped: set FREEITSM_TEST_DATABASE)\n"; exit(0); }
if (DB_NAME !== $expected) { fwrite(STDERR, "Refusing: connected to " . DB_NAME . ", expected $expected\n"); exit(2); }

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  $what\n"; }
    else { $fail++; echo "  FAIL  $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; }
}

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if (!PurchaseOrdersService::ready($conn)) { echo "Run Database Verification first.\n"; exit(2); }
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_admin = 1 AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
if (!$admin) { fwrite(STDERR, "No active administrator for the test context.\n"); exit(2); }
$ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZ pagination tester');
$token = 'ZZPAGE' . getmypid();
$created = [];

$statusId = function (string $stage) use ($conn): int {
    $st = $conn->prepare("SELECT id FROM purchase_order_statuses WHERE stage = ? AND is_active = 1 ORDER BY display_order LIMIT 1");
    $st->execute([$stage]);
    return (int)$st->fetchColumn();
};
$ids = fn(array $rows): array => array_map('intval', array_column($rows, 'id'));

try {
    $ordered = $statusId('ordered');
    $new = $statusId('new');
    if (!$ordered || !$new) throw new RuntimeException('Ordered and New statuses are required.');

    $insert = $conn->prepare("INSERT INTO purchase_orders
        (title, direction, party_type, party_name, status_id, created_datetime)
        VALUES (?, 'issued', 'other', ?, ?, ?)");
    $insert->execute([$token . ' target older', $token, $ordered, '2000-01-01 00:00:00']);
    $older = (int)$conn->lastInsertId();
    $created[] = $older;
    $insert->execute([$token . ' target newer', $token, $ordered, '2000-01-02 00:00:00']);
    $newer = (int)$conn->lastInsertId();
    $created[] = $newer;
    for ($i = 0; $i < 505; $i++) {
        $insert->execute([$token . ' filler ' . $i, $token, $new, gmdate('Y-m-d H:i:s')]);
        $created[] = (int)$conn->lastInsertId();
    }

    $filtered = PurchaseOrdersService::list($conn, $ctx, ['q' => $token, 'tile' => 'ordered']);
    ok('tile filtering finds both matches behind 505 newer rows', $ids($filtered) === [$newer, $older], json_encode($ids($filtered)));

    $second = PurchaseOrdersService::list($conn, $ctx, ['q' => $token, 'tile' => 'ordered', 'limit' => 1, 'offset' => 1]);
    ok('limit and offset slice the filtered result, not the raw SQL page', $ids($second) === [$older], json_encode($ids($second)));

    $page1 = PurchaseOrdersService::list($conn, $ctx, ['q' => $token, 'limit' => 500, 'offset' => 0]);
    $page2 = PurchaseOrdersService::list($conn, $ctx, ['q' => $token, 'limit' => 500, 'offset' => 500]);
    ok('ordinary unfiltered SQL pagination is preserved', count($page1) === 500 && count($page2) === 7,
        count($page1) . ' + ' . count($page2));

    $meta = PurchaseOrdersService::listWithMeta($conn, $ctx, ['q' => $token, 'tile' => 'ordered']);
    ok('list metadata preserves the filtered rows and reports no cap', $ids($meta['rows']) === [$newer, $older]
        && $meta['capped'] === false && $meta['has_more'] === false, json_encode($meta));
    $more = PurchaseOrdersService::listWithMeta($conn, $ctx, ['q' => $token, 'tile' => 'ordered', 'limit' => 1]);
    ok('filtered metadata knows when another row follows the window', $ids($more['rows']) === [$newer]
        && $more['capped'] === false && $more['has_more'] === true, json_encode($more));

    $allRows = new ReflectionMethod(PurchaseOrdersService::class, 'allRows');
    $allRows->setAccessible(true);
    $overCap = $allRows->invoke(null, $conn, $ctx, ['q' => $token], 500);
    ok('a row beyond the fetch cap sets capped', count($overCap[0]) === 500 && $overCap[1] === true,
        count($overCap[0]) . ' rows, capped=' . json_encode($overCap[1]));

    $summary = PurchaseOrdersService::partySummary($conn, $ctx, ['party_name' => $token]);
    ok('party summary exposes its uncapped state to the existing UI', array_key_exists('capped', $summary) && $summary['capped'] === false);

    // Leave exactly 500 matching rows. The finally block still owns every id,
    // including these already-deleted rows, so a partial failure cannot leak fixtures.
    $delete = $conn->prepare('DELETE FROM purchase_orders WHERE id = ?');
    foreach (array_slice($created, -7) as $id) $delete->execute([$id]);
    $exactCap = $allRows->invoke(null, $conn, $ctx, ['q' => $token], 500);
    ok('exactly at the fetch cap is not falsely reported as capped', count($exactCap[0]) === 500 && $exactCap[1] === false,
        count($exactCap[0]) . ' rows, capped=' . json_encode($exactCap[1]));
} finally {
    $cleanup = $conn->prepare('DELETE FROM purchase_orders WHERE id = ?');
    foreach ($created as $id) $cleanup->execute([$id]);
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
