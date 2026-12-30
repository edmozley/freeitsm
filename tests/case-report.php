<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * The case report (GH #204): one ticket and its linked work as a printable record.
 *
 *   FREEITSM_TEST_DATABASE=your_test_db php tests/case-report.php
 *
 * Why it exists: the report is evidence that leaves the building, so the things that matter
 * are what it must NOT do - run a customer's markup, show internal notes nobody chose to
 * include, name a task the reader may not open - and that what it leaves out is COUNTED,
 * not silently dropped. The first build lost every such count: the reads that made them ran
 * in arrow functions, which take the report by value, so "0 left out" printed whatever was
 * left out. The internal-notes check below is the one that caught it.
 *
 * Runs against the real database inside ONE transaction that is rolled back at the end, so
 * nothing it makes - a ZZ ticket, its messages and notes, a task with a checklist and a
 * subtask, linked changes and problems, a restricted ZZ analyst - outlives the run. Control: the internal note must
 * APPEAR when it is ticked in, or "absent when not ticked" proves nothing.
 */

chdir(__DIR__ . '/..');
$_SESSION = ['analyst_id' => 1, 'analyst_name' => 'ZZ Case Report Test'];
$_SERVER['HTTP_HOST'] = 'localhost';
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/i18n.php';
require_once 'includes/timezone.php';
require_once 'includes/rbac.php';
require_once 'includes/case_report.php';
require_once 'includes/case_report_page.php';
I18n::initFromSession();
Tz::init();

$pass = 0; $fail = 0;
/**
 * Records one check.
 *
 * @param string $what  what is being proved
 * @param bool $cond  true when it holds
 * @param string $detail  shown on failure
 */
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail ? "  <- {$detail}" : '') . "\n"; }
}

/** The page HTML for a report. */
function render(?array $r): string {
    ob_start();
    caseReportPage($r, false, null);
    return (string)ob_get_clean();
}

