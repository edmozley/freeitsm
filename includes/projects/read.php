<?php
/**
 * Projects - the reads the screens share: the portfolio and one project.
 *
 * Reads live here, not in the service (writes are unified, reads stay per
 * surface - the Service-Layer rule). The REST API will have its own serialiser.
 *
 * 🔑 SCOPE IN SQL, NOT IN JS. The portfolio is filtered by company in the query
 * (activeTenantReadFilter - one company, or every company the analyst can see in
 * the "All companies" view). A project the analyst may not see is never sent.
 *
 * 🔑 PROGRESS AND HEALTH ARE WORKED OUT, NEVER STORED. Progress is the share of
 * the project's top-level tasks that are in a closed status; automatic health is
 * derived from dates and overdue work (projectAutoHealth). Storing either would
 * let it go stale the moment somebody ticked a task on the Tasks board.
 */

require_once __DIR__ . '/../tenancy.php';
require_once __DIR__ . '/methodologies.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/targets.php';
require_once __DIR__ . '/milestones.php';

/**
 * Per-project task counts in one query: total, done, overdue (top-level tasks
 * only), plus targets_health - the worst of the project's asset targets
 * (includes/projects/targets.php) - so every screen's health agrees.
 *
 * @param array $projectIds  the project ids to count for
 */
function projectTaskStats(PDO $conn, array $projectIds): array
{
    $out = [];
    if (!$projectIds) return $out;
    $ph = implode(',', array_fill(0, count($projectIds), '?'));
    $st = $conn->prepare(
        "SELECT t.project_id,
                COUNT(*) AS total,
                SUM(CASE WHEN ts.is_closed = 1 THEN 1 ELSE 0 END) AS done,
                SUM(CASE WHEN COALESCE(ts.is_closed, 0) = 0 AND t.due_date IS NOT NULL AND t.due_date < UTC_DATE() THEN 1 ELSE 0 END) AS overdue
           FROM tasks t
      LEFT JOIN task_statuses ts ON ts.id = t.status_id
          WHERE t.project_id IN ($ph) AND t.parent_task_id IS NULL
       GROUP BY t.project_id");
    $st->execute(array_map('intval', $projectIds));
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int)$r['project_id']] = ['total' => (int)$r['total'], 'done' => (int)$r['done'], 'overdue' => (int)$r['overdue']];
    }
    // Linked tickets raised in the last 7 days - the go-live jump (3.2.0). Its own
    // query and its own try: before Database Verification the link table may be
    // missing, and that must never take the task counts with it.
    try {
        $tk = $conn->prepare(
            "SELECT pt.project_id, COUNT(*) AS n
               FROM project_tickets pt JOIN tickets t ON t.id = pt.ticket_id
              WHERE pt.project_id IN ($ph) AND t.created_datetime >= UTC_TIMESTAMP() - INTERVAL 7 DAY
           GROUP BY pt.project_id");
        $tk->execute(array_map('intval', $projectIds));
        foreach ($tk->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int)$r['project_id']] = ($out[(int)$r['project_id']] ?? ['total' => 0, 'done' => 0, 'overdue' => 0]) + ['tickets_7d' => (int)$r['n']];
        }
    } catch (Throwable) { /* no links yet: no jump to see */ }
    // Budget totals (3.2.0) - planned and actual in each project's currency, for
    // the cost tolerance. Their own try, like the tickets above.
    try {
        require_once __DIR__ . '/budget.php';
        if (projectBudgetReady($conn)) {
            $cur = $conn->prepare("SELECT id, currency FROM projects WHERE id IN ($ph)");
            $cur->execute(array_map('intval', $projectIds));
            $rows = [];
            foreach ($cur->fetchAll(PDO::FETCH_ASSOC) as $r) $rows[(int)$r['id']] = $r;
            foreach (projectBudgetTotals($conn, $rows) as $pid => $b) {
                $out[$pid] = ($out[$pid] ?? ['total' => 0, 'done' => 0, 'overdue' => 0]) + ['budget' => $b];
            }
        }
    } catch (Throwable) { /* no budget yet */ }
    foreach (projectTargetsFor($conn, $projectIds) as $pid => $targets) {
        $out[$pid] = ($out[$pid] ?? ['total' => 0, 'done' => 0, 'overdue' => 0]) + ['targets_health' => projectTargetsWorst($targets)];
    }
    // RAID (3.3.0): dependencies not arrived and decisions not made by their due
    // date (for health), and entries escalated (for the Overview and the card).
    try {
        $ph2 = implode(',', array_fill(0, count($projectIds), '?'));
        $rq = $conn->prepare("SELECT project_id,
                                      SUM(CASE WHEN type IN ('dependency', 'decision') AND due_date IS NOT NULL AND due_date < UTC_DATE() THEN 1 ELSE 0 END) AS overdue,
                                      SUM(CASE WHEN escalated_datetime IS NOT NULL THEN 1 ELSE 0 END) AS escalated
                                 FROM project_raid WHERE project_id IN ($ph2) AND status = 'open' GROUP BY project_id");
        $rq->execute(array_map('intval', $projectIds));
        foreach ($rq->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int)$r['project_id']] = ($out[(int)$r['project_id']] ?? ['total' => 0, 'done' => 0, 'overdue' => 0])
                + ['raid_overdue' => (int)$r['overdue'], 'raid_escalated' => (int)$r['escalated']];
        }
    } catch (Throwable) { /* before Database Verification: no escalation column */ }
    // Milestones (3.3.0): missed ones for the health, the next one for the card.
    try {
        foreach (projectMilestoneStats($conn, $projectIds) as $pid => $m) {
            $out[$pid] = ($out[$pid] ?? ['total' => 0, 'done' => 0, 'overdue' => 0])
                + ['milestones_missed' => $m['missed'] ?? 0, 'next_milestone' => $m['next'] ?? null];
        }
    } catch (Throwable) { /* no milestones yet */ }
    // Benefits (3.3.0): how many, and reviews due - shown even on a finished project.
    try {
        require_once __DIR__ . '/benefits.php';
        foreach (projectBenefitStats($conn, $projectIds) as $pid => $b) {
            $out[$pid] = ($out[$pid] ?? ['total' => 0, 'done' => 0, 'overdue' => 0]) + $b;
        }
    } catch (Throwable) { /* before Database Verification */ }
    // Change requests waiting for a decision (3.3.0 change control).
    try {
        require_once __DIR__ . '/control.php';
        foreach (projectChangeStats($conn, $projectIds) as $pid => $n) {
            $out[$pid] = ($out[$pid] ?? ['total' => 0, 'done' => 0, 'overdue' => 0]) + ['changes_pending' => $n];
        }
    } catch (Throwable) { /* before Database Verification */ }
    return $out;
}

