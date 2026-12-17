<?php
/**
 * Statuses that put a ticket to sleep (GH #562).
 *
 * Tickets -> Settings -> Statuses -> a status -> "Snooze tickets in this status":
 *   No (default)                                          snooze_mode 'none'
 *   Until the requester replies                           'until_reply', snooze_max_days NULL
 *   Until the requester replies, or for at most N days    'until_reply', snooze_max_days N
 * and "When the requester replies, move it to": wake_status_id (NULL = leave the status).
 *
 * A ticket that ENTERS such a status is snoozed exactly as a right-click snooze does it
 * (snoozeTicket() - the same Snoozed folder, banner and audit line), with no date to pick.
 * It wakes:
 *   - when the requester replies - every snooze already does (wakeSnoozedTicketOnCustomerReply),
 *     and then moves to wake_status_id if one is set (ticketStatusSnoozeOnCustomerReply());
 *   - when the days run out (snoozed_until is simply that date - "asleep" is only ever
 *     snoozed_until > now, so no job is needed);
 *   - when its status changes again - leaving a waiting status means it is no longer waiting.
 *
 * Decided with @bigtrodat, 15 Dec 2026 (wiki Replying-And-Waiting-Design): a limit, default
 * 14 days; nothing snoozes on a fresh install; the wake-up status is a setting on the status,
 * and workflows can still decide (the trigger "a reply was received" sees the same ticket).
 *
 * TRAP: there are three places that change a ticket's status and they must all call
 * ticketStatusSnoozeAfterChange(): TicketsService::updateTicket() (the inbox, bulk, REST,
 * assign), WorkflowEngine::action_set_ticket_status(), and reopenTicketForCustomerReply().
 * A fourth one added later without it gives a status that "sometimes" snoozes.
 */

require_once __DIR__ . '/ticket_snooze.php';

/** The longest "until reply" lasts when no limit is set - the snooze code's own ceiling. */
const STATUS_SNOOZE_NO_LIMIT_DAYS = SNOOZE_MAX_DAYS;

/** Have the three status columns been added by Database Verification yet? */
function statusSnoozeReady(PDO $conn): bool {
    static $ready = null;
    if ($ready !== null) return $ready;
    try {
        $conn->query('SELECT snooze_mode, snooze_max_days, wake_status_id FROM ticket_statuses LIMIT 0');
        $ready = true;
    } catch (Throwable) {
        $ready = false;
    }
    return $ready;
}

/**
 * The snooze rule of one status, or null when it does not snooze (or cannot be read).
 *
 * @return array{name:string, max_days:?int, wake_status_id:?int}|null
 */
function statusSnoozeRule(PDO $conn, ?int $statusId): ?array {
    if (!$statusId || !statusSnoozeReady($conn)) return null;
    $s = $conn->prepare('SELECT name, snooze_mode, snooze_max_days, wake_status_id FROM ticket_statuses WHERE id = ?');
    $s->execute([$statusId]);
    $r = $s->fetch(PDO::FETCH_ASSOC);
    if (!$r || $r['snooze_mode'] !== 'until_reply') return null;
    return [
        'name'           => (string)$r['name'],
        'max_days'       => $r['snooze_max_days'] !== null && (int)$r['snooze_max_days'] > 0 ? (int)$r['snooze_max_days'] : null,
        'wake_status_id' => $r['wake_status_id'] !== null ? (int)$r['wake_status_id'] : null,
    ];
}

/**
 * Call after a ticket's status has changed. Wakes it if it left a snoozing status, and
 * snoozes it if it entered one. Never throws: a status change must not fail because of
 * this - a failure is logged and the ticket stays as it was.
 *
 * @param int $actorId  who changed the status (0 = a workflow or the system)
 */
function ticketStatusSnoozeAfterChange(PDO $conn, int $ticketId, ?int $oldStatusId, ?int $newStatusId, int $actorId): void {
    if ($ticketId <= 0 || $oldStatusId === $newStatusId || !statusSnoozeReady($conn) || !snoozeSchemaReady($conn)) return;
    try {
        $old = statusSnoozeRule($conn, $oldStatusId);
        $new = statusSnoozeRule($conn, $newStatusId);
        if ($old) {
            wakeTicket($conn, $ticketId, $actorId ?: null, 'Woken: status changed from ' . $old['name']);
        }
        if ($new) {
            $days  = $new['max_days'] ?? STATUS_SNOOZE_NO_LIMIT_DAYS;
            $until = gmdate('Y-m-d H:i:s', time() + $days * 86400);
            snoozeTicket($conn, $ticketId, $actorId, $until,
                'Waiting for the requester (' . $new['name'] . ')' . ($new['max_days'] ? ', at most ' . $new['max_days'] . ' days' : ''));
        }
    } catch (Throwable $e) {
        error_log("ticketStatusSnoozeAfterChange failed for ticket $ticketId: " . $e->getMessage());
    }
}

/**
 * The requester replied: if the ticket's status has a "move it to" status, move it there
 * (Awaiting Response -> Open). Called at the inbound doors beside the snooze wake.
 * Only for a status that snoozes - a status with no snooze setting is left alone, as before.
 *
 * Written like reopenTicketForCustomerReply(): one UPDATE plus an audit line, never throws.
 *
 * @return bool  true when the status was moved
 */
function ticketStatusSnoozeOnCustomerReply(PDO $conn, int $ticketId): bool {
    if ($ticketId <= 0 || !statusSnoozeReady($conn)) return false;
    try {
        $s = $conn->prepare('SELECT status_id FROM tickets WHERE id = ?');
        $s->execute([$ticketId]);
        $cur = $s->fetchColumn();
        if ($cur === false || $cur === null) return false;
        $rule = statusSnoozeRule($conn, (int)$cur);
        if (!$rule || !$rule['wake_status_id'] || $rule['wake_status_id'] === (int)$cur) return false;

        $t = $conn->prepare('SELECT name, is_closed FROM ticket_statuses WHERE id = ? AND is_active = 1');
        $t->execute([$rule['wake_status_id']]);
        $to = $t->fetch(PDO::FETCH_ASSOC);
        if (!$to) return false;   // the chosen status was deleted or switched off - leave it

        require_once __DIR__ . '/ticket_status_since.php';
        $since  = ticketStatusSinceReady($conn) ? ', status_changed_datetime = UTC_TIMESTAMP()' : '';
        $closed = (int)$to['is_closed'] === 1 ? 'COALESCE(closed_datetime, UTC_TIMESTAMP())' : 'NULL';
        $conn->prepare("UPDATE tickets SET status_id = ?, closed_datetime = $closed, updated_datetime = UTC_TIMESTAMP()$since WHERE id = ?")
             ->execute([$rule['wake_status_id'], $ticketId]);
        try {
            $conn->prepare(
                "INSERT INTO ticket_audit (ticket_id, analyst_id, field_name, old_value, new_value, created_datetime)
                 VALUES (?, NULL, 'Status', ?, ?, UTC_TIMESTAMP())"
            )->execute([$ticketId, $rule['name'], $to['name'] . ' (the requester replied)']);
        } catch (Throwable) { /* audit is best-effort */ }
        return true;
    } catch (Throwable $e) {
        error_log("ticketStatusSnoozeOnCustomerReply failed for ticket $ticketId: " . $e->getMessage());
        return false;
    }
}
