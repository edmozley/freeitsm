<?php
/**
 * API Endpoint: Get aggregated data for a ticket dashboard widget
 * Params: widget_id (required), status (optional filter value)
 * Returns: {labels, values} for single-series or {labels, series} for multi-series
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/timezone.php';   // DateFmt - the analyst's date format
require_once '../../includes/i18n.php';       // the SLA compliance widget's series names, in the analyst's language
I18n::initFromSession();

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('tickets');

$widget_id = $_GET['widget_id'] ?? '';
$statusFilter = $_GET['status'] ?? '';

if (empty($widget_id)) {
    echo json_encode(['success' => false, 'error' => 'widget_id is required']);
    exit;
}

try {
    $conn = connectToDatabase();

    // Get widget definition
    $wStmt = $conn->prepare("SELECT aggregate_property, series_property, is_status_filterable,
                                    default_status, date_range, department_filter, time_grouping
                             FROM ticket_dashboard_widgets WHERE id = ?");
    $wStmt->execute([$widget_id]);
    $widget = $wStmt->fetch(PDO::FETCH_ASSOC);

    if (!$widget) {
        echo json_encode(['success' => false, 'error' => 'Widget not found']);
        exit;
    }

    $prop = $widget['aggregate_property'];
    $seriesProp = $widget['series_property'];
    $dateRange = $widget['date_range'];
    $deptFilter = $widget['department_filter'] ? json_decode($widget['department_filter'], true) : null;
    $timeGrouping = $widget['time_grouping'];

    // Build composable WHERE clauses
    $whereClauses = [];
    $params = [];

    // Status filter (joined via ticket_statuses)
    if (!empty($statusFilter) && $widget['is_status_filterable']) {
        $whereClauses[] = 'ts.name = ?';
        $params[] = $statusFilter;
    } elseif (!$widget['is_status_filterable'] && $widget['default_status']) {
        $whereClauses[] = 'ts.name = ?';
        $params[] = $widget['default_status'];
    }

    // Department filter
    [$deptWhere, $deptParams] = buildDepartmentWhere($deptFilter);
    if ($deptWhere) {
        $whereClauses[] = $deptWhere;
        $params = array_merge($params, $deptParams);
    }

    // Date range filter (for categorical aggregates only — time-based handle their own)
    if (!isTimeBased($prop) && !isCreatedVsClosed($prop)) {
        [$dateWhere, $dateParam] = buildDateRangeWhere($dateRange, 'created_datetime');
        if ($dateWhere) {
            $whereClauses[] = $dateWhere;
            $params[] = $dateParam;
        }
    }

    // Multi-tenancy: scope every dashboard aggregate to the analyst's active
    // company by adding one shared condition here — all widget queries (the
    // categorical, time-series and created-vs-closed paths) derive from $where /
    // $params, so this covers them at once. No-op at N=1.
    list($ttSql, $ttParams) = ticketScopeFilter($conn, (int)$_SESSION['analyst_id'], 't');
    if ($ttSql !== '') {
        $whereClauses[] = preg_replace('/^\s*AND\s+/', '', $ttSql); // drop the leading "AND" — joined with AND below
        $params = array_merge($params, $ttParams);
    }
    // Exclude trashed (soft-deleted) tickets from every dashboard aggregate (no param).
    $whereClauses[] = 't.deleted_datetime IS NULL';

    $where = count($whereClauses) > 0 ? ' WHERE ' . implode(' AND ', $whereClauses) : '';

    // --- SLA compliance (Enterprise readiness roadmap item 6) ---
    // Of the tickets CLOSED in the widget's range (30 days unless set), the % that met their
    // response and resolution targets, per priority - two series. Counted per ticket by
    // sla_ticket_outcome(), as the Report Pack's SLA compliance block counts them.
    if ($prop === 'sla_compliance') {
        require_once __DIR__ . '/../../includes/sla.php';
        $sw = $whereClauses; $sp = $params;
        [$cw, $cp] = buildDateRangeWhere($dateRange ?: '30d', 'closed_datetime');
        if ($cw) { $sw[] = $cw; $sp[] = $cp; }
        $sw[] = 't.closed_datetime IS NOT NULL';
        $st = $conn->prepare("SELECT t.id, tp.name AS priority, tp.display_order FROM tickets t
                                LEFT JOIN ticket_statuses ts ON ts.id = t.status_id LEFT JOIN ticket_priorities tp ON tp.id = t.priority_id
                               WHERE " . implode(' AND ', $sw) . " ORDER BY tp.display_order, tp.name LIMIT 5000");
        $st->execute($sp);
        $agg = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $k = (string)($r['priority'] ?? 'No priority');
            $agg[$k] ??= ['rn' => 0, 'rm' => 0, 'sn' => 0, 'sm' => 0];
            $oc = sla_ticket_outcome($conn, (int)$r['id']);
            if ($oc['response'] !== null) { $agg[$k]['rn']++; if ($oc['response']) $agg[$k]['rm']++; }
            if ($oc['resolution'] !== null) { $agg[$k]['sn']++; if ($oc['resolution']) $agg[$k]['sm']++; }
        }
        $agg = array_filter($agg, function ($a) { return $a['rn'] + $a['sn'] > 0; });   // priorities with a target only
        $pct = function ($met, $n) { return $n > 0 ? round(100 * $met / $n, 1) : null; };
        echo json_encode(['success' => true, 'labels' => array_keys($agg), 'series' => [
            ['name' => t('tickets.dashboard.sla_response_met'), 'values' => array_values(array_map(function ($a) use ($pct) { return $pct($a['rm'], $a['rn']); }, $agg))],
            ['name' => t('tickets.dashboard.sla_resolution_met'), 'values' => array_values(array_map(function ($a) use ($pct) { return $pct($a['sm'], $a['sn']); }, $agg))],
        ]]);
        exit;
    }

    // --- Categorical aggregates (no series) ---
    if (!$seriesProp && !isTimeBased($prop) && !isCreatedVsClosed($prop)) {
        $result = getCategoricalData($conn, $prop, $where, $params);
        echo json_encode(['success' => true, 'labels' => $result['labels'], 'values' => $result['values']]);
        exit;
    }

    // --- Categorical aggregate WITH series breakdown ---
    if ($seriesProp && !isTimeBased($prop) && !isCreatedVsClosed($prop)) {
        $result = getCategoricalWithSeries($conn, $prop, $seriesProp, $where, $params);
        echo json_encode(['success' => true, 'labels' => $result['labels'], 'series' => $result['series']]);
        exit;
    }

    // --- Time-based, single series ---
    if (!$seriesProp && isTimeBased($prop)) {
        $result = getTimeData($conn, $prop, $timeGrouping, $dateRange, $where, $params);
        echo json_encode(['success' => true, 'labels' => $result['labels'], 'values' => $result['values']]);
        exit;
    }

    // --- Time-based with series breakdown ---
    if ($seriesProp && isTimeBased($prop)) {
        $result = getTimeWithSeries($conn, $prop, $seriesProp, $timeGrouping, $dateRange, $where, $params);
        echo json_encode(['success' => true, 'labels' => $result['labels'], 'series' => $result['series']]);
        exit;
    }

    // --- Created vs Closed (inherent 2-series) ---
    if (isCreatedVsClosed($prop)) {
        $result = getCreatedVsClosedData($conn, $timeGrouping, $dateRange, $where, $params);
        echo json_encode(['success' => true, 'labels' => $result['labels'], 'series' => $result['series']]);
        exit;
    }

    echo json_encode(['success' => false, 'error' => 'Unsupported aggregate type']);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}

// --- Helper functions ---

/**
 * Whether a widget property is plotted over time ('created' or 'closed') rather than
 * counted by category.
 *
 * @param mixed $prop  the widget's aggregate_property, e.g. 'status', 'created', 'closed' or 'created_vs_closed'
 */
