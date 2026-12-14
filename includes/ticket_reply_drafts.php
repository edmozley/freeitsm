<?php
/**
 * Reply and forward drafts (GH #563).
 *
 * An analyst writing a reply often has to stop half way - to read the requester's
 * last message again, or because somebody walks up to the desk. The reply window
 * covers the ticket, so before this they copied the text into Notepad. Now what
 * they have written is kept as a draft while they type, and Reply (or Forward)
 * on that ticket brings it back.
 *
 * THE RULES
 * ---------
 * - One draft per analyst, ticket and mode ('reply' | 'forward'). Replying and
 *   forwarding on the same ticket are different messages, so neither overwrites
 *   the other.
 * - Only its author ever reads it. There is deliberately no "see a colleague's
 *   draft" - the collision warning (ticket_presence.php) already says who is
 *   writing.
 * - Sending deletes it (send_email.php calls ticketReplyDraftDelete()), and so
 *   does Discard. A ticket deleted for good takes its drafts with it (FK).
 * - Attachments are NOT kept: they can be large, and they are files on the
 *   analyst's own computer. The help says so.
 * - Tickets -> Settings -> "Keep unsent replies as drafts" (ticket_reply_drafts,
 *   on when never saved - the requester's choice) turns the whole thing off:
 *   nothing is saved or offered, and existing drafts are left alone.
 *
 * TRAP: every read and write is keyed on the SIGNED-IN analyst's id, never on an
 * id from the request - a draft is somebody's unsent words.
 */

/** The modes a draft can be for - the reply window's composeMode values that answer a ticket. */
const TICKET_REPLY_DRAFT_MODES = ['reply', 'forward'];

/** The largest body kept, in bytes. A pasted picture is inline base64 and can be huge. */
const TICKET_REPLY_DRAFT_MAX_BYTES = 4 * 1024 * 1024;

/** Whether the install keeps drafts: Tickets -> Settings, on when never saved. */
function ticketReplyDraftsOn(PDO $conn): bool
{
    try {
        $st = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'ticket_reply_drafts'");
        $st->execute();
        $v = $st->fetchColumn();
    } catch (Throwable $e) {
        return true;
    }
    return $v === false || $v === null || $v === '' || $v === '1';
}

/** Whether the drafts table exists yet (before Database Verification it does not). */
function ticketReplyDraftsAvailable(PDO $conn): bool
{
    static $known = null;
    if ($known !== null) return $known;
    try {
        $conn->query('SELECT 1 FROM ticket_reply_drafts LIMIT 0');
        $known = true;
    } catch (Throwable $e) {
        $known = false;
    }
    return $known;
}

/**
 * This analyst's draft for a ticket, or null.
 *
 * @param int $analystId  the signed-in analyst
 * @param int $ticketId  the ticket
 * @param string $mode  'reply' or 'forward'
 * @return array|null  to, cc, subject, body, updated (UTC 'Y-m-d H:i:s')
 */
function ticketReplyDraftGet(PDO $conn, int $analystId, int $ticketId, string $mode): ?array
{
    if (!in_array($mode, TICKET_REPLY_DRAFT_MODES, true) || !ticketReplyDraftsAvailable($conn)) return null;
    $st = $conn->prepare('SELECT to_addresses, cc_addresses, subject, body, updated_datetime
                            FROM ticket_reply_drafts WHERE analyst_id = ? AND ticket_id = ? AND mode = ?');
    $st->execute([$analystId, $ticketId, $mode]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) return null;
    return [
        'to'      => (string)$r['to_addresses'],
        'cc'      => (string)$r['cc_addresses'],
        'subject' => (string)$r['subject'],
        'body'    => (string)$r['body'],
        'updated' => (string)$r['updated_datetime'],
    ];
}

/**
 * Keep (insert or replace) this analyst's draft for a ticket.
 *
 * @param int $analystId  the signed-in analyst
 * @param int $ticketId  the ticket
 * @param string $mode  'reply' or 'forward'
 * @param array $d  to, cc, subject, body
 * @return string  the time it was kept (UTC 'Y-m-d H:i:s')
 * @throws InvalidArgumentException  unknown mode, or a body over TICKET_REPLY_DRAFT_MAX_BYTES
 */
function ticketReplyDraftSave(PDO $conn, int $analystId, int $ticketId, string $mode, array $d): string
{
    if (!in_array($mode, TICKET_REPLY_DRAFT_MODES, true)) throw new InvalidArgumentException('Unknown draft mode.');
    $body = (string)($d['body'] ?? '');
    if (strlen($body) > TICKET_REPLY_DRAFT_MAX_BYTES) throw new InvalidArgumentException('too_big');
    $now = gmdate('Y-m-d H:i:s');
    $conn->prepare('INSERT INTO ticket_reply_drafts (analyst_id, ticket_id, mode, to_addresses, cc_addresses, subject, body, updated_datetime)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE to_addresses = VALUES(to_addresses), cc_addresses = VALUES(cc_addresses),
                                            subject = VALUES(subject), body = VALUES(body), updated_datetime = VALUES(updated_datetime)')
         ->execute([
             $analystId, $ticketId, $mode,
             mb_substr((string)($d['to'] ?? ''), 0, 2000),
             mb_substr((string)($d['cc'] ?? ''), 0, 2000),
             mb_substr((string)($d['subject'] ?? ''), 0, 255),
             $body,
             $now,
         ]);
    return $now;
}

/**
 * Forget this analyst's draft for a ticket - sent, or discarded. Quietly does
 * nothing before Database Verification or when there is no draft.
 *
 * @param int $analystId  the signed-in analyst
 * @param int $ticketId  the ticket
 * @param string $mode  'reply' or 'forward'
 */
function ticketReplyDraftDelete(PDO $conn, int $analystId, int $ticketId, string $mode): void
{
    if (!in_array($mode, TICKET_REPLY_DRAFT_MODES, true) || !ticketReplyDraftsAvailable($conn)) return;
    $conn->prepare('DELETE FROM ticket_reply_drafts WHERE analyst_id = ? AND ticket_id = ? AND mode = ?')
         ->execute([$analystId, $ticketId, $mode]);
}
