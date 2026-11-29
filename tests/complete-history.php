<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Complete history for tasks and tickets (GH #430, @Dr4inder) - wiki Complete-History-Design.
 *
 * WHAT THIS PINS DOWN, through the real endpoints on a test install:
 *   Tasks
 *     - title, priority, estimate, a link and tags each make one history line, with before/after
 *     - an UNCHANGED save makes none (the control)
 *     - a description change keeps both versions, opened through history.php?revision -
 *       and another task's revision is not served
 *     - a failed save (a task as its own parent) records nothing
 *     - a comment is read in, as a line, never its text
 *     - a time entry's "logged" line is written when it is logged and is NOT rewritten or
 *       lost when the entry is removed - removal is a line of its own (Dr4inder's point)
 *     - an entry logged before this kept no line is read in, marked "as it is now"
 *   Tickets
 *     - a change saved through assign_ticket.php gets exactly ONE audit line, by the server,
 *       with who did it - and log_ticket_audit.php (retired) writes nothing
 *     - a time entry: logged, changed (old and new kept), removed - and the logged line
 *       still says what was first logged
 *     - a note is read into the Audit as one line naming its kind, never its text
 *     - every line has a category for the filter
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_TEST_URL=http://localhost/freeitsm-prtest \
 *   FREEITSM_SESS_DIR=C:/wamp64/tmp php tests/complete-history.php      (from the prtest folder)
 * Everything is tagged zzch and removed at the end, also on failure.
 *
 * @wiki Complete-History-Developer-Guide
 */

$root = dirname(__DIR__);
chdir($root);
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/services/tickets.php';
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db = (string)$conn->query('SELECT DATABASE()')->fetchColumn();
if ($db === '' || $db !== getenv('FREEITSM_TEST_DATABASE')) { echo "SKIPPED: set FREEITSM_TEST_DATABASE to the database this may write to (this one is $db).\n"; exit(0); }
$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if ($base === '' || !in_array(parse_url($base, PHP_URL_HOST), ['localhost', '127.0.0.1'], true)) { echo "SKIPPED: set FREEITSM_TEST_URL to the local install that uses $db.\n"; exit(0); }
$sessDir = rtrim((string)(getenv('FREEITSM_SESS_DIR') ?: ''), '/');
if ($sessDir === '' || !is_dir($sessDir)) { echo "SKIPPED: set FREEITSM_SESS_DIR.\n"; exit(0); }
if (!TicketsService::auditDetailReady($conn)) { echo "SKIPPED: run Database Verification first.\n"; exit(0); }

$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = '') { global $pass, $fail; if ($ok) { $pass++; echo "  [PASS] $what\n"; } else { $fail++; echo "  [FAIL] $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; } }
function req(string $method, string $url, ?array $json, string $sid, string $tok): array {
    $ch = curl_init($url);
    $h = ['Cookie: PHPSESSID=' . $sid, 'X-CSRF-Token: ' . $tok, 'User-Agent: FreeITSM-test/1.0 (complete-history)'];
    if ($json !== null) { $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json)); }
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $h]);
    $body = (string)curl_exec($ch);
    $j = json_decode($body, true);
    return is_array($j) ? $j : ['raw' => substr($body, 0, 300)];
}

