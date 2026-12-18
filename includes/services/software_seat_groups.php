<?php
/**
 * Licence seats filled from directory groups (GH #578, @BWS-Support).
 *
 * A licence can name one or more directory groups (Entra ID or Active Directory, as the
 * directory import keeps them in directory_groups / directory_group_members). Their
 * members get a seat, and the seats are kept in step after every directory import:
 *
 *   - a member with no seat on the licence gets one, marked with the group it came from
 *     (software_licence_assignments.source_group_id) and given by "Directory sync";
 *   - a group seat whose person is in NONE of the licence's groups any more (or has left -
 *     only active people count) is removed, and kept as an earlier holder;
 *   - a seat given by hand (source_group_id NULL) is never touched - a member who already
 *     has one gets no second seat, and keeps it after leaving the group (decision 1);
 *   - every member is filled even past the quantity, which then shows red like any
 *     over-allocation (decision 3, closest to ITIL software asset management: record what
 *     is really used, then true up);
 *   - direct members only, as the import records them (decision 4); people, not devices -
 *     a Per device licence is not offered a group (decision 2, devices later).
 *
 * Design and decisions: wiki Licence-Seats-From-Groups-Design.
 *
 * @wiki Licence-Seats-Developer-Guide
 */

require_once __DIR__ . '/../service_context.php';   // ServiceError
require_once __DIR__ . '/software_seats.php';

final class SoftwareSeatGroups
{
    /** Has Database Verification added the table and the marker column? */
    public static function ready(PDO $conn): bool
    {
        static $ready = [];
        $k = spl_object_id($conn);
        if (!isset($ready[$k])) {
            try {
                $conn->query('SELECT 1 FROM software_licence_groups LIMIT 0');
                $conn->query('SELECT source_group_id FROM software_licence_assignments LIMIT 0');
                $conn->query('SELECT 1 FROM directory_group_members LIMIT 0');
                $ready[$k] = true;
            } catch (Throwable $e) { $ready[$k] = false; }
        }
        return $ready[$k];
    }

