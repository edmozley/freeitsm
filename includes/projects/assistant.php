<?php
/**
 * Projects for an assistant (3.3.0): the read-only answers the MCP server
 * (includes/mcp/tools.php) and Warbot (includes/warbot/tools.php) both give -
 * which projects are off track, how one is going, its RAID log, its tasks.
 *
 * 🔑 ONE COPY, TWO DOORS. Moved here from the MCP server when Warbot gained the
 * same tools, so the two can never describe a project differently. What differs
 * is only WHOSE projects, and the caller passes that in as a scope:
 *
 *   $scope = [' AND p.tenant_id ...', [args]]   (alias `p`, NULL company = Default)
 *
 *   MCP     mcpProjectScopeSql()      the KEY's effective companies
 *   Warbot  activeTenantReadFilter()  the asking analyst's active company (or
 *                                     every company they can see in "All"),
 *                                     the same rule as the Projects portfolio
 *
 * Health, progress and exceptions come from the same projectDecorate() the
 * screens use, so an assistant can never call a project green that its page
 * calls red.
 *
 * Plain text out, "- " lists, no markdown: Warbot's chat shows text as typed,
 * and an MCP client reads it either way.
 */

require_once __DIR__ . '/read.php';
require_once __DIR__ . '/methodologies.php';
require_once __DIR__ . '/../service_context.php';   // ServiceError

/**
 * Decorated project rows (health, progress, exceptions, budget totals) for a WHERE, inside $scope.
 *
 * @param array $scope  [sql, args]: the caller's company filter on alias p, e.g. [' AND p.tenant_id IN (?)', [3]]
 * @param string $where  the SQL condition on projects p, with ? placeholders
 * @param array $args  the values for $where's placeholders
 * @param int $limit  the most rows to return (kept between 1 and 500)
 */
function projectAssistRows(PDO $conn, array $scope, string $where, array $args, int $limit): array
{
    [$sSql, $sArgs] = $scope;
    $st = $conn->prepare("SELECT p.*, a.full_name AS owner_name,
                                 (SELECT s.name FROM project_stages s WHERE s.project_id = p.id AND s.status = 'active' ORDER BY s.position, s.id LIMIT 1) AS active_stage_name,
                                 " . projectExceptionColumns($conn) . "
                            FROM projects p LEFT JOIN analysts a ON a.id = p.owner_analyst_id
                           WHERE $where $sSql
                        ORDER BY FIELD(p.status, 'active', 'proposed', 'on_hold', 'closed', 'cancelled'), p.target_end_date IS NULL, p.target_end_date, p.name
                           LIMIT " . max(1, min(500, $limit)));
    $st->execute(array_merge($args, $sArgs));
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return [];
    $stats = projectTaskStats($conn, array_map(fn($r) => (int)$r['id'], $rows));
    $cfg = projectHealthConfig($conn);
    return array_map(fn($r) => projectDecorate($r, $stats[(int)$r['id']] ?? [], $cfg) + ['_budget' => $stats[(int)$r['id']]['budget'] ?? null], $rows);
}

/**
 * One project inside $scope, by code (PRJ-0042), id or a unique part of its name. Throws ServiceError.
 *
 * @param array $scope  [sql, args]: the caller's company filter on alias p
 * @param mixed $ref  what the assistant was told: a code (PRJ-0042), an id, or part of the name (untrusted)
 */
function projectAssistFind(PDO $conn, array $scope, $ref): array
{
    $ref = trim((string)$ref);
    if ($ref === '') throw new ServiceError('validation', 'missing_field', 'Say which project: its code (PRJ-0042), id or name.');
    // Its id, its PRJ- code or its issued number (6.4.0) - projectIdFromRef() knows all three.
    require_once __DIR__ . '/numbering.php';
    $byRef = projectIdFromRef($conn, $ref);
    if ($byRef !== null) {
        $rows = projectAssistRows($conn, $scope, 'p.id = ?', [$byRef], 1);
    } else {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $ref) . '%';
        $rows = projectAssistRows($conn, $scope, 'p.name LIKE ?', [$like], 6);
        if (count($rows) > 1) {
            $exact = array_values(array_filter($rows, fn($r) => mb_strtolower($r['name']) === mb_strtolower($ref)));
            if (count($exact) === 1) return $exact[0];
            throw new ServiceError('validation', 'ambiguous', 'Several projects match "' . $ref . '": '
                . implode(', ', array_map(fn($r) => $r['code'] . ' ' . $r['name'], $rows)) . '. Use the code.');
        }
    }
    if (!$rows) throw new ServiceError('not_found', 'not_found', 'No project "' . $ref . '" that you can see.');
    return $rows[0];
}

