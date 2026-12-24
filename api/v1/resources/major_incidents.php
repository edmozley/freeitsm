<?php
/**
 * FreeITSM REST API v1 - Major incidents resource.
 *
 * Every read AND write goes through MajorIncidentsService (includes/services/major_incidents.php),
 * the code behind the Major incidents screens, the ticket banner and the AI tools - so the API gets
 * the same rules: one active major incident per ticket, the Declare permission, the manager who can
 * run it without that permission, required roles before Resolve, a reason to stand down, http(s)
 * meeting links only, the ticket notes, the notifications and the workflow events.
 *
 * VISIBILITY: a major incident is exactly as visible as its ticket - the key's companies AND the
 * departments of the key's analyst (apiKeyCanAccessTicket), on top of the service's own ticket
 * check. One outside that is a 404, never a 403, so ids cannot be probed.
 *
 * PERMISSIONS: the key needs major-incidents read / create / update; declaring also needs the key's
 * analyst to hold "Declare major incidents" (Cap::MAJOR_INCIDENTS_DECLARE), and changing one needs
 * that or being its manager - as on the screens, and checked by the service. Nothing is deleted:
 * a major incident is resolved or stood down.
 */

require_once dirname(__DIR__, 3) . '/includes/service_context.php';
require_once dirname(__DIR__, 3) . '/includes/services/major_incidents.php';

/** 503 until Database Verification has added the tables. */
function apiMajorIncidentsReady(PDO $conn): void {
    if (!MajorIncidentsService::ready($conn)) {
        apiError(503, 'not_ready', 'Major incidents is not set up on this install yet: an administrator needs to run System > Database Verification.');
    }
}

/** The ticket id of a major incident this key may see, else a 404 (before any permission or body check). */
function apiMajorIncidentGate(PDO $conn, array $apiKey, int $id): int {
    $st = $conn->prepare("SELECT ticket_id FROM major_incidents WHERE id = ?");
    $st->execute([$id]);
    $t = $st->fetchColumn();
    if ($t === false || !apiKeyCanAccessTicket($conn, $apiKey, (int)$t)) {
        apiError(404, 'not_found', 'Major incident not found.');
    }
    return (int)$t;
}

/**
 * One major incident as the API returns it - a public contract, so the names are spelled out here.
 *
 * @param array $m  a row from MajorIncidentsService::listFor(), or get() when $full
 */
function apiSerializeMajorIncident(array $m, bool $full = false): array {
    if (!$full) {
        return [
            'id'          => $m['id'],
            'reference'   => $m['reference'],
            'status'      => $m['status'],
            'summary'     => $m['summary'],
            'ticket'      => ['id' => $m['ticket_id'], 'number' => $m['ticket_number'], 'subject' => $m['subject']],
            'manager'     => $m['manager_name'],
            'declared_at' => apiIsoDate($m['declared_datetime']),
            'ended_at'    => apiIsoDate($m['resolved_datetime']),
        ];
    }
    $manager = null;
    foreach ($m['roles'] as $r) if (!empty($r['is_manager']) && $r['holder']) $manager = $r['holder']['name'];
    return [
        'id'                => $m['id'],
        'reference'         => $m['reference'],
        'status'            => $m['status'],
        'summary'           => $m['summary'],
        'meeting_link'      => $m['bridge_url'],
        'ticket'            => $m['ticket'] === null ? null : ['id' => $m['ticket']['id'], 'number' => $m['ticket']['number'], 'subject' => $m['ticket']['subject'],
                                                            'status' => $m['ticket']['status'], 'priority' => $m['ticket']['priority']],
        'manager'           => $manager,
        'declared_at'       => apiIsoDate($m['declared_datetime']),
        'declared_by'       => $m['declared_by_name'],
        'ended_at'          => apiIsoDate($m['resolved_datetime']),
        'ended_by'          => $m['resolved_by_name'],
        'stood_down_reason' => $m['stood_down_reason'],
        'criteria_met'      => array_values($m['criteria']),
        'roles'             => array_map(function ($r) {
            return ['id' => (int)$r['id'], 'name' => $r['name'], 'is_manager' => (bool)$r['is_manager'], 'is_required' => (bool)$r['is_required'],
                    'holder' => $r['holder'] ? ['analyst_id' => (int)$r['holder']['analyst_id'], 'name' => $r['holder']['name']] : null];
        }, $m['roles']),
        'timeline'          => array_map(function ($e) {
            return ['event' => $e['event'], 'detail' => $e['detail'], 'by' => $e['analyst_name'], 'at' => apiIsoDate($e['created_datetime'])];
        }, $m['timeline']),
    ];
}

/** The full major incident, through the service (its own ticket check), or the service's error. */
function apiMajorIncidentFull(PDO $conn, ActorContext $ctx, int $id): array {
    try {
        return apiSerializeMajorIncident(MajorIncidentsService::get($conn, $ctx, $id), true);
    } catch (ServiceError $e) {
        apiFailFromService($e);
    }
    return [];
}

