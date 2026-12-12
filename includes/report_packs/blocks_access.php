<?php
/**
 * Report Pack blocks for Access (Access-Module-Design stage 3, 12 December 2026).
 *
 *   access.kpis        services; people with access; people with privileged access; leavers
 *                      still holding access; reviews overdue (now) - and access given and
 *                      taken away in the period
 *   access.trend       access given and taken away per day, week or month across the period
 *   access.reviews     every review started in the period or still open: services done,
 *                      kept, removed, removals not done yet
 *   access.privileged  who holds privileged (high-sensitivity) access, since when, and when a
 *                      review last kept them - the privileged access report auditors ask for
 *
 * All follow the pack's company (on the service). Tables name people; Ask AI never reads a
 * table's cells (includes/report_packs/ai.php), so the rule that no AI lists who has what
 * holds - the KPIs and the trend are counts only.
 *
 * @wiki Access-Services-Developer-Guide
 */

require_once __DIR__ . '/../services/access_services.php';

/** The pack's company on the service (alias s): [sql, params]. */
function rpAccessScope(PDO $conn, int $analystId, $tenant): array
{
    return rpTenantClause($conn, $analystId, $tenant, 's.tenant_id');
}

/** One number from a query with the company clause appended. */
function rpAccessCount(PDO $conn, string $sql, array $params): int
{
    try { $s = $conn->prepare($sql); $s->execute($params); return (int)$s->fetchColumn(); } catch (Throwable $e) { return 0; }
}

/**
 * The KPI tiles: today's position and the period's movement.
 *
 * @param array $o  rpCleanOpts() options (none)
 */
function rpAccessKpis(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    [$tw, $tp] = rpAccessScope($conn, $analystId, $tenant);
    $sens = AccessServicesService::sensColReady($conn);
    $period = [$range['from_utc'], $range['to_utc']];
    $now = t('reporting.packs.access.hint_now');
    $inPeriod = t('reporting.packs.access.hint_period');
    $tiles = [
        ['label' => t('reporting.packs.access.services'), 'hint' => $now,
         'value' => number_format(rpAccessCount($conn, "SELECT COUNT(*) FROM access_services s WHERE s.is_active = 1$tw", $tp))],
        ['label' => t('reporting.packs.access.people'), 'hint' => $now,
         'value' => number_format(rpAccessCount($conn, "SELECT COUNT(DISTINCT g.user_id) FROM access_grants g JOIN access_services s ON s.id = g.service_id WHERE g.state = 'active'$tw", $tp))],
    ];
    if ($sens) {
        $tiles[] = ['label' => t('reporting.packs.access.privileged'), 'hint' => $now,
            'value' => number_format(rpAccessCount($conn, "SELECT COUNT(DISTINCT g.user_id) FROM access_grants g JOIN access_services s ON s.id = g.service_id WHERE g.state = 'active' AND s.sensitivity = 'high'$tw", $tp))];
    }
    $tiles[] = ['label' => t('reporting.packs.access.leavers'), 'hint' => $now,
        'value' => number_format(rpAccessCount($conn, "SELECT COUNT(DISTINCT g.user_id) FROM access_grants g JOIN users u ON u.id = g.user_id AND u.is_active = 0 JOIN access_services s ON s.id = g.service_id WHERE g.state = 'active'$tw", $tp))];
    $tiles[] = ['label' => t('reporting.packs.access.overdue'), 'hint' => $now,
        'value' => number_format(rpAccessCount($conn, "SELECT COUNT(*) FROM access_review_items i JOIN access_review_campaigns c ON c.id = i.campaign_id JOIN access_services s ON s.id = i.service_id WHERE i.state = 'open' AND c.due_date < UTC_DATE()$tw", $tp))];
    $tiles[] = ['label' => t('reporting.packs.access.given'), 'hint' => $inPeriod,
        'value' => number_format(rpAccessCount($conn, "SELECT COUNT(*) FROM access_grants g JOIN access_services s ON s.id = g.service_id WHERE g.granted_datetime >= ? AND g.granted_datetime < ?$tw", array_merge($period, $tp)))];
    $tiles[] = ['label' => t('reporting.packs.access.removed'), 'hint' => $inPeriod,
        'value' => number_format(rpAccessCount($conn, "SELECT COUNT(*) FROM access_grants g JOIN access_services s ON s.id = g.service_id WHERE g.state = 'removed' AND g.removed_datetime >= ? AND g.removed_datetime < ?$tw", array_merge($period, $tp)))];
    return ['kind' => 'kpi', 'tiles' => $tiles];
}

