<?php
/**
 * API: Duplicate a form into a new, separate form (GH #597).
 * Thin UI adapter over FormsService::duplicateForm() - the same copy a new version uses
 * (questions, layout, conditions, approvals, actions, audience, catalogue card), but its
 * own chain, not in the catalogue until published, and in no collection.
 * POST { form_id, title? } -> { id, title }.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/services/forms.php';

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('forms');
requireModuleWriteJson('forms');   // Read only access (#180) changes nothing here
require_once '../../includes/rbac.php';
requireActionJson(Cap::FORMS_DESIGN);   // designing - #180

try {
    $conn = connectToDatabase();
    $data = json_decode(file_get_contents('php://input'), true) ?: [];
    $formId = isset($data['form_id']) ? (int)$data['form_id'] : 0;
    $title = isset($data['title']) && is_string($data['title']) ? $data['title'] : null;
    $res = FormsService::duplicateForm($conn, ActorContext::fromSession($conn), $formId, $title);
    echo json_encode(['success' => true, 'id' => $res['id'], 'title' => $res['title']]);
} catch (ServiceError $e) {
    http_response_code($e->httpStatus ?? 400);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
