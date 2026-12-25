<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Major incidents, stage 3 - communication (wiki Major-Incidents-Design section 4): the update
 * interval (Settings -> General and per major incident), the due time and the "update due" bell
 * (once per due time, to the manager and the roles reminded), one update sent to several audiences
 * with their own wording (one failing never stops the others, and is named), the Service Status
 * link both ways (open, the public updates, the link back, resolving it with the major incident),
 * the War Room channel (open, an update posted in it, unlink keeps it), the stakeholder list, who
 * may send, and the endpoints, the page and the cron job over HTTP / the command line.
 *
 * TRAP: the workflow engine writes through its OWN connection, so this test cannot use a
 * transaction - everything is a ZZ row, deleted in `finally`; the General settings are put back.
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<that install> php tests/major-incidents-comms.php
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/major_incidents.php';
require_once __DIR__ . '/../includes/services/service_status.php';

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $expected !== $conn->query('SELECT DATABASE()')->fetchColumn()) {
    echo "SKIPPED: set FREEITSM_TEST_DATABASE to the throwaway database config.php uses.\n";
    exit(0);
}
if (!MajorIncidentsService::ready($conn) || !MajorIncidentsService::commsReady($conn)) { echo "SKIPPED: run Database Verification first.\n"; exit(0); }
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

$tag = 'ZZMC' . bin2hex(random_bytes(2));
$made = ['tickets' => [], 'analysts' => [], 'mis' => [], 'roles' => [], 'workflows' => [], 'status' => [], 'channels' => [], 'sessions' => []];
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$actx = new ActorContext($admin, null, 'ui', 'en', 'ZZ tester');
$saved = $conn->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ('mi_update_every_minutes', 'mi_stakeholder_emails')")->fetchAll(PDO::FETCH_KEY_PAIR);
$commsRole = (int)$conn->query("SELECT id FROM major_incident_roles WHERE name = 'Communications lead' ORDER BY id LIMIT 1")->fetchColumn();
$commsRoleWas = $commsRole ? (int)$conn->query("SELECT gets_update_reminders FROM major_incident_roles WHERE id = $commsRole")->fetchColumn() : 0;

