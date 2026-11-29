<?php
/**
 * API: Tasks - archive done tasks, or bring them back (GH #442).
 *
 * POST { action: archive, task_ids: [N, ...] } -> { archived, skipped }
 * POST { action: restore, task_id: N }
 *
 * Listing archived tasks is a read, so it is list.php?archived=only. The rules live in
 * includes/task_archive.php.
 */
session_start(['read_and_close' => true]);
require_once __DIR__ . '/../../includes/service_context.php';   // ServiceError (GH #288)
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/task_archive.php';

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('tasks');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'POST only']);
    exit;
}
requireModuleWriteJson('tasks');

try {
    $conn = connectToDatabase();
    $ctx  = ActorContext::fromSession($conn);
    $in   = json_decode(file_get_contents('php://input'), true) ?: [];
    switch ((string)($in['action'] ?? '')) {
        case 'archive':
            $r = taskArchive($conn, $ctx, is_array($in['task_ids'] ?? null) ? $in['task_ids'] : []);
            echo json_encode(['success' => true] + $r);
            break;
        case 'restore':
            taskRestore($conn, $ctx, (int)($in['task_id'] ?? 0));
            echo json_encode(['success' => true]);
            break;
        default:
            throw new ServiceError('validation', 'invalid_field', 'Unknown action.');
    }
} catch (ServiceError $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage(), 'code' => $e->errorCode]);
} catch (Throwable $e) {
    error_log('[api/tasks/archive] ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'The tasks could not be archived.']);
}
