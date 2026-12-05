<?php
/**
 * API: close a resolved problem's open linked tickets in one go (GH #513).
 *
 * POST { problem_id, ticket_ids: [..], status_id, note, email_requesters }
 *   -> { success, closed: [ids], failed: [ { id, ticket_number, error } ] }
 *
 * Thin adapter over ProblemsService::closeLinkedTickets(): every ticket goes
 * through TicketsService::updateTicket(), so its own closing rules (mandatory
 * fields, the analyst's departments) apply and a ticket that cannot close is
 * reported, not skipped silently. Needs Problems AND Tickets - closing tickets is
 * a ticket action.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/services/problems.php';

header('Content-Type: application/json');
if (!isset($_SESSION['analyst_id'])) { echo json_encode(['success' => false, 'error' => 'Not authenticated']); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['success' => false, 'error' => 'POST only']); exit; }
requireModuleAccessJson('problems');
requireModuleAccessJson('tickets');

try {
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $problemId = (int)($d['problem_id'] ?? 0);
    $statusId  = (int)($d['status_id'] ?? 0);
    $ids       = is_array($d['ticket_ids'] ?? null) ? $d['ticket_ids'] : [];
    if ($problemId <= 0 || $statusId <= 0 || !$ids) throw new InvalidArgumentException('Choose the tickets and a closed status.');
    $conn = connectToDatabase();
    $out = ProblemsService::closeLinkedTickets($conn, ActorContext::fromSession($conn), $problemId, $ids, $statusId,
        mb_substr(trim((string)($d['note'] ?? '')), 0, 20000), !empty($d['email_requesters']));
    echo json_encode(['success' => true] + $out);
} catch (ServiceError $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (InvalidArgumentException $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('close_linked_tickets: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'The tickets could not be closed.']);
}
