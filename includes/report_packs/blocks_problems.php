<?php
/**
 * Report packs: the Problem Management blocks (GH #514) - the monthly problem
 * review: a summary, open problems by status or priority, the known errors and
 * their workarounds, the problems opened or closed in the period, the ones that
 * collected the most tickets, and the open ones still without a root cause.
 *
 * WHAT "NOW" AND "IN THE PERIOD" MEAN HERE:
 *   - open / known error / age / no root cause are the state NOW (the moment the
 *     pack is run): a problem records when it closed, but not when it became a
 *     known error or got its root cause, so "as at the end of the period" cannot
 *     be rebuilt for those. The tool descriptions say so.
 *   - opened / closed in the period use created_datetime / closed_datetime.
 *   - "most tickets" counts the links MADE in the period (problem_tickets.created_datetime).
 *
 * Module 'problems'; company through rpTenantClause() like every other block.
 */

/** dimension => [label SQL, colour SQL] for the open-problems chart. */
const RP_PROBLEM_DIMENSIONS = [
    'status'   => ["COALESCE(ps.name, 'Unknown')", 'MAX(ps.colour)'],
    'priority' => ["COALESCE(pp.name, 'Not set')", 'MAX(pp.colour)'],
];

const RP_PROBLEM_LOOKUPS = 'LEFT JOIN problem_statuses ps ON ps.id = p.status_id LEFT JOIN problem_priorities pp ON pp.id = p.priority_id';

/** " AND the problem is open" - a problem with no status counts as open, as on the problem list. */
const RP_PROBLEM_OPEN = ' AND COALESCE(ps.is_closed, 0) = 0';

/** The company clause for problems, as [' AND ...', params]. */
function rpProblemTenant(PDO $conn, int $analystId, $tenant): array
{
    return rpTenantClause($conn, $analystId, $tenant, 'p.tenant_id');
}

/** A problem's reference: its PRB number, or #id for one made before numbering. */
function rpProblemRef(array $r): string
{
    return (string)($r['problem_number'] ?: ('#' . $r['id']));
}

/** Whole days between a UTC datetime and now. */
function rpProblemAgeDays(string $utc): int
{
    return max(0, (int)floor((time() - strtotime($utc . ' UTC')) / 86400));
}

/**
 * Problems block: summary tiles - open now, opened and closed in the period, open
 * known errors, and the age of the open problems (oldest and median, in days).
 */
function rpProblemsKpis(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    [$tSql, $tP] = rpProblemTenant($conn, $analystId, $tenant);
    $open = $conn->prepare("SELECT p.created_datetime, p.is_known_error FROM problems p " . RP_PROBLEM_LOOKUPS . " WHERE 1=1" . RP_PROBLEM_OPEN . $tSql);
    $open->execute($tP);
    $ages = []; $known = 0;
    foreach ($open->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $ages[] = rpProblemAgeDays($r['created_datetime']);
        if ((int)$r['is_known_error']) $known++;
    }
    sort($ages);
    $median = '-';
    if ($ages) {
        $m = intdiv(count($ages), 2);
        $median = count($ages) % 2 ? $ages[$m] : (int)round(($ages[$m - 1] + $ages[$m]) / 2);
    }
    $count = function (string $col) use ($conn, $range, $tSql, $tP): int {
        $s = $conn->prepare("SELECT COUNT(*) FROM problems p WHERE p.$col >= ? AND p.$col < ?" . $tSql);
        $s->execute(array_merge([$range['from_utc'], $range['to_utc']], $tP));
        return (int)$s->fetchColumn();
    };
    $now = t('reporting.packs.problems.hint_now');
    $inPeriod = t('reporting.packs.problems.hint_period');
    return ['kind' => 'kpi', 'tiles' => [
        ['label' => t('reporting.packs.problems.open'),        'value' => number_format(count($ages)), 'hint' => $now],
        ['label' => t('reporting.packs.problems.opened'),      'value' => number_format($count('created_datetime')), 'hint' => $inPeriod],
        ['label' => t('reporting.packs.problems.closed'),      'value' => number_format($count('closed_datetime')),  'hint' => $inPeriod],
        ['label' => t('reporting.packs.problems.known_errors'), 'value' => number_format($known), 'hint' => $now],
        ['label' => t('reporting.packs.problems.oldest'),      'value' => $ages ? number_format(end($ages)) : '-', 'hint' => t('reporting.packs.problems.hint_days')],
        ['label' => t('reporting.packs.problems.median'),      'value' => is_int($median) ? number_format($median) : $median, 'hint' => t('reporting.packs.problems.hint_days')],
    ]];
}