function isTimeBased($prop) {
    return in_array($prop, ['created', 'closed']);
}

/**
 * Whether a widget property is the two-series created-versus-closed chart.
 *
 * @param mixed $prop  the widget's aggregate_property, e.g. 'status', 'created', 'closed' or 'created_vs_closed'
 */
function isCreatedVsClosed($prop) {
    return $prop === 'created_vs_closed';
}

/**
 * The tickets date column a time-based property counts by - closed_datetime for
 * 'closed', created_datetime otherwise.
 *
 * @param mixed $prop  a time-based aggregate_property: 'created' or 'closed'
 */
function getDateField($prop) {
    if ($prop === 'closed') return 'closed_datetime';
    return 'created_datetime';
}

/**
 * Turns a widget's date range ('7d', '30d', 'this_month', '3m', '6m', '12m',
 * 'this_year') into a condition on the date column and its start date.
 *
 * @param mixed $dateRange  the widget's date range: '7d', '30d', 'this_month', '3m', '6m', '12m', 'this_year' or 'all'
 * @param mixed $dateField  the tickets date column: 'created_datetime' or 'closed_datetime'
 * @return array  [sql, param] - ['', null] for 'all', empty or an unknown range
 */
function buildDateRangeWhere($dateRange, $dateField) {
    if (empty($dateRange) || $dateRange === 'all') {
        return ['', null];
    }

    $now = new DateTime('now', new DateTimeZone('UTC'));
    switch ($dateRange) {
        case '7d':         $start = (clone $now)->modify('-7 days')->format('Y-m-d'); break;
        case '30d':        $start = (clone $now)->modify('-30 days')->format('Y-m-d'); break;
        case 'this_month': $start = $now->format('Y-m-01'); break;
        case '3m':         $start = (clone $now)->modify('-3 months')->format('Y-m-d'); break;
        case '6m':         $start = (clone $now)->modify('-6 months')->format('Y-m-d'); break;
        case '12m':        $start = (clone $now)->modify('-12 months')->format('Y-m-d'); break;
        case 'this_year':  $start = $now->format('Y-01-01'); break;
        default:           return ['', null];
    }

    return ["t.{$dateField} >= ?", $start];
}

