<?php
/**
 * Report Packs: Logistics blocks (22 Dec 2026, #554).
 *
 * Counted ONE way everywhere in this file, so two blocks in one pack never disagree:
 *   - a shipment belongs to the pack's company by logistics_shipments.tenant_id (NULL = the
 *     Default company), through rpTenantClause() like every other block;
 *   - CREATED and CLOSED in the period go by their timestamps (from_utc <= t < to_utc);
 *     DISPATCHED and ARRIVED by their dates (from_date..to_date) - the module stamps those
 *     as dates when a shipment moves to a state that means them;
 *   - ARRIVED = the courier's delivered date, or the received date when there is no delivered
 *     date (a shipment handed over in person is received without being "delivered");
 *   - LATE = arrived after its Expected date (only shipments that had one are judged);
 *   - DAYS TO ARRIVE = calendar days from dispatched to arrived (couriers work weekends too).
 * Every block needs the Logistics module ('module' on each handler) and Database Verification
 * having made the tables (rpLgxReady()).
 *
 * @wiki Logistics-Developer-Guide
 */

/** The arrival date, as SQL (see the header). */
const RP_LGX_ARRIVED = 'COALESCE(sh.delivered_date, sh.received_date)';

function rpLgxReady(PDO $conn): bool
{
    require_once __DIR__ . '/../services/logistics.php';
    return LogisticsService::ready($conn);
}

/** The pack's company, as " AND ..." over sh.tenant_id. */
function rpLgxTenant(PDO $conn, int $analystId, $tenant): array
{
    return rpTenantClause($conn, $analystId, $tenant, 'sh.tenant_id');
}

/** A courier service as one label: "Courier - Service", or "-" for none. */
const RP_LGX_COURIER = "COALESCE(NULLIF(TRIM(CONCAT(COALESCE(NULLIF(sp.trading_name, ''), sp.legal_name, ''), CASE WHEN sv.name IS NULL THEN '' ELSE CONCAT(' - ', sv.name) END)), ''), '-')";
const RP_LGX_COURIER_JOINS = 'LEFT JOIN logistics_services sv ON sv.id = sh.service_id LEFT JOIN suppliers sp ON sp.id = COALESCE(sh.supplier_id, sv.supplier_id)';

/** An empty block when Logistics is not set up yet. */
function rpLgxNotReady(string $kind): array
{
    return $kind === 'kpi' ? ['kind' => 'kpi', 'tiles' => []]
         : ['kind' => 'table', 'rows' => [], 'columns' => [], 'empty' => t('reporting.packs.lgx.not_ready')];
}

/**
 * Logistics block: the period in figures.
 *
 * @param array $range  the pack's range (from_date, to_date, from_utc, to_utc)
 * @param mixed $tenant  the pack's company: 'active', 'all' or a company id
 */