/**
 * The automatic health of a live project, from what is actually happening:
 *   red   - past its target end date with work still open, or a quarter or more
 *           of the open work overdue;
 *   amber - any open work overdue, a milestone missed (3.3.0), a dependency
 *           not arrived or a decision not made by its due date (3.3.0), or the
 *           target date within 14 days and less than three quarters done;
 *           the two 3.3.0 rules are settings (project_health_milestones /
 *           project_health_raid_late: off, amber - the default - or red);
 *   green - otherwise.
 * An asset target that is red makes the project red; an amber one makes a
 * green project amber (projectTargetHealth).
 * Finished projects have no health (null). Written in the help page too - keep
 * the two in step.
 *
 * @param array $p  the projects row - status and target_end_date are read
 * @param array $stats  the project's counts from projectTaskStats()
 * @param ?array $cfg  the health thresholds from projectHealthConfig(); null uses the built-in defaults
 */
function projectAutoHealth(array $p, array $stats, ?array $cfg = null): ?string
{
    if (in_array($p['status'], projectFinishedStatuses(), true)) return null;
    // Projects -> Settings -> Health; the defaults are 14 days, 75% and 25%.
    $cfg = $cfg ?? ['amber_days' => 14, 'amber_progress' => 75, 'red_overdue_pct' => 25, 'ticket_amber' => 5, 'milestones' => 'amber', 'raid_late' => 'amber'];
    $msEffect = $cfg['milestones'] ?? 'amber';
    $raidEffect = $cfg['raid_late'] ?? 'amber';
    $missed = ($stats['milestones_missed'] ?? 0) > 0;
    $raidLate = ($stats['raid_overdue'] ?? 0) > 0;
    $total = $stats['total'] ?? 0; $done = $stats['done'] ?? 0; $overdue = $stats['overdue'] ?? 0;
    $open = $total - $done;
    $targets = $stats['targets_health'] ?? null;
    if ($targets === 'red') return 'red';
    $today = gmdate('Y-m-d');
    if (!empty($p['target_end_date']) && $p['target_end_date'] < $today && $open > 0) return 'red';
    if ($open > 0 && $overdue > 0 && $overdue * 100 >= $open * $cfg['red_overdue_pct']) return 'red';
    // An install that treats a missed date as off track (Projects -> Settings -> Health).
    if (($missed && $msEffect === 'red') || ($raidLate && $raidEffect === 'red')) return 'red';
    if ($overdue > 0) return 'amber';
    // A date the project promised has gone by (includes/projects/milestones.php).
    if ($missed && $msEffect === 'amber') return 'amber';
    // Something the plan was waiting on is late: a dependency, or a decision (3.3.0).
    if ($raidLate && $raidEffect === 'amber') return 'amber';
    // A jump in linked tickets - usually just after go-live - is a warning, never red.
    if (projectTicketSpike($stats, $cfg)) return 'amber';
    if (!empty($p['target_end_date']) && $open > 0) {
        $days = (strtotime($p['target_end_date']) - strtotime($today)) / 86400;
        if ($days <= $cfg['amber_days'] && $total > 0 && ($done * 100 / $total) < $cfg['amber_progress']) return 'amber';
    }
    return $targets === 'amber' ? 'amber' : 'green';
}