/**
 * Turns a widget's department filter into a t.department_id IN (...) condition with its
 * integer parameters - ['', []] when there is no filter.
 *
 * @param mixed $deptFilter  the widget's department ids, decoded from department_filter; null or empty for none
 */
function buildDepartmentWhere($deptFilter) {
    if (empty($deptFilter) || !is_array($deptFilter)) {
        return ['', []];
    }
    $placeholders = implode(',', array_fill(0, count($deptFilter), '?'));
    return ["t.department_id IN ({$placeholders})", array_map('intval', $deptFilter)];
}

/**
 * The SQL expression that buckets a ticket date by day, month or year for GROUP BY.
 *
 * @param mixed $timeGrouping  the bucket size: 'day', 'month' or 'year'
 * @param mixed $dateField  the tickets date column: 'created_datetime' or 'closed_datetime'
 */
function getDateExpr($timeGrouping, $dateField) {
    switch ($timeGrouping) {
        case 'day':   return "DATE(t.{$dateField})";
        case 'month': return "DATE_FORMAT(t.{$dateField}, '%Y-%m')";
        case 'year':  return "YEAR(t.{$dateField})";
    }
    return "DATE(t.{$dateField})";
}

/**
 * Every bucket key (day, month or year) from the start of the date range to today, so a
 * time chart shows empty periods as zero instead of leaving them out. An unknown range
 * means the last 12 months.
 *
 * @param mixed $dateRange  the widget's date range: '7d', '30d', 'this_month', '3m', '6m', '12m', 'this_year' or 'all'
 * @param mixed $timeGrouping  the bucket size: 'day', 'month' or 'year'
 */
function getTimeLabels($dateRange, $timeGrouping) {
    $now = new DateTime('now', new DateTimeZone('UTC'));

    switch ($dateRange) {
        case '7d':         $start = (clone $now)->modify('-7 days'); break;
        case '30d':        $start = (clone $now)->modify('-30 days'); break;
        case 'this_month': $start = new DateTime($now->format('Y-m-01'), new DateTimeZone('UTC')); break;
        case '3m':         $start = (clone $now)->modify('-3 months'); break;
        case '6m':         $start = (clone $now)->modify('-6 months'); break;
        case '12m':        $start = (clone $now)->modify('-12 months'); break;
        case 'this_year':  $start = new DateTime($now->format('Y-01-01'), new DateTimeZone('UTC')); break;
        default:           $start = (clone $now)->modify('-12 months'); break;
    }

    $labels = [];
    switch ($timeGrouping) {
        case 'day':
            $cursor = clone $start;
            while ($cursor <= $now) {
                $labels[] = $cursor->format('Y-m-d');
                $cursor->modify('+1 day');
            }
            break;
        case 'month':
            $cursor = new DateTime($start->format('Y-m-01'), new DateTimeZone('UTC'));
            $end = new DateTime($now->format('Y-m-01'), new DateTimeZone('UTC'));
            while ($cursor <= $end) {
                $labels[] = $cursor->format('Y-m');
                $cursor->modify('+1 month');
            }
            break;
        case 'year':
            $startYear = (int)$start->format('Y');
            $endYear = (int)$now->format('Y');
            for ($y = $startYear; $y <= $endYear; $y++) {
                $labels[] = (string)$y;
            }
            break;
    }
    return $labels;
}