$testDatabase = getenv('FREEITSM_TEST_DATABASE');
if (!$testDatabase) {
    echo "SKIPPED: set FREEITSM_TEST_DATABASE to the disposable install's database.\n";
    exit(0);
}
$conn = connectToDatabase();
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $testDatabase) {
    echo "SKIPPED: the connected database does not match FREEITSM_TEST_DATABASE.\n";
    exit(0);
}
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$conn->beginTransaction();
try {
    $ins = function (string $sql, array $a) use ($conn): int { $conn->prepare($sql)->execute($a); return (int)$conn->lastInsertId(); };

    $evil = '<script>alert("zz-xss")</script><img src=x onerror="alert(1)">';
    $ticketId = $ins("INSERT INTO tickets (ticket_number, subject, created_datetime, updated_datetime) VALUES (?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
                     ['ZZ-CR-' . bin2hex(random_bytes(3)), 'ZZ case <b>subject</b> ' . $evil]);
    $ins("INSERT INTO emails (ticket_id, subject, from_name, from_address, received_datetime, body_content, body_type, direction)
          VALUES (?, 'ZZ hello', 'ZZ Customer', 'zz@example.com', UTC_TIMESTAMP(), ?, 'html', 'Inbound')",
         [$ticketId, '<p>ZZ message body visible</p>' . $evil . '<a href="javascript:alert(2)">zz link</a>']);
    $plainNote = "ZZ first line\r\n    indented line\r\n\r\n\tZZ second paragraph <value> & more";
    $ins("INSERT INTO ticket_notes (ticket_id, analyst_id, note_text, is_internal) VALUES (?, 1, ?, 0)", [$ticketId, $plainNote]);
    $command = "printf '%s' '<script>ZZ</script>'\n\tcat < input > result && echo done";
    $ins("INSERT INTO ticket_notes (ticket_id, analyst_id, note_text, is_internal) VALUES (?, 1, ?, 0)",
        [$ticketId, "ZZ shared note text\n    ZZ before command\n```sh\n$command\n```\nZZ after command\n\n    ZZ last line"]);
    $fileSql = "INSERT INTO documents (kind, title, original_name, mime_type, content_hash) VALUES ('file', 'ZZ image', ?, ?, ?)";
    $png = $ins($fileSql, ['ZZ <shot> & "test".png', 'image/png', str_repeat('a', 64)]);
    $private = $ins($fileSql, ['ZZ private.png', 'image/png', null]);
    $deleted = $ins($fileSql, ['ZZ deleted.png', 'image/png', null]);
    $conn->prepare("UPDATE documents SET deleted_datetime = UTC_TIMESTAMP() WHERE id = ?")->execute([$deleted]);
    $other = $ins($fileSql, ['ZZ other.pdf', 'application/pdf', null]);
    $privateNote = $ins("INSERT INTO ticket_notes (ticket_id, analyst_id, note_text, is_internal) VALUES (?, 1, ?, 1)",
        [$ticketId, "ZZ internal secret note\n```\nZZ private command\n```\n[image:$private]"]);
    $sharedNote = $ins("INSERT INTO ticket_notes (ticket_id, analyst_id, note_text, is_internal) VALUES (?, 1, ?, 0)",
        [$ticketId, "ZZ before[image:$png]ZZ after\n[image:$private] [image:$deleted] [image:$other]\n```\n[image:$png]\n```"]);
    $ins("INSERT INTO document_links (document_id, parent_type, parent_id)
          VALUES (?, 'ticket_note', ?), (?, 'ticket_note', ?), (?, 'ticket_note', ?), (?, 'ticket_note', ?)",
        [$png, $sharedNote, $private, $privateNote, $deleted, $sharedNote, $other, $sharedNote]);

    $taskId = $ins("INSERT INTO tasks (title, description, ticket_id, created_by_id) VALUES ('ZZ parent task', ?, ?, 1)", ['<p>ZZ task description</p>' . $evil, $ticketId]);
    $subId  = $ins("INSERT INTO tasks (title, parent_task_id, ticket_id, created_by_id) VALUES ('ZZ subtask', ?, ?, 1)", [$taskId, $ticketId]);
    $ins("INSERT INTO task_comments (task_id, analyst_id, comment) VALUES (?, 1, ?)", [$taskId, '<p>ZZ comment</p>' . $evil]);
    $listId = $ins("INSERT INTO task_checklists (task_id, title) VALUES (?, 'ZZ checklist')", [$taskId]);
    $itemA = $ins("INSERT INTO task_checklist_items (task_checklist_id, title, is_mandatory, is_completed, result, completed_by_name, completed_datetime)
                   VALUES (?, 'ZZ step passes', 1, 1, 'pass', 'ZZ Analyst', UTC_TIMESTAMP())", [$listId]);
    $ins("INSERT INTO task_checklist_items (task_checklist_id, title, is_mandatory, is_completed, result, exception_note)
          VALUES (?, 'ZZ step fails', 1, 1, 'fail', 'ZZ exception noted')", [$listId]);
    $ins("INSERT INTO task_checklist_item_events (task_id, task_checklist_id, item_id, checklist_title, item_title, action, after_json, actor_name, created_datetime)
          VALUES (?, ?, ?, 'ZZ checklist', 'ZZ step passes', 'result', '{\"result\":\"pass\"}', 'ZZ Analyst', UTC_TIMESTAMP())", [$taskId, $listId, $itemA]);

    // Both records have a positive control. A reader who cannot open them must not even
    // learn their titles from the contents, or their file names from the evidence index.
    $cid = $ins("INSERT INTO changes (title, description, test_plan, pir_lessons_learned, risk_likelihood)
                 VALUES ('ZZ linked change', ?, 'ZZ test plan', 'ZZ review', 2)", ['<b>ZZ change detail</b>' . $evil]);
    $ins("INSERT INTO change_tickets (change_id, ticket_id) VALUES (?, ?)", [$cid, $ticketId]);
    $ins("INSERT INTO change_comments (change_id, analyst_id, comment_text, is_internal)
          VALUES (?, 1, 'ZZ private comment', 1), (?, 1, 'ZZ public comment', 0)", [$cid, $cid]);
    $ins("INSERT INTO change_audit (change_id, analyst_id, action_type, new_value)
          VALUES (?, 1, 'comment', 'ZZ private preview'), (?, 1, 'status_change', 'ZZ change history')", [$cid, $cid]);
    $ins("INSERT INTO change_audit (change_id, analyst_id, action_type, field_name, old_value)
          VALUES (?, 1, 'field_change', 'Linked incident', 'ZZ other ticket'),
                 (?, 1, 'attachment', 'Attachment', 'ZZ former attachment')", [$cid, $cid]);
    $ins("INSERT INTO change_text_revisions (change_id, field_key, content, content_format, content_hash, source, created_datetime)
          VALUES (?, 'comment', 'ZZ deleted comment', 'text', REPEAT('a',64), 'ui', UTC_TIMESTAMP()),
                 (?, 'test_plan', 'ZZ previous plan', 'html', REPEAT('b',64), 'ui', UTC_TIMESTAMP())", [$cid, $cid]);
    $ins("INSERT INTO change_attachments (change_id, file_name, file_path, file_size, sha256)
          VALUES (?, 'zz_change.pdf', 'zz_never_open', 42, REPEAT('c',64))", [$cid]);
    $snapshot = json_encode(['revisions' => ['test_plan' => 42, 'description' => null]]);
    $round = $ins("INSERT INTO change_approvals (change_id, round_no, route, state, opened_datetime, decision_note, snapshot)
                   VALUES (?, 1, 'cab', 'approved', UTC_TIMESTAMP(), 'ZZ decision', ?)", [$cid, $snapshot]);
    $ins("INSERT INTO change_approval_votes (approval_id, analyst_id, is_required, is_counted, vote, comment, voted_datetime)
          VALUES (?, 1, 1, 1, 'approve', 'ZZ vote', UTC_TIMESTAMP())", [$round]);
    $cl = $ins("INSERT INTO change_checklists (change_id, title) VALUES (?, 'ZZ change checklist')", [$cid]);
    $ins("INSERT INTO change_checklist_steps (change_checklist_id, title, result, exception_note)
          VALUES (?, 'ZZ verify', 'fail', 'ZZ change exception')", [$cl]);
    $pid = $ins("INSERT INTO problems (title, root_cause, workaround, is_known_error)
                 VALUES ('ZZ linked problem', ?, 'ZZ workaround', 1)", ['ZZ root cause ' . $evil]);
    $ins("INSERT INTO problem_tickets (problem_id, ticket_id) VALUES (?, ?)", [$pid, $ticketId]);
    $other = $ins("INSERT INTO changes (title) VALUES ('ZZ indirect change')", []);
    $ins("INSERT INTO change_relations (change_id, related_type, related_id, relation_type)
          VALUES (?, 'problem', ?, 'fixes'), (?, 'problem', ?, 'fixes')", [$cid, $pid, $other, $pid]);
    $doc = $ins("INSERT INTO documents (kind, title, external_url) VALUES ('link', 'ZZ evidence', 'https://example.invalid/zz')", []);
    $ins("INSERT INTO document_links (document_id, parent_type, parent_id)
          VALUES (?, 'change', ?), (?, 'problem', ?), (?, 'ticket', ?)", [$doc, $cid, $doc, $pid, $doc, $ticketId]);
    $file = $ins("INSERT INTO documents (kind, title) VALUES ('files', 'ZZ unavailable file')", []);
    $ins("INSERT INTO document_links (document_id, parent_type, parent_id) VALUES (?, 'problem', ?)", [$file, $pid]);
    $ins("INSERT INTO problem_notes (problem_id, analyst_id, note) VALUES (?, 1, 'ZZ private journal')", [$pid]);
    $ins("INSERT INTO problem_audit (problem_id, analyst_id, action_type, field_name, new_value)
          VALUES (?, 1, 'modified', 'workaround', 'ZZ problem history')", [$pid]);

    echo "Ticket report, as an administrator\n";
    $all = CaseReport::options(['set' => 1, 's' => CaseReport::SECTIONS, 'contents' => 1]);
    $r = CaseReport::forTicket($conn, $ticketId, 1, $all);
    $html = render($r);
    ok('it is found', $r !== null);
    ok('no section was unreadable', $r && !$r['unavailable'], json_encode($r['unavailable'] ?? null));
    ok('the message body is there', str_contains($html, 'ZZ message body visible'));
    ok('no script survives anywhere', !str_contains($html, '<script>alert'));
    // A live tag only: the escaped subject legitimately shows the text "onerror=" inside &lt;...&gt;.
    // The PAYLOAD as a live tag. Not "any <img>" or "any on...=": the page's own logo is an
    // image and its choices panel submits on change - those are the page, not the record.
    $liveTag = '/<img\b[^>]*\bsrc=["\']?x\b|<[^>]*\bonerror\s*=/i';
    ok('control: the live-tag pattern catches a live tag', preg_match($liveTag, '<p><img src=x onerror="a()"></p>') === 1
       && preg_match($liveTag, '&lt;img src=x onerror=&quot;a&quot;&gt;') === 0);
    ok('no live image tag or event handler survives', !preg_match($liveTag, $html));
    ok('no javascript: link survives', !str_contains($html, 'javascript:alert'));
    ok('the subject is escaped, not rendered', str_contains($html, '&lt;b&gt;subject&lt;/b&gt;'));
    ok('the shared note is there', str_contains($html, 'ZZ shared note text'));
    ok('plain notes preserve CRLF, indentation, blank lines and literal markup', str_contains($html,
        '<div class="cr-note-text">' . htmlspecialchars($plainNote, ENT_QUOTES, 'UTF-8') . '</div>'));
    ok('mixed notes retain whitespace on both sides of code', str_contains($html, "ZZ shared note text\n    ZZ before command\n")
        && str_contains($html, "ZZ after command\n\n    ZZ last line"));
    ok('the shared command is escaped, with whitespace intact', str_contains($html,
        '<pre class="cr-note-code"><code>' . htmlspecialchars($command, ENT_QUOTES, 'UTF-8') . '</code></pre>'));
    ok('the command cannot add HTML and the following text remains', !str_contains($html, '<script>ZZ</script>') && str_contains($html, 'ZZ after command'));
    ok('an internal command is hidden by default', !str_contains($html, 'ZZ private command'));
    ok('the internal note is NOT there by default', !str_contains($html, 'ZZ internal secret note'));
    ok('...and it is counted as left out', ($r['hidden']['internal_notes'] ?? 0) === 1, (string)($r['hidden']['internal_notes'] ?? 'null'));
    ok('...and the report says so', str_contains($html, 'Internal notes are not included (1 left out)'));
    ok('the task, its checklist results and exception are there',
       str_contains($html, 'ZZ parent task') && str_contains($html, 'ZZ step fails') && str_contains($html, 'ZZ exception noted') && str_contains($html, 'res-fail'));
    ok('the subtask is inside the report', str_contains($html, 'ZZ subtask'));
    ok('the step change is in the task history', str_contains($html, 'ZZ step passes: result Pass'));
    ok('times say which zone they are in', str_contains($html, 'All times are in ' . date_default_timezone_get()));

    echo "Control: the internal note when it is ticked in\n";
    $withInternal = render(CaseReport::forTicket($conn, $ticketId, 1, CaseReport::options(['set' => 1, 's' => CaseReport::SECTIONS, 'internal' => 1])));
    ok('it appears', str_contains($withInternal, 'ZZ internal secret note'));
    ok('the internal command renders when included', str_contains($withInternal, '<code>ZZ private command</code>'));
    $noNotes = render(CaseReport::forTicket($conn, $ticketId, 1, CaseReport::options(['set' => 1, 's' => ['conversation'], 'internal' => 1, 'note_images' => 1])));
    ok('disabling notes also excludes all note code', !str_contains($noNotes, 'ZZ private command') && !str_contains($noNotes, 'ZZ first line') && !str_contains($noNotes, 'ZZ after command')
        && !str_contains($noNotes, '<pre class="cr-note-code">'));

    echo "Pictures in ticket notes\n";
    $report = function (array $q) use ($conn, $ticketId): string {
        return render(CaseReport::forTicket($conn, $ticketId, 1, CaseReport::options($q)));
    };
    $default = $report([]);
    $src = fn($id) => 'src="../api/documents/download.php?id=' . $id . '"';
    ok('a new preview includes pictures and keeps the choice for print', str_contains($default, 'name="note_images" value="1" checked')
        && str_contains($default, 'note_images=1') && !CaseReport::options(['print' => 1])['note_images']);
    ok('the picture stays between the right words and the code example stays literal',
        str_contains($default, 'ZZ before<figure class="cr-note-image"><img ' . $src($png)) && str_contains($default, '</figure>ZZ after')
        && substr_count($default, $src($png)) === 1 && str_contains($default, "<code>[image:$png]</code>"));
    ok('the caption escapes the filename and the index keeps the fingerprint', str_contains($default,
        'ZZ &lt;shot&gt; &amp; &quot;test&quot;.png · Document #' . $png . '</figcaption>') && str_contains($default, str_repeat('a', 64)));
    ok('another note, a deleted file and a non-image cannot supply a picture', str_contains($default,
        '[Image unavailable] [Image unavailable] [Image unavailable]')
        && !str_contains($default, $src($private)) && !str_contains($default, 'ZZ private.png')
        && !str_contains($default, $src($deleted)) && !str_contains($default, $src($other)));
    ok('unticked pictures leave the index intact and do not load a file', str_contains($html, '[Image omitted]')
        && !str_contains($html, $src($png)) && !str_contains($html, 'note_images=1') && str_contains($html, str_repeat('a', 64)));
    $notesOnly = $report(['set' => 1, 's' => ['notes'], 'internal' => 1, 'note_images' => 1]);
    ok('without the index each note can still show only its own picture', substr_count($notesOnly, $src($private)) === 1
        && substr_count($notesOnly, $src($png)) === 1 && !str_contains($notesOnly, str_repeat('a', 64)));
    ok('leaving out notes drops the option and all pictures', !str_contains($noNotes, 'note_images') && !str_contains($noNotes, $src($png)));

    echo "Optional records in a ticket report\n";
    ok('neither linked section is selected on first visit', !str_contains($default, 'ZZ linked') && !str_contains($default, 'zz_change.pdf'));
    $changeOnly = $report(['s' => ['changes']]);
    ok('change only, without history or files', str_contains($changeOnly, 'ZZ linked change')
       && !str_contains($changeOnly, 'ZZ linked problem') && !str_contains($changeOnly, 'ZZ previous plan')
       && !str_contains($changeOnly, 'zz_change.pdf'));
    $problemOnly = $report(['s' => ['problems']]);
    ok('a problem refers only to changes already in this report',
       array_keys($r['problems'][0]['changes'] ?? []) === [$cid] && !str_contains($html, 'ZZ indirect change')
       && !str_contains($problemOnly, ChangesService::reference($cid)));
    ok('evidence includes every selected parent', substr_count($html, 'ZZ evidence') === 3
       && substr_count($default, 'ZZ evidence') === 1 && !str_contains($problemOnly, 'ZZ evidence'));
    ok('an unavailable Files item is counted, never named', !str_contains($html, 'ZZ unavailable file')
       && $r['hidden']['documents'] === 1);
    preg_match('/class="cr-btn cr-print" href="\?([^"]+)"/', $html, $link);
    parse_str(html_entity_decode($link[1] ?? ''), $params);
    ok('print keeps both selections', !empty($params['print']) && ($params['s'] ?? []) === $all['sections']);
    ok('uses the risk scale and the recorded revision ids', str_contains($html, '(2/5)')
       && str_contains($html, 'Revision #42') && !str_contains($html, 'Revision #0'));
    ok('approval codes print in the Changes screens\' words, not as stored (PR #649 review)',
       str_contains($html, 'Round 1 · CAB vote · Approved') && !str_contains($html, '· cab ·'));
    ok('audit does not name other tickets even with internal notes', !str_contains($withInternal, 'ZZ other ticket'));
    ok('audit respects the evidence choice', str_contains($html, 'ZZ former attachment')
       && !str_contains($report(['s' => ['changes', 'history']]), 'ZZ former attachment'));
    ok('the internal flag alone is insufficient', !str_contains($report(['s' => ['changes', 'problems', 'history'], 'internal' => 1]), 'ZZ private'));
    ok('problem only, no implicit expansion', str_contains($problemOnly, 'ZZ linked problem')
       && !str_contains($problemOnly, 'ZZ linked change') && !str_contains($problemOnly, 'ZZ problem history'));
    ok('both records are linked in the contents', str_contains($html, 'href="#change-' . $cid . '"')
       && str_contains($html, 'href="#problem-' . $pid . '"'));
    foreach (['ZZ change detail', 'ZZ test plan', 'ZZ review', 'ZZ public comment', 'ZZ decision', 'ZZ vote',
              'ZZ change exception', 'ZZ change history', 'ZZ previous plan', 'zz_change.pdf', str_repeat('c', 64),
              'ZZ root cause', 'ZZ workaround', 'ZZ problem history'] as $value) {
        ok('includes ' . $value, str_contains($html, $value));
    }
    ok('no storage path in the report', !str_contains($html, 'zz_never_open'));
    foreach (['ZZ private comment', 'ZZ private journal', 'ZZ private preview', 'ZZ deleted comment'] as $value) {
        ok('internal choice also protects ' . $value, !str_contains($html, $value) && str_contains($withInternal, $value));
    }

    echo "A reader without Tasks\n";
    $zz = $ins("INSERT INTO analysts (username, password_hash, full_name, email, can_access_all_modules) VALUES (?, 'x', 'ZZ No Tasks', 'zz-nt@example.invalid', 0)",
               ['zz_cr_' . bin2hex(random_bytes(3))]);
    $ins("INSERT INTO analyst_modules (analyst_id, module_key) VALUES (?, 'tickets')", [$zz]);
    $rn = CaseReport::forTicket($conn, $ticketId, $zz, $all);
    $hn = render($rn);
    ok('the ticket is still reported', $rn !== null && str_contains($hn, 'ZZ message body visible'));
    ok('no task is named', !str_contains($hn, 'ZZ parent task') && !str_contains($hn, 'ZZ subtask'));
    ok('restricted changes and problems are counted but never named', ($rn['hidden']['changes'] ?? 0) === 1
       && ($rn['hidden']['problems'] ?? 0) === 1 && !str_contains($hn, 'ZZ linked')
       && !str_contains($hn, 'zz_change.pdf') && !str_contains($hn, 'ZZ root cause')
       && substr_count($hn, 'ZZ evidence') === 1);
    ok('the report says why the tasks are missing', str_contains($hn, 'you do not have access to Tasks'));
    ok('a task-only report is refused for them', CaseReport::forTask($conn, $taskId, $zz, $all) === null);

    echo "Choosing sections\n";
    $only = render(CaseReport::forTicket($conn, $ticketId, 1, CaseReport::options(['set' => 1, 's' => ['history']])));
    ok('a section left out is left out', !str_contains($only, 'ZZ message body visible') && !str_contains($only, 'ZZ parent task'));
    ok('and the report names what was left out', str_contains($only, 'Left out by choice:'));

    echo "Printing records the export\n";
    CaseReport::recordExport($conn, $r, 1);
    $st = $conn->prepare("SELECT new_value FROM ticket_audit WHERE ticket_id = ? AND field_name = 'Case report'");
    $st->execute([$ticketId]);
    $rec = (string)$st->fetchColumn();
    ok('the print records both sections', str_contains($rec, 'changes') && str_contains($rec, 'problems'));
    ok('a Case report line is on the ticket\'s audit trail, with the scope', str_contains($rec, 'Exported by ZZ Case Report Test') && str_contains($rec, 'conversation'));

    echo "A task on its own\n";
    $rt = CaseReport::forTask($conn, $taskId, 1, $all);
    $ht = render($rt);
    ok('standalone task reports cannot request either section', !str_contains($ht, 'value="changes"')
       && !str_contains($ht, 'value="problems"') && !array_intersect(['changes', 'problems'], $rt['options']['sections']));
    ok('it is reported with its subtask', $rt !== null && str_contains($ht, 'ZZ parent task') && str_contains($ht, 'ZZ subtask'));
    ok('the task description is cleaned too', str_contains($ht, 'ZZ task description') && !str_contains($ht, '<script>alert'));
} finally {
    $conn->rollBack();
}

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