/**
 * Have this many linked tickets been raised in the last 7 days? (Projects -> Settings -> Health)
 *
 * @param array $stats  the project's counts from projectTaskStats() - tickets_7d is read
 * @param array $cfg  the health thresholds from projectHealthConfig() - ticket_amber is read (0 = off)
 */
function projectTicketSpike(array $stats, array $cfg): bool
{
    $n = (int)($cfg['ticket_amber'] ?? 0);
    return $n > 0 && (int)($stats['tickets_7d'] ?? 0) >= $n;
}

/** The Health tab's thresholds, as numbers. */
function projectHealthConfig(PDO $conn): array
{
    return [
        'amber_days'      => (int)projectSetting($conn, 'project_amber_days'),
        'amber_progress'  => (int)projectSetting($conn, 'project_amber_progress'),
        'red_overdue_pct' => (int)projectSetting($conn, 'project_red_overdue_pct'),
        'ticket_amber'    => (int)projectSetting($conn, 'project_ticket_amber'),
        'milestones'      => projectSetting($conn, 'project_health_milestones'),
        'raid_late'       => projectSetting($conn, 'project_health_raid_late'),
    ];
}

/** Has Database Verification created the phase 2 tables? The portfolio query names them. */
function projectsPhase2Ready(PDO $conn): bool
{
    static $ready = null;
    if ($ready === null) {
        try { $conn->query("SELECT 1 FROM project_tolerances LIMIT 0"); $conn->query("SELECT 1 FROM project_raid LIMIT 0"); $ready = true; }
        catch (Throwable) { $ready = false; }
    }
    return $ready;
}

/** The columns the exceptions are read from, as SQL - NULLs before Verification. */
function projectExceptionColumns(PDO $conn): string
{
    if (!projectsPhase2Ready($conn)) return "NULL AS max_risk, NULL AS tol_time, NULL AS tol_risk, NULL AS tol_cost, NULL AS active_stage_end";
    return "(SELECT MAX(r.probability * r.impact) FROM project_raid r WHERE r.project_id = p.id AND r.type = 'risk' AND r.status = 'open') AS max_risk,
            (SELECT t.value FROM project_tolerances t WHERE t.project_id = p.id AND t.stage_id IS NULL AND t.dimension = 'time') AS tol_time,
            (SELECT t.value FROM project_tolerances t WHERE t.project_id = p.id AND t.stage_id IS NULL AND t.dimension = 'risk') AS tol_risk,
            (SELECT t.value FROM project_tolerances t WHERE t.project_id = p.id AND t.stage_id IS NULL AND t.dimension = 'cost') AS tol_cost,
            (SELECT s.end_date FROM project_stages s WHERE s.project_id = p.id AND s.status = 'active' ORDER BY s.position, s.id LIMIT 1) AS active_stage_end";
}

/**
 * A project's tolerance breaches - PRINCE2-style "manage by exception". Only for
 * a live project with the Gates tool on and a tolerance set:
 *   time  - the target finish (or the active stage's end) is more than the
 *           allowed days in the past with work still open;
 *   risk  - an open risk scores above the allowed score.
 * An exception turns automatic health red. Worked out, never stored.
 *
 * @param array $p  the projects row with projectExceptionColumns() added (tol_time, tol_risk, tol_cost, max_risk, active_stage_end)
 * @param array $stats  the project's counts from projectTaskStats(), budget included
 */