/**
 * Turns a bucket key into the axis label in the analyst's date format - day and month
 * buckets are rendered without a time-zone shift, years as they are.
 *
 * @param mixed $raw  a bucket key: 'YYYY-MM-DD' for a day, 'YYYY-MM' for a month, the year for a year
 * @param mixed $timeGrouping  the bucket size: 'day', 'month' or 'year'
 */
function formatLabel($raw, $timeGrouping) {
    switch ($timeGrouping) {
        // Axis labels. These are bucket dates carrying no zone, so they render
        // through DateFmt directly rather than fmt_day_month(), which would
        // convert from UTC and could shift a bucket into the day before.
        case 'day':   return DateFmt::render(new DateTime($raw), DateFmt::DAY_MONTH_TEMPLATES[DateFmt::dateKey()]);
        case 'month': return DateFmt::render(new DateTime($raw . '-01'), 'MON YYYY');
        case 'year':  return (string)$raw;
    }
    return $raw;
}

/**
 * Counts tickets by one property (status, priority, department, type, category, closure
 * category, resolution code, analyst, owner, origin, first-time fix, training provided),
 * largest first.
 *
 * @param mixed $prop  the property to count by, e.g. 'status', 'priority', 'department', 'category' or 'analyst'
 * @param mixed $where  the widget's filters as " WHERE ..." on alias t, or empty for none
 * @param mixed $params  the values bound to the placeholders in $where, in order
 * @return array  {labels, values} - empty for a property it does not know
 */
