<?php
/**
 * "May also raise requests for" - a person who raises requests for several companies
 * (GH #398, @pappas81: one person raises and pays for requests for nine satellite
 * companies). Agreed design, wiki Person-In-Several-Companies-Design (Ed, 5 Dec 2026):
 *
 *   A person keeps ONE company (users.tenant_id) plus a list of other companies they
 *   may raise requests for (user_acts_for). On the portal's New ticket they choose
 *   which company the request is for - their own by default. EACH TICKET STAYS IN
 *   EXACTLY ONE COMPANY, so access, reporting, SLAs and company-scoped analysts work
 *   unchanged. NOT many-to-many membership (it would change "my tickets", scoped
 *   analysts, reports and every company filter).
 *
 * The list is the permission: a company only receives requests from a person who is
 * in it, or on its list here. The portal offers and re-checks it through
 * selfServiceRaiseWithCompanies() (includes/tenant_support.php) - one function for the
 * list and the check.
 *
 * Who edits it: anyone who can edit the person (the person editor, api/tickets/save_user.php)
 * - only with companies they can reach themselves - and the REST API (users.update).
 *
 * @wiki Person-In-Several-Companies-Developer-Guide
 */
require_once __DIR__ . '/tenancy.php';
require_once __DIR__ . '/service_context.php';

function userActsForReady(PDO $conn): bool
{
    static $r = [];
    $k = spl_object_id($conn);
    if (!isset($r[$k])) {
        try { $conn->query("SELECT 1 FROM user_acts_for LIMIT 0"); $r[$k] = true; } catch (Throwable $e) { $r[$k] = false; }
    }
    return $r[$k];
}

/**
 * The other companies a person may raise requests for, by name: [{id, name, is_active}].
 * $activeOnly leaves out companies since retired (the portal); the editor shows them.
 */
function userActsFor(PDO $conn, int $userId, bool $activeOnly = false): array
{
    if (!userActsForReady($conn)) return [];
    $s = $conn->prepare("SELECT t.id, t.name, t.is_active FROM user_acts_for a JOIN tenants t ON t.id = a.tenant_id
                          WHERE a.user_id = ?" . ($activeOnly ? ' AND t.is_active = 1' : '') . " ORDER BY t.name");
    $s->execute([$userId]);
    return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'is_active' => (bool)$r['is_active']],
        $s->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * Replace a person's list. The editor may only add or remove companies they can reach
 * themselves; one they cannot reach is left exactly as it was (never silently dropped).
 * The person's own company is never on it. Each change is in the person's audit.
 *
 * @param int[] $tenantIds  the companies wanted, of those the editor can reach
 * @return array{added:int[], removed:int[]}
 */
function userActsForSet(PDO $conn, int $analystId, int $userId, array $tenantIds): array
{
    if (!userActsForReady($conn)) throw new ServiceError('conflict', 'not_ready', 'Run Database Verification first.');
    $own = $conn->prepare("SELECT tenant_id FROM users WHERE id = ?");
    $own->execute([$userId]);
    $ownId = $own->fetchColumn();
    if ($ownId === false) throw new ServiceError('not_found', 'not_found', 'Person not found.');
    $ownId = $ownId === null ? getDefaultTenantId($conn) : (int)$ownId;

    $reach = array_flip(getAccessibleTenantIds($conn, $analystId));
    $want = [];
    foreach ($tenantIds as $t) {
        $t = (int)$t;
        if ($t <= 0 || $t === $ownId) continue;
        if (!isset($reach[$t])) throw new ServiceError('validation', 'invalid_field', 'You can only add companies you can work in yourself.');
        if (!getTenantById($conn, $t)) throw new ServiceError('validation', 'invalid_field', "Unknown company id: $t");
        $want[$t] = true;
    }
    $now = [];
    $s = $conn->prepare("SELECT tenant_id FROM user_acts_for WHERE user_id = ?");
    $s->execute([$userId]);
    foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $t) $now[(int)$t] = true;

    $added = array_keys(array_diff_key($want, $now));
    // Only what the editor could have seen may be taken away.
    $removed = array_values(array_filter(array_keys(array_diff_key($now, $want)), fn($t) => isset($reach[$t])));
    $ins = $conn->prepare("INSERT IGNORE INTO user_acts_for (user_id, tenant_id, created_by_id, created_datetime) VALUES (?, ?, ?, UTC_TIMESTAMP())");
    foreach ($added as $t) $ins->execute([$userId, $t, $analystId ?: null]);
    $del = $conn->prepare("DELETE FROM user_acts_for WHERE user_id = ? AND tenant_id = ?");
    foreach ($removed as $t) $del->execute([$userId, $t]);

    if ($added || $removed) {
        require_once __DIR__ . '/user_emails.php';   // userAudit()
        $name = fn(array $ids) => implode(', ', array_map(fn($t) => (string)(getTenantById($conn, $t)['name'] ?? "#$t"), $ids));
        userAudit($conn, $userId, $analystId, 'May also raise requests for', $removed ? $name($removed) : '', $added ? $name($added) : '');
    }
    return ['added' => $added, 'removed' => $removed];
}

/** A person merged into another: their list joins the kept person's (includes/user_emails.php userMergeInto()). */
function userActsForMove(PDO $conn, int $fromId, int $toId): void
{
    if (!userActsForReady($conn)) return;
    $conn->prepare("INSERT IGNORE INTO user_acts_for (user_id, tenant_id, created_by_id, created_datetime)
                    SELECT ?, tenant_id, created_by_id, created_datetime FROM user_acts_for WHERE user_id = ?")->execute([$toId, $fromId]);
    $conn->prepare("DELETE FROM user_acts_for WHERE user_id = ?")->execute([$fromId]);
    // Never their own company.
    $conn->prepare("DELETE a FROM user_acts_for a JOIN users u ON u.id = a.user_id WHERE a.user_id = ? AND a.tenant_id = u.tenant_id")->execute([$toId]);
}
