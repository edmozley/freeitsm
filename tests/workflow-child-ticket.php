<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Discussion #304: "Create a ticket" with "Link it to this ticket as a child".
 *
 *   - ticked: the new ticket is linked as a CHILD of the ticket that ran the workflow, as the
 *     ordinary ticket link (ticket_links 'parent', parent -> child) - the same rows Link ticket
 *     makes - with a history line on both tickets and no analyst on it (the workflow made it);
 *   - not ticked: no link (unchanged);
 *   - no ticket behind the run: the ticket is still raised, not linked, and the result says why;
 *   - control: a link an analyst makes by hand is still recorded as that analyst.
 *
 *   FREEITSM_TEST_DATABASE=<test db> php tests/workflow-child-ticket.php
 *
 * Makes ZZ tickets and deletes them, their links, history and run rows.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/service_context.php';
require_once __DIR__ . '/../workflow/includes/engine.php';
require_once __DIR__ . '/../includes/ticket_links.php';

$pass = 0; $fail = 0;
/** Records and prints one PASS or FAIL line. */
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? '  <- ' . json_encode($detail) : '') . "\n"; }
}
$conn = connectToDatabase();
if (!$expected = getenv('FREEITSM_TEST_DATABASE')) { echo "Set FREEITSM_TEST_DATABASE.\n"; exit(1); }
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "Wrong database.\n"; exit(1); }
echo "Workflow: create a ticket as a child (discussion #304)\n";

$tag = 'ZZ304' . bin2hex(random_bytes(3));
$made = [];
try {
    $conn->prepare("INSERT INTO tickets (ticket_number, subject, created_datetime) VALUES (?, ?, UTC_TIMESTAMP())")->execute([$tag . '-P', "$tag parent"]);
    $parent = $made[] = (int)$conn->lastInsertId();
    $run = function (bool $asChild, array $payload) use ($tag, &$made) {
        $r = WorkflowEngine::runActionList('ZZ304', 'zz.test', [['type' => 'create_ticket',
            'args' => ['subject' => "$tag child", 'from_email' => '', 'as_child' => $asChild]]], $payload);
        $res = $r['steps'][0]['result'] ?? [];
        if (!empty($res['ticket_id'])) $made[] = (int)$res['ticket_id'];
        return [$r['status'] ?? '', $res];
    };

    [$st, $res] = $run(true, ['ticket' => ['id' => $parent, 'subject' => "$tag parent"]]);
    $child = (int)($res['ticket_id'] ?? 0);
    $link = $conn->query("SELECT source_ticket_id, target_ticket_id, relation_type, created_by_id FROM ticket_links WHERE target_ticket_id = $child")->fetch(PDO::FETCH_ASSOC);
    ok('ticked: the ticket is raised and the run succeeds', $st === 'success' && $child > 0, [$st, $res]);
    ok('...linked as the child of the ticket that ran it (an ordinary parent link)', $link && (int)$link['source_ticket_id'] === $parent && $link['relation_type'] === 'parent', $link);
    ok('...made by the workflow, not an analyst', $link && $link['created_by_id'] === null, $link);
    $hist = $conn->query("SELECT ticket_id, analyst_id, new_value FROM ticket_audit WHERE field_name = 'Linked ticket' AND ticket_id IN ($parent, $child)")->fetchAll(PDO::FETCH_ASSOC);
    ok('...a history line on both tickets', count($hist) === 2 && !array_filter($hist, fn($h) => $h['analyst_id'] !== null), $hist);
    $links = ticketLinksFor($conn, $parent);
    ok('...and the parent lists it, as Link ticket would', str_contains(json_encode($links), (string)$child), $links);
    ok('...the result says whose child it is', (int)($res['child_of'] ?? 0) === $parent, $res);

    [$st, $res] = $run(false, ['ticket' => ['id' => $parent]]);
    $plain = (int)($res['ticket_id'] ?? 0);
    ok('not ticked: no link (unchanged)', $st === 'success' && $plain > 0 && !$conn->query("SELECT COUNT(*) FROM ticket_links WHERE target_ticket_id = $plain OR source_ticket_id = $plain")->fetchColumn());

    [$st, $res] = $run(true, ['submission' => ['note' => 'none']]);
    ok('no ticket behind the run: raised, not linked, and says why', $st === 'success' && !empty($res['ticket_id']) && array_key_exists('child_of', $res) && $res['child_of'] === null && str_contains((string)($res['child_of_note'] ?? ''), 'No ticket'), $res);

    // Control: a person's link is unchanged - recorded as that analyst.
    $admin = (int)$conn->query("SELECT id FROM analysts WHERE is_admin = 1 AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
    $byHand = ticketLinkCreate($conn, $admin, $plain, $parent, 'child_of');
    $who = $conn->query("SELECT created_by_id FROM ticket_links WHERE target_ticket_id = $plain AND relation_type = 'parent'")->fetchColumn();
    ok('control: a link made by an analyst still records the analyst', !empty($byHand['success']) && (int)$who === $admin, [$byHand, $who]);
} finally {
    $ids = implode(',', $made ?: [0]);
    $conn->exec("DELETE FROM ticket_links WHERE source_ticket_id IN ($ids) OR target_ticket_id IN ($ids)");
    $conn->exec("DELETE FROM emails WHERE ticket_id IN ($ids)");
    $conn->exec("DELETE FROM ticket_audit WHERE ticket_id IN ($ids)");
    $conn->exec("DELETE FROM tickets WHERE id IN ($ids) AND subject LIKE 'ZZ304%'");
    $conn->exec("DELETE FROM workflow_executions WHERE workflow_name = 'ZZ304' AND trigger_event = 'zz.test'");
}
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