function getCategoricalData($conn, $prop, $where, $params) {
    $lookupJoin = "LEFT JOIN ticket_statuses ts ON ts.id = t.status_id LEFT JOIN ticket_priorities tp ON tp.id = t.priority_id";
    if ($prop === 'status') {
        $sql = "SELECT COALESCE(ts.name, 'Unknown') AS label, COUNT(*) AS value FROM tickets t {$lookupJoin} {$where} GROUP BY ts.name ORDER BY value DESC";
    } elseif ($prop === 'priority') {
        $sql = "SELECT COALESCE(tp.name, 'Unknown') AS label, COUNT(*) AS value FROM tickets t {$lookupJoin} {$where} GROUP BY tp.name ORDER BY value DESC";
    } elseif ($prop === 'department') {
        $sql = "SELECT COALESCE(d.name, 'Unassigned') AS label, COUNT(*) AS value FROM tickets t {$lookupJoin} LEFT JOIN departments d ON d.id = t.department_id {$where} GROUP BY d.name ORDER BY value DESC";
    } elseif ($prop === 'ticket_type') {
        $sql = "SELECT COALESCE(tt.name, 'Unassigned') AS label, COUNT(*) AS value FROM tickets t {$lookupJoin} LEFT JOIN ticket_types tt ON tt.id = t.ticket_type_id {$where} GROUP BY tt.name ORDER BY value DESC";
    /* Classification (#1540). Four dimensions, and every one is a COUNT(*) over a
       SINGLE left join — which is exactly why a ticket has ONE category and not
       many. Join a many-to-many map here and a ticket with three categories is
       counted three times: the slices stop summing to the ticket count and every
       "X% of tickets were printing" on the page becomes wrong. Cross-cutting
       labels are what tags are for, and tags must never reach this function.

       'category' and 'closure_category' roll up to the ROOT, because a leaf-level
       chart of a three-deep tree is two hundred slices nobody can read. The
       ROOT-level answer is the one people actually ask for, and drilling in is a
       filter rather than a different chart.

       ⚠️ The empty label is 'Not categorised', NOT 'Unknown'. Unknown suggests the
       value is unreadable; these tickets simply predate the field or were never
       classified, which is a real and reportable state. */
    } elseif ($prop === 'category' || $prop === 'closure_category') {
        $col = $prop === 'category' ? 't.category_id' : 't.closure_category_id';
        // Two joins: the leaf the ticket points at, then its root via parent_id.
        // COALESCE picks the root's name when there is one, the leaf's when the
        // category IS a root. Three levels collapse to the top in one hop because
        // a level-3 row's parent is level 2 — so the roll-up walks to the
        // GRANDparent as well, which is what the second self-join is for.
        $sql = "SELECT COALESCE(croot.name, cmid.name, cleaf.name, 'Not categorised') AS label,
                       COUNT(*) AS value
                  FROM tickets t {$lookupJoin}
                  LEFT JOIN ticket_categories cleaf ON cleaf.id = {$col}
                  LEFT JOIN ticket_categories cmid  ON cmid.id  = cleaf.parent_id
                  LEFT JOIN ticket_categories croot ON croot.id = cmid.parent_id
                  {$where}
                 GROUP BY label ORDER BY value DESC";
    } elseif ($prop === 'resolution_code') {
        $sql = "SELECT COALESCE(rc.name, 'Not recorded') AS label, COUNT(*) AS value FROM tickets t {$lookupJoin} LEFT JOIN ticket_resolution_codes rc ON rc.id = t.resolution_code_id {$where} GROUP BY rc.name ORDER BY value DESC";
    } elseif ($prop === 'analyst') {
        $sql = "SELECT COALESCE(a.full_name, 'Unassigned') AS label, COUNT(*) AS value FROM tickets t {$lookupJoin} LEFT JOIN analysts a ON a.id = t.assigned_analyst_id {$where} GROUP BY a.full_name ORDER BY value DESC";
    } elseif ($prop === 'owner') {
        $sql = "SELECT COALESCE(a.full_name, 'Unassigned') AS label, COUNT(*) AS value FROM tickets t {$lookupJoin} LEFT JOIN analysts a ON a.id = t.owner_id {$where} GROUP BY a.full_name ORDER BY value DESC";
    } elseif ($prop === 'origin') {
        $sql = "SELECT COALESCE(o.name, 'Unknown') AS label, COUNT(*) AS value FROM tickets t {$lookupJoin} LEFT JOIN ticket_origins o ON o.id = t.origin_id {$where} GROUP BY o.name ORDER BY value DESC";
    } elseif ($prop === 'first_time_fix') {
        $sql = "SELECT CASE WHEN t.first_time_fix = 1 THEN 'Yes' WHEN t.first_time_fix = 0 THEN 'No' ELSE 'Not set' END AS label, COUNT(*) AS value FROM tickets t {$lookupJoin} {$where} GROUP BY label ORDER BY value DESC";
    } elseif ($prop === 'training_provided') {
        $sql = "SELECT CASE WHEN t.it_training_provided = 1 THEN 'Yes' WHEN t.it_training_provided = 0 THEN 'No' ELSE 'Not set' END AS label, COUNT(*) AS value FROM tickets t {$lookupJoin} {$where} GROUP BY label ORDER BY value DESC";
    } else {
        return ['labels' => [], 'values' => []];
    }

    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    $data = $stmt->fetchAll(PDO::FETCH_ASSOC);

    return [
        'labels' => array_column($data, 'label'),
        'values' => array_map('intval', array_column($data, 'value'))
    ];
}

/**
 * Counts tickets by one property, split into a series per status or priority - the
 * stacked or grouped bar chart.
 *
 * @param mixed $prop  the property to count by, e.g. 'department', 'ticket_type', 'analyst' or 'category'
 * @param mixed $seriesProp  the widget's series_property: 'status' or 'priority'
 * @param mixed $where  the widget's filters as " WHERE ..." on alias t, or empty for none
 * @param mixed $params  the values bound to the placeholders in $where, in order
 * @return array  {labels, series} from pivotToSeries()
 */
