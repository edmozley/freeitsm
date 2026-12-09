<?php
/**
 * Nested projects (6.4.0) - a project can sit inside another, at most 4 levels deep.
 * Design: wiki Project-Numbering-Nesting-Accounts-Design, stage 2.
 *
 * projects.parent_project_id points at the parent. The rules, and why:
 *
 *  - SEEING is inherited downwards, CHANGING is not. A member of a project can see
 *    every project beneath it (a director on the directorate's project sees its
 *    department projects) - that is in includes/projects/visibility.php, the one
 *    place that decides who sees a project. Changing still needs a role on the
 *    project itself (projectCanChange() -> projectIsTeam(), deliberately untouched).
 *  - At most PROJECT_MAX_DEPTH levels: the top project is level 1.
 *  - Never a loop: a project cannot sit inside itself or anything beneath it.
 *  - One company: a sub-project is in its parent's company. A project is one
 *    company's work (GH #210), and nesting must never carry anyone across companies.
 *  - A parent with sub-projects cannot be deleted - the service refuses - so no
 *    sub-project is ever orphaned or deleted with it (and there is no foreign key).
 *
 * Every walk up or down is bounded, so a bad row (a loop written by hand in the
 * database) can never hang a page.
 *
 * @wiki Nested-Projects-Developer-Guide
 */

