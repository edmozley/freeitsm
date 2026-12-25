<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Major incidents, stage 5 - playbooks (wiki Major-Incidents-Design, "a playbook designer"): the
 * ITIL starter seeded; a playbook saved with its on-declare steps and its own settings; exactly
 * one default; stages with checklists (ticks kept while an item's words stay the same), in order;
 * declaring under a chosen playbook (its first stage, its steps: Service Status incident,
 * priority, channel), its settings winning over General's (interval, children, review), the
 * checklist ticks, moving on (unticked items named, never blocking), a stage's steps as workflows
 * on major_incident.stage_entered, an older major incident under the default playbook, and the
 * endpoints and pages over HTTP.
 *
 * TRAP: the workflow engine writes through its OWN connection, so this test cannot use a
 * transaction - everything is a ZZ row, deleted in `finally`; the default playbook is put back.
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<that install> php tests/major-incidents-playbooks.php
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/major_incidents.php';

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $expected !== $conn->query('SELECT DATABASE()')->fetchColumn()) {
    echo "SKIPPED: set FREEITSM_TEST_DATABASE to the throwaway database config.php uses.\n";
    exit(0);
}
if (!MajorIncidentsService::ready($conn) || !MajorIncidentsService::playbooksReady($conn)) { echo "SKIPPED: run Database Verification first.\n"; exit(0); }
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

$tag = 'ZZMP' . bin2hex(random_bytes(2));
$made = ['tickets' => [], 'analysts' => [], 'mis' => [], 'workflows' => [], 'playbooks' => [], 'status' => [], 'sessions' => []];
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$actx = new ActorContext($admin, null, 'ui', 'en', 'ZZ tester');
$defaultWas = (int)$conn->query("SELECT id FROM major_incident_playbooks WHERE is_default = 1 ORDER BY id LIMIT 1")->fetchColumn();