function getCategoricalWithSeries($conn, $prop, $seriesProp, $where, $params) {
    $labelExpr = '';
    $extraJoin = '';
    $lookupJoin = "LEFT JOIN ticket_statuses ts ON ts.id = t.status_id LEFT JOIN ticket_priorities tp ON tp.id = t.priority_id";

    if ($prop === 'department') {
        $labelExpr = "COALESCE(d.name, 'Unassigned')";
        $extraJoin = 'LEFT JOIN departments d ON d.id = t.department_id';
    } elseif ($prop === 'ticket_type') {
        $labelExpr = "COALESCE(tt.name, 'Unassigned')";
        $extraJoin = 'LEFT JOIN ticket_types tt ON tt.id = t.ticket_type_id';
    } elseif ($prop === 'analyst') {
        $labelExpr = "COALESCE(a.full_name, 'Unassigned')";
        $extraJoin = 'LEFT JOIN analysts a ON a.id = t.assigned_analyst_id';
    } elseif ($prop === 'owner') {
        $labelExpr = "COALESCE(a.full_name, 'Unassigned')";
        $extraJoin = 'LEFT JOIN analysts a ON a.id = t.owner_id';
    } elseif ($prop === 'origin') {
        $labelExpr = "COALESCE(o.name, 'Unknown')";
        $extraJoin = 'LEFT JOIN ticket_origins o ON o.id = t.origin_id';
    } elseif ($prop === 'category' || $prop === 'closure_category') {
        // Rolled up to the ROOT, same as getCategoricalData — see the note there.
        $col = $prop === 'category' ? 't.category_id' : 't.closure_category_id';
        $labelExpr = "COALESCE(croot.name, cmid.name, cleaf.name, 'Not categorised')";
        $extraJoin = "LEFT JOIN ticket_categories cleaf ON cleaf.id = {$col}
                      LEFT JOIN ticket_categories cmid  ON cmid.id  = cleaf.parent_id
                      LEFT JOIN ticket_categories croot ON croot.id = cmid.parent_id";
    } elseif ($prop === 'resolution_code') {
        $labelExpr = "COALESCE(rc.name, 'Not recorded')";
        $extraJoin = 'LEFT JOIN ticket_resolution_codes rc ON rc.id = t.resolution_code_id';
    } elseif ($prop === 'priority') {
        $labelExpr = "COALESCE(tp.name, 'Unknown')";
    } else {
        return ['labels' => [], 'series' => []];
    }

    $seriesCol = $seriesProp === 'status' ? "COALESCE(ts.name, 'Unknown')" : "COALESCE(tp.name, 'Unknown')";

    $sql = "SELECT {$labelExpr} AS label, {$seriesCol} AS series_val, COUNT(*) AS value
            FROM tickets t {$lookupJoin} {$extraJoin} {$where}
            GROUP BY label, series_val
            ORDER BY label, series_val";

    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    $data = $stmt->fetchAll(PDO::FETCH_ASSOC);

    return pivotToSeries($data);
}

/**
 * Counts tickets created or closed per day, month or year across the date range, with
 * every empty period filled in as zero.
 *
 * @param mixed $prop  'created' or 'closed' - which date the tickets are counted by
 * @param mixed $timeGrouping  the bucket size: 'day', 'month' or 'year'
 * @param mixed $dateRange  the widget's date range: '7d', '30d', 'this_month', '3m', '6m', '12m', 'this_year' or 'all'
 * @param mixed $where  the widget's filters as " WHERE ..." on alias t, or empty for none
 * @param mixed $params  the values bound to the placeholders in $where, in order
 * @return array  {labels, values}
 */
function getTimeData($conn, $prop, $timeGrouping, $dateRange, $where, $params) {
    $dateField = getDateField($prop);
    $dateExpr = getDateExpr($timeGrouping, $dateField);

    // Add date range filter
    [$dateWhere, $dateParam] = buildDateRangeWhere($dateRange, $dateField);
    if ($dateWhere) {
        $fullWhere = $where ? $where . " AND {$dateWhere}" : " WHERE {$dateWhere}";
        $fullParams = array_merge($params, [$dateParam]);
    } else {
        $fullWhere = $where;
        $fullParams = $params;
    }

    // For closed, require date field is not null
    if ($dateField === 'closed_datetime') {
        $notNull = "t.{$dateField} IS NOT NULL";
        $fullWhere = $fullWhere ? $fullWhere . " AND {$notNull}" : " WHERE {$notNull}";
    }

    $lookupJoin = "LEFT JOIN ticket_statuses ts ON ts.id = t.status_id LEFT JOIN ticket_priorities tp ON tp.id = t.priority_id";
    $sql = "SELECT {$dateExpr} AS label, COUNT(*) AS value FROM tickets t {$lookupJoin} {$fullWhere} GROUP BY label ORDER BY label";

    $stmt = $conn->prepare($sql);
    $stmt->execute($fullParams);
    $data = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Fill gaps
    $dataMap = [];
    foreach ($data as $row) {
        $dataMap[(string)$row['label']] = (int)$row['value'];
    }

    $allLabels = getTimeLabels($dateRange, $timeGrouping);
    $labels = [];
    $values = [];
    foreach ($allLabels as $l) {
        $labels[] = formatLabel($l, $timeGrouping);
        $values[] = $dataMap[$l] ?? 0;
    }

    return ['labels' => $labels, 'values' => $values];
}

