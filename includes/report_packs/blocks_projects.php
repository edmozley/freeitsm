<?php
/**
 * Report Packs: Projects blocks (3.2.0) - so the monthly board pack includes
 * the projects without anybody copying figures out of the portfolio.
 *
 * Health and progress are worked out exactly as the Projects screens work them
 * out: the same projectTaskStats() + projectDecorate() (includes/projects/read.php),
 * so a pack can never show a project green that the portfolio shows red.
 *
 * WHAT THE DATE RANGE MEANS
 *   status, risks, the summary's health tiles, the health chart
 *       a snapshot of NOW - health has no history to look back on - and the
 *       blocks say so (`snapshot`);
 *   milestones, the summary's "stages ending" tile
 *       milestones (3.3.0), stage ends and target finishes INSIDE the range, so
 *       last month's pack lists last month's milestones and whether they were met.
 *
 * Company: the pack's company, through projects.tenant_id (NULL = Default), the
 * same rpTenantClause() every other area uses. A `projects` option narrows to
 * chosen projects; empty means all of them.
 */

require_once __DIR__ . '/../projects/read.php';

const RP_HEALTH_COLOURS = ['green' => '#16a34a', 'amber' => '#f59e0b', 'red' => '#dc2626'];

/**
 * Projects in the pack's company, decorated with health and progress.
 *
 * @param mixed $tenant  the pack's company: 'active', 'all' or a company id
 * @param array $ids  project ids to narrow to; [] means every project
 * @param bool $liveOnly  true for proposed and active projects only; false for all but cancelled
 */