$tag = 'zzch' . bin2hex(random_bytes(3));
$made = ['tasks' => [], 'tickets' => [], 'tags' => [], 'sessions' => []];
echo "\nComplete history (GH #430)\n" . str_repeat('=', 70) . "\n";
try {
    $admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
    $sid = 'zzch' . bin2hex(random_bytes(10)); $tok = bin2hex(random_bytes(16));
    file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $admin . ';is_admin|i:1;' . CSRF_SESSION_KEY . '|s:' . strlen($tok) . ':"' . $tok . '";');
    $made['sessions'][] = "$sessDir/sess_$sid";
    $prios = $conn->query("SELECT id, name FROM task_priorities ORDER BY id LIMIT 2")->fetchAll(PDO::FETCH_ASSOC);
    $status = (int)$conn->query("SELECT id FROM task_statuses WHERE is_closed = 0 ORDER BY display_order, id LIMIT 1")->fetchColumn();

    $events = function (int $taskId, ?string $type = null) use ($conn) {
        $s = $conn->prepare("SELECT * FROM task_events WHERE task_id = ?" . ($type ? " AND event_type = ?" : "") . " ORDER BY id");
        $s->execute($type ? [$taskId, $type] : [$taskId]);
        return $s->fetchAll(PDO::FETCH_ASSOC);
    };
    $conn->prepare("INSERT INTO tasks (title, description, status_id, priority_id, created_by_id) VALUES (?, '<p>First</p>', ?, ?, ?)")
         ->execute(['zzch task ' . $tag, $status, $prios[0]['id'], $admin]);
    $task = $made['tasks'][] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO tasks (title, status_id, created_by_id) VALUES (?, ?, ?)")->execute(['zzch other ' . $tag, $status, $admin]);
    $other = $made['tasks'][] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO task_tags (name) VALUES (?)")->execute(['zzch-' . $tag]);
    $tagId = $made['tags'][] = (int)$conn->lastInsertId();
    $save = fn(array $in) => req('POST', "$base/api/tasks/save.php", ['id' => $task] + $in, $sid, $tok);

    echo "\nTasks - recorded in the save:\n";
    $r = $save(['title' => 'zzch renamed ' . $tag, 'priority' => $prios[1]['name'] ?? $prios[0]['name'], 'estimate_hours' => '2.5',
                'parent_task_id' => $other, 'tags' => ['zzch-' . $tag]]);
    check('the save works', ($r['success'] ?? false) === true, json_encode($r));
    $t = $events($task, 'title_changed');
    check('title: one line, with before and after', count($t) === 1 && $t[0]['from_value'] === 'zzch task ' . $tag && $t[0]['to_value'] === 'zzch renamed ' . $tag);
    check('priority: one line', count($events($task, 'priority_changed')) === (isset($prios[1]) ? 1 : 0));
    check('estimate: one line', count($events($task, 'estimate_changed')) === 1);
    $l = $events($task, 'linked');
    check('the link: one line naming what it points at', count($l) === 1 && $l[0]['to_value'] === 'zzch other ' . $tag);
    check('tags: one line', count($events($task, 'tags_changed')) === 1);
    $n = count($events($task));
    $save(['title' => 'zzch renamed ' . $tag, 'estimate_hours' => '2.5', 'parent_task_id' => $other, 'tags' => ['zzch-' . $tag]]);
    check('control: saving the same values again records nothing', count($events($task)) === $n, $n . ' -> ' . count($events($task)));
    $r = $save(['parent_task_id' => $task]);
    check('a failed save (its own parent) is refused...', ($r['success'] ?? true) === false);
    check('...and records nothing', count($events($task)) === $n);

    echo "\nTasks - the description:\n";
    $save(['description' => '<p>Second</p>']);
    $d = $events($task, 'description_changed');
    $rev = $d ? (int)(json_decode((string)$d[0]['detail_json'], true)['revision'] ?? 0) : 0;
    check('a description change is one line pointing at a revision', count($d) === 1 && $rev > 0);
    $v = req('GET', "$base/api/tasks/history.php?task_id=$task&revision=$rev", null, $sid, $tok);
    check('the revision keeps both versions', ($v['revision']['before'] ?? '') === '<p>First</p>' && ($v['revision']['after'] ?? '') === '<p>Second</p>', json_encode($v));
    $v = req('GET', "$base/api/tasks/history.php?task_id=$other&revision=$rev", null, $sid, $tok);
    check('another task\'s revision is not served', ($v['success'] ?? true) === false);

    echo "\nTasks - read in, and time entries:\n";
    req('POST', "$base/api/tasks/save_comment.php", ['task_id' => $task, 'comment' => 'zzch secret words'], $sid, $tok);
    $r = req('POST', "$base/api/tasks/save_time_entry.php", ['task_id' => $task, 'time_spent_minutes' => 90, 'entry_datetime' => '2026-11-20T10:00:00Z'], $sid, $tok);
    $entry = (int)($r['id'] ?? 0);
    req('POST', "$base/api/tasks/delete_time_entry.php", ['id' => $entry], $sid, $tok);
    $conn->prepare("INSERT INTO task_time_entries (task_id, analyst_id, time_spent_minutes, entry_datetime) VALUES (?, ?, 30, '2026-10-01 09:00:00')")->execute([$task, $admin]);
    $legacy = (int)$conn->lastInsertId();
    $h = req('GET', "$base/api/tasks/history.php?task_id=$task", null, $sid, $tok);
    $hist = $h['history'] ?? [];
    $byType = fn(string $type) => array_values(array_filter($hist, fn($x) => $x['type'] === $type));
    check('the comment is read in as one line', count($byType('comment_added')) === 1);
    check('...never its text', strpos(json_encode($hist), 'zzch secret words') === false);
    $logged = array_values(array_filter($byType('time_logged'), fn($x) => (int)($x['detail']['entry_id'] ?? 0) === $entry));
    check('the logged line is still there after the entry was removed, unchanged', count($logged) === 1 && (int)$logged[0]['detail']['minutes'] === 90 && empty($logged[0]['detail']['as_now']));
    check('...and the removal is a line of its own', count($byType('time_removed')) === 1);
    $old = array_values(array_filter($byType('time_logged'), fn($x) => (int)($x['detail']['entry_id'] ?? 0) === $legacy));
    check('an entry logged before this is read in, marked "as it is now"', count($old) === 1 && !empty($old[0]['detail']['as_now']));

    echo "\nTickets:\n";
    $tstatus = (int)$conn->query("SELECT id FROM ticket_statuses WHERE is_active = 1 ORDER BY display_order, id LIMIT 1")->fetchColumn();
    $tprios = $conn->query("SELECT id FROM ticket_priorities ORDER BY id LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);
    $conn->prepare("INSERT INTO tickets (ticket_number, subject, status_id, priority_id, created_datetime, updated_datetime) VALUES (?, 'zzch', ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())")
         ->execute([strtoupper($tag), $tstatus, $tprios[0]]);
    $ticket = $made['tickets'][] = (int)$conn->lastInsertId();
    $audits = function (string $field) use ($conn, $ticket) {
        $s = $conn->prepare("SELECT * FROM ticket_audit WHERE ticket_id = ? AND field_name = ? ORDER BY id");
        $s->execute([$ticket, $field]);
        return $s->fetchAll(PDO::FETCH_ASSOC);
    };
    if (count($tprios) > 1) {
        $r = req('POST', "$base/api/tickets/assign_ticket.php", ['ticket_id' => $ticket, 'priority_id' => $tprios[1]], $sid, $tok);
        $p = $audits('Priority');
        check('a change through the inbox\'s endpoint gets ONE audit line, by the server', ($r['success'] ?? false) === true && count($p) === 1, json_encode($r));
        check('...saying who did it', (int)($p[0]['analyst_id'] ?? 0) === $admin && ($p[0]['actor_kind'] ?? '') === 'analyst');
    }
    $before = (int)$conn->query("SELECT COUNT(*) FROM ticket_audit WHERE ticket_id = $ticket")->fetchColumn();
    $r = req('POST', "$base/api/tickets/log_ticket_audit.php", ['ticket_id' => $ticket, 'field_name' => 'Forged', 'old_value' => 'a', 'new_value' => 'b'], $sid, $tok);
    check('log_ticket_audit.php is retired: it writes nothing', ($r['retired'] ?? false) === true
        && (int)$conn->query("SELECT COUNT(*) FROM ticket_audit WHERE ticket_id = $ticket")->fetchColumn() === $before);

    $r = req('POST', "$base/api/tickets/save_time_entry.php", ['ticket_id' => $ticket, 'time_spent_minutes' => 60, 'entry_datetime' => '2026-11-21T09:00:00Z'], $sid, $tok);
    $tentry = (int)($r['id'] ?? 0);
    check('a ticket time entry is logged with its line', $tentry > 0 && count($audits('Time logged')) === 1, json_encode($r));
    req('POST', "$base/api/tickets/save_time_entry.php", ['id' => $tentry, 'ticket_id' => $ticket, 'time_spent_minutes' => 90, 'entry_datetime' => '2026-11-21T09:00:00Z'], $sid, $tok);
    $c = $audits('Time changed');
    $cd = $c ? json_decode((string)$c[0]['detail_json'], true) : [];
    check('changing it keeps the old and new minutes', count($c) === 1 && (int)$cd['from_minutes'] === 60 && (int)$cd['minutes'] === 90);
    req('POST', "$base/api/tickets/save_time_entry.php", ['id' => $tentry, 'ticket_id' => $ticket, 'time_spent_minutes' => 90, 'entry_datetime' => '2026-11-21T09:00:00Z'], $sid, $tok);
    check('control: saving it unchanged records nothing', count($audits('Time changed')) === 1);
    req('POST', "$base/api/tickets/delete_time_entry.php", ['id' => $tentry], $sid, $tok);
    $lg = $audits('Time logged');
    check('removed: a line of its own...', count($audits('Time removed')) === 1);
    check('...and the logged line still says 60 minutes', count($lg) === 1 && (int)json_decode((string)$lg[0]['detail_json'], true)['minutes'] === 60);

    req('POST', "$base/api/tickets/save_note.php", ['ticket_id' => $ticket, 'note_text' => 'zzch private note words', 'is_internal' => true], $sid, $tok);
    $a = req('GET', "$base/api/tickets/get_ticket_audit.php?ticket_id=$ticket", null, $sid, $tok);
    $notes = array_values(array_filter($a['audit'] ?? [], fn($x) => $x['field_name'] === 'Note added'));
    check('a note is read into the Audit as one line', count($notes) === 1 && ($notes[0]['detail']['internal'] ?? false) === true);
    check('...never its text', strpos(json_encode($a), 'zzch private note words') === false);
    check('every line has a category for the filter', ($a['audit'] ?? []) && !array_filter($a['audit'], fn($x) => empty($x['category'])));
} finally {
    foreach ($made['tasks'] as $t) {
        foreach (['task_events', 'task_time_entries', 'task_comments', 'task_tag_map', 'task_description_revisions'] as $tb) {
            try { $conn->prepare("DELETE FROM $tb WHERE task_id = ?")->execute([$t]); } catch (Throwable $e) {}
        }
    }
    foreach (array_reverse($made['tasks']) as $t) { $conn->prepare("UPDATE tasks SET parent_task_id = NULL WHERE id = ?")->execute([$t]); }
    foreach (array_reverse($made['tasks']) as $t) { try { $conn->prepare("DELETE FROM tasks WHERE id = ?")->execute([$t]); } catch (Throwable $e) { echo "  (task left: " . $e->getMessage() . ")\n"; } }
    foreach ($made['tags'] as $t) $conn->prepare("DELETE FROM task_tags WHERE id = ?")->execute([$t]);
    foreach ($made['tickets'] as $t) {
        foreach (['ticket_audit', 'ticket_time_entries', 'ticket_notes'] as $tb) $conn->prepare("DELETE FROM $tb WHERE ticket_id = ?")->execute([$t]);
        try { $conn->prepare("DELETE FROM tickets WHERE id = ?")->execute([$t]); } catch (Throwable $e) { echo "  (ticket left: " . $e->getMessage() . ")\n"; }
    }
    foreach ($made['sessions'] as $f) @unlink($f);
}
echo str_repeat('-', 70) . "\n  $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
