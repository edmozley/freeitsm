<?php
/**
 * API Endpoint: list mailboxes an analyst can SEND a reply FROM for the company
 * they're currently working in. Used by the New Ticket modal and, with
 * ?ticket_id=N (GH #677), by the reply dialog's From picker for a ticket that
 * has no original mailbox. The ticket's company and access are checked first.
 *
 * "Relevant" = active + authenticated mailboxes that are either pinned to the
 * active company OR shared intake (tenant_id IS NULL, which serves everyone).
 * At N=1 there's no company concept, so it's simply all active+authenticated
 * mailboxes. (Kept separate from get_mailboxes.php, which the inbound poll uses
 * and which must return every mailbox.)
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/ticket_mailbox.php';   // GH #677: shared sender rules and ticket scope

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('tickets');

try {
    $conn = connectToDatabase();
    $analystId = (int)$_SESSION['analyst_id'];
    $multi     = isMultiTenant($conn);
    $tenantId  = getActiveTenantId($conn, $analystId);
    $originalMailboxId = null;

    // GH #677: a reply picker follows the TICKET's company and reports whether
    // an original sender already exists. Ticket access is checked before any
    // mailbox metadata is returned; tenant_id never overrides a supplied ticket.
    if (isset($_GET['ticket_id']) && $_GET['ticket_id'] !== '') {
        $ticketId = (int)$_GET['ticket_id'];
        if ($ticketId <= 0 || !analystCanAccessTicket($conn, $analystId, $ticketId)) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Ticket not found']);
            exit;
        }
        $scope = ticketMailboxScope($conn, $ticketId);
        if ($scope === null) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Ticket not found']);
            exit;
        }
        $multi = $scope['multi'];
        $tenantId = $scope['tenant_id'];
        $original = ticketMailboxOriginal($conn, $ticketId);
        $originalMailboxId = $original ? (int)$original['id'] : null;
    // GH #218: ?tenant_id= - the company chosen on New ticket in the all-companies
    // view, so the list follows the chosen company, not the board's. Only a company
    // this analyst can reach; anything else keeps the active one.
    } elseif (!empty($_GET['tenant_id']) && analystCanAccessTenant($conn, $analystId, (int)$_GET['tenant_id'])) {
        $tenantId = (int)$_GET['tenant_id'];
    }

    $tenantName = null;
    if ($multi) {
        $ts = $conn->prepare("SELECT name FROM tenants WHERE id = ?");
        $ts->execute([$tenantId]);
        $tenantName = $ts->fetchColumn() ?: null;
    }

    // Only active, sendable mailboxes for this company/shared intake. The shared
    // helper keeps this list and send_email.php's server-side check identical.
    $rows = ticketSendableMailboxRows($conn, $tenantId, $multi);
    $mailboxes = array_map(function ($r) {
        return [
            'id'        => (int)$r['id'],
            'name'      => $r['name'],
            'tenant_id' => $r['tenant_id'] === null ? null : (int)$r['tenant_id'],
            'pinned'    => $r['tenant_id'] !== null,   // pinned to a company vs shared intake
        ];
    }, $rows);

    echo json_encode([
        'success'      => true,
        'multi_tenant' => $multi,
        'tenant_id'    => $tenantId,
        'tenant_name'  => $tenantName,
        'original_mailbox_id' => $originalMailboxId,   // GH #677: null means the reply picker may choose
        'mailboxes'    => $mailboxes,
    ]);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
