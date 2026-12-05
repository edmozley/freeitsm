<?php
/**
 * API: links between tasks (GH #441).
 *
 * GET  ?task_id=N                          -> { success, ready, links: [{key, kind, other: {id, title, status, is_closed}}] }
 * POST { task_id, other_task_id, kind }    -> link (kind: relates, duplicates, duplicated, cloned_from, cloned_to,
 *                                             causes, caused_by, waits_for, blocks - read from task_id)
 * POST { task_id, action: 'remove', key }  -> unlink (key from the list: dep:N or link:N)
 *
 * The rules are in includes/tasks/links.php. Read only access to Tasks (#181) refuses changes.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/service_context.php';
require_once '../../includes/tasks/links.php';

header('Content-Type: application/json');
if (!isset($_SESSION['analyst_id'])) { echo json_encode(['success' => false, 'error' => 'Not authenticated']); exit; }
requireModuleAccessJson('tasks');

try {
    $conn = connectToDatabase();
    $me = (int)$_SESSION['analyst_id'];
    $post = $_SERVER['REQUEST_METHOD'] === 'POST';
    $in = $post ? (json_decode(file_get_contents('php://input'), true) ?: []) : $_GET;
    $taskId = (int)($in['task_id'] ?? 0);
    if ($taskId <= 0 || !analystCanAccessTask($conn, $me, $taskId)) { echo json_encode(['success' => false, 'error' => 'Task not found']); exit; }
    if ($post) {
        requireModuleWriteJson('tasks');
        $ctx = ActorContext::fromSession($conn);
        if (($in['action'] ?? '') === 'remove') taskLinkRemove($conn, $ctx, $taskId, (string)($in['key'] ?? ''));
        else taskLinkAdd($conn, $ctx, $taskId, (int)($in['other_task_id'] ?? 0), (string)($in['kind'] ?? ''));
    }
    echo json_encode(['success' => true, 'ready' => taskLinksReady($conn), 'links' => taskLinksFor($conn, $taskId, $me)]);
} catch (ServiceError $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('task links: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'The links could not be saved.']);
}
