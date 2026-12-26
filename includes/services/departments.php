<?php
/**
 * DepartmentsService - the rules for saving a ticket department and its teams, ONCE.
 *
 * Shared by Tickets -> Settings -> Departments (api/tickets/save_department.php,
 * save_department_teams.php) and the REST API (api/v1/resources/org_data.php -
 * enterprise readiness: migrating organisational data, which had no import route).
 * Callers check WHO may do it (the tickets.departments permission; on REST also a
 * key for all companies); this layer validates, writes and returns, or throws
 * ServiceError. It never emits HTTP.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * THE RULES (from save_department.php, unchanged)
 *
 *  - A name is required, and is unique (uq_departments_name) - checked here so the
 *    answer is a plain sentence, not a database error.
 *  - GH #218: a department that is the default for new tickets cannot be switched
 *    off - new tickets would quietly start with none.
 *  - Discussion #62: making a department confidential marks the tickets already in
 *    it confidential too; making it normal again changes no ticket (lowering is a
 *    person's decision, ticket by ticket). The count raised is returned.
 *  - GH #560: the default team must be a team that exists, else none.
 *
 * Departments belong to the whole install (no tenant_id): one list every company uses.
 *
 * 🔑 Only the fields sent change. A field missing from $in keeps its stored value
 * (on create: no description, order 0, active, normal, no default team). The screen
 * always sends name, description, order and active, so it behaves as it always did.
 */

require_once __DIR__ . '/../service_context.php';
require_once __DIR__ . '/../ticket_sensitivity.php';
require_once __DIR__ . '/../ticket_department_rules.php';