/**
 * Counts tickets created or closed per period across the date range, split into a series
 * per status or priority, with empty periods filled in as zero.
 *
 * @param mixed $prop  'created' or 'closed' - which date the tickets are counted by
 * @param mixed $seriesProp  the widget's series_property: 'status' or 'priority'
 * @param mixed $timeGrouping  the bucket size: 'day', 'month' or 'year'
 * @param mixed $dateRange  the widget's date range: '7d', '30d', 'this_month', '3m', '6m', '12m', 'this_year' or 'all'
 * @param mixed $where  the widget's filters as " WHERE ..." on alias t, or empty for none
 * @param mixed $params  the values bound to the placeholders in $where, in order
 * @return array  {labels, series}
 */
function getTimeWithSeries($conn, $prop, $seriesProp, $timeGrouping, $dateRange, $where, $params) {
    $dateField = getDateField($prop);
    $dateExpr = getDateExpr($timeGrouping, $dateField);
    $seriesCol = $seriesProp === 'status' ? "COALESCE(ts.name, 'Unknown')" : "COALESCE(tp.name, 'Unknown')";
    $lookupJoin = "LEFT JOIN ticket_statuses ts ON ts.id = t.status_id LEFT JOIN ticket_priorities tp ON tp.id = t.priority_id";

    // Add date range filter
    [$dateWhere, $dateParam] = buildDateRangeWhere($dateRange, $dateField);
    if ($dateWhere) {
        $fullWhere = $where ? $where . " AND {$dateWhere}" : " WHERE {$dateWhere}";
        $fullParams = array_merge($params, [$dateParam]);
    } else {
        $fullWhere = $where;
        $fullParams = $params;
    }

    if ($dateField === 'closed_datetime') {
        $notNull = "t.{$dateField} IS NOT NULL";
        $fullWhere = $fullWhere ? $fullWhere . " AND {$notNull}" : " WHERE {$notNull}";
    }

    $sql = "SELECT {$dateExpr} AS label, {$seriesCol} AS series_val, COUNT(*) AS value
            FROM tickets t {$lookupJoin} {$fullWhere}
            GROUP BY label, series_val
            ORDER BY label, series_val";

    $stmt = $conn->prepare($sql);
    $stmt->execute($fullParams);
    $data = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Get all unique series values
    $seriesNames = [];
    $rawMap = [];
    foreach ($data as $row) {
        $seriesNames[(string)$row['series_val']] = true;
        $rawMap[(string)$row['label']][(string)$row['series_val']] = (int)$row['value'];
    }
    $seriesNames = array_keys($seriesNames);

    // Fill gaps in time labels
    $allLabels = getTimeLabels($dateRange, $timeGrouping);
    $labels = [];
    $seriesData = [];
    foreach ($seriesNames as $sn) {
        $seriesData[$sn] = [];
    }

    foreach ($allLabels as $l) {
        $labels[] = formatLabel($l, $timeGrouping);
        foreach ($seriesNames as $sn) {
            $seriesData[$sn][] = $rawMap[$l][$sn] ?? 0;
        }
    }

    $series = [];
    foreach ($seriesNames as $sn) {
        $series[] = ['label' => $sn, 'values' => $seriesData[$sn]];
    }

    return ['labels' => $labels, 'series' => $series];
}

