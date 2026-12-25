<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Major incidents, stage 6 - signals and reporting (wiki Major-Incidents-Design section 1): the
 * signal settings (a Service Status major outage suggests by default, the CMDB signal is off,
 * "declare by itself" needs a manager), a major outage suggested once (the bell to whoever may
 * declare), a lesser level not suggested, many tickets about one CMDB object suggested on the
 * newest ticket (its banner), Dismiss (and not suggested again), Declare from a suggestion (the
 * status incident linked, the suggestion closed), a signal that declares by itself, Watchtower,
 * the reviews Report Pack block, the cron job, and the endpoints and pages over HTTP.
 *
 * TRAP: the workflow engine writes through its OWN connection, so this test cannot use a
 * transaction - everything is a ZZ row, deleted in `finally`; the General settings are put back.
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<that install> php tests/major-incidents-signals.php
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/major_incidents.php';
require_once __DIR__ . '/../includes/services/service_status.php';
require_once __DIR__ . '/../includes/report_packs/design.php';   // the Report Pack helpers (rpTenantClause...) and the blocks

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $expected !== $conn->query('SELECT DATABASE()')->fetchColumn()) {
    echo "SKIPPED: set FREEITSM_TEST_DATABASE to the throwaway database config.php uses.\n";
    exit(0);
}
if (!MajorIncidentsService::ready($conn) || !MajorIncidentsService::signalsReady($conn)) { echo "SKIPPED: run Database Verification first.\n"; exit(0); }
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