class DepartmentsService
{
    /** One department, or null. */
    public static function get(PDO $conn, int $id): ?array
    {
        $st = $conn->prepare("SELECT * FROM departments WHERE id = ?");
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** The ids of the teams that work this department, in team order. */
    public static function teamIds(PDO $conn, int $id): array
    {
        $st = $conn->prepare("SELECT dt.team_id FROM department_teams dt JOIN teams t ON t.id = dt.team_id
                              WHERE dt.department_id = ? ORDER BY t.display_order, t.name");
        $st->execute([$id]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Create ($id null) or change a department.
     *
     * @param array $in  any of: name, description, display_order, is_active, default_sensitivity
     *                   ('normal'|'confidential'), default_team_id (int|null)
     * @return array ['id' => int, 'raised' => int tickets made confidential by this save]
     * @throws ServiceError validation, not_found or conflict
     */
    public static function save(PDO $conn, array $in, ?int $id): array
    {
        $cur = null;
        if ($id !== null) {
            $cur = self::get($conn, $id);
            if (!$cur) throw new ServiceError('not_found', 'not_found', 'Department not found');
        }

        $name = array_key_exists('name', $in) ? trim((string)$in['name']) : (string)($cur['name'] ?? '');
        $description = array_key_exists('description', $in) ? trim((string)($in['description'] ?? '')) : (string)($cur['description'] ?? '');
        $order = array_key_exists('display_order', $in) ? (int)$in['display_order'] : (int)($cur['display_order'] ?? 0);
        $active = array_key_exists('is_active', $in) ? ((int)(bool)$in['is_active']) : (int)($cur['is_active'] ?? 1);

        if ($name === '') throw new ServiceError('validation', 'missing_field', 'Name is required');
        if (mb_strlen($name) > 100) throw new ServiceError('validation', 'invalid_field', 'Name can be at most 100 characters');
        if (mb_strlen($description) > 255) throw new ServiceError('validation', 'invalid_field', 'Description can be at most 255 characters');

        // Unique name (the column's collation ignores case, and so does this check).
        $dup = $conn->prepare("SELECT id FROM departments WHERE name = ? AND id <> ?");
        $dup->execute([$name, (int)$id]);
        if ($other = $dup->fetchColumn()) {
            $e = new ServiceError('conflict', 'duplicate', 'A department with that name already exists.');
            $e->details = ['existing_id' => (int)$other];
            throw $e;
        }

        if ($id !== null && !$active) {
            // GH #218: never retire a department that new tickets start in.
            $usedBy = ticketDepartmentDefaultUses($conn, $id);
            if ($usedBy) {
                throw new ServiceError('conflict', 'conflict', 'This department is the default for new tickets for ' . ticketDepartmentPlaceList($usedBy)
                    . '. Choose another default, or No default, on Tickets -> Settings -> Custom fields -> Department field, then deactivate it.');
            }
        }

        // Validate before the first write: a refused REST save must not leave a
        // partial UPDATE or INSERT behind. Before Database Verification the
        // sensitivity columns are absent, so the value remains ignored as before.
        $sentSensitivity = null;
        if (array_key_exists('default_sensitivity', $in) && ticketSensitivityReady($conn)) {
            $sentSensitivity = strtolower(trim((string)$in['default_sensitivity']));
            if (!in_array($sentSensitivity, ['normal', 'confidential'], true)) {
                throw new ServiceError('validation', 'invalid_field', "Sensitivity must be 'normal' or 'confidential'.");
            }
        }

        if ($id !== null) {
            $conn->prepare("UPDATE departments SET name = ?, description = ?, display_order = ?, is_active = ? WHERE id = ?")
                 ->execute([$name, $description, $order, $active, $id]);
        } else {
            $conn->prepare("INSERT INTO departments (name, description, display_order, is_active) VALUES (?, ?, ?, ?)")
                 ->execute([$name, $description, $order, $active]);
            // Read NOW: lastInsertId() reports on the last query, and the blocks below run others.
            $id = (int)$conn->lastInsertId();
        }

        $raised = 0;
        // Confidential department (discussion #62) - only when sent, and once the column exists.
        if ($sentSensitivity !== null) {
            $was = $conn->prepare("SELECT default_sensitivity FROM departments WHERE id = ?");
            $was->execute([$id]);
            $oldSens = ticketSensitivityNormalise($was->fetchColumn());
            $conn->prepare("UPDATE departments SET default_sensitivity = ? WHERE id = ?")->execute([$sentSensitivity, $id]);
            // Turned ON: the tickets already here are the ones it is for. Turned OFF: none change.
            if ($sentSensitivity === 'confidential' && $oldSens !== 'confidential') {
                $ids = $conn->prepare("SELECT id FROM tickets WHERE department_id = ? AND sensitivity <> 'confidential'");
                $ids->execute([$id]);
                foreach ($ids->fetchAll(PDO::FETCH_COLUMN) as $tid) {
                    if (ticketSensitivityApplyDefaults($conn, (int)$tid)) $raised++;
                }
            }
        }

        // GH #560: the default team - only when sent, and once the column exists.
        if (array_key_exists('default_team_id', $in)) {
            $teamId = !empty($in['default_team_id']) ? (int)$in['default_team_id'] : null;
            if ($teamId !== null) {
                $chk = $conn->prepare('SELECT COUNT(*) FROM teams WHERE id = ?');
                $chk->execute([$teamId]);
                if (!(int)$chk->fetchColumn()) $teamId = null;
            }
            try {
                $conn->prepare('UPDATE departments SET default_team_id = ? WHERE id = ?')->execute([$teamId, $id]);
            } catch (PDOException $e) {
                // Before Database Verification there is no column; the rest saved.
                error_log('DepartmentsService: default team not saved: ' . $e->getMessage());
            }
        }

        return ['id' => $id, 'raised' => $raised];
    }

    /**
     * Set the teams that work a department - the whole list, replacing the old one.
     *
     * @param int[] $teamIds
     * @throws ServiceError not_found (department) or validation (a team that does not exist)
     */
    public static function setTeams(PDO $conn, int $id, array $teamIds): void
    {
        if (!self::get($conn, $id)) throw new ServiceError('not_found', 'not_found', 'Department not found');
        $teamIds = array_values(array_unique(array_map('intval', $teamIds)));
        if ($teamIds) {
            $in = implode(',', array_fill(0, count($teamIds), '?'));
            $st = $conn->prepare("SELECT id FROM teams WHERE id IN ($in)");
            $st->execute($teamIds);
            $missing = array_diff($teamIds, array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)));
            if ($missing) {
                $e = new ServiceError('validation', 'invalid_field', 'No team with id ' . implode(', ', $missing) . '.');
                $e->details = ['missing_team_ids' => array_values($missing)];
                throw $e;
            }
        }
        $conn->beginTransaction();
        try {
            $conn->prepare("DELETE FROM department_teams WHERE department_id = ?")->execute([$id]);
            $ins = $conn->prepare("INSERT INTO department_teams (department_id, team_id) VALUES (?, ?)");
            foreach ($teamIds as $t) $ins->execute([$id, $t]);
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollBack();
            throw $e;
        }
    }
}