/**
 * Problems block: the open problems as a chart by status or priority.
 *
 * @param array $o  by (an RP_PROBLEM_DIMENSIONS key), chart, limit
 */
function rpProblemsBreakdown(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    [$label, $colour] = RP_PROBLEM_DIMENSIONS[$o['by']];
    [$tSql, $tP] = rpProblemTenant($conn, $analystId, $tenant);
    $s = $conn->prepare("SELECT $label AS label, COUNT(*) AS value, $colour AS colour
                           FROM problems p " . RP_PROBLEM_LOOKUPS . "
                          WHERE 1=1" . RP_PROBLEM_OPEN . $tSql . "
                          GROUP BY label ORDER BY value DESC");
    $s->execute($tP);
    return rpChartFromRows($s->fetchAll(PDO::FETCH_ASSOC), $o['limit'], $o['chart'], t('reporting.packs.problems.series'));
}

/** The shared row shape of the problem tables. */
function rpProblemRow(array $r): array
{
    return [
        'ref'      => rpProblemRef($r),
        'title'    => $r['title'],
        'status'   => ['pill' => (string)($r['status'] ?? ''), 'colour' => $r['status_colour'] ?? null],
        'priority' => (string)($r['priority'] ?? ''),
        'assignee' => $r['assignee'] ?? t('reporting.packs.unassigned'),
    ];
}

/** The shared head columns of the problem tables. */
function rpProblemColumns(): array
{
    return [
        ['key' => 'ref',      'label' => t('reporting.packs.col.ref'),      'w' => 10],
        ['key' => 'title',    'label' => t('reporting.packs.col.title'),    'w' => 30],
        ['key' => 'status',   'label' => t('reporting.packs.col.status'),   'w' => 12],
        ['key' => 'priority', 'label' => t('reporting.packs.problems.col_priority'), 'w' => 10],
        ['key' => 'assignee', 'label' => t('reporting.packs.col.assignee'), 'w' => 14],
    ];
}

/** Runs a problem-table query with LIMIT n+1 and returns [rows, truncated]. */
function rpProblemFetch(PDO $conn, string $sql, array $params, int $limit): array
{
    $s = $conn->prepare($sql . " LIMIT " . ($limit + 1));
    $s->execute($params);
    $rows = $s->fetchAll(PDO::FETCH_ASSOC);
    $more = count($rows) > $limit;
    if ($more) array_pop($rows);
    return [$rows, $more];
}

const RP_PROBLEM_SELECT = "SELECT p.id, p.problem_number, p.title, p.created_datetime, p.closed_datetime, p.workaround,
                                  ps.name AS status, ps.colour AS status_colour, pp.name AS priority, a.full_name AS assignee
                             FROM problems p " . RP_PROBLEM_LOOKUPS . "
                        LEFT JOIN analysts a ON a.id = p.assigned_analyst_id";

/**
 * Problems block: the open known errors, each with its workaround - the list a
 * service desk keeps beside it.
 */
function rpProblemsKnownErrors(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    [$tSql, $tP] = rpProblemTenant($conn, $analystId, $tenant);
    [$rows, $more] = rpProblemFetch($conn, RP_PROBLEM_SELECT . " WHERE p.is_known_error = 1" . RP_PROBLEM_OPEN . $tSql . " ORDER BY p.created_datetime ASC, p.id ASC", $tP, $o['limit']);
    $out = [];
    foreach ($rows as $r) {
        $w = trim(preg_replace('/\s+/u', ' ', (string)$r['workaround']));
        $out[] = ['ref' => rpProblemRef($r), 'title' => $r['title'],
                  'workaround' => $w !== '' ? $w : t('reporting.packs.problems.no_workaround'),
                  'age' => number_format(rpProblemAgeDays($r['created_datetime']))];
    }
    return ['kind' => 'table', 'rows' => $out,
            'columns' => [
                ['key' => 'ref',        'label' => t('reporting.packs.col.ref'),   'w' => 10],
                ['key' => 'title',      'label' => t('reporting.packs.col.title'), 'w' => 28],
                ['key' => 'workaround', 'label' => t('reporting.packs.problems.col_workaround'), 'w' => 52],
                ['key' => 'age',        'label' => t('reporting.packs.problems.col_age'), 'w' => 10],
            ],
            'note'  => $more ? t('reporting.packs.truncated', ['n' => $o['limit']]) : null,
            'empty' => t('reporting.packs.problems.empty_known')];
}

/**
 * Problems block: the problems opened (or closed) in the period.
 *
 * @param array $o  basis ('opened' or 'closed'), limit
 */
function rpProblemsList(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    $col = $o['basis'] === 'closed' ? 'p.closed_datetime' : 'p.created_datetime';
    [$tSql, $tP] = rpProblemTenant($conn, $analystId, $tenant);
    [$rows, $more] = rpProblemFetch($conn, RP_PROBLEM_SELECT . " WHERE $col >= ? AND $col < ?" . $tSql . " ORDER BY $col ASC, p.id ASC",
                                    array_merge([$range['from_utc'], $range['to_utc']], $tP), $o['limit']);
    $out = [];
    foreach ($rows as $r) {
        $out[] = rpProblemRow($r) + [
            'opened' => rpFmtDateTime($r['created_datetime']),
            'closed' => $r['closed_datetime'] ? rpFmtDateTime($r['closed_datetime']) : '',
        ];
    }
    return ['kind' => 'table', 'rows' => $out,
            'columns' => array_merge(rpProblemColumns(), [
                ['key' => 'opened', 'label' => t('reporting.packs.problems.col_opened'), 'w' => 12],
                ['key' => 'closed', 'label' => t('reporting.packs.problems.col_closed'), 'w' => 12],
            ]),
            'note'  => $more ? t('reporting.packs.truncated', ['n' => $o['limit']]) : null,
            'empty' => t('reporting.packs.problems.empty')];
}

/**
 * Problems block: the problems that collected the most tickets in the period -
 * the links made in the period, with each problem's total beside it.
 */
function rpProblemsTopTickets(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    [$tSql, $tP] = rpProblemTenant($conn, $analystId, $tenant);
    $s = $conn->prepare(
        "SELECT p.id, p.problem_number, p.title, ps.name AS status, ps.colour AS status_colour, pp.name AS priority, a.full_name AS assignee,
                COUNT(*) AS in_period,
                (SELECT COUNT(*) FROM problem_tickets t2 WHERE t2.problem_id = p.id) AS total
           FROM problem_tickets pt
           JOIN problems p ON p.id = pt.problem_id " . RP_PROBLEM_LOOKUPS . "
      LEFT JOIN analysts a ON a.id = p.assigned_analyst_id
          WHERE pt.created_datetime >= ? AND pt.created_datetime < ?" . $tSql . "
          GROUP BY p.id, p.problem_number, p.title, ps.name, ps.colour, pp.name, a.full_name
          ORDER BY in_period DESC, total DESC, p.id ASC
          LIMIT " . (int)$o['limit']);
    $s->execute(array_merge([$range['from_utc'], $range['to_utc']], $tP));
    $out = [];
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[] = rpProblemRow($r) + ['in_period' => number_format((int)$r['in_period']), 'total' => number_format((int)$r['total'])];
    }
    return ['kind' => 'table', 'rows' => $out,
            'columns' => array_merge(rpProblemColumns(), [
                ['key' => 'in_period', 'label' => t('reporting.packs.problems.col_in_period'), 'w' => 12],
                ['key' => 'total',     'label' => t('reporting.packs.problems.col_total'),     'w' => 12],
            ]),
            'empty' => t('reporting.packs.problems.empty_tickets')];
}

/**
 * Problems block: open problems older than a set number of days that still have
 * no root cause - the ones the review should push.
 *
 * @param array $o  days (older than), limit
 */
function rpProblemsNoRootCause(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    [$tSql, $tP] = rpProblemTenant($conn, $analystId, $tenant);
    [$rows, $more] = rpProblemFetch($conn, RP_PROBLEM_SELECT . "
                      WHERE (p.root_cause IS NULL OR p.root_cause = '')
                        AND p.created_datetime < UTC_TIMESTAMP() - INTERVAL ? DAY" . RP_PROBLEM_OPEN . $tSql . "
                      ORDER BY p.created_datetime ASC, p.id ASC", array_merge([(int)$o['days']], $tP), $o['limit']);
    $out = [];
    foreach ($rows as $r) $out[] = rpProblemRow($r) + ['age' => number_format(rpProblemAgeDays($r['created_datetime']))];
    return ['kind' => 'table', 'rows' => $out,
            'columns' => array_merge(rpProblemColumns(), [
                ['key' => 'age', 'label' => t('reporting.packs.problems.col_age'), 'w' => 10],
            ]),
            'note'  => $more ? t('reporting.packs.truncated', ['n' => $o['limit']]) : null,
            'empty' => t('reporting.packs.problems.empty_root_cause', ['n' => (int)$o['days']])];
}
