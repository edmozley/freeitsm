<?php
/**
 * May this inbound email join the ticket its subject (or its thread) points at?
 *
 * Every email FreeITSM sends carries [SDREF:<ticket number>], and a reply that quotes
 * it joins that ticket. But a ticket number is not a secret - it is in every
 * notification, forwarded mail and screenshot - so on its own it let anybody at all
 * add a message to any ticket, in any company, just by quoting it: text an analyst
 * then reads as the customer's, that can reopen the ticket and wake it from a snooze.
 *
 * So the sender has to belong on the ticket:
 *   - an analyst;
 *   - the ticket's requester, by their main address or a linked one;
 *   - someone already on the ticket's email thread (from, to or cc of one of its
 *     emails - a supplier or colleague who was copied in);
 *   - a requester of the ticket's company (a colleague replying about it).
 * Anyone else's email starts a new ticket of its own, exactly as an email with no
 * ticket number would - nothing is lost, and an analyst can merge it.
 *
 * TRAP: a database error answers YES - the check must never make the mailbox
 *   misplace a genuine reply; the worst an error does is what happened before.
 */
require_once __DIR__ . '/portal_visibility.php';   // portalAddressSet(): exact addresses, never substrings
require_once __DIR__ . '/user_emails.php';         // userEmailOwner(): main or linked address

function emailSenderMayJoinTicket(PDO $conn, int $ticketId, ?string $fromAddress): bool
{
    $from = strtolower(trim((string)$fromAddress));
    if ($ticketId <= 0 || $from === '' || !str_contains($from, '@')) return false;
    try {
        $a = $conn->prepare("SELECT 1 FROM analysts WHERE email = ? AND COALESCE(is_active, 1) = 1 LIMIT 1");
        $a->execute([$from]);
        if ($a->fetchColumn()) return true;

        $t = $conn->prepare("SELECT user_id, tenant_id FROM tickets WHERE id = ?");
        $t->execute([$ticketId]);
        $ticket = $t->fetch(PDO::FETCH_ASSOC);
        if (!$ticket) return false;

        $owner = userEmailOwner($conn, $from);
        if ($owner && (int)$owner['user_id'] === (int)$ticket['user_id']) return true;

        // On the thread already. LIKE narrows the rows; portalAddressSet() decides exactly.
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $from) . '%';
        $e = $conn->prepare("SELECT from_address, to_recipients, cc_recipients FROM emails
                              WHERE ticket_id = ? AND (from_address LIKE ? OR to_recipients LIKE ? OR cc_recipients LIKE ?) LIMIT 50");
        $e->execute([$ticketId, $like, $like, $like]);
        foreach ($e->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $set = array_merge(portalAddressSet((string)$row['from_address']), portalAddressSet((string)$row['to_recipients']), portalAddressSet((string)$row['cc_recipients']));
            if (in_array($from, $set, true)) return true;
        }

        // A requester of the same company. Both must HAVE one: a ticket with none is in
        // triage, where nobody is a colleague yet.
        if ($owner && $ticket['tenant_id'] !== null) {
            $u = $conn->prepare("SELECT tenant_id FROM users WHERE id = ? AND COALESCE(is_active, 1) = 1");
            $u->execute([(int)$owner['user_id']]);
            $ut = $u->fetchColumn();
            if ($ut !== false && $ut !== null && (int)$ut === (int)$ticket['tenant_id']) return true;
        }
        return false;
    } catch (Throwable $e) {
        error_log('emailSenderMayJoinTicket: ' . $e->getMessage());   // see the TRAP above
        return true;
    }
}
