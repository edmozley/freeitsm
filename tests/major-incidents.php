<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Major incidents, stage 1 (wiki Major-Incidents-Design): declaring (on a ticket, or creating the
 * ticket), one active per ticket, who may declare and run one, the roles (the manager cannot be
 * emptied, required roles before Resolve), the meeting link (http(s) only), Resolve and Stand down
 * (a reason required), the ticket notes, the workflow triggers, and that a major incident is never
 * more visible than its ticket. Then the endpoints and pages over HTTP.
 *
 * TRAP: the workflow engine writes through its OWN connection, so this test cannot use a
 * transaction - everything is a ZZ row, deleted in `finally`.
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<that install> php tests/major-incidents.php
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/major_incidents.php';
require_once __DIR__ . '/../includes/record_preview.php';
require_once __DIR__ . '/../includes/entity_links.php';

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $expected !== $conn->query('SELECT DATABASE()')->fetchColumn()) {
    echo "SKIPPED: set FREEITSM_TEST_DATABASE to the throwaway database config.php uses.\n";
    exit(0);
}
if (!MajorIncidentsService::ready($conn)) { echo "SKIPPED: run Database Verification first.\n"; exit(0); }
$url = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
$sessDir = rtrim(getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp', '/');

$pass = 0; $fail = 0;
function ok(string $what, bool $good, $detail = ''): void {
    global $pass, $fail;
    if ($good) { $pass++; echo "  PASS  $what\n"; }
    else { $fail++; echo "  FAIL  $what" . ($detail !== '' ? "\n        " . (is_string($detail) ? $detail : json_encode($detail)) : '') . "\n"; }
}
/** Runs $fn and returns the ServiceError's code, or '' when nothing was thrown. */
function refused(callable $fn): string {
    try { $fn(); return ''; } catch (ServiceError $e) { return $e->errorCode; }
}

$tag = 'ZZMI' . bin2hex(random_bytes(2));
$made = ['assets' => [], 'tickets' => [], 'analysts' => [], 'mis' => [], 'roles' => [], 'workflows' => [], 'depts' => [], 'team' => 0, 'sessions' => []];
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$actx = new ActorContext($admin, null, 'ui', 'en', 'ZZ tester');

try {
    $mkAnalyst = function (string $user) use ($conn, &$made, $tag) {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants) VALUES (?, '!', ?, ?, 1, 0, 1, 1)")
             ->execute(["$tag$user", "$tag $user", strtolower("$tag$user@example.invalid")]);
        return $made['analysts'][] = (int)$conn->lastInsertId();
    };
    $mgr = $mkAnalyst('mgr');       // will be a major incident's manager - no permissions of their own
    $plain = $mkAnalyst('plain');   // nothing at all
    $mctx = new ActorContext($mgr, null, 'ui', 'en', "$tag mgr");
    $pctx = new ActorContext($plain, null, 'ui', 'en', "$tag plain");
    // TRAP: ticketDepartmentScope() caches each analyst's scope for the whole request (here: the whole
    // test), so the team that narrows "plain" to Facilities must exist BEFORE anything asks about them.
    // The ticket has no department (seen by everyone) until the visibility checks move it to HR.
    $conn->exec("INSERT INTO departments (name, is_active, display_order) VALUES ('$tag Facilities', 1, 990), ('$tag HR', 1, 991)");
    $fac = $made['depts'][] = (int)$conn->query("SELECT id FROM departments WHERE name = '$tag Facilities'")->fetchColumn();
    $hr = $made['depts'][] = (int)$conn->query("SELECT id FROM departments WHERE name = '$tag HR'")->fetchColumn();
    $conn->exec("INSERT INTO teams (name, is_active) VALUES ('$tag team', 1)");
    $team = $made['team'] = (int)$conn->lastInsertId();
    $conn->exec("INSERT INTO department_teams (department_id, team_id) VALUES ($fac, $team)");
    $conn->exec("INSERT INTO analyst_teams (analyst_id, team_id) VALUES ($plain, $team)");

    // A recording workflow on each trigger (log_message only), matched by the ticket's subject.
    foreach (['declared', 'resolved', 'stood_down'] as $ev) {
        $conn->prepare("INSERT INTO workflows (name, trigger_event, conditions, actions, is_active) VALUES (?, ?, ?, ?, 1)")->execute([
            "$tag $ev", "major_incident.$ev", json_encode([['field' => 'ticket.subject', 'op' => 'contains', 'value' => $tag]]),
            json_encode([['type' => 'log_message', 'args' => ['message' => "$tag {{major_incident.reference}}"]]]),
        ]);
        $made['workflows'][$ev] = (int)$conn->lastInsertId();
    }
    $runs = fn(string $ev) => $conn->query("SELECT trigger_payload FROM workflow_executions WHERE workflow_id = " . (int)$made['workflows'][$ev] . " AND status <> 'skipped' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);

    echo "Settings seeded by Database Verification\n";
    $roles = MajorIncidentsService::roles($conn);
    ok('criteria are seeded', count(MajorIncidentsService::criteria($conn, true)) >= 1);
    ok('the manager role exists, first, required', ($roles[0]['is_manager'] ?? false) && $roles[0]['is_required']);
    $criteria = MajorIncidentsService::criteria($conn, true);

    echo "\nDeclaring\n";
    ok('someone without the permission cannot declare', refused(fn() => MajorIncidentsService::declare($conn, $pctx, ['new_ticket' => ['subject' => "$tag nope"]])) === 'forbidden');
    ok('a subject (or a ticket) is required', refused(fn() => MajorIncidentsService::declare($conn, $actx, ['new_ticket' => ['subject' => '']])) === 'missing_field');
    ok('a meeting link that is not http(s) is refused', refused(fn() => MajorIncidentsService::declare($conn, $actx, ['new_ticket' => ['subject' => "$tag x"], 'bridge_url' => 'javascript:alert(1)'])) === 'invalid_field');
    ok('nothing was created by the refusals', (int)$conn->query("SELECT COUNT(*) FROM tickets WHERE subject LIKE " . $conn->quote("$tag%"))->fetchColumn() === 0);

    $id = MajorIncidentsService::declare($conn, $actx, [
        'new_ticket' => ['subject' => "$tag email is down", 'description' => 'Nobody can send email', 'requester_email' => strtolower("$tag-reporter@example.invalid")],
        'criteria_ids' => [$criteria[0]['id'], $criteria[1]['id'] ?? $criteria[0]['id']],
        'manager_analyst_id' => $mgr, 'summary' => 'Email down for all sites', 'bridge_url' => 'https://meet.example.invalid/zz',
    ]);
    $made['mis'][] = $id;
    $mi = MajorIncidentsService::get($conn, $actx, $id);
    $made['tickets'][] = $ticketId = (int)$mi['ticket']['id'];
    ok('declaring from the module creates its ticket', $ticketId > 0 && $mi['ticket']['subject'] === "$tag email is down", $mi['ticket']);
    ok('...whoever reported it is the ticket\'s requester', (string)$conn->query("SELECT u.email FROM tickets t JOIN users u ON u.id = t.user_id WHERE t.id = $ticketId")->fetchColumn() === strtolower("$tag-reporter@example.invalid"));
    ok('a reporter address that is not one is refused', refused(fn() => MajorIncidentsService::declare($conn, $actx, ['new_ticket' => ['subject' => "$tag x", 'requester_email' => 'not-an-address']])) === 'missing_field');
    ok('it is active, with the summary and the link', $mi['status'] === 'active' && $mi['summary'] === 'Email down for all sites' && $mi['bridge_url'] === 'https://meet.example.invalid/zz');
    ok('the reference is MI-nnnn', $mi['reference'] === MajorIncidentsService::reference($id) && preg_match('/^MI-\d{4,}$/', $mi['reference']));
    ok('the criteria ticked are kept by name', count($mi['criteria']) >= 1 && $mi['criteria'][0] === $criteria[0]['name'], $mi['criteria']);
    $mgrRole = array_values(array_filter($mi['roles'], fn($r) => $r['is_manager']))[0] ?? null;
    ok('the chosen manager holds the manager role', $mgrRole && ($mgrRole['holder']['analyst_id'] ?? 0) === $mgr, $mgrRole);
    $events = array_column($mi['timeline'], 'event');
    ok('the timeline starts with declared and the manager', ($events[0] ?? '') === 'declared' && in_array('role_set', $events, true), $events);
    $note = $conn->query("SELECT COUNT(*) FROM ticket_notes WHERE ticket_id = $ticketId AND note_text LIKE " . $conn->quote('%' . $mi['reference'] . '%'))->fetchColumn();
    ok('an internal note on the ticket says it was declared', (int)$note === 1);
    $p = json_decode((string)($runs('declared')[0] ?? ''), true);
    ok('major_incident.declared fires with the major incident and its ticket', ($p['major_incident']['reference'] ?? '') === $mi['reference']
        && ($p['ticket']['id'] ?? 0) == $ticketId && ($p['major_incident']['manager']['id'] ?? 0) === $mgr, $p);
    ok('a second active major incident on the same ticket is refused', refused(fn() => MajorIncidentsService::declare($conn, $actx, ['ticket_id' => $ticketId])) === 'already_major');
    $f = MajorIncidentsService::forTicket($conn, $actx, $ticketId);
    ok('the ticket\'s banner finds it', ($f['id'] ?? 0) === $id && ($f['manager_name'] ?? '') === "$tag mgr", $f);

    echo "\nRunning it\n";
    ok('its manager can run it without the permission', MajorIncidentsService::canRun($conn, $mgr, $id));
    ok('someone else without the permission cannot', !MajorIncidentsService::canRun($conn, $plain, $id)
        && refused(fn() => MajorIncidentsService::setDetails($conn, $pctx, $id, ['summary' => 'x'])) === 'forbidden');
    MajorIncidentsService::setDetails($conn, $mctx, $id, ['summary' => 'Email down - supplier engaged']);
    ok('the manager changes the summary (on the timeline)', MajorIncidentsService::get($conn, $actx, $id)['summary'] === 'Email down - supplier engaged'
        && in_array('summary', array_column(MajorIncidentsService::get($conn, $actx, $id)['timeline'], 'event'), true));
    ok('a bad meeting link is refused when changing it too', refused(fn() => MajorIncidentsService::setDetails($conn, $mctx, $id, ['bridge_url' => 'ftp://x'])) === 'invalid_field');
    $mgrRoleId = $mgrRole['id'];
    ok('the manager role cannot be emptied', refused(fn() => MajorIncidentsService::setRole($conn, $actx, $id, $mgrRoleId, null)) === 'invalid_field');
    MajorIncidentsService::addUpdate($conn, $pctx, $id, 'Supplier confirms an outage');
    $tl = MajorIncidentsService::get($conn, $actx, $id)['timeline'];
    ok('anyone who can see it can add an update', ($tl[count($tl) - 1]['event'] ?? '') === 'update');

    echo "\nChild tickets (stage 2)\n";
    $mkChild = function (string $subject, ?string $email) use ($conn, $tag, &$made) {
        static $n = 0; $n++;
        $uid = null;
        if ($email !== null) {
            $conn->prepare("INSERT INTO users (email, display_name) VALUES (?, ?)")->execute([strtolower($email), "$tag requester $n"]);
            $uid = (int)$conn->lastInsertId();
        }
        $conn->prepare("INSERT INTO tickets (ticket_number, subject, user_id, tenant_id, created_datetime) VALUES (?, ?, ?, NULL, UTC_TIMESTAMP())")
             ->execute([substr("$tag-C$n", 0, 20), "$tag $subject", $uid]);
        return $made['tickets'][] = (int)$conn->lastInsertId();
    };
    $c1 = $mkChild('email is down here too', "$tag-c1@example.invalid");
    $c2 = $mkChild('cannot send email outlook', null);
    $c3 = $mkChild('email down supplier outage', "$tag-c3@example.invalid");   // left unlinked: a suggestion
    $c4 = $mkChild('printer jam on floor two', "$tag-c4@example.invalid");     // nothing in common: not suggested
    $prevSettings = MajorIncidentsService::settings($conn);
    ok('settings: children on resolve defaults to ask', in_array($prevSettings['children_on_resolve'], MajorIncidentsService::CHILDREN_MODES, true));
    ok('someone who cannot run it cannot link children', refused(fn() => MajorIncidentsService::addChildren($conn, $pctx, $id, [$c1])) === 'forbidden');
    $r = MajorIncidentsService::addChildren($conn, $mctx, $id, [$c1, $c2]);
    ok('its manager links two child tickets', count($r['added']) === 2 && !$r['refused'], $r);
    $kids = MajorIncidentsService::children($conn, $actx, $id);
    ok('they are listed with who raised them', count($kids) === 2 && $kids[0]['requester_email'] === strtolower("$tag-c1@example.invalid"), $kids);
    ok('...as ordinary parent / child ticket links', (int)$conn->query("SELECT COUNT(*) FROM ticket_links WHERE relation_type = 'parent' AND source_ticket_id = $ticketId AND target_ticket_id IN ($c1, $c2)")->fetchColumn() === 2);
    $r = MajorIncidentsService::addChildren($conn, $mctx, $id, [$c1]);
    ok('linking one twice is refused, not duplicated', !$r['added'] && count($r['refused']) === 1, $r);
    ok('the timeline says so', in_array('children_added', array_column(MajorIncidentsService::get($conn, $actx, $id)['timeline'], 'event'), true));
    $sug = array_column(MajorIncidentsService::suggestions($conn, $actx, $id), 'id');
    ok('a ticket sharing words is suggested, one with nothing in common is not, linked ones are not', in_array($c3, $sug, true) && !in_array($c4, $sug, true) && !in_array($c1, $sug, true), $sug);
    $m = MajorIncidentsService::messageChildren($conn, $mctx, $id, 'We are working on it - next update at 11:00.');
    $why = array_column($m['skipped'], 1, 0);
    ok('update everyone: no mailbox and no email address are named and skipped, never silent', $m['sent'] === 0 && count($m['skipped']) === 2
        && in_array('no_mailbox', $why, true) && in_array('no_email', $why, true), $m);
    ok('...and it is written on the timeline', in_array('update_sent', array_column(MajorIncidentsService::get($conn, $actx, $id)['timeline'], 'event'), true));
    MajorIncidentsService::removeChild($conn, $mctx, $id, $c2);
    ok('unlinking one leaves the ticket and the other child', count(MajorIncidentsService::children($conn, $actx, $id)) === 1
        && (int)$conn->query("SELECT COUNT(*) FROM tickets WHERE id = $c2")->fetchColumn() === 1);
    MajorIncidentsService::saveSettings($conn, $actx, ['children_on_resolve' => 'ask']);
    ok('a status that does not exist is refused', refused(fn() => MajorIncidentsService::saveSettings($conn, $actx, ['children_status_id' => 999999999])) === 'invalid_field');
    $closedTo = MajorIncidentsService::childrenStatus($conn);
    ok('the children move to the first closed status unless another is chosen', $closedTo && $closedTo['is_closed'], $closedTo);

    // A required role nobody holds stops Resolve.
    $rid = MajorIncidentsService::saveRole($conn, $actx, ['name' => "$tag scribe", 'is_required' => 1]);
    $made['roles'][] = $rid;
    $err = '';
    try { MajorIncidentsService::close($conn, $mctx, $id, 'resolved'); } catch (ServiceError $e) { $err = $e->errorCode . ' ' . $e->getMessage(); }
    ok('Resolve is refused while a required role is empty, naming it', str_starts_with($err, 'roles_missing') && str_contains($err, "$tag scribe"), $err);
    MajorIncidentsService::setRole($conn, $mctx, $id, $rid, $plain);
    // Read now: a later notice about the same major incident, still unread, is coalesced into this row.
    $roleNotice = (int)$conn->query("SELECT COUNT(*) FROM notifications WHERE analyst_id = $plain AND event_type = 'major_incident.role' AND entity_type = 'major_incident' AND entity_id = $id")->fetchColumn();
    MajorIncidentsService::close($conn, $mctx, $id, 'resolved', 'Supplier fixed the relay', true);   // Ask, box ticked
    $st = $conn->query("SELECT ts.is_closed FROM tickets t JOIN ticket_statuses ts ON ts.id = t.status_id WHERE t.id = $c1")->fetchColumn();
    ok('Resolve with the box ticked moves the open child to the closed status', (int)$st === 1);
    ok('...with an internal note on it naming the major incident', (int)$conn->query("SELECT COUNT(*) FROM ticket_notes WHERE ticket_id = $c1 AND note_text LIKE " . $conn->quote('%' . MajorIncidentsService::reference($id) . '%'))->fetchColumn() === 1);
    ok('...and the timeline names it', in_array('children_resolved', array_column(MajorIncidentsService::get($conn, $actx, $id)['timeline'], 'event'), true));
    MajorIncidentsService::saveSettings($conn, $actx, $prevSettings);
    $mi = MajorIncidentsService::get($conn, $actx, $id);
    ok('once the role is held it resolves', $mi['status'] === 'resolved' && $mi['resolved_datetime'] !== null && !$mi['can_run']);
    $told = function (int $who, string $type) use ($conn, &$id) {
        $q = $conn->prepare("SELECT COUNT(*) FROM notifications WHERE analyst_id = ? AND event_type = ? AND entity_type = 'major_incident' AND entity_id = ?");
        $q->execute([$who, $type, $id]);
        return (int)$q->fetchColumn();
    };
    ok('notice: the manager chosen at declare is told of the role', $told($mgr, 'major_incident.role') === 1);
    ok('notice: whoever is given a role is told', $roleNotice === 1);
    ok('notice: role holders are told when it ends (the unread role notice becomes it) - but not whoever ended it',
        $told($plain, 'major_incident.ended') === 1 && $told($mgr, 'major_incident.ended') === 0);
    ok('notice: never to the declarer about their own declare', $told($admin, 'major_incident.role') === 0);
    ok('...a note on the ticket, and major_incident.resolved fires', count($runs('resolved')) === 1
        && (int)$conn->query("SELECT COUNT(*) FROM ticket_notes WHERE ticket_id = $ticketId")->fetchColumn() === 2);
    ok('...and the ticket\'s banner is gone', MajorIncidentsService::forTicket($conn, $actx, $ticketId) === null);
    ok('an ended one cannot be changed', refused(fn() => MajorIncidentsService::setDetails($conn, $actx, $id, ['summary' => 'x'])) === 'not_active');

    echo "\nStanding down, on an existing ticket\n";
    $id2 = MajorIncidentsService::declare($conn, $actx, ['ticket_id' => $ticketId, 'summary' => 'Looked bad']);
    $made['mis'][] = $id2;
    ok('a ticket whose major incident ended can be declared again', $id2 > $id);
    ok('the manager defaults to whoever declared', (MajorIncidentsService::get($conn, $actx, $id2)['roles'][0]['holder']['analyst_id'] ?? 0) === $admin);
    ok('standing down needs a reason', refused(fn() => MajorIncidentsService::close($conn, $actx, $id2, 'stood_down', ' ')) === 'missing_field');
    MajorIncidentsService::close($conn, $actx, $id2, 'stood_down', 'Only one user affected');
    $mi2 = MajorIncidentsService::get($conn, $actx, $id2);
    ok('stood down keeps the reason, and fires its trigger', $mi2['status'] === 'stood_down' && $mi2['stood_down_reason'] === 'Only one user affected' && count($runs('stood_down')) === 1);

    echo "\nNever more visible than its ticket\n";
    $conn->exec("UPDATE tickets SET department_id = $hr WHERE id = $ticketId");
    $seen = array_column(MajorIncidentsService::listFor($conn, $plain, []), 'id');
    ok('the list leaves out major incidents on tickets you cannot see', !in_array($id, $seen, true) && in_array($id, array_column(MajorIncidentsService::listFor($conn, $admin, []), 'id'), true));
    ok('opening one on a ticket you cannot see says not found', refused(fn() => MajorIncidentsService::get($conn, $pctx, $id)) === 'not_found');
    ok('...and so does the ticket banner', refused(fn() => MajorIncidentsService::forTicket($conn, $pctx, $ticketId)) === 'not_found');
    $conn->exec("UPDATE tickets SET department_id = $fac WHERE id = $ticketId");
    ok('move the ticket to a department you can see, and it appears', in_array($id, array_column(MajorIncidentsService::listFor($conn, $plain, []), 'id'), true));

    echo "\nWhere else it shows (search, preview, links, person and asset pages)\n";
    $ref = MajorIncidentsService::reference($id);
    ok('canSee: yes for someone who may open its ticket', MajorIncidentsService::canSee($conn, $plain, $id) && MajorIncidentsService::canSee($conn, $admin, $id));
    ok('canSee: no for one that does not exist', !MajorIncidentsService::canSee($conn, $admin, 999999999));
    ok('the list finds it by its reference', in_array($id, array_column(MajorIncidentsService::listFor($conn, $admin, ['q' => $ref]), 'id'), true));
    ok('...and by "mi" and the bare number', in_array($id, array_column(MajorIncidentsService::listFor($conn, $admin, ['q' => 'mi' . $id]), 'id'), true)
        && in_array($id, array_column(MajorIncidentsService::listFor($conn, $admin, ['q' => (string)$id]), 'id'), true));
    $pv = recordPreview($conn, $admin, 'major_incident', $id);
    ok('the hover preview heads with its reference', str_starts_with((string)($pv['heading'] ?? ''), $ref), $pv);
    ok('entityLink opens its page', str_ends_with(entityLink('major_incident', $id), "major-incidents/view.php?id=$id"));
    ok('it is a type other records can link to', in_array('major_incident', entityLinkTypes(), true));
    $requester = (int)$conn->query("SELECT user_id FROM tickets WHERE id = $ticketId")->fetchColumn();
    $inv = MajorIncidentsService::involving($conn, $admin, 'person', $requester);
    ok('the person page: major incidents on tickets they raised', $inv['total'] >= 2 && in_array($id, array_column($inv['rows'], 'id'), true), $inv);
    $conn->prepare("INSERT INTO assets (hostname) VALUES (?)")->execute([substr("$tag-pc", 0, 50)]);
    $made['assets'][] = $assetId = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO ticket_assets (ticket_id, asset_id) VALUES (?, ?)")->execute([$ticketId, $assetId]);
    $inv = MajorIncidentsService::involving($conn, $admin, 'asset', $assetId);
    ok('the asset page: major incidents on tickets linked to it', in_array($id, array_column($inv['rows'], 'id'), true), $inv);
    $conn->exec("UPDATE tickets SET department_id = $hr WHERE id = $ticketId");
    ok('none of it for someone who cannot open the ticket', !MajorIncidentsService::canSee($conn, $plain, $id)
        && recordPreview($conn, $plain, 'major_incident', $id) === null
        && MajorIncidentsService::involving($conn, $plain, 'person', $requester)['total'] === 0);
    $conn->exec("UPDATE tickets SET department_id = $fac WHERE id = $ticketId");

    echo "\nThe dashboard\n";
    $d = MajorIncidentsService::dashboard($conn, $admin);
    ok('it counts this month and the ended ones', $d['this_month'] >= 2 && $d['resolved_30d'] >= 1 && $d['stood_down_30d'] >= 1, $d);
    $w = MajorIncidentsService::watchtowerSummary($conn, $admin);
    ok('the Watchtower card: live as the dashboard, ended = resolved + stood down in 30 days', $w['allowed'] && $w['active'] === $d['active']
        && $w['ended_30d'] === $d['resolved_30d'] + $d['stood_down_30d'] && $w['roles_missing'] <= $w['active'], $w);
    $idW = MajorIncidentsService::declare($conn, $actx, ['ticket_id' => $ticketId, 'summary' => 'watchtower check']);
    $made['mis'][] = $idW;
    $w2 = MajorIncidentsService::watchtowerSummary($conn, $admin);
    ok('...a new live one counts, and so does its empty required role', $w2['active'] === $w['active'] + 1 && $w2['roles_missing'] === $w['roles_missing'] + 1, [$w, $w2]);
    require_once __DIR__ . '/../includes/watchtower_extension_cards.php';
    ok('...and the browser extension card says so', (wtExtMajorIncidents($w2)['dot'] ?? '') === 'red');
    MajorIncidentsService::close($conn, $actx, $idW, 'stood_down', 'test');

    if ($url === '') {
        echo "\n  SKIP  the HTTP checks (set FREEITSM_TEST_URL)\n";
    } else {
        echo "\nOver HTTP\n";
        $forge = function (int $who, int $isAdmin) use ($sessDir, &$made, $tag) {
            $sid = 'zzmi' . $who . bin2hex(random_bytes(5));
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
        [, , $j] = $http($as, "api/major-incidents/incidents.php?action=list&q=" . urlencode($tag));
        ok('list', ($j['success'] ?? false) && count($j['major_incidents'] ?? []) === count($made['mis']) && ($j['can_declare'] ?? false) === true, $j);
        [, , $j] = $http($as, "api/major-incidents/incidents.php?action=get&id=$id");
        ok('get', ($j['major_incident']['id'] ?? 0) === $id);
        [, , $j] = $http($as, 'api/major-incidents/incidents.php?action=declare_form');
        ok('declare_form', !empty($j['criteria']) && !empty($j['analysts']) && ($j['me'] ?? 0) === $admin);
        [, , $j] = $http($ps, "api/major-incidents/incidents.php?action=for_ticket&ticket_id=$ticketId");
        ok('for_ticket answers quietly (none active, cannot declare)', ($j['success'] ?? false) && $j['major_incident'] === null && $j['can_declare'] === false, $j);
        [$code, , $j] = $http($ps, 'api/major-incidents/incidents.php', ['action' => 'declare', 'ticket_id' => $ticketId]);
        ok('declaring without the permission is refused (403)', $code === 403 && ($j['success'] ?? true) === false, $j);
        [, , $j] = $http($as, 'api/major-incidents/incidents.php', ['action' => 'declare', 'ticket_id' => $ticketId, 'summary' => 'over http']);
        if (!empty($j['id'])) $made['mis'][] = (int)$j['id'];
        ok('declaring over HTTP', ($j['success'] ?? false) && (int)$j['id'] > $id2, $j);
        [, , $j] = $http($as, 'api/major-incidents/incidents.php', ['action' => 'close', 'id' => (int)($j['id'] ?? 0), 'how' => 'stood_down', 'note' => 'test']);
        ok('standing it down over HTTP', ($j['success'] ?? false), $j);
        [, , $j] = $http($as, 'api/major-incidents/settings.php?action=all');
        ok('settings GET', !empty($j['criteria']) && !empty($j['roles']));
        [$code, , $j] = $http($ps, 'api/major-incidents/settings.php', ['action' => 'save_criterion', 'item' => ['name' => "$tag nope"]]);
        ok('saving a criterion without the permission is refused', $code === 403, [$code, $j]);
        foreach (['major-incidents/' => 'miList', 'major-incidents/dashboard.php' => 'miTiles', "major-incidents/view.php?id=$id" => 'miTimeline',
                  'major-incidents/view.php?new=1' => 'miDeclareForm', 'major-incidents/settings/' => 'msCriteria', 'major-incidents/help.php' => 'help-section'] as $page => $marker) {
            [$code, $body] = $http($as, $page);
            ok("page $page", $code === 200 && str_contains($body, $marker) && !preg_match('/(Fatal error|Warning:|Notice:|Deprecated:)/', $body), $code . ' ' . substr(strip_tags($body), 0, 200));
        }
        [, , $j] = $http($as, 'api/system/global_search.php?q=' . urlencode(MajorIncidentsService::reference($id)));
        $hit = array_values(array_filter($j['results'] ?? [], fn($r) => ($r['type'] ?? '') === 'major_incident' && (int)$r['id'] === $id));
        ok('Global Search (the command palette) finds it by reference', count($hit) === 1 && str_contains((string)$hit[0]['url'], "major-incidents/view.php?id=$id"), $j);
        [, , $j] = $http($as, "api/assets/get_asset_tickets.php?id=$assetId");
        $mark = null; foreach (array_merge($j['open'] ?? [], $j['closed'] ?? []) as $r) if ((int)$r['id'] === $ticketId) $mark = $r['major_incident'] ?? null;
        ok('the asset\'s Tickets tab marks the ticket with its major incident', $mark !== null && str_starts_with((string)$mark['reference'], 'MI-'), $j);
        [$code, $body] = $http($as, 'tickets/');
        ok('the tickets page loads the ticket script and the Declare flag', $code === 200 && str_contains($body, 'major-incident-ticket.js') && str_contains($body, 'window.TICKETS_MI = {"on":true,"declare":true}'));
    }
} finally {
    foreach ($made['sessions'] as $f) @unlink($f);
    $in = fn(array $ids) => implode(',', array_map('intval', $ids ?: [0]));
    $mis = $in($made['mis']);
    $conn->exec("DELETE FROM notifications WHERE entity_type = 'major_incident' AND entity_id IN ($mis)");
    $conn->exec("DELETE FROM major_incident_events WHERE major_incident_id IN ($mis)");
    $conn->exec("DELETE FROM major_incident_role_holders WHERE major_incident_id IN ($mis)");
    $conn->exec("DELETE FROM major_incident_criteria_met WHERE major_incident_id IN ($mis)");
    // Stage 5: the playbook may have opened a War Room channel on declare - it goes with them.
    try {
        $chs = implode(',', array_map('intval', $conn->query("SELECT warroom_channel_id FROM major_incidents WHERE id IN ($mis) AND warroom_channel_id IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN)) ?: [0]);
        foreach (['warroom_messages', 'warroom_channel_members', 'warroom_reads', 'warroom_read_marks', 'warroom_presence'] as $tb) { try { $conn->exec("DELETE FROM $tb WHERE channel_id IN ($chs)"); } catch (Throwable $e) {} }
        $conn->exec("DELETE FROM warroom_channels WHERE id IN ($chs)");
    } catch (Throwable $e) { /* before stage 3 / 5 columns */ }
    $conn->exec("DELETE FROM major_incidents WHERE id IN ($mis)");
    $conn->exec('DELETE FROM major_incident_roles WHERE id IN (' . $in($made['roles']) . ')');
    $conn->exec("DELETE FROM major_incident_criteria WHERE name LIKE " . $conn->quote("$tag%"));
    $wfs = $in(array_values($made['workflows']));
    $conn->exec("DELETE FROM workflow_executions WHERE workflow_id IN ($wfs)");
    $conn->exec("DELETE FROM workflows WHERE id IN ($wfs)");
    $tk = $in($made['tickets']);
    $conn->exec("DELETE FROM ticket_links WHERE source_ticket_id IN ($tk) OR target_ticket_id IN ($tk)");
    $conn->exec("DELETE FROM ticket_assets WHERE ticket_id IN ($tk)");
    $conn->exec('DELETE FROM assets WHERE id IN (' . $in($made['assets']) . ')');
    foreach (['emails', 'ticket_notes', 'ticket_audit', 'ticket_number_history', 'ticket_watchers', 'ticket_time_entries'] as $tb) {
        try { $conn->exec("DELETE FROM $tb WHERE ticket_id IN ($tk)"); } catch (Throwable $e) {}
    }
    $conn->exec("DELETE FROM tickets WHERE id IN ($tk)");
    $conn->exec("DELETE FROM users WHERE email LIKE " . $conn->quote(strtolower("$tag%")));
    if ($made['team']) { $conn->exec("DELETE FROM department_teams WHERE team_id = {$made['team']}"); $conn->exec("DELETE FROM analyst_teams WHERE team_id = {$made['team']}"); $conn->exec("DELETE FROM teams WHERE id = {$made['team']}"); }
    $conn->exec('DELETE FROM departments WHERE id IN (' . $in($made['depts']) . ')');
    $conn->exec('DELETE FROM analysts WHERE id IN (' . $in($made['analysts']) . ')');
    $left = (int)$conn->query("SELECT COUNT(*) FROM tickets WHERE subject LIKE " . $conn->quote("$tag%"))->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM major_incidents WHERE id IN ($mis)")->fetchColumn();
    ok('nothing left behind', $left === 0, "$left rows");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