function projectExceptions(array $p, array $stats): array
{
    if (in_array($p['status'], projectFinishedStatuses(), true) || !in_array('gates', projectEnabledTools($p), true)) return [];
    $out = [];
    $open = ($stats['total'] ?? 0) - ($stats['done'] ?? 0);
    $today = strtotime(gmdate('Y-m-d'));
    if (isset($p['tol_time']) && $p['tol_time'] !== null && $open > 0) {
        foreach (['target_end_date' => 'time', 'active_stage_end' => 'stage_time'] as $col => $kind) {
            if (empty($p[$col])) continue;
            $late = (int)floor(($today - strtotime($p[$col])) / 86400);
            if ($late > (int)$p['tol_time']) $out[] = ['kind' => $kind, 'late' => $late, 'allowed' => (int)$p['tol_time']];
        }
    }
    if (isset($p['tol_risk']) && $p['tol_risk'] !== null && !empty($p['max_risk']) && (int)$p['max_risk'] > (int)$p['tol_risk']) {
        $out[] = ['kind' => 'risk', 'score' => (int)$p['max_risk'], 'allowed' => (int)$p['tol_risk']];
    }
    // Cost (3.2.0): spend more than the allowed share over the planned budget.
    // 3.3.0: "spend" is actual or forecast - project_cost_basis, read into 'measured'.
    $b = $stats['budget'] ?? null;
    $spent = $b ? (float)($b['measured'] ?? $b['actual']) : 0.0;
    if (isset($p['tol_cost']) && $p['tol_cost'] !== null && $b && $b['planned'] > 0 && $spent > $b['planned'] * (1 + (int)$p['tol_cost'] / 100)) {
        $out[] = ['kind' => 'cost', 'over_pct' => (int)floor(($spent / $b['planned'] - 1) * 100), 'allowed' => (int)$p['tol_cost'], 'basis' => $b['basis'] ?? 'actual'];
    }
    return $out;
}

/**
 * Add progress, counts and the health actually shown to a project row.
 *
 * @param array $p  the projects row, ideally with projectExceptionColumns() added
 * @param array $stats  the project's counts from projectTaskStats(); [] when it has none
 * @param ?array $cfg  the health thresholds from projectHealthConfig(); null uses the built-in defaults
 */
function projectDecorate(array $p, array $stats, ?array $cfg = null): array
{
    $s = $stats + ['total' => 0, 'done' => 0, 'overdue' => 0];
    $p['task_total']   = $s['total'];
    $p['task_done']    = $s['done'];
    $p['task_overdue'] = $s['overdue'];
    $p['progress']     = $s['total'] > 0 ? (int)round($s['done'] * 100 / $s['total']) : 0;
    $p['tickets_7d']   = (int)($s['tickets_7d'] ?? 0);
    $p['milestones_missed'] = (int)($s['milestones_missed'] ?? 0);
    $p['next_milestone']    = $s['next_milestone'] ?? null;
    $p['raid_overdue']      = (int)($s['raid_overdue'] ?? 0);
    $p['raid_escalated']    = (int)($s['raid_escalated'] ?? 0);
    $p['changes_pending']   = (int)($s['changes_pending'] ?? 0);
    $p['benefits']          = (int)($s['benefits'] ?? 0);
    $p['benefits_due']      = (int)($s['benefits_due'] ?? 0);
    $p['ticket_spike'] = projectTicketSpike($s, $cfg ?? ['ticket_amber' => 5]);
    $p['auto_health']  = projectAutoHealth($p, $s, $cfg);
    $p['exceptions']   = projectExceptions($p, $s);
    if ($p['exceptions'] && $p['auto_health'] !== null) $p['auto_health'] = 'red';
    $p['shown_health'] = in_array($p['status'], projectFinishedStatuses(), true)
        ? null
        : ($p['health'] !== 'auto' ? $p['health'] : $p['auto_health']);
    $p['code'] = projectCode((int)$p['id'], $p['number'] ?? null);
    $p['tools'] = projectEnabledTools($p);
    return $p;
}

