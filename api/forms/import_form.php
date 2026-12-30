<?php
/**
 * API: Import a form from an exported file (GH #672).
 * Thin UI adapter over FormsService::importForm(). POST the file's JSON as the body ->
 * { id, title, left_out }. Always a NEW form, not in the catalogue until published.
 * left_out lists what the file could not carry (approvals, audience...) as codes the
 * page translates, so the person knows what to set again.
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

/* A form with a few pictures is well under this (each picture is at most 4 MB, and
   base64 adds a third). Checked before decoding, so a huge body costs nothing. */
const FORM_IMPORT_MAX_BYTES = 25 * 1024 * 1024;

try {
    $raw = file_get_contents('php://input', false, null, 0, FORM_IMPORT_MAX_BYTES + 1);
    if ($raw === false || $raw === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'No file was sent.']);
        exit;
    }
    if (strlen($raw) > FORM_IMPORT_MAX_BYTES) {
        http_response_code(413);
        echo json_encode(['success' => false, 'error' => 'That file is larger than 25 MB.']);
        exit;
    }
    $file = json_decode($raw, true);
    $conn = connectToDatabase();
    $res = FormsService::importForm($conn, ActorContext::fromSession($conn), $file);
    echo json_encode(['success' => true, 'id' => $res['id'], 'title' => $res['title'], 'left_out' => $res['left_out']]);
} catch (ServiceError $e) {
    http_response_code($e->httpStatus ?? 400);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