try {
    $mkAnalyst = function (string $user) use ($conn, &$made, $tag) {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants) VALUES (?, '!', ?, ?, 1, 0, 1, 1)")
             ->execute(["$tag$user", "$tag $user", strtolower("$tag$user@example.invalid")]);
        return $made['analysts'][] = (int)$conn->lastInsertId();
    };
    $mgr = $mkAnalyst('mgr');
    $plain = $mkAnalyst('plain');
    $pctx = new ActorContext($plain, null, 'ui', 'en', "$tag plain");
    $declare = function (string $subject, array $extra = []) use ($conn, $actx, $mgr, &$made, $tag) {
        $id = MajorIncidentsService::declare($conn, $actx, ['new_ticket' => ['subject' => "$tag $subject", 'requester_email' => strtolower("$tag-rep@example.invalid")], 'manager_analyst_id' => $mgr] + $extra);
        $made['mis'][] = $id;
        $made['tickets'][] = (int)$conn->query("SELECT ticket_id FROM major_incidents WHERE id = $id")->fetchColumn();
        $s = (int)$conn->query("SELECT status_incident_id FROM major_incidents WHERE id = $id")->fetchColumn();
        if ($s) $made['status'][] = $s;
        return $id;
    };
    $wf = function (string $trigger, array $conditions) use ($conn, &$made, $tag) {
        $conn->prepare("INSERT INTO workflows (name, trigger_event, conditions, actions, is_active) VALUES (?, ?, ?, ?, 1)")->execute([
            "$tag $trigger", $trigger, json_encode($conditions), json_encode([['type' => 'log_message', 'args' => ['message' => "$tag {{major_incident.stage.name}}"]]])]);
        return $made['workflows'][] = (int)$conn->lastInsertId();
    };
    $runs = fn(int $w) => $conn->query("SELECT trigger_payload FROM workflow_executions WHERE workflow_id = $w AND status <> 'skipped' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);

    echo "The ITIL starter\n";
    $starter = MajorIncidentsService::playbook($conn, null);
    ok('a default playbook is there, in use', $starter && $starter['is_default'] && $starter['is_active'], $starter);
    $seeded = $starter && $starter['name'] === 'Service outage';
    if ($seeded) {
        ok('...with four stages and a checklist each', array_column($starter['stages'], 'name') === ['Declared', 'Investigating', 'Fix applied', 'Monitoring']
            && min(array_map(fn($s) => count($s['items']), $starter['stages'])) >= 3);
        ok('...opening a War Room channel on declare, not a Service Status incident', $starter['on_declare_channel'] && !$starter['on_declare_status']);
    }

    echo "\nA playbook of its own\n";
    ok('a name is required', refused(fn() => MajorIncidentsService::savePlaybook($conn, $actx, ['name' => ' '])) === 'missing_field');
    ok('an interval that is not offered is refused', refused(fn() => MajorIncidentsService::savePlaybook($conn, $actx, ['name' => 'x', 'update_every_minutes' => 7])) === 'invalid_field');
    $prio = (int)$conn->query("SELECT id FROM ticket_priorities ORDER BY display_order DESC, id DESC LIMIT 1")->fetchColumn();
    $pb = $made['playbooks'][] = MajorIncidentsService::savePlaybook($conn, $actx, ['name' => "$tag Cyber incident", 'description' => 'zz',
        'on_declare_status' => 1, 'on_declare_priority_id' => $prio, 'update_every_minutes' => 15, 'children_on_resolve' => 'always', 'review_mode' => 'optional', 'review_due_days' => 3]);
    $p = MajorIncidentsService::playbook($conn, $pb);
    ok('it is saved with its steps and its own settings', $p && !$p['is_default'] && $p['on_declare_status'] && $p['on_declare_priority_id'] === $prio
        && $p['update_every_minutes'] === 15 && $p['children_on_resolve'] === 'always' && $p['review_mode'] === 'optional' && $p['review_due_days'] === 3, $p);
    $s1 = MajorIncidentsService::saveStage($conn, $actx, ['playbook_id' => $pb, 'name' => 'Contain', 'items' => "Isolate the machines\nReset the passwords\n\nIsolate the machines"]);
    $s2 = MajorIncidentsService::saveStage($conn, $actx, ['playbook_id' => $pb, 'name' => 'Eradicate', 'items' => 'Remove the malware']);
    $s3 = MajorIncidentsService::saveStage($conn, $actx, ['playbook_id' => $pb, 'name' => 'Recover', 'items' => 'Restore from backup']);
    $p = MajorIncidentsService::playbook($conn, $pb);
    ok('stages are added at the end, each with its checklist (blank lines and repeats dropped)', array_column($p['stages'], 'name') === ['Contain', 'Eradicate', 'Recover']
        && array_column($p['stages'][0]['items'], 'item') === ['Isolate the machines', 'Reset the passwords'], $p['stages']);
    MajorIncidentsService::moveStage($conn, $s3, -1);
    ok('a stage moves up', array_column(MajorIncidentsService::playbook($conn, $pb)['stages'], 'name') === ['Contain', 'Recover', 'Eradicate']);
    MajorIncidentsService::moveStage($conn, $s3, 1);
    MajorIncidentsService::savePlaybook($conn, $actx, ['id' => $pb, 'name' => "$tag Cyber incident", 'is_default' => 1] + array_intersect_key($p, array_flip(['on_declare_status', 'on_declare_priority_id', 'update_every_minutes', 'children_on_resolve', 'review_mode', 'review_due_days'])));
    ok('making it the default takes the default from the others', MajorIncidentsService::playbook($conn, null)['id'] === $pb
        && (int)$conn->query("SELECT COUNT(*) FROM major_incident_playbooks WHERE is_default = 1")->fetchColumn() === 1);
    MajorIncidentsService::savePlaybook($conn, $actx, ['id' => $pb, 'name' => "$tag Cyber incident", 'is_active' => 0] + array_intersect_key($p, array_flip(['on_declare_status', 'on_declare_priority_id', 'update_every_minutes', 'children_on_resolve', 'review_mode', 'review_due_days'])));
    ok('...and the default cannot be switched off', MajorIncidentsService::playbook($conn, $pb)['is_active'] === true);
    if ($defaultWas) $conn->exec("UPDATE major_incident_playbooks SET is_default = (id = $defaultWas)");

    echo "\nDeclaring under it\n";
    $wDeclared = $wf('major_incident.declared', [['field' => 'ticket.subject', 'op' => 'contains', 'value' => $tag]]);
    $wFirst = $wf('major_incident.stage_entered', [['field' => 'major_incident.stage.id', 'op' => 'equals', 'value' => (string)$s1]]);
    $id = $declare('ransomware on the file server', ['playbook_id' => $pb]);
    $row = $conn->query("SELECT playbook_id, stage_id, status_incident_id, warroom_channel_id, ticket_id FROM major_incidents WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
    ok('it runs under the chosen playbook, at its first stage', (int)$row['playbook_id'] === $pb && (int)$row['stage_id'] === $s1, $row);
    ok('its on-declare steps ran: a Service Status incident opened (nothing public yet), no channel', (int)$row['status_incident_id'] > 0 && !$row['warroom_channel_id']
        && (int)$conn->query("SELECT is_internal FROM status_incident_updates WHERE incident_id = " . (int)$row['status_incident_id'] . " ORDER BY id LIMIT 1")->fetchColumn() === 1, $row);
    ok('...and the ticket\'s priority was set', (int)$conn->query("SELECT priority_id FROM tickets WHERE id = " . (int)$row['ticket_id'])->fetchColumn() === $prio);
    $p0 = json_decode((string)($runs($wDeclared)[0] ?? ''), true);
    ok('major_incident.declared carries its playbook', ($p0['major_incident']['playbook']['id'] ?? 0) === $pb && ($p0['major_incident']['stage']['name'] ?? '') === 'Contain', $p0['major_incident'] ?? $p0);
    ok('entering the first stage ran its step (a workflow on that stage)', count($runs($wFirst)) === 1);
    ok('a playbook not in use is refused', (function () use ($conn, $actx, $tag, $declare, $pb, $p) {
        MajorIncidentsService::savePlaybook($conn, $actx, ['id' => $pb, 'name' => "$tag Cyber incident", 'is_active' => 0, 'on_declare_status' => 1, 'on_declare_priority_id' => $p['on_declare_priority_id'], 'update_every_minutes' => 15, 'children_on_resolve' => 'always', 'review_mode' => 'optional', 'review_due_days' => 3]);
        $r = refused(fn() => $declare('should not exist', ['playbook_id' => $pb]));
        MajorIncidentsService::savePlaybook($conn, $actx, ['id' => $pb, 'name' => "$tag Cyber incident", 'is_active' => 1, 'on_declare_status' => 1, 'on_declare_priority_id' => $p['on_declare_priority_id'], 'update_every_minutes' => 15, 'children_on_resolve' => 'always', 'review_mode' => 'optional', 'review_due_days' => 3]);
        return $r === 'invalid_field';
    })());

    echo "\nIts settings win over General's\n";
    $mi = MajorIncidentsService::get($conn, $actx, $id);
    ok('the update interval is the playbook\'s (15 minutes)', ($mi['comms']['every_minutes'] ?? 0) === 15 && $mi['comms']['default_minutes'] === 15, $mi['comms'] ?? null);
    ok('child tickets on Resolve: the playbook\'s (always)', MajorIncidentsService::effectiveFor($conn, $actx, $id)['children_on_resolve'] === 'always');
    ok('the review: the playbook\'s (optional, 3 working days)', $mi['review_mode'] === 'optional' && $mi['review_due_days'] === 3);
    $conn->exec("UPDATE major_incidents SET last_comms_datetime = UTC_TIMESTAMP() - INTERVAL 20 MINUTE, update_due_told_datetime = NULL WHERE id = $id");
    MajorIncidentsService::remindDue($conn);
    ok('the "update due" bell uses its interval (20 minutes after the last update, General says 30)',
        (int)$conn->query("SELECT COUNT(*) FROM notifications WHERE entity_type = 'major_incident' AND entity_id = $id AND event_type = 'major_incident.update_due'")->fetchColumn() === 1);
    $lr = array_values(array_filter(MajorIncidentsService::listFor($conn, $admin, ['ids' => [$id]]), fn($r) => $r['id'] === $id))[0] ?? [];
    ok('the list names its playbook and its interval', ($lr['playbook'] ?? '') === "$tag Cyber incident" && $lr['update_overdue'] === true, $lr);

    echo "\nThe checklist and moving on\n";
    $st = $mi['stage'];
    ok('the Playbook card has the stages, the current one and its checklist', $st['playbook']['id'] === $pb && array_column($st['stages'], 'name') === ['Contain', 'Eradicate', 'Recover']
        && $st['current']['name'] === 'Contain' && count($st['current']['items']) === 2 && $st['next'] === 'Eradicate', $st);
    $item = $st['current']['items'][0]['id'];
    ok('someone with no role cannot tick it', refused(fn() => MajorIncidentsService::checkItem($conn, $pctx, $id, $item, true)) === 'forbidden');
    MajorIncidentsService::checkItem($conn, $actx, $id, $item, true);
    $cur = MajorIncidentsService::get($conn, $actx, $id)['stage']['current'];
    ok('a tick is kept, with who and when', $cur['items'][0]['done'] === true && $cur['items'][0]['done_by'] !== null && $cur['items'][1]['done'] === false);
    MajorIncidentsService::saveStage($conn, $actx, ['id' => $s1, 'name' => 'Contain', 'items' => "Isolate the machines\nReset the passwords\nTell the data protection officer"]);
    $cur = MajorIncidentsService::get($conn, $actx, $id)['stage']['current'];
    ok('editing the checklist keeps a tick while the item\'s words stay the same', count($cur['items']) === 3 && $cur['items'][0]['done'] === true, $cur['items']);
    MajorIncidentsService::checkItem($conn, $actx, $id, $item, false);
    ok('...and an item can be unticked', MajorIncidentsService::get($conn, $actx, $id)['stage']['current']['items'][0]['done'] === false);
    MajorIncidentsService::checkItem($conn, $actx, $id, $item, true);
    ok('a stage of another playbook is refused', refused(fn() => MajorIncidentsService::moveToStage($conn, $actx, $id, (int)($starter['stages'][0]['id'] ?? 0))) === 'invalid_field');
    $wNext = $wf('major_incident.stage_entered', [['field' => 'major_incident.stage.id', 'op' => 'equals', 'value' => (string)$s2]]);
    $r = MajorIncidentsService::moveToStage($conn, $actx, $id, $s2);
    ok('moving on names what was left unticked - and is not stopped by it', $r['left_unticked'] === ['Reset the passwords', 'Tell the data protection officer'], $r);
    $now = MajorIncidentsService::get($conn, $actx, $id);
    ok('...it is at the next stage, on the timeline', $now['stage']['current']['name'] === 'Eradicate' && in_array('stage', array_column($now['timeline'], 'event'), true));
    $pn = json_decode((string)($runs($wNext)[0] ?? ''), true);
    ok('...and that stage\'s step ran, with the stage in its payload', ($pn['major_incident']['stage']['id'] ?? 0) === $s2 && ($pn['major_incident']['stage']['name'] ?? '') === 'Eradicate', $pn['major_incident'] ?? $pn);

    echo "\nSteps are workflows\n";
    $step = $made['workflows'][] = MajorIncidentsService::addStageStep($conn, $actx, $s3);
    $w = $conn->query("SELECT trigger_event, conditions, actions, is_active FROM workflows WHERE id = $step")->fetch(PDO::FETCH_ASSOC);
    ok('Step makes an active workflow on "enters a stage", for that stage, with no actions yet', $w['trigger_event'] === 'major_incident.stage_entered' && (int)$w['is_active'] === 1
        && json_decode($w['conditions'], true)[0]['value'] === (string)$s3 && $w['actions'] === '[]', $w);
    $steps = MajorIncidentsService::stageSteps($conn);
    ok('...and the playbook lists it under the stage', in_array($step, array_column($steps[$s3] ?? [], 'id'), true) && ($steps[$s3][0]['actions'] ?? -1) === 0);
    ok('someone without Workflows cannot add one', refused(function () use ($conn, $tag, $s3) {
        $conn->exec("UPDATE analysts SET can_access_all_modules = 0 WHERE username = '{$tag}plain'");
        try { return MajorIncidentsService::addStageStep($conn, new ActorContext((int)$conn->query("SELECT id FROM analysts WHERE username = '{$tag}plain'")->fetchColumn(), null, 'ui', 'en', 'p'), $s3); }
        finally { $conn->exec("UPDATE analysts SET can_access_all_modules = 1 WHERE username = '{$tag}plain'"); }
    }) === 'forbidden');

    echo "\nOlder major incidents\n";
    $old = $declare('from before playbooks');
    $conn->exec("UPDATE major_incidents SET playbook_id = NULL, stage_id = NULL WHERE id = $old");
    $o = MajorIncidentsService::get($conn, $actx, $old)['stage'];
    ok('one with no playbook runs under the default, at its first stage', $o && $o['playbook']['id'] === MajorIncidentsService::playbook($conn, null)['id']
        && $o['index'] === 0, $o);

    if ($url === '') {
        echo "\n  SKIP  the HTTP checks (set FREEITSM_TEST_URL)\n";
    } else {
        echo "\nOver HTTP\n";
        $forge = function (int $who, int $isAdmin) use ($sessDir, &$made) {
            $sid = 'zzmp' . $who . bin2hex(random_bytes(5));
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
        $ps = $forge($plain, 0);
        [, , $j] = $http($as, 'api/major-incidents/settings.php');
        ok('the settings endpoint lists the playbooks and their steps', in_array($pb, array_column($j['playbooks'] ?? [], 'id'), true) && isset($j['stage_steps'][(string)$s3]), array_keys($j ?? []));
        [$code, , $j] = $http($ps, 'api/major-incidents/settings.php', ['action' => 'save_playbook', 'item' => ['name' => "$tag nope"]]);
        ok('...saving a playbook needs the Playbooks permission (403)', $code === 403 && !($j['success'] ?? true), [$code, $j]);
        [, , $j] = $http($as, 'api/major-incidents/incidents.php?action=declare_form');
        ok('the declare form offers the playbooks in use', in_array($pb, array_column($j['playbooks'] ?? [], 'id'), true));
        [, , $j] = $http($as, 'api/major-incidents/incidents.php', ['action' => 'check_item', 'id' => $id, 'item_id' => (int)$now['stage']['current']['items'][0]['id'], 'done' => true]);
        ok('a tick over HTTP', ($j['success'] ?? false) === true, $j);
        [$code, , $j] = $http($ps, 'api/major-incidents/incidents.php', ['action' => 'move_stage', 'id' => $id, 'stage_id' => $s3]);
        ok('...moving on is refused to someone with no role (403)', $code === 403, [$code, $j]);
        [$code, $html] = $http($as, "major-incidents/view.php?id=$id");
        ok('the page has the Playbook card', $code === 200 && strpos($html, 'id="miStageCard"') !== false && strpos($html, 'id="miNextStage"') !== false);
        [$code, $html] = $http($as, 'major-incidents/view.php?new=1');
        ok('the declare page has the playbook choice', $code === 200 && strpos($html, 'id="miPlaybook"') !== false);
        [$code, $html] = $http($as, 'major-incidents/settings/');
        ok('Settings has the Playbooks tab', $code === 200 && strpos($html, 'id="msPlaybooks"') !== false && strpos($html, 'id="msStageModal"') !== false);
    }
} finally {
    foreach ($made['sessions'] as $f) @unlink($f);
    $in = fn(array $ids) => implode(',', array_map('intval', $ids ?: [0]));
    $mis = $in($made['mis']);
    $conn->exec("DELETE FROM notifications WHERE entity_type = 'major_incident' AND entity_id IN ($mis)");
    try {
        $chs = implode(',', array_map('intval', $conn->query("SELECT warroom_channel_id FROM major_incidents WHERE id IN ($mis) AND warroom_channel_id IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN)) ?: [0]);
        foreach (['warroom_messages', 'warroom_channel_members', 'warroom_reads', 'warroom_read_marks', 'warroom_presence'] as $tb) { try { $conn->exec("DELETE FROM $tb WHERE channel_id IN ($chs)"); } catch (Throwable $e) {} }
        $conn->exec("DELETE FROM warroom_channels WHERE id IN ($chs)");
    } catch (Throwable $e) {}
    $conn->exec("DELETE FROM major_incident_reviews WHERE major_incident_id IN ($mis)");
    foreach (['major_incident_stage_checks', 'major_incident_comms', 'major_incident_events', 'major_incident_role_holders', 'major_incident_criteria_met'] as $tb) $conn->exec("DELETE FROM $tb WHERE major_incident_id IN ($mis)");
    $conn->exec("DELETE FROM major_incidents WHERE id IN ($mis)");
    $st = $in($made['status']);
    $conn->exec("DELETE FROM status_incident_update_services WHERE update_id IN (SELECT id FROM status_incident_updates WHERE incident_id IN ($st))");
    $conn->exec("DELETE FROM status_incident_updates WHERE incident_id IN ($st)");
    $conn->exec("DELETE FROM status_incident_services WHERE incident_id IN ($st)");
    $conn->exec("DELETE FROM status_incidents WHERE id IN ($st)");
    $conn->exec('DELETE FROM major_incident_playbooks WHERE id IN (' . $in($made['playbooks']) . ')');   // stages, items cascade
    if ($defaultWas) $conn->exec("UPDATE major_incident_playbooks SET is_default = (id = $defaultWas)");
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
    $left = (int)$conn->query("SELECT COUNT(*) FROM tickets WHERE subject LIKE " . $conn->quote("$tag%"))->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM major_incidents WHERE id IN ($mis)")->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM major_incident_playbooks WHERE name LIKE " . $conn->quote("$tag%"))->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM workflows WHERE name LIKE " . $conn->quote("$tag%"))->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM status_incidents WHERE id IN ($st)")->fetchColumn();
    ok('nothing left behind', $left === 0, "$left rows");
    ok('the default playbook is as it was', !$defaultWas || (int)$conn->query("SELECT id FROM major_incident_playbooks WHERE is_default = 1")->fetchColumn() === $defaultWas);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
