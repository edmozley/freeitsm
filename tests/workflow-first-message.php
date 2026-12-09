<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Discussion #539: {{first_message.text}}, .from_name, .received and .subject - the request a
 * ticket was raised with, in any workflow on a ticket trigger.
 *
 *   - workflowFirstMessage(): the is_initial row as plain text, the quoted email cut, the
 *     sender's name (or address), blank codes for a ticket with no first message;
 *   - a real workflow run on "A ticket is created": the codes filled in, and the text NOT
 *     copied into the run history (trigger_payload);
 *   - a confidential ticket: blank in every action but Send email (same rule as the reply);
 *   - the variable picker offers it on ticket triggers.
 *
 *   FREEITSM_TEST_DATABASE=<test db> php tests/workflow-first-message.php
 *
 * Makes ZZ tickets, emails and a workflow and deletes them again.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/service_context.php';
require_once __DIR__ . '/../workflow/includes/engine.php';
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
echo "Workflow: the original request (discussion #539)\n";

$tag = 'ZZ539' . bin2hex(random_bytes(3));
$tickets = []; $wf = 0;
$ticket = function (string $name) use ($conn, $tag, &$tickets) {
    $conn->prepare("INSERT INTO tickets (ticket_number, subject, created_datetime) VALUES (?, ?, UTC_TIMESTAMP())")
         ->execute([$tag . '-' . $name, "$tag $name"]);
    return $tickets[$name] = (int)$conn->lastInsertId();
};
$initial = function (int $tid, string $html, string $fromName = 'ZZ Requester') use ($conn) {
    $conn->prepare("INSERT INTO emails (ticket_id, subject, from_address, from_name, direction, received_datetime, body_content, body_type, is_initial)
                    VALUES (?, 'ZZ printer on fire', 'zz.requester@example.com', ?, 'Inbound', UTC_TIMESTAMP(), ?, 'html', 1)")
         ->execute([$tid, $fromName, $html]);
};

try {
    $a = $ticket('a');
    $initial($a, '<p>The printer on floor 2 is jammed again.</p><div class="gmail_quote">On Monday someone wrote:<blockquote>old text</blockquote></div>');
    $conn->prepare("INSERT INTO emails (ticket_id, subject, direction, received_datetime, body_content, body_type, is_initial)
                    VALUES (?, 'ZZ later', 'Inbound', UTC_TIMESTAMP(), '<p>A later reply</p>', 'html', 0)")->execute([$a]);
    $fm = workflowFirstMessage($conn, $a);
    ok('the first message, as plain text, the quoted email cut', str_contains($fm['text'], 'jammed again') && !str_contains($fm['text'], 'old text') && !str_contains($fm['text'], 'later reply'), $fm);
    ok('...from, received and subject', $fm['from_name'] === 'ZZ Requester' && $fm['received'] !== '' && $fm['subject'] === 'ZZ printer on fire', $fm);
    $b = $ticket('b');
    $initial($b, '<p>No name given</p>', '');
    ok('no sender name: the address', workflowFirstMessage($conn, $b)['from_name'] === 'zz.requester@example.com');
    $c = $ticket('c');
    $none = workflowFirstMessage($conn, $c);
    ok('no first message: the codes are blank, not an error', $none['text'] === '' && $none['subject'] === '', $none);
    ok('the picker offers it on a ticket trigger', in_array('first_message.text', WorkflowEngine::availableFields('ticket.created'), true));
    ok('wanted only when a workflow mentions it', workflowFirstMessageWanted([['args' => ['message' => '{{first_message.text}}']]]) && !workflowFirstMessageWanted([['args' => ['message' => '{{ticket.subject}}']]]));

    // A real run on "A ticket is created".
    $conds = [['field' => 'ticket.subject', 'op' => 'contains', 'value' => $tag]];
    $conn->prepare("INSERT INTO workflows (name, trigger_event, conditions, actions, is_active) VALUES (?, 'ticket.created', ?, ?, 1)")
         ->execute(["$tag wf", json_encode($conds), json_encode([['type' => 'log_message', 'args' => ['message' => 'REQ {{first_message.text}} :: {{first_message.from_name}}']]])]);
    $wf = (int)$conn->lastInsertId();
    $run = function (int $tid) use ($conn, $wf, $tag) {
        WorkflowEngine::dispatch('ticket.created', ['ticket' => ['id' => $tid, 'subject' => "$tag run"]]);
        $r = $conn->query("SELECT step_log, trigger_payload FROM workflow_executions WHERE workflow_id = $wf ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
        $msg = '';
        foreach (json_decode((string)($r['step_log'] ?? ''), true) ?: [] as $s) if (isset($s['result']['message'])) $msg = $s['result']['message'];
        return [$msg, (string)($r['trigger_payload'] ?? '')];
    };
    [$msg, $payload] = $run($a);
    ok('a workflow on "A ticket is created" gets the request', str_contains($msg, 'REQ The printer on floor 2 is jammed again') && str_ends_with($msg, ':: ZZ Requester'), $msg);
    ok('...and the text is NOT copied into the run history', !str_contains($payload, 'jammed'), substr($payload, 0, 300));

    require_once __DIR__ . '/../includes/ticket_sensitivity.php';
    if (ticketSensitivityReady($conn)) {
        $conn->exec("UPDATE tickets SET sensitivity = 'confidential' WHERE id = $a");
        [$msg] = $run($a);
        ok('a confidential ticket: blank outside Send email', str_starts_with($msg, 'REQ  ::') && !str_contains($msg, 'jammed'), $msg);
    }
} finally {
    $ids = implode(',', $tickets ?: [0]);
    $conn->exec("DELETE FROM emails WHERE ticket_id IN ($ids)");
    $conn->exec("DELETE FROM ticket_audit WHERE ticket_id IN ($ids)");
    $conn->exec("DELETE FROM tickets WHERE id IN ($ids) AND ticket_number LIKE 'ZZ539%'");
    if ($wf) {
        $conn->exec("DELETE FROM workflow_executions WHERE workflow_id = $wf");
        $conn->exec("DELETE FROM workflows WHERE id = $wf AND name LIKE 'ZZ539%'");
    }
}
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