/**
 * Formats an amount with its currency to two decimals; null shows as "-".
 *
 * @param ?float $v  the amount; null shows as "-"
 * @param string $cur  the currency code shown before it, e.g. 'GBP'
 */
function projectAssistMoney(?float $v, string $cur): string
{
    return $v === null ? '-' : $cur . ' ' . number_format($v, 2);
}

/**
 * Why a project is the colour it is, in words.
 *
 * @param array $p  a project row decorated by projectDecorate() (health, exceptions, task and RAID counts)
 */
function projectAssistWhy(array $p): string
{
    $why = [];
    if ($p['health'] !== 'auto') $why[] = 'set by hand' . ($p['health_note'] ? ': ' . $p['health_note'] : '');
    foreach ($p['exceptions'] as $e) {
        if ($e['kind'] === 'risk') $why[] = 'a risk scores ' . $e['score'] . ' (tolerance ' . $e['allowed'] . ')';
        elseif ($e['kind'] === 'cost') $why[] = (($e['basis'] ?? '') === 'forecast' ? 'forecast ' : '') . $e['over_pct'] . '% over budget (tolerance ' . $e['allowed'] . '%)';
        else $why[] = $e['late'] . ' days late' . ($e['kind'] === 'stage_time' ? ' on the current stage' : '') . ' (tolerance ' . $e['allowed'] . ')';
    }
    if ($p['task_overdue'] > 0) $why[] = $p['task_overdue'] . ' overdue task(s)';
    if (!empty($p['milestones_missed'])) $why[] = $p['milestones_missed'] . ' milestone(s) missed';
    if (!empty($p['raid_overdue'])) $why[] = $p['raid_overdue'] . ' dependency or decision late';
    if (!empty($p['raid_escalated'])) $why[] = $p['raid_escalated'] . ' escalated';
    if (!empty($p['changes_pending'])) $why[] = $p['changes_pending'] . ' change request(s) waiting for a decision';
    if (!empty($p['benefits_due'])) $why[] = $p['benefits_due'] . ' benefit review(s) due';
    if (!empty($p['ticket_spike'])) $why[] = $p['tickets_7d'] . ' linked tickets raised in the last 7 days';
    return implode('; ', $why);
}

/**
 * One project as a single line of text for the assistant - code, name, status, health,
 * priority, progress, target date, manager and why it needs attention.
 *
 * @param array $p  a project row decorated by projectDecorate(), with owner_name
 */
function projectAssistLine(array $p): string
{
    $why = projectAssistWhy($p);
    return sprintf('%s %s [%s, %s, %s priority, %d%% of %d task(s) done%s%s]%s',
        $p['code'], $p['name'], $p['status'], $p['shown_health'] ?? 'no health', $p['priority'] ?? 'medium', $p['progress'], $p['task_total'],
        $p['target_end_date'] ? ', target ' . $p['target_end_date'] : '', $p['owner_name'] ? ', led by ' . $p['owner_name'] : '',
        $why !== '' ? ' - ' . $why : '');
}

/**
 * args: status (live | all | a status), health, q, limit.
 *
 * @param array $scope  [sql, args]: the caller's company filter on alias p
 * @param array $args  the tool's arguments: status (live, all or one status), health, q, limit (1-100, default 25)
 */
