<?php
/**
 * Self-service: purchase order approvals for PEOPLE (7.0.0, PO stage 2).
 *
 * A PO step can be decided by the PO's Requested by person's manager, or by the owner
 * (or deputy) of its cost centre - people, not staff. They decide on the portal's
 * Approvals page, beside catalogue requests (decision 4: one list, each module feeds it).
 *
 * GET                                  -> { success, items: [...] }   the POs waiting on me
 * GET  action=download&id&item         the PO's document - only with Settings -> Approvals ->
 *                                      "People approving on the portal can download the
 *                                      documents" on, and only while the PO waits on me
 * POST { action: 'decide', id, decision: approved|returned|rejected, typed_name, comment }
 *
 * ⚠️ The person comes from the session only, and PurchaseOrdersService asks the approval
 * engine - of the PO's CURRENT step, right then - whether this person may decide it. An id
 * sent here grants nothing. The address recorded on the sign-off is the connection's own
 * (REMOTE_ADDR), never a header.
 *
 * @wiki Purchase-Orders-Approvals-Developer-Guide
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/services/purchase_orders.php';

header('Content-Type: application/json');

if (!isset($_SESSION['ss_user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
$userId = (int)$_SESSION['ss_user_id'];

try {
    $conn = connectToDatabase();
    $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    requireModuleOnJson($conn, 'purchase-orders');   // the module switched off install-wide: nothing here

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && ($_GET['action'] ?? '') === 'download') {
        $v = PurchaseOrdersService::portalDocumentVersion($conn, $userId, (int)($_GET['id'] ?? 0), (int)($_GET['item'] ?? 0));
        require_once '../../includes/files/acl.php';
        require_once '../../includes/files/audit.php';
        require_once '../../includes/files/storage.php';
        $size = (int)$v['size_bytes'];
        $who = (string)($_SESSION['ss_user_name'] ?? '');
        while (ob_get_level()) ob_end_clean();
        $begin = function () use ($conn, $userId, $who, $v, $size) {
            // On the Files audit trail like any download, as the portal person.
            filesAudit($conn, 0, 'download', ['folder_id' => (int)$v['folder_id'], 'item_id' => (int)$v['item_id'], 'version_id' => (int)$v['id'],
                                              'item_name' => $v['name'], 'actor_name' => $who !== '' ? $who . ' (portal)' : 'Portal person #' . $userId],
                       ['version' => (int)$v['version_no'], 'size' => $size, 'via' => 'portal-po-approval', 'portal_user_id' => $userId]);
            $safe = str_replace(['"', "\r", "\n"], '', $v['name']) ?: 'file';
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="' . $safe . '"');
            header('X-Content-Type-Options: nosniff');
            header('Content-Length: ' . $size);
        };
        $status = $size === 0 ? ($begin() ?? 0) : filesServeBytes($conn, $v, 0, $size - 1, $begin);
        if ($status === 404 || $status === 410 || $status === 503) { http_response_code($status === 503 ? 503 : 410); echo 'The stored copy of this file could not be read.'; }
        exit;
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        echo json_encode(['success' => true, 'items' => PurchaseOrdersService::portalApprovals($conn, $userId)]);
        exit;
    }

    csrfRequireWriteMethod();
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    if (($in['action'] ?? '') !== 'decide') {
        echo json_encode(['success' => false, 'error' => 'Unknown action']);
        exit;
    }
    $r = PurchaseOrdersService::decideApprovalAsPerson($conn, $userId, (int)($in['id'] ?? 0),
        (string)($in['decision'] ?? ''), (string)($in['typed_name'] ?? ''), (string)($in['comment'] ?? ''),
        substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45));
    echo json_encode(['success' => true, 'result' => $r['result']]);
} catch (ServiceError $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('self-service po approvals: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Something went wrong. It has been logged.']);
}
