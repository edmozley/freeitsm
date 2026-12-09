<?php
/**
 * Projects - the budget (3.2.0): planned against actual, in the project's own
 * currency, with labour worked out from the time logged on its tasks.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * 🔑 FLEXIBLE, WITH NO WAY TO PAINT YOURSELF INTO A CORNER (Ed, 2026-10-08:
 * "flexible, but not letting someone get in a tricky situation if they change
 * their mind later"). Every choice here can be changed later without quietly
 * rewriting what is already recorded:
 *
 *  - CURRENCY IS STORED ON THE PROJECT (projects.currency), stamped when it is
 *    created or first budgeted - never derived from the install default on
 *    read. Changing the default later affects new projects only.
 *  - AMOUNTS IN DIFFERENT CURRENCIES ARE NEVER ADDED. Anything that totals
 *    across projects (Report Packs, Watchtower) groups by currency. A contract
 *    in another currency is shown on its line but not counted.
 *  - RATES HAVE AN EFFECTIVE-FROM DATE (project_labour_rates). Time logged on a
 *    day is priced at the rate in force that day, so raising a rate today does
 *    not re-price last month.
 *  - HOW LABOUR IS COSTED IS A SETTING read on every view (hours / rate /
 *    analyst), and labour is never stored as money - switching mode just shows
 *    the same time differently.
 *  - Default and analyst rates are in the INSTALL currency; a project rate is
 *    in the PROJECT's. Time that only an install-currency rate could price, on
 *    a project in another currency, is shown as unpriced hours - never
 *    silently converted.
 *
 * Budget lines hold planned and actual amounts per line. Labour is not a line.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * OVER TIME AND THE FORECAST (3.3.0)
 *  - A line may say WHEN: planned_date (when the money is expected to go out)
 *    and spent_date (when it went). Undated planned money counts from the
 *    project's start; undated actual money from the day the line was last saved.
 *  - A line's FORECAST - what it is now expected to cost in the end - is what
 *    somebody typed (forecast_amount), otherwise the larger of planned and
 *    actual: money already spent is not a saving until the line is finished.
 *  - LABOUR STILL TO COME is the hours left on open tasks' estimates (estimate
 *    minus the time logged on that task), priced at the rate in force today -
 *    projectLabourToCome(). Off with project_forecast_labour = 0.
 *  - 🔑 NOTHING IS COUNTED TWICE: a labour-category line with no typed actual is
 *    the PLAN for labour, so the forecast takes the larger of those lines and
 *    labour (logged + still to come) - not both.
 *  - project_cost_basis says whether the cost tolerance measures actual spend
 *    (the 3.2.0 behaviour, the default) or the forecast.
 */

require_once __DIR__ . '/../service_context.php';   // ServiceError, thrown below (GH #288)
require_once __DIR__ . '/settings.php';

const PROJECT_BUDGET_CATEGORIES = ['hardware', 'software', 'services', 'labour', 'travel', 'other'];

/**
 * True when the budget tables and the projects.currency column exist (after Database
 * Verification). Cached per request.
 */
function projectBudgetReady(PDO $conn): bool
{
    static $ready = null;
    if ($ready === null) {
        try { $conn->query("SELECT 1 FROM project_budget_lines LIMIT 0"); $conn->query("SELECT 1 FROM project_labour_rates LIMIT 0"); $conn->query("SELECT currency FROM projects LIMIT 0"); $ready = true; }
        catch (Throwable) { $ready = false; }
    }
    return $ready;
}

/**
 * Whether a budget line can name a task yet (project_budget_lines.task_id - Database Verification adds it).
 * Cached per request.
 */
function projectBudgetTaskReady(PDO $conn): bool
{
    static $ready = null;
    if ($ready === null) {
        try { $conn->query("SELECT task_id FROM project_budget_lines LIMIT 0"); $ready = true; }
        catch (Throwable) { $ready = false; }
    }
    return $ready;
}

/** The install's currency (Projects -> Settings -> Budget). */
function projectInstallCurrency(PDO $conn): string
{
    return projectSetting($conn, 'project_currency') ?: Money::defaultCurrency();
}

/**
 * A project's currency: its own, or - not yet stamped - the install's.
 *
 * @param array $p  the projects row - its currency column is read
 */
function projectCurrencyOf(PDO $conn, array $p): string
{
    return !empty($p['currency']) ? strtoupper((string)$p['currency']) : projectInstallCurrency($conn);
}