// ---------------------------------------------------------------------------
// GET /major-incidents
// ---------------------------------------------------------------------------
function apiMajorIncidentsList(PDO $conn, array $apiKey, array $params, array $body): void {
    apiMajorIncidentsReady($conn);
    $f = [];
    if (isset($_GET['status']) && $_GET['status'] !== '') {
        $ok = ['active', 'resolved', 'stood_down', 'closed'];
        if (!in_array($_GET['status'], $ok, true)) apiError(400, 'invalid_parameter', "'status' must be one of: " . implode(', ', $ok) . '.');
        $f['status'] = (string)$_GET['status'];
    }
    if (isset($_GET['q']) && $_GET['q'] !== '') $f['q'] = mb_substr((string)$_GET['q'], 0, 200);
    if (isset($_GET['since']) && $_GET['since'] !== '') {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$_GET['since'])) apiError(400, 'invalid_parameter', "'since' must be a date, YYYY-MM-DD.");
        $f['since'] = (string)$_GET['since'];
    }
    // The service reads the analyst's tickets; the key's own companies narrow it further.
    $all = array_values(array_filter(MajorIncidentsService::listFor($conn, (int)$apiKey['analyst_id'], $f, 2000),
        function ($m) use ($conn, $apiKey) { return apiKeyCanAccessTicket($conn, $apiKey, (int)$m['ticket_id']); }));
    [$page, $perPage, $offset] = apiPagination();
    $total = count($all);
    apiRespond(array_map('apiSerializeMajorIncident', array_slice($all, $offset, $perPage)), 200, [
        'page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => (int)ceil($total / max(1, $perPage)),
    ]);
}

// ---------------------------------------------------------------------------
// GET /major-incidents/{id}
// ---------------------------------------------------------------------------
function apiMajorIncidentsGet(PDO $conn, array $apiKey, array $params, array $body): void {
    apiMajorIncidentsReady($conn);
    $id = (int)$params[0];
    apiMajorIncidentGate($conn, $apiKey, $id);
    apiRespond(apiMajorIncidentFull($conn, ActorContext::fromApiKey($apiKey), $id));
}

// ---------------------------------------------------------------------------
// POST /major-incidents   { ticket_id | new_ticket {subject, description, requester_email, company_id},
//                           criteria_ids [], manager_analyst_id, summary, meeting_link }
// ---------------------------------------------------------------------------
function apiMajorIncidentsDeclare(PDO $conn, array $apiKey, array $params, array $body): void {
    apiMajorIncidentsReady($conn);
    $in = [];
    if (isset($body['ticket_id'])) {
        $tid = (int)$body['ticket_id'];
        if ($tid <= 0 || !apiKeyCanAccessTicket($conn, $apiKey, $tid)) apiError(404, 'not_found', 'Ticket not found.');
        $in['ticket_id'] = $tid;
    } elseif (isset($body['new_ticket']) && is_array($body['new_ticket'])) {
        $nt = $body['new_ticket'];
        $tenant = isset($nt['company_id']) ? (int)$nt['company_id'] : null;
        if ($tenant !== null && !apiKeyCanAccessTenant($conn, $apiKey, $tenant)) apiError(404, 'not_found', 'Company not found.');
        $in['new_ticket'] = ['subject' => (string)($nt['subject'] ?? ''), 'description' => (string)($nt['description'] ?? ''),
                             'requester_email' => (string)($nt['requester_email'] ?? ''), 'tenant_id' => $tenant];
    } else {
        apiError(422, 'missing_field', "Give 'ticket_id', or 'new_ticket' with at least a 'subject'.");
    }
    if (isset($body['criteria_ids'])) $in['criteria_ids'] = array_map('intval', (array)$body['criteria_ids']);
    if (isset($body['manager_analyst_id'])) $in['manager_analyst_id'] = (int)$body['manager_analyst_id'];
    if (isset($body['summary'])) $in['summary'] = (string)$body['summary'];
    if (isset($body['meeting_link'])) $in['bridge_url'] = (string)$body['meeting_link'];
    $ctx = ActorContext::fromApiKey($apiKey);
    try {
        $id = MajorIncidentsService::declare($conn, $ctx, $in);
    } catch (ServiceError $e) {
        apiFailFromService($e);
    }
    apiRespond(apiMajorIncidentFull($conn, $ctx, $id), 201);
}

