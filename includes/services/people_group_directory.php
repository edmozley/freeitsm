<?php
/**
 * People groups that include directory groups (#659 follow-up, 31 Dec 2026).
 *
 * People groups (knowledge_user_groups) decide who may do things all over FreeITSM: the
 * portal People lookup on a form, cost centre observers, Knowledge folders, approvals... But
 * they were filled BY HAND, while the groups a team already keeps - Entra ID or Active
 * Directory groups, which the directory import copies into directory_groups /
 * directory_group_members - could only be used where a feature asked for them by name (form
 * audiences). A team that limits a form to a directory group then had to re-type every member
 * into a People group for the form's lookup. "Not feasible in a larger scale."
 *
 * So a People group can INCLUDE directory groups, and their members are copied in:
 *
 *   - after every directory import (Entra ID: includes/entra_sync.php, Active Directory:
 *     includes/directory_sync.php - beside the licence seats from groups, GH #578), and at
 *     once when a directory group is added to or taken off a People group;
 *   - a copied member is marked with the directory group it came from
 *     (knowledge_user_group_members.source_dir_group_id);
 *   - one who is in NONE of the included groups any more (or has left - only active people
 *     count) is taken out; a member added by hand (source_dir_group_id NULL) is never touched,
 *     and keeps their place after leaving the directory group;
 *   - adding someone by hand who was copied makes them a hand-added member.
 *
 * Copied, not looked up live, ON PURPOSE: 28 files check People group membership against
 * knowledge_user_group_members, and every one of them keeps working unchanged. The delay is
 * the directory import's own - the directory groups themselves are only refreshed then.
 *
 * Writes are for administrators only, as every People group write is: adding a directory
 * group to a People group is a grant (see api/tickets/user_groups.php).
 *
 * @wiki People-Groups-Developer-Guide
 */

require_once __DIR__ . '/../service_context.php';   // ServiceError

final class PeopleGroupDirectory
{
    /** Has Database Verification added the link table and the marker column? */
    public static function ready(PDO $conn): bool
    {
        static $ready = [];
        $k = spl_object_id($conn);
        if (!isset($ready[$k])) {
            try {
                $conn->query('SELECT 1 FROM people_group_directory_links LIMIT 0');
                $conn->query('SELECT source_dir_group_id FROM knowledge_user_group_members LIMIT 0');
                $conn->query('SELECT 1 FROM directory_group_members LIMIT 0');
                $ready[$k] = true;
            } catch (Throwable $e) { $ready[$k] = false; }
        }
        return $ready[$k];
    }

    /** Are there any directory groups to include (has a directory import brought some in)? */
    public static function anyDirectoryGroups(PDO $conn): bool
    {
        if (!self::ready($conn)) return false;
        return (bool)$conn->query('SELECT 1 FROM directory_groups WHERE is_active = 1 LIMIT 1')->fetchColumn();
    }