/**
 * The reference people say out loud: the project's issued number (ORG-AP-IT-2027-0001,
 * Projects -> Settings -> Numbering) or, until it has one, PRJ-0042.
 *
 * Callers that loaded the row pass its `number`, which costs nothing. Without it, the
 * issued numbers are read ONCE per request (one query for every project - a list of 200
 * is still one query, never 200) through the connection projectCodeUseConnection() was
 * given, or a connection of its own.
 *
 * TRAP: the PRJ- code is not retired when a number is issued. projectIdFromRef()
 *   (includes/projects/numbering.php) keeps finding a project by PRJ-0042 for ever -
 *   it is in old emails, calendar entries and printed reports.
 *
 * @param int $id  the projects id
 * @param ?string $number  the row's `number` column when the caller has it
 */
function projectCode(int $id, ?string $number = null): string
{
    if ($number !== null && $number !== '') return $number;
    $map = projectCodeMap();
    return $map[$id] ?? projectPrjCode($id);
}

/** The PRJ-0042 code, which every project keeps whatever its number. */
function projectPrjCode(int $id): string
{
    return 'PRJ-' . str_pad((string)$id, 4, '0', STR_PAD_LEFT);
}

/** Gives projectCode() a connection to read issued numbers through (so it opens none of its own). */
function projectCodeUseConnection(PDO $conn): void
{
    $GLOBALS['__project_code_conn'] = $conn;
}

/** Records a number issued during this request, so projectCode() shows it straight away. */
function projectCodeRemember(int $id, string $number): void
{
    projectCodeMap();
    $GLOBALS['__project_code_map'][$id] = $number;
}

/** [project id => issued number], read once per request; empty before Database Verification. */
function projectCodeMap(): array
{
    if (isset($GLOBALS['__project_code_map'])) return $GLOBALS['__project_code_map'];
    $map = [];
    try {
        $conn = $GLOBALS['__project_code_conn'] ?? connectToDatabase();
        foreach ($conn->query("SELECT id, number FROM projects WHERE number IS NOT NULL AND number <> ''")->fetchAll(PDO::FETCH_KEY_PAIR) as $id => $n) $map[(int)$id] = (string)$n;
    } catch (Throwable) { /* no number column yet: every project is PRJ- */ }
    return $GLOBALS['__project_code_map'] = $map;
}

/**
 * The portfolio, scoped to what this analyst may see.
 *
 * @param array $f optional filters: q, status, owner_analyst_id, mine (bool)
 */