// ---------------------------------------------------------------------------
// PATCH /major-incidents/{id}   { summary, meeting_link }
// ---------------------------------------------------------------------------
function apiMajorIncidentsUpdate(PDO $conn, array $apiKey, array $params, array $body): void {
    apiMajorIncidentsReady($conn);
    $id = (int)$params[0];
    apiMajorIncidentGate($conn, $apiKey, $id);
    $in = [];
    if (array_key_exists('summary', $body)) $in['summary'] = (string)$body['summary'];
    if (array_key_exists('meeting_link', $body)) $in['bridge_url'] = (string)$body['meeting_link'];
    if (!$in) apiError(422, 'missing_field', "Give 'summary' and/or 'meeting_link'.");
    $ctx = ActorContext::fromApiKey($apiKey);
    try {
        MajorIncidentsService::setDetails($conn, $ctx, $id, $in);
    } catch (ServiceError $e) {
        apiFailFromService($e);
    }
    apiRespond(apiMajorIncidentFull($conn, $ctx, $id));
}

// ---------------------------------------------------------------------------
// POST /major-incidents/{id}/updates   { text }
// ---------------------------------------------------------------------------
function apiMajorIncidentsAddUpdate(PDO $conn, array $apiKey, array $params, array $body): void {
    apiMajorIncidentsReady($conn);
    $id = (int)$params[0];
    apiMajorIncidentGate($conn, $apiKey, $id);
    $text = trim((string)($body['text'] ?? ''));
    if ($text === '') apiError(422, 'missing_field', "'text' is required.");
    $ctx = ActorContext::fromApiKey($apiKey);
    try {
        MajorIncidentsService::addUpdate($conn, $ctx, $id, $text);
    } catch (ServiceError $e) {
        apiFailFromService($e);
    }
    apiRespond(apiMajorIncidentFull($conn, $ctx, $id), 201);
}

// ---------------------------------------------------------------------------
// PUT /major-incidents/{id}/roles/{role_id}   { analyst_id }   (null = take the role away)
// ---------------------------------------------------------------------------
function apiMajorIncidentsSetRole(PDO $conn, array $apiKey, array $params, array $body): void {
    apiMajorIncidentsReady($conn);
    $id = (int)$params[0];
    apiMajorIncidentGate($conn, $apiKey, $id);
    if (!array_key_exists('analyst_id', $body)) apiError(422, 'missing_field', "'analyst_id' is required (null takes the role away).");
    $ctx = ActorContext::fromApiKey($apiKey);
    try {
        MajorIncidentsService::setRole($conn, $ctx, $id, (int)$params[1], $body['analyst_id'] === null ? null : (int)$body['analyst_id']);
    } catch (ServiceError $e) {
        apiFailFromService($e);
    }
    apiRespond(apiMajorIncidentFull($conn, $ctx, $id));
}

// ---------------------------------------------------------------------------
// POST /major-incidents/{id}/resolve      { note }
// POST /major-incidents/{id}/stand-down   { reason }
// ---------------------------------------------------------------------------
function apiMajorIncidentsResolve(PDO $conn, array $apiKey, array $params, array $body): void {
    apiMajorIncidentsClose($conn, $apiKey, (int)$params[0], 'resolved', (string)($body['note'] ?? ''));
}
function apiMajorIncidentsStandDown(PDO $conn, array $apiKey, array $params, array $body): void {
    apiMajorIncidentsClose($conn, $apiKey, (int)$params[0], 'stood_down', (string)($body['reason'] ?? ''));
}
function apiMajorIncidentsClose(PDO $conn, array $apiKey, int $id, string $how, string $note): void {
    apiMajorIncidentsReady($conn);
    apiMajorIncidentGate($conn, $apiKey, $id);
    $ctx = ActorContext::fromApiKey($apiKey);
    try {
        MajorIncidentsService::close($conn, $ctx, $id, $how, $note);
    } catch (ServiceError $e) {
        apiFailFromService($e);
    }
    apiRespond(apiMajorIncidentFull($conn, $ctx, $id));
}

// ---------------------------------------------------------------------------
// GET /major-incident-roles, GET /major-incident-criteria   (the settings, for building a declare)
// ---------------------------------------------------------------------------
function apiMajorIncidentRolesList(PDO $conn, array $apiKey, array $params, array $body): void {
    apiMajorIncidentsReady($conn);
    apiRespond(array_map(function ($r) {
        return ['id' => (int)$r['id'], 'name' => $r['name'], 'description' => $r['description'], 'is_manager' => (bool)$r['is_manager'],
                'is_required' => (bool)$r['is_required'], 'is_active' => (bool)$r['is_active']];
    }, MajorIncidentsService::roles($conn)));
}
function apiMajorIncidentCriteriaList(PDO $conn, array $apiKey, array $params, array $body): void {
    apiMajorIncidentsReady($conn);
    apiRespond(array_map(function ($c) {
        return ['id' => (int)$c['id'], 'name' => $c['name'], 'description' => $c['description'], 'is_active' => (bool)$c['is_active']];
    }, MajorIncidentsService::criteria($conn)));
}
