<?php
/**
 * API: a configuration item's change history (GH #508).
 *
 * GET ?id=N -> { success, ready, history: [...] } - newest first, its own rows plus
 * the relationship rows stored on the other end (cmdbHistoryFor()). Gated like
 * get_object.php: a CI in a company this analyst cannot reach is "not found", and
 * the names of other CIs in the history go through the same check.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/rbac.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/cmdb_history.php';
header('Content-Type: application/json');
if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('cmdb');

try {
    $id = (int)($_GET['id'] ?? 0);
    $me = (int)$_SESSION['analyst_id'];
    $conn = connectToDatabase();
    if ($id <= 0 || !analystCanAccessCmdbObject($conn, $me, $id)) {
        echo json_encode(['success' => false, 'error' => 'Object not found']);
        exit;
    }
    echo json_encode(['success' => true, 'ready' => cmdbHistoryReady($conn),
        'history' => cmdbHistoryFor($conn, $id, fn(int $other) => analystCanAccessCmdbObject($conn, $me, $other))]);
} catch (Throwable $e) {
    error_log('get_object_history: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'The history could not be read.']);
}
