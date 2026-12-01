<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * The requester's reply in a workflow (discussion #451) - includes/workflow_reply.php and the engine.
 *
 * WHAT THIS PINS DOWN:
 *   - quoted history is cut at the markers Outlook, Gmail, Apple Mail and plain-text mail write,
 *     a forward or an unmarked reply is left whole, and the cut never leaves nothing
 *   - HTML becomes readable plain text (lines and bullets kept, scripts and styles gone)
 *   - a portal reply, through the real endpoint (api/self-service/reply_ticket.php), runs a
 *     workflow whose note gets {{reply.new_text}} and {{reply.from}}
 *   - the run history keeps the short fields but NOT the reply's text
 *   - on a confidential ticket the text is blank in a note, the short fields are not
 *   - Send email puts the text into an HTML body escaped, lines kept
 *   - the editor offers the codes, with notes
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_TEST_URL=http://localhost/freeitsm-prtest \
 *   FREEITSM_SESS_DIR=C:/wamp64/tmp php tests/workflow-reply-text.php      (from the prtest folder)
 * Everything is tagged zzwr and removed at the end, also on failure.
 *
 * @wiki Workflow-Reply-Text-Design
 */

$root = dirname(__DIR__);
chdir($root);
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/workflow_reply.php';
require_once 'workflow/includes/engine.php';

