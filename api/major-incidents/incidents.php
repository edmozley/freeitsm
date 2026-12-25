<?php
/**
 * API: Major incidents (wiki Major-Incidents-Design, stage 1). Thin over MajorIncidentsService,
 * which does every check that matters (who may declare or run one, and that the analyst can see
 * the ticket - a major incident is never more visible than its ticket).
 *
 *   GET  ?action=list[&status=&q=&since=]   the list (what this analyst's ticket scope allows)
 *   GET  ?action=get&id=N                    one, with criteria, roles and the timeline
 *   GET  ?action=for_ticket&ticket_id=N      the active one on a ticket (the ticket's banner), or null;
 *                                            also can_declare, and the criteria to offer when declaring
 *   GET  ?action=dashboard                   the dashboard's numbers
 *   GET  ?action=declare_form                criteria, the manager role, the analysts to choose from
 *   POST {action: declare, ...}  |  {action: set_role, id, role_id, analyst_id|null}
 *        {action: set_details, id, summary?, bridge_url?}  |  {action: update, id, text}
 *        {action: close, id, how: resolved|stood_down, note, resolve_children?, resolve_status?}
 *   Stage 3, communication:
 *   GET  ?action=status_choices | channel_choices   what the Service Status / War Room dialogs offer
 *   POST {action: send_update, id, message, audiences [status|people|stakeholders|channel], wording {audience: text}}
 *        {action: set_cadence, id, minutes|null}  |  {action: set_stakeholders, id, emails}
 *        {action: open_status, id, title, services, message}  |  {action: link_status, id, status_incident_id}  |  {action: unlink_status, id}
 *        {action: open_channel, id}  |  {action: link_channel, id, channel_id}  |  {action: unlink_channel, id}
 *   Stage 4, the review:
 *   POST {action: start_review, id}  |  {action: save_review, id, answers {answer id: text}, root_cause_known, root_cause, owner_analyst_id, due_date}
 *        {action: review_action, id, title, assigned_analyst_id, due_date}  |  {action: review_problem, id}  |  {action: complete_review, id}
 *   Stage 5, playbooks:
 *   POST {action: check_item, id, item_id, done}  |  {action: move_stage, id, stage_id}   (declare takes playbook_id)
 *   Stage 6, signals: the dashboard and for_ticket carry the open suggestions; declare_form&suggestion=N
 *   prefills from one; POST {action: dismiss_suggestion, suggestion_id}   (declare takes suggestion_id)
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/rbac.php';
require_once '../../includes/service_context.php';
require_once '../../includes/services/major_incidents.php';

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}

try {
    $conn = connectToDatabase();
    $analystId = (int)$_SESSION['analyst_id'];
    $action = $_GET['action'] ?? '';

    // The ticket's banner asks on every ticket open: quiet (null) where the module is off or not
    // set up, rather than an error on every ticket.
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'for_ticket') {
        if (!MajorIncidentsService::ready($conn) || !analystCanAccessModule($conn, $analystId, 'major-incidents')) {
            echo json_encode(['success' => true, 'major_incident' => null, 'can_declare' => false]);
            exit;
        }
        $ctx = ActorContext::fromSession($conn);
        $tid = (int)($_GET['ticket_id'] ?? 0);
        $mi = MajorIncidentsService::forTicket($conn, $ctx, $tid);
        $can = MajorIncidentsService::canDeclare($conn, $analystId);
        echo json_encode(['success' => true, 'major_incident' => $mi, 'can_declare' => $can,
            // Stage 6: a signal's suggestion about this ticket - only to someone who may declare.
            'suggestion' => !$mi && $can ? MajorIncidentsService::suggestionForTicket($conn, $analystId, $tid) : null]);
        exit;
    }

    requireModuleAccessJson('major-incidents');
    if (!MajorIncidentsService::ready($conn)) {
        echo json_encode(['success' => false, 'error' => 'Run System -> Database Verification to set up Major incidents.', 'code' => 'schema_not_ready']);
        exit;
    }
    $ctx = ActorContext::fromSession($conn);

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        switch ($action) {
            case 'list':
                $out = ['major_incidents' => MajorIncidentsService::listFor($conn, $analystId, [
                    'status' => (string)($_GET['status'] ?? ''), 'q' => (string)($_GET['q'] ?? ''), 'since' => (string)($_GET['since'] ?? ''),
                ]), 'can_declare' => MajorIncidentsService::canDeclare($conn, $analystId)];
                break;
            case 'get':
                $out = ['major_incident' => MajorIncidentsService::get($conn, $ctx, (int)($_GET['id'] ?? 0))];
                break;
            case 'children':
                // Stage 2: the children, the suggestions, and what Resolve will do with them.
                $mid = (int)($_GET['id'] ?? 0);
                $st = MajorIncidentsService::childrenStatus($conn);
                $out = ['children' => MajorIncidentsService::children($conn, $ctx, $mid),
                        'suggestions' => MajorIncidentsService::suggestions($conn, $ctx, $mid),
                        'on_resolve' => MajorIncidentsService::effectiveFor($conn, $ctx, $mid)['children_on_resolve'],
                        'resolve_status' => $st ? $st['name'] : null];
                break;
            case 'linkable':
                // The Add children picker: the link picker's own search (the MI ticket's company), then
                // only the tickets this analyst may open - ticketLinkableList() does not check departments.
                require_once '../../includes/ticket_links.php';
                $mid = (int)($_GET['id'] ?? 0);
                $mi = MajorIncidentsService::get($conn, $ctx, $mid);
                $r = ticketLinkableList($conn, $analystId, (int)$mi['ticket']['id'], mb_substr((string)($_GET['q'] ?? ''), 0, 100));
                $out = ['tickets' => array_values(array_filter($r['tickets'] ?? [], function ($t) use ($conn, $analystId) { return analystCanAccessTicket($conn, $analystId, (int)$t['id']); }))];
                break;
            case 'status_choices':
                $out = MajorIncidentsService::statusChoices($conn, $ctx);
                break;
            case 'channel_choices':
                $out = ['channels' => MajorIncidentsService::channelChoices($conn, $ctx)];
                break;
            case 'dashboard':
                $out = ['numbers' => MajorIncidentsService::dashboard($conn, $analystId),
                        'active' => MajorIncidentsService::listFor($conn, $analystId, ['status' => 'active'], 50),
                        'recent' => MajorIncidentsService::listFor($conn, $analystId, ['status' => 'closed'], 10),
                        'suggestions' => MajorIncidentsService::signalSuggestions($conn, $analystId),   // stage 6
                        'can_declare' => MajorIncidentsService::canDeclare($conn, $analystId)];
                break;
            case 'declare_form':
                $analysts = $conn->query("SELECT id, full_name FROM analysts WHERE is_active = 1 ORDER BY full_name")->fetchAll(PDO::FETCH_ASSOC);
                $out = ['criteria' => MajorIncidentsService::criteria($conn, true), 'roles' => MajorIncidentsService::roles($conn, true),
                        'analysts' => array_map(function ($a) { return ['id' => (int)$a['id'], 'name' => $a['full_name']]; }, $analysts),
                        'me' => $analystId,
                        // The Reported by box starts with the declarer's own address - only when it is a real one.
                        'me_email' => (function () use ($conn, $analystId) { $s = $conn->prepare('SELECT email FROM analysts WHERE id = ?'); $s->execute([$analystId]);
                            $e = (string)$s->fetchColumn(); return filter_var($e, FILTER_VALIDATE_EMAIL) ? $e : ''; })(),
                        'can_declare' => MajorIncidentsService::canDeclare($conn, $analystId),
                        // Stage 6: declaring from a signal's suggestion prefills from it.
                        'suggestion' => isset($_GET['suggestion']) ? MajorIncidentsService::suggestion($conn, $analystId, (int)$_GET['suggestion']) : null,
                        // Stage 5: the playbooks in use, to choose one when declaring (the default first).
                        'playbooks' => array_map(function ($p) { return ['id' => $p['id'], 'name' => $p['name'], 'is_default' => $p['is_default'], 'description' => $p['description']]; },
                                                 MajorIncidentsService::playbooks($conn, true))];
                break;
            default:
                throw new ServiceError('validation', 'invalid_field', 'Unknown action.');
        }
        echo json_encode(['success' => true] + $out);
        exit;
    }

    csrfRequireWriteMethod();
    requireModuleWriteJson('major-incidents');
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $id = (int)($in['id'] ?? 0);
    switch ($in['action'] ?? '') {
        case 'declare':
            // The capability check is in the service (it is the rule, whoever calls).
            $out = ['id' => MajorIncidentsService::declare($conn, $ctx, $in)];
            break;
        case 'set_role':
            $who = isset($in['analyst_id']) && $in['analyst_id'] !== null && $in['analyst_id'] !== '' ? (int)$in['analyst_id'] : null;
            MajorIncidentsService::setRole($conn, $ctx, $id, (int)($in['role_id'] ?? 0), $who);
            $out = [];
            break;
        case 'set_details':
            $fields = array_intersect_key($in, ['summary' => 1, 'bridge_url' => 1]);
            MajorIncidentsService::setDetails($conn, $ctx, $id, $fields);
            $out = [];
            break;
        case 'update':
            MajorIncidentsService::addUpdate($conn, $ctx, $id, (string)($in['text'] ?? ''));
            $out = [];
            break;
        case 'close':
            $kids = array_key_exists('resolve_children', $in) ? (bool)$in['resolve_children'] : null;
            $status = array_key_exists('resolve_status', $in) ? (bool)$in['resolve_status'] : null;
            $review = array_key_exists('start_review', $in) ? (bool)$in['start_review'] : null;
            MajorIncidentsService::close($conn, $ctx, $id, (string)($in['how'] ?? ''), (string)($in['note'] ?? ''), $kids, $status, $review);
            $out = [];
            break;
        case 'add_children':
            $out = MajorIncidentsService::addChildren($conn, $ctx, $id, array_map('intval', (array)($in['ticket_ids'] ?? [])));
            break;
        case 'remove_child':
            MajorIncidentsService::removeChild($conn, $ctx, $id, (int)($in['ticket_id'] ?? 0));
            $out = [];
            break;
        case 'message_children':
            $out = MajorIncidentsService::messageChildren($conn, $ctx, $id, (string)($in['text'] ?? ''));
            break;
        // Stage 3
        case 'send_update':
            $out = MajorIncidentsService::sendUpdate($conn, $ctx, $id, array_intersect_key($in, ['message' => 1, 'audiences' => 1, 'wording' => 1]));
            break;
        case 'set_cadence':
            $m = array_key_exists('minutes', $in) && $in['minutes'] !== null && $in['minutes'] !== '' ? (int)$in['minutes'] : null;
            MajorIncidentsService::setCadence($conn, $ctx, $id, $m);
            $out = [];
            break;
        case 'set_stakeholders':
            $out = ['stakeholders' => MajorIncidentsService::setStakeholders($conn, $ctx, $id, (string)($in['emails'] ?? ''))];
            break;
        case 'open_status':
            $out = ['status_incident_id' => MajorIncidentsService::openStatusIncident($conn, $ctx, $id, array_intersect_key($in, ['title' => 1, 'services' => 1, 'message' => 1]))];
            break;
        case 'link_status':
            MajorIncidentsService::linkStatusIncident($conn, $ctx, $id, (int)($in['status_incident_id'] ?? 0));
            $out = [];
            break;
        case 'unlink_status':
            MajorIncidentsService::unlinkStatusIncident($conn, $ctx, $id);
            $out = [];
            break;
        case 'open_channel':
            $out = ['channel_id' => MajorIncidentsService::openChannel($conn, $ctx, $id)];
            break;
        case 'link_channel':
            MajorIncidentsService::linkChannel($conn, $ctx, $id, (int)($in['channel_id'] ?? 0));
            $out = [];
            break;
        case 'unlink_channel':
            MajorIncidentsService::unlinkChannel($conn, $ctx, $id);
            $out = [];
            break;
        // Stage 4
        case 'start_review':
            $out = ['review_id' => MajorIncidentsService::startReview($conn, $ctx, $id)];
            break;
        case 'save_review':
            MajorIncidentsService::saveReview($conn, $ctx, $id, array_intersect_key($in, ['answers' => 1, 'root_cause_known' => 1, 'root_cause' => 1, 'owner_analyst_id' => 1, 'due_date' => 1]));
            $out = [];
            break;
        case 'review_action':
            $out = ['task_id' => MajorIncidentsService::addReviewAction($conn, $ctx, $id, array_intersect_key($in, ['title' => 1, 'assigned_analyst_id' => 1, 'due_date' => 1]))];
            break;
        case 'review_problem':
            $out = ['problem_id' => MajorIncidentsService::openReviewProblem($conn, $ctx, $id)];
            break;
        case 'complete_review':
            MajorIncidentsService::completeReview($conn, $ctx, $id);
            $out = [];
            break;
        // Stage 5
        case 'dismiss_suggestion':
            MajorIncidentsService::dismissSuggestion($conn, $ctx, (int)($in['suggestion_id'] ?? 0));
            $out = [];
            break;
        case 'check_item':
            MajorIncidentsService::checkItem($conn, $ctx, $id, (int)($in['item_id'] ?? 0), !empty($in['done']));
            $out = [];
            break;
        case 'move_stage':
            $out = MajorIncidentsService::moveToStage($conn, $ctx, $id, (int)($in['stage_id'] ?? 0));
            break;
        default:
            throw new ServiceError('validation', 'invalid_field', 'Unknown action.');
    }
    echo json_encode(['success' => true] + $out);
} catch (ServiceError $e) {
    if ($e->kind === 'forbidden') http_response_code(403);
    elseif ($e->kind === 'not_found') http_response_code(404);
    echo json_encode(['success' => false, 'error' => $e->getMessage(), 'code' => $e->errorCode]);
} catch (Throwable $e) {
    error_log('api/major-incidents/incidents.php: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Something went wrong. Please try again.']);
}