function rpLgxKpis(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    if (!rpLgxReady($conn)) return rpLgxNotReady('kpi');
    [$tSql, $tP] = rpLgxTenant($conn, $analystId, $tenant);
    $A = RP_LGX_ARRIVED;
    $st = $conn->prepare("SELECT
            SUM(sh.created_datetime >= ? AND sh.created_datetime < ?) AS created,
            SUM(sh.dispatched_date BETWEEN ? AND ?) AS dispatched,
            SUM($A BETWEEN ? AND ?) AS arrived,
            SUM(ls.meaning = 'closed' AND sh.closed_datetime >= ? AND sh.closed_datetime < ?) AS closed,
            SUM($A BETWEEN ? AND ? AND sh.expected_date IS NOT NULL AND $A > sh.expected_date) AS late,
            SUM($A BETWEEN ? AND ? AND sh.expected_date IS NOT NULL) AS judged,
            AVG(CASE WHEN $A BETWEEN ? AND ? AND sh.dispatched_date IS NOT NULL AND $A >= sh.dispatched_date THEN DATEDIFF($A, sh.dispatched_date) END) AS avg_days,
            SUM(ls.meaning = 'exception') AS exceptions
          FROM logistics_shipments sh LEFT JOIN logistics_states ls ON ls.id = sh.state_id
         WHERE 1 = 1$tSql");
    $d = [$range['from_date'], $range['to_date']]; $u = [$range['from_utc'], $range['to_utc']];
    $st->execute(array_merge($u, $d, $d, $u, $d, $d, $d, $tP));
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $n = fn($k) => number_format((int)($r[$k] ?? 0));
    $late = (int)($r['late'] ?? 0); $judged = (int)($r['judged'] ?? 0);
    return ['kind' => 'kpi', 'tiles' => [
        ['label' => t('reporting.packs.lgx.kpi_created'),    'value' => $n('created')],
        ['label' => t('reporting.packs.lgx.kpi_dispatched'), 'value' => $n('dispatched')],
        ['label' => t('reporting.packs.lgx.kpi_arrived'),    'value' => $n('arrived'), 'hint' => t('reporting.packs.lgx.kpi_arrived_hint')],
        ['label' => t('reporting.packs.lgx.kpi_closed'),     'value' => $n('closed')],
        ['label' => t('reporting.packs.lgx.kpi_late'),       'value' => $judged ? $late . ' / ' . $judged : '-', 'hint' => t('reporting.packs.lgx.kpi_late_hint')],
        ['label' => t('reporting.packs.lgx.kpi_avg_days'),   'value' => isset($r['avg_days']) && $r['avg_days'] !== null ? (string)round((float)$r['avg_days'], 1) : '-', 'hint' => t('reporting.packs.lgx.kpi_avg_hint')],
        ['label' => t('reporting.packs.lgx.kpi_exceptions'), 'value' => $n('exceptions'), 'hint' => t('reporting.packs.lgx.kpi_exceptions_hint')],
    ]];
}

/**
 * Logistics block: each courier service's shipments DISPATCHED in the period - how many have
 * arrived, how many of those were late, how many are in exception now, and the average days.
 */
function rpLgxCouriers(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    if (!rpLgxReady($conn)) return rpLgxNotReady('table');
    [$tSql, $tP] = rpLgxTenant($conn, $analystId, $tenant);
    $A = RP_LGX_ARRIVED; $C = RP_LGX_COURIER; $J = RP_LGX_COURIER_JOINS;
    $st = $conn->prepare("SELECT $C AS courier, COUNT(*) AS shipments,
            SUM($A IS NOT NULL) AS arrived,
            SUM($A IS NOT NULL AND sh.expected_date IS NOT NULL AND $A > sh.expected_date) AS late,
            SUM($A IS NOT NULL AND sh.expected_date IS NOT NULL) AS judged,
            SUM(ls.meaning = 'exception') AS exceptions,
            AVG(CASE WHEN $A IS NOT NULL AND $A >= sh.dispatched_date THEN DATEDIFF($A, sh.dispatched_date) END) AS avg_days
          FROM logistics_shipments sh LEFT JOIN logistics_states ls ON ls.id = sh.state_id $J
         WHERE sh.dispatched_date BETWEEN ? AND ?$tSql
         GROUP BY courier ORDER BY shipments DESC, courier");
    $st->execute(array_merge([$range['from_date'], $range['to_date']], $tP));
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rows[] = [
            'courier'    => (string)$r['courier'],
            'shipments'  => (string)(int)$r['shipments'],
            'arrived'    => (string)(int)$r['arrived'],
            'late'       => (int)$r['judged'] ? (int)$r['late'] . ' / ' . (int)$r['judged'] : '-',
            'exceptions' => (string)(int)$r['exceptions'],
            'days'       => $r['avg_days'] !== null ? (string)round((float)$r['avg_days'], 1) : '-',
        ];
    }
    return ['kind' => 'table', 'rows' => $rows, 'empty' => t('reporting.packs.lgx.empty_dispatched'), 'columns' => [
        ['key' => 'courier',    'label' => t('reporting.packs.lgx.col_courier'),    'w' => 34],
        ['key' => 'shipments',  'label' => t('reporting.packs.lgx.col_dispatched'), 'w' => 12, 'align' => 'right'],
        ['key' => 'arrived',    'label' => t('reporting.packs.lgx.col_arrived'),    'w' => 12, 'align' => 'right'],
        ['key' => 'late',       'label' => t('reporting.packs.lgx.col_late'),       'w' => 12, 'align' => 'right'],
        ['key' => 'exceptions', 'label' => t('reporting.packs.lgx.col_exceptions'), 'w' => 14, 'align' => 'right'],
        ['key' => 'days',       'label' => t('reporting.packs.lgx.col_avg_days'),   'w' => 16, 'align' => 'right'],
    ]];
}

/** Logistics block: shipments CREATED in the period, by purpose (and its direction) or by direction. */
function rpLgxBreakdown(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    if (!rpLgxReady($conn)) return rpLgxNotReady('table');
    [$tSql, $tP] = rpLgxTenant($conn, $analystId, $tenant);
    $by = $o['by'] ?? 'purpose';
    $st = $conn->prepare("SELECT sh.direction, lp.name AS purpose, COUNT(*) AS n
                            FROM logistics_shipments sh LEFT JOIN logistics_purposes lp ON lp.id = sh.purpose_id
                           WHERE sh.created_datetime >= ? AND sh.created_datetime < ?$tSql
                           GROUP BY sh.direction, lp.name");
    $st->execute(array_merge([$range['from_utc'], $range['to_utc']], $tP));
    $agg = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $dir = t('reporting.packs.lgx.dir_' . $r['direction']);
        $label = $by === 'direction' ? $dir : ($r['purpose'] !== null ? $r['purpose'] . ' (' . $dir . ')' : t('reporting.packs.lgx.no_purpose') . ' (' . $dir . ')');
        $agg[$label] = ($agg[$label] ?? 0) + (int)$r['n'];
    }
    arsort($agg);
    $rows = [];
    foreach ($agg as $label => $n) $rows[] = ['label' => $label, 'value' => $n];
    return rpChartFromRows($rows, (int)($o['limit'] ?? 12), (string)($o['chart'] ?? 'hbar'), t('reporting.packs.lgx.series_shipments'));
}

/** Logistics block: shipments CREATED per day / week / month, one series per direction. */
function rpLgxTrend(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    if (!rpLgxReady($conn)) return rpLgxNotReady('table');
    [$grouping, $keys] = rpTimeBuckets($range, (string)($o['grouping'] ?? 'auto'));
    [$tSql, $tP] = rpLgxTenant($conn, $analystId, $tenant);
    $series = [];
    foreach (['out', 'in', 'transfer'] as $dir) {
        $st = $conn->prepare("SELECT sh.created_datetime FROM logistics_shipments sh
                               WHERE sh.direction = ? AND sh.created_datetime >= ? AND sh.created_datetime < ?$tSql");
        $st->execute(array_merge([$dir, $range['from_utc'], $range['to_utc']], $tP));
        $series[] = ['name' => t('reporting.packs.lgx.dir_' . $dir), 'values' => rpBucketCount($st->fetchAll(PDO::FETCH_COLUMN), $range, $grouping, $keys)];
    }
    return ['kind' => 'chart', 'chart' => (string)($o['chart'] ?? 'bar'), 'labels' => array_values($keys), 'series' => $series, 'grouping' => $grouping];
}

/** Logistics block: each shipment that ARRIVED in the period - how long it took and whether it was late. */
function rpLgxDeliveryTimes(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    if (!rpLgxReady($conn)) return rpLgxNotReady('table');
    [$tSql, $tP] = rpLgxTenant($conn, $analystId, $tenant);
    $A = RP_LGX_ARRIVED; $C = RP_LGX_COURIER; $J = RP_LGX_COURIER_JOINS;
    $st = $conn->prepare("SELECT sh.id, sh.title, sh.dispatched_date, sh.expected_date, $A AS arrived, $C AS courier
                            FROM logistics_shipments sh $J
                           WHERE $A BETWEEN ? AND ?$tSql
                           ORDER BY arrived DESC, sh.id DESC LIMIT 1000");
    $st->execute(array_merge([$range['from_date'], $range['to_date']], $tP));
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $days = $r['dispatched_date'] && $r['arrived'] >= $r['dispatched_date'] ? (int)((strtotime($r['arrived']) - strtotime($r['dispatched_date'])) / 86400) : null;
        $rows[] = [
            'shipment'   => rpLgxName($r),
            'courier'    => (string)$r['courier'],
            'dispatched' => $r['dispatched_date'] ? rpFmtDate($r['dispatched_date']) : '-',
            'arrived'    => rpFmtDate($r['arrived']),
            'days'       => $days === null ? '-' : (string)$days,
            'expected'   => $r['expected_date'] ? rpFmtDate($r['expected_date']) : '-',
            'result'     => !$r['expected_date'] ? '-' : t($r['arrived'] > $r['expected_date'] ? 'reporting.packs.lgx.late' : 'reporting.packs.lgx.on_time'),
        ];
    }
    return ['kind' => 'table', 'rows' => $rows, 'empty' => t('reporting.packs.lgx.empty_arrived'), 'columns' => [
        ['key' => 'shipment',   'label' => t('reporting.packs.lgx.col_shipment'),   'w' => 28],
        ['key' => 'courier',    'label' => t('reporting.packs.lgx.col_courier'),    'w' => 18],
        ['key' => 'dispatched', 'label' => t('reporting.packs.lgx.col_dispatched_on'), 'w' => 12],
        ['key' => 'arrived',    'label' => t('reporting.packs.lgx.col_arrived_on'), 'w' => 12],
        ['key' => 'days',       'label' => t('reporting.packs.lgx.col_days'),       'w' => 8, 'align' => 'right'],
        ['key' => 'expected',   'label' => t('reporting.packs.lgx.col_expected'),   'w' => 12],
        ['key' => 'result',     'label' => t('reporting.packs.lgx.col_result'),     'w' => 10],
    ]];
}

/** "SHP-00012 - what is in it". */
function rpLgxName(array $r): string
{
    return trim('SHP-' . str_pad((string)(int)$r['id'], 5, '0', STR_PAD_LEFT) . ($r['title'] ? ' - ' . $r['title'] : ''));
}

/**
 * Logistics block: a list of shipments - CREATED in the period, or what stands NOW (open,
 * in exception, past the expected date: the Dashboard's own conditions, ignoring the period).
 */
function rpLgxList(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    if (!rpLgxReady($conn)) return rpLgxNotReady('table');
    [$tSql, $tP] = rpLgxTenant($conn, $analystId, $tenant);
    $which = $o['which'] ?? 'created';
    $C = RP_LGX_COURIER; $J = RP_LGX_COURIER_JOINS;
    $m = "COALESCE(ls.meaning, 'draft')";
    if ($which === 'open')          { $w = "$m NOT IN ('closed', 'cancelled')"; $p = []; }
    elseif ($which === 'exception') { $w = "$m = 'exception'"; $p = []; }
    elseif ($which === 'overdue')   { $w = "sh.expected_date IS NOT NULL AND sh.expected_date < UTC_DATE() AND $m IN ('draft', 'ready', 'in_transit')"; $p = []; }
    else                            { $w = 'sh.created_datetime >= ? AND sh.created_datetime < ?'; $p = [$range['from_utc'], $range['to_utc']]; }
    $st = $conn->prepare("SELECT sh.id, sh.tenant_id, sh.title, sh.direction, sh.created_datetime, sh.from_type, sh.to_type, sh.from_location_id, sh.to_location_id,
                                 sh.from_address, sh.to_address, ls.name AS state, $C AS courier,
                                 COALESCE(NULLIF(fu.preferred_name, ''), NULLIF(fu.display_name, ''), fu.email) AS from_person,
                                 COALESCE(NULLIF(tu.preferred_name, ''), NULLIF(tu.display_name, ''), tu.email) AS to_person,
                                 (SELECT COUNT(*) FROM logistics_shipment_assets x WHERE x.shipment_id = sh.id) AS assets
                            FROM logistics_shipments sh
                            LEFT JOIN logistics_states ls ON ls.id = sh.state_id
                            LEFT JOIN users fu ON fu.id = sh.from_user_id
                            LEFT JOIN users tu ON tu.id = sh.to_user_id
                            $J
                           WHERE $w$tSql
                           ORDER BY sh.id DESC LIMIT " . (int)($o['limit'] ?? 500));
    $st->execute(array_merge($p, $tP));
    require_once __DIR__ . '/../record_locations.php';
    $end = function (array $r, string $side) use ($conn): string {
        switch ($r[$side . '_type']) {
            case 'location': return (string)recordLocationPath($conn, $r[$side . '_location_id'] !== null ? (int)$r[$side . '_location_id'] : null, isset($r['tenant_id']) && $r['tenant_id'] !== null ? (int)$r['tenant_id'] : null);
            case 'person':   return (string)$r[$side . '_person'];
            case 'address':  return trim((string)strtok((string)$r[$side . '_address'], "\n"));
        }
        return '-';
    };
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rows[] = [
            'shipment'  => rpLgxName($r),
            'direction' => t('reporting.packs.lgx.dir_' . $r['direction']),
            'route'     => $end($r, 'from') . ' -> ' . $end($r, 'to'),
            'courier'   => (string)$r['courier'],
            'state'     => (string)($r['state'] ?? t('reporting.packs.lgx.draft')),
            'assets'    => (string)(int)$r['assets'],
            'created'   => rpFmtDate(substr((string)$r['created_datetime'], 0, 10)),
        ];
    }
    return ['kind' => 'table', 'rows' => $rows, 'empty' => t('reporting.packs.lgx.empty_list'), 'columns' => [
        ['key' => 'shipment',  'label' => t('reporting.packs.lgx.col_shipment'),  'w' => 24],
        ['key' => 'direction', 'label' => t('reporting.packs.lgx.col_direction'), 'w' => 9],
        ['key' => 'route',     'label' => t('reporting.packs.lgx.col_route'),     'w' => 25],
        ['key' => 'courier',   'label' => t('reporting.packs.lgx.col_courier'),   'w' => 16],
        ['key' => 'state',     'label' => t('reporting.packs.col.status'),        'w' => 12],
        ['key' => 'assets',    'label' => t('reporting.packs.lgx.col_assets'),    'w' => 6, 'align' => 'right'],
        ['key' => 'created',   'label' => t('reporting.packs.lgx.col_created'),   'w' => 10],
    ]];
}
