<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Report packs: tickets broken down by the REQUESTER's department (discussion #382) - the
 * department People holds for the person who raised each ticket (typed, or from the directory
 * import), not the service desk department the ticket is filed in.
 *
 *   FREEITSM_TEST_DATABASE=<test db> php tests/report-packs-requester-department.php
 *
 * ZZ people and tickets, removed at the end.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/i18n.php';
require_once __DIR__ . '/../includes/report_packs/blocks.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? '  <- ' . json_encode($detail) : '') . "\n"; }
}

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "Set FREEITSM_TEST_DATABASE.\n"; exit(1); }
echo "Report packs - tickets by the requester's department (discussion #382)\n";

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$tag = 'ZZRD' . strtoupper(bin2hex(random_bytes(2)));
$made = ['users' => [], 'tickets' => []];
$open = (int)$conn->query("SELECT id FROM ticket_statuses WHERE is_closed = 0 ORDER BY id LIMIT 1")->fetchColumn();
try {
    $person = function (string $name, ?string $dept) use ($conn, $tag, &$made): int {
        $conn->prepare("INSERT INTO users (email, display_name, department, created_at) VALUES (?, ?, ?, UTC_TIMESTAMP())")
             ->execute([strtolower($tag) . '.' . count($made['users']) . '@example.invalid', "$tag $name", $dept]);
        return $made['users'][] = (int)$conn->lastInsertId();
    };
    $ticket = function (int $userId) use ($conn, $tag, $open, &$made): void {
        $conn->prepare("INSERT INTO tickets (ticket_number, subject, status_id, user_id, created_datetime) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())")
             ->execute([$tag . '-' . count($made['tickets']), "$tag ticket", $open, $userId]);
        $made['tickets'][] = (int)$conn->lastInsertId();
    };
    $acc = $person('Accountant', "$tag Accounting");
    $pen = $person('Pensions', "$tag Pension");
    $none = $person('Nobody', '  ');
    $ticket($acc); $ticket($acc); $ticket($pen); $ticket($none);

    $by = json_encode(rpHandlers()['tickets.breakdown']['opts']['by'] ?? []);
    ok('the choice is offered in the block, labelled', str_contains($by, 'requester_department') && str_contains($by, "Requester's department"), $by);
    $range = ['from_utc' => gmdate('Y-m-d H:i:s', time() - 3600), 'to_utc' => gmdate('Y-m-d H:i:s', time() + 3600)];
    $r = rpTicketsBreakdown($conn, $admin, ['by' => 'requester_department', 'basis' => 'created', 'limit' => 50, 'chart' => 'bar'], $range, 'all');
    $flat = json_encode($r);
    $count = function (string $label) use ($r): ?int {
        $i = array_search($label, $r['labels'] ?? [], true);
        return $i === false ? null : (int)($r['series'][0]['values'][$i] ?? 0);
    };
    ok('two tickets for Accounting', $count("$tag Accounting") === 2, $flat);
    ok('one for Pension', $count("$tag Pension") === 1, $flat);
    ok('a blank department counts as "Not recorded" (never hidden)', ($count('Not recorded') ?? 0) >= 1, $flat);
} catch (Throwable $e) {
    ok('the scenario runs: ' . $e->getMessage(), false, $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($made['tickets'] as $id) $conn->exec("DELETE FROM tickets WHERE id = $id");
    foreach ($made['users'] as $id) $conn->exec("DELETE FROM users WHERE id = $id");
    ok('everything it made is gone again', (int)$conn->query("SELECT COUNT(*) FROM tickets WHERE ticket_number LIKE '$tag%'")->fetchColumn() === 0);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
