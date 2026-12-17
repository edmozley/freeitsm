<?php
/**
 * After an analyst replies (GH #560).
 *
 * Called by every door an analyst's reply leaves through - api/tickets/send_email.php
 * (reply and forward) and api/messaging/send_message.php (a chat channel) - once the
 * message has gone. In this order:
 *
 *   1. "Replying to an unowned ticket makes you its owner" (Tickets -> Settings ->
 *      General, off by default): a reply - not a forward - to a ticket with nobody
 *      assigned assigns it to the analyst who replied.
 *   2. "Send and set to <status>": when the analyst chose the second Send button, the
 *      ticket moves to the status Tickets -> Settings names for it. That status may
 *      snooze (GH #562), which is the point - "I've answered, now we wait".
 *   3. The workflow trigger "An analyst replied to a ticket" (ticket.analyst_replied),
 *      with the analyst, reply|forward and the channel - after 1 and 2, so a workflow
 *      sees the ticket as it now is.
 *
 * Both 1 and 2 go through TicketsService::updateTicket(), so they are audited, notify,
 * fire their own workflow events and keep every rule a change made on screen keeps.
 *
 * Never throws: the reply has already been sent, and a failure here must not make the
 * screen say it was not. Failures are logged.
 *
 * Decided with @bigtrodat, 15 Dec 2026 (wiki Replying-And-Waiting-Design): both the
 * workflow and the Send choice; the ownership tick as well as the workflow.
 */

require_once __DIR__ . '/service_context.php';
require_once __DIR__ . '/services/tickets.php';

/** Settings keys (system_settings), with today's behaviour as the default. */
const REPLY_TAKES_OWNERSHIP_KEY = 'tickets_reply_takes_ownership';   // '1' | '0' (default)
const SEND_AND_WAIT_STATUS_KEY  = 'tickets_send_and_wait_status_id'; // a status id, '' = no second button

/**
 * The two Tickets -> Settings values this file reads.
 *
 * @return array{takes_ownership:bool, send_and_wait_status_id:?int, send_and_wait_status_name:?string}
 */
function ticketReplySettings(PDO $conn): array {
    $out = ['takes_ownership' => false, 'send_and_wait_status_id' => null, 'send_and_wait_status_name' => null];
    try {
        $s = $conn->prepare('SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN (?, ?)');
        $s->execute([REPLY_TAKES_OWNERSHIP_KEY, SEND_AND_WAIT_STATUS_KEY]);
        $v = $s->fetchAll(PDO::FETCH_KEY_PAIR);
        $out['takes_ownership'] = ($v[REPLY_TAKES_OWNERSHIP_KEY] ?? '0') === '1';
        $sid = (int)($v[SEND_AND_WAIT_STATUS_KEY] ?? 0);
        if ($sid > 0) {
            // Only an active, open status - a deleted or closed one turns the button off.
            $st = $conn->prepare('SELECT id, name FROM ticket_statuses WHERE id = ? AND is_active = 1 AND is_closed = 0');
            $st->execute([$sid]);
            if ($row = $st->fetch(PDO::FETCH_ASSOC)) {
                $out['send_and_wait_status_id'] = (int)$row['id'];
                $out['send_and_wait_status_name'] = (string)$row['name'];
            }
        }
    } catch (Throwable) { /* unreadable settings: today's behaviour */ }
    return $out;
}

/**
 * Everything that follows an analyst's reply. See the file header.
 *
 * @param string $kind          'reply' or 'forward'
 * @param string $channel       'email' or the chat channel's type (whatsapp, telegram, ...)
 * @param bool   $sendAndWait   the analyst pressed "Send and set to <status>"
 * @return array{owner_set:bool, status_set:bool}  what changed, for the screen
 */
function ticketAfterAnalystReply(PDO $conn, int $ticketId, int $analystId, string $kind, string $channel, bool $sendAndWait = false): array {
    $done = ['owner_set' => false, 'status_set' => false];
    if ($ticketId <= 0 || $analystId <= 0) return $done;
    $kind = $kind === 'forward' ? 'forward' : 'reply';
    $settings = ticketReplySettings($conn);
    $ctx = new ActorContext($analystId, null, 'ui');

    // 1. Ownership - a reply only: forwarding to a supplier is not taking the ticket on.
    if ($settings['takes_ownership'] && $kind === 'reply') {
        try {
            $s = $conn->prepare('SELECT assigned_analyst_id FROM tickets WHERE id = ?');
            $s->execute([$ticketId]);
            $owner = $s->fetchColumn();
            if ($owner === null) {
                TicketsService::updateTicket($conn, $ctx, $ticketId, ['assigned_analyst_id' => $analystId], true);
                $done['owner_set'] = true;
            }
        } catch (Throwable $e) {
            error_log("ticketAfterAnalystReply: ownership on ticket $ticketId: " . $e->getMessage());
        }
    }

    // 2. Send and set to <status>. The status comes from the setting, never the request,
    //    so the button cannot be used to set an arbitrary (say, closed) status.
    if ($sendAndWait && $settings['send_and_wait_status_id']) {
        try {
            TicketsService::updateTicket($conn, $ctx, $ticketId, ['status_id' => $settings['send_and_wait_status_id']], true);
            $done['status_set'] = true;
        } catch (Throwable $e) {
            error_log("ticketAfterAnalystReply: status on ticket $ticketId: " . $e->getMessage());
        }
    }

    // 3. The workflow trigger.
    try {
        require_once dirname(__DIR__) . '/workflow/includes/engine.php';
        $t = $conn->prepare(
            "SELECT t.id, t.subject, t.priority_id, t.status_id, t.department_id,
                    t.ticket_type_id AS type_id, t.assigned_analyst_id, t.owner_id,
                    t.origin_id, t.user_id AS created_by, u.email AS requester_email, t.category_id
               FROM tickets t LEFT JOIN users u ON u.id = t.user_id
              WHERE t.id = ? LIMIT 1"
        );
        $t->execute([$ticketId]);
        if ($row = $t->fetch(PDO::FETCH_ASSOC)) {
            WorkflowEngine::dispatch('ticket.analyst_replied', [
                'ticket'     => $row,
                'analyst_id' => $analystId,
                'kind'       => $kind,
                'channel'    => $channel,
            ]);
        }
    } catch (Throwable $e) {
        error_log("ticketAfterAnalystReply: workflow dispatch on ticket $ticketId: " . $e->getMessage());
    }
    return $done;
}
