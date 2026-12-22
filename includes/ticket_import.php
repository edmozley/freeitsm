<?php
/**
 * Migrating tickets in through the REST API (Enterprise readiness roadmap item 1).
 *
 * Two things an organisation moving from another service desk needs, and nothing else may do:
 *   - a ticket's ORIGINAL created and closed dates (POST /tickets with created_at / closed_at);
 *   - its ATTACHMENTS (POST /tickets/{id}/attachments).
 * Both need the API key permission tickets -> import, which no key has until someone ticks it
 * (api/v1/lib/permissions.php) - back-dating a ticket changes SLA figures and reports, so it is
 * never a side effect of an ordinary "create tickets" key.
 *
 * @wiki REST-API-Tickets
 */

require_once __DIR__ . '/uploads.php';

/**
 * An ISO 8601 date-time from an import, as UTC 'Y-m-d H:i:s', or null when it was not sent.
 * Refuses a date that cannot be read or lies in the future.
 *
 * @throws InvalidArgumentException  with a message for the caller
 */
function ticketImportDate($value, string $field): ?string
{
    if ($value === null || $value === '') return null;
    if (!is_string($value)) throw new InvalidArgumentException("'$field' must be an ISO 8601 date-time.");
    try {
        $d = new DateTimeImmutable($value, new DateTimeZone('UTC'));
    } catch (Throwable $e) {
        throw new InvalidArgumentException("'$field' is not a date-time - use ISO 8601, e.g. 2024-03-01T09:30:00Z.");
    }
    $d = $d->setTimezone(new DateTimeZone('UTC'));
    if ($d > new DateTimeImmutable('now +5 minutes', new DateTimeZone('UTC'))) {
        throw new InvalidArgumentException("'$field' is in the future.");
    }
    return $d->format('Y-m-d H:i:s');
}

/**
 * Check an import's dates before anything is written: closed is not before created, and a
 * closed date comes with a closed status - a ticket must never be "closed" while open.
 *
 * @param ?int $statusId  the status the ticket is created in
 * @throws InvalidArgumentException
 */
function ticketImportCheckDates(PDO $conn, ?string $createdUtc, ?string $closedUtc, ?int $statusId): void
{
    if ($createdUtc !== null && $closedUtc !== null && $closedUtc < $createdUtc) {
        throw new InvalidArgumentException("'closed_at' is before 'created_at'.");
    }
    if ($closedUtc !== null) {
        $closed = false;
        if ($statusId) {
            $st = $conn->prepare("SELECT is_closed FROM ticket_statuses WHERE id = ?");
            $st->execute([$statusId]);
            $closed = (int)$st->fetchColumn() === 1;
        }
        if (!$closed) throw new InvalidArgumentException("'closed_at' needs a closed status - send 'status_id' of a closed status with it.");
    }
}

/**
 * Give a just-created ticket its original dates: the ticket, its opening message and its
 * "Ticket Created" history row, so the thread and the history read as they happened - and one
 * history row saying it was imported, with when, so it is never mistaken for live work.
 */
function ticketImportApplyDates(PDO $conn, int $ticketId, ?string $createdUtc, ?string $closedUtc, string $keyName): void
{
    if ($createdUtc === null && $closedUtc === null) return;
    if ($createdUtc !== null) {
        $conn->prepare("UPDATE tickets SET created_datetime = ? WHERE id = ?")->execute([$createdUtc, $ticketId]);
        $conn->prepare("UPDATE emails SET received_datetime = ? WHERE ticket_id = ? AND is_initial = 1")->execute([$createdUtc, $ticketId]);
        $conn->prepare("UPDATE ticket_audit SET created_datetime = ? WHERE ticket_id = ? AND field_name = 'Ticket Created'")->execute([$createdUtc, $ticketId]);
    }
    if ($closedUtc !== null) {
        $conn->prepare("UPDATE tickets SET closed_datetime = ? WHERE id = ?")->execute([$closedUtc, $ticketId]);
    }
    $conn->prepare("INSERT INTO ticket_audit (ticket_id, analyst_id, field_name, old_value, new_value, created_datetime) VALUES (?, NULL, 'Imported', NULL, ?, UTC_TIMESTAMP())")
         ->execute([$ticketId, mb_substr('Imported via API (key: ' . $keyName . ')'
             . ($createdUtc !== null ? '; created ' . $createdUtc . ' UTC' : '')
             . ($closedUtc !== null ? '; closed ' . $closedUtc . ' UTC' : ''), 0, 500)]);
}

/**
 * Store one attachment on a ticket's opening message, through the same checks as every upload
 * (uploadStoreBytes(): the extension AND the bytes, the stored name chosen here, the
 * install's blocked types and quarantine policy).
 *
 * @return array  id, filename, content_type, size, quarantined
 * @throws InvalidArgumentException  when the file is refused, or the ticket has no opening message
 */
function ticketImportAttachment(PDO $conn, int $ticketId, string $filename, string $bytes): array
{
    $st = $conn->prepare("SELECT id FROM emails WHERE ticket_id = ? AND is_initial = 1 ORDER BY id LIMIT 1");
    $st->execute([$ticketId]);
    $emailId = (int)$st->fetchColumn();
    if (!$emailId) throw new InvalidArgumentException('This ticket has no opening message to attach files to.');
    $subdir = (int)floor($emailId / 1000);
    $dir = __DIR__ . '/../tickets/attachments/' . $subdir . '/' . $emailId;
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        error_log('ticket import attachment: cannot create ' . $dir);
        throw new RuntimeException('The attachment could not be stored.');
    }
    $stored = uploadStoreBytes($bytes, $filename !== '' ? $filename : 'file', $dir, attachmentRejectPolicy($conn), attachmentAllowedTypes($conn));
    if (!$stored['stored']) throw new InvalidArgumentException('The file was refused: ' . $stored['reason']);
    $conn->prepare("INSERT INTO email_attachments (email_id, filename, content_type, file_path, file_size, is_inline, created_datetime) VALUES (?, ?, ?, ?, ?, 0, UTC_TIMESTAMP())")
         ->execute([$emailId, $stored['original_name'], $stored['mime'], $subdir . '/' . $emailId . '/' . $stored['stored_name'], $stored['size']]);
    $id = (int)$conn->lastInsertId();
    $conn->prepare("UPDATE emails SET has_attachments = 1 WHERE id = ?")->execute([$emailId]);
    return ['id' => $id, 'filename' => $stored['original_name'], 'content_type' => $stored['mime'], 'size' => (int)$stored['size'],
            'quarantined' => !empty($stored['quarantined'])];
}
