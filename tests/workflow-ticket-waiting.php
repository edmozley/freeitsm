<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * GH #504: the time-based trigger "A ticket has waited a number of days in its status"
 * (includes/ticket_waiting.php) and the {{last_message.*}} merge codes.
 *
 *   FREEITSM_TEST_DATABASE=<test db> php tests/workflow-ticket-waiting.php
 *
 * Makes ZZ tickets, emails and workflows and deletes them again. The detector looks at
 * every open ticket, so the test workflows only act on the ZZ tickets (a subject
 * condition); the runs and ledger rows it leaves for other tickets are removed too.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/service_context.php';
require_once __DIR__ . '/../workflow/includes/engine.php';
require_once __DIR__ . '/../includes/ticket_waiting.php';
require_once __DIR__ . '/../includes/workflow_reply.php';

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
echo "Workflow: A ticket has waited a number of days (GH #504)\n";

if (!ticketStatusSinceReady($conn)) { echo "Run Database Verification first (tickets.status_changed_datetime).\n"; exit(1); }
$open   = (int)$conn->query("SELECT id FROM ticket_statuses WHERE is_closed = 0 ORDER BY is_default DESC, display_order LIMIT 1")->fetchColumn();
$other  = (int)$conn->query("SELECT id FROM ticket_statuses WHERE is_closed = 0 AND id <> {$open} ORDER BY display_order LIMIT 1")->fetchColumn();
$closed = (int)$conn->query("SELECT id FROM ticket_statuses WHERE is_closed = 1 ORDER BY display_order LIMIT 1")->fetchColumn();
$analyst = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
$analystName = (string)$conn->query("SELECT full_name FROM analysts WHERE id = {$analyst}")->fetchColumn();

