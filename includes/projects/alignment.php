<?php
/**
 * Projects - strategic alignment (GH #592): a scope item contributes to an objective.
 *
 * A Strategic plan project holds the organisation's objectives as scope items; the
 * operating-plan projects nested under it (6.4.0) hold the deliverables. A deliverable
 * says **Contributes to** one or more objectives - scope items of a project it sits
 * inside (its parent, grandparent ...). The objective then lists every deliverable that
 * contributes to it, from all the projects below, with each one's status: the line from
 * objective to delivery in one place.
 *
 * Rules:
 *   - only upwards: an objective must be in an ANCESTOR of the deliverable's project - a
 *     sibling or a child is refused, so the line always runs from the plan down;
 *   - many to many: a deliverable can serve several objectives, an objective has many
 *     deliverables;
 *   - only what the reader can see: a project they may not open is left out of the
 *     choices, the "contributes to" list and the "contributing" list - and saving the
 *     choices never removes a link to an objective they cannot see (somebody else made it);
 *   - a dropped item is never offered as an objective.
 *
 * Table project_item_contributions (item_id -> objective_item_id), both ends ON DELETE
 * CASCADE, so deleting either item takes its links with it.
 */

require_once __DIR__ . '/hierarchy.php';
require_once __DIR__ . '/visibility.php';
require_once __DIR__ . '/../service_context.php';   // ServiceError