    /**
     * The directory groups a People group includes, with how many active people are in each.
     * A directory group the import no longer finds is kept and flagged (active false).
     *
     * @return list<array{id:int, name:string, members:int, active:bool}>
     */
    public static function linksFor(PDO $conn, int $groupId): array
    {
        if (!self::ready($conn)) return [];
        $st = $conn->prepare(
            "SELECT g.id, g.display_name, g.is_active,
                    (SELECT COUNT(*) FROM directory_group_members m JOIN users u ON u.id = m.user_id AND u.is_active = 1
                      WHERE m.group_id = g.id) AS members
               FROM people_group_directory_links l
               JOIN directory_groups g ON g.id = l.directory_group_id
              WHERE l.group_id = ?
           ORDER BY g.display_name");
        $st->execute([$groupId]);
        return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => (string)$r['display_name'],
                                    'members' => (int)$r['members'], 'active' => (bool)(int)$r['is_active']],
                         $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Directory groups to choose from, by name - active ones only.
     *
     * @return list<array{id:int, name:string, members:int}>
     */
    public static function searchDirectoryGroups(PDO $conn, string $q): array
    {
        if (!self::ready($conn)) return [];
        $st = $conn->prepare(
            "SELECT g.id, g.display_name, g.member_count FROM directory_groups g
              WHERE g.is_active = 1 AND g.display_name LIKE ? ORDER BY g.display_name LIMIT 20");
        $st->execute(['%' . str_replace(['%', '_'], ['\\%', '\\_'], trim($q)) . '%']);
        return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => (string)$r['display_name'], 'members' => (int)$r['member_count']],
                         $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Include a directory group in a People group, then copy its members in at once.
     *
     * @return array{added:int, removed:int}
     */
    public static function addLink(PDO $conn, int $analystId, int $groupId, int $dirGroupId): array
    {
        self::assertReady($conn);
        self::assertGroup($conn, $groupId);
        $g = $conn->prepare('SELECT 1 FROM directory_groups WHERE id = ? AND is_active = 1');
        $g->execute([$dirGroupId]);
        if (!$g->fetchColumn()) throw new ServiceError('not_found', 'not_found', 'That directory group was not found.');
        $conn->prepare('INSERT IGNORE INTO people_group_directory_links (group_id, directory_group_id, added_by_analyst_id) VALUES (?, ?, ?)')
             ->execute([$groupId, $dirGroupId, $analystId ?: null]);
        return self::syncGroup($conn, $groupId);
    }

    /**
     * Stop including a directory group: the members it brought go, unless another included
     * directory group still holds them (then they are re-marked with that one).
     *
     * @return array{added:int, removed:int}
     */
    public static function removeLink(PDO $conn, int $groupId, int $dirGroupId): array
    {
        self::assertReady($conn);
        self::assertGroup($conn, $groupId);
        $conn->prepare('DELETE FROM people_group_directory_links WHERE group_id = ? AND directory_group_id = ?')->execute([$groupId, $dirGroupId]);
        return self::syncGroup($conn, $groupId);
    }

    /**
     * Bring one People group's copied members in step with its directory groups now.
     *
     * TRAP: only rows with a source_dir_group_id are ever removed or re-marked here. A member
     * added by hand stays whatever the directory says - the reason the marker exists.
     *
     * @return array{added:int, removed:int}
     */
    public static function syncGroup(PDO $conn, int $groupId): array
    {
        $out = ['added' => 0, 'removed' => 0];
        if (!self::ready($conn)) return $out;
        $want = self::members($conn, $groupId);   // user_id => the first directory group that holds them
        $st = $conn->prepare("SELECT member_id, source_dir_group_id FROM knowledge_user_group_members
                               WHERE group_id = ? AND member_type = 'user'");
        $st->execute([$groupId]);
        $have = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $have[(int)$r['member_id']] = $r['source_dir_group_id'] === null ? null : (int)$r['source_dir_group_id'];

        $del = $conn->prepare("DELETE FROM knowledge_user_group_members
                                WHERE group_id = ? AND member_type = 'user' AND member_id = ? AND source_dir_group_id IS NOT NULL");
        $mark = $conn->prepare("UPDATE knowledge_user_group_members SET source_dir_group_id = ?
                                 WHERE group_id = ? AND member_type = 'user' AND member_id = ? AND source_dir_group_id IS NOT NULL");
        foreach ($have as $uid => $src) {
            if ($src === null) continue;                              // added by hand - never touched
            if (!isset($want[$uid])) { $del->execute([$groupId, $uid]); $out['removed']++; continue; }
            if ($want[$uid] !== $src && !self::stillIn($conn, $groupId, $uid, $src)) {
                $mark->execute([$want[$uid], $groupId, $uid]);       // its group was taken off; another holds them
            }
        }
        $ins = $conn->prepare("INSERT IGNORE INTO knowledge_user_group_members (group_id, member_type, member_id, source_dir_group_id, created_datetime)
                               VALUES (?, 'user', ?, ?, UTC_TIMESTAMP())");
        foreach ($want as $uid => $dgid) {
            if (array_key_exists($uid, $have)) continue;              // already a member, either way
            $ins->execute([$groupId, $uid, $dgid]);
            $out['added'] += $ins->rowCount();
        }
        return $out;
    }

    /**
     * After a directory import: every People group that includes one of this provider's groups.
     * Called by includes/entra_sync.php and includes/directory_sync.php beside the licence seats
     * from groups. Never throws - a failure is logged and the import carries on.
     *
     * @return array{groups:int, added:int, removed:int}
     */
    public static function syncProvider(PDO $conn, int $providerId): array
    {
        $out = ['groups' => 0, 'added' => 0, 'removed' => 0];
        if (!self::ready($conn)) return $out;
        try {
            $st = $conn->prepare('SELECT DISTINCT l.group_id FROM people_group_directory_links l
                                    JOIN directory_groups g ON g.id = l.directory_group_id
                                    JOIN knowledge_user_groups pg ON pg.id = l.group_id AND pg.is_active = 1
                                   WHERE g.provider_id = ?');
            $st->execute([$providerId]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $gid) {
                $r = self::syncGroup($conn, (int)$gid);
                $out['groups']++;
                $out['added'] += $r['added'];
                $out['removed'] += $r['removed'];
            }
        } catch (Throwable $e) {
            error_log('[people groups] directory copy for provider ' . $providerId . ': ' . $e->getMessage());
        }
        return $out;
    }

    /**
     * The active people in a People group's (active) directory groups: user_id => the first
     * directory group that holds them, so a member can say where they came from.
     *
     * @return array<int,int>
     */
    private static function members(PDO $conn, int $groupId): array
    {
        $st = $conn->prepare(
            "SELECT m.user_id, MIN(m.group_id) AS dgid
               FROM people_group_directory_links l
               JOIN directory_groups g ON g.id = l.directory_group_id AND g.is_active = 1
               JOIN directory_group_members m ON m.group_id = g.id
               JOIN users u ON u.id = m.user_id AND u.is_active = 1
              WHERE l.group_id = ?
           GROUP BY m.user_id");
        $st->execute([$groupId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['user_id']] = (int)$r['dgid'];
        return $out;
    }

    /** Is this person still in this directory group, and is it still included? */
    private static function stillIn(PDO $conn, int $groupId, int $userId, int $dirGroupId): bool
    {
        $st = $conn->prepare("SELECT 1 FROM people_group_directory_links l
                                JOIN directory_groups g ON g.id = l.directory_group_id AND g.is_active = 1
                                JOIN directory_group_members m ON m.group_id = g.id AND m.user_id = ?
                               WHERE l.group_id = ? AND l.directory_group_id = ? LIMIT 1");
        $st->execute([$userId, $groupId, $dirGroupId]);
        return (bool)$st->fetchColumn();
    }

    private static function assertReady(PDO $conn): void
    {
        if (!self::ready($conn)) throw new ServiceError('validation', 'disabled', 'Run System -> Database Verification first.');
    }

    private static function assertGroup(PDO $conn, int $groupId): void
    {
        $st = $conn->prepare('SELECT 1 FROM knowledge_user_groups WHERE id = ? AND is_active = 1');
        $st->execute([$groupId]);
        if (!$st->fetchColumn()) throw new ServiceError('not_found', 'not_found', 'Group not found.');
    }
}
