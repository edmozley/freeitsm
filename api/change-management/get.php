<?php
/**
 * API Endpoint: Get single change by ID with attachments and comments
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

$changeId = (int)($_GET['id'] ?? 0);

if (!$changeId) {
    echo json_encode(['success' => false, 'error' => 'Change ID required']);
    exit;
}

try {
    $conn = connectToDatabase();

    // Company isolation: a change outside the analyst's scope is "not found".
    if (!analystCanAccessChange($conn, (int)$_SESSION['analyst_id'], $changeId)) {
        echo json_encode(['success' => false, 'error' => 'Change not found']);
        exit;
    }

    $sql = "SELECT
                c.*,
                ct.name AS change_type,
                cs.name AS status,
                cs.stage AS status_stage,
                cs.is_closed AS status_is_closed,
                cp.name AS priority,
                ci.name AS impact,
                requester.full_name as requester_name,
                assigned.full_name as assigned_to_name,
                approver.full_name as approver_name,
                creator.full_name as created_by_name,
                cat.name as category_name
            FROM changes c
            LEFT JOIN change_types      ct ON ct.id = c.change_type_id
            LEFT JOIN change_statuses   cs ON cs.id = c.status_id
            LEFT JOIN change_priorities cp ON cp.id = c.priority_id
            LEFT JOIN change_impacts    ci ON ci.id = c.impact_id
            LEFT JOIN analysts requester ON c.requester_id = requester.id
            LEFT JOIN analysts assigned ON c.assigned_to_id = assigned.id
            LEFT JOIN analysts approver ON c.approver_id = approver.id
            LEFT JOIN analysts creator ON c.created_by_id = creator.id
            LEFT JOIN change_categories cat ON c.category_id = cat.id
            WHERE c.id = ?";

    $stmt = $conn->prepare($sql);
    $stmt->execute([$changeId]);
    $change = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$change) {
        echo json_encode(['success' => false, 'error' => 'Change not found']);
        exit;
    }

    // Get attachments
    $attSql = "SELECT id, file_name, file_size, file_type, uploaded_datetime
               FROM change_attachments
               WHERE change_id = ?
               ORDER BY uploaded_datetime DESC";
    $attStmt = $conn->prepare($attSql);
    $attStmt->execute([$changeId]);
    $change['attachments'] = $attStmt->fetchAll(PDO::FETCH_ASSOC);

    // Get comments
    $commentSql = "SELECT c.id, c.analyst_id, c.comment_text, c.is_internal, c.created_datetime,
                          a.full_name as analyst_name
                   FROM change_comments c
                   LEFT JOIN analysts a ON c.analyst_id = a.id
                   WHERE c.change_id = ?
                   ORDER BY c.created_datetime DESC
                   LIMIT 100";
    $commentStmt = $conn->prepare($commentSql);
    $commentStmt->execute([$changeId]);
    $change['comments'] = $commentStmt->fetchAll(PDO::FETCH_ASSOC);

    // Linked tickets - any type, not only incidents (GH #245); the key stays 'incidents'
    // because the screen and older callers read it. Degrades to [] if the table isn't present yet.
    $change['incidents'] = [];
    try {
        // Only tickets of the analyst's departments (includes/ticket_department_scope.php).
        require_once __DIR__ . '/../../includes/ticket_department_scope.php';
        [$dSql, $dParams] = ticketDepartmentScopeSql($conn, (int)$_SESSION['analyst_id'], 't');
        $incSql = "SELECT t.id, t.ticket_number, t.subject, ts.name AS status, tt.name AS ticket_type
                   FROM change_tickets ct
                   JOIN tickets t ON t.id = ct.ticket_id
                   LEFT JOIN ticket_statuses ts ON ts.id = t.status_id
                   LEFT JOIN ticket_types tt ON tt.id = t.ticket_type_id
                   WHERE ct.change_id = ? AND t.deleted_datetime IS NULL" . $dSql . "
                   ORDER BY t.created_datetime DESC";
        $incStmt = $conn->prepare($incSql);
        $incStmt->execute(array_merge([$changeId], $dParams));
        $change['incidents'] = $incStmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) { /* change_tickets not created yet */ }

    // Planned maintenance announced on Service Status; null without Service Status,
    // and then the page draws no section.
    require_once __DIR__ . '/../../includes/services/changes.php';
    $change['announcements'] = ChangesService::announcements($conn, (int)$_SESSION['analyst_id'], $changeId);

    // Get CAB members
    $cabSql = "SELECT m.id, m.analyst_id, m.is_required, m.vote, m.vote_comment,
                      m.vote_datetime, m.added_by_id, m.added_datetime,
                      a.full_name as analyst_name, adder.full_name as added_by_name
               FROM change_cab_members m
               LEFT JOIN analysts a ON m.analyst_id = a.id
               LEFT JOIN analysts adder ON m.added_by_id = adder.id
               WHERE m.change_id = ?
               ORDER BY m.is_required DESC, a.full_name ASC";
    $cabStmt = $conn->prepare($cabSql);
    $cabStmt->execute([$changeId]);
    $change['cab_members'] = $cabStmt->fetchAll(PDO::FETCH_ASSOC);

    // The approval record (#180): the current round with the version the page must send
    // back with a vote, every round with its votes, and the rules that decide what the
    // page offers. The rules here are comfort; ChangesService enforces them.
    require_once '../../includes/changes/approvals.php';
    require_once '../../includes/rbac.php';
    $cfg = changeApprovalSettings($conn);
    $rawStmt = $conn->prepare("SELECT * FROM changes WHERE id = ?");
    $rawStmt->execute([$changeId]);
    $change['approval']        = changeApprovalLiveState($conn, $rawStmt->fetch(PDO::FETCH_ASSOC), $cfg);
    $change['approval_rounds'] = changeApprovalRounds($conn, $changeId);
    $rawStmt->execute([$changeId]);
    $rawRow = $rawStmt->fetch(PDO::FETCH_ASSOC);
    $isAdmin = (int)$conn->query("SELECT is_admin FROM analysts WHERE id = " . (int)$_SESSION['analyst_id'])->fetchColumn() === 1;
    $change['approval_rules']  = [
        'mode'             => $cfg['mode'],
        'edit_withdraws'   => $cfg['edit_withdraws'],
        'stale_refused'    => $cfg['stale_refused'],
        'delete_refused'   => $cfg['delete_refused'] && changeApprovalHasHistory($conn, $changeId),
        // Enforce: the approval set-up is fixed once submitted (the editor shows it read-only).
        'setup_locked'     => $cfg['enforce'] && $change['status_stage'] !== 'draft' && $change['status_stage'] !== null,
        'override_allowed' => $cfg['override'] && $isAdmin,
        'can_choose_approvers' => analystMayAct($conn, (int)$_SESSION['analyst_id'], Cap::CHANGES_CHOOSE_APPROVERS),
        'material'         => $cfg['material'],
    ];
    // Raised from a template (#180 §8): which version, its scope, and whether it would
    // pre-authorise the change now - with the reason when it would not.
    $change['template'] = null;
    if (!empty($rawRow['template_version_id'])) {
        require_once '../../includes/changes/templates.php';
        $tv = ChangeTemplates::version($conn, (int)$rawRow['template_version_id']);
        if ($tv) {
            $chk = ChangeTemplates::check($conn, $rawRow, $cfg, (int)$_SESSION['analyst_id']);
            $change['template'] = [
                'version_id' => (int)$tv['id'], 'version_no' => (int)$tv['version_no'], 'name' => $tv['template_name'],
                'scope_use'  => $tv['content']['scope_use'] ?? null, 'scope_not' => $tv['content']['scope_not'] ?? null,
                'check'      => ['ok' => $chk['ok'], 'reason' => $chk['reason'], 'changed_fields' => $chk['changed_fields'] ?? []],
            ];
        }
    }
    // The statuses the guard would accept from here (comfort: the guard enforces it).
    $change['allowed_status_ids'] = changeApprovalAllowedStatuses($conn, $rawRow, $cfg);

    echo json_encode([
        'success' => true,
        'change' => $change
    ]);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
?>
