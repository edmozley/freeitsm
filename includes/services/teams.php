<?php
/**
 * TeamsService - the rules for a team's own fields, ONCE.
 *
 * Shared by System -> Teams (api/tickets/save_team.php) and the REST API
 * (api/v1/resources/org_data.php - enterprise readiness: migrating organisational
 * data). Callers check WHO may do it (a System administrator; on REST also a key for
 * all companies); this layer validates, writes and returns, or throws ServiceError.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * WHAT IS HERE, AND WHAT IS NOT
 *
 * Here: name, description, display order, active - the team as an organisational
 * record - and the sign-in follow-on (GH #41): switching a team on or off can change
 * the sign-in method of members set to "Follow team", so applySignIn() must run
 * after every save. save() does not run it itself, because save_team.php changes the
 * team's sign-in method after save() and must apply once, at the end.
 *
 * 🔴 NOT here: what a team GRANTS - all modules, its companies, its sign-in method,
 * its members. Those hand out access, so they stay on System -> Teams (and the
 * analyst access API), never on the organisational-data routes.
 *
 * THE RULES
 *  - A name is required (100 characters at most - the column).
 *  - A new name may not be another team's (ignoring case): two teams called
 *    "Service Desk" cannot be told apart in any list. Checked only when the name is
 *    set or changed, so an install that already has two keeps editing them freely.
 *
 * 🔑 Only the fields sent change. The screen always sends all four.
 */

require_once __DIR__ . '/../service_context.php';
require_once __DIR__ . '/../analyst_signin.php';

class TeamsService
{
    /** One team, or null. */
    public static function get(PDO $conn, int $id): ?array
    {
        $st = $conn->prepare("SELECT id, name, description, display_order, is_active FROM teams WHERE id = ?");
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** The ids of the departments a team works, by department order. */
    public static function departmentIds(PDO $conn, int $id): array
    {
        $st = $conn->prepare("SELECT dt.department_id FROM department_teams dt JOIN departments d ON d.id = dt.department_id
                              WHERE dt.team_id = ? ORDER BY d.display_order, d.name");
        $st->execute([$id]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Create ($id null) or change a team's own fields.
     *
     * @param array $in  any of: name, description, display_order, is_active
     * @return int the team's id
     * @throws ServiceError validation, not_found or conflict
     */
    public static function save(PDO $conn, array $in, ?int $id): int
    {
        $cur = null;
        if ($id !== null) {
            $cur = self::get($conn, $id);
            if (!$cur) throw new ServiceError('not_found', 'not_found', 'Team not found');
        }
        $name = array_key_exists('name', $in) ? trim((string)$in['name']) : (string)$cur['name'];
        $description = array_key_exists('description', $in) ? trim((string)($in['description'] ?? '')) : (string)($cur['description'] ?? '');
        $order = array_key_exists('display_order', $in) ? (int)$in['display_order'] : (int)($cur['display_order'] ?? 0);
        $active = array_key_exists('is_active', $in) ? (int)(bool)$in['is_active'] : (int)($cur['is_active'] ?? 1);

        if ($name === '') throw new ServiceError('validation', 'missing_field', 'Team name is required');
        if (mb_strlen($name) > 100) throw new ServiceError('validation', 'invalid_field', 'Team name can be at most 100 characters');
        if (mb_strlen($description) > 500) throw new ServiceError('validation', 'invalid_field', 'Description can be at most 500 characters');

        if ($cur === null || mb_strtolower($name) !== mb_strtolower((string)$cur['name'])) {
            $dup = $conn->prepare("SELECT id FROM teams WHERE LOWER(name) = LOWER(?) AND id <> ?");
            $dup->execute([$name, (int)$id]);
            if ($other = $dup->fetchColumn()) {
                $e = new ServiceError('conflict', 'duplicate', 'A team with that name already exists.');
                $e->details = ['existing_id' => (int)$other];
                throw $e;
            }
        }

        if ($id !== null) {
            $conn->prepare("UPDATE teams SET name = ?, description = ?, display_order = ?, is_active = ?, updated_datetime = UTC_TIMESTAMP() WHERE id = ?")
                 ->execute([$name, $description, $order, $active, $id]);
            return $id;
        }
        $conn->prepare("INSERT INTO teams (name, description, display_order, is_active) VALUES (?, ?, ?, ?)")
             ->execute([$name, $description, $order, $active]);
        return (int)$conn->lastInsertId();
    }

    /**
     * Re-apply the sign-in method of this team's "Follow team" members (GH #41). Run after
     * every save: switching the team off can move them.
     *
     * @return array ['changed' => n, 'conflict' => n]
     */
    public static function applySignIn(PDO $conn, int $id): array
    {
        return analystSignInApplyMany($conn, analystSignInTeamMemberIds($conn, $id));
    }
}
