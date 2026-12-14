<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Reply and forward drafts (GH #563).
 *
 *   php tests/ticket-reply-drafts.php        (from the TEST install - it reads config.php)
 *
 * What has to hold:
 *   - a draft is one per analyst + ticket + mode, and replacing it keeps one row;
 *   - another analyst never sees it (every read is keyed on the analyst);
 *   - reply and forward are separate;
 *   - discard / send delete it, and only the right one;
 *   - a body over the cap is refused, never truncated (a cut-off reply looks finished);
 *   - Tickets -> Settings "Keep unsent replies as drafts" is ON when never saved;
 *   - the endpoint uses the SESSION's analyst and checks ticket access, and
 *     send_email.php deletes the draft only after the email has gone.
 *
 * Writes ZZ rows to ticket_reply_drafts for one existing ticket and removes them.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/ticket_reply_drafts.php';

$pass = 0; $fail = 0;
function check(string $label, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ok    $label\n"; }
    else     { $fail++; echo "  FAIL  $label" . ($detail !== '' ? "  - $detail" : '') . "\n"; }
}

echo "Reply and forward drafts (GH #563)\n" . str_repeat('=', 64) . "\n";

echo "Files:\n";
$ep = file_get_contents(__DIR__ . '/../api/tickets/reply_draft.php');
check('the endpoint keys on the session analyst', str_contains($ep, "\$analystId = (int)\$_SESSION['analyst_id']") && !preg_match("/analyst_id'\]\s*\?\?/", $ep));
check('the endpoint checks ticket access', str_contains($ep, 'analystCanAccessTicket($conn, $analystId, $ticketId)'));
check('the endpoint needs the Tickets module', str_contains($ep, "requireModuleAccessJson('tickets')"));
$send = file_get_contents(__DIR__ . '/../api/tickets/send_email.php');
$sentAt = strpos($send, 'saveSentEmail(');
$delAt  = strpos($send, 'ticketReplyDraftDelete(');
check('send_email.php deletes the draft, AFTER the email has gone', $sentAt !== false && $delAt !== false && $delAt > $sentAt,
      'deleting first would lose the reply when the send fails');
$js = file_get_contents(__DIR__ . '/../assets/js/inbox.js');
check('closing the reply window keeps the draft before clearing the editor',
      (bool)preg_match('/function closeEmailModal\(\) \{\s*replyDraftEnd\(\);/', $js));
check('only user actions mark the reply dirty (input, paste, a command)', str_contains($js, "editor.on('input paste ExecCommand', markReplyDraftDirty)"));

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if (!ticketReplyDraftsAvailable($conn)) {
    echo "  SKIPPED - ticket_reply_drafts does not exist. Run Database Verification. A skip is not a pass.\n";
    echo "\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
}
$ticketId = (int)$conn->query('SELECT id FROM tickets ORDER BY id DESC LIMIT 1')->fetchColumn();
$an = array_map('intval', $conn->query('SELECT id FROM analysts ORDER BY id LIMIT 2')->fetchAll(PDO::FETCH_COLUMN));
if (!$ticketId || count($an) < 2) {
    echo "  SKIPPED - need a ticket and two analysts. A skip is not a pass.\n";
    echo "\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
}
[$a, $b] = $an;
$clean = fn() => $conn->prepare('DELETE FROM ticket_reply_drafts WHERE ticket_id = ? AND analyst_id IN (?, ?)')->execute([$ticketId, $a, $b]);

// Leave any real drafts these two have on this ticket alone: keep and put back.
$keep = $conn->prepare('SELECT * FROM ticket_reply_drafts WHERE ticket_id = ? AND analyst_id IN (?, ?)');
$keep->execute([$ticketId, $a, $b]);
$kept = $keep->fetchAll(PDO::FETCH_ASSOC);

echo "Service:\n";
try {
    $clean();
    ticketReplyDraftSave($conn, $a, $ticketId, 'reply', ['to' => 'zz@example.com', 'cc' => '', 'subject' => 'RE: ZZ', 'body' => '<p>ZZ first</p>']);
    $d = ticketReplyDraftGet($conn, $a, $ticketId, 'reply');
    check('a draft is kept and read back', $d && $d['body'] === '<p>ZZ first</p>' && $d['to'] === 'zz@example.com');
    ticketReplyDraftSave($conn, $a, $ticketId, 'reply', ['to' => 'zz@example.com', 'body' => '<p>ZZ second</p>']);
    $n = $conn->prepare('SELECT COUNT(*) FROM ticket_reply_drafts WHERE analyst_id = ? AND ticket_id = ? AND mode = ?');
    $n->execute([$a, $ticketId, 'reply']);
    check('saving again replaces it - one row', (int)$n->fetchColumn() === 1
        && ticketReplyDraftGet($conn, $a, $ticketId, 'reply')['body'] === '<p>ZZ second</p>');
    check('ANOTHER analyst does not see it', ticketReplyDraftGet($conn, $b, $ticketId, 'reply') === null,
        'a draft is somebody\'s unsent words');
    check('the forward draft is separate (none yet)', ticketReplyDraftGet($conn, $a, $ticketId, 'forward') === null);
    ticketReplyDraftSave($conn, $a, $ticketId, 'forward', ['body' => '<p>ZZ fwd</p>']);
    ticketReplyDraftDelete($conn, $a, $ticketId, 'forward');
    check('deleting the forward leaves the reply', ticketReplyDraftGet($conn, $a, $ticketId, 'forward') === null
        && ticketReplyDraftGet($conn, $a, $ticketId, 'reply') !== null);
    ticketReplyDraftDelete($conn, $b, $ticketId, 'reply');
    check('another analyst deleting "their" draft does not touch this one', ticketReplyDraftGet($conn, $a, $ticketId, 'reply') !== null);
    $threw = false;
    try { ticketReplyDraftSave($conn, $a, $ticketId, 'reply', ['body' => str_repeat('x', TICKET_REPLY_DRAFT_MAX_BYTES + 1)]); }
    catch (InvalidArgumentException $e) { $threw = $e->getMessage() === 'too_big'; }
    check('a body over the cap is refused, not cut off', $threw && ticketReplyDraftGet($conn, $a, $ticketId, 'reply')['body'] === '<p>ZZ second</p>');
    $threw = false;
    try { ticketReplyDraftSave($conn, $a, $ticketId, 'note', ['body' => 'x']); } catch (InvalidArgumentException $e) { $threw = true; }
    check('an unknown mode is refused', $threw);
    ticketReplyDraftDelete($conn, $a, $ticketId, 'reply');
    check('discard / send deletes it', ticketReplyDraftGet($conn, $a, $ticketId, 'reply') === null);

    echo "Setting:\n";
    $st = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'ticket_reply_drafts'");
    $st->execute(); $was = $st->fetchColumn();
    $conn->prepare("DELETE FROM system_settings WHERE setting_key = 'ticket_reply_drafts'")->execute();
    check('never saved = ON (the requester\'s choice)', ticketReplyDraftsOn($conn) === true);
    $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('ticket_reply_drafts', '0')")->execute();
    check('saved off = OFF', ticketReplyDraftsOn($conn) === false);
    $conn->prepare("DELETE FROM system_settings WHERE setting_key = 'ticket_reply_drafts'")->execute();
    if ($was !== false) $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('ticket_reply_drafts', ?)")->execute([$was]);
} finally {
    $clean();
    $ins = $conn->prepare('INSERT INTO ticket_reply_drafts (analyst_id, ticket_id, mode, to_addresses, cc_addresses, subject, body, updated_datetime) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    foreach ($kept as $k) $ins->execute([$k['analyst_id'], $k['ticket_id'], $k['mode'], $k['to_addresses'], $k['cc_addresses'], $k['subject'], $k['body'], $k['updated_datetime']]);
    $left = $conn->prepare("SELECT COUNT(*) FROM ticket_reply_drafts WHERE ticket_id = ? AND body LIKE '%ZZ %'");
    $left->execute([$ticketId]);
    check('CLEANED UP - no ZZ drafts remain', (int)$left->fetchColumn() === 0);
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
