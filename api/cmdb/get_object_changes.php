<?php
/**
 * API: the changes a configuration item is linked to (GH #509) - upcoming and
 * recent, for the CI page's Changes list beside its tickets.
 *
 * GET ?id=N -> { success, ready, changes: [{id, title, status, is_closed, work_start_datetime, work_end_datetime}] }
 *
 * Gated like get_object.php (CMDB access, the CI's company). Each change is listed
 * only if the analyst may open Changes and see that change's company.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/rbac.php';
require_once '../../includes/tenancy.php';
header('Content-Type: application/json');
if (!isset($_SESSION['analyst_id'])) { echo json_encode(['success' => false, 'error' => 'Not authenticated']); exit; }
requireModuleAccessJson('cmdb');

try {
    $id = (int)($_GET['id'] ?? 0);
    $me = (int)$_SESSION['analyst_id'];
    $conn = connectToDatabase();
    if ($id <= 0 || !analystCanAccessCmdbObject($conn, $me, $id)) {
        echo json_encode(['success' => false, 'error' => 'Object not found']);
        exit;
    }
    if (!analystCanAccessModule($conn, $me, 'changes')) {
        echo json_encode(['success' => true, 'ready' => true, 'changes' => [], 'no_access' => true]);
        exit;
    }
    try { $conn->query("SELECT 1 FROM change_cmdb_objects LIMIT 0"); }
    catch (Throwable $e) { echo json_encode(['success' => true, 'ready' => false, 'changes' => []]); exit; }
    [$tSql, $tArgs] = activeTenantFilter($conn, $me, 'ch');
    $st = $conn->prepare(
        "SELECT ch.id, ch.title, cs.name AS status, COALESCE(cs.is_closed, 0) AS is_closed,
                ch.work_start_datetime, ch.work_end_datetime
           FROM change_cmdb_objects l
           JOIN changes ch ON ch.id = l.change_id
      LEFT JOIN change_statuses cs ON cs.id = ch.status_id
          WHERE l.cmdb_object_id = ?" . $tSql . "
          ORDER BY COALESCE(cs.is_closed, 0), COALESCE(ch.work_start_datetime, ch.created_datetime) DESC
          LIMIT 50");
    $st->execute(array_merge([$id], $tArgs));
    echo json_encode(['success' => true, 'ready' => true, 'changes' => $st->fetchAll(PDO::FETCH_ASSOC)]);
} catch (Throwable $e) {
    error_log('get_object_changes: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'The changes could not be read.']);
}
