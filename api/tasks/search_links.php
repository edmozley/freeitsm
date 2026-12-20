<?php
/**
 * API: Tasks — Search tickets/changes (and tasks, GH #442) for linking
 * GET ?type=ticket|change|task&q=searchterm   (task: &exclude=N leaves the open task out)
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/tenancy.php';

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('tasks');

$type = $_GET['type'] ?? '';
$q = trim($_GET['q'] ?? '');

if (!$type || !$q) {
    echo json_encode(['success' => true, 'results' => []]);
    exit;
}

try {
    $conn = connectToDatabase();
    $searchTerm = '%' . $q . '%';

    $analystId = (int) $_SESSION['analyst_id'];

    // ⚠️ This picker searched EVERY ticket and change on the install, unscoped, so
    // an analyst with access to one company could read another company's ticket
    // numbers and subjects simply by typing into it. Both branches now carry the
    // same company filter the rest of the application uses, and both return
    // ['', []] on a single-company install so nothing changes there.
    //
    // Deleted tickets were also being offered — `deleted_datetime` was never
    // consulted, so a task could be linked to a ticket already in the bin.
    if ($type === 'ticket') {
        [$tenantSql, $tenantParams] = ticketScopeFilter($conn, $analystId, 't');
        $stmt = $conn->prepare(
            "SELECT t.id, t.ticket_number, t.subject
             FROM tickets t
             WHERE (t.ticket_number LIKE ? OR t.subject LIKE ?)
               AND t.deleted_datetime IS NULL
               $tenantSql
             ORDER BY t.created_datetime DESC
             LIMIT 10"
        );
        $stmt->execute(array_merge([$searchTerm, $searchTerm], $tenantParams));
    } elseif ($type === 'change') {
        [$tenantSql, $tenantParams] = activeTenantFilter($conn, $analystId, 'c');
        $stmt = $conn->prepare(
            "SELECT c.id, c.title
             FROM changes c
             WHERE c.title LIKE ?
               $tenantSql
             ORDER BY c.created_datetime DESC
             LIMIT 10"
        );
        $stmt->execute(array_merge([$searchTerm], $tenantParams));
    } elseif ($type === 'task') {
        // GH #442: the follow-up picker - find a task by its number (TASK-12 or 12) or its
        // title, instead of having to know the number. The board's own company scope.
        $exclude = (int)($_GET['exclude'] ?? 0);
        $num = preg_match('/^(?:task-?)?(\d+)$/i', $q, $m) ? (int)$m[1] : 0;
        [$tenantSql, $tenantParams] = activeTenantReadFilter($conn, $analystId, 't');
        // GH #585: a members-only project's tasks, when Projects -> Settings limits them to its team.
        require_once '../../includes/projects/task_visibility.php';
        [$visSql, $visParams] = taskVisibleSql($conn, (int)$analystId, 't');
        $tenantSql .= $visSql;
        $tenantParams = array_merge($tenantParams, $visParams);
        $stmt = $conn->prepare(
            "SELECT t.id, t.title, ts.name AS status
             FROM tasks t
             LEFT JOIN task_statuses ts ON ts.id = t.status_id
             WHERE (t.id = ? OR t.title LIKE ?)
               AND t.id <> ?
               $tenantSql
             ORDER BY (t.id = ?) DESC, t.created_datetime DESC
             LIMIT 10"
        );
        $stmt->execute(array_merge([$num, $searchTerm, $exclude], $tenantParams, [$num]));
    } else {
        echo json_encode(['success' => true, 'results' => []]);
        exit;
    }

    echo json_encode(['success' => true, 'results' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