/**
 * Access given and taken away across the period.
 *
 * @param array $o  rpCleanOpts() options: grouping, chart
 */
function rpAccessTrend(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    [$grouping, $keys] = rpTimeBuckets($range, $o['grouping']);
    [$tw, $tp] = rpAccessScope($conn, $analystId, $tenant);
    $series = [];
    foreach (['given' => 'g.granted_datetime', 'removed' => 'g.removed_datetime'] as $what => $col) {
        $extra = $what === 'removed' ? " AND g.state = 'removed'" : '';
        $s = $conn->prepare("SELECT $col FROM access_grants g JOIN access_services s ON s.id = g.service_id
                              WHERE $col >= ? AND $col < ?$extra$tw");
        $s->execute(array_merge([$range['from_utc'], $range['to_utc']], $tp));
        $series[] = ['name' => t('reporting.packs.access.' . $what), 'values' => rpBucketCount($s->fetchAll(PDO::FETCH_COLUMN), $range, $grouping, $keys)];
    }
    return ['kind' => 'chart', 'chart' => $o['chart'], 'labels' => array_values($keys), 'series' => $series, 'grouping' => $grouping];
}

/**
 * Reviews started in the period, or still open: how far each got.
 *
 * @param array $o  rpCleanOpts() options: limit
 */
function rpAccessReviews(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    [$tw, $tp] = rpAccessScope($conn, $analystId, $tenant);
    $limit = (int)($o['limit'] ?? 50);
    $rows = [];
    try {
        $s = $conn->prepare(
            "SELECT c.id, c.name, c.started_datetime, c.due_date, c.state,
                    COUNT(DISTINCT i.id) AS items, COUNT(DISTINCT CASE WHEN i.state = 'done' THEN i.id END) AS items_done,
                    SUM(d.decision = 'keep') AS kept, SUM(d.decision = 'remove') AS removed,
                    SUM(d.decision = 'remove' AND COALESCE(d.removal_state, 'pending') <> 'done') AS not_done
               FROM access_review_campaigns c
               JOIN access_review_items i ON i.campaign_id = c.id
               JOIN access_services s ON s.id = i.service_id
          LEFT JOIN access_review_decisions d ON d.item_id = i.id
              WHERE (c.state = 'open' OR (c.started_datetime >= ? AND c.started_datetime < ?))$tw
           GROUP BY c.id ORDER BY c.started_datetime DESC LIMIT " . ($limit + 1));
        $s->execute(array_merge([$range['from_utc'], $range['to_utc']], $tp));
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $overdue = $r['state'] === 'open' && $r['due_date'] < gmdate('Y-m-d');
            $rows[] = [
                'review'   => (string)$r['name'],
                'started'  => rpFmtDate(substr((string)$r['started_datetime'], 0, 10)),
                'due'      => rpFmtDate((string)$r['due_date']),
                'done'     => (int)$r['items_done'] . ' / ' . (int)$r['items'],
                'kept'     => (string)(int)$r['kept'],
                'removed'  => (string)(int)$r['removed'],
                'not_done' => (string)(int)$r['not_done'],
                'state'    => ['pill' => t('reporting.packs.access.state_' . ($r['state'] === 'closed' ? 'done' : ($overdue ? 'overdue' : 'open'))),
                               'colour' => $r['state'] === 'closed' ? '#107c10' : ($overdue ? '#d13438' : '#6b7280')],
            ];
        }
    } catch (Throwable $e) { /* the review tables are not there yet */ }
    $more = count($rows) > $limit;
    $rows = array_slice($rows, 0, $limit);
    return ['kind' => 'table', 'rows' => $rows,
        'columns' => [
            ['key' => 'review',   'label' => t('reporting.packs.access.col_review'),   'w' => 26],
            ['key' => 'started',  'label' => t('reporting.packs.access.col_started'),  'w' => 12],
            ['key' => 'due',      'label' => t('reporting.packs.access.col_due'),      'w' => 12],
            ['key' => 'done',     'label' => t('reporting.packs.access.col_done'),     'w' => 11, 'align' => 'right'],
            ['key' => 'kept',     'label' => t('reporting.packs.access.col_kept'),     'w' => 9,  'align' => 'right'],
            ['key' => 'removed',  'label' => t('reporting.packs.access.col_removed'),  'w' => 10, 'align' => 'right'],
            ['key' => 'not_done', 'label' => t('reporting.packs.access.col_not_done'), 'w' => 10, 'align' => 'right'],
            ['key' => 'state',    'label' => t('reporting.packs.access.col_state'),    'w' => 10],
        ],
        'note' => $more ? t('reporting.packs.truncated', ['n' => $limit]) : null,
        'empty' => t('reporting.packs.access.empty_reviews')];
}

/**
 * Privileged access: everyone holding a high-sensitivity service, and when a review last kept them.
 *
 * @param array $o  rpCleanOpts() options: limit
 */
function rpAccessPrivileged(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    $limit = (int)($o['limit'] ?? 200);
    $rows = [];
    if (AccessServicesService::sensColReady($conn)) {
        [$tw, $tp] = rpAccessScope($conn, $analystId, $tenant);
        $reviewed = "NULL";
        try { $conn->query('SELECT 1 FROM access_review_decisions LIMIT 0');
              $reviewed = "(SELECT MAX(d.decided_datetime) FROM access_review_decisions d WHERE d.grant_id = g.id AND d.decision = 'keep')"; } catch (Throwable $e) {}
        $s = $conn->prepare(
            "SELECT s.name AS service, COALESCE(NULLIF(u.display_name, ''), u.email) AS person, u.is_active, g.granted_datetime, $reviewed AS reviewed
               FROM access_grants g JOIN access_services s ON s.id = g.service_id JOIN users u ON u.id = g.user_id
              WHERE g.state = 'active' AND s.sensitivity = 'high'$tw
           ORDER BY s.name, person LIMIT " . ($limit + 1));
        $s->execute($tp);
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = [
                'service'  => (string)$r['service'],
                'person'   => (string)$r['person'],
                'since'    => $r['granted_datetime'] ? rpFmtDate(substr((string)$r['granted_datetime'], 0, 10)) : '',
                'reviewed' => $r['reviewed'] ? rpFmtDate(substr((string)$r['reviewed'], 0, 10)) : t('reporting.packs.access.never'),
                'flag'     => (int)$r['is_active'] === 1 ? '' : ['pill' => t('reporting.packs.access.has_left'), 'colour' => '#d13438'],
            ];
        }
    }
    $more = count($rows) > $limit;
    $rows = array_slice($rows, 0, $limit);
    return ['kind' => 'table', 'rows' => $rows, 'snapshot' => true,
        'columns' => [
            ['key' => 'service',  'label' => t('reporting.packs.access.col_service'),  'w' => 28],
            ['key' => 'person',   'label' => t('reporting.packs.access.col_person'),   'w' => 28],
            ['key' => 'since',    'label' => t('reporting.packs.access.col_since'),    'w' => 14],
            ['key' => 'reviewed', 'label' => t('reporting.packs.access.col_reviewed'), 'w' => 16],
            ['key' => 'flag',     'label' => '',                                       'w' => 14],
        ],
        'note' => $more ? t('reporting.packs.truncated', ['n' => $limit]) : null,
        'empty' => t('reporting.packs.access.empty_privileged')];
}
