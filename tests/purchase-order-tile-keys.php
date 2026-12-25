<?php
/* 🔴 NEVER OVER THE WEB. See tests/web-exposure-guard.php. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * A PO tile key must filter honestly: known keys keep their meaning, a status
 * key must be well formed, and an unknown key must not turn into "show every
 * row". The old default returned true for every unknown key; empty() also
 * treated the string "0" as no tile, and a status prefix accepted trailing
 * junk because PHP casts its numeric prefix to an int.
 *
 * Run: FREEITSM_TEST_DATABASE=freeitsm_prtest php tests/purchase-order-tile-keys.php
 * All ZZ rows are removed by id in finally.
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
$ctx = new ActorContext($admin, null, 'ui', 'en', 'ZZ tile-key tester');
$token = 'ZZTILE' . getmypid();
$created = [];

$statusId = function (string $stage) use ($conn): int {
    $st = $conn->prepare("SELECT id FROM purchase_order_statuses WHERE stage = ? AND is_active = 1 ORDER BY display_order LIMIT 1");
    $st->execute([$stage]);
    return (int)$st->fetchColumn();
};
$ids = fn(array $rows): array => array_map('intval', array_column($rows, 'id'));
$list = fn($tile): array => PurchaseOrdersService::list($conn, $ctx, ['q' => $token, 'tile' => $tile]);
$checkTile = function (string $label, $tile, array $expected) use ($list, $ids): void {
    $actual = $ids($list($tile));
    ok($label, $actual === $expected, json_encode($actual));
};

try {
    $newStatus = $statusId('new');
    $orderedStatus = $statusId('ordered');
    $approvalStatus = $statusId('approval');
    if (!$newStatus || !$orderedStatus || !$approvalStatus) throw new RuntimeException('New, Ordered and In approval statuses are required.');

    $insert = $conn->prepare("INSERT INTO purchase_orders
        (title, direction, party_type, party_name, status_id, created_datetime)
        VALUES (?, 'issued', 'other', ?, ?, ?)");
    foreach ([['new', $newStatus, '2000-01-01 00:00:00'], ['ordered', $orderedStatus, '2000-01-02 00:00:00'],
              ['approval', $approvalStatus, '2000-01-03 00:00:00']] as [$label, $status, $createdAt]) {
        $insert->execute([$token . ' ' . $label, $token, $status, $createdAt]);
        $created[$label] = (int)$conn->lastInsertId();
    }

    $checkTile('POSITIVE CONTROL: a known tile keeps its existing meaning', 'ordered', [$created['ordered']]);
    $checkTile('POSITIVE CONTROL: another known tile is unchanged', 'new', [$created['new']]);
    $checkTile('POSITIVE CONTROL: open still includes every open fixture', 'open', [$created['approval'], $created['ordered'], $created['new']]);
    $checkTile('POSITIVE CONTROL: a blank tile still means no tile filter', '', [$created['approval'], $created['ordered'], $created['new']]);
    $checkTile('a well-formed status key still filters by that status', 'status:' . $orderedStatus, [$created['ordered']]);
    $checkTile('the bare approval key filters to the approval stage', 'approval', [$created['approval']]);

    $checkTile('an unknown tile returns no rows instead of disabling the filter', 'zz-not-a-tile', []);
    $checkTile('zero is an unknown key, not an absent tile', '0', []);
    $checkTile('an array tile is invalid rather than an absent filter', ['ordered'], []);
    $checkTile('a status key with trailing junk is refused by the filter', 'status:' . $orderedStatus . 'junk', []);
    $checkTile("a status key with a trailing newline is refused by the filter", "status:$orderedStatus\n", []);
    $checkTile('a non-numeric status key returns no rows', 'status:not-a-number', []);
} finally {
    $cleanup = $conn->prepare('DELETE FROM purchase_orders WHERE id = ?');
    foreach ($created as $id) $cleanup->execute([$id]);
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