function projectAssistList(PDO $conn, array $scope, array $args): string
{
    $status = trim((string)($args['status'] ?? 'live')) ?: 'live';
    $where = '1=1'; $wArgs = [];
    if ($status === 'live') $where = "p.status IN ('proposed', 'active')";
    elseif ($status !== 'all') {
        if (!in_array($status, projectStatuses(), true)) return 'Unknown status "' . $status . '". Use live, all, or one of ' . implode(', ', projectStatuses()) . '.';
        $where = 'p.status = ?'; $wArgs[] = $status;
    }
    if (trim((string)($args['q'] ?? '')) !== '') {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string)$args['q'])) . '%';
        $where .= ' AND (p.name LIKE ? OR p.summary LIKE ? OR p.goal LIKE ?)';
        array_push($wArgs, $like, $like, $like);
    }
    $limit = max(1, min(100, (int)($args['limit'] ?? 25)));
    $rows = projectAssistRows($conn, $scope, $where, $wArgs, 500);
    $health = trim((string)($args['health'] ?? ''));
    if ($health !== '') $rows = array_values(array_filter($rows, fn($p) => $p['shown_health'] === $health));
    if (!$rows) return 'No projects match.';
    $lines = [count($rows) . ' project(s)' . (count($rows) > $limit ? ', the first ' . $limit . ':' : ':')];
    foreach (array_slice($rows, 0, $limit) as $p) $lines[] = '- ' . projectAssistLine($p);
    return implode("\n", $lines);
}

/**
 * One project in full. $withBudget: the money line - the MCP server gives it to
 * the key's analyst; Warbot leaves it out, because its answer is read by
 * everyone in the channel.
 *
 * @param array $scope  [sql, args]: the caller's company filter on alias p
 * @param array $args  the tool's arguments: project (code, id or name)
 * @param bool $withBudget  true to include the money line and budget history (MCP); false for Warbot, read by a whole channel
 */