    /**
     * The groups that fill a licence, with how many active people are in each now.
     *
     * @return list<array{id:int, name:string, members:int, active:bool}>
     */
    public static function groupsFor(PDO $conn, int $licenceId): array
    {
        if (!self::ready($conn)) return [];
        $st = $conn->prepare(
            "SELECT g.id, g.display_name, g.is_active,
                    (SELECT COUNT(*) FROM directory_group_members m JOIN users u ON u.id = m.user_id AND u.is_active = 1
                      WHERE m.group_id = g.id) AS members
               FROM software_licence_groups lg
               JOIN directory_groups g ON g.id = lg.group_id
              WHERE lg.licence_id = ?
           ORDER BY g.display_name");
        $st->execute([$licenceId]);
        return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => (string)$r['display_name'],
                                    'members' => (int)$r['members'], 'active' => (bool)(int)$r['is_active']],
                         $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** How many different active people the licence's groups hold together (a person in two counts once). */
    public static function memberTotal(PDO $conn, int $licenceId): int
    {
        return count(self::members($conn, $licenceId));
    }

    /**
     * Directory groups to choose from, by name - active ones only.
     *
     * @return list<array{id:int, name:string, members:int}>
     */
    public static function searchGroups(PDO $conn, string $q): array
    {
        if (!self::ready($conn)) return [];
        $q = trim($q);
        $st = $conn->prepare(
            "SELECT g.id, g.display_name, g.member_count FROM directory_groups g
              WHERE g.is_active = 1 AND g.display_name LIKE ? ORDER BY g.display_name LIMIT 20");
        $st->execute(['%' . str_replace(['%', '_'], ['\\%', '\\_'], $q) . '%']);
        return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => (string)$r['display_name'], 'members' => (int)$r['member_count']],
                         $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Fill a licence from a group, then bring its seats in step at once.
     *
     * @return array{added:int, removed:int}
     */
    public static function addGroup(PDO $conn, int $analystId, int $licenceId, int $groupId): array
    {
        if (!self::ready($conn)) throw new ServiceError('validation', 'disabled', 'Run System → Database Verification first.');
        $lic = self::licence($conn, $licenceId);
        if (!in_array('person', SoftwareSeats::takes($lic['licence_type']), true)) {
            throw new ServiceError('validation', 'invalid_field', 'This licence is counted per device, and a group gives seats to people.');
        }
        $g = $conn->prepare('SELECT 1 FROM directory_groups WHERE id = ? AND is_active = 1');
        $g->execute([$groupId]);
        if (!$g->fetchColumn()) throw new ServiceError('not_found', 'not_found', 'That group was not found.');
        $conn->prepare('INSERT IGNORE INTO software_licence_groups (licence_id, group_id, added_by_analyst_id) VALUES (?, ?, ?)')
             ->execute([$licenceId, $groupId, $analystId ?: null]);
        return self::syncLicence($conn, $licenceId);
    }

    /**
     * Stop filling a licence from a group: the seats it gave go, unless another of the
     * licence's groups still holds the person.
     *
     * @return array{added:int, removed:int}
     */
    public static function removeGroup(PDO $conn, int $analystId, int $licenceId, int $groupId): array
    {
        if (!self::ready($conn)) throw new ServiceError('validation', 'disabled', 'Run System → Database Verification first.');
        self::licence($conn, $licenceId);
        $conn->prepare('DELETE FROM software_licence_groups WHERE licence_id = ? AND group_id = ?')->execute([$licenceId, $groupId]);
        return self::syncLicence($conn, $licenceId);
    }

    /**
     * Bring one licence's group seats in step with its groups now.
     *
     * TRAP: only rows with a source_group_id are ever removed here. A seat given by hand
     * stays whatever the groups say - that is decision 1, and the reason the marker exists.
     *
     * @return array{added:int, removed:int}
     */
    public static function syncLicence(PDO $conn, int $licenceId): array
    {
        $out = ['added' => 0, 'removed' => 0];
        if (!self::ready($conn)) return $out;
        $members = self::members($conn, $licenceId);   // user_id => the first of their groups
        $st = $conn->prepare('SELECT id, user_id, source_group_id FROM software_licence_assignments
                               WHERE licence_id = ? AND removed_datetime IS NULL AND user_id IS NOT NULL');
        $st->execute([$licenceId]);
        $held = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $s) {
            $uid = (int)$s['user_id'];
            if ($s['source_group_id'] !== null && !isset($members[$uid])) {
                $conn->prepare('UPDATE software_licence_assignments SET removed_datetime = UTC_TIMESTAMP(), removed_by_analyst_id = NULL
                                 WHERE id = ? AND removed_datetime IS NULL')->execute([(int)$s['id']]);
                $out['removed']++;
                continue;
            }
            $held[$uid] = true;
        }
        $ins = $conn->prepare('INSERT INTO software_licence_assignments (licence_id, user_id, source_group_id, assigned_by_analyst_id, assigned_datetime)
                               VALUES (?, ?, ?, NULL, UTC_TIMESTAMP())');
        foreach ($members as $uid => $gid) {
            if (isset($held[$uid])) continue;
            $ins->execute([$licenceId, $uid, $gid]);
            $out['added']++;
        }
        return $out;
    }

    /**
     * After a directory import: every licence filled from one of this provider's groups.
     * Called by includes/entra_sync.php and includes/directory_sync.php beside the access
     * services' reconcile. Never throws - a failure is logged and the import carries on.
     *
     * @return array{licences:int, added:int, removed:int}
     */
    public static function syncProvider(PDO $conn, int $providerId): array
    {
        $out = ['licences' => 0, 'added' => 0, 'removed' => 0];
        if (!self::ready($conn)) return $out;
        try {
            $st = $conn->prepare('SELECT DISTINCT lg.licence_id FROM software_licence_groups lg
                                    JOIN directory_groups g ON g.id = lg.group_id WHERE g.provider_id = ?');
            $st->execute([$providerId]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $lid) {
                $r = self::syncLicence($conn, (int)$lid);
                $out['licences']++;
                $out['added'] += $r['added'];
                $out['removed'] += $r['removed'];
            }
        } catch (Throwable $e) {
            error_log('[software seats] group sync for provider ' . $providerId . ': ' . $e->getMessage());
        }
        return $out;
    }

    /**
     * The active people in a licence's (active) groups: user_id => the first group that
     * holds them, so a seat can say where it came from.
     *
     * @return array<int,int>
     */
    private static function members(PDO $conn, int $licenceId): array
    {
        $st = $conn->prepare(
            "SELECT m.user_id, MIN(m.group_id) AS group_id
               FROM software_licence_groups lg
               JOIN directory_groups g ON g.id = lg.group_id AND g.is_active = 1
               JOIN directory_group_members m ON m.group_id = g.id
               JOIN users u ON u.id = m.user_id AND u.is_active = 1
              WHERE lg.licence_id = ?
           GROUP BY m.user_id");
        $st->execute([$licenceId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['user_id']] = (int)$r['group_id'];
        return $out;
    }

    /** The licence row, or not found. */
    private static function licence(PDO $conn, int $licenceId): array
    {
        $st = $conn->prepare('SELECT id, licence_type, quantity FROM software_licences WHERE id = ?');
        $st->execute([$licenceId]);
        $l = $st->fetch(PDO::FETCH_ASSOC);
        if (!$l) throw new ServiceError('not_found', 'not_found', 'Licence not found.');
        return $l;
    }
}
