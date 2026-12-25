<?php
/**
 * Report Packs: Major incidents blocks.
 *
 * Counted ONE way everywhere in this file, so two blocks in one pack never disagree:
 *   - a major incident belongs to the pack's company by its TICKET's company (tickets.tenant_id,
 *     NULL = the Default company), through rpTenantClause() like every other block, and is seen
 *     only in the departments the person the pack is built for may see (ticketDepartmentScopeSql) -
 *     a major incident is exactly as visible as its ticket, here as on the screens;
 *   - DECLARED in the period goes by major_incidents.declared_datetime, ENDED (resolved or stood
 *     down) by resolved_datetime, both from_utc <= t < to_utc;
 *   - TIME TO RESOLVE = declared to resolved, for those RESOLVED in the period (stood down ones
 *     were not real major incidents, so they are not averaged in).
 * Every block needs the Major incidents module ('module' on each handler) and Database
 * Verification having made the tables (rpMiReady()).
 *
 * @wiki Major-Incidents-Developer-Guide
 */

function rpMiReady(PDO $conn): bool
{
    require_once __DIR__ . '/../services/major_incidents.php';
    return MajorIncidentsService::ready($conn);
}

/** " AND ..." for the pack's company and the reader's departments, over the ticket t. */
function rpMiScope(PDO $conn, int $analystId, $tenant): array
{
    [$tSql, $tP] = rpTenantClause($conn, $analystId, $tenant, 't.tenant_id');
    require_once __DIR__ . '/../ticket_department_scope.php';
    [$dSql, $dP] = ticketDepartmentScopeSql($conn, $analystId, 't');
    return [' AND t.deleted_datetime IS NULL' . $tSql . $dSql, array_merge($tP, $dP)];
}

/** An empty block when Major incidents is not set up yet. */
function rpMiNotReady(string $kind): array
{
    return $kind === 'kpi' ? ['kind' => 'kpi', 'tiles' => []]
         : ['kind' => 'table', 'rows' => [], 'columns' => [], 'empty' => t('reporting.packs.mi.not_ready')];
}

/** Minutes as "45 min", "3.5 h" or "2.1 days". */
function rpMiDuration(?float $minutes): string
{
    if ($minutes === null) return '-';
    if ($minutes < 60) return t('reporting.packs.mi.minutes', ['n' => (int)round($minutes)]);
    if ($minutes < 48 * 60) return t('reporting.packs.mi.hours', ['n' => round($minutes / 60, 1)]);
    return t('reporting.packs.mi.days', ['n' => round($minutes / 1440, 1)]);
}

/**
 * Major incidents block: the period in figures - declared, resolved, stood down, the average
 * time to resolve, and how many are live as the pack is built.
 *
 * @param array $range  the pack's range (from_utc, to_utc)
 * @param mixed $tenant  the pack's company: 'active', 'all' or a company id
 */
