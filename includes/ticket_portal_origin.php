<?php
/**
 * The origin a ticket raised in the self-service portal gets (discussion #568).
 *
 * Tickets from WhatsApp, Web chat, Slack and Telegram have always been tagged with their
 * origin; a ticket raised in the portal had none, so it vanished from any report or
 * workflow that looks at Origin. Tickets -> Settings -> General now names the origin
 * portal tickets get. Database Verification points the setting at the "Portal" origin
 * the default origins have always included (creating it only if it is missing) - once,
 * when the setting has never been saved - so a team that wants none sets it to None
 * and it stays that way.
 *
 * Both portal paths call ticketApplyPortalOrigin() straight after their INSERT, BEFORE
 * any ticket.created dispatch, so a workflow condition on Origin sees it:
 *   api/self-service/create_ticket.php   (Report a problem)
 *   includes/catalogue_approvals.php     (a catalogue request that becomes a ticket)
 */

const TICKET_PORTAL_ORIGIN_KEY = 'tickets_portal_origin_id';

/**
 * The origin id portal tickets get for this company, or null for none.
 *
 * Only an active origin the company can use - a shared one, or the company's own.
 *
 * @param int|null $tenantId  the new ticket's company (null on a single-company install)
 */
function ticketPortalOriginId(PDO $conn, ?int $tenantId): ?int
{
    try {
        $s = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
        $s->execute([TICKET_PORTAL_ORIGIN_KEY]);
        $id = (int)$s->fetchColumn();
        if ($id <= 0) return null;
        $o = $conn->prepare("SELECT id FROM ticket_origins WHERE id = ? AND COALESCE(is_active, 1) = 1
                                AND (tenant_id IS NULL OR tenant_id <=> ?)");
        $o->execute([$id, $tenantId]);
        return $o->fetchColumn() ? $id : null;
    } catch (Throwable $e) {
        return null;   // a portal ticket is never refused over its origin
    }
}

/**
 * Gives a just-created portal ticket its origin, unless it already has one.
 *
 * @param int $ticketId  the ticket the portal has just inserted
 */
function ticketApplyPortalOrigin(PDO $conn, int $ticketId): void
{
    try {
        $t = $conn->prepare("SELECT tenant_id FROM tickets WHERE id = ? AND origin_id IS NULL");
        $t->execute([$ticketId]);
        $row = $t->fetch(PDO::FETCH_ASSOC);
        if (!$row) return;
        $origin = ticketPortalOriginId($conn, $row['tenant_id'] === null ? null : (int)$row['tenant_id']);
        if ($origin === null) return;
        $conn->prepare("UPDATE tickets SET origin_id = ? WHERE id = ? AND origin_id IS NULL")->execute([$origin, $ticketId]);
    } catch (Throwable $e) {
        error_log('[portal origin] ticket ' . $ticketId . ': ' . $e->getMessage());
    }
}
