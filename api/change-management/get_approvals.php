<?php
/**
 * API Endpoint: Get changes pending approval
 * Filters: all, requested (by me), assigned (to me as approver), cab (my CAB reviews)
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
requireModuleAccessJson('changes');

$analystId = (int)$_SESSION['analyst_id'];
$filter = $_GET['filter'] ?? 'all';

try {
    $conn = connectToDatabase();
    // TRAP: every query here reads changes, so every one carries the company filter -
    // the same activeTenantReadFilter() as list.php. A query added without it shows
    // another company's changes (or their counts) to an analyst who cannot open them.
    [$tenantSql, $tenantParams] = activeTenantReadFilter($conn, $analystId, 'c');

    // Changes awaiting approval: by the status's STAGE, never its name, so renaming
    // Pending Approval does not empty this page (includes/changes/approvals.php).
    $changeJoins = "LEFT JOIN change_types      ct ON ct.id = c.change_type_id
                    LEFT JOIN change_statuses   cs ON cs.id = c.status_id
                    LEFT JOIN change_priorities cp ON cp.id = c.priority_id
                    LEFT JOIN change_impacts    ci ON ci.id = c.impact_id";

    if ($filter === 'cab') {
        // CAB filter: changes where current user is a CAB member with pending vote
        $sql = "SELECT
                    c.id,
                    c.title,
                    ct.name AS change_type,
                    cs.name AS status,
                    cp.name AS priority,
                    ci.name AS impact,
                    c.cab_required,
                    c.work_start_datetime,
                    c.created_datetime,
                    assigned.full_name as assigned_to_name,
                    requester.full_name as requester_name,
                    approver.full_name as approver_name
                FROM changes c
                INNER JOIN change_cab_members m ON m.change_id = c.id AND m.analyst_id = ? AND m.vote IS NULL
                {$changeJoins}
                LEFT JOIN analysts assigned ON c.assigned_to_id = assigned.id
                LEFT JOIN analysts requester ON c.requester_id = requester.id
                LEFT JOIN analysts approver ON c.approver_id = approver.id
                WHERE cs.stage = 'awaiting'" . $tenantSql . "
                ORDER BY c.created_datetime DESC";
        $params = array_merge([$analystId], $tenantParams);
    } else {
        $sql = "SELECT
                    c.id,
                    c.title,
                    ct.name AS change_type,
                    cs.name AS status,
                    cp.name AS priority,
                    ci.name AS impact,
                    c.cab_required,
                    c.work_start_datetime,
                    c.created_datetime,
                    assigned.full_name as assigned_to_name,
                    requester.full_name as requester_name,
                    approver.full_name as approver_name
                FROM changes c
                {$changeJoins}
                LEFT JOIN analysts assigned ON c.assigned_to_id = assigned.id
                LEFT JOIN analysts requester ON c.requester_id = requester.id
                LEFT JOIN analysts approver ON c.approver_id = approver.id
                WHERE cs.stage = 'awaiting'" . $tenantSql;

        $params = $tenantParams;

        if ($filter === 'requested') {
            $sql .= " AND c.requester_id = ?";
            $params[] = $analystId;
        } elseif ($filter === 'assigned') {
            $sql .= " AND c.approver_id = ?";
            $params[] = $analystId;
        }

        $sql .= " ORDER BY c.created_datetime DESC";
    }

    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    $changes = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Enrich changes that have CAB with progress info
    foreach ($changes as &$ch) {
        if ($ch['cab_required']) {
            $progSql = "SELECT
                            COUNT(CASE WHEN is_required = 1 THEN 1 END) as required_total,
                            COUNT(CASE WHEN is_required = 1 AND vote = 'Approve' THEN 1 END) as required_approved
                        FROM change_cab_members WHERE change_id = ?";
            $progStmt = $conn->prepare($progSql);
            $progStmt->execute([$ch['id']]);
            $ch['cab_progress'] = $progStmt->fetch(PDO::FETCH_ASSOC);
        }
    }
    unset($ch);

    // Get counts for all filters
    $countSql = "SELECT
                    COUNT(*) as cnt_all,
                    SUM(CASE WHEN c.requester_id = ? THEN 1 ELSE 0 END) as cnt_requested,
                    SUM(CASE WHEN c.approver_id = ? THEN 1 ELSE 0 END) as cnt_assigned
                 FROM changes c
                 LEFT JOIN change_statuses cs ON cs.id = c.status_id
                 WHERE cs.stage = 'awaiting'" . $tenantSql;
    $countStmt = $conn->prepare($countSql);
    $countStmt->execute(array_merge([$analystId, $analystId], $tenantParams));
    $countRow = $countStmt->fetch(PDO::FETCH_ASSOC);

    // CAB count: changes where current user is a CAB member with pending vote
    $cabCountSql = "SELECT COUNT(*) FROM change_cab_members m
                    INNER JOIN changes c ON c.id = m.change_id
                    LEFT JOIN change_statuses cs ON cs.id = c.status_id
                    WHERE m.analyst_id = ? AND m.vote IS NULL AND cs.stage = 'awaiting'" . $tenantSql;
    $cabCountStmt = $conn->prepare($cabCountSql);
    $cabCountStmt->execute(array_merge([$analystId], $tenantParams));
    $cabCount = (int)$cabCountStmt->fetchColumn();

    echo json_encode([
        'success' => true,
        'changes' => $changes,
        'counts' => [
            'all'       => (int)($countRow['cnt_all'] ?? 0),
            'requested' => (int)($countRow['cnt_requested'] ?? 0),
            'assigned'  => (int)($countRow['cnt_assigned'] ?? 0),
            'cab'       => $cabCount
        ]
    ]);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
?>