if (!defined('PROJECT_HIERARCHY_LOADED')) {
    define('PROJECT_HIERARCHY_LOADED', true);

    /** The deepest a tree may go: the top project is level 1. Decided with the requester, 30 Nov 2026. */
    define('PROJECT_MAX_DEPTH', 4);

    /** Has Database Verification added projects.parent_project_id? Before it, nothing nests. */
    function projectHierarchyReady(PDO $conn): bool
    {
        static $ready = null;
        if ($ready === null) {
            try { $conn->query("SELECT parent_project_id FROM projects LIMIT 0"); $ready = true; }
            catch (Throwable) { $ready = false; }
        }
        return $ready;
    }

    /** The parent's id, or null. */
    function projectParentId(PDO $conn, int $projectId): ?int
    {
        if (!projectHierarchyReady($conn) || $projectId <= 0) return null;
        $st = $conn->prepare("SELECT parent_project_id FROM projects WHERE id = ?");
        $st->execute([$projectId]);
        $v = $st->fetchColumn();
        return $v ? (int)$v : null;
    }

    /**
     * The projects above this one, nearest first (parent, grandparent, ...).
     * Bounded: stops after PROJECT_MAX_DEPTH + 2 steps or on a repeat.
     */
    function projectAncestorIds(PDO $conn, int $projectId): array
    {
        $out = [];
        $seen = [$projectId => true];
        $id = projectParentId($conn, $projectId);
        while ($id !== null && !isset($seen[$id]) && count($out) < PROJECT_MAX_DEPTH + 2) {
            $out[] = $id;
            $seen[$id] = true;
            $id = projectParentId($conn, $id);
        }
        return $out;
    }

    /** The project's level: 1 at the top, 2 for its sub-projects, and so on. */
    function projectLevel(PDO $conn, int $projectId): int
    {
        return count(projectAncestorIds($conn, $projectId)) + 1;
    }

    /** The ids of the projects directly beneath this one (all of them - callers filter by visibility). */
    function projectChildIds(PDO $conn, int $projectId): array
    {
        if (!projectHierarchyReady($conn) || $projectId <= 0) return [];
        $st = $conn->prepare("SELECT id FROM projects WHERE parent_project_id = ? ORDER BY id");
        $st->execute([$projectId]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Every project beneath this one, at any level. Bounded like the walk up. */
    function projectDescendantIds(PDO $conn, int $projectId): array
    {
        $out = [];
        $level = [$projectId];
        for ($depth = 0; $level && $depth < PROJECT_MAX_DEPTH + 2; $depth++) {
            $next = [];
            foreach ($level as $id) {
                foreach (projectChildIds($conn, $id) as $c) {
                    if ($c === $projectId || isset($out[$c])) continue;   // a loop in the data: ignore it
                    $out[$c] = true;
                    $next[] = $c;
                }
            }
            $level = $next;
        }
        return array_keys($out);
    }

    /** How many levels sit beneath this project: 0 with no sub-projects. */
    function projectHeightBelow(PDO $conn, int $projectId): int
    {
        $height = 0;
        $level = [$projectId];
        $seen = [$projectId => true];
        while ($height < PROJECT_MAX_DEPTH + 2) {
            $next = [];
            foreach ($level as $id) {
                foreach (projectChildIds($conn, $id) as $c) {
                    if (isset($seen[$c])) continue;
                    $seen[$c] = true;
                    $next[] = $c;
                }
            }
            if (!$next) break;
            $height++;
            $level = $next;
        }
        return $height;
    }

    /**
     * Why this parent cannot be given to this project, or null when it can.
     * Checks the tree only (loop, depth, company); whether the person may use that
     * parent is the service's question (they must be able to see and change it).
     *
     * @param int $projectId  0 for a project not yet created
     * @param mixed $projectTenant  the project's tenant_id as stored (NULL = the Default company)
     * @return ?string  'self' | 'loop' | 'not_found' | 'company' | 'too_deep'
     */
    function projectParentProblem(PDO $conn, int $projectId, int $parentId, $projectTenant): ?string
    {
        if ($projectId > 0 && $parentId === $projectId) return 'self';
        $st = $conn->prepare("SELECT id, tenant_id FROM projects WHERE id = ?");
        $st->execute([$parentId]);
        $parent = $st->fetch(PDO::FETCH_ASSOC);
        if (!$parent) return 'not_found';
        if ($projectId > 0 && in_array($parentId, projectDescendantIds($conn, $projectId), true)) return 'loop';
        // One company: NULL is the Default company, so compare what they resolve to.
        $norm = function ($t) use ($conn) {
            if ($t !== null) return (int)$t;
            try { return (int)getDefaultTenantId($conn); } catch (Throwable) { return 0; }
        };
        if ($norm($parent['tenant_id']) !== $norm($projectTenant)) return 'company';
        $below = $projectId > 0 ? projectHeightBelow($conn, $projectId) : 0;
        if (projectLevel($conn, $parentId) + 1 + $below > PROJECT_MAX_DEPTH) return 'too_deep';
        return null;
    }

    /**
     * A project's place in its tree, for its page and the REST API: the projects above it
     * (breadcrumb), the ones directly beneath it, and the roll-up of everything beneath.
     *
     * 🔑 Only what this analyst may open is named OR counted. A sub-project they cannot see
     *   is left out of the list AND of the totals, and `hidden` says how many - otherwise
     *   a public parent's totals would give away a members-only sub-project's budget.
     *   (A director on the parent sees everything beneath anyway, so for them it is all.)
     * Budget is added up only in the parent's currency; others are counted in
     * `other_currency`, never mixed in.
     *
     * @param array $row  the projects row, as loadForActor() returned it
     * @return array{ancestors:array, children:array, rollup:?array, hidden:int, level:int, max_depth:int, can_nest:bool}
     */
    function projectNestDetail(PDO $conn, array $row, int $analystId): array
    {
        $empty = ['ancestors' => [], 'children' => [], 'rollup' => null, 'hidden' => 0, 'level' => 1, 'max_depth' => PROJECT_MAX_DEPTH, 'can_nest' => false];
        if (!projectHierarchyReady($conn)) return $empty;
        require_once __DIR__ . '/visibility.php';
        require_once __DIR__ . '/read.php';
        require_once __DIR__ . '/budget.php';
        $id = (int)$row['id'];
        $load = function (array $ids) use ($conn): array {
            if (!$ids) return [];
            $st = $conn->prepare("SELECT * FROM projects WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
            $st->execute(array_values($ids));
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['id']] = $r;
            return $out;
        };
        $visible = fn(array $r) => projectVisibleTo($conn, $analystId, $r);

        // Above: nearest first, only the ones this person may open (a gap is simply not shown).
        $ancestors = [];
        $ancRows = $load(projectAncestorIds($conn, $id));
        foreach (projectAncestorIds($conn, $id) as $aid) {
            if (isset($ancRows[$aid]) && $visible($ancRows[$aid])) {
                $ancestors[] = ['id' => $aid, 'code' => projectCode($aid, $ancRows[$aid]['number'] ?? null), 'name' => $ancRows[$aid]['name']];
            }
        }
        $ancestors = array_reverse($ancestors);   // top first, for a breadcrumb

        // Beneath: every level, then keep the ones this person may open.
        $descIds = projectDescendantIds($conn, $id);
        $descRows = $load($descIds);
        $seen = array_filter($descRows, $visible);
        $hidden = count($descRows) - count($seen);
        $all = [$id => $row] + $seen;
        $stats = projectTaskStats($conn, array_keys($all));
        $money = projectBudgetTotals($conn, $all);
        $cur = projectCurrencyOf($conn, $row);

        // The roll-up: own, beneath (visible), total.
        $sum = function (array $ids) use ($all, $stats, $money, $cur) {
            $o = ['tasks' => 0, 'done' => 0, 'overdue' => 0, 'planned' => 0.0, 'actual' => 0.0, 'start' => null, 'end' => null, 'other_currency' => 0];
            foreach ($ids as $pid) {
                $s = $stats[$pid] ?? [];
                $o['tasks'] += (int)($s['total'] ?? 0); $o['done'] += (int)($s['done'] ?? 0); $o['overdue'] += (int)($s['overdue'] ?? 0);
                $p = $all[$pid];
                if (!empty($p['start_date']) && ($o['start'] === null || $p['start_date'] < $o['start'])) $o['start'] = $p['start_date'];
                if (!empty($p['target_end_date']) && ($o['end'] === null || $p['target_end_date'] > $o['end'])) $o['end'] = $p['target_end_date'];
                if (isset($money[$pid])) {
                    if ($money[$pid]['currency'] !== $cur) { $o['other_currency']++; continue; }
                    $o['planned'] += (float)$money[$pid]['planned']; $o['actual'] += (float)$money[$pid]['actual'];
                }
            }
            $o['progress'] = $o['tasks'] > 0 ? (int)round($o['done'] * 100 / $o['tasks']) : 0;
            $o['planned'] = round($o['planned'], 2); $o['actual'] = round($o['actual'], 2);
            return $o;
        };
        $rollup = null;
        if ($seen) {
            $own = $sum([$id]);
            $beneath = $sum(array_keys($seen));
            $total = $sum(array_keys($all));
            $rollup = ['currency' => $cur, 'own' => $own, 'beneath' => $beneath, 'total' => $total,
                       // The top holds the overall budget: say so when what sits beneath plans to spend more.
                       'over_budget' => $own['planned'] > 0 && $beneath['planned'] > $own['planned']];
        }

        // Directly beneath, with each one's own figures and how many sit under it.
        $children = [];
        foreach ($seen as $cid => $c) {
            if ((int)$c['parent_project_id'] !== $id) continue;
            $s = $stats[$cid] ?? [];
            $children[] = [
                'id' => $cid, 'code' => projectCode($cid, $c['number'] ?? null), 'name' => $c['name'], 'status' => $c['status'],
                'start_date' => $c['start_date'], 'target_end_date' => $c['target_end_date'],
                'progress' => !empty($s['total']) ? (int)round($s['done'] * 100 / $s['total']) : 0,
                'planned' => isset($money[$cid]) && $money[$cid]['currency'] === $cur ? (float)$money[$cid]['planned'] : null,
                'actual'  => isset($money[$cid]) && $money[$cid]['currency'] === $cur ? (float)$money[$cid]['actual'] : null,
                'sub_count' => count(array_filter($seen, fn($x) => (int)$x['parent_project_id'] === $cid)),
            ];
        }
        usort($children, fn($a, $b) => strcmp((string)$a['code'], (string)$b['code']));

        $level = count(projectAncestorIds($conn, $id)) + 1;
        return ['ancestors' => $ancestors, 'children' => $children, 'rollup' => $rollup, 'hidden' => $hidden,
                'level' => $level, 'max_depth' => PROJECT_MAX_DEPTH,
                // Can something go beneath this project? Not at the deepest level.
                'can_nest' => $level < PROJECT_MAX_DEPTH];
    }

    /**
     * The projects this analyst could put $projectId inside (0 = a new project), for the
     * form's Parent dropdown: ones they can SEE and CHANGE (the service's rule), never the
     * project itself or anything beneath it, and only where the tree has room for it and
     * whatever already sits beneath it. Each carries its company - the form offers only
     * the ones in the project's company; the service checks all of this again on save.
     *
     * @return array  [{id, code, name, tenant_id, level}], in code order
     */
    function projectParentOptions(PDO $conn, int $analystId, int $projectId = 0): array
    {
        if (!projectHierarchyReady($conn)) return [];
        require_once __DIR__ . '/visibility.php';
        require_once __DIR__ . '/read.php';
        [$vSql, $vArgs] = projectVisibleSql($conn, $analystId, 'p');
        $st = $conn->prepare("SELECT p.* FROM projects p WHERE 1=1$vSql");
        $st->execute($vArgs);
        $rows = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $rows[(int)$r['id']] = $r;
        $exclude = $projectId > 0 ? array_merge([$projectId], projectDescendantIds($conn, $projectId)) : [];
        $below = $projectId > 0 ? projectHeightBelow($conn, $projectId) : 0;
        // Each candidate's level from the rows already loaded, walking up (bounded).
        $levelOf = function (int $id) use ($conn, &$rows) {
            return count(projectAncestorIds($conn, $id)) + 1;
        };
        $out = [];
        foreach ($rows as $id => $r) {
            if (in_array($id, $exclude, true)) continue;
            if ($analystId > 0 && !projectCanChange($conn, $analystId, $r)) continue;
            $lvl = $levelOf($id);
            if ($lvl + 1 + $below > PROJECT_MAX_DEPTH) continue;
            // Tree order: each project's path of codes from the top, so a sub-project follows its parent.
            $path = [];
            foreach (array_reverse(projectAncestorIds($conn, $id)) as $aid) $path[] = projectCode($aid);
            $path[] = projectCode($id, $r['number'] ?? null);
            $out[] = ['id' => $id, 'code' => projectCode($id, $r['number'] ?? null), 'name' => $r['name'],
                      'tenant_id' => $r['tenant_id'] !== null ? (int)$r['tenant_id'] : null, 'level' => $lvl,
                      '_path' => implode("\x1f", $path)];
        }
        usort($out, fn($a, $b) => strcmp($a['_path'], $b['_path']));
        foreach ($out as &$o) unset($o['_path']);
        unset($o);
        return $out;
    }

    /**
     * SQL for "this analyst is on the team of a project ABOVE $alias" - its parent,
     * grandparent or great-grandparent - for projectVisibleSql(). The levels are
     * spelled out (PROJECT_MAX_DEPTH - 1 of them) rather than recursive, so it runs
     * on every MySQL/MariaDB FreeITSM supports and can never loop.
     *
     * @return array [sql, args] - sql is a boolean expression
     */
    function projectAncestorTeamSql(string $alias, int $analystId): array
    {
        // The ancestors' ids: a1 = parent, a2 = its parent, a3 = its parent.
        $a1 = "$alias.parent_project_id";
        $a2 = "(SELECT h1.parent_project_id FROM projects h1 WHERE h1.id = $alias.parent_project_id)";
        $a3 = "(SELECT h2.parent_project_id FROM projects h1 JOIN projects h2 ON h2.id = h1.parent_project_id WHERE h1.id = $alias.parent_project_id)";
        $sql = "($alias.parent_project_id IS NOT NULL AND EXISTS (
                    SELECT 1 FROM projects anc
                     WHERE anc.id IN ($a1, $a2, $a3)
                       AND (anc.owner_analyst_id = ? OR anc.created_by_id = ?
                            OR EXISTS (SELECT 1 FROM project_members am
                                        LEFT JOIN analyst_teams aat ON aat.team_id = am.team_id AND aat.analyst_id = ?
                                              AND aat.team_id IN (SELECT id FROM teams WHERE COALESCE(is_active, 1) = 1)
                                       WHERE am.project_id = anc.id AND (am.analyst_id = ? OR aat.analyst_id IS NOT NULL)))))";
        return [$sql, [$analystId, $analystId, $analystId, $analystId]];
    }
}
