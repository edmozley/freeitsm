<?php
/**
 * API Endpoint: edit or delete one of a ticket's notes or sent replies (GH #626).
 * Thin UI adapter over TicketEntries (includes/ticket_entries.php), which holds every
 * rule: who may (the two Tickets permissions), what (notes; outbound messages only),
 * and what a delete removes.
 *
 * POST JSON {action: 'get'|'edit'|'delete', ticket_id, kind: 'note'|'reply', id, text?}
 * 'get' returns the text as stored, for the edit box.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/ticket_entries.php';

header('Content-Type: application/json');
if (!isset($_SESSION['analyst_id'])) { echo json_encode(['success' => false, 'error' => 'Not authenticated']); exit; }
requireModuleAccessJson('tickets');
requireModuleWriteJson('tickets');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['success' => false, 'error' => 'POST only']); exit; }

try {
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $action   = (string)($in['action'] ?? '');
    $ticketId = (int)($in['ticket_id'] ?? 0);
    $kind     = (string)($in['kind'] ?? '');
    $id       = (int)($in['id'] ?? 0);
    if ($ticketId <= 0 || $id <= 0) throw new Exception('Ticket and entry are required');

    $conn = connectToDatabase();
    $ctx  = ActorContext::fromSession($conn);
    if ($action === 'get') {
        echo json_encode(['success' => true] + TicketEntries::text($conn, $ctx, $ticketId, $kind, $id));
    } elseif ($action === 'edit') {
        $out = TicketEntries::edit($conn, $ctx, $ticketId, $kind, $id, (string)($in['text'] ?? ''));
        echo json_encode(['success' => true, 'entry' => $out]);
    } elseif ($action === 'delete') {
        TicketEntries::delete($conn, $ctx, $ticketId, $kind, $id);
        echo json_encode(['success' => true]);
    } else {
        throw new Exception('Unknown action');
    }
} catch (ServiceError $e) {
    http_response_code(serviceErrorHttpStatus($e->kind));
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
