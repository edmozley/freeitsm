<?php
/**
 * Licence seats and software added to an asset by hand (GH #437, @bbieganski).
 *
 * SEATS - software_licence_assignments
 * ------------------------------------
 * A licence has a quantity (its seats). A seat is given to a PERSON (users) or an
 * ASSET, so the licence can say "22 of 25 used" and who has them, and a person's page,
 * an asset and the portal can say which licences they use.
 *
 *  - Per User licences take people, Per Device licences take assets; Site, Concurrent,
 *    Other and unset take either - a site licence is often tracked against machines in
 *    one place and people in another.
 *  - TRAP: going over the quantity is ALLOWED and flagged, never refused. A desk that is
 *    over has usually already handed the software out and is waiting for a true-up; a
 *    refusal would only make the record wrong. The licence list shows it in red.
 *  - A removed seat is kept (removed_datetime), so the licence keeps its history.
 *  - Licences are not per company, but people and assets are: a seat can only be given
 *    to somebody or something the analyst can see, and one for another company's person
 *    or asset is counted but not named.
 *
 * SOFTWARE ON AN ASSET BY HAND - software_inventory_detail, source 'manual'
 * --------------------------------------------------------------------------
 * The agent and Intune list what is installed and keep it right as things change; this
 * is for the machines they cannot reach (a Mac, a server where no agent may run, an
 * estate starting by hand). A manual row is the same table every screen already reads,
 * marked source = 'manual' - each source only ever reconciles its own rows
 * (AssetInventoryService, intune.php), so the agent never removes one. Only a manual
 * row can be removed by hand.
 *
 * @wiki Licence-Seats-Developer-Guide
 */

require_once __DIR__ . '/../service_context.php';   // ServiceError
require_once __DIR__ . '/../tenancy.php';
require_once __DIR__ . '/../entity_links.php';   // entityLink()

final class SoftwareSeats
{
    /** How each licence type is counted: which kinds of holder it takes. */
    private const TAKES = ['Per User' => ['person'], 'Per Device' => ['asset']];

    /** Has Database Verification made the table? */
    public static function ready(PDO $conn): bool
    {
        static $ready = [];
        $k = spl_object_id($conn);
        if (!isset($ready[$k])) {
            try { $conn->query("SELECT 1 FROM software_licence_assignments LIMIT 0"); $ready[$k] = true; }
            catch (Throwable $e) { $ready[$k] = false; }
        }
        return $ready[$k];
    }

    /** The kinds of holder a licence of this type takes: ['person'], ['asset'] or both. */
    public static function takes(?string $licenceType): array
    {
        return self::TAKES[(string)$licenceType] ?? ['person', 'asset'];
    }

