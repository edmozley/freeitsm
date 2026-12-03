<?php
/**
 * GH #504: tickets.status_changed_datetime - when a ticket entered its current status,
 * so a workflow can act on "waited 3 days in Awaiting Response" (includes/ticket_waiting.php).
 *
 * Stamped by every path that changes a ticket's status: TicketsService::updateTicket()
 * (screen, REST API, bulk), reopenTicketForCustomerReply() and the workflow action
 * set_ticket_status. A new ticket leaves it NULL - it has been in its status since it
 * was created. Nothing is written until Database Verification has added the column.
 */

/** Has Database Verification added tickets.status_changed_datetime? */
function ticketStatusSinceReady(PDO $conn): bool
{
    static $ready = [];
    $k = spl_object_id($conn);
    if (!isset($ready[$k])) {
        try { $ready[$k] = (bool)$conn->query("SHOW COLUMNS FROM tickets LIKE 'status_changed_datetime'")->fetchColumn(); }
        catch (Exception) { $ready[$k] = false; }
    }
    return $ready[$k];
}