function projectListRows(PDO $conn, int $analystId, array $f = []): array
{
    [$tSql, $tArgs] = activeTenantReadFilter($conn, $analystId, 'p');
    // Members-only projects (3.3.0) are left out for those who may not see them.
    require_once __DIR__ . '/visibility.php';
    [$vSql, $vArgs] = projectVisibleSql($conn, $analystId, 'p');
    $tSql .= $vSql; $tArgs = array_merge($tArgs, $vArgs);
    $where = ['1=1']; $args = [];
    if (!empty($f['q'])) {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string)$f['q'])) . '%';
        $where[] = '(p.name LIKE ? OR p.summary LIKE ? OR p.goal LIKE ?)';
        array_push($args, $like, $like, $like);
    }
    if (!empty($f['status']) && in_array($f['status'], projectStatuses(), true)) {
        $where[] = 'p.status = ?'; $args[] = $f['status'];
    }
    if (!empty($f['mine'])) {
        $where[] = 'p.owner_analyst_id = ?'; $args[] = $analystId;
    }
    $sql = "SELECT p.id, p.tenant_id, tn.name AS company_name, p.name, p.summary, p.goal, p.methodology,
                   p.status, p.health, p.health_note, " . projectPriorityColumn($conn) . ", " . projectVisibilityColumn($conn) . ", p.owner_analyst_id, a.full_name AS owner_name,
                   p.start_date, p.target_end_date, p.actual_end_date, p.colour, p.icon, p.tailoring, p.created_by_id,
                   " . (function () use ($conn) { require_once __DIR__ . '/intake.php'; return projectProposalApprovalColumn($conn); })() . ",
                   p.created_datetime, p.updated_datetime, p.closed_datetime,
                   " . (function () use ($conn) { require_once __DIR__ . '/hierarchy.php'; return projectHierarchyReady($conn) ? 'p.parent_project_id' : 'NULL AS parent_project_id'; })() . ",   -- 6.4.0 nested projects
                   (SELECT s.name FROM project_stages s WHERE s.project_id = p.id AND s.status = 'active' ORDER BY s.position, s.id LIMIT 1) AS active_stage_name,
                   (SELECT COUNT(*) FROM project_stages s WHERE s.project_id = p.id) AS stage_count,
                   " . projectExceptionColumns($conn) . "
              FROM projects p
         LEFT JOIN analysts a ON a.id = p.owner_analyst_id
         LEFT JOIN tenants tn ON tn.id = p.tenant_id
             WHERE " . implode(' AND ', $where) . " $tSql
          ORDER BY FIELD(p.status, 'active', 'proposed', 'on_hold', 'closed', 'cancelled'), p.target_end_date IS NULL, p.target_end_date, p.name";
    $st = $conn->prepare($sql);
    $st->execute(array_merge($args, $tArgs));
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $stats = projectTaskStats($conn, array_column($rows, 'id'));
    $cfg = projectHealthConfig($conn);
    foreach ($rows as &$r) {
        $r = projectDecorate($r, $stats[(int)$r['id']] ?? [], $cfg);
    }
    unset($r);
    // 6.4.0 nested projects: name the parent on each card - only one this analyst may open
    // (in this list already, or checked on its own), never a hidden one.
    $byId = array_column($rows, null, 'id');
    $parentRef = [];
    foreach ($rows as &$r) {
        $pid = (int)($r['parent_project_id'] ?? 0);
        $r['parent_ref'] = null;
        if ($pid <= 0) continue;
        if (!array_key_exists($pid, $parentRef)) {
            if (isset($byId[$pid])) $parentRef[$pid] = ['id' => $pid, 'code' => $byId[$pid]['code'], 'name' => $byId[$pid]['name']];
            else {
                require_once __DIR__ . '/visibility.php';
                $st2 = $conn->prepare("SELECT * FROM projects WHERE id = ?");
                $st2->execute([$pid]);
                $pr = $st2->fetch(PDO::FETCH_ASSOC);
                $parentRef[$pid] = $pr && projectVisibleTo($conn, $analystId, $pr)
                    ? ['id' => $pid, 'code' => projectCode($pid, $pr['number'] ?? null), 'name' => $pr['name']] : null;
            }
        }
        $r['parent_ref'] = $parentRef[$pid];
    }
    unset($r);
    return $rows;
}

/** p.priority, or 'medium' before Database Verification has added the column (3.3.0). */
function projectPriorityColumn(PDO $conn): string
{
    static $ready = null;
    if ($ready === null) {
        try { $conn->query("SELECT priority FROM projects LIMIT 0"); $ready = true; }
        catch (Throwable) { $ready = false; }
    }
    return $ready ? 'p.priority' : "'medium' AS priority";
}

/** Has Database Verification added tasks.project_position (GH #184)? The plan keeps its old order before it. */
function projectPlanOrderReady(PDO $conn): bool
{
    static $ready = null;
    if ($ready === null) {
        try { $conn->query("SELECT project_position FROM tasks LIMIT 0"); $ready = true; }
        catch (Throwable) { $ready = false; }
    }
    return $ready;
}

/** Has Database Verification added tasks.estimate_hours (3.3.0)? Reads stay working before it. */
function projectEstimatesReady(PDO $conn): bool
{
    static $ready = null;
    if ($ready === null) {
        try { $conn->query("SELECT estimate_hours FROM tasks LIMIT 0"); $ready = true; }
        catch (Throwable) { $ready = false; }
    }
    return $ready;
}

/**
 * One project for its page: the row, its time boxes with their counts, its tasks and its history.
 *
 * @param array $row  the projects row, already loaded and checked as visible
 */