    /** Seats in use per licence id. @param int[] $licenceIds @return array<int,int> */
    public static function used(PDO $conn, array $licenceIds): array
    {
        $ids = array_values(array_filter(array_map('intval', $licenceIds)));
        if (!$ids || !self::ready($conn)) return [];
        $in = implode(',', $ids);
        $out = [];
        foreach ($conn->query("SELECT licence_id, COUNT(*) n FROM software_licence_assignments
                                WHERE removed_datetime IS NULL AND licence_id IN ($in) GROUP BY licence_id") as $r) {
            $out[(int)$r['licence_id']] = (int)$r['n'];
        }
        return $out;
    }

    /**
     * A licence's seats for the licence window: who has them (named only where the analyst
     * may see them), and the last removed ones as history.
     */
    public static function forLicence(PDO $conn, int $analystId, int $licenceId): array
    {
        $lic = self::licence($conn, $licenceId);
        // GH #578: seats filled from a directory group say which one.
        require_once __DIR__ . '/software_seat_groups.php';
        $groups = SoftwareSeatGroups::ready($conn);
        $rows = $conn->prepare(
            "SELECT s.id, s.user_id, s.asset_id, s.note, s.assigned_datetime, s.removed_datetime,
                    COALESCE(NULLIF(u.display_name, ''), u.email) AS person, u.email AS person_email,
                    COALESCE(NULLIF(a.hostname, ''), a.asset_tag) AS asset, a.manufacturer, a.model,
                    ab.full_name AS assigned_by, rb.full_name AS removed_by,
                    " . ($groups ? 's.source_group_id, dg.display_name AS from_group' : 'NULL AS source_group_id, NULL AS from_group') . "
               FROM software_licence_assignments s
          LEFT JOIN users u ON u.id = s.user_id
          LEFT JOIN assets a ON a.id = s.asset_id
          LEFT JOIN analysts ab ON ab.id = s.assigned_by_analyst_id
          LEFT JOIN analysts rb ON rb.id = s.removed_by_analyst_id
          " . ($groups ? 'LEFT JOIN directory_groups dg ON dg.id = s.source_group_id' : '') . "
              WHERE s.licence_id = ?
           ORDER BY s.removed_datetime IS NULL DESC, s.removed_datetime DESC, s.assigned_datetime DESC
              LIMIT 500");
        $rows->execute([$licenceId]);
        $seats = []; $history = [];
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $isPerson = $r['user_id'] !== null;
            $id = (int)($isPerson ? $r['user_id'] : $r['asset_id']);
            $visible = $isPerson ? analystCanAccessUser($conn, $analystId, $id) : analystCanAccessAsset($conn, $analystId, $id);
            $row = [
                'id'          => (int)$r['id'],
                'kind'        => $isPerson ? 'person' : 'asset',
                'holder_id'   => $visible ? $id : null,
                'name'        => $visible ? (string)($isPerson ? ($r['person'] ?? '') : ($r['asset'] ?? '')) : null,
                'detail'      => $visible ? ($isPerson ? ($r['person_email'] ?? '') : trim(($r['manufacturer'] ?? '') . ' ' . ($r['model'] ?? ''))) : '',
                'url'         => $visible ? entityLink($isPerson ? 'person' : 'asset', $id) : null,
                'note'        => $visible ? $r['note'] : null,
                'assigned'    => $r['assigned_datetime'],
                'assigned_by' => $r['assigned_by'],
                'removed'     => $r['removed_datetime'],
                'removed_by'  => $r['removed_by'],
                // GH #578: from a group, and given or taken back by the directory sync (no analyst).
                'from_group'  => $r['source_group_id'] !== null ? (string)($r['from_group'] ?? '') : null,
            ];
            if ($r['removed_datetime'] === null) $seats[] = $row; elseif (count($history) < 50) $history[] = $row;
        }
        return [
            'licence' => $lic + ['takes' => self::takes($lic['licence_type']), 'used' => count($seats),
                                 'over' => $lic['quantity'] !== null && count($seats) > (int)$lic['quantity']],
            'seats'   => $seats,
            'history' => $history,
            // GH #578: the groups that fill it, and how many people they hold together.
            'groups_ready'  => $groups,
            'groups'        => $groups ? SoftwareSeatGroups::groupsFor($conn, $licenceId) : [],
            'group_members' => $groups ? SoftwareSeatGroups::memberTotal($conn, $licenceId) : 0,
        ];
    }

    /**
     * Give a seat of $licenceId to a person or an asset. Over the quantity is allowed and
     * reported (see the header); the same holder twice is refused.
     *
     * @return array{seat_id:int, used:int, quantity:?int, over:bool}
     */
    public static function assign(PDO $conn, int $analystId, int $licenceId, string $kind, int $holderId, string $note = ''): array
    {
        if (!self::ready($conn)) throw new ServiceError('validation', 'disabled', 'Run System → Database Verification first.');
        $lic = self::licence($conn, $licenceId);
        if (!in_array($kind, ['person', 'asset'], true)) throw new ServiceError('validation', 'invalid_field', 'A seat goes to a person or an asset.');
        if (!in_array($kind, self::takes($lic['licence_type']), true)) {
            throw new ServiceError('validation', 'invalid_field', $kind === 'person'
                ? 'This licence is counted per device: give its seats to assets.'
                : 'This licence is counted per user: give its seats to people.');
        }
        $visible = $kind === 'person' ? analystCanAccessUser($conn, $analystId, $holderId) : analystCanAccessAsset($conn, $analystId, $holderId);
        $exists = $conn->prepare($kind === 'person' ? "SELECT 1 FROM users WHERE id = ?" : "SELECT 1 FROM assets WHERE id = ?");
        $exists->execute([$holderId]);
        if ($holderId <= 0 || !$visible || !$exists->fetchColumn()) {
            throw new ServiceError('not_found', 'not_found', $kind === 'person' ? 'Person not found.' : 'Asset not found.');
        }
        $col = $kind === 'person' ? 'user_id' : 'asset_id';
        $dup = $conn->prepare("SELECT 1 FROM software_licence_assignments WHERE licence_id = ? AND $col = ? AND removed_datetime IS NULL");
        $dup->execute([$licenceId, $holderId]);
        if ($dup->fetchColumn()) throw new ServiceError('conflict', 'conflict', $kind === 'person' ? 'That person already has a seat.' : 'That asset already has a seat.');
        $note = trim(preg_replace('/\s+/u', ' ', $note));
        $conn->prepare("INSERT INTO software_licence_assignments (licence_id, $col, note, assigned_by_analyst_id, assigned_datetime)
                        VALUES (?, ?, ?, ?, UTC_TIMESTAMP())")
             ->execute([$licenceId, $holderId, $note !== '' ? mb_substr($note, 0, 255) : null, $analystId ?: null]);
        $seatId = (int)$conn->lastInsertId();
        $used = self::used($conn, [$licenceId])[$licenceId] ?? 0;
        return ['seat_id' => $seatId, 'used' => $used, 'quantity' => $lic['quantity'],
                'over' => $lic['quantity'] !== null && $used > (int)$lic['quantity']];
    }

    /** Take a seat back. Kept as history. A seat for a holder the analyst cannot see is not theirs to remove. */
    public static function remove(PDO $conn, int $analystId, int $seatId): int
    {
        if (!self::ready($conn)) throw new ServiceError('validation', 'disabled', 'Run System → Database Verification first.');
        $st = $conn->prepare("SELECT licence_id, user_id, asset_id FROM software_licence_assignments WHERE id = ? AND removed_datetime IS NULL");
        $st->execute([$seatId]);
        $s = $st->fetch(PDO::FETCH_ASSOC);
        if (!$s) throw new ServiceError('not_found', 'not_found', 'That seat is not in use.');
        $ok = $s['user_id'] !== null ? analystCanAccessUser($conn, $analystId, (int)$s['user_id']) : analystCanAccessAsset($conn, $analystId, (int)$s['asset_id']);
        if (!$ok) throw new ServiceError('not_found', 'not_found', 'That seat is not in use.');
        // GH #578: a seat from a directory group belongs to the group. TRAP: taking it back by
        // hand would only be undone at the next directory import, so it is refused with why.
        require_once __DIR__ . '/software_seat_groups.php';
        if (SoftwareSeatGroups::ready($conn)) {
            $g = $conn->prepare('SELECT dg.display_name FROM software_licence_assignments s JOIN directory_groups dg ON dg.id = s.source_group_id WHERE s.id = ?');
            $g->execute([$seatId]);
            $gname = $g->fetchColumn();
            if ($gname !== false) {
                throw new ServiceError('conflict', 'from_group', 'This seat comes from the group ' . $gname . '. Take the person out of the group in the directory, or stop filling the licence from that group.');
            }
        }
        $conn->prepare("UPDATE software_licence_assignments SET removed_datetime = UTC_TIMESTAMP(), removed_by_analyst_id = ? WHERE id = ? AND removed_datetime IS NULL")
             ->execute([$analystId ?: null, $seatId]);
        return (int)$s['licence_id'];
    }

    /**
     * The licences a person uses: their own seats, and the seats of the assets they hold
     * (users_assets) - "licences assigned to them or their devices", as asked.
     */
    public static function forPerson(PDO $conn, int $userId): array
    {
        if (!self::ready($conn)) return [];
        $st = $conn->prepare(
            "SELECT s.id, l.id AS licence_id, ap.display_name AS app, ap.publisher, l.licence_type, l.status, l.renewal_date,
                    s.asset_id, COALESCE(NULLIF(a.hostname, ''), a.asset_tag) AS asset, s.assigned_datetime
               FROM software_licence_assignments s
               JOIN software_licences l ON l.id = s.licence_id
               JOIN software_inventory_apps ap ON ap.id = l.app_id
          LEFT JOIN assets a ON a.id = s.asset_id
              WHERE s.removed_datetime IS NULL
                AND (s.user_id = ? OR s.asset_id IN (SELECT ua.asset_id FROM users_assets ua WHERE ua.user_id = ?))
           ORDER BY ap.display_name");
        $st->execute([$userId, $userId]);
        return array_map(fn($r) => [
            'seat_id' => (int)$r['id'], 'licence_id' => (int)$r['licence_id'], 'app' => $r['app'], 'publisher' => $r['publisher'],
            'type' => $r['licence_type'], 'status' => $r['status'], 'renewal_date' => $r['renewal_date'],
            'via_asset_id' => $r['asset_id'] !== null ? (int)$r['asset_id'] : null, 'via_asset' => $r['asset'],
            'assigned' => $r['assigned_datetime'],
        ], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** The licences with a seat on an asset. */
    public static function forAsset(PDO $conn, int $assetId): array
    {
        if (!self::ready($conn)) return [];
        $st = $conn->prepare(
            "SELECT s.id, l.id AS licence_id, ap.display_name AS app, l.licence_type, l.status, s.note, s.assigned_datetime
               FROM software_licence_assignments s
               JOIN software_licences l ON l.id = s.licence_id
               JOIN software_inventory_apps ap ON ap.id = l.app_id
              WHERE s.removed_datetime IS NULL AND s.asset_id = ?
           ORDER BY ap.display_name");
        $st->execute([$assetId]);
        return array_map(fn($r) => ['seat_id' => (int)$r['id'], 'licence_id' => (int)$r['licence_id'], 'app' => $r['app'],
            'type' => $r['licence_type'], 'status' => $r['status'], 'note' => $r['note'], 'assigned' => $r['assigned_datetime']],
            $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** People or assets to give a seat to, in the analyst's companies. At most 20. */
    public static function search(PDO $conn, int $analystId, string $kind, string $q): array
    {
        $q = trim($q);
        if (mb_strlen($q) < 2) return [];
        $like = '%' . $q . '%';
        if ($kind === 'person') {
            [$t, $tArgs] = activeTenantReadFilter($conn, $analystId, 'u');
            $st = $conn->prepare("SELECT u.id, COALESCE(NULLIF(u.display_name, ''), u.email) AS name, u.email AS detail
                                    FROM users u WHERE (u.display_name LIKE ? OR u.email LIKE ? OR u.username LIKE ?) $t
                                ORDER BY u.display_name LIMIT 20");
            $st->execute(array_merge([$like, $like, $like], $tArgs));
        } else {
            [$t, $tArgs] = activeTenantReadFilter($conn, $analystId, 'a');
            $st = $conn->prepare("SELECT a.id, COALESCE(NULLIF(a.hostname, ''), a.asset_tag, CONCAT('#', a.id)) AS name,
                                         TRIM(CONCAT(COALESCE(a.manufacturer, ''), ' ', COALESCE(a.model, ''))) AS detail
                                    FROM assets a WHERE (a.hostname LIKE ? OR a.asset_tag LIKE ? OR a.service_tag LIKE ? OR a.model LIKE ?) $t
                                ORDER BY a.hostname LIMIT 20");
            $st->execute(array_merge([$like, $like, $like, $like], $tArgs));
        }
        return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'detail' => (string)$r['detail']], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    // ── Software on an asset by hand ────────────────────────────────────

    /** Applications to choose from when adding software to an asset by hand. At most 20. */
    public static function searchApps(PDO $conn, string $q): array
    {
        $q = trim($q);
        if (mb_strlen($q) < 2) return [];
        $st = $conn->prepare("SELECT id, display_name, publisher FROM software_inventory_apps
                               WHERE display_name LIKE ? OR publisher LIKE ? ORDER BY display_name LIMIT 20");
        $st->execute(['%' . $q . '%', '%' . $q . '%']);
        return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['display_name'], 'publisher' => $r['publisher']], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Record an application on an asset by hand (source 'manual'). The same application twice by hand is refused. */
    public static function addManualSoftware(PDO $conn, int $analystId, int $assetId, int $appId, string $version = ''): void
    {
        if ($assetId <= 0 || !analystCanAccessAsset($conn, $analystId, $assetId)) throw new ServiceError('not_found', 'not_found', 'Asset not found.');
        $app = $conn->prepare("SELECT 1 FROM software_inventory_apps WHERE id = ?");
        $app->execute([$appId]);
        if (!$app->fetchColumn()) throw new ServiceError('not_found', 'not_found', 'Application not found.');
        $dup = $conn->prepare("SELECT 1 FROM software_inventory_detail WHERE host_id = ? AND app_id = ? AND source = 'manual'");
        $dup->execute([$assetId, $appId]);
        if ($dup->fetchColumn()) throw new ServiceError('conflict', 'conflict', 'That application is already on this asset.');
        $version = trim($version);
        $conn->prepare("INSERT INTO software_inventory_detail (host_id, app_id, display_version, source, created_at, last_seen)
                        VALUES (?, ?, ?, 'manual', UTC_TIMESTAMP(), UTC_TIMESTAMP())")
             ->execute([$assetId, $appId, $version !== '' ? mb_substr($version, 0, 100) : null]);
    }

    /** Remove an application added by hand. What the agent or Intune found is theirs to keep right. */
    public static function removeManualSoftware(PDO $conn, int $analystId, int $assetId, int $appId): void
    {
        if ($assetId <= 0 || !analystCanAccessAsset($conn, $analystId, $assetId)) throw new ServiceError('not_found', 'not_found', 'Asset not found.');
        $st = $conn->prepare("DELETE FROM software_inventory_detail WHERE host_id = ? AND app_id = ? AND source = 'manual'");
        $st->execute([$assetId, $appId]);
        if ($st->rowCount() === 0) throw new ServiceError('not_found', 'not_found', 'That application was not added by hand on this asset.');
    }

    /** The licence row, or not found. */
    private static function licence(PDO $conn, int $licenceId): array
    {
        $st = $conn->prepare("SELECT l.id, l.licence_type, l.quantity, l.status, ap.display_name AS app
                                FROM software_licences l JOIN software_inventory_apps ap ON ap.id = l.app_id WHERE l.id = ?");
        $st->execute([$licenceId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) throw new ServiceError('not_found', 'not_found', 'Licence not found.');
        $r['id'] = (int)$r['id'];
        $r['quantity'] = $r['quantity'] !== null ? (int)$r['quantity'] : null;
        return $r;
    }

    /**
     * Licences with their seats used and free, and renewal dates - install-wide, as the
     * licence list shows them (licences belong to no company). Names nobody. For the
     * licence_status tool (MCP expansion Wave 1).
     *
     * @param array $f  q: application or publisher words; renewing_within: days (only licences
     *                  renewing by then); over_only: bool; include_inactive: bool (default only Active)
     */
    public static function licenceStatus(PDO $conn, array $f = []): array
    {
        $where = []; $args = [];
        if (empty($f['include_inactive'])) $where[] = "l.status = 'Active'";
        $q = trim((string)($f['q'] ?? ''));
        if ($q !== '') { $where[] = '(a.display_name LIKE ? OR a.publisher LIKE ?)'; array_push($args, "%$q%", "%$q%"); }
        if (isset($f['renewing_within'])) {
            $where[] = 'l.renewal_date IS NOT NULL AND l.renewal_date <= ?';
            $args[] = gmdate('Y-m-d', strtotime('+' . max(0, min(730, (int)$f['renewing_within'])) . ' days'));
        }
        $st = $conn->prepare("SELECT l.id, a.display_name AS app, a.publisher, l.licence_type, l.licence_term, l.quantity,
                                     l.renewal_date, l.status
                                FROM software_licences l JOIN software_inventory_apps a ON a.id = l.app_id"
                           . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . "
                            ORDER BY (l.renewal_date IS NULL), l.renewal_date, a.display_name LIMIT 200");
        $st->execute($args);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $used = self::ready($conn) ? self::used($conn, array_column($rows, 'id')) : [];
        $out = [];
        foreach ($rows as $r) {
            $n = $used[(int)$r['id']] ?? 0;
            $qty = $r['quantity'] !== null ? (int)$r['quantity'] : null;
            $r['used'] = self::ready($conn) ? $n : null;
            $r['over'] = $qty !== null && $r['used'] !== null && $n > $qty;
            if (!empty($f['over_only']) && !$r['over']) continue;
            $out[] = $r;
        }
        return $out;
    }

    /**
     * The machines an application is installed on, as a reader may see them - the Software
     * screens' machine lists and the who_uses tool share this (MCP expansion Wave 1).
     *
     * TRAP: an application is install-wide, its machines are not - assets belong to a
     * company. The same rule as seats (header): every machine is COUNTED, only the
     * reader's are NAMED. Before this, the machine lists named every company's machines.
     *
     * @param array $reader  ['analyst_id' => int, 'company_scope' => ?int[]] - company_scope narrows
     * @param ?string $version  only this version ('Unknown' = none recorded), or null for all
     * @return array{rows: array, hidden: int}  hidden = machines in companies the reader may not see
     */
    public static function machinesFor(PDO $conn, array $reader, int $appId, ?string $version = null): array
    {
        $where = 'd.app_id = ?'; $args = [$appId];
        if ($version !== null) { $where .= " AND COALESCE(d.display_version, 'Unknown') = ?"; $args[] = $version; }
        [$cSql, $cArgs] = readerCompanySql($conn, $reader, 'h.tenant_id');
        $all = $conn->prepare("SELECT COUNT(DISTINCT d.host_id) FROM software_inventory_detail d INNER JOIN assets h ON h.id = d.host_id WHERE $where");
        $all->execute($args);
        $st = $conn->prepare("SELECT h.id AS asset_id, d.source, h.hostname, d.display_version, d.install_date,
                                     DATE_FORMAT(d.last_seen, '%Y-%m-%d') AS last_seen
                                FROM software_inventory_detail d
                          INNER JOIN assets h ON h.id = d.host_id
                               WHERE $where $cSql
                            ORDER BY h.hostname ASC");
        $st->execute(array_merge($args, $cArgs));
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $seen = count(array_unique(array_column($rows, 'asset_id')));
        return ['rows' => $rows, 'hidden' => max(0, (int)$all->fetchColumn() - $seen)];
    }
}
