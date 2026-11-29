<?php
/**
 * Who sent a reply from a ticket (GH #452, split from #444).
 *
 * Before this, nothing recorded which analyst sent a reply - not for email and not
 * for a chat channel. The message was stored as the mailbox or the bot, so the thread,
 * the audit and a handover could not say who answered.
 *
 *  - emails.sent_by_analyst_id: the analyst who sent an outbound message from a ticket
 *    (an email reply, or a chat reply, attachment or template). NULL for everything
 *    else - inbound mail, and what FreeITSM sends by itself (acknowledgements, CSAT,
 *    workflows, closing messages).
 *  - a ticket_audit row, "Reply sent", by that analyst.
 *  - messaging_channels.reply_signature: whether a chat reply starts with the analyst's
 *    name - 'none' (the bot speaks for the team, as before), 'name', or 'name_team'
 *    ("Jane (Service Desk): ..."). A channel setting, because some desks want the bot
 *    to speak for the team and some want a person.
 *
 * Everything here is a no-op until Database Verification has added the columns.
 *
 * @wiki Messaging-Channels-Developer-Guide
 */

/** Have the columns been added? Both, so a half-run verify never half-works. */
function replySenderReady(PDO $conn): bool
{
    static $ready = [];
    $k = spl_object_id($conn);
    if (!isset($ready[$k])) {
        try {
            $ready[$k] = (int)$conn->query(
                "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE()
                   AND ((table_name = 'emails' AND column_name = 'sent_by_analyst_id')
                     OR (table_name = 'messaging_channels' AND column_name = 'reply_signature'))"
            )->fetchColumn() === 2;
        } catch (Throwable $e) {
            $ready[$k] = false;
        }
    }
    return $ready[$k];
}

/**
 * Record who sent the outbound message $emailId on $ticketId, and say so in the audit.
 * Best-effort: the reply has already gone, so a failure here must never report it as failed.
 *
 * @param string $what  how it went, for the audit line - the mailbox or channel name
 */
function replySenderRecord(PDO $conn, int $emailId, int $ticketId, int $analystId, string $what): void
{
    if ($analystId <= 0) return;
    try {
        if ($emailId > 0 && replySenderReady($conn)) {
            $conn->prepare("UPDATE emails SET sent_by_analyst_id = ? WHERE id = ?")->execute([$analystId, $emailId]);
        }
        if ($ticketId > 0) {
            $conn->prepare("INSERT INTO ticket_audit (ticket_id, analyst_id, field_name, old_value, new_value, created_datetime)
                            VALUES (?, ?, 'Reply sent', NULL, ?, UTC_TIMESTAMP())")
                 ->execute([$ticketId, $analystId, mb_substr($what, 0, 255)]);
        }
    } catch (Throwable $e) {
        error_log('[reply sender] ' . $e->getMessage());
    }
}

/** The channel's choice: 'none', 'name' or 'name_team'. */
function replySignatureMode(array $channel): string
{
    $m = (string)($channel['reply_signature'] ?? 'none');
    return in_array($m, ['none', 'name', 'name_team'], true) ? $m : 'none';
}

/**
 * The words a chat reply starts with on this channel - "Jane: " or "Jane (Service Desk): " -
 * or '' when the channel speaks for the team. The team is the ticket's team; with none,
 * just the name.
 */
function replySignaturePrefix(PDO $conn, array $channel, int $analystId, int $ticketId): string
{
    $mode = replySignatureMode($channel);
    if ($mode === 'none' || $analystId <= 0) return '';
    try {
        $a = $conn->prepare("SELECT full_name FROM analysts WHERE id = ?");
        $a->execute([$analystId]);
        $name = trim((string)$a->fetchColumn());
        if ($name === '') return '';
        if ($mode === 'name_team' && $ticketId > 0) {
            $t = $conn->prepare("SELECT tm.name FROM tickets t JOIN teams tm ON tm.id = t.assigned_team_id WHERE t.id = ?");
            $t->execute([$ticketId]);
            $team = trim((string)$t->fetchColumn());
            if ($team !== '') return $name . ' (' . $team . '): ';
        }
        return $name . ': ';
    } catch (Throwable $e) {
        return '';
    }
}