function rpProjectRows(PDO $conn, int $analystId, $tenant, array $ids, bool $liveOnly): array
{
    [$tSql, $tArgs] = rpProjectClause($conn, $analystId, $tenant);
    $where = $liveOnly ? "p.status IN ('proposed', 'active')" : "p.status <> 'cancelled'";
    $args = [];
    if ($ids) {
        $where .= ' AND p.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
        $args = array_map('intval', $ids);
    }
    $st = $conn->prepare(
        "SELECT p.id, p.tenant_id, p.name, p.goal, p.methodology, p.status, p.health, p.health_note, p.owner_analyst_id,
                a.full_name AS owner_name, p.start_date, p.target_end_date, p.actual_end_date, p.tailoring,
                (SELECT s.name FROM project_stages s WHERE s.project_id = p.id AND s.status = 'active' ORDER BY s.position, s.id LIMIT 1) AS active_stage_name,
                " . projectExceptionColumns($conn) . "
           FROM projects p
      LEFT JOIN analysts a ON a.id = p.owner_analyst_id
          WHERE $where $tSql
       ORDER BY FIELD(p.status, 'active', 'proposed', 'on_hold', 'closed'), p.target_end_date IS NULL, p.target_end_date, p.name");
    $st->execute(array_merge($args, $tArgs));
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $stats = projectTaskStats($conn, array_column($rows, 'id'));
    $cfg = projectHealthConfig($conn);
    foreach ($rows as &$r) $r = projectDecorate($r, $stats[(int)$r['id']] ?? [], $cfg);
    unset($r);
    return $rows;
}

/**
 * The company clause plus members-only (3.3.0): a pack carries a members-only
 * project only when the person it is built for may see it - never for nobody.
 *
 * @param mixed $tenant  the pack's company: 'active', 'all' or a company id
 */
function rpProjectClause(PDO $conn, int $analystId, $tenant): array
{
    require_once __DIR__ . '/../projects/visibility.php';
    [$tSql, $tArgs] = rpTenantClause($conn, $analystId, $tenant, 'p.tenant_id');
    [$vSql, $vArgs] = projectVisibleSql($conn, $analystId, 'p', false);
    return [$tSql . $vSql, array_merge($tArgs, $vArgs)];
}

/**
 * A health pill: the words the Projects module uses, in its colours.
 *
 * @param ?string $h  the shown health: 'green', 'amber', 'red', or null for none
 */
function rpProjectHealthPill(?string $h): array
{
    if ($h === null || !isset(RP_HEALTH_COLOURS[$h])) return ['pill' => t('projects.health.none'), 'colour' => '#64748b'];
    return ['pill' => t('projects.health.' . $h), 'colour' => RP_HEALTH_COLOURS[$h]];
}

/**
 * Projects block: KPI tiles - live projects, how many are green, amber and red now, and
 * stages ending in the period.
 *
 * @param array $o  the block's cleaned options (none are read)
 * @param array $range  the pack's range from rpResolveRange() - for stages ending in the period
 * @param mixed $tenant  the pack's company: 'active', 'all' or a company id
 */
function rpProjectsKpis(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    $rows = rpProjectRows($conn, $analystId, $tenant, [], true);
    $count = ['green' => 0, 'amber' => 0, 'red' => 0];
    foreach ($rows as $r) if (isset($count[$r['shown_health']])) $count[$r['shown_health']]++;

    [$tSql, $tArgs] = rpProjectClause($conn, $analystId, $tenant);
    $st = $conn->prepare("SELECT COUNT(*) FROM project_stages s JOIN projects p ON p.id = s.project_id
                           WHERE s.end_date BETWEEN ? AND ? AND p.status <> 'cancelled' $tSql");
    $st->execute(array_merge([$range['from_date'], $range['to_date']], $tArgs));
    $now = t('reporting.packs.kpi.now');
    return ['kind' => 'kpi', 'tiles' => [
        ['label' => t('reporting.packs.kpi.projects_live'), 'value' => number_format(count($rows)), 'hint' => $now],
        ['label' => t('projects.health.green'), 'value' => number_format($count['green']), 'hint' => $now],
        ['label' => t('projects.health.amber'), 'value' => number_format($count['amber']), 'hint' => $now],
        ['label' => t('projects.health.red'),   'value' => number_format($count['red']),   'hint' => $now],
        ['label' => t('reporting.packs.kpi.stages_ending'), 'value' => number_format((int)$st->fetchColumn()), 'hint' => t('reporting.packs.kpi.in_period')],
    ]];
}

/**
 * Projects block: a chart of live projects by health (green, amber, red). A snapshot of today.
 *
 * @param array $o  the block's cleaned options: projects (ids; [] for all), chart
 * @param array $range  the pack's range (not used - a snapshot of today)
 * @param mixed $tenant  the pack's company: 'active', 'all' or a company id
 */
function rpProjectsHealth(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    $count = ['green' => 0, 'amber' => 0, 'red' => 0];
    foreach (rpProjectRows($conn, $analystId, $tenant, $o['projects'], true) as $r) {
        if (isset($count[$r['shown_health']])) $count[$r['shown_health']]++;
    }
    return [
        'kind' => 'chart', 'chart' => $o['chart'], 'snapshot' => true,
        'labels'  => [t('projects.health.green'), t('projects.health.amber'), t('projects.health.red')],
        'series'  => [['name' => t('reporting.packs.series.projects'), 'values' => array_values($count)]],
        'colours' => array_values(RP_HEALTH_COLOURS),
        'total'   => array_sum($count),
    ];
}

/**
 * Projects block: a table of projects with health, progress, current stage, target date
 * and, optionally, manager and the reason for the health.
 *
 * @param array $o  the block's cleaned options: projects, scope ('live' or all), notes, manager
 * @param array $range  the pack's range (not used - a snapshot of today)
 * @param mixed $tenant  the pack's company: 'active', 'all' or a company id
 */
function rpProjectsStatus(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    $out = [];
    foreach (rpProjectRows($conn, $analystId, $tenant, $o['projects'], $o['scope'] === 'live') as $p) {
        $row = [
            'project'  => $p['name'] . ' (' . $p['code'] . ')',
            'health'   => rpProjectHealthPill($p['shown_health']),
            'progress' => $p['task_total'] > 0 ? $p['progress'] . '% (' . $p['task_done'] . '/' . $p['task_total'] . ')' : '-',
            'stage'    => $p['active_stage_name'] ?: t('projects.status.' . $p['status']),
            'target'   => $p['target_end_date'] ? rpFmtDate($p['target_end_date']) : '-',
            'manager'  => $p['owner_name'] ?: '-',
        ];
        // The line under the name: why it is the colour it is, if somebody said.
        if ($o['notes']) {
            $note = trim((string)($p['health_note'] ?? ''));
            if ($note === '' && $p['exceptions']) $note = t('reporting.packs.projects.exception');
            // The engine draws a detail line from the second column on, so it says
            // "Why:" rather than sitting under Health looking like a label for it.
            if ($note !== '') $row['_detail'] = t('reporting.packs.projects.why', ['note' => $note]);
        }
        $out[] = $row;
    }
    $cols = [
        ['key' => 'project',  'label' => t('reporting.packs.col.project'),  'w' => 30],
        ['key' => 'health',   'label' => t('reporting.packs.col.health'),   'w' => 12],
        ['key' => 'progress', 'label' => t('reporting.packs.col.progress'), 'w' => 13, 'align' => 'right'],
        ['key' => 'stage',    'label' => t('reporting.packs.col.stage'),    'w' => 17],
        ['key' => 'target',   'label' => t('reporting.packs.col.target'),   'w' => 12],
    ];
    if ($o['manager']) $cols[] = ['key' => 'manager', 'label' => t('reporting.packs.col.manager'), 'w' => 16];
    return ['kind' => 'table', 'snapshot' => true, 'rows' => $out, 'columns' => $cols, 'empty' => t('reporting.packs.empty.projects')];
}

/**
 * Stage ends and target finishes inside the range, and whether each was met.
 *
 * @param array $o  the block's cleaned options: projects (ids; [] for all)
 * @param array $range  the pack's range from rpResolveRange() - from_date and to_date are used
 * @param mixed $tenant  the pack's company: 'active', 'all' or a company id
 */
function rpProjectsMilestones(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    [$tSql, $tArgs] = rpProjectClause($conn, $analystId, $tenant);
    $only = ''; $ids = [];
    if ($o['projects']) { $ids = array_map('intval', $o['projects']); $only = ' AND p.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'; }
    require_once __DIR__ . '/../projects/milestones.php';
    $ms = projectMilestonesReady($conn);
    $st = $conn->prepare(
        "SELECT * FROM (
            SELECT s.end_date AS on_date, p.id, p.name, s.name AS what, s.kind, s.status, 'stage' AS type
              FROM project_stages s JOIN projects p ON p.id = s.project_id
             WHERE s.end_date BETWEEN ? AND ? AND p.status <> 'cancelled' $only $tSql
            UNION ALL
            SELECT p.target_end_date, p.id, p.name, NULL, NULL, p.status, 'project'
              FROM projects p
             WHERE p.target_end_date BETWEEN ? AND ? AND p.status <> 'cancelled' $only $tSql
            " . ($ms ? "UNION ALL
            SELECT ms.due_date, p.id, p.name, ms.name, NULL, IF(ms.done_date IS NULL, 'open', 'closed'), 'milestone'
              FROM project_milestones ms JOIN projects p ON p.id = ms.project_id
             WHERE ms.due_date BETWEEN ? AND ? AND p.status <> 'cancelled' $only $tSql" : '') . "
         ) m ORDER BY on_date, name LIMIT 500");
    $args = array_merge([$range['from_date'], $range['to_date']], $ids, $tArgs, [$range['from_date'], $range['to_date']], $ids, $tArgs);
    if ($ms) $args = array_merge($args, [$range['from_date'], $range['to_date']], $ids, $tArgs);
    $st->execute($args);
    $today = gmdate('Y-m-d');
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $m) {
        $done = $m['status'] === 'closed';   // the stage, or the project, finished
        $state = $done ? ['done', '#16a34a'] : ($m['on_date'] < $today ? ['missed', '#dc2626'] : ['due', '#64748b']);
        $rows[] = [
            'date'      => rpFmtDate($m['on_date']),
            'project'   => $m['name'] . ' (' . projectCode((int)$m['id']) . ')',
            'milestone' => $m['type'] === 'stage'
                ? t('reporting.packs.projects.stage_ends', ['stage' => $m['what']])
                : ($m['type'] === 'milestone' ? $m['what'] : t('reporting.packs.projects.target_end')),
            'state'     => ['pill' => t('reporting.packs.projects.state.' . $state[0]), 'colour' => $state[1]],
        ];
    }
    return ['kind' => 'table', 'rows' => $rows, 'empty' => t('reporting.packs.empty.milestones'), 'columns' => [
        ['key' => 'date',      'label' => t('reporting.packs.col.date'),      'w' => 14],
        ['key' => 'project',   'label' => t('reporting.packs.col.project'),   'w' => 34],
        ['key' => 'milestone', 'label' => t('reporting.packs.col.milestone'), 'w' => 36],
        ['key' => 'state',     'label' => t('reporting.packs.col.status'),    'w' => 16],
    ]];
}

/**
 * The open risks that matter most, across the chosen projects.
 *
 * @param array $o  the block's cleaned options: projects, limit, plans (show response plans)
 * @param array $range  the pack's range (not used - open risks now)
 * @param mixed $tenant  the pack's company: 'active', 'all' or a company id
 */
function rpProjectsRisks(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    [$tSql, $tArgs] = rpProjectClause($conn, $analystId, $tenant);
    $only = ''; $ids = [];
    if ($o['projects']) { $ids = array_map('intval', $o['projects']); $only = ' AND p.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'; }
    $st = $conn->prepare(
        "SELECT r.title, r.probability, r.impact, r.probability * r.impact AS score, r.response_plan,
                p.id, p.name, a.full_name AS owner_name
           FROM project_raid r
           JOIN projects p ON p.id = r.project_id
      LEFT JOIN analysts a ON a.id = r.owner_analyst_id
          WHERE r.type = 'risk' AND r.status = 'open' AND p.status IN ('proposed', 'active', 'on_hold') $only $tSql
       ORDER BY score IS NULL, score DESC, r.id
          LIMIT " . (int)$o['limit']);
    $st->execute(array_merge($ids, $tArgs));
    $prob = projectScaleLabels($conn, 'probability');
    $imp = projectScaleLabels($conn, 'impact');
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $score = $r['score'] !== null ? (int)$r['score'] : null;
        $row = [
            'project' => $r['name'] . ' (' . projectCode((int)$r['id']) . ')',
            'risk'    => $r['title'],
            // The same bands as the heat map: 15+ red, 8+ amber.
            'score'   => $score === null ? ['pill' => '-', 'colour' => '#64748b']
                       : ['pill' => (string)$score, 'colour' => $score >= 15 ? RP_HEALTH_COLOURS['red'] : ($score >= 8 ? RP_HEALTH_COLOURS['amber'] : RP_HEALTH_COLOURS['green'])],
            'owner'   => $r['owner_name'] ?: '-',
        ];
        $detail = [];
        if ($score !== null) $detail[] = ($prob[(int)$r['probability'] - 1] ?? '') . ' / ' . ($imp[(int)$r['impact'] - 1] ?? '');
        if ($o['plans'] && trim((string)$r['response_plan']) !== '') $detail[] = trim((string)$r['response_plan']);
        if ($detail) $row['_detail'] = implode(' - ', $detail);
        $rows[] = $row;
    }
    return ['kind' => 'table', 'snapshot' => true, 'rows' => $rows, 'empty' => t('reporting.packs.empty.risks'), 'columns' => [
        ['key' => 'project', 'label' => t('reporting.packs.col.project'), 'w' => 26],
        ['key' => 'risk',    'label' => t('reporting.packs.col.risk'),    'w' => 42],
        ['key' => 'score',   'label' => t('reporting.packs.col.score'),   'w' => 10],
        ['key' => 'owner',   'label' => t('reporting.packs.col.owner'),   'w' => 22],
    ]];
}

/** The projects offered by a block's "Projects" option: those the viewer can see, live first. */
function rpProjectChoices(PDO $conn, int $analystId): array
{
    [$tSql, $tArgs] = isMultiTenant($conn) ? allAccessibleTenantsFilter($conn, $analystId, 'p.tenant_id') : ['', []];
    require_once __DIR__ . '/../projects/visibility.php';   // members-only (3.3.0)
    [$vSql, $vArgs] = projectVisibleSql($conn, $analystId, 'p', false);
    $tSql .= $vSql; $tArgs = array_merge($tArgs, $vArgs);
    $st = $conn->prepare("SELECT p.id, p.name FROM projects p WHERE p.status <> 'cancelled' $tSql
                          ORDER BY FIELD(p.status, 'active', 'proposed', 'on_hold', 'closed'), p.name LIMIT 300");
    $st->execute($tArgs);
    return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name'] . ' (' . projectCode((int)$r['id']) . ')'], $st->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * Project costs and income by chart-of-accounts account (#282 slice 5) - the same
 * breakdown as each project's Budget tab (projectAccountBreakdown), added up across
 * the chosen projects ONE CURRENCY AT A TIME: amounts in different currencies are
 * never added together, so a pack with two currencies shows two sets of rows.
 * A snapshot of now - budgets have no history to look back on.
 *
 * @param array $o  the block's cleaned options: projects (ids; [] for all), scope (live|all), hours
 * @param array $range  the pack's range (not used - a snapshot)
 * @param mixed $tenant  the pack's company: 'active', 'all' or a company id
 */
function rpProjectsAccounts(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    require_once __DIR__ . '/../projects/accounts.php';
    $cols = [
        ['key' => 'account',  'label' => t('reporting.packs.col.account'),  'w' => 34],
        ['key' => 'kind',     'label' => t('reporting.packs.col.kind'),     'w' => 14],
        ['key' => 'planned',  'label' => t('reporting.packs.col.planned'),  'w' => 14, 'align' => 'right'],
        ['key' => 'actual',   'label' => t('reporting.packs.col.actual'),   'w' => 14, 'align' => 'right'],
        ['key' => 'forecast', 'label' => t('reporting.packs.col.forecast'), 'w' => 14, 'align' => 'right'],
    ];
    if ($o['hours']) $cols[] = ['key' => 'hours', 'label' => t('reporting.packs.col.hours'), 'w' => 10, 'align' => 'right'];
    $empty = ['kind' => 'table', 'snapshot' => true, 'rows' => [], 'columns' => $cols, 'empty' => t('reporting.packs.empty.accounts')];
    if (!projectAccountsReady($conn) || !projectTaskAccountsReady($conn) || !projectIncomeReady($conn)) return $empty;

    // The projects this pack may show (company, members-only, the chosen ones), then their full rows.
    $ids = array_column(rpProjectRows($conn, $analystId, $tenant, $o['projects'], $o['scope'] === 'live'), 'id');
    if (!$ids) return $empty;
    $st = $conn->prepare('SELECT * FROM projects WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
    $st->execute(array_map('intval', $ids));
    // 6.4.0: grouped by the second catalogue when asked - and only when it is set up; else our accounts.
    require_once __DIR__ . '/../services/catalogue_accounts.php';
    $byCat = ($o['by'] ?? 'accounts') === 'catalogue' && CatalogueAccountsService::name($conn) !== '';
    $sets = projectAccountPortfolio($conn, $st->fetchAll(PDO::FETCH_ASSOC), $byCat);

    $B = fn(string $k, array $p = []) => t('projects.budget.' . $k, $p);
    $rows = [];
    foreach ($sets as $cur => $b) {
        $m = fn($v) => Money::format((float)$v, $cur);
        $h = fn($min) => $min > 0 ? number_format($min / 60, 1) : '';
        $line = fn(string $name, string $kind, array $r, bool $total = false) => [
            'account' => $name, 'kind' => $kind,
            'planned' => $m($r['planned']), 'actual' => $m($r['actual']), 'forecast' => $m($r['forecast']), 'hours' => $h($r['minutes'] ?? 0)];
        $mins = 0;
        foreach (['expense', 'fixed_asset', 'payroll'] as $k) {
            foreach ($b['sections'][$k]['rows'] as $r) $rows[] = $line(!empty($r['account']['not_mapped']) ? $B('ba_not_mapped') : $r['account']['code'] . ' ' . $r['account']['name'], $B('kind_' . $k), $r);
            $mins += $b['sections'][$k]['minutes'];
        }
        if ($b['unassigned']) { $rows[] = $line($B('not_assigned'), '', $b['unassigned']); $mins += $b['unassigned']['minutes']; }
        $label = count($sets) > 1 ? $B('ba_costs') . ' (' . $cur . ')' : $B('ba_costs');
        $rows[] = $line($label, '', $b['costs'] + ['minutes' => $mins], true);
        if ($b['sections']['income']['rows']) {
            foreach ($b['sections']['income']['rows'] as $r) $rows[] = $line($r['account'] ? (!empty($r['account']['not_mapped']) ? $B('ba_not_mapped') : $r['account']['code'] . ' ' . $r['account']['name']) : $B('not_assigned'), $B('kind_income'), $r);
            $rows[] = $line($B('ba_income'), '', $b['income'], true);
            $rows[] = $line($B('income_less_costs'), '', $b['net'], true);
        }
    }
    return ['kind' => 'table', 'snapshot' => true, 'rows' => $rows, 'columns' => $cols, 'empty' => t('reporting.packs.empty.accounts')];
}

/**
 * Projects on a timeline - a Gantt chart (asked for by a supporter of the project): each project as
 * a bar from its start to its finish, optionally with its stages and its tasks beneath it, its
 * milestones as marks, and a line at today. A snapshot of the plan as it stands now.
 *
 * WHAT A BAR IS
 *   project  start_date (else the earliest stage / task date) to the actual finish, else the
 *            target finish (else the latest stage / task date), in its health colour
 *   stage    its start and end dates, coloured by status (planned, active, finished)
 *   task     top-level tasks: start date (else due date) to due date - green when done, red
 *            when overdue, grey otherwise
 * Something with no dates gets a row with no bar, so it is visible that it has none.
 *
 * The window: 'fit' spans every bar shown (whole months, at most five years); 'range' is the
 * pack's own date range, so a quarterly pack shows that quarter.
 *
 * @param array $o  the block's cleaned options: projects (ids; [] for all), scope (live|all),
 *     detail (projects|stages|tasks), window (fit|range)
 * @param array $range  the pack's range - from_date / to_date are used when window is 'range'
 * @param mixed $tenant  the pack's company: 'active', 'all' or a company id
 */
function rpProjectsGantt(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    $projects = rpProjectRows($conn, $analystId, $tenant, $o['projects'], $o['scope'] === 'live');
    $ids = array_map(fn($p) => (int)$p['id'], $projects);
    $detail = $o['detail'];
    $stages = []; $tasks = []; $marks = [];
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $st = $conn->prepare("SELECT id, project_id, name, start_date, end_date, status FROM project_stages
                               WHERE project_id IN ($in) ORDER BY position, id");
        $st->execute($ids);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $stages[(int)$r['project_id']][] = $r;
        $st = $conn->prepare("SELECT t.id, t.project_id, t.project_stage_id, t.title, t.start_date, t.due_date, COALESCE(ts.is_closed, 0) AS is_closed
                                FROM tasks t LEFT JOIN task_statuses ts ON ts.id = t.status_id
                               WHERE t.project_id IN ($in) AND t.parent_task_id IS NULL
                            ORDER BY t.project_stage_id IS NULL, t.project_stage_id, t.due_date IS NULL, t.due_date, t.id");
        $st->execute($ids);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $tasks[(int)$r['project_id']][] = $r;
        require_once __DIR__ . '/../projects/milestones.php';
        if (projectMilestonesReady($conn)) {
            $st = $conn->prepare("SELECT project_id, name, due_date, done_date FROM project_milestones WHERE project_id IN ($in) AND due_date IS NOT NULL ORDER BY due_date");
            $st->execute($ids);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $marks[(int)$r['project_id']][] = $r;
        }
    }
    $today = gmdate('Y-m-d');
    $stageColour = ['planned' => '#94a3b8', 'active' => '#3b82f6', 'closed' => '#16a34a'];
    $rows = [];
    $min = null; $max = null;
    $see = function (?string $d) use (&$min, &$max) {
        if (!$d) return;
        if ($min === null || $d < $min) $min = $d;
        if ($max === null || $d > $max) $max = $d;
    };
    $bar = function (?string $s, ?string $e) use ($see) {
        $s = $s ?: $e; $e = $e ?: $s;
        if (!$s) return [];
        if ($e < $s) [$s, $e] = [$e, $s];
        $see($s); $see($e);
        return [['s' => $s, 'e' => $e]];
    };
    foreach ($projects as $p) {
        $pid = (int)$p['id'];
        $dates = [];
        foreach ($stages[$pid] ?? [] as $s) { $dates[] = $s['start_date']; $dates[] = $s['end_date']; }
        foreach ($tasks[$pid] ?? [] as $t) { $dates[] = $t['start_date']; $dates[] = $t['due_date']; }
        $dates = array_values(array_filter($dates));
        sort($dates);
        $start = $p['start_date'] ?: ($dates[0] ?? null);
        $end = $p['actual_end_date'] ?: ($p['target_end_date'] ?: ($dates ? end($dates) : null));
        $pm = [];
        foreach ($marks[$pid] ?? [] as $m) {
            $see($m['due_date']);
            $pm[] = ['d' => $m['due_date'], 'c' => $m['done_date'] ? '#16a34a' : ($m['due_date'] < $today ? '#dc2626' : '#7c3aed')];
        }
        // The code first: a long name is cut short at the column's edge, and the code must survive.
        $rows[] = ['label' => $p['code'] . ' ' . $p['name'], 'level' => 0,
                   'colour' => $p['status'] === 'closed' ? '#64748b' : (RP_HEALTH_COLOURS[$p['shown_health']] ?? '#64748b'),
                   'bars' => $bar($start, $end), 'marks' => $pm];
        if ($detail === 'projects') continue;
        $byStage = [];
        foreach ($tasks[$pid] ?? [] as $t) $byStage[(int)$t['project_stage_id']][] = $t;
        $taskRow = function (array $t, int $level) use ($bar, $today) {
            $late = !$t['is_closed'] && $t['due_date'] && $t['due_date'] < $today;
            return ['label' => $t['title'], 'level' => $level,
                    'colour' => $t['is_closed'] ? '#16a34a' : ($late ? '#dc2626' : '#94a3b8'),
                    'bars' => $bar($t['start_date'], $t['due_date']), 'marks' => []];
        };
        foreach ($stages[$pid] ?? [] as $s) {
            $rows[] = ['label' => $s['name'], 'level' => 1, 'colour' => $stageColour[$s['status']] ?? '#94a3b8',
                       'bars' => $bar($s['start_date'], $s['end_date']), 'marks' => []];
            if ($detail === 'tasks') foreach (array_slice($byStage[(int)$s['id']] ?? [], 0, 60) as $t) $rows[] = $taskRow($t, 2);
        }
        if ($detail === 'tasks') foreach (array_slice($byStage[0] ?? [], 0, 60) as $t) $rows[] = $taskRow($t, 1);
        if (count($rows) >= 600) break;
    }
    // The window: the pack's range, or whole months around everything shown (at most five years).
    if ($o['window'] === 'range') {
        $from = $range['from_date']; $to = $range['to_date'];
    } else {
        $from = $min ? substr($min, 0, 8) . '01' : gmdate('Y-m-01');
        $to = $max ? date('Y-m-t', strtotime($max)) : date('Y-m-t', strtotime($from));
        if ($from > $today && $min) $from = min($from, substr($today, 0, 8) . '01');
        $cap = date('Y-m-d', strtotime($from . ' +5 years -1 day'));
        if ($to > $cap) $to = $cap;
    }
    // Ticks: each month, or each quarter beyond two years - the label is what the engine prints.
    $months = (int)((strtotime($to) - strtotime($from)) / (86400 * 30.44)) + 1;
    $step = $months > 24 ? 3 : 1;
    $ticks = [];
    $d = new DateTime(substr($from, 0, 8) . '01', new DateTimeZone('UTC'));
    if ($step === 3) $d->setDate((int)$d->format('Y'), (int)(floor(((int)$d->format('n') - 1) / 3) * 3) + 1, 1);
    $end = new DateTime($to, new DateTimeZone('UTC'));
    while ($d <= $end) {
        $label = $step === 3 ? 'Q' . (intdiv((int)$d->format('n') - 1, 3) + 1) . ' ' . $d->format('Y') : DateFmt::render(clone $d, 'MON YYYY');   // a short month, in the reader's language
        $ticks[] = ['d' => $d->format('Y-m-d'), 'label' => $label];
        $d->modify('+' . $step . ' month');
    }
    return ['kind' => 'gantt', 'snapshot' => true, 'from' => $from, 'to' => $to, 'today' => $today, 'ticks' => $ticks,
            'rows' => $rows, 'todayLabel' => t('reporting.packs.projects.today'),
            'noDates' => t('reporting.packs.projects.no_dates'), 'empty' => t('reporting.packs.empty.projects')];
}
