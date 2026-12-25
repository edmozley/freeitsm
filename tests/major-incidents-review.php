<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Major incidents, stage 4 - the post-incident review (wiki Major-Incidents-Design section 5):
 * started on Resolve (required by default; offered when optional; never for a stood-down one),
 * owned by the manager and due in N working days, the template's questions COPIED onto it, who
 * may write it, actions that become tasks on its ticket, "root cause not known" that becomes a
 * linked problem, Complete (every question answered, the root cause decided), the review_completed
 * trigger, reviews outstanding / overdue (Dashboard, Watchtower, the list), the AI tool's line,
 * and the endpoints and pages over HTTP.
 *
 * TRAP: the workflow engine writes through its OWN connection, so this test cannot use a
 * transaction - everything is a ZZ row, deleted in `finally`; the General settings are put back.
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<that install> php tests/major-incidents-review.php
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/major_incidents.php';
require_once __DIR__ . '/../includes/mcp/tools.php';

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $expected !== $conn->query('SELECT DATABASE()')->fetchColumn()) {
    echo "SKIPPED: set FREEITSM_TEST_DATABASE to the throwaway database config.php uses.\n";
    exit(0);
}
if (!MajorIncidentsService::ready($conn) || !MajorIncidentsService::reviewReady($conn)) { echo "SKIPPED: run Database Verification first.\n"; exit(0); }
$url = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
$sessDir = rtrim(getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp', '/');

$pass = 0; $fail = 0;
function ok(string $what, bool $good, $detail = ''): void {
    global $pass, $fail;
    if ($good) { $pass++; echo "  PASS  $what\n"; }
    else { $fail++; echo "  FAIL  $what" . ($detail !== '' ? "\n        " . (is_string($detail) ? $detail : json_encode($detail)) : '') . "\n"; }
}
function refused(callable $fn): string {
    try { $fn(); return ''; } catch (ServiceError $e) { return $e->errorCode; }
}

$tag = 'ZZMR' . bin2hex(random_bytes(2));
$made = ['tickets' => [], 'analysts' => [], 'mis' => [], 'workflows' => [], 'questions' => [], 'sessions' => []];
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$actx = new ActorContext($admin, null, 'ui', 'en', 'ZZ tester');
$saved = $conn->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ('mi_review_mode', 'mi_review_due_days')")->fetchAll(PDO::FETCH_KEY_PAIR);

try {
    $mkAnalyst = function (string $user) use ($conn, &$made, $tag) {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants) VALUES (?, '!', ?, ?, 1, 0, 1, 1)")
             ->execute(["$tag$user", "$tag $user", strtolower("$tag$user@example.invalid")]);
        return $made['analysts'][] = (int)$conn->lastInsertId();
    };
    $mgr = $mkAnalyst('mgr');
    $next = $mkAnalyst('next');
    $plain = $mkAnalyst('plain');
    $mctx = new ActorContext($mgr, null, 'ui', 'en', "$tag mgr");
    $pctx = new ActorContext($plain, null, 'ui', 'en', "$tag plain");
    $conn->prepare("INSERT INTO workflows (name, trigger_event, conditions, actions, is_active) VALUES (?, 'major_incident.review_completed', ?, ?, 1)")->execute([
        "$tag done", json_encode([['field' => 'ticket.subject', 'op' => 'contains', 'value' => $tag]]),
        json_encode([['type' => 'log_message', 'args' => ['message' => "$tag {{major_incident.reference}}"]]]),
    ]);
    $made['workflows'][] = $wf = (int)$conn->lastInsertId();
    $declare = function (string $subject) use ($conn, $actx, $mgr, &$made, $tag) {
        $id = MajorIncidentsService::declare($conn, $actx, ['new_ticket' => ['subject' => "$tag $subject", 'requester_email' => strtolower("$tag-rep@example.invalid")], 'manager_analyst_id' => $mgr]);
        $made['mis'][] = $id;
        $made['tickets'][] = (int)$conn->query("SELECT ticket_id FROM major_incidents WHERE id = $id")->fetchColumn();
        return $id;
    };

    echo "Settings and working days\n";
    MajorIncidentsService::saveSettings($conn, $actx, ['review_mode' => 'required', 'review_due_days' => 5]);
    $s = MajorIncidentsService::settings($conn);
    ok('a review is required, due in 5 working days (the defaults)', $s['review_mode'] === 'required' && $s['review_due_days'] === 5);
    ok('a mode that is not offered is refused', refused(fn() => MajorIncidentsService::saveSettings($conn, $actx, ['review_mode' => 'never'])) === 'invalid_field');
    ok('0 working days is refused', refused(fn() => MajorIncidentsService::saveSettings($conn, $actx, ['review_due_days' => 0])) === 'invalid_field');
    ok('5 working days from a Friday is the next Friday', MajorIncidentsService::addWorkingDays('2026-12-25', 5) === '2027-01-01');
    ok('1 working day from a Saturday is the Monday', MajorIncidentsService::addWorkingDays('2026-12-26', 1) === '2026-12-28');

    echo "\nResolving starts the review\n";
    $q = $made['questions'][] = MajorIncidentsService::saveReviewQuestion($conn, $actx, ['question' => "$tag were the right people told?", 'hint' => 'zz hint']);
    $off = $made['questions'][] = MajorIncidentsService::saveReviewQuestion($conn, $actx, ['question' => "$tag retired", 'is_active' => 0]);
    $id = $declare('payroll is down');
    ok('no review while it is active', MajorIncidentsService::get($conn, $actx, $id)['review'] === null
        && refused(fn() => MajorIncidentsService::startReview($conn, $actx, $id)) === 'not_resolved');
    MajorIncidentsService::close($conn, $actx, $id, 'resolved', 'restarted the payroll service');
    $rv = MajorIncidentsService::get($conn, $actx, $id)['review'];
    ok('resolving starts its review', is_array($rv) && $rv['status'] === 'open', $rv);
    ok('...owned by its manager', ($rv['owner']['id'] ?? 0) === $mgr);
    ok('...due in 5 working days', $rv['due_date'] === MajorIncidentsService::addWorkingDays(date('Y-m-d'), 5), $rv['due_date']);
    $qs = array_column($rv['answers'], 'question');
    ok('...with the questions in use copied onto it (not the retired one)', in_array("$tag were the right people told?", $qs, true) && !in_array("$tag retired", $qs, true)
        && count($qs) === count(MajorIncidentsService::reviewQuestions($conn, true)), $qs);
    ok('...the owner is told', (int)$conn->query("SELECT COUNT(*) FROM notifications WHERE analyst_id = $mgr AND entity_type = 'major_incident' AND entity_id = $id AND event_type = 'major_incident.review'")->fetchColumn() === 1);
    ok('...and the timeline says so', in_array('review_started', array_column(MajorIncidentsService::get($conn, $actx, $id)['timeline'], 'event'), true));
    ok('the facts come from the timeline', $rv['facts']['declared'] !== null && $rv['facts']['resolved'] !== null && is_int($rv['facts']['minutes']) && $rv['facts']['children'] === 0, $rv['facts']);
    ok('starting it again returns the same review', MajorIncidentsService::startReview($conn, $actx, $id) === $rv['id']);
    MajorIncidentsService::saveReviewQuestion($conn, $actx, ['id' => $q, 'question' => "$tag changed later"]);
    $qs2 = array_column(MajorIncidentsService::get($conn, $actx, $id)['review']['answers'], 'question');
    ok('changing the template never rewrites a review', in_array("$tag were the right people told?", $qs2, true) && !in_array("$tag changed later", $qs2, true));

    $sd = $declare('false alarm');
    MajorIncidentsService::close($conn, $actx, $sd, 'stood_down', 'it was a test');
    ok('a stood-down major incident gets no review', MajorIncidentsService::get($conn, $actx, $sd)['review'] === null);

    MajorIncidentsService::saveSettings($conn, $actx, ['review_mode' => 'optional']);
    $o1 = $declare('optional one');
    MajorIncidentsService::close($conn, $actx, $o1, 'resolved');
    $g = MajorIncidentsService::get($conn, $actx, $o1);
    ok('optional: no review unless it is asked for', $g['review'] === null && $g['review_mode'] === 'optional' && $g['can_start_review'] === true);
    $o2 = $declare('optional two');
    MajorIncidentsService::close($conn, $actx, $o2, 'resolved', '', null, null, true);
    ok('optional: the Resolve tick starts one', MajorIncidentsService::get($conn, $actx, $o2)['review'] !== null);
    MajorIncidentsService::saveSettings($conn, $actx, ['review_mode' => 'required']);

    echo "\nWriting it\n";
    ok('someone who is not its owner and may not run it cannot write it', refused(fn() => MajorIncidentsService::saveReview($conn, $pctx, $id, ['root_cause' => 'x'])) === 'forbidden');
    ok('its owner can (no permission needed)', MajorIncidentsService::canReview($conn, $mgr, $id));
    $answers = [];
    foreach ($rv['answers'] as $a) $answers[$a['id']] = "$tag answer to " . $a['question'];
    $first = $rv['answers'][0]['id'];
    $answers[$first] = '';
    MajorIncidentsService::saveReview($conn, $mctx, $id, ['answers' => $answers]);
    ok('Complete is refused while a question is unanswered, naming it', refused(fn() => MajorIncidentsService::completeReview($conn, $mctx, $id)) === 'unanswered');
    $answers[$first] = "$tag what happened";
    MajorIncidentsService::saveReview($conn, $mctx, $id, ['answers' => $answers]);
    ok('...and while the root cause is not decided', refused(fn() => MajorIncidentsService::completeReview($conn, $mctx, $id)) === 'root_cause');
    MajorIncidentsService::saveReview($conn, $mctx, $id, ['root_cause_known' => true, 'root_cause' => '']);
    ok('...and when it is known but not written', refused(fn() => MajorIncidentsService::completeReview($conn, $mctx, $id)) === 'root_cause');
    ok('a due date that is not a date is refused', refused(fn() => MajorIncidentsService::saveReview($conn, $mctx, $id, ['due_date' => 'soon'])) === 'invalid_field');
    MajorIncidentsService::saveReview($conn, $mctx, $id, ['owner_analyst_id' => $next]);
    ok('handing it over tells the new owner', (int)$conn->query("SELECT COUNT(*) FROM notifications WHERE analyst_id = $next AND entity_id = $id AND event_type = 'major_incident.review'")->fetchColumn() === 1
        && (MajorIncidentsService::get($conn, $actx, $id)['review']['owner']['id'] ?? 0) === $next);

    echo "\nActions and the problem\n";
    $taskId = MajorIncidentsService::addReviewAction($conn, $actx, $id, ['title' => "$tag add a second payroll server", 'assigned_analyst_id' => $mgr, 'due_date' => '2027-02-01']);
    $made['tasks'][] = $taskId;
    $t = $conn->query("SELECT title, ticket_id, assigned_analyst_id, due_date FROM tasks WHERE id = $taskId")->fetch(PDO::FETCH_ASSOC);
    $ticketId = (int)$conn->query("SELECT ticket_id FROM major_incidents WHERE id = $id")->fetchColumn();
    ok('an action becomes a task on the major incident\'s ticket', $t && $t['title'] === "$tag add a second payroll server" && (int)$t['ticket_id'] === $ticketId
        && (int)$t['assigned_analyst_id'] === $mgr && $t['due_date'] === '2027-02-01', $t);
    $acts = MajorIncidentsService::get($conn, $actx, $id)['review']['actions'];
    ok('...and shows on the review with its status', count($acts) === 1 && $acts[0]['task_id'] === $taskId && $acts[0]['status'] !== null, $acts);
    ok('an action with no title is refused', refused(fn() => MajorIncidentsService::addReviewAction($conn, $actx, $id, ['title' => ' '])) === 'missing_field');
    $pid = MajorIncidentsService::openReviewProblem($conn, $actx, $id);
    $made['problems'][] = $pid;
    ok('"root cause not known" opens a problem', (int)$conn->query("SELECT COUNT(*) FROM problems WHERE id = $pid")->fetchColumn() === 1);
    ok('...linked to the major incident\'s ticket', (int)$conn->query("SELECT COUNT(*) FROM problem_tickets WHERE problem_id = $pid AND ticket_id = $ticketId")->fetchColumn() === 1);
    $rv = MajorIncidentsService::get($conn, $actx, $id)['review'];
    ok('...and the review says the root cause is not known, with the problem', $rv['root_cause_known'] === false && ($rv['problem']['id'] ?? 0) === $pid);
    ok('a second problem is refused', refused(fn() => MajorIncidentsService::openReviewProblem($conn, $actx, $id)) === 'already_linked');

    echo "\nOutstanding and overdue\n";
    $before = MajorIncidentsService::reviewsOutstanding($conn, $admin);
    $conn->exec("UPDATE major_incident_reviews SET due_date = CURDATE() - INTERVAL 1 DAY WHERE major_incident_id = $id");
    $after = MajorIncidentsService::reviewsOutstanding($conn, $admin);
    ok('a review past its due date counts as overdue', $after['overdue'] === $before['overdue'] + 1 && $after['open'] >= 2, [$before, $after]);
    ok('...the Watchtower card says so', MajorIncidentsService::watchtowerSummary($conn, $admin)['reviews_overdue'] === $after['overdue']);
    ok('...and the Dashboard counts the reviews outstanding', MajorIncidentsService::dashboard($conn, $admin)['reviews_open'] === $after['open']);
    $ids = array_column(MajorIncidentsService::listFor($conn, $admin, ['status' => 'review_overdue']), 'id');
    ok('the list finds it under Review overdue', in_array($id, $ids, true) && !in_array($o2, $ids, true));
    ok('...and the open one under Review outstanding', in_array($o2, array_column(MajorIncidentsService::listFor($conn, $admin, ['status' => 'review_open']), 'id'), true));
    $row = array_values(array_filter(MajorIncidentsService::listFor($conn, $admin, ['ids' => [$id]]), fn($r) => $r['id'] === $id))[0] ?? [];
    ok('...and its row says the review is overdue', ($row['review_overdue'] ?? false) === true, $row);
    $key = ['analyst_id' => $admin, 'company_scope' => null, 'permissions' => ['mcp' => ['read']], 'analyst_name' => 'ZZ'];
    $g = mcpToolGetMajorIncident($conn, ['major_incident' => MajorIncidentsService::reference($id)], $admin, $key);
    ok('the AI tool says the review is open and overdue, root cause not known', strpos($g, 'Post-incident review: open') !== false && strpos($g, 'OVERDUE') !== false && strpos($g, 'not known') !== false, $g);

    echo "\nCompleting it\n";
    MajorIncidentsService::completeReview($conn, $mctx, $id);
    $rv = MajorIncidentsService::get($conn, $actx, $id)['review'];
    ok('it is completed, by whom and when', $rv['status'] === 'completed' && $rv['completed_datetime'] !== null && $rv['can_edit'] === false);
    ok('...and cannot be changed afterwards', refused(fn() => MajorIncidentsService::saveReview($conn, $mctx, $id, ['root_cause' => 'x'])) === 'completed');
    ok('...it is no longer outstanding', MajorIncidentsService::reviewsOutstanding($conn, $admin)['overdue'] === $before['overdue']);
    $p = json_decode((string)$conn->query("SELECT trigger_payload FROM workflow_executions WHERE workflow_id = $wf AND status <> 'skipped' ORDER BY id DESC LIMIT 1")->fetchColumn(), true);
    ok('major_incident.review_completed fires', ($p['major_incident']['reference'] ?? '') === MajorIncidentsService::reference($id), $p);

    if ($url === '') {
        echo "\n  SKIP  the HTTP checks (set FREEITSM_TEST_URL)\n";
    } else {
        echo "\nOver HTTP\n";
        $forge = function (int $who, int $isAdmin) use ($sessDir, &$made) {
            $sid = 'zzmr' . $who . bin2hex(random_bytes(5));
            file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $who . ';analyst_name|s:2:"zz";is_admin|i:' . $isAdmin . ';csrf_token|s:1:"x";');
            $made['sessions'][] = "$sessDir/sess_$sid";
            return $sid;
        };
        $http = function (string $sid, string $path, ?array $post = null) use ($url) {
            $ch = curl_init("$url/$path");
            $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_HTTPHEADER => ['X-CSRF-Token: x', 'Content-Type: application/json']];
            if ($post !== null) { $o[CURLOPT_POST] = true; $o[CURLOPT_POSTFIELDS] = json_encode($post); }
            curl_setopt_array($ch, $o);
            $b = (string)curl_exec($ch);
            return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), $b, json_decode($b, true)];
        };
        $as = $forge($admin, 1);
        $ms = $forge($mgr, 0);
        $ps = $forge($plain, 0);
        [, , $j] = $http($as, "api/major-incidents/incidents.php?action=get&id=$o2");
        ok('get carries the review', ($j['major_incident']['review']['status'] ?? '') === 'open', $j);
        $aid = (int)($j['major_incident']['review']['answers'][0]['id'] ?? 0);
        [, , $j] = $http($ms, 'api/major-incidents/incidents.php', ['action' => 'save_review', 'id' => $o2, 'answers' => [$aid => "$tag over http"]]);
        ok('its owner saves an answer over HTTP', ($j['success'] ?? false) === true, $j);
        [$code, , $j] = $http($ps, 'api/major-incidents/incidents.php', ['action' => 'save_review', 'id' => $o2, 'answers' => [$aid => 'no']]);
        ok('...someone else is refused (403)', $code === 403 && !($j['success'] ?? true), [$code, $j]);
        [$code, $html] = $http($as, "major-incidents/view.php?id=$o2");
        ok('the page has the review card and the Resolve tick', $code === 200 && strpos($html, 'id="miReviewCard"') !== false && strpos($html, 'id="mcReviewRow"') !== false);
        [$code, $html] = $http($as, 'major-incidents/settings/');
        ok('Settings has the Review tab and the review settings', $code === 200 && strpos($html, 'id="msQuestions"') !== false && strpos($html, 'id="msReviewMode"') !== false);
        [, , $j] = $http($as, 'api/major-incidents/settings.php');
        ok('the settings endpoint lists the questions', in_array($q, array_column($j['questions'] ?? [], 'id'), true));
        [, , $j] = $http($as, 'api/major-incidents/incidents.php?action=dashboard');
        ok('the Dashboard numbers include the reviews outstanding', isset($j['numbers']['reviews_open']), $j['numbers'] ?? $j);
    }
} finally {
    foreach ($made['sessions'] as $f) @unlink($f);
    $in = fn(array $ids) => implode(',', array_map('intval', $ids ?: [0]));
    $mis = $in($made['mis']);
    $conn->exec("DELETE FROM notifications WHERE entity_type = 'major_incident' AND entity_id IN ($mis)");
    $conn->exec("DELETE a FROM major_incident_review_actions a JOIN major_incident_reviews r ON r.id = a.review_id WHERE r.major_incident_id IN ($mis)");
    $conn->exec("DELETE a FROM major_incident_review_answers a JOIN major_incident_reviews r ON r.id = a.review_id WHERE r.major_incident_id IN ($mis)");
    $conn->exec("DELETE FROM major_incident_reviews WHERE major_incident_id IN ($mis)");
    foreach (['major_incident_comms', 'major_incident_events', 'major_incident_role_holders', 'major_incident_criteria_met'] as $tb) $conn->exec("DELETE FROM $tb WHERE major_incident_id IN ($mis)");
    // Stage 5: the playbook may have opened a War Room channel on declare - it goes with them.
    try {
        $chs = implode(',', array_map('intval', $conn->query("SELECT warroom_channel_id FROM major_incidents WHERE id IN ($mis) AND warroom_channel_id IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN)) ?: [0]);
        foreach (['warroom_messages', 'warroom_channel_members', 'warroom_reads', 'warroom_read_marks', 'warroom_presence'] as $tb) { try { $conn->exec("DELETE FROM $tb WHERE channel_id IN ($chs)"); } catch (Throwable $e) {} }
        $conn->exec("DELETE FROM warroom_channels WHERE id IN ($chs)");
    } catch (Throwable $e) { /* before stage 3 / 5 columns */ }
    $conn->exec("DELETE FROM major_incidents WHERE id IN ($mis)");
    $conn->exec('DELETE FROM major_incident_review_questions WHERE id IN (' . $in($made['questions']) . ')');
    $tsk = $in($made['tasks'] ?? []);
    foreach (['task_history', 'task_comments', 'task_collaborators', 'task_tags'] as $tb) { try { $conn->exec("DELETE FROM $tb WHERE task_id IN ($tsk)"); } catch (Throwable $e) {} }
    $conn->exec("DELETE FROM tasks WHERE id IN ($tsk)");
    $pr = $in($made['problems'] ?? []);
    foreach (['problem_tickets', 'problem_notes', 'problem_audit', 'problem_changes'] as $tb) { try { $conn->exec("DELETE FROM $tb WHERE problem_id IN ($pr)"); } catch (Throwable $e) {} }
    $conn->exec("DELETE FROM problems WHERE id IN ($pr)");
    $wfs = $in($made['workflows']);
    $conn->exec("DELETE FROM workflow_executions WHERE workflow_id IN ($wfs)");
    $conn->exec("DELETE FROM workflows WHERE id IN ($wfs)");
    $tk = $in($made['tickets']);
    foreach (['emails', 'ticket_notes', 'ticket_audit', 'ticket_number_history', 'ticket_watchers', 'ticket_time_entries'] as $tb) {
        try { $conn->exec("DELETE FROM $tb WHERE ticket_id IN ($tk)"); } catch (Throwable $e) {}
    }
    $conn->exec("DELETE FROM tickets WHERE id IN ($tk)");
    $conn->exec("DELETE FROM users WHERE email LIKE " . $conn->quote(strtolower("$tag%")));
    $conn->exec("DELETE FROM notifications WHERE analyst_id IN (" . $in($made['analysts']) . ")");
    $conn->exec('DELETE FROM analysts WHERE id IN (' . $in($made['analysts']) . ')');
    $put = $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
    $del = $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?");
    foreach (['mi_review_mode', 'mi_review_due_days'] as $k) {
        if (array_key_exists($k, $saved)) $put->execute([$k, $saved[$k]]); else $del->execute([$k]);
    }
    $left = (int)$conn->query("SELECT COUNT(*) FROM tickets WHERE subject LIKE " . $conn->quote("$tag%"))->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM major_incidents WHERE id IN ($mis)")->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM tasks WHERE title LIKE " . $conn->quote("$tag%"))->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM problems WHERE id IN ($pr)")->fetchColumn();
    ok('nothing left behind', $left === 0, "$left rows");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