/** Stamp the install currency on a project that has none, so a later change of default cannot relabel it. */
function projectStampCurrency(PDO $conn, int $projectId): void
{
    try {
        $conn->prepare("UPDATE projects SET currency = ? WHERE id = ? AND (currency IS NULL OR currency = '')")->execute([projectInstallCurrency($conn), $projectId]);
    } catch (Throwable) { /* before Database Verification */ }
}

/** Every rate, [scope][ref] => [[from, rate], ...] newest first. Cached per request. */
function projectLabourRates(PDO $conn): array
{
    if (isset($GLOBALS['__prj_labour_rates'])) return $GLOBALS['__prj_labour_rates'];
    $out = [];
    try {
        foreach ($conn->query("SELECT scope, ref_id, hourly_rate, effective_from FROM project_labour_rates ORDER BY effective_from DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[$r['scope']][(int)($r['ref_id'] ?? 0)][] = [(string)$r['effective_from'], (float)$r['hourly_rate']];
        }
    } catch (Throwable) { /* before Database Verification */ }
    return $GLOBALS['__prj_labour_rates'] = $out;
}

/** Forget the cached rates - after a rate is saved in the same request. */
function projectLabourRatesReset(): void
{
    unset($GLOBALS['__prj_labour_rates']);
}

/**
 * The rate in force on $date for one scope/ref, or null.
 *
 * @param array $rates  every rate, as projectLabourRates() returns it: [scope][ref] => [[from, rate], ...] newest first
 * @param string $scope  'default', 'project' or 'analyst'
 * @param int $ref  the project or analyst id the rate belongs to; 0 for the default rate
 * @param string $date  the day to price, 'Y-m-d'
 */
function projectRateOn(array $rates, string $scope, int $ref, string $date): ?float
{
    foreach ($rates[$scope][$ref] ?? [] as [$from, $rate]) {
        if ($from <= $date) return $rate;
    }
    return null;
}

/**
 * The hourly rate for one hour of logged time, by the labour mode (#282: shared by
 * projectLabour() and projectLabourByAccount(), so both price an hour the same way).
 * null = no rate applies (unpriced), or hours mode.
 *
 * @param array $rates  every rate, from projectLabourRates()
 * @param string $mode  hours | rate | analyst (project_labour_mode)
 * @param int $projectId  the project the time is for
 * @param bool $sameCurrency  whether the project's currency is the install's (default and analyst rates are in the install currency)
 * @param int $analystId  who logged it
 * @param string $date  the day it was logged, 'Y-m-d'
 */
function projectEntryRate(array $rates, string $mode, int $projectId, bool $sameCurrency, int $analystId, string $date): ?float
{
    if ($mode === 'rate') {
        // The project's own rate first (its currency), then the default (install currency).
        $rate = projectRateOn($rates, 'project', $projectId, $date);
        if ($rate === null && $sameCurrency) $rate = projectRateOn($rates, 'default', 0, $date);
        return $rate;
    }
    if ($mode === 'analyst' && $sameCurrency) {
        return projectRateOn($rates, 'analyst', $analystId, $date) ?? projectRateOn($rates, 'default', 0, $date);
    }
    return null;
}

/**
 * The time logged on projects' tasks AND their subtasks: [[project_id, task_id, parent_task_id, analyst_id, minutes, d], ...].
 *
 * TRAP: a subtask carries no project_id of its own - it belongs through its parent.
 * Until 5.1.0 the budget read only t.project_id, so time logged on SUBTASKS never
 * reached a project's labour, while the Plan (projects/read.php) counted it.
 *
 * @param int[] $projectIds  the projects
 */
function projectTimeEntries(PDO $conn, array $projectIds): array
{
    $ids = array_values(array_filter(array_map('intval', $projectIds)));
    if (!$ids) return [];
    $in = implode(',', array_fill(0, count($ids), '?'));
    try {
        $st = $conn->prepare("SELECT COALESCE(t.project_id, p.project_id) AS project_id, t.id AS task_id, t.parent_task_id,
                                       e.analyst_id, e.time_spent_minutes, DATE(e.entry_datetime) AS d
                                  FROM task_time_entries e
                                  JOIN tasks t ON t.id = e.task_id
                             LEFT JOIN tasks p ON p.id = t.parent_task_id
                                 WHERE e.is_active = 1
                                   AND (t.project_id IN ($in) OR (t.project_id IS NULL AND p.project_id IN ($in)))");
        $st->execute(array_merge($ids, $ids));
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable) {
        return [];
    }
}

/**
 * Labour for projects: time logged on their tasks, and what it cost.
 * @param array $projects id => row (needs id, currency)
 * @param bool $byDay  true to add 'days' => [date => cost] to each project, for the spend chart
 * @return array id => [minutes, priced_minutes, cost (null in hours mode), unpriced_minutes]
 */
function projectLabour(PDO $conn, array $projects, bool $byDay = false): array
{
    $out = [];
    foreach ($projects as $id => $_) $out[(int)$id] = ['minutes' => 0, 'priced_minutes' => 0, 'cost' => null, 'unpriced_minutes' => 0] + ($byDay ? ['days' => []] : []);
    if (!$projects) return $out;
    $mode = projectSetting($conn, 'project_labour_mode') ?: 'hours';
    $install = projectInstallCurrency($conn);
    $rates = projectLabourRates($conn);
    $ids = array_map('intval', array_keys($projects));
    $rows = projectTimeEntries($conn, $ids);   // tasks and their subtasks (5.1.0)
    foreach ($rows as $r) {
        $pid = (int)$r['project_id'];
        $min = (int)$r['time_spent_minutes'];
        $out[$pid]['minutes'] += $min;
        if ($mode === 'hours') continue;
        $sameCurrency = projectCurrencyOf($conn, $projects[$pid]) === $install;
        $rate = projectEntryRate($rates, $mode, $pid, $sameCurrency, (int)$r['analyst_id'], $r['d']);
        if ($rate === null) { $out[$pid]['unpriced_minutes'] += $min; continue; }
        $out[$pid]['priced_minutes'] += $min;
        $out[$pid]['cost'] = ($out[$pid]['cost'] ?? 0) + round($min / 60 * $rate, 2);
        if ($byDay) $out[$pid]['days'][$r['d']] = ($out[$pid]['days'][$r['d']] ?? 0) + round($min / 60 * $rate, 2);
    }
    if ($mode !== 'hours') foreach ($out as &$o) if ($o['cost'] === null && $o['minutes'] > 0) $o['cost'] = 0.0;
    unset($o);
    return $out;
}

/**
 * Budget totals for many projects at once - for health, exceptions, reports.
 * @param array $projects id => row (needs currency)
 * @return array id => [planned, actual, currency, has_budget]
 */
function projectBudgetTotals(PDO $conn, array $projects): array
{
    $out = [];
    if (!$projects || !projectBudgetReady($conn)) return $out;
    $ids = array_map('intval', array_keys($projects));
    $st = $conn->prepare("SELECT l.*, c.contract_value, c.currency AS contract_currency
                            FROM project_budget_lines l LEFT JOIN contracts c ON c.id = l.contract_id
                           WHERE l.project_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
    $st->execute($ids);
    $blank = fn($cur) => ['planned' => 0.0, 'actual' => 0.0, 'currency' => $cur, 'has_budget' => false, 'forecast' => 0.0, '_cover' => 0.0];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $pid = (int)$r['project_id'];
        $cur = projectCurrencyOf($conn, $projects[$pid]);
        $o = $out[$pid] ?? $blank($cur);
        $o['has_budget'] = true;
        $o['planned'] += (float)($r['planned_amount'] ?? 0);
        $act = projectLineActual($r, $cur)[0];
        $o['actual']  += (float)($act ?? 0);
        $fc = projectLineForecast($r, $act);
        if (projectLineCoversLabour($r)) $o['_cover'] += (float)($fc ?? 0); else $o['forecast'] += (float)($fc ?? 0);
        $out[$pid] = $o;
    }
    $toCome = projectSetting($conn, 'project_forecast_labour') !== '0' ? projectLabourToCome($conn, $projects) : [];
    foreach (projectLabour($conn, $projects) as $pid => $l) {
        $o = $out[$pid] ?? $blank(projectCurrencyOf($conn, $projects[$pid]));
        if ($l['cost'] !== null && $l['cost'] != 0) $o['actual'] += $l['cost'];
        $labour = (float)($l['cost'] ?? 0) + (float)($toCome[$pid]['cost'] ?? 0);
        $o['forecast'] += max($o['_cover'], $labour);
        $out[$pid] = $o;
    }
    $basis = projectSetting($conn, 'project_cost_basis') === 'forecast' ? 'forecast' : 'actual';
    foreach ($out as $pid => $o) {
        unset($o['_cover']);
        $o['forecast'] = round($o['forecast'], 2);
        // What the cost tolerance measures (project_cost_basis).
        $o['basis'] = $basis;
        $o['measured'] = $basis === 'forecast' ? $o['forecast'] : $o['actual'];
        $out[$pid] = $o;
    }
    return $out;
}

/**
 * One line's actual and where it came from: [amount|null, 'typed'|'contract'|null, mismatch?].
 * A typed actual wins; otherwise a linked contract's value - only in the same currency.
 *
 * @param array $r  a project_budget_lines row, with the linked contract's contract_value and contract_currency
 * @param string $currency  the project's currency code, e.g. 'GBP'
 */
function projectLineActual(array $r, string $currency): array
{
    if ($r['actual_amount'] !== null && $r['actual_amount'] !== '') return [(float)$r['actual_amount'], 'typed', false];
    if (isset($r['contract_value']) && $r['contract_value'] !== null) {
        $cc = strtoupper((string)($r['contract_currency'] ?? ''));
        if ($cc === '' || $cc === $currency) return [(float)$r['contract_value'], 'contract', false];
        return [null, null, true];   // another currency: shown, never added
    }
    return [null, null, false];
}

/**
 * A line's forecast: what was typed, else the larger of planned and actual; null when it has neither (3.3.0).
 *
 * @param array $r  a project_budget_lines row - forecast_amount and planned_amount are read
 * @param ?float $actual  the line's actual from projectLineActual(); null when it has none
 */
function projectLineForecast(array $r, ?float $actual): ?float
{
    if (isset($r['forecast_amount']) && $r['forecast_amount'] !== null && $r['forecast_amount'] !== '') return (float)$r['forecast_amount'];
    $planned = $r['planned_amount'] !== null && $r['planned_amount'] !== '' ? (float)$r['planned_amount'] : null;
    if ($planned === null && $actual === null) return null;
    return max($planned ?? 0.0, $actual ?? 0.0);
}

/**
 * A labour line with no typed actual is the PLAN for labour: the time logged on
 * the project's tasks is what it is spent on, so the forecast takes the larger
 * of these lines and labour, never both (3.3.0).
 *
 * @param array $r  a project_budget_lines row - category and actual_amount are read
 */
function projectLineCoversLabour(array $r): bool
{
    return ($r['category'] ?? '') === 'labour' && ($r['actual_amount'] === null || $r['actual_amount'] === '');
}

/**
 * Labour still to come (3.3.0): the hours left on open tasks' estimates -
 * each task's estimate less the time logged on that task - priced at the rate
 * in force today, the same rules as projectLabour(). In hours mode, or where no
 * rate applies, the hours are counted and the cost is left out.
 *
 * @param array $projects  id => projects row (needs currency)
 * @return array id => [hours, cost|null, unpriced_hours, open_unestimated]
 */
function projectLabourToCome(PDO $conn, array $projects): array
{
    $out = [];
    foreach ($projects as $id => $_) $out[(int)$id] = ['hours' => 0.0, 'cost' => null, 'unpriced_hours' => 0.0, 'open_unestimated' => 0];
    if (!$projects) return $out;
    $mode = projectSetting($conn, 'project_labour_mode') ?: 'hours';
    $install = projectInstallCurrency($conn);
    $rates = projectLabourRates($conn);
    $today = gmdate('Y-m-d');
    $ids = array_map('intval', array_keys($projects));
    try {
        $st = $conn->prepare("SELECT t.project_id, t.estimate_hours, t.assigned_analyst_id,
                                       (SELECT COALESCE(SUM(e.time_spent_minutes), 0) FROM task_time_entries e WHERE e.task_id = t.id AND e.is_active = 1) AS logged
                                  FROM tasks t LEFT JOIN task_statuses ts ON ts.id = t.status_id
                                 WHERE t.project_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ") AND COALESCE(ts.is_closed, 0) = 0");
        $st->execute($ids);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable) {
        return $out;   // before estimates existed
    }
    foreach ($rows as $r) {
        $pid = (int)$r['project_id'];
        if ($r['estimate_hours'] === null) { $out[$pid]['open_unestimated']++; continue; }
        $left = max(0.0, (float)$r['estimate_hours'] - (int)$r['logged'] / 60);
        if ($left <= 0) continue;
        $out[$pid]['hours'] += $left;
        if ($mode === 'hours') continue;
        $same = projectCurrencyOf($conn, $projects[$pid]) === $install;
        $rate = null;
        if ($mode === 'rate') {
            $rate = projectRateOn($rates, 'project', $pid, $today);
            if ($rate === null && $same) $rate = projectRateOn($rates, 'default', 0, $today);
        } elseif ($same) {
            $rate = ($r['assigned_analyst_id'] ? projectRateOn($rates, 'analyst', (int)$r['assigned_analyst_id'], $today) : null) ?? projectRateOn($rates, 'default', 0, $today);
        }
        if ($rate === null) { $out[$pid]['unpriced_hours'] += $left; continue; }
        $out[$pid]['cost'] = ($out[$pid]['cost'] ?? 0) + round($left * $rate, 2);
    }
    foreach ($out as &$o) { $o['hours'] = round($o['hours'], 2); $o['unpriced_hours'] = round($o['unpriced_hours'], 2); }
    unset($o);
    return $out;
}

/**
 * Spend over time for the chart (3.3.0): cumulative planned and actual by day,
 * with the forecast from today to the target finish and the lines to measure
 * against. Undated planned money counts from the start; undated actual money
 * from the day its line was last saved; labour on the day it was logged.
 *
 * @param array $project  the projects row - start_date, created_datetime and target_end_date are read
 * @param array $lineRows  one entry per budget line: planned, actual, currency_mismatch, planned_date, spent_date, saved
 * @param array $labourDays  labour cost by day, date => amount, from projectLabour(..., true)
 * @param float $planned  the planned total
 * @param float $actual  the actual total, labour included
 * @param float $forecast  the forecast total (estimate at completion)
 */
function projectBudgetTimeline(PDO $conn, array $project, array $lineRows, array $labourDays, float $planned, float $actual, float $forecast): array
{
    $today = gmdate('Y-m-d');
    $start = $project['start_date'] ?: substr((string)$project['created_datetime'], 0, 10);
    $plan = []; $act = []; $undated = 0;
    foreach ($lineRows as $r) {
        if ($r['planned'] !== null) {
            if (!$r['planned_date']) $undated++;
            $d = $r['planned_date'] ?: $start;
            $plan[$d] = ($plan[$d] ?? 0) + $r['planned'];
        }
        if ($r['actual'] !== null && !$r['currency_mismatch']) {
            $d = $r['spent_date'] ?: ($r['saved'] ?: $today);
            $act[$d] = ($act[$d] ?? 0) + $r['actual'];
        }
    }
    foreach ($labourDays as $d => $c) $act[$d] = ($act[$d] ?? 0) + $c;
    $dates = array_unique(array_merge(array_keys($plan), array_keys($act), [$start, $today]));
    sort($dates);
    $points = []; $p = 0.0; $a = 0.0;
    foreach ($dates as $d) {
        $p += $plan[$d] ?? 0; $a += $act[$d] ?? 0;
        $points[] = ['d' => $d, 'planned' => round($p, 2), 'actual' => $d <= $today ? round($a, 2) : null];
    }
    $end = $project['target_end_date'] ?? null;
    return [
        'points'   => $points,
        'today'    => $today,
        'target'   => $end,
        // A dashed line from what has been spent today to the forecast at the finish.
        'forecast' => $end && $end > $today && round($forecast, 2) != round($actual, 2) ? ['from' => $today, 'to' => $end, 'start' => round($actual, 2), 'end' => round($forecast, 2)] : null,
        'undated'  => $undated,
    ];
}

/**
 * Earned value (3.3.0), from what the budget already holds:
 *   BAC  budget at completion - the planned total
 *   PV   planned value by date - the cumulative planned spend (the timeline's planned line)
 *   EV   earned value by date - BAC x the share of today's whole scope that was done by
 *        then: by estimated hours when the project's tasks have estimates, otherwise by
 *        count. It only ever rises.
 *   AC   actual cost by date - the cumulative actual (the timeline's actual line)
 * Today's indices: CPI = EV / AC (above 1 = under budget), SPI = EV / PV (above 1 =
 * ahead), CV = EV - AC, SV = EV - PV, EAC = BAC / CPI, VAC = BAC - EAC.
 * Null when there is no planned budget or no work to measure.
 *
 * @param array $timeline  the spend timeline from projectBudgetTimeline() - its points are used as PV and AC
 * @param float $bac  budget at completion: the planned total
 */
function projectEarnedValue(PDO $conn, int $projectId, array $timeline, float $bac): ?array
{
    if ($bac <= 0 || empty($timeline['points'])) return null;
    try {
        $st = $conn->prepare("SELECT DATE(t.created_datetime) AS c, DATE(t.completed_datetime) AS f, t.estimate_hours AS h, COALESCE(s.is_closed, 0) AS closed
                                FROM tasks t LEFT JOIN task_statuses s ON s.id = t.status_id
                               WHERE t.project_id = ? AND t.parent_task_id IS NULL");
        $st->execute([$projectId]);
        $tasks = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable) {
        return null;   // before estimates existed
    }
    if (!$tasks) return null;
    $byHours = array_sum(array_map(fn($t) => (float)($t['h'] ?? 0), $tasks)) > 0;
    $weight = fn($t) => $byHours ? (float)($t['h'] ?? 0) : 1.0;
    // A finished task with no completed date counts as finished from when it was created.
    $doneOn = fn($t) => $t['f'] ?: ((int)$t['closed'] === 1 ? $t['c'] : null);
    // TRAP: the share is measured against TODAY's whole scope, never the scope as it
    // stood on that date. Measuring against "tasks that existed by then" made earned
    // value FALL whenever work was added (6 of 10 done = 60%, add 10 tasks = 30%), and
    // earned value never falls - the work done is still done. Today's figures are the
    // same either way; only the history changes, and now it can only rise.
    $scope = 0.0;
    foreach ($tasks as $t) $scope += $weight($t);
    $pct = function (string $d) use ($tasks, $weight, $doneOn, $scope) {
        $done = 0.0;
        foreach ($tasks as $t) {
            $fin = $doneOn($t);
            if ($fin && $fin <= $d) $done += $weight($t);
        }
        return $scope > 0 ? $done / $scope : 0.0;
    };
    $today = gmdate('Y-m-d');
    $points = [];
    foreach ($timeline['points'] as $p) {
        $points[] = ['d' => $p['d'], 'pv' => $p['planned'], 'ev' => $p['d'] <= $today ? round($bac * $pct($p['d']), 2) : null, 'ac' => $p['actual']];
    }
    $now = null;
    foreach ($points as $p) if ($p['d'] <= $today) $now = $p;
    if (!$now) return null;
    $ev = (float)$now['ev']; $pv = (float)$now['pv']; $ac = (float)$now['ac'];
    $cpi = $ac > 0 ? round($ev / $ac, 2) : null;
    $spi = $pv > 0 ? round($ev / $pv, 2) : null;
    $eac = $cpi ? round($bac / $cpi, 2) : null;
    return [
        'bac' => round($bac, 2), 'pv' => round($pv, 2), 'ev' => round($ev, 2), 'ac' => round($ac, 2),
        'cv' => round($ev - $ac, 2), 'sv' => round($ev - $pv, 2), 'cpi' => $cpi, 'spi' => $spi,
        'eac' => $eac, 'vac' => $eac !== null ? round($bac - $eac, 2) : null,
        'measure' => $byHours ? 'hours' : 'tasks', 'points' => $points,
    ];
}

/**
 * Everything the Budget tab shows.
 *
 * @param array $project  the projects row
 */
function projectBudgetDetail(PDO $conn, array $project, int $analystId): array
{
    $pid = (int)$project['id'];
    $currency = projectCurrencyOf($conn, $project);
    // A cost on a task: the task only counts while it is still this project's. TRAP: the join
    // checks t.project_id, so a line can never show another project's task even if a stale
    // task_id was left behind; ProjectsService::assignTask() also clears it when a task leaves.
    $taskReady = projectBudgetTaskReady($conn);
    $taskCols = $taskReady ? ", t.id AS line_task_id, t.title AS line_task_title, t.project_stage_id AS line_task_stage_id" : '';
    $taskJoin = $taskReady ? " LEFT JOIN tasks t ON t.id = l.task_id AND t.project_id = l.project_id" : '';
    $st = $conn->prepare("SELECT l.*, c.title AS contract_title, c.contract_number, c.contract_value, c.currency AS contract_currency,
                                 cc.code AS cost_centre_code, cc.name AS cost_centre_name$taskCols
                            FROM project_budget_lines l
                       LEFT JOIN contracts c ON c.id = l.contract_id
                       LEFT JOIN cost_centres cc ON cc.id = l.cost_centre_id$taskJoin
                           WHERE l.project_id = ? ORDER BY l.position, l.id");
    $st->execute([$pid]);
    $lines = []; $timelineRows = [];
    $planned = 0.0; $actual = 0.0; $forecast = 0.0; $cover = 0.0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        [$act, $src, $mismatch] = projectLineActual($r, $currency);
        $planned += (float)($r['planned_amount'] ?? 0);
        $actual += (float)($act ?? 0);
        $fc = projectLineForecast($r, $act);
        if (projectLineCoversLabour($r)) $cover += (float)($fc ?? 0); else $forecast += (float)($fc ?? 0);
        $timelineRows[] = ['planned' => $r['planned_amount'] !== null ? (float)$r['planned_amount'] : null, 'actual' => $act, 'currency_mismatch' => $mismatch,
            'planned_date' => $r['planned_date'] ?? null, 'spent_date' => $r['spent_date'] ?? null, 'saved' => substr((string)$r['updated_datetime'], 0, 10)];
        $lines[] = [
            // 3.3.0: when, and what it is expected to cost in the end.
            'planned_date' => $r['planned_date'] ?? null, 'spent_date' => $r['spent_date'] ?? null,
            'forecast_typed' => isset($r['forecast_amount']) && $r['forecast_amount'] !== null ? (float)$r['forecast_amount'] : null,
            'forecast' => $fc, 'covers_labour' => projectLineCoversLabour($r),
            'id' => (int)$r['id'], 'title' => $r['title'], 'category' => $r['category'], 'notes' => $r['notes'],
            'planned' => $r['planned_amount'] !== null ? (float)$r['planned_amount'] : null,
            'actual_typed' => $r['actual_amount'] !== null ? (float)$r['actual_amount'] : null,
            'actual' => $act, 'actual_source' => $src, 'currency_mismatch' => $mismatch,
            'contract' => $r['contract_id'] ? ['id' => (int)$r['contract_id'], 'title' => $r['contract_title'], 'number' => $r['contract_number'],
                'value' => $r['contract_value'] !== null ? (float)$r['contract_value'] : null, 'currency' => $r['contract_currency']] : null,
            'cost_centre' => $r['cost_centre_id'] ? ['id' => (int)$r['cost_centre_id'], 'code' => $r['cost_centre_code'], 'name' => $r['cost_centre_name']] : null,
            // The task it is a cost of (null = the project as a whole) and that task's stage.
            'task' => !empty($r['line_task_id']) ? ['id' => (int)$r['line_task_id'], 'title' => $r['line_task_title'],
                'stage_id' => $r['line_task_stage_id'] !== null ? (int)$r['line_task_stage_id'] : null] : null,
        ];
    }
    // #282: each line's account(s), from the chart of accounts.
    require_once __DIR__ . '/accounts.php';
    $accountsReady = projectAccountsReady($conn);
    $lineAccounts = $accountsReady ? projectLineAccounts($conn, array_column($lines, 'id')) : [];
    $splitOf = [];
    if ($accountsReady && $lines) {
        $sp = $conn->prepare("SELECT id, account_split FROM project_budget_lines WHERE project_id = ?");
        $sp->execute([$pid]);
        foreach ($sp->fetchAll(PDO::FETCH_ASSOC) as $r) $splitOf[(int)$r['id']] = $r['account_split'];
    }
    foreach ($lines as &$ln) {
        $ln['accounts'] = $lineAccounts[$ln['id']] ?? [];
        $ln['account_split'] = $splitOf[$ln['id']] ?? null;
    }
    unset($ln);
    $labour = projectLabour($conn, [$pid => $project], true)[$pid];
    if ($labour['cost'] !== null) $actual += $labour['cost'];
    $withToCome = projectSetting($conn, 'project_forecast_labour') !== '0';
    $toCome = projectLabourToCome($conn, [$pid => $project])[$pid];
    $forecast += max($cover, (float)($labour['cost'] ?? 0) + ($withToCome ? (float)($toCome['cost'] ?? 0) : 0));
    $days = $labour['days'] ?? [];
    unset($labour['days']);
    $mode = projectSetting($conn, 'project_labour_mode') ?: 'hours';
    $rates = projectLabourRates($conn);
    $today = gmdate('Y-m-d');
    return [
        'currency'      => $currency,
        'install_currency' => projectInstallCurrency($conn),
        'per_project_currency' => projectSetting($conn, 'project_currency_per_project') === '1',
        'labour_mode'   => $mode,
        'labour'        => $labour,
        // The project's own rate history (rate mode only); never anybody's personal rate.
        'project_rates' => $mode === 'rate' ? array_map(fn($x) => ['from' => $x[0], 'rate' => $x[1]], $rates['project'][$pid] ?? []) : [],
        'default_rate_now' => $mode !== 'hours' ? projectRateOn($rates, 'default', 0, $today) : null,
        'lines'         => $lines,
        'planned'       => round($planned, 2),
        'actual'        => round($actual, 2),
        'remaining'     => round($planned - $actual, 2),
        // 3.3.0: the forecast (estimate at completion) and spend over time.
        'forecast'      => round($forecast, 2),
        'labour_to_come'=> $toCome + ['counted' => $withToCome],
        'cost_basis'    => projectSetting($conn, 'project_cost_basis') === 'forecast' ? 'forecast' : 'actual',
        'timeline'      => ($tl = projectBudgetTimeline($conn, $project, $timelineRows, $days, $planned, $actual, $forecast)),
        // 3.3.0: planned value, earned value and actual cost, with today's indices.
        'earned'        => projectEarnedValue($conn, $pid, $tl, $planned),
        'categories'    => PROJECT_BUDGET_CATEGORIES,
        'task_costs'    => $taskReady,   // a line can name a task (after Database Verification)
        'cost_centres'  => projectBudgetCostCentres($conn, $project),
        // #282: the chart of accounts - null before Database Verification; [] when the
        // project's company has no active accounts (the page then shows nothing about them).
        'accounts'      => $accountsReady ? projectCostAccounts($conn, $project) : null,   // costs only: income accounts are for income lines
        'default_accounts' => $accountsReady ? projectDefaultAccounts($conn, $project) : null,
        // #282 slice 3: where the logged time counts, account by account (null before Verification).
        'labour_by_account' => $accountsReady && projectTaskAccountsReady($conn) ? projectLabourByAccount($conn, $project) : null,
        'account_resplit' => projectSetting($conn, 'project_account_resplit') === 'from_then' ? 'from_then' : 'all',
        // #282 slice 4: money the project brings in - never in planned / actual above.
        'income'          => projectIncomeReady($conn) ? projectIncome($conn, $pid) : null,
        'income_accounts' => $accountsReady && projectIncomeReady($conn) ? projectIncomeAccounts($conn, $project) : [],
        // #282 slice 5: costs and income by account - the costs add up to planned / actual / forecast above.
        'by_account'      => $byAccount = ($accountsReady && projectTaskAccountsReady($conn) && projectIncomeReady($conn) ? projectAccountBreakdown($conn, $project) : null),
        // 6.4.0: the SAME breakdown regrouped by the second catalogue (never worked out again), when it is set up (named).
        'catalogue_name'  => $catName = (function () use ($conn) { require_once __DIR__ . '/../services/catalogue_accounts.php'; return CatalogueAccountsService::name($conn); })(),
        'by_catalogue'    => $byAccount && $catName !== '' ? projectBreakdownByCatalogue($conn, $byAccount) : null,
        'contracts'     => analystCanAccessModule($conn, $analystId, 'contracts') ? projectBudgetContracts($conn, $pid) : null,
    ];
}

/**
 * Active cost centres of the project's company (NULL company = the Default one).
 *
 * @param array $project  the projects row - tenant_id picks the company
 */
function projectBudgetCostCentres(PDO $conn, array $project): array
{
    try {
        $tenant = $project['tenant_id'] !== null ? (int)$project['tenant_id'] : (int)getDefaultTenantId($conn);
        $st = $conn->prepare("SELECT id, code, name FROM cost_centres WHERE tenant_id = ? AND is_active = 1 ORDER BY code");
        $st->execute([$tenant]);
        return array_map(fn($r) => ['id' => (int)$r['id'], 'code' => $r['code'], 'name' => $r['name']], $st->fetchAll(PDO::FETCH_ASSOC));
    } catch (Throwable) { return []; }
}

/** The contracts linked to the project on Connections - what a line may name. */
function projectBudgetContracts(PDO $conn, int $projectId): array
{
    try {
        $st = $conn->prepare("SELECT c.id, c.title, c.contract_number, c.contract_value, c.currency
                                FROM project_contracts pc JOIN contracts c ON c.id = pc.contract_id
                               WHERE pc.project_id = ? ORDER BY c.title");
        $st->execute([$projectId]);
        return array_map(fn($r) => ['id' => (int)$r['id'], 'title' => $r['title'], 'number' => $r['contract_number'],
            'value' => $r['contract_value'] !== null ? (float)$r['contract_value'] : null, 'currency' => $r['currency']], $st->fetchAll(PDO::FETCH_ASSOC));
    } catch (Throwable) { return []; }
}

/**
 * A money amount from input: null for empty, else a number with at most two decimals.
 *
 * @param mixed $v  the amount as typed (untrusted); commas and spaces are ignored, null or '' gives null
 */
function projectMoney($v): ?float
{
    if ($v === null || $v === '') return null;
    $s = str_replace([',', ' '], '', trim((string)$v));
    if (!preg_match('/^-?\d{1,14}(\.\d{1,2})?$/', $s)) throw new ServiceError('validation', 'invalid_field', 'Enter an amount like 1250 or 1250.50.');
    return (float)$s;
}

/**
 * Whether a code is a currency FreeITSM recognises (includes/money.php, GH #189).
 *
 * @param string $c  the currency code to check, e.g. 'GBP' (must already be upper case)
 */
function projectValidCurrency(string $c): bool
{
    return Money::isCode($c);
}