/**
 * Counts tickets created and tickets closed in each period of the date range, as two
 * series on the same time labels.
 *
 * @param mixed $timeGrouping  the bucket size: 'day', 'month' or 'year'
 * @param mixed $dateRange  the widget's date range: '7d', '30d', 'this_month', '3m', '6m', '12m', 'this_year' or 'all'
 * @param mixed $where  the widget's filters as " WHERE ..." on alias t, or empty for none
 * @param mixed $params  the values bound to the placeholders in $where, in order
 * @return array  {labels, series: [Created, Closed]}
 */
function getCreatedVsClosedData($conn, $timeGrouping, $dateRange, $where, $params) {
    $createdDateExpr = getDateExpr($timeGrouping, 'created_datetime');
    $closedDateExpr = getDateExpr($timeGrouping, 'closed_datetime');

    // Created counts
    [$crDateWhere, $crDateParam] = buildDateRangeWhere($dateRange, 'created_datetime');
    if ($crDateWhere) {
        $createdWhere = $where ? $where . " AND {$crDateWhere}" : " WHERE {$crDateWhere}";
        $createdParams = array_merge($params, [$crDateParam]);
    } else {
        $createdWhere = $where;
        $createdParams = $params;
    }

    $lookupJoin = "LEFT JOIN ticket_statuses ts ON ts.id = t.status_id LEFT JOIN ticket_priorities tp ON tp.id = t.priority_id";
    $sqlCreated = "SELECT {$createdDateExpr} AS label, COUNT(*) AS value FROM tickets t {$lookupJoin} {$createdWhere} GROUP BY label ORDER BY label";
    $stmt = $conn->prepare($sqlCreated);
    $stmt->execute($createdParams);
    $createdData = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Closed counts
    [$clDateWhere, $clDateParam] = buildDateRangeWhere($dateRange, 'closed_datetime');
    $closedNotNull = "t.closed_datetime IS NOT NULL";
    if ($clDateWhere) {
        $closedWhere = $where ? $where . " AND {$clDateWhere} AND {$closedNotNull}" : " WHERE {$clDateWhere} AND {$closedNotNull}";
        $closedParams = array_merge($params, [$clDateParam]);
    } else {
        $closedWhere = $where ? $where . " AND {$closedNotNull}" : " WHERE {$closedNotNull}";
        $closedParams = $params;
    }

    $sqlClosed = "SELECT {$closedDateExpr} AS label, COUNT(*) AS value FROM tickets t {$lookupJoin} {$closedWhere} GROUP BY label ORDER BY label";
    $stmt = $conn->prepare($sqlClosed);
    $stmt->execute($closedParams);
    $closedData = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $createdMap = [];
    foreach ($createdData as $row) $createdMap[(string)$row['label']] = (int)$row['value'];
    $closedMap = [];
    foreach ($closedData as $row) $closedMap[(string)$row['label']] = (int)$row['value'];

    $allLabels = getTimeLabels($dateRange, $timeGrouping);
    $labels = [];
    $createdValues = [];
    $closedValues = [];

    foreach ($allLabels as $l) {
        $labels[] = formatLabel($l, $timeGrouping);
        $createdValues[] = $createdMap[$l] ?? 0;
        $closedValues[] = $closedMap[$l] ?? 0;
    }

    return [
        'labels' => $labels,
        'series' => [
            ['label' => 'Created', 'values' => $createdValues],
            ['label' => 'Closed', 'values' => $closedValues]
        ]
    ];
}

/**
 * Pivots label / series_val / value rows into chart series - one series per distinct
 * series value, with a count (0 when missing) for every label.
 *
 * @param mixed $data  query rows with label, series_val and value columns
 * @return array  {labels, series: [{label, values}]}
 */
function pivotToSeries($data) {
    $labelsSet = [];
    $seriesNames = [];
    $rawMap = [];

    foreach ($data as $row) {
        $labelsSet[$row['label']] = true;
        $seriesNames[$row['series_val']] = true;
        $rawMap[$row['label']][$row['series_val']] = (int)$row['value'];
    }

    $labels = array_keys($labelsSet);
    $seriesNamesList = array_keys($seriesNames);

    $series = [];
    foreach ($seriesNamesList as $sn) {
        $values = [];
        foreach ($labels as $l) {
            $values[] = $rawMap[$l][$sn] ?? 0;
        }
        $series[] = ['label' => $sn, 'values' => $values];
    }

    return ['labels' => $labels, 'series' => $series];
}
?>
