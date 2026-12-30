<?php
/**
 * API: Export a form as a file, to import on another install (GH #672).
 * Thin UI adapter over FormsService::exportForm(). GET ?id=N -> the form as a .json
 * download. Nothing is written, so it is a GET a plain link can follow.
 * Needs "Design forms", like Duplicate: the file is the form's whole design.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/services/forms.php';

if (!isset($_SESSION['analyst_id'])) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('forms');
require_once '../../includes/rbac.php';
requireActionJson(Cap::FORMS_DESIGN);   // designing - #180

try {
    $conn = connectToDatabase();
    $file = FormsService::exportForm($conn, ActorContext::fromSession($conn), (int)($_GET['id'] ?? 0));

    // A name the person recognises, from letters and digits only - never the raw title,
    // which could hold quotes or path characters inside a header.
    $slug = strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '-', $file['form']['title']), '-'));
    $name = 'form-' . ($slug !== '' ? substr($slug, 0, 60) : 'export') . '.json';

    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    echo json_encode($file, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (ServiceError $e) {
    http_response_code($e->httpStatus ?? 400);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Exception $e) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