$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = '') { global $pass, $fail; if ($ok) { $pass++; echo "  [PASS] $what\n"; } else { $fail++; echo "  [FAIL] $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; } }

echo "\nThe requester's reply in a workflow (discussion #451)\n" . str_repeat('=', 70) . "\n";

// ---- 1. Cutting quoted history: no database needed ----
$cut = fn(string $html) => workflowReplyCutText(workflowReplyPlain(workflowReplyCutHtml($html), 'html'));
check('Gmail: cut at gmail_quote',
    $cut('<div dir="ltr">Still jammed.</div><br><div class="gmail_quote"><div class="gmail_attr">On Mon, Jo wrote:</div><blockquote>old</blockquote></div>') === 'Still jammed.');
check('Outlook (web/new): cut at divRplyFwdMsg',
    $cut('<div>Turned it off.</div><hr><div id="divRplyFwdMsg"><b>From:</b> Desk<br><b>Sent:</b> Monday</div><div>old text</div>') === 'Turned it off.');
check('Apple Mail: cut at blockquote type=cite',
    $cut('<div>Thanks!</div><div><br><blockquote type="cite">On 28 Nov, Desk wrote:<br>old</blockquote></div>') === 'Thanks!');
check('Plain text: cut at "On ... wrote:"',
    workflowReplyCutText("Yes please.\n\nOn Mon, 28 Nov 2026 at 10:02, Service Desk <desk@example.com> wrote:\n> old") === 'Yes please.');
check('Plain text: "On ..." wrapped over two lines',
    workflowReplyCutText("Done.\nOn Mon, 28 Nov 2026 at 10:02, Service Desk\n<desk@example.com> wrote:\nold") === 'Done.');
check('Plain text: Outlook header From / Sent / To',
    workflowReplyCutText("Room 214, not 241.\n\nFrom: Service Desk\nSent: 28 November 2026 10:02\nTo: Sam\nSubject: RE: printer\nold") === 'Room 214, not 241.');
check('Plain text: -----Original Message-----',
    workflowReplyCutText("Fine.\n-----Original Message-----\nold") === 'Fine.');
check('Plain text: a run of > lines',
    workflowReplyCutText("Agreed.\n> old one\n> old two") === 'Agreed.');
check('A "From:" line in the reply itself is not a cut',
    workflowReplyCutText("From: the 2nd floor, all three printers.\nThey all jam.") === "From: the 2nd floor, all three printers.\nThey all jam.");
check('A single > line is not a cut', workflowReplyCutText("Speed > 10 MB/s now.\nThanks") === "Speed > 10 MB/s now.\nThanks");
check('Nothing before the quote: cut gives "", so the caller keeps the whole text',
    workflowReplyCutText("On Mon, 28 Nov 2026, Jo wrote:\nold") === '');
check('A marker with nothing before it does not cut the HTML',
    workflowReplyCutHtml('<div class="gmail_quote">fwd</div>') === '<div class="gmail_quote">fwd</div>');
check('HTML to text: paragraphs, bullets, entities; script and style gone',
    workflowReplyPlain('<style>p{x}</style><p>Hi &amp; thanks</p><ul><li>one</li><li>two</li></ul><script>alert(1)</script>', 'html') === "Hi & thanks\n\n- one\n- two");
check('Cut short over the cap, and says so',
    str_ends_with(workflowReplyCap(str_repeat('a', WORKFLOW_REPLY_MAX_CHARS + 50)), '(cut short - the whole reply is on the ticket)'));
check('workflowReplyTextWanted sees {{reply.new_text}} in an action and ignores {{reply.from}}',
    workflowReplyTextWanted([], [['type' => 'send_email', 'args' => ['body' => 'x {{reply.new_text}}']]])
    && !workflowReplyTextWanted([], [['type' => 'send_email', 'args' => ['body' => '{{reply.from}}']]]));

// ---- 2. Send email escapes the text in an HTML body ----
$m = new ReflectionMethod(WorkflowEngine::class, 'emailBodyVars');
$vars = $m->invoke(null, ['reply' => ['new_text' => "<b>hi</b>\nline 2"]], true);
check('Send email: in an HTML template the text is escaped, its lines kept',
    $vars['reply']['new_text'] === "&lt;b&gt;hi&lt;/b&gt;<br />\nline 2", $vars['reply']['new_text']);
$vars = $m->invoke(null, ['reply' => ['new_text' => '<b>hi</b>']], false);
check('Send email: a plain-text template is left for the whole-body escape', $vars['reply']['new_text'] === '<b>hi</b>');

// ---- 3. The editor offers the codes ----
$paths = array_column(WorkflowEngine::availableVariables('ticket.reply_received'), 'note', 'path');
check('The editor offers reply.new_text and reply.from on "The requester replies to a ticket", with notes',
    !empty($paths['reply.new_text']) && !empty($paths['reply.from']) && isset($paths['reply.body']));
check('...and not on another trigger', !isset(array_column(WorkflowEngine::availableVariables('ticket.created'), 'note', 'path')['reply.new_text']));

// ---- 4. Through the real endpoint, on the test database ----
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db = (string)$conn->query('SELECT DATABASE()')->fetchColumn();
$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
$sessDir = rtrim((string)(getenv('FREEITSM_SESS_DIR') ?: ''), '/');
if ($db === '' || $db !== getenv('FREEITSM_TEST_DATABASE') || $base === ''
    || !in_array(parse_url($base, PHP_URL_HOST), ['localhost', '127.0.0.1'], true) || $sessDir === '' || !is_dir($sessDir)) {
    echo "  (end-to-end checks skipped: set FREEITSM_TEST_DATABASE, FREEITSM_TEST_URL and FREEITSM_SESS_DIR for a test install)\n";
    echo "\n$pass passed, $fail failed\n";
    exit($fail ? 1 : 0);
}

$tag = 'zzwr' . bin2hex(random_bytes(3));
$made = ['user' => 0, 'ticket' => 0, 'workflow' => 0, 'files' => []];
try {
    $email = $tag . '@example.invalid';
    $conn->prepare("INSERT INTO users (email, display_name, created_at) VALUES (?, 'ZZWR Sam', UTC_TIMESTAMP())")->execute([$email]);
    $user = $made['user'] = (int)$conn->lastInsertId();
    $status = (int)$conn->query("SELECT id FROM ticket_statuses ORDER BY id LIMIT 1")->fetchColumn();
    $conn->prepare("INSERT INTO tickets (ticket_number, subject, status_id, user_id, created_datetime, updated_datetime) VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())")
         ->execute([strtoupper($tag), 'ZZWR printer', $status, $user]);
    $ticket = $made['ticket'] = (int)$conn->lastInsertId();

    // An emailed reply as stored: body is the whole message, new_text cut at Gmail's quote.
    $conn->prepare("INSERT INTO emails (subject, from_address, from_name, received_datetime, body_content, body_type, has_attachments, ticket_id, is_initial, direction)
                    VALUES ('RE: ZZWR printer', ?, 'ZZWR Sam', UTC_TIMESTAMP(), ?, 'html', 1, ?, 0, 'Inbound')")
         ->execute([$email, '<div dir="ltr">Still jammed.</div><div class="gmail_quote">On Mon, Desk wrote:<blockquote>Have you tried turning it off?</blockquote></div>', $ticket]);
    $mailId = (int)$conn->lastInsertId();
    $t = workflowReplyText($conn, $mailId);
    $f = workflowReplyFields($conn, $mailId);
    check('Emailed reply: new_text is cut at the quote', $t['new_text'] === 'Still jammed.', $t['new_text']);
    check('...body keeps the quoted part', str_contains($t['body'], 'Have you tried turning it off?'), $t['body']);
    check('...from, subject and attachments', $f['from'] === $email && $f['subject'] === 'RE: ZZWR printer' && $f['has_attachments'] === 'Yes' && $f['received'] !== '');

    $actions = [['type' => 'add_ticket_note', 'args' => [
        'ticket_id' => '{{ticket.id}}', 'write_to' => 'note',
        'note' => "NEW[{{reply.new_text}}] FROM[{{reply.from}}] ATT[{{reply.has_attachments}}]",
    ]]];
    $conditions = [['field' => 'ticket.id', 'op' => 'equals', 'value' => (string)$ticket]];
    $conn->prepare("INSERT INTO workflows (name, trigger_event, conditions, actions, is_active) VALUES (?, 'ticket.reply_received', ?, ?, 1)")
         ->execute(['ZZWR ' . $tag, json_encode($conditions), json_encode($actions)]);
    $wf = $made['workflow'] = (int)$conn->lastInsertId();

    $sid = $tag . bin2hex(random_bytes(8));
    $tok = bin2hex(random_bytes(32));
    file_put_contents("$sessDir/sess_$sid", 'ss_user_id|i:' . $user . ';ss_user_email|s:' . strlen($email) . ':"' . $email . '";csrf_token|s:64:"' . $tok . '";');
    $made['files'][] = "$sessDir/sess_$sid";
    $reply = function (string $text) use ($base, $sid, $tok, $ticket): array {
        $ch = curl_init($base . '/api/self-service/reply_ticket.php');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['ticket_id' => $ticket, 'body' => $text]),
            CURLOPT_HTTPHEADER => ['Cookie: PHPSESSID=' . $sid, 'X-CSRF-Token: ' . $tok, 'Content-Type: application/json', 'User-Agent: FreeITSM-test/1.0 (workflow-reply-text)']]);
        $j = json_decode((string)curl_exec($ch), true);
        return is_array($j) ? $j : [];
    };
    $lastNote = function () use ($conn, $ticket): string {
        $st = $conn->prepare("SELECT note_text FROM ticket_notes WHERE ticket_id = ? ORDER BY id DESC LIMIT 1");
        $st->execute([$ticket]);
        return (string)$st->fetchColumn();
    };

    $r = $reply("It still jams on page 2.\nRoom 214, not 241.");
    check('Portal reply saved', !empty($r['success']), json_encode($r));
    $note = $lastNote();
    check('The workflow note has the reply text, both lines', str_contains($note, "It still jams on page 2.") && str_contains($note, 'Room 214, not 241.'), $note);
    check('...and who sent it, and no attachments', str_contains($note, "FROM[$email]") && str_contains($note, 'ATT[No]'), $note);

    $st = $conn->prepare("SELECT trigger_payload FROM workflow_executions WHERE workflow_id = ? ORDER BY id DESC LIMIT 1");
    $st->execute([$wf]);
    $snap = (string)$st->fetchColumn();
    check('The run history keeps who sent it', str_contains($snap, $email), substr($snap, 0, 200));
    check('...but not the reply text', !str_contains($snap, 'Room 214'), substr($snap, 0, 300));

    // Confidential: the note action gets no text; the short fields stay.
    $conn->prepare("UPDATE tickets SET sensitivity = 'confidential' WHERE id = ?")->execute([$ticket]);
    $r = $reply('My grievance, in detail.');
    $note = $lastNote();
    check('Confidential ticket: the note gets no reply text', !empty($r['success']) && str_contains($note, 'NEW[]') && !str_contains($note, 'grievance'), $note);
    check('...but still says who sent it', str_contains($note, "FROM[$email]"), $note);

    // Send email on the same confidential ticket, as a dry run: the text is there (its recipients are checked when it sends).
    $conn->prepare("UPDATE workflows SET actions = ? WHERE id = ?")->execute([json_encode([['type' => 'send_email', 'args' => [
        'ticket_id' => '{{ticket.id}}', 'to' => $email, 'subject' => 'Reply', 'body' => 'NEW[{{reply.new_text}}]']]]), $wf]);
    $emailId = (int)$conn->query("SELECT MAX(id) FROM emails WHERE ticket_id = $ticket")->fetchColumn();
    $res = WorkflowEngine::manualFire($wf, ['ticket' => ['id' => $ticket], 'reply' => ['email_id' => $emailId]], true);
    $args = $res['step_log'][count($res['step_log']) - 1]['would_args'] ?? [];
    check('Confidential ticket: Send email does get the text', str_contains((string)($args['body'] ?? ''), 'My grievance'), json_encode($res['step_log']));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @' . $e->getLine());
} finally {
    if ($made['ticket']) {
        foreach (['ticket_notes', 'emails', 'ticket_audit'] as $t) {
            try { $conn->prepare("DELETE FROM $t WHERE ticket_id = ?")->execute([$made['ticket']]); } catch (Throwable) {}
        }
        try { $conn->prepare("DELETE FROM search_index WHERE entity_type = 'ticket' AND entity_id = ?")->execute([$made['ticket']]); } catch (Throwable) {}
        $conn->prepare("DELETE FROM tickets WHERE id = ?")->execute([$made['ticket']]);
    }
    if ($made['workflow']) {
        $conn->prepare("DELETE FROM workflow_executions WHERE workflow_id = ?")->execute([$made['workflow']]);
        $conn->prepare("DELETE FROM workflows WHERE id = ?")->execute([$made['workflow']]);
    }
    if ($made['user']) $conn->prepare("DELETE FROM users WHERE id = ?")->execute([$made['user']]);
    foreach ($made['files'] as $f) @unlink($f);
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
