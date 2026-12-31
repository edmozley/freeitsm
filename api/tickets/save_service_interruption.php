<?php
/**
 * API Endpoint: record or correct one service interruption milestone on a ticket (GH #653).
 * Thin adapter over TicketServiceInterruption::record(), which holds every rule (the order
 * of the times, a reason for a correction, the history row, the audit line).
 *
 * POST JSON {ticket_id, interval_id (null = another interruption), milestone
 *            (impact_started | restored | technical_done), value (ISO 8601 UTC, or null to clear),
 *            tz, note, reason}
 * Answers what get_service_interruption.php answers, so the screen redraws from one reply.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/services/ticket_service_interruption.php';

// Changes data: never on a GET, which a link on another site can send (csrf.php).
csrfRequireWriteMethod();

header('Content-Type: application/json');
if (!isset($_SESSION['analyst_id'])) { echo json_encode(['success' => false, 'error' => 'Not authenticated']); exit; }
requireModuleAccessJson('tickets');
requireModuleWriteJson('tickets');   // as assign_ticket.php: editing a ticket is everyday work, no extra capability

try {
    $data = json_decode(file_get_contents('php://input'), true) ?: [];
    $ticketId = (int)($data['ticket_id'] ?? 0);
    if ($ticketId <= 0) throw new Exception('Ticket ID is required');
    $conn = connectToDatabase();
    $ctx = ActorContext::fromSession($conn);
    $out = TicketServiceInterruption::record($conn, $ctx, $ticketId,
        !empty($data['interval_id']) ? (int)$data['interval_id'] : null,
        (string)($data['milestone'] ?? ''),
        isset($data['value']) ? (string)$data['value'] : null,
        isset($data['tz']) ? (string)$data['tz'] : null,
        isset($data['note']) ? (string)$data['note'] : null,
        isset($data['reason']) ? (string)$data['reason'] : null);
    echo json_encode(['success' => true] + $out);
} catch (ServiceError $e) {
    echo json_encode(['success' => false, 'code' => $e->errorCode, 'error' => $e->getMessage()]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
