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
 *        {action: close, id, how: resolved|stood_down, note}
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
        echo json_encode(['success' => true,
            'major_incident' => MajorIncidentsService::forTicket($conn, $ctx, (int)($_GET['ticket_id'] ?? 0)),
            'can_declare' => MajorIncidentsService::canDeclare($conn, $analystId)]);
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
            case 'dashboard':
                $out = ['numbers' => MajorIncidentsService::dashboard($conn, $analystId),
                        'active' => MajorIncidentsService::listFor($conn, $analystId, ['status' => 'active'], 50),
                        'recent' => MajorIncidentsService::listFor($conn, $analystId, ['status' => 'closed'], 10),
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
                        'can_declare' => MajorIncidentsService::canDeclare($conn, $analystId)];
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
            MajorIncidentsService::close($conn, $ctx, $id, (string)($in['how'] ?? ''), (string)($in['note'] ?? ''));
            $out = [];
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
