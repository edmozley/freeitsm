<?php
/**
 * API Endpoint: a ticket's service interruptions (GH #653) - the intervals, each milestone
 * with who recorded it, the history of entries and corrections, and the durations.
 * Thin adapter over TicketServiceInterruption::forTicket(), which checks the ticket is in reach.
 *
 * GET ?ticket_id=N
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/services/ticket_service_interruption.php';

header('Content-Type: application/json');
if (!isset($_SESSION['analyst_id'])) { echo json_encode(['success' => false, 'error' => 'Not authenticated']); exit; }
requireModuleAccessJson('tickets');

try {
    $ticketId = (int)($_GET['ticket_id'] ?? 0);
    if ($ticketId <= 0) throw new Exception('Ticket ID is required');
    $conn = connectToDatabase();
    $ctx = ActorContext::fromSession($conn);
    echo json_encode(['success' => true] + TicketServiceInterruption::forTicket($conn, $ctx, $ticketId));
} catch (ServiceError $e) {
    echo json_encode(['success' => false, 'code' => $e->errorCode, 'error' => $e->getMessage()]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