$tag = 'ZZMS' . bin2hex(random_bytes(2));
$made = ['tickets' => [], 'analysts' => [], 'mis' => [], 'status' => [], 'cmdb' => [], 'sessions' => []];
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$actx = new ActorContext($admin, null, 'ui', 'en', 'ZZ tester');
$keys = ['mi_signal_status_outage', 'mi_signal_cmdb_cluster', 'mi_signal_cmdb_count', 'mi_signal_cmdb_minutes', 'mi_signal_manager_id'];
$saved = $conn->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ('" . implode("','", $keys) . "')")->fetchAll(PDO::FETCH_KEY_PAIR);
// Suggestions already on this install are left alone: the test only counts its own.
$before = (int)$conn->query("SELECT COALESCE(MAX(id), 0) FROM major_incident_suggestions")->fetchColumn();
$mine = fn() => $conn->query("SELECT * FROM major_incident_suggestions WHERE id > $before ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);

try {
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants) VALUES (?, '!', ?, ?, 1, 0, 1, 1)")
         ->execute(["{$tag}mgr", "$tag mgr", strtolower("{$tag}mgr@example.invalid")]);
    $mgr = $made['analysts'][] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants) VALUES (?, '!', ?, ?, 1, 0, 1, 1)")
         ->execute(["{$tag}plain", "$tag plain", strtolower("{$tag}plain@example.invalid")]);
    $plain = $made['analysts'][] = (int)$conn->lastInsertId();
    $pctx = new ActorContext($plain, null, 'ui', 'en', "$tag plain");
    $svc = (int)$conn->query("SELECT id FROM status_services WHERE is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
    $worst = (int)$conn->query("SELECT id FROM service_impact_levels WHERE is_active = 1 ORDER BY severity_order, id LIMIT 1")->fetchColumn();
    $lesser = (int)$conn->query("SELECT id FROM service_impact_levels WHERE is_active = 1 ORDER BY severity_order, id LIMIT 1 OFFSET 1")->fetchColumn();
    $statusIncident = function (string $title, int $level) use ($conn, $actx, $svc, &$made) {
        return $made['status'][] = ServiceStatusService::saveIncident($conn, $actx, ['title' => $title, 'services' => [['service_id' => $svc, 'impact_level_id' => $level]]]);
    };

    echo "Settings\n";
    MajorIncidentsService::saveSettings($conn, $actx, ['signal_status_outage' => 'suggest', 'signal_cmdb_cluster' => 'off', 'signal_cmdb_count' => 5, 'signal_cmdb_minutes' => 30, 'signal_manager_id' => 0]);
    $s = MajorIncidentsService::settings($conn);
    ok('a major outage suggests, the CMDB signal is off (the defaults)', $s['signal_status_outage'] === 'suggest' && $s['signal_cmdb_cluster'] === 'off' && $s['signal_cmdb_count'] === 5);
    ok('a mode that is not offered is refused', refused(fn() => MajorIncidentsService::saveSettings($conn, $actx, ['signal_cmdb_cluster' => 'shout'])) === 'invalid_field');
    ok('"declare by itself" with nobody to manage it is refused', refused(fn() => MajorIncidentsService::saveSettings($conn, $actx, ['signal_status_outage' => 'declare'])) === 'missing_field');
    MajorIncidentsService::saveSettings($conn, $actx, ['signal_status_outage' => 'suggest']);

    echo "\nA Service Status major outage\n";
    $si = $statusIncident("$tag the internet is down", $worst);
    $low = $statusIncident("$tag printing is slow", $lesser);
    $r = MajorIncidentsService::scanSignals($conn);
    $g = array_values(array_filter($mine(), fn($x) => (int)$x['status_incident_id'] === $si));
    ok('it is suggested', count($g) === 1 && $g[0]['signal_type'] === 'status_outage' && $g[0]['status'] === 'open' && strpos($g[0]['detail'], "$tag the internet is down") !== false, $g);
    ok('a lesser impact level is not', !array_filter($mine(), fn($x) => (int)$x['status_incident_id'] === $low));
    $sg = (int)$g[0]['id'];
    ok('everyone allowed to declare gets the bell - not someone who may not', (int)$conn->query("SELECT COUNT(*) FROM notifications WHERE analyst_id = $admin AND event_type = 'major_incident.suggested' AND entity_id = $sg")->fetchColumn() === 1
        && (int)$conn->query("SELECT COUNT(*) FROM notifications WHERE analyst_id = $plain AND event_type = 'major_incident.suggested'")->fetchColumn() === 0);
    MajorIncidentsService::scanSignals($conn);
    ok('...and it is suggested once', count(array_filter($mine(), fn($x) => (int)$x['status_incident_id'] === $si)) === 1);
    ok('the Dashboard lists it', in_array($sg, array_column(MajorIncidentsService::signalSuggestions($conn, $admin), 'id'), true));
    ok('Watchtower counts it', MajorIncidentsService::watchtowerSummary($conn, $admin)['suggested'] >= 1);

    echo "\nDeclaring from it\n";
    $id = MajorIncidentsService::declare($conn, $actx, ['new_ticket' => ['subject' => "$tag internet down", 'requester_email' => strtolower("$tag-rep@example.invalid")], 'manager_analyst_id' => $mgr, 'suggestion_id' => $sg]);
    $made['mis'][] = $id;
    $made['tickets'][] = (int)$conn->query("SELECT ticket_id FROM major_incidents WHERE id = $id")->fetchColumn();
    ok('the major incident has the Service Status incident linked', (int)$conn->query("SELECT status_incident_id FROM major_incidents WHERE id = $id")->fetchColumn() === $si);
    $row = $conn->query("SELECT status, major_incident_id, decided_by FROM major_incident_suggestions WHERE id = $sg")->fetch(PDO::FETCH_ASSOC);
    ok('...the suggestion is closed as declared, with which one and by whom', $row['status'] === 'declared' && (int)$row['major_incident_id'] === $id && (int)$row['decided_by'] === $admin, $row);
    ok('...the timeline says it came from a signal', in_array('from_signal', array_column(MajorIncidentsService::get($conn, $actx, $id)['timeline'], 'event'), true));
    ok('declaring from it again is refused', refused(fn() => MajorIncidentsService::declare($conn, $actx, ['new_ticket' => ['subject' => "$tag again", 'requester_email' => 'a@example.invalid'], 'manager_analyst_id' => $mgr, 'suggestion_id' => $sg])) === 'not_open');

    echo "\nMany tickets about one CMDB object\n";
    $class = (int)$conn->query("SELECT id FROM cmdb_classes ORDER BY id LIMIT 1")->fetchColumn();
    $conn->prepare("INSERT INTO cmdb_objects (class_id, name) VALUES (?, ?)")->execute([$class, "$tag core switch"]);
    $obj = $made['cmdb'][] = (int)$conn->lastInsertId();
    $tickets = [];
    for ($i = 1; $i <= 3; $i++) {
        $t = TicketsService::createTicket($conn, $actx, (int)getDefaultTenantId($conn), ['subject' => "$tag no network $i", 'requester_email' => strtolower("$tag-u$i@example.invalid")], $admin, 'zz');
        $made['tickets'][] = $tickets[] = (int)$t;
        $conn->prepare("INSERT INTO ticket_cmdb_objects (ticket_id, cmdb_object_id) VALUES (?, ?)")->execute([$t, $obj]);
    }
    MajorIncidentsService::scanSignals($conn);
    ok('off: nothing is suggested', !array_filter($mine(), fn($x) => (int)$x['cmdb_object_id'] === $obj));
    MajorIncidentsService::saveSettings($conn, $actx, ['signal_cmdb_cluster' => 'suggest', 'signal_cmdb_count' => 3, 'signal_cmdb_minutes' => 30]);
    MajorIncidentsService::scanSignals($conn);
    $c = array_values(array_filter($mine(), fn($x) => (int)$x['cmdb_object_id'] === $obj));
    ok('on: three tickets about it in 30 minutes are suggested, on the newest', count($c) === 1 && (int)$c[0]['ticket_id'] === max($tickets) && (int)$c[0]['ticket_count'] === 3
        && strpos($c[0]['detail'], "$tag core switch") !== false, $c);
    $cs = (int)$c[0]['id'];
    ok('the ticket\'s banner finds it', (MajorIncidentsService::suggestionForTicket($conn, $admin, max($tickets))['id'] ?? 0) === $cs);
    ok('someone who may not declare cannot dismiss it', refused(fn() => MajorIncidentsService::dismissSuggestion($conn, $pctx, $cs)) === 'forbidden');
    MajorIncidentsService::dismissSuggestion($conn, $actx, $cs);
    ok('Dismiss closes it, with who', $conn->query("SELECT status FROM major_incident_suggestions WHERE id = $cs")->fetchColumn() === 'dismissed'
        && MajorIncidentsService::suggestionForTicket($conn, $admin, max($tickets)) === null);
    MajorIncidentsService::scanSignals($conn);
    ok('...and the same thing is not suggested again', count(array_filter($mine(), fn($x) => (int)$x['cmdb_object_id'] === $obj)) === 1);
    ok('dismissing it again is refused', refused(fn() => MajorIncidentsService::dismissSuggestion($conn, $actx, $cs)) === 'not_open');

    echo "\nA signal that declares by itself\n";
    MajorIncidentsService::saveSettings($conn, $actx, ['signal_manager_id' => $mgr, 'signal_status_outage' => 'declare', 'signal_cmdb_cluster' => 'off']);
    $si2 = $statusIncident("$tag the data centre is dark", $worst);
    $r = MajorIncidentsService::scanSignals($conn);
    $auto = (int)$conn->query("SELECT id FROM major_incidents WHERE status_incident_id = $si2")->fetchColumn();
    if ($auto) { $made['mis'][] = $auto; $made['tickets'][] = (int)$conn->query("SELECT ticket_id FROM major_incidents WHERE id = $auto")->fetchColumn(); }
    ok('it declares one, linked to the Service Status incident', $auto > 0 && $r['declared'] >= 1, $r);
    $mgrHolds = $auto ? (int)$conn->query("SELECT h.analyst_id FROM major_incident_role_holders h JOIN major_incident_roles r ON r.id = h.role_id WHERE h.major_incident_id = $auto AND r.is_manager = 1")->fetchColumn() : 0;
    ok('...managed by the analyst chosen', $mgrHolds === $mgr);
    ok('...and its suggestion is closed as declared', $conn->query("SELECT status FROM major_incident_suggestions WHERE status_incident_id = $si2")->fetchColumn() === 'declared');
    MajorIncidentsService::saveSettings($conn, $actx, ['signal_status_outage' => 'suggest', 'signal_manager_id' => 0]);

    echo "\nThe reviews Report Pack block\n";
    $kpi = rpMiReviews($conn, $admin, [], ['from_utc' => '2000-01-01 00:00:00', 'to_utc' => '2100-01-01 00:00:00'], 'all');
    ok('it has its six figures', ($kpi['kind'] ?? '') === 'kpi' && count($kpi['tiles']) === 6, $kpi);
    require_once __DIR__ . '/../includes/report_packs/blocks.php';
    ok('...and is in the designer\'s toolbox', isset(rpToolboxItems()['mi_reviews']) && (rpToolboxItems()['mi_reviews']['handler'] ?? '') === 'mi.reviews');

    echo "\nThe cron job\n";
    $out = []; $rc = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../cron/major_incident_signals.php') . ' 2>&1', $out, $rc);
    ok('cron/major_incident_signals.php runs', $rc === 0 && strpos(implode("\n", $out), 'Major incident signals') !== false, $out);
    require_once __DIR__ . '/../includes/job_registry.php';
    ok('...and the scheduler knows it', isset(jobRegistry()['major_incident_signals']));

    if ($url === '') {
        echo "\n  SKIP  the HTTP checks (set FREEITSM_TEST_URL)\n";
    } else {
        echo "\nOver HTTP\n";
        $si3 = $statusIncident("$tag VPN is down", $worst);
        MajorIncidentsService::scanSignals($conn);
        $open = (int)$conn->query("SELECT id FROM major_incident_suggestions WHERE status_incident_id = $si3")->fetchColumn();
        $forge = function (int $who, int $isAdmin) use ($sessDir, &$made) {
            $sid = 'zzms' . $who . bin2hex(random_bytes(5));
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
        [, , $j] = $http($as, 'api/major-incidents/incidents.php?action=dashboard');
        ok('the Dashboard endpoint lists the open suggestion', in_array($open, array_column($j['suggestions'] ?? [], 'id'), true));
        [, , $j] = $http($as, "api/major-incidents/incidents.php?action=declare_form&suggestion=$open");
        ok('the declare form prefills from it', ($j['suggestion']['id'] ?? 0) === $open && ($j['suggestion']['status_incident']['id'] ?? 0) === $si3, $j['suggestion'] ?? $j);
        [$code, , $j] = $http($ps, 'api/major-incidents/incidents.php', ['action' => 'dismiss_suggestion', 'suggestion_id' => $open]);
        ok('...someone who may not declare cannot dismiss it (403)', $code === 403, [$code, $j]);
        [, , $j] = $http($as, 'api/major-incidents/incidents.php', ['action' => 'dismiss_suggestion', 'suggestion_id' => $open]);
        ok('...an administrator dismisses it over HTTP', ($j['success'] ?? false) === true, $j);
        [$code, $html] = $http($as, 'major-incidents/dashboard.php');
        ok('the Dashboard page has the Suggested list', $code === 200 && strpos($html, 'id="miSuggested"') !== false);
        [$code, $html] = $http($as, 'major-incidents/settings/');
        ok('Settings -> General has the signals', $code === 200 && strpos($html, 'id="msSigStatus"') !== false && strpos($html, 'id="msSigManager"') !== false);
    }
} finally {
    foreach ($made['sessions'] as $f) @unlink($f);
    $in = fn(array $ids) => implode(',', array_map('intval', $ids ?: [0]));
    $conn->exec("DELETE FROM notifications WHERE event_type = 'major_incident.suggested' AND entity_id > $before");
    $conn->exec("DELETE FROM major_incident_suggestions WHERE id > $before");
    $mis = $in($made['mis']);
    $conn->exec("DELETE FROM notifications WHERE entity_type = 'major_incident' AND entity_id IN ($mis)");
    try {
        $chs = implode(',', array_map('intval', $conn->query("SELECT warroom_channel_id FROM major_incidents WHERE id IN ($mis) AND warroom_channel_id IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN)) ?: [0]);
        foreach (['warroom_messages', 'warroom_channel_members', 'warroom_reads', 'warroom_read_marks', 'warroom_presence'] as $tb) { try { $conn->exec("DELETE FROM $tb WHERE channel_id IN ($chs)"); } catch (Throwable $e) {} }
        $conn->exec("DELETE FROM warroom_channels WHERE id IN ($chs)");
    } catch (Throwable $e) {}
    $conn->exec("DELETE FROM major_incidents WHERE id IN ($mis)");   // its events, roles, checks, comms cascade
    $st = $in($made['status']);
    $conn->exec("DELETE FROM status_incident_update_services WHERE update_id IN (SELECT id FROM status_incident_updates WHERE incident_id IN ($st))");
    $conn->exec("DELETE FROM status_incident_updates WHERE incident_id IN ($st)");
    $conn->exec("DELETE FROM status_incident_services WHERE incident_id IN ($st)");
    $conn->exec("DELETE FROM status_incidents WHERE id IN ($st)");
    $tk = $in($made['tickets']);
    $conn->exec("DELETE FROM ticket_cmdb_objects WHERE ticket_id IN ($tk)");
    $conn->exec('DELETE FROM cmdb_objects WHERE id IN (' . $in($made['cmdb']) . ')');
    foreach (['emails', 'ticket_notes', 'ticket_audit', 'ticket_number_history', 'ticket_watchers', 'ticket_time_entries'] as $tb) {
        try { $conn->exec("DELETE FROM $tb WHERE ticket_id IN ($tk)"); } catch (Throwable $e) {}
    }
    $conn->exec("DELETE FROM tickets WHERE id IN ($tk)");
    $conn->exec("DELETE FROM users WHERE email LIKE " . $conn->quote(strtolower("$tag%")));
    $conn->exec("DELETE FROM notifications WHERE analyst_id IN (" . $in($made['analysts']) . ")");
    $conn->exec('DELETE FROM analysts WHERE id IN (' . $in($made['analysts']) . ')');
    $put = $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
    $del = $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?");
    foreach ($keys as $k) { if (array_key_exists($k, $saved)) $put->execute([$k, $saved[$k]]); else $del->execute([$k]); }
    $left = (int)$conn->query("SELECT COUNT(*) FROM tickets WHERE subject LIKE " . $conn->quote("$tag%"))->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM major_incidents WHERE id IN ($mis)")->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM status_incidents WHERE title LIKE " . $conn->quote("$tag%"))->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM major_incident_suggestions WHERE id > $before")->fetchColumn();
    ok('nothing left behind', $left === 0, "$left rows");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