$tag = 'ZZ504' . bin2hex(random_bytes(3));
$tickets = []; $workflows = [];
$ticket = function (string $name, int $status, int $daysAgo) use ($conn, $tag, &$tickets) {
    $conn->prepare("INSERT INTO tickets (ticket_number, subject, status_id, created_datetime, status_changed_datetime)
                    VALUES (?, ?, ?, UTC_TIMESTAMP() - INTERVAL 60 DAY, UTC_TIMESTAMP() - INTERVAL ? DAY)")
         ->execute([$tag . '-' . $name, "$tag $name", $status, $daysAgo]);
    return $tickets[$name] = (int)$conn->lastInsertId();
};
$email = function (int $ticketId, string $direction, int $hoursAgo, array $extra = []) use ($conn) {
    $conn->prepare("INSERT INTO emails (ticket_id, subject, direction, received_datetime, body_content, body_type, is_auto_reply, sent_by_analyst_id)
                    VALUES (?, 'ZZ', ?, UTC_TIMESTAMP() - INTERVAL ? HOUR, ?, 'html', ?, ?)")
         ->execute([$ticketId, $direction, $hoursAgo, $extra['body'] ?? '<p>ZZ</p>', $extra['auto'] ?? 0, $extra['analyst'] ?? null]);
};
$workflow = function (array $daysCond, string $message) use ($conn, $tag, &$workflows) {
    $conds = [['field' => 'ticket.subject', 'op' => 'contains', 'value' => $tag], $daysCond];
    $conn->prepare("INSERT INTO workflows (name, trigger_event, conditions, actions, is_active) VALUES (?, 'ticket.waiting', ?, ?, 1)")
         ->execute(["$tag " . count($workflows), json_encode($conds), json_encode([['type' => 'log_message', 'args' => ['message' => $message]]])]);
    return $workflows[] = (int)$conn->lastInsertId();
};
/** The messages logged for one ticket by the test workflows, oldest first. */
$logged = function (int $ticketId) use ($conn, &$workflows) {
    $in = implode(',', $workflows ?: [0]);
    $rows = $conn->query("SELECT step_log, trigger_payload FROM workflow_executions WHERE workflow_id IN ($in) AND status = 'success' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $r) {
        $p = json_decode((string)$r['trigger_payload'], true);
        if ((int)($p['ticket']['id'] ?? 0) !== $ticketId) continue;
        foreach (json_decode((string)$r['step_log'], true) ?: [] as $s) {
            if (isset($s['result']['message'])) $out[] = $s['result']['message'];
        }
    }
    return $out;
};

try {
    // ---- which days fire, read from the workflows ----
    $workflow(['field' => 'waiting.days', 'op' => 'equals', 'value' => '3'], 'first reminder {{waiting.days}}');
    $workflow(['field' => 'waiting.days', 'op' => 'in', 'value' => '7'], 'second reminder {{waiting.days}}');
    $workflow(['field' => 'waiting.days', 'op' => 'in', 'value' => ['14']], 'close {{waiting.days}} after {{waiting.actual}} [{{waiting.since}}] :: {{last_message.text}} :: {{last_message.from_name}}');
    $steps = ticketWaitingThresholds($conn);
    ok('the days come from the workflows: equals 3, "one of 7", "one of 14"', array_values(array_intersect($steps, [3, 7, 14])) === [3, 7, 14], $steps);
    $gt = []; ticketWaitingCollect([['field' => 'waiting.days', 'op' => 'gt', 'value' => '6'], ['field' => 'waiting.days', 'op' => 'lt', 'value' => '9']], $gt);
    ok('"is greater than 6" names day 7; "is less than" names no day', $gt === [7], $gt);

    $a = $ticket('a', $open, 4);                       // past day 3
    $b = $ticket('b', $open, 8);                       // past 3 and 7 at once
    $c = $ticket('c', $open, 20); $email($c, 'Outbound', 24, ['analyst' => $analyst]);   // an analyst wrote yesterday
    $d = $ticket('d', $open, 4);  $email($d, 'Inbound', 24, ['auto' => 1]);              // only an out-of-office since
    $e = $ticket('e', $open, 4);  $email($e, 'Inbound', 24);                             // the requester answered yesterday
    $f = $ticket('f', $closed, 30);
    $g = $ticket('g', $open, 15);
    $email($g, 'Outbound', 24 * 16, ['analyst' => $analyst, 'body' => '<p>Could you send the error log?</p><blockquote type="cite">On Monday you wrote: old text</blockquote>']);
    $email($g, 'Outbound', 24 * 15, ['body' => '<p>Automatic reminder - not an analyst</p>']);

    workflowEmitTicketsWaiting($conn);
    ok('waited 4 days: the 3-day step fires', $logged($a) === ['first reminder 3'], $logged($a));
    ok('waited 8 days at once: only the LATEST step (7), not two in one go', $logged($b) === ['second reminder 7'], $logged($b));
    ok('an analyst wrote yesterday: the wait starts again, nothing fires', $logged($c) === [], $logged($c));
    ok('an out-of-office does NOT restart the wait', $logged($d) === ['first reminder 3'], $logged($d));
    ok('the requester answered yesterday: nothing fires', $logged($e) === [], $logged($e));
    ok('a closed ticket is never looked at', $logged($f) === [], $logged($f));
    $gl = $logged($g);
    ok('15 days: the 14-day step, with the real wait as waiting.actual', isset($gl[0]) && str_starts_with($gl[0], 'close 14 after 15'), $gl);
    ok('{{last_message.text}} is what the ANALYST last wrote, without the quoted email - not FreeITSM\'s own reminder', isset($gl[0]) && str_contains($gl[0], ':: Could you send the error log? ::') && !str_contains($gl[0], 'old text') && !str_contains($gl[0], 'Automatic'), $gl);
    ok('{{last_message.from_name}} is the analyst', isset($gl[0]) && str_ends_with($gl[0], ':: ' . $analystName), $gl);
    // GH #581: {{waiting.since}} came out raw - "2026-12-17 07:55:42.000000", in UTC - in a reminder email.
    $rawSince = (string)$conn->query("SELECT " . ticketWaitingSinceSql($conn) . " FROM tickets t WHERE t.id = " . (int)$g)->fetchColumn();
    preg_match('/\[(.*?)\]/', $gl[0] ?? '', $sm);
    ok('{{waiting.since}} is in the install date and time format and time zone, not the raw database value (#581)',
        ($sm[1] ?? '') !== '' && ($sm[1] ?? '') === fmt_datetime($rawSince) && !str_contains($sm[1], '.000000') && !str_contains($sm[1], $rawSince), [$sm[1] ?? null, $rawSince]);

    workflowEmitTicketsWaiting($conn);
    ok('the next run fires nothing again - once per step', $logged($a) === ['first reminder 3'] && $logged($b) === ['second reminder 7'], [$logged($a), $logged($b)]);

    // A new status re-arms every step: set it the way a workflow does, then age it.
    $r = WorkflowEngine::runActionList('ZZ', 'zz.test', [['type' => 'set_ticket_status', 'args' => ['ticket_id' => $a, 'status_id' => $other ?: $open]]], []);
    $stamp = $conn->query("SELECT TIMESTAMPDIFF(SECOND, status_changed_datetime, UTC_TIMESTAMP()) FROM tickets WHERE id = {$a}")->fetchColumn();
    ok('the Set status action records when the status changed', $other === 0 || ($stamp !== null && (int)$stamp < 60), [$r['status'] ?? null, $stamp]);
    $conn->exec("UPDATE tickets SET status_changed_datetime = UTC_TIMESTAMP() - INTERVAL 3 DAY - INTERVAL 1 HOUR WHERE id = {$a}");
    workflowEmitTicketsWaiting($conn);
    ok('...and a new wait reaches day 3 again: it fires again', $logged($a) === ['first reminder 3', 'first reminder 3'], $logged($a));

    // The ordinary way - the screen, the REST API and bulk edits all go through the service.
    if ($other) {
        $conn->exec("UPDATE tickets SET status_changed_datetime = UTC_TIMESTAMP() - INTERVAL 9 DAY WHERE id = {$e}");
        require_once __DIR__ . '/../includes/services/tickets.php';
        $ctx = new ActorContext(actorId: $analyst, companyScope: null, source: 'ui', actorName: 'test');
        TicketsService::updateTicket($conn, $ctx, $e, ['status_id' => $other], false);
        $stamp = $conn->query("SELECT TIMESTAMPDIFF(SECOND, status_changed_datetime, UTC_TIMESTAMP()) FROM tickets WHERE id = {$e}")->fetchColumn();
        ok('a status change on screen / API / bulk records when it changed', $stamp !== null && (int)$stamp < 60, $stamp);
        $conn->exec("UPDATE tickets SET status_changed_datetime = UTC_TIMESTAMP() - INTERVAL 9 DAY WHERE id = {$e}");
        TicketsService::updateTicket($conn, $ctx, $e, ['status_id' => $other, 'subject' => "$tag e2"], false);
        $days2 = $conn->query("SELECT TIMESTAMPDIFF(DAY, status_changed_datetime, UTC_TIMESTAMP()) FROM tickets WHERE id = {$e}")->fetchColumn();
        ok('...and saving without changing the status leaves it alone', (int)$days2 === 9, $days2);
    }

    $none = workflowLastAnalystMessage($conn, $f);
    ok('no analyst message: the codes are blank, not an error', $none['text'] === '' && $none['from_name'] === '', $none);
} finally {
    $ids = implode(',', $tickets ?: [0]);
    $conn->exec("DELETE FROM emails WHERE ticket_id IN ($ids)");
    $conn->exec("DELETE FROM ticket_audit WHERE ticket_id IN ($ids)");
    $conn->exec("DELETE FROM tickets WHERE id IN ($ids) AND ticket_number LIKE 'ZZ504%'");
    $wf = implode(',', $workflows ?: [0]);
    $conn->exec("DELETE FROM workflow_executions WHERE workflow_id IN ($wf) OR workflow_name LIKE 'ZZ%' AND trigger_event = 'zz.test'");
    $conn->exec("DELETE FROM workflows WHERE id IN ($wf) AND name LIKE 'ZZ504%'");
    // Ledger rows: this test's tickets, and any other open ticket the detector passed by.
    $conn->exec("DELETE FROM workflow_scheduled_emissions WHERE trigger_event = 'ticket.waiting'");
}
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
