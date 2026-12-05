<?php
/**
 * API: Tasks - clone a task (GH #441).
 *
 * POST { task_id: N } -> { success, id, subtasks }
 *
 * A fresh copy, with its subtasks, linked "cloned from" the original. What is and is
 * not copied: TasksService::cloneTask().
 */
session_start(['read_and_close' => true]);
require_once __DIR__ . '/../../includes/service_context.php';   // ServiceError (GH #288)
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/services/tasks.php';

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
    $r = TasksService::cloneTask($conn, $ctx, (int)($in['task_id'] ?? 0));
    echo json_encode(['success' => true] + $r);
} catch (ServiceError $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage(), 'code' => $e->errorCode]);
} catch (Throwable $e) {
    error_log('[api/tasks/clone] ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'The task could not be cloned.']);
}
