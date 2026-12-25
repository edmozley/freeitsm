<?php
/**
 * API: Major incidents -> Settings (wiki Major-Incidents-Design, stage 1). The criteria and the
 * roles, each saved under the SAME capability as its tab (major-incidents/settings/manifest.php) -
 * the only way these are written; the manifest declares no setting_keys.
 *
 *   GET  ?action=all     criteria, roles (active and inactive)
 *   POST {action: save_criterion | save_role, item: {...}}  |  {action: move, kind: criterion|role, id, dir: -1|1}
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
requireModuleAccessJson('major-incidents');

try {
    $conn = connectToDatabase();
    if (!MajorIncidentsService::ready($conn)) {
        echo json_encode(['success' => false, 'error' => 'Run System -> Database Verification to set up Major incidents.', 'code' => 'schema_not_ready']);
        exit;
    }
    $ctx = ActorContext::fromSession($conn);

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $statuses = $conn->query("SELECT id, name, is_closed FROM ticket_statuses ORDER BY display_order, id")->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['success' => true, 'criteria' => MajorIncidentsService::criteria($conn), 'roles' => MajorIncidentsService::roles($conn),
                          'questions' => MajorIncidentsService::reviewQuestions($conn),
                          // Stage 5: the playbooks, their stages' steps (workflows), the priorities a playbook may set
                          'playbooks' => MajorIncidentsService::playbooks($conn), 'stage_steps' => MajorIncidentsService::stageSteps($conn),
                          'priorities' => $conn->query("SELECT id, name FROM ticket_priorities ORDER BY display_order, id")->fetchAll(PDO::FETCH_ASSOC),
                          'can_workflows' => analystCanAccessModule($conn, (int)$_SESSION['analyst_id'], 'workflow'),
                          // Stage 6: who may manage a major incident a signal declares by itself.
                          'analysts' => $conn->query("SELECT id, full_name AS name FROM analysts WHERE is_active = 1 ORDER BY full_name")->fetchAll(PDO::FETCH_ASSOC),
                          'general' => MajorIncidentsService::settings($conn),
                          'ticket_statuses' => array_map(function ($s) { return ['id' => (int)$s['id'], 'name' => $s['name'], 'is_closed' => (bool)(int)$s['is_closed']]; }, $statuses)]);
        exit;
    }

    csrfRequireWriteMethod();
    requireModuleWriteJson('major-incidents');
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $item = (array)($in['item'] ?? []);
    switch ($in['action'] ?? '') {
        case 'save_general':
            requireCapabilityJson(Cap::MAJOR_INCIDENTS_GENERAL, $conn);
            $out = ['general' => MajorIncidentsService::saveSettings($conn, $ctx, $item)];
            break;
        case 'save_criterion':
            requireCapabilityJson(Cap::MAJOR_INCIDENTS_CRITERIA, $conn);
            $out = ['id' => MajorIncidentsService::saveCriterion($conn, $ctx, $item)];
            break;
        case 'save_role':
            requireCapabilityJson(Cap::MAJOR_INCIDENTS_ROLES, $conn);
            $out = ['id' => MajorIncidentsService::saveRole($conn, $ctx, $item)];
            break;
        // Stage 5: playbooks
        case 'save_playbook':
            requireCapabilityJson(Cap::MAJOR_INCIDENTS_PLAYBOOKS, $conn);
            $out = ['id' => MajorIncidentsService::savePlaybook($conn, $ctx, $item)];
            break;
        case 'save_stage':
            requireCapabilityJson(Cap::MAJOR_INCIDENTS_PLAYBOOKS, $conn);
            $out = ['id' => MajorIncidentsService::saveStage($conn, $ctx, $item)];
            break;
        case 'move_stage':
            requireCapabilityJson(Cap::MAJOR_INCIDENTS_PLAYBOOKS, $conn);
            MajorIncidentsService::moveStage($conn, (int)($in['id'] ?? 0), (int)($in['dir'] ?? 1));
            $out = [];
            break;
        case 'add_step':
            requireCapabilityJson(Cap::MAJOR_INCIDENTS_PLAYBOOKS, $conn);
            $out = ['workflow_id' => MajorIncidentsService::addStageStep($conn, $ctx, (int)($in['stage_id'] ?? 0))];
            break;
        case 'save_question':
            // Stage 4: the review template.
            requireCapabilityJson(Cap::MAJOR_INCIDENTS_REVIEW, $conn);
            $out = ['id' => MajorIncidentsService::saveReviewQuestion($conn, $ctx, $item)];
            break;
        case 'move':
            $kind = in_array($in['kind'] ?? '', ['role', 'question'], true) ? $in['kind'] : 'criterion';
            if ($kind === 'role') requireCapabilityJson(Cap::MAJOR_INCIDENTS_ROLES, $conn);
            elseif ($kind === 'question') requireCapabilityJson(Cap::MAJOR_INCIDENTS_REVIEW, $conn);
            else requireCapabilityJson(Cap::MAJOR_INCIDENTS_CRITERIA, $conn);
            MajorIncidentsService::move($conn, $kind, (int)($in['id'] ?? 0), (int)($in['dir'] ?? 1));
            $out = [];
            break;
        default:
            throw new ServiceError('validation', 'invalid_field', 'Unknown action.');
    }
    echo json_encode(['success' => true] + $out);
} catch (ServiceError $e) {
    if ($e->kind === 'forbidden') http_response_code(403);
    echo json_encode(['success' => false, 'error' => $e->getMessage(), 'code' => $e->errorCode]);
} catch (Throwable $e) {
    error_log('api/major-incidents/settings.php: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Something went wrong. Please try again.']);
}