try {
    $mkAnalyst = function (string $user) use ($conn, &$made, $tag) {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants) VALUES (?, '!', ?, ?, 1, 0, 1, 1)")
             ->execute(["$tag$user", "$tag $user", strtolower("$tag$user@example.invalid")]);
        return $made['analysts'][] = (int)$conn->lastInsertId();
    };
    $mgr = $mkAnalyst('mgr');
    $lead = $mkAnalyst('lead');     // will hold the Communications lead role
    $plain = $mkAnalyst('plain');   // no role
    $lctx = new ActorContext($lead, null, 'ui', 'en', "$tag lead");
    $pctx = new ActorContext($plain, null, 'ui', 'en', "$tag plain");
    if (!$commsRole) {
        $commsRole = $made['roles'][] = MajorIncidentsService::saveRole($conn, $actx, ['name' => "$tag Communications lead", 'gets_update_reminders' => 1]);
    }
    $conn->prepare("INSERT INTO workflows (name, trigger_event, conditions, actions, is_active) VALUES (?, 'major_incident.update_sent', ?, ?, 1)")->execute([
        "$tag sent", json_encode([['field' => 'ticket.subject', 'op' => 'contains', 'value' => $tag]]),
        json_encode([['type' => 'log_message', 'args' => ['message' => "$tag {{major_incident.update.message}}"]]]),
    ]);
    $made['workflows'][] = $wf = (int)$conn->lastInsertId();

    echo "Settings -> General\n";
    $s = MajorIncidentsService::settings($conn);
    ok('an update interval is offered (30 minutes unless changed)', in_array($s['update_every_minutes'], MajorIncidentsService::CADENCE_CHOICES, true));
    ok('an interval that is not offered is refused', refused(fn() => MajorIncidentsService::saveSettings($conn, $actx, ['update_every_minutes' => 7])) === 'invalid_field');
    ok('a stakeholder that is not an address is refused, by name', refused(fn() => MajorIncidentsService::saveSettings($conn, $actx, ['stakeholder_emails' => "ok@example.invalid, nope"])) === 'invalid_field');
    $s = MajorIncidentsService::saveSettings($conn, $actx, ['update_every_minutes' => 30, 'stakeholder_emails' => "Board@Example.invalid; ops@example.invalid\nboard@example.invalid"]);
    ok('the default stakeholders are kept, lower-cased, each once', $s['stakeholder_emails'] === "board@example.invalid\nops@example.invalid", $s['stakeholder_emails']);

    echo "\nA new major incident\n";
    $id = MajorIncidentsService::declare($conn, $actx, [
        'new_ticket' => ['subject' => "$tag VPN is down", 'requester_email' => strtolower("$tag-rep@example.invalid")],
        'manager_analyst_id' => $mgr, 'summary' => 'No remote access',
    ]);
    $made['mis'][] = $id;
    MajorIncidentsService::setRole($conn, $actx, $id, $commsRole, $lead);
    // Stage 5: the starter playbook opens a War Room channel on declare - unlinked here (and removed
    // in finally) so this test starts with none, as it was written.
    $auto = (int)$conn->query("SELECT warroom_channel_id FROM major_incidents WHERE id = $id")->fetchColumn();
    if ($auto) { $made['channels'][] = $auto; MajorIncidentsService::unlinkChannel($conn, $actx, $id); }
    $mi = MajorIncidentsService::get($conn, $actx, $id);
    $made['tickets'][] = $ticketId = (int)$mi['ticket']['id'];
    $c = $mi['comms'];
    ok('it has a Communication card', is_array($c), $mi);
    ok('...starting with the default stakeholders', $c['stakeholders'] === ['board@example.invalid', 'ops@example.invalid'], $c['stakeholders']);
    ok('...updates every 30 minutes, the next due 30 minutes after it was declared', $c['every_minutes'] === 30
        && strtotime($c['next_due'] . ' UTC') - strtotime($mi['declared_datetime'] . ' UTC') === 1800, [$c['next_due'], $mi['declared_datetime']]);
    ok('...not overdue yet, nothing sent yet', $c['overdue'] === false && $c['last_sent'] === null);
    $row = array_values(array_filter(MajorIncidentsService::listFor($conn, $admin, ['ids' => [$id]]), fn($r) => $r['id'] === $id))[0] ?? [];
    ok('the list says when its next update is due', ($row['next_update_due'] ?? null) === $c['next_due'] && array_key_exists('update_overdue', $row), $row);

    echo "\nThe update interval on one\n";
    ok('an interval that is not offered is refused', refused(fn() => MajorIncidentsService::setCadence($conn, $actx, $id, 7)) === 'invalid_field');
    ok('someone who may not run it cannot change it', refused(fn() => MajorIncidentsService::setCadence($conn, $pctx, $id, 15)) === 'forbidden');
    MajorIncidentsService::setCadence($conn, $actx, $id, 15);
    $c = MajorIncidentsService::get($conn, $actx, $id)['comms'];
    ok('its own interval is used', $c['every_own'] === 15 && $c['every_minutes'] === 15);
    MajorIncidentsService::setCadence($conn, $actx, $id, null);
    ok('...and back to the default', MajorIncidentsService::get($conn, $actx, $id)['comms']['every_own'] === null);

    echo "\nWho may send\n";
    ok('the communications lead may send (a role on it)', MajorIncidentsService::canSend($conn, $lead, $id));
    ok('someone with no role and no permission may not', !MajorIncidentsService::canSend($conn, $plain, $id)
        && refused(fn() => MajorIncidentsService::sendUpdate($conn, $pctx, $id, ['message' => 'x'])) === 'forbidden');
    ok('an empty update is refused', refused(fn() => MajorIncidentsService::sendUpdate($conn, $lctx, $id, ['message' => '  '])) === 'missing_field');

    echo "\nService Status\n";
    $svc = (int)$conn->query("SELECT id FROM status_services WHERE is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
    $lvl = (int)$conn->query("SELECT id FROM service_impact_levels WHERE is_active = 1 ORDER BY severity_order LIMIT 1")->fetchColumn();
    if (!$svc) {
        $conn->prepare("INSERT INTO status_services (name, is_active, display_order) VALUES (?, 1, 999)")->execute(["$tag service"]);
        $svc = (int)$conn->lastInsertId();
        $made['service'] = $svc;
    }
    $sid = MajorIncidentsService::openStatusIncident($conn, $actx, $id, ['services' => [['service_id' => $svc, 'impact_level_id' => $lvl]], 'message' => "$tag we are aware"]);
    $made['status'][] = $sid;
    $si = $conn->query("SELECT title FROM status_incidents WHERE id = $sid")->fetchColumn();
    ok('a Service Status incident is opened, titled as the ticket', $si === "$tag VPN is down", $si);
    $pub = $conn->query("SELECT comment, is_internal FROM status_incident_updates WHERE incident_id = $sid ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    ok('...its first message is PUBLIC', count($pub) === 1 && $pub[0]['comment'] === "$tag we are aware" && (int)$pub[0]['is_internal'] === 0, $pub);
    ok('...with the service affected', (int)$conn->query("SELECT COUNT(*) FROM status_incident_services WHERE incident_id = $sid AND service_id = $svc")->fetchColumn() === 1);
    $mi = MajorIncidentsService::get($conn, $actx, $id);
    ok('...linked to the major incident', ($mi['comms']['status_incident']['id'] ?? 0) === $sid);
    ok('...and counts as an update (the clock starts again)', $mi['comms']['last_sent'] !== null);
    ok('a second one is refused while one is linked', refused(fn() => MajorIncidentsService::openStatusIncident($conn, $actx, $id, [])) === 'already_linked');
    $back = MajorIncidentsService::forStatusIncidents($conn, $admin, [$sid]);
    ok('the Service Status page can link back to it', ($back[$sid]['id'] ?? 0) === $id && ($back[$sid]['reference'] ?? '') === $mi['reference'], $back);

    echo "\nOne update, several audiences\n";
    $r = MajorIncidentsService::sendUpdate($conn, $lctx, $id, [
        'message' => "$tag the supplier is on it",
        'audiences' => ['status', 'channel', 'nonsense'],
        'wording' => ['status' => "$tag public wording"],
    ]);
    ok('the status page got the update, in its own wording', ($r['results']['status']['ok'] ?? false) === true
        && $conn->query("SELECT comment FROM status_incident_updates WHERE incident_id = $sid ORDER BY id DESC LIMIT 1")->fetchColumn() === "$tag public wording", $r);
    ok('...as a public update', (int)$conn->query("SELECT is_internal FROM status_incident_updates WHERE incident_id = $sid ORDER BY id DESC LIMIT 1")->fetchColumn() === 0);
    ok('a War Room channel not linked fails on its own - the status page still went', isset($r['results']['channel']['error']) && isset($r['results']['status']['ok']), $r);
    ok('an audience that does not exist is ignored', !isset($r['results']['nonsense']));
    $row = $conn->query("SELECT message, audiences, wording, results, sent_by FROM major_incident_comms WHERE id = " . (int)$r['id'])->fetch(PDO::FETCH_ASSOC);
    ok('the update is kept: what, to whom, the own wording, how it went, who', $row['message'] === "$tag the supplier is on it" && $row['audiences'] === 'status,channel'
        && (json_decode($row['wording'], true)['status'] ?? '') === "$tag public wording" && isset(json_decode($row['results'], true)['channel']['error']) && (int)$row['sent_by'] === $lead, $row);
    $ev = array_column(MajorIncidentsService::get($conn, $actx, $id)['timeline'], 'event');
    ok('the timeline has the update and names the failure', in_array('comms', $ev, true) && in_array('update_failed', $ev, true), $ev);
    $p = json_decode((string)$conn->query("SELECT trigger_payload FROM workflow_executions WHERE workflow_id = $wf AND status <> 'skipped' ORDER BY id DESC LIMIT 1")->fetchColumn(), true);
    ok('major_incident.update_sent fires with the update (for Teams, Slack, a webhook)', ($p['major_incident']['update']['message'] ?? '') === "$tag the supplier is on it"
        && ($p['ticket']['id'] ?? 0) == $ticketId, $p);
    $r = MajorIncidentsService::sendUpdate($conn, $actx, $id, ['message' => "$tag to the people", 'audiences' => ['people']]);
    ok('People affected with no open children sends nothing and says so', ($r['results']['people']['sent'] ?? -1) === 0, $r);

    echo "\nThe War Room\n";
    $ch = MajorIncidentsService::openChannel($conn, $actx, $id);
    $made['channels'][] = $ch;
    $name = (string)$conn->query("SELECT name FROM warroom_channels WHERE id = $ch")->fetchColumn();
    ok('a public channel is opened, named after it', strpos($name, $mi['reference']) === 0 && (int)$conn->query("SELECT is_private FROM warroom_channels WHERE id = $ch")->fetchColumn() === 0, $name);
    ok('...and linked', (MajorIncidentsService::get($conn, $actx, $id)['comms']['channel']['id'] ?? 0) === $ch);
    $r = MajorIncidentsService::sendUpdate($conn, $actx, $id, ['message' => "$tag in the room", 'audiences' => ['channel']]);
    $msg = (string)$conn->query("SELECT body FROM warroom_messages WHERE channel_id = $ch ORDER BY id DESC LIMIT 1")->fetchColumn();
    ok('an update to the channel is posted there with the reference', ($r['results']['channel']['ok'] ?? false) && $msg === $mi['reference'] . ": $tag in the room", [$r, $msg]);
    ok('linking a channel that does not exist is refused', refused(fn() => MajorIncidentsService::linkChannel($conn, $actx, $id, 999999999)) === 'not_found');
    MajorIncidentsService::unlinkChannel($conn, $actx, $id);
    ok('unlinking keeps the channel and its messages', MajorIncidentsService::get($conn, $actx, $id)['comms']['channel'] === null
        && (int)$conn->query("SELECT COUNT(*) FROM warroom_messages WHERE channel_id = $ch")->fetchColumn() >= 1);
    MajorIncidentsService::linkChannel($conn, $actx, $id, $ch);
    ok('...and it can be linked again', (MajorIncidentsService::get($conn, $actx, $id)['comms']['channel']['id'] ?? 0) === $ch);

    echo "\nStakeholders\n";
    ok('someone who may not run it cannot change them', refused(fn() => MajorIncidentsService::setStakeholders($conn, $pctx, $id, 'a@example.invalid')) === 'forbidden');
    $list = MajorIncidentsService::setStakeholders($conn, $actx, $id, "cio@example.invalid");
    ok('they are changed on this one only', $list === ['cio@example.invalid'] && MajorIncidentsService::settings($conn)['stakeholder_emails'] === "board@example.invalid\nops@example.invalid");
    $r = MajorIncidentsService::sendUpdate($conn, $actx, $id, ['message' => "$tag to stakeholders", 'audiences' => ['stakeholders']]);
    $sr = $r['results']['stakeholders'] ?? [];
    ok('stakeholders are emailed - or the reason it could not be is given', (($sr['sent'] ?? 0) + ($sr['failed'] ?? 0)) === 1 || isset($sr['error']), $sr);

    echo "\nThe \"update due\" bell\n";
    $count = fn(int $who) => (int)$conn->query("SELECT COUNT(*) FROM notifications WHERE analyst_id = $who AND entity_type = 'major_incident' AND entity_id = $id AND event_type = 'major_incident.update_due'")->fetchColumn();
    $conn->exec("UPDATE major_incidents SET last_comms_datetime = UTC_TIMESTAMP() - INTERVAL 40 MINUTE, update_due_told_datetime = NULL WHERE id = $id");
    ok('40 minutes after the last update it is overdue', MajorIncidentsService::get($conn, $actx, $id)['comms']['overdue'] === true);
    MajorIncidentsService::remindDue($conn);
    ok('the manager is told', $count($mgr) === 1);
    ok('the communications lead (a reminded role) is told', $count($lead) === 1);
    ok('nobody else is', $count($plain) === 0);
    ok('the reminder is on the timeline', in_array('update_due', array_column(MajorIncidentsService::get($conn, $actx, $id)['timeline'], 'event'), true));
    $conn->exec("UPDATE notifications SET read_datetime = UTC_TIMESTAMP() WHERE entity_type = 'major_incident' AND entity_id = $id");
    MajorIncidentsService::remindDue($conn);
    ok('...once per due time, not on every run', $count($mgr) === 1 && $count($lead) === 1);
    MajorIncidentsService::setCadence($conn, $actx, $id, 0);
    $conn->exec("UPDATE major_incidents SET update_due_told_datetime = NULL WHERE id = $id");
    MajorIncidentsService::remindDue($conn);
    ok('no set interval: no bell', $count($mgr) === 1 && MajorIncidentsService::get($conn, $actx, $id)['comms']['next_due'] === null);
    MajorIncidentsService::setCadence($conn, $actx, $id, null);
    MajorIncidentsService::sendUpdate($conn, $actx, $id, ['message' => "$tag again", 'audiences' => []]);
    ok('sending an update starts the clock again', MajorIncidentsService::get($conn, $actx, $id)['comms']['overdue'] === false
        && $conn->query("SELECT update_due_told_datetime FROM major_incidents WHERE id = $id")->fetchColumn() === null);

    echo "\nRoles reminded\n";
    $roles = MajorIncidentsService::roles($conn);
    $mrole = array_values(array_filter($roles, fn($r) => $r['is_manager']))[0];
    ok('the manager role is always reminded', $mrole['gets_update_reminders'] === true);
    $rid = $made['roles'][] = MajorIncidentsService::saveRole($conn, $actx, ['name' => "$tag Service owner", 'gets_update_reminders' => 1]);
    $r = array_values(array_filter(MajorIncidentsService::roles($conn), fn($x) => $x['id'] === $rid))[0];
    ok('a role can be marked reminded', $r['gets_update_reminders'] === true);
    MajorIncidentsService::saveRole($conn, $actx, ['id' => $rid, 'name' => "$tag Service owner"]);
    $r = array_values(array_filter(MajorIncidentsService::roles($conn), fn($x) => $x['id'] === $rid))[0];
    ok('...and an older caller that does not send it leaves it alone', $r['gets_update_reminders'] === true);

    if ($url === '') {
        echo "\n  SKIP  the HTTP checks (set FREEITSM_TEST_URL)\n";
    } else {
        echo "\nOver HTTP\n";
        $forge = function (int $who, int $isAdmin) use ($sessDir, &$made) {
            $sid = 'zzmc' . $who . bin2hex(random_bytes(5));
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
        $ls = $forge($lead, 0);
        $ps = $forge($plain, 0);
        [, , $j] = $http($as, "api/major-incidents/incidents.php?action=get&id=$id");
        ok('get carries the Communication card', isset($j['major_incident']['comms']['every_minutes']) && ($j['major_incident']['comms']['status_incident']['id'] ?? 0) === $sid, $j);
        [, , $j] = $http($ls, 'api/major-incidents/incidents.php', ['action' => 'send_update', 'id' => $id, 'message' => "$tag over http", 'audiences' => ['status']]);
        ok('the communications lead sends an update over HTTP', ($j['success'] ?? false) && ($j['results']['status']['ok'] ?? false), $j);
        [$code, , $j] = $http($ps, 'api/major-incidents/incidents.php', ['action' => 'send_update', 'id' => $id, 'message' => 'no']);
        ok('...someone with no role is refused (403)', $code === 403 && !($j['success'] ?? true), [$code, $j]);
        [, , $j] = $http($as, 'api/major-incidents/incidents.php?action=status_choices');
        ok('the Service Status dialog gets services, levels and open incidents', ($j['success'] ?? false) && count($j['services']) >= 1 && in_array($sid, array_column($j['open'], 'id'), true), $j);
        [, , $j] = $http($as, 'api/major-incidents/incidents.php?action=channel_choices');
        ok('the War Room dialog gets the channels', ($j['success'] ?? false) && in_array($ch, array_column($j['channels'], 'id'), true));
        [, , $j] = $http($as, 'api/service-status/get_dashboard.php');
        $inc = array_values(array_filter($j['incidents'] ?? [], fn($i) => (int)$i['id'] === $sid))[0] ?? [];
        ok('the Service Status board shows the major incident beside it', ($inc['major_incident']['id'] ?? 0) === $id, $inc);
        [$code, $html] = $http($as, "major-incidents/view.php?id=$id");
        ok('the page has the Communication card, the banner and the Update dialog', $code === 200 && strpos($html, 'id="miCommsCard"') !== false
            && strpos($html, 'id="miDueBanner"') !== false && strpos($html, 'id="miSendModal"') !== false);
        [$code, $html] = $http($as, 'major-incidents/settings/');
        ok('Settings -> General has the interval and the stakeholders', $code === 200 && strpos($html, 'id="msUpdateEvery"') !== false && strpos($html, 'id="msStakeholders"') !== false);
    }

    echo "\nThe cron job\n";
    $out = []; $rc = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../cron/major_incident_updates.php') . ' 2>&1', $out, $rc);
    ok('cron/major_incident_updates.php runs', $rc === 0 && strpos(implode("\n", $out), 'Major incident updates') !== false, $out);
    require_once __DIR__ . '/../includes/job_registry.php';
    ok('...and the scheduler knows it', isset(jobRegistry()['major_incident_updates']));

    echo "\nResolving\n";
    MajorIncidentsService::close($conn, $actx, $id, 'resolved', "$tag the supplier fixed it", null, true);
    $st = $conn->query("SELECT sst.is_resolved, i.comment FROM status_incidents i JOIN service_incident_statuses sst ON sst.id = i.status_id WHERE i.id = $sid")->fetch(PDO::FETCH_ASSOC);
    ok('resolving it resolves the Service Status incident too', (int)($st['is_resolved'] ?? 0) === 1, $st);
    ok('...with what fixed it as the public message', $conn->query("SELECT comment FROM status_incident_updates WHERE incident_id = $sid ORDER BY id DESC LIMIT 1")->fetchColumn() === "$tag the supplier fixed it");
    ok('...and says so on the timeline', in_array('status_resolved', array_column(MajorIncidentsService::get($conn, $actx, $id)['timeline'], 'event'), true));
    ok('no updates once it has ended', refused(fn() => MajorIncidentsService::sendUpdate($conn, $actx, $id, ['message' => 'late'])) === 'not_active');
    ok('...and nothing is due', MajorIncidentsService::get($conn, $actx, $id)['comms']['next_due'] === null);
} finally {
    foreach ($made['sessions'] as $f) @unlink($f);
    $in = fn(array $ids) => implode(',', array_map('intval', $ids ?: [0]));
    $mis = $in($made['mis']);
    $conn->exec("DELETE FROM notifications WHERE entity_type = 'major_incident' AND entity_id IN ($mis)");
    foreach (['major_incident_comms', 'major_incident_events', 'major_incident_role_holders', 'major_incident_criteria_met'] as $tb) $conn->exec("DELETE FROM $tb WHERE major_incident_id IN ($mis)");
    // Stage 5: the playbook may have opened a War Room channel on declare - it goes with them.
    try {
        $chs = implode(',', array_map('intval', $conn->query("SELECT warroom_channel_id FROM major_incidents WHERE id IN ($mis) AND warroom_channel_id IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN)) ?: [0]);
        foreach (['warroom_messages', 'warroom_channel_members', 'warroom_reads', 'warroom_read_marks', 'warroom_presence'] as $tb) { try { $conn->exec("DELETE FROM $tb WHERE channel_id IN ($chs)"); } catch (Throwable $e) {} }
        $conn->exec("DELETE FROM warroom_channels WHERE id IN ($chs)");
    } catch (Throwable $e) { /* before stage 3 / 5 columns */ }
    $conn->exec("DELETE FROM major_incidents WHERE id IN ($mis)");
    $conn->exec('DELETE FROM major_incident_roles WHERE id IN (' . $in($made['roles']) . ')');
    if ($commsRole && !in_array($commsRole, $made['roles'], true)) $conn->exec("UPDATE major_incident_roles SET gets_update_reminders = $commsRoleWas WHERE id = $commsRole");
    $st = $in($made['status']);
    $conn->exec("DELETE FROM status_incident_update_services WHERE update_id IN (SELECT id FROM status_incident_updates WHERE incident_id IN ($st))");
    $conn->exec("DELETE FROM status_incident_updates WHERE incident_id IN ($st)");
    $conn->exec("DELETE FROM status_incident_services WHERE incident_id IN ($st)");
    $conn->exec("DELETE FROM status_incidents WHERE id IN ($st)");
    if (!empty($made['service'])) $conn->exec('DELETE FROM status_services WHERE id = ' . (int)$made['service']);
    $chs = $in($made['channels']);
    foreach (['warroom_mentions', 'warroom_reactions', 'warroom_pins', 'warroom_saved'] as $tb) {
        try { $conn->exec("DELETE FROM $tb WHERE message_id IN (SELECT id FROM warroom_messages WHERE channel_id IN ($chs))"); } catch (Throwable $e) {}
    }
    foreach (['warroom_messages', 'warroom_channel_members', 'warroom_reads', 'warroom_read_marks', 'warroom_presence'] as $tb) {
        try { $conn->exec("DELETE FROM $tb WHERE channel_id IN ($chs)"); } catch (Throwable $e) {}
    }
    $conn->exec("DELETE FROM warroom_channels WHERE id IN ($chs)");
    $wfs = $in($made['workflows']);
    $conn->exec("DELETE FROM workflow_executions WHERE workflow_id IN ($wfs)");
    $conn->exec("DELETE FROM workflows WHERE id IN ($wfs)");
    $tk = $in($made['tickets']);
    foreach (['emails', 'ticket_notes', 'ticket_audit', 'ticket_number_history', 'ticket_watchers', 'ticket_time_entries', 'email_send_log'] as $tb) {
        try { $conn->exec("DELETE FROM $tb WHERE ticket_id IN ($tk)"); } catch (Throwable $e) {}
    }
    $conn->exec("DELETE FROM tickets WHERE id IN ($tk)");
    $conn->exec("DELETE FROM users WHERE email LIKE " . $conn->quote(strtolower("$tag%")));
    $conn->exec('DELETE FROM analysts WHERE id IN (' . $in($made['analysts']) . ')');
    $put = $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
    $del = $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?");
    foreach (['mi_update_every_minutes', 'mi_stakeholder_emails'] as $k) {
        if (array_key_exists($k, $saved)) $put->execute([$k, $saved[$k]]); else $del->execute([$k]);
    }
    $left = (int)$conn->query("SELECT COUNT(*) FROM tickets WHERE subject LIKE " . $conn->quote("$tag%"))->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM major_incidents WHERE id IN ($mis)")->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM status_incidents WHERE id IN ($st)")->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM warroom_channels WHERE id IN ($chs)")->fetchColumn();
    ok('nothing left behind', $left === 0, "$left rows");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
