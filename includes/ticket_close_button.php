<?php
/**
 * The Close button on a ticket (GH #596).
 *
 * Tickets -> Settings -> General -> "Close button on a ticket" names the status the
 * button sets; empty = no button, which is today's behaviour and the default. Any
 * active status may be named, closed or not: a team that resolves first and closes
 * later (the ITIL way - FreeITSM's own "Resolved" is deliberately not a closed
 * status) points it at Resolved.
 *
 * The button changes the status through the reading pane's existing status path
 * (assignStatus() in assets/js/inbox.js), so every close rule - mandatory fields,
 * checklists, unfinished tasks - applies exactly as it does from the dropdown. What
 * it adds: before closing it asks for the mandatory fields still empty, in one window.
 */

const TICKET_CLOSE_BUTTON_STATUS_KEY = 'tickets_close_button_status_id';   // a status id, '' = no button

/**
 * The status the Close button sets, or null when there is no button.
 * A deleted or switched-off status turns the button off rather than pointing at nothing.
 *
 * @return array{id:int, name:string, is_closed:bool}|null
 */
function ticketCloseButton(PDO $conn): ?array {
    try {
        $s = $conn->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ?');
        $s->execute([TICKET_CLOSE_BUTTON_STATUS_KEY]);
        $sid = (int)($s->fetchColumn() ?: 0);
        if ($sid <= 0) return null;
        $st = $conn->prepare('SELECT id, name, is_closed FROM ticket_statuses WHERE id = ? AND is_active = 1');
        $st->execute([$sid]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ? ['id' => (int)$row['id'], 'name' => (string)$row['name'], 'is_closed' => (bool)$row['is_closed']] : null;
    } catch (Throwable $e) {
        return null;   // unreadable settings: today's behaviour, no button
    }
}