if (!function_exists('projectAlignmentReady')) {

    /** Is the table there yet (Database Verification)? */
    function projectAlignmentReady(PDO $conn): bool
    {
        static $ready = null;
        if ($ready === null) {
            try { $conn->query("SELECT 1 FROM project_item_contributions LIMIT 0"); $ready = projectHierarchyReady($conn); }
            catch (Throwable $e) { $ready = false; }
        }
        return $ready;
    }

    /** The ancestors of a project this analyst may see, nearest first, as id => name. */
    function projectAlignmentAncestors(PDO $conn, int $analystId, int $projectId): array
    {
        $out = [];
        foreach (projectAncestorIds($conn, $projectId) as $aid) {
            if (!projectIdVisibleTo($conn, $analystId, $aid)) continue;
            $st = $conn->prepare("SELECT name FROM projects WHERE id = ?");
            $st->execute([$aid]);
            $name = $st->fetchColumn();
            if ($name !== false) $out[$aid] = (string)$name;
        }
        return $out;
    }

    /**
     * Everything the project page needs: the objectives its items may contribute to, what each
     * item contributes to, and what contributes to each item - all limited to projects the
     * analyst may see. Empty lists before Database Verification or with no parent.
     *
     * @return array{options: array, contributes: array<int, array>, contributors: array<int, array>}
     */
    function projectAlignment(PDO $conn, int $analystId, int $projectId): array
    {
        $out = ['options' => [], 'contributes' => (object)[], 'contributors' => (object)[]];
        if (!projectAlignmentReady($conn)) return $out;

        // The objectives on offer: the live scope items of every visible project above.
        $ancestors = projectAlignmentAncestors($conn, $analystId, $projectId);
        if ($ancestors) {
            $ph = implode(',', array_fill(0, count($ancestors), '?'));
            $st = $conn->prepare("SELECT id, project_id, title, status FROM project_items WHERE project_id IN ($ph) AND status <> 'dropped' ORDER BY position, id");
            $st->execute(array_keys($ancestors));
            $byProject = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $byProject[(int)$r['project_id']][] = ['id' => (int)$r['id'], 'title' => (string)$r['title']];
            foreach ($ancestors as $aid => $name) {
                if (!empty($byProject[$aid])) $out['options'][] = ['project_id' => $aid, 'project_name' => $name, 'items' => $byProject[$aid]];
            }
        }

        // What this project's items contribute to (objectives in visible projects only).
        $st = $conn->prepare(
            "SELECT c.item_id, o.id, o.title, o.status, p.id AS project_id, p.name AS project_name
               FROM project_item_contributions c
               JOIN project_items i ON i.id = c.item_id AND i.project_id = ?
               JOIN project_items o ON o.id = c.objective_item_id
               JOIN projects p ON p.id = o.project_id
           ORDER BY p.name, o.position, o.id");
        $st->execute([$projectId]);
        $contributes = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!projectIdVisibleTo($conn, $analystId, (int)$r['project_id'])) continue;
            $contributes[(int)$r['item_id']][] = ['id' => (int)$r['id'], 'title' => (string)$r['title'], 'status' => (string)$r['status'],
                                                  'project_id' => (int)$r['project_id'], 'project_name' => (string)$r['project_name']];
        }

        // What contributes to this project's items (deliverables in visible projects below).
        $st = $conn->prepare(
            "SELECT c.objective_item_id, d.id, d.title, d.status, p.id AS project_id, p.name AS project_name
               FROM project_item_contributions c
               JOIN project_items o ON o.id = c.objective_item_id AND o.project_id = ?
               JOIN project_items d ON d.id = c.item_id
               JOIN projects p ON p.id = d.project_id
           ORDER BY p.name, d.position, d.id");
        $st->execute([$projectId]);
        $contributors = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!projectIdVisibleTo($conn, $analystId, (int)$r['project_id'])) continue;
            $contributors[(int)$r['objective_item_id']][] = ['id' => (int)$r['id'], 'title' => (string)$r['title'], 'status' => (string)$r['status'],
                                                             'project_id' => (int)$r['project_id'], 'project_name' => (string)$r['project_name']];
        }
        $out['contributes'] = (object)$contributes;
        $out['contributors'] = (object)$contributors;
        return $out;
    }

    /**
     * Set what one item contributes to - the whole list the dialog sends. Each objective must be
     * a live scope item of a project above this one that the analyst may see; anything else is
     * refused. A link to an objective the analyst cannot see is kept as it is. Returns
     * [added, removed] objective titles, for the project's history.
     *
     * @param int[] $objectiveIds
     * @return array{0: string[], 1: string[]}
     */
    function projectSetContributions(PDO $conn, int $analystId, int $projectId, int $itemId, array $objectiveIds): array
    {
        if (!projectAlignmentReady($conn)) throw new ServiceError('validation', 'invalid_field', 'Run Database Verification first.');
        $ancestors = projectAlignmentAncestors($conn, $analystId, $projectId);
        $want = array_values(array_unique(array_filter(array_map('intval', $objectiveIds), fn($i) => $i > 0)));
        $titles = [];
        if ($want) {
            $ph = implode(',', array_fill(0, count($want), '?'));
            $st = $conn->prepare("SELECT id, project_id, title, status FROM project_items WHERE id IN ($ph)");
            $st->execute($want);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            if (count($rows) !== count($want)) throw new ServiceError('validation', 'invalid_field', 'One of those objectives no longer exists.');
            foreach ($rows as $r) {
                if (!isset($ancestors[(int)$r['project_id']])) {
                    throw new ServiceError('validation', 'invalid_field', 'An item can only contribute to an objective in a project this one sits inside.');
                }
                if ($r['status'] === 'dropped') throw new ServiceError('validation', 'invalid_field', 'That objective has been dropped.');
                $titles[(int)$r['id']] = (string)$r['title'];
            }
        }
        // What is there now that this analyst can see - the only links they may remove.
        $st = $conn->prepare("SELECT c.objective_item_id, o.project_id, o.title FROM project_item_contributions c JOIN project_items o ON o.id = c.objective_item_id WHERE c.item_id = ?");
        $st->execute([$itemId]);
        $have = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (isset($ancestors[(int)$r['project_id']])) $have[(int)$r['objective_item_id']] = (string)$r['title'];
        }
        $added = []; $removed = [];
        $ins = $conn->prepare("INSERT IGNORE INTO project_item_contributions (item_id, objective_item_id, created_by) VALUES (?, ?, ?)");
        foreach ($titles as $oid => $title) {
            if (isset($have[$oid])) continue;
            $ins->execute([$itemId, $oid, $analystId > 0 ? $analystId : null]);
            $added[] = $title;
        }
        $del = $conn->prepare("DELETE FROM project_item_contributions WHERE item_id = ? AND objective_item_id = ?");
        foreach ($have as $oid => $title) {
            if (isset($titles[$oid])) continue;
            $del->execute([$itemId, $oid]);
            $removed[] = $title;
        }
        return [$added, $removed];
    }
}