function projectAssistOverview(PDO $conn, array $scope, int $analystId, array $args, bool $withBudget): string
{
    require_once __DIR__ . '/../services/project_tools.php';
    require_once __DIR__ . '/links.php';
    require_once __DIR__ . '/budget.php';
    $p = projectAssistFind($conn, $scope, $args['project'] ?? '');
    $pid = (int)$p['id'];
    $out = [projectAssistLine($p)];
    if ($p['goal']) $out[] = 'Goal: ' . $p['goal'];
    if ($p['summary']) $out[] = 'Summary: ' . mb_substr($p['summary'], 0, 600);
    $out[] = 'Runs as: ' . $p['methodology'] . '. Start ' . ($p['start_date'] ?: '-') . ', target finish ' . ($p['target_end_date'] ?: '-') . '.';
    // 6.4.0 nested projects: where it sits and what is beneath it - only what this person may
    // open (projectNestDetail() filters, and counts the rest without naming them).
    require_once __DIR__ . '/hierarchy.php';
    if (projectHierarchyReady($conn)) {
        $nest = projectNestDetail($conn, $p, $analystId);
        if ($nest['ancestors']) $out[] = 'Sits inside: ' . implode(' > ', array_map(fn($a) => $a['code'] . ' ' . $a['name'], $nest['ancestors'])) . '.';
        if ($nest['children']) {
            $out[] = 'Sub-projects directly beneath it:';
            foreach ($nest['children'] as $c) $out[] = sprintf('- %s %s (%s, %d%% done%s)', $c['code'], $c['name'], $c['status'], $c['progress'],
                $c['sub_count'] ? ', with ' . $c['sub_count'] . ' beneath it' : '');
        }
        if ($nest['rollup']) {
            $r = $nest['rollup'];
            $out[] = 'Including everything beneath it: ' . $r['total']['progress'] . '% of ' . $r['total']['tasks'] . ' tasks done, '
                . ($r['total']['start'] ?: '-') . ' to ' . ($r['total']['end'] ?: '-')
                . ($withBudget ? ', ' . projectAssistMoney($r['total']['planned'], $r['currency']) . ' planned, ' . projectAssistMoney($r['total']['actual'], $r['currency']) . ' spent'
                    . ($r['over_budget'] ? ' (the sub-projects plan more than this project\'s own budget)' : '') : '') . '.';
        }
        if ($nest['hidden']) $out[] = $nest['hidden'] . ' project(s) beneath it are not visible to you and are left out.';
    }

    $stages = projectAssistStageRows($conn, $pid);
    if ($stages) {
        $out[] = 'Stages:';
        foreach ($stages as $s) $out[] = sprintf('- %s (%s) %s%s%s', $s['name'], $s['kind'], $s['status'],
            $s['end_date'] ? ', ends ' . $s['end_date'] : '', $s['gate_decision'] ? ', gate: ' . $s['gate_decision'] . ($s['gate_notes'] ? ' - ' . $s['gate_notes'] : '') : '');
    }
    $ms = projectMilestones($conn, $pid);
    if ($ms) {
        $out[] = 'Milestones:';
        foreach ($ms as $m) $out[] = sprintf('- %s, due %s: %s', $m['name'], $m['due_date'],
            $m['state'] === 'done' ? 'reached ' . $m['done_date'] . ($m['met'] ? ' (on time)' : ' (late)') : ($m['state'] === 'missed' ? 'MISSED' : 'not reached yet'));
    }
    $raid = array_filter(ProjectToolsService::raid($conn, $pid), fn($r) => $r['status'] === 'open' && in_array($r['type'], ['risk', 'issue', 'dependency', 'decision'], true));
    if ($raid) {
        $today = gmdate('Y-m-d');
        $out[] = 'Open risks, issues, dependencies and decisions to make:';
        foreach (array_slice($raid, 0, 10) as $r) $out[] = sprintf('- %s: %s%s%s%s%s', $r['type'], $r['title'], $r['score'] !== null ? ' (score ' . (int)$r['score'] . ')' : '',
            $r['owner_name'] ? ', owner ' . $r['owner_name'] : '', $r['due_date'] && in_array($r['type'], ['dependency', 'decision'], true) ? ', due ' . $r['due_date'] . ($r['due_date'] < $today ? ' (LATE)' : '') : '',
            !empty($r['escalated_datetime']) ? ' - ESCALATED: ' . $r['escalation_note'] : '');
    }
    $b = $p['_budget'] ?? null;
    if ($withBudget && $b && ($b['planned'] > 0 || $b['actual'] > 0)) {
        $cur = projectCurrencyOf($conn, $p);
        $out[] = 'Budget: ' . projectAssistMoney($b['planned'], $cur) . ' planned, ' . projectAssistMoney($b['actual'], $cur) . ' spent'
            . (isset($b['forecast']) ? ', ' . projectAssistMoney($b['forecast'], $cur) . ' forecast' : '') . '.';
    }
    if (analystCanAccessModule($conn, $analystId, 'changes')) {
        $unapproved = projectUnapprovedChanges($conn, $pid);
        if ($unapproved) $out[] = count($unapproved) . ' linked change(s) not yet approved: ' . implode(', ', array_map(fn($c) => $c['label'] . ' ' . $c['title'], $unapproved)) . '.';
    }
    // GH #287: the project's documents - TITLES only, never contents, and only those the
    // asking analyst may see (DocumentsService::listFor() checks the project as they would).
    try {
        require_once __DIR__ . '/../services/documents.php';
        $docs = DocumentsService::listFor($conn, $analystId, modulesWithoutSwitchedOff($conn, getAnalystAllowedModules($conn, $analystId)), 'project', $pid, 0, 20);
        if ($docs['rows']) {
            $out[] = 'Documents (' . $docs['total'] . '):';
            foreach ($docs['rows'] as $d) $out[] = '- ' . $d['title'] . ($d['kind'] === 'link' ? ' (link)' : '') . ', added ' . substr((string)$d['created_datetime'], 0, 10);
            if ($docs['total'] > 20) $out[] = '- ...and ' . ($docs['total'] - 20) . ' more.';
        }
    } catch (Throwable $e) { /* no documents shown is the safe answer */ }
    $h = $conn->prepare("SELECT pa.field_name, pa.old_value, pa.new_value, pa.created_datetime, an.full_name FROM project_audit pa LEFT JOIN analysts an ON an.id = pa.analyst_id
                          WHERE pa.project_id = ? ORDER BY pa.id DESC LIMIT 8");
    $h->execute([$pid]);
    // A history row can name a record in another module ("contract: Fibre circuit",
    // a raised ticket, a Knowledge article). Leave out the ones whose module the
    // analyst cannot open - the MCP security review's finding 6. Budget lines too,
    // when the caller leaves the money out.
    $hist = array_values(array_filter($h->fetchAll(PDO::FETCH_ASSOC), function ($r) use ($conn, $analystId, $withBudget) {
        if (in_array($r['field_name'], ['link_added', 'link_removed'], true)) {
            $kind = strtok((string)$r['new_value'] ?: (string)$r['old_value'], ':');
            return projectLinkKindAllowed($conn, $analystId, (string)$kind);
        }
        if ($r['field_name'] === 'raid_ticket_raised') return analystCanAccessModule($conn, $analystId, 'tickets');
        if ($r['field_name'] === 'raid_to_knowledge') return analystCanAccessModule($conn, $analystId, 'knowledge');
        if ($r['field_name'] === 'disruption_announced' || $r['field_name'] === 'disruption_withdrawn') return analystCanAccessModule($conn, $analystId, 'service-status');
        if (!$withBudget && (str_starts_with($r['field_name'], 'budget_') || str_starts_with($r['field_name'], 'labour_') || $r['field_name'] === 'currency')) return false;
        return true;
    }));
    if ($hist) {
        $out[] = 'Recent history:';
        foreach ($hist as $r) $out[] = sprintf('- %s %s %s%s', substr($r['created_datetime'], 0, 10), $r['full_name'] ?: 'Someone', str_replace('_', ' ', $r['field_name']), $r['new_value'] !== null ? ': ' . mb_substr($r['new_value'], 0, 120) : '');
    }
    return implode("\n", $out);
}

/**
 * args: project, type (risk | assumption | issue | dependency | decision | lesson), status (open | closed | all).
 *
 * @param array $scope  [sql, args]: the caller's company filter on alias p
 * @param array $args  the tool's arguments: project, type (risk, issue, ...; '' for all), status (open, closed or all; default open)
 */
function projectAssistRaid(PDO $conn, array $scope, array $args): string
{
    require_once __DIR__ . '/../services/project_tools.php';
    $p = projectAssistFind($conn, $scope, $args['project'] ?? '');
    $type = trim((string)($args['type'] ?? ''));
    $status = trim((string)($args['status'] ?? 'open')) ?: 'open';
    $rows = array_values(array_filter(ProjectToolsService::raid($conn, (int)$p['id']), fn($r) =>
        ($type === '' || $r['type'] === $type) && ($status === 'all' || $r['status'] === $status)));
    if (!$rows) return $p['code'] . ' has no ' . ($status === 'all' ? '' : $status . ' ') . ($type ?: 'RAID') . ' entries.';
    $lines = [$p['code'] . ' ' . $p['name'] . ' - ' . count($rows) . ' entr' . (count($rows) === 1 ? 'y' : 'ies') . ':'];
    foreach ($rows as $r) {
        $lines[] = sprintf('- [%s, %s] %s%s%s%s%s%s%s', $r['type'], $r['status'], $r['title'],
            $r['score'] !== null ? ' - score ' . (int)$r['score'] . ' (probability ' . (int)$r['probability'] . ' x impact ' . (int)$r['impact'] . ')' : '',
            $r['owner_name'] ? ', owner ' . $r['owner_name'] : '', $r['due_date'] ? ', ' . ($r['type'] === 'dependency' ? 'needed by ' : 'due ') . $r['due_date'] : '',
            $r['response_plan'] ? '. Plan: ' . mb_substr($r['response_plan'], 0, 300) : '',
            $r['type'] === 'decision' && !empty($r['decided_date']) ? '. Decided ' . $r['decided_date'] . ($r['decided_by'] ? ' by ' . $r['decided_by'] : '') . ($r['rationale'] ? ' - why: ' . mb_substr($r['rationale'], 0, 300) : '') : '',
            !empty($r['escalated_datetime']) ? '. ESCALATED: ' . $r['escalation_note'] : '')
            . (!empty($r['actions']) ? ' (' . count(array_filter($r['actions'], fn($a) => $a['is_closed'])) . ' of ' . count($r['actions']) . ' follow-up actions done)' : '');
    }
    return implode("\n", $lines);
}

/**
 * args: project, open_only (default true). Overdue first, then by due date.
 *
 * @param array $scope  [sql, args]: the caller's company filter on alias p
 * @param array $args  the tool's arguments: project, open_only (default true)
 */
function projectAssistTasks(PDO $conn, array $scope, array $args): string
{
    $p = projectAssistFind($conn, $scope, $args['project'] ?? '');
    $openOnly = !array_key_exists('open_only', $args) || (bool)$args['open_only'];
    $rows = projectAssistTaskRows($conn, (int)$p['id'], $openOnly ? 'open' : 'all');
    if (!$rows) return $p['code'] . ' has no ' . ($openOnly ? 'open ' : '') . 'tasks.';
    $today = gmdate('Y-m-d');
    $lines = [$p['code'] . ' ' . $p['name'] . ' - ' . count($rows) . ($openOnly ? ' open' : '') . ' task(s):'];
    foreach ($rows as $r) {
        $late = !$r['done'] && $r['due_date'] && $r['due_date'] < $today;
        $lines[] = sprintf('- %s%s [%s]%s%s', $late ? 'OVERDUE ' : '', $r['title'], $r['status'] ?: '?',
            $r['due_date'] ? ', due ' . $r['due_date'] : '', ($r['assignee'] ? ', ' . $r['assignee'] : ', unassigned') . ($r['stage'] ? ', ' . $r['stage'] : ''));
    }
    return implode("\n", $lines);
}

/**
 * One project's top-level tasks as rows - the one read behind the shared project_tasks tool
 * and the Projects assistant's list_tasks (MCP expansion Wave 1: the assistant moved onto the
 * shared reads; each formats its own lines, the assistant keeping ids for its proposals).
 * Overdue first, then by due date. The caller has already checked the project is visible.
 *
 * @param string $filter  'open' (default), 'overdue', 'done' or 'all'
 * @return array  rows: id, title, start_date, due_date, estimate_hours, status, done, stage, assignee, contractor
 */
function projectAssistTaskRows(PDO $conn, int $projectId, string $filter = 'open', int $limit = 100): array
{
    require_once __DIR__ . '/../task_contractors.php';
    $w = ['open' => ' AND COALESCE(ts.is_closed, 0) = 0', 'overdue' => ' AND COALESCE(ts.is_closed, 0) = 0 AND t.due_date < UTC_DATE()',
          'done' => ' AND ts.is_closed = 1', 'all' => ''][$filter] ?? ' AND COALESCE(ts.is_closed, 0) = 0';
    $ctr = tasksContractorReady($conn) ? '(SELECT ' . tasksSupplierNameSql('sp') . ' FROM suppliers sp WHERE sp.id = t.assigned_supplier_id)' : 'NULL';
    $st = $conn->prepare("SELECT t.id, t.title, t.start_date, t.due_date, t.estimate_hours, ts.name AS status, COALESCE(ts.is_closed, 0) AS done,
                                 an.full_name AS assignee, s.name AS stage, $ctr AS contractor
                            FROM tasks t
                       LEFT JOIN task_statuses ts ON ts.id = t.status_id
                       LEFT JOIN analysts an ON an.id = t.assigned_analyst_id
                       LEFT JOIN project_stages s ON s.id = t.project_stage_id
                           WHERE t.project_id = ? AND t.parent_task_id IS NULL$w
                        ORDER BY (t.due_date IS NOT NULL AND t.due_date < UTC_DATE() AND COALESCE(ts.is_closed, 0) = 0) DESC, t.due_date IS NULL, t.due_date, t.id
                           LIMIT " . max(1, min(200, $limit)));
    $st->execute([$projectId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * One project's stages (or phases, or sprints) in order - the one read behind
 * project_overview and the Projects assistant's list_stages.
 *
 * @return array  rows: id, name, kind, status, start_date, end_date, goal, gate_decision, gate_notes
 */
function projectAssistStageRows(PDO $conn, int $projectId): array
{
    $st = $conn->prepare("SELECT id, name, kind, status, start_date, end_date, goal, gate_decision, gate_notes FROM project_stages WHERE project_id = ? ORDER BY position, id");
    $st->execute([$projectId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * The project dates coming up across every project in $scope - stage ends,
 * milestones and target finishes in the next N days (default 14), and
 * milestones already missed. Warbot's "is anything big happening this week?".
 *
 * @param array $scope  [sql, args]: the caller's company filter on alias p
 * @param array $args  the tool's arguments: days ahead to look (1-90, default 14)
 */
function projectAssistDates(PDO $conn, array $scope, array $args): string
{
    [$sSql, $sArgs] = $scope;
    $days = max(1, min(90, (int)($args['days'] ?? 14)));
    $live = "p.status IN ('proposed', 'active')";
    $rows = [];
    $q = function (string $sql, array $a) use ($conn, $sArgs) { $st = $conn->prepare($sql); $st->execute(array_merge($a, $sArgs)); return $st->fetchAll(PDO::FETCH_ASSOC); };
    foreach ($q("SELECT s.end_date AS d, p.id, p.name, CONCAT(s.name, ' ends') AS what FROM project_stages s JOIN projects p ON p.id = s.project_id
                  WHERE s.status <> 'closed' AND s.end_date BETWEEN UTC_DATE() AND DATE_ADD(UTC_DATE(), INTERVAL ? DAY) AND $live $sSql", [$days]) as $r) $rows[] = $r;
    foreach ($q("SELECT p.target_end_date AS d, p.id, p.name, 'target finish' AS what FROM projects p
                  WHERE p.target_end_date BETWEEN UTC_DATE() AND DATE_ADD(UTC_DATE(), INTERVAL ? DAY) AND $live $sSql", [$days]) as $r) $rows[] = $r;
    $missed = [];
    if (projectMilestonesReady($conn)) {
        foreach ($q("SELECT m.due_date AS d, p.id, p.name, CONCAT('milestone: ', m.name) AS what FROM project_milestones m JOIN projects p ON p.id = m.project_id
                      WHERE m.done_date IS NULL AND m.due_date BETWEEN UTC_DATE() AND DATE_ADD(UTC_DATE(), INTERVAL ? DAY) AND $live $sSql", [$days]) as $r) $rows[] = $r;
        $missed = $q("SELECT m.due_date AS d, p.id, p.name, CONCAT('milestone MISSED: ', m.name) AS what FROM project_milestones m JOIN projects p ON p.id = m.project_id
                       WHERE m.done_date IS NULL AND m.due_date < UTC_DATE() AND $live $sSql", []);
    }
    usort($rows, fn($a, $b) => strcmp($a['d'], $b['d']) ?: strcmp($a['name'], $b['name']));
    if (!$rows && !$missed) return "No project dates in the next $days days, and no missed milestones.";
    $lines = [];
    if ($missed) { $lines[] = 'Missed milestones:'; foreach ($missed as $r) $lines[] = sprintf('- %s %s (%s): %s', $r['d'], $r['name'], projectCode((int)$r['id']), $r['what']); }
    $lines[] = $rows ? "Project dates in the next $days days:" : "No project dates in the next $days days.";
    foreach ($rows as $r) $lines[] = sprintf('- %s %s (%s): %s', $r['d'], $r['name'], projectCode((int)$r['id']), $r['what']);
    return implode("\n", $lines);
}