function projectDetail(PDO $conn, array $row): array
{
    $id = (int)$row['id'];
    $st = $conn->prepare("SELECT a.full_name AS owner_name, tn.name AS company_name, " . projectExceptionColumns($conn) . "
                            FROM projects p LEFT JOIN analysts a ON a.id = p.owner_analyst_id
                       LEFT JOIN tenants tn ON tn.id = p.tenant_id WHERE p.id = ?");
    $st->execute([$id]);
    $row += $st->fetch(PDO::FETCH_ASSOC) ?: [];
    // GH #311: the site it is about, as its full path.
    require_once __DIR__ . '/../record_locations.php';
    $row['location_path'] = recordLocationPath($conn, !empty($row['location_id']) ? (int)$row['location_id'] : null, isset($row['tenant_id']) && $row['tenant_id'] !== null ? (int)$row['tenant_id'] : null);
    $stats = projectTaskStats($conn, [$id]);
    $project = projectDecorate($row, $stats[$id] ?? [], projectHealthConfig($conn));
    // 6.4.0: its value from each numbering list, for the form's dropdowns.
    require_once __DIR__ . '/numbering.php';
    $project['number_values'] = (object)projectNumberValuesFor($conn, $id);

    $s = $conn->prepare("SELECT s.*,
                                (SELECT COUNT(*) FROM tasks t WHERE t.project_stage_id = s.id AND t.parent_task_id IS NULL) AS task_total,
                                (SELECT COUNT(*) FROM tasks t JOIN task_statuses ts ON ts.id = t.status_id
                                  WHERE t.project_stage_id = s.id AND t.parent_task_id IS NULL AND ts.is_closed = 1) AS task_done
                           FROM project_stages s WHERE s.project_id = ? ORDER BY s.position, s.id");
    $s->execute([$id]);
    $stages = $s->fetchAll(PDO::FETCH_ASSOC);

    $t = $conn->prepare("SELECT t.id, t.title, t.status_id, ts.name AS status_name, ts.colour AS status_colour, COALESCE(ts.is_closed, 0) AS is_closed,
                                t.priority_id, tp.name AS priority_name, tp.colour AS priority_colour,
                                t.start_date, t.due_date, t.assigned_analyst_id, an.full_name AS assignee_name,
                                t.assigned_team_id, tm.name AS team_name, t.project_stage_id, t.completed_datetime, t.created_datetime,
                                (SELECT COUNT(*) FROM tasks c WHERE c.parent_task_id = t.id) AS subtask_count,
                                " . (projectEstimatesReady($conn) ? 't.estimate_hours' : 'NULL AS estimate_hours') . ",
                                -- Time logged on the task and its subtasks (3.3.0: estimate vs logged).
                                (SELECT COALESCE(SUM(e.time_spent_minutes), 0) FROM task_time_entries e
                                  WHERE e.is_active = 1 AND (e.task_id = t.id OR e.task_id IN (SELECT c2.id FROM tasks c2 WHERE c2.parent_task_id = t.id))) AS logged_minutes
                           FROM tasks t
                      LEFT JOIN task_statuses ts ON ts.id = t.status_id
                      LEFT JOIN task_priorities tp ON tp.id = t.priority_id
                      LEFT JOIN analysts an ON an.id = t.assigned_analyst_id
                      LEFT JOIN teams tm ON tm.id = t.assigned_team_id
                          WHERE t.project_id = ? AND t.parent_task_id IS NULL
                       ORDER BY " . (projectPlanOrderReady($conn)
                           // GH #184: the order someone chose in the stage, then anything not yet
                           // placed - a plan nobody has reordered keeps exactly its old order.
                           ? '(t.project_position IS NULL), t.project_position, t.board_position, t.id'
                           : 't.board_position, t.id'));
    $t->execute([$id]);
    $tasks = $t->fetchAll(PDO::FETCH_ASSOC);
    // Contractors (3.3.0): the supplier (and person there) doing each task.
    require_once __DIR__ . '/../task_contractors.php';
    $tasks = tasksWithContractors($conn, $tasks);

    $h = $conn->prepare("SELECT pa.field_name, pa.old_value, pa.new_value, pa.source, pa.created_datetime, an.full_name AS analyst_name
                           FROM project_audit pa LEFT JOIN analysts an ON an.id = pa.analyst_id
                          WHERE pa.project_id = ? ORDER BY pa.created_datetime DESC, pa.id DESC LIMIT 50");
    $h->execute([$id]);

    // Effort (3.3.0): what the tasks were estimated at, and what has been logged.
    $est = 0.0; $estCount = 0; $logged = 0;
    foreach ($tasks as $tk) {
        if ($tk['estimate_hours'] !== null) { $est += (float)$tk['estimate_hours']; $estCount++; }
        $logged += (int)$tk['logged_minutes'];
    }
    $project['effort'] = ['estimate_hours' => round($est, 2), 'estimated_tasks' => $estCount, 'logged_hours' => round($logged / 60, 2), 'tasks' => count($tasks)];

    return ['project' => $project, 'stages' => $stages, 'tasks' => $tasks, 'history' => $h->fetchAll(PDO::FETCH_ASSOC)];
}
