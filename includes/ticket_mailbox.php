<?php
/**
 * Ticket reply-mailbox resolution (GH #677).
 *
 * The original mailbox always wins: replies keep threading through the address
 * the requester already has. Only when no email row names a mailbox do we choose
 * an active, sendable mailbox for the ticket's company (or shared intake).
 */

require_once __DIR__ . '/tenancy.php';
require_once __DIR__ . '/encryption.php';
require_once __DIR__ . '/service_context.php';

/** The mailbox already associated with the ticket, if any, decrypted for sending. */
function ticketMailboxOriginal(PDO $conn, int $ticketId): ?array
{
    $sql = "SELECT tm.*
            FROM emails e
            INNER JOIN target_mailboxes tm ON e.mailbox_id = tm.id
            WHERE e.ticket_id = ?
            ORDER BY e.is_initial DESC, e.received_datetime ASC, e.id ASC
            LIMIT 1";
    $stmt = $conn->prepare($sql);
    $stmt->execute([$ticketId]);
    $mailbox = $stmt->fetch(PDO::FETCH_ASSOC);

    return $mailbox ? decryptMailboxRow($mailbox) : null;
}

/**
 * The tenant rules for a ticket's fallback sender.
 *
 * NULL ticket tenant means Default-owned, matching analystCanAccessTicket().
 * Null return means the ticket does not exist; callers must not turn that into
 * an all-company fallback.
 *
 * @return ?array{multi:bool,tenant_id:?int}
 */
function ticketMailboxScope(PDO $conn, int $ticketId): ?array
{
    $stmt = $conn->prepare("SELECT tenant_id FROM tickets WHERE id = ?");
    $stmt->execute([$ticketId]);
    $ticket = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$ticket) return null;

    $multi = isMultiTenant($conn);
    $tenantId = null;
    if ($multi) {
        $tenantId = $ticket['tenant_id'] !== null
            ? (int)$ticket['tenant_id']
            : getDefaultTenantId($conn);
    }

    return ['multi' => $multi, 'tenant_id' => $tenantId];
}

/**
 * Raw target_mailboxes rows an analyst may send from for this company.
 *
 * This is the same active + sendable + company/shared rule used by
 * api/tickets/get_sendable_mailboxes.php. Rows stay raw so the endpoint can
 * expose only id/name/tenant fields; the sender decrypts only the row it uses.
 * A null tenant in multi-company mode means shared intake only.
 *
 * @return array<int,array<string,mixed>>
 */
function ticketSendableMailboxRows(PDO $conn, ?int $tenantId, bool $multi): array
{
    $canSend = "(provider = 'imap' OR (token_data IS NOT NULL AND token_data <> ''))";
    if ($multi) {
        if ($tenantId === null) {
            $sql = "SELECT * FROM target_mailboxes
                    WHERE is_active = 1 AND $canSend AND tenant_id IS NULL
                    ORDER BY name, id";
            $stmt = $conn->prepare($sql);
            $stmt->execute();
        } else {
            $sql = "SELECT * FROM target_mailboxes
                    WHERE is_active = 1 AND $canSend
                      AND (tenant_id = ? OR tenant_id IS NULL)
                    ORDER BY (tenant_id IS NULL), name, id";
            $stmt = $conn->prepare($sql);
            $stmt->execute([$tenantId]);
        }
    } else {
        $sql = "SELECT * FROM target_mailboxes
                WHERE is_active = 1 AND $canSend
                ORDER BY name, id";
        $stmt = $conn->prepare($sql);
        $stmt->execute();
    }

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Resolve the original sender, an explicit authorized From choice, or the first
 * authorized fallback. An explicit choice is considered only when no original
 * mailbox exists; it can never replace the address a thread already uses.
 */
function ticketMailboxResolve(PDO $conn, int $ticketId, ?int $requestedMailboxId = null): ?array
{
    $original = ticketMailboxOriginal($conn, $ticketId);
    if ($original !== null) return $original;

    $scope = ticketMailboxScope($conn, $ticketId);
    if ($scope === null) return null;

    $rows = ticketSendableMailboxRows($conn, $scope['tenant_id'], $scope['multi']);
    if ($requestedMailboxId !== null) {
        foreach ($rows as $row) {
            if ((int)$row['id'] === $requestedMailboxId) {
                return decryptMailboxRow($row);
            }
        }
        throw new ServiceError('validation', 'invalid_field', 'The selected mailbox is not available for this company.');
    }
    if (!$rows) return null;

    return decryptMailboxRow($rows[0]);
}