function rpMiKpis(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    if (!rpMiReady($conn)) return rpMiNotReady('kpi');
    [$s, $sP] = rpMiScope($conn, $analystId, $tenant);
    $st = $conn->prepare("SELECT
            SUM(m.declared_datetime >= ? AND m.declared_datetime < ?) AS declared,
            SUM(m.status = 'resolved' AND m.resolved_datetime >= ? AND m.resolved_datetime < ?) AS resolved,
            SUM(m.status = 'stood_down' AND m.resolved_datetime >= ? AND m.resolved_datetime < ?) AS stood_down,
            AVG(CASE WHEN m.status = 'resolved' AND m.resolved_datetime >= ? AND m.resolved_datetime < ?
                     THEN TIMESTAMPDIFF(MINUTE, m.declared_datetime, m.resolved_datetime) END) AS avg_minutes,
            SUM(m.status = 'active') AS live
          FROM major_incidents m JOIN tickets t ON t.id = m.ticket_id
         WHERE 1 = 1$s");
    $u = [$range['from_utc'], $range['to_utc']];
    $st->execute(array_merge($u, $u, $u, $u, $sP));
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $n = fn($k) => number_format((int)($r[$k] ?? 0));
    return ['kind' => 'kpi', 'tiles' => [
        ['label' => t('reporting.packs.mi.kpi_declared'),   'value' => $n('declared')],
        ['label' => t('reporting.packs.mi.kpi_resolved'),   'value' => $n('resolved')],
        ['label' => t('reporting.packs.mi.kpi_stood_down'), 'value' => $n('stood_down'), 'hint' => t('reporting.packs.mi.kpi_stood_down_hint')],
        ['label' => t('reporting.packs.mi.kpi_avg'),        'value' => rpMiDuration(isset($r['avg_minutes']) && $r['avg_minutes'] !== null ? (float)$r['avg_minutes'] : null),
                                                            'hint' => t('reporting.packs.mi.kpi_avg_hint')],
        ['label' => t('reporting.packs.mi.kpi_live'),       'value' => $n('live'), 'hint' => t('reporting.packs.mi.kpi_live_hint')],
    ]];
}

/** Major incidents block: how many were declared, per day / week / month of the period. */
function rpMiTrend(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    if (!rpMiReady($conn)) return rpMiNotReady('table');
    [$grouping, $keys] = rpTimeBuckets($range, (string)($o['grouping'] ?? 'auto'));
    [$s, $sP] = rpMiScope($conn, $analystId, $tenant);
    $st = $conn->prepare("SELECT m.declared_datetime FROM major_incidents m JOIN tickets t ON t.id = m.ticket_id
                           WHERE m.declared_datetime >= ? AND m.declared_datetime < ?$s");
    $st->execute(array_merge([$range['from_utc'], $range['to_utc']], $sP));
    return ['kind' => 'chart', 'chart' => (string)($o['chart'] ?? 'bar'), 'labels' => array_values($keys),
            'series' => [['name' => t('reporting.packs.mi.series_declared'), 'values' => rpBucketCount($st->fetchAll(PDO::FETCH_COLUMN), $range, $grouping, $keys)]],
            'grouping' => $grouping];
}

/** Major incidents block: each one declared in the period - its ticket, manager, how it ended and how long it ran. */
function rpMiList(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    if (!rpMiReady($conn)) return rpMiNotReady('table');
    [$s, $sP] = rpMiScope($conn, $analystId, $tenant);
    $limit = max(1, min(1000, (int)($o['limit'] ?? 200)));
    $st = $conn->prepare("SELECT m.id, m.status, m.summary, m.declared_datetime, m.resolved_datetime, t.ticket_number, t.subject,
                (SELECT a.full_name FROM major_incident_role_holders h JOIN major_incident_roles r ON r.id = h.role_id
                   JOIN analysts a ON a.id = h.analyst_id WHERE h.major_incident_id = m.id AND r.is_manager = 1 LIMIT 1) AS manager
              FROM major_incidents m JOIN tickets t ON t.id = m.ticket_id
             WHERE m.declared_datetime >= ? AND m.declared_datetime < ?$s
             ORDER BY m.declared_datetime DESC LIMIT $limit");
    $st->execute(array_merge([$range['from_utc'], $range['to_utc']], $sP));
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $mins = $r['resolved_datetime'] ? (strtotime($r['resolved_datetime']) - strtotime($r['declared_datetime'])) / 60 : null;
        $rows[] = [
            'mi'       => MajorIncidentsService::reference((int)$r['id']) . ' - ' . ((string)$r['summary'] !== '' ? $r['summary'] : $r['subject']),
            'ticket'   => (string)$r['ticket_number'],
            'manager'  => (string)($r['manager'] ?? '-'),
            'status'   => t('major-incidents.status.' . $r['status']),
            'declared' => rpFmtDateTime($r['declared_datetime']),
            'ran'      => $r['status'] === 'active' ? t('reporting.packs.mi.still_live') : rpMiDuration($mins),
        ];
    }
    return ['kind' => 'table', 'rows' => $rows, 'empty' => t('reporting.packs.mi.empty'), 'columns' => [
        ['key' => 'mi',       'label' => t('reporting.packs.mi.col_mi'),       'w' => 34],
        ['key' => 'ticket',   'label' => t('reporting.packs.mi.col_ticket'),   'w' => 14],
        ['key' => 'manager',  'label' => t('reporting.packs.mi.col_manager'),  'w' => 16],
        ['key' => 'status',   'label' => t('reporting.packs.mi.col_status'),   'w' => 12],
        ['key' => 'declared', 'label' => t('reporting.packs.mi.col_declared'), 'w' => 14],
        ['key' => 'ran',      'label' => t('reporting.packs.mi.col_ran'),      'w' => 10, 'align' => 'right'],
    ]];
}

/**
 * Major incidents stage 6 - the post-incident reviews block: the reviews completed in the period,
 * how many on time, how often the root cause was known, the actions (tasks) they raised and how
 * many are still open, and the reviews outstanding as the pack is built. Over the pack's company
 * and the reader's departments, through each review's major incident's ticket.
 */
function rpMiReviews(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    if (!rpMiReady($conn) || !MajorIncidentsService::reviewReady($conn)) return rpMiNotReady('kpi');
    [$s, $sP] = rpMiScope($conn, $analystId, $tenant);
    $st = $conn->prepare("SELECT
            SUM(r.status = 'completed' AND r.completed_datetime >= ? AND r.completed_datetime < ?) AS completed,
            SUM(r.status = 'completed' AND r.completed_datetime >= ? AND r.completed_datetime < ? AND DATE(r.completed_datetime) <= r.due_date) AS on_time,
            SUM(r.status = 'completed' AND r.completed_datetime >= ? AND r.completed_datetime < ? AND r.root_cause_known = 1) AS root_known,
            SUM(r.status = 'open') AS outstanding
          FROM major_incident_reviews r JOIN major_incidents m ON m.id = r.major_incident_id JOIN tickets t ON t.id = m.ticket_id
         WHERE 1 = 1$s");
    $u = [$range['from_utc'], $range['to_utc']];
    $st->execute(array_merge($u, $u, $u, $sP));
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $ac = $conn->prepare("SELECT COUNT(*) AS n, SUM(COALESCE(ts.is_closed, 0) = 0 AND tk.id IS NOT NULL) AS open
          FROM major_incident_review_actions a JOIN major_incident_reviews r ON r.id = a.review_id
          JOIN major_incidents m ON m.id = r.major_incident_id JOIN tickets t ON t.id = m.ticket_id
     LEFT JOIN tasks tk ON tk.id = a.task_id LEFT JOIN task_statuses ts ON ts.id = tk.status_id
         WHERE a.created_datetime >= ? AND a.created_datetime < ?$s");
    $ac->execute(array_merge($u, $sP));
    $a = $ac->fetch(PDO::FETCH_ASSOC) ?: [];
    $done = (int)($r['completed'] ?? 0);
    $pct = fn($k) => $done > 0 ? round(100 * (int)($r[$k] ?? 0) / $done) . '%' : '-';
    return ['kind' => 'kpi', 'tiles' => [
        ['label' => t('reporting.packs.mi.rv_completed'),   'value' => number_format($done)],
        ['label' => t('reporting.packs.mi.rv_on_time'),     'value' => $pct('on_time'), 'hint' => t('reporting.packs.mi.rv_on_time_hint')],
        ['label' => t('reporting.packs.mi.rv_root_known'),  'value' => $pct('root_known'), 'hint' => t('reporting.packs.mi.rv_root_known_hint')],
        ['label' => t('reporting.packs.mi.rv_actions'),     'value' => number_format((int)($a['n'] ?? 0))],
        ['label' => t('reporting.packs.mi.rv_actions_open'), 'value' => number_format((int)($a['open'] ?? 0))],
        ['label' => t('reporting.packs.mi.rv_outstanding'), 'value' => number_format((int)($r['outstanding'] ?? 0)), 'hint' => t('reporting.packs.mi.rv_outstanding_hint')],
    ]];
}
