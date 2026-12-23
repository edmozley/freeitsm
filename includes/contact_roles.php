<?php
/**
 * Contact roles (discussion #603): what a supplier's contact does for us - Account manager,
 * Sales, Service and support, Accounts and billing, or the team's own. Kept in Contracts ->
 * Settings -> Contact roles (a list, never typed words); a contact can have several, or none.
 *
 *   contact_roles       id, name, description, display_order, is_active   (seeded by Database Verification)
 *   contact_role_links  contact_id, role_id                                (UNIQUE pair; both sides CASCADE)
 *
 * Read by Contracts -> Contacts (the contact's dialog and list) and by Purchase orders (the
 * Contacts card on a PO - includes/services/purchase_order_parties.php).
 *
 * @wiki Purchase-Orders-Parties-Developer-Guide
 */

/** Has Database Verification added the tables? */
function contactRolesReady(PDO $conn): bool
{
    static $known = null;
    if ($known !== null) return $known;
    try {
        $conn->query("SELECT id, name, description, display_order, is_active FROM contact_roles LIMIT 0");
        $conn->query("SELECT contact_id, role_id FROM contact_role_links LIMIT 0");
        return $known = true;
    } catch (Throwable $e) {
        return $known = false;
    }
}

/** The roles, in their order, each with how many contacts have it. */
function contactRolesList(PDO $conn, bool $activeOnly = false): array
{
    if (!contactRolesReady($conn)) return [];
    $rows = $conn->query("SELECT r.id, r.name, r.description, r.display_order, r.is_active,
                                 (SELECT COUNT(*) FROM contact_role_links l WHERE l.role_id = r.id) AS in_use
                            FROM contact_roles r" . ($activeOnly ? " WHERE r.is_active = 1" : "") . "
                           ORDER BY r.display_order, r.name")->fetchAll(PDO::FETCH_ASSOC);
    return array_map(function ($r) {
        return ['id' => (int)$r['id'], 'name' => $r['name'], 'description' => (string)($r['description'] ?? ''),
                'display_order' => (int)$r['display_order'], 'is_active' => (bool)$r['is_active'], 'in_use' => (int)$r['in_use']];
    }, $rows);
}

/**
 * Each contact's roles, in the list's order.
 *
 * @param int[] $contactIds
 * @return array<int, array<int, array{id:int, name:string}>>  contact id => roles
 */
function contactRolesFor(PDO $conn, array $contactIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $contactIds))));
    if (!$ids || !contactRolesReady($conn)) return [];
    $st = $conn->prepare("SELECT l.contact_id, r.id, r.name FROM contact_role_links l JOIN contact_roles r ON r.id = l.role_id
                           WHERE l.contact_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")
                           ORDER BY r.display_order, r.name");
    $st->execute($ids);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['contact_id']][] = ['id' => (int)$r['id'], 'name' => $r['name']];
    return $out;
}

/**
 * Sets a contact's roles to exactly these. A role switched off (not In use) stays on a contact
 * that already has it - switching a role off retires it from the list, it does not take it
 * from people - but cannot be newly given.
 *
 * @param int[] $roleIds
 * @throws InvalidArgumentException  a role that does not exist, or one not in use being added
 */
function contactRolesSet(PDO $conn, int $contactId, array $roleIds): void
{
    if (!contactRolesReady($conn)) return;
    $want = array_values(array_unique(array_filter(array_map('intval', $roleIds))));
    $had = $conn->prepare("SELECT role_id FROM contact_role_links WHERE contact_id = ?");
    $had->execute([$contactId]);
    $had = array_map('intval', $had->fetchAll(PDO::FETCH_COLUMN));
    if ($want) {
        $st = $conn->prepare("SELECT id, is_active FROM contact_roles WHERE id IN (" . implode(',', array_fill(0, count($want), '?')) . ")");
        $st->execute($want);
        $found = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $found[(int)$r['id']] = (bool)$r['is_active'];
        foreach ($want as $rid) {
            if (!isset($found[$rid])) throw new InvalidArgumentException('Choose roles from the list.');
            if (!$found[$rid] && !in_array($rid, $had, true)) throw new InvalidArgumentException('That role is no longer in use.');
        }
    }
    $del = array_diff($had, $want);
    if ($del) {
        $conn->prepare("DELETE FROM contact_role_links WHERE contact_id = ? AND role_id IN (" . implode(',', array_fill(0, count($del), '?')) . ")")
             ->execute(array_merge([$contactId], array_values($del)));
    }
    $ins = $conn->prepare("INSERT IGNORE INTO contact_role_links (contact_id, role_id) VALUES (?, ?)");
    foreach (array_diff($want, $had) as $rid) $ins->execute([$contactId, $rid]);
}
