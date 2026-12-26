<?php
/**
 * API: Submit a filled-in form.
 * Thin UI adapter over FormsService (which fires the form.submitted workflow).
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/services/forms.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/form_files.php';   // #625: files on a File question

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('forms');
requireModuleWriteJson('forms');   // Read only access (#180) changes nothing here

$fileDocs = [];
try {
    $conn = connectToDatabase();
    // JSON, or a multipart post (#625) carrying the same JSON in 'payload' plus files[<field>][].
    // The files are checked and stored first, so a refused one refuses the whole submit.
    [$input, $fileDocs] = formFilesRequest($conn, 0, (int)$_SESSION['analyst_id'], getActiveTenantId($conn, (int)$_SESSION['analyst_id']) ?: null);
    if (!$input) {
        echo json_encode(['success' => false, 'error' => 'Invalid JSON']);
        exit;
    }
    $formId = (int)($input['form_id'] ?? 0);
    $data = (isset($input['data']) && is_array($input['data'])) ? $input['data'] : [];
    $submissionId = FormsService::submitForm($conn, ActorContext::fromSession($conn), $formId, $data, null, $fileDocs ? ['file_docs' => $fileDocs] : []);
    echo json_encode(['success' => true, 'submission_id' => $submissionId, 'message' => 'Form submitted']);
} catch (Exception $e) {
    if ($fileDocs && isset($conn)) formFilesDiscard($conn, $fileDocs);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
