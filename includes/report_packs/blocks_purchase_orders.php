<?php
/**
 * Report Packs: Purchase orders blocks (7.0.0, PO stage 2, discussion #559).
 *
 * Counted the way the module counts:
 *   - a PO belongs to the period by its PO date (or the day it was registered, when it
 *     has no date), and to the pack's company (purchase_orders.tenant_id);
 *   - REJECTED POs are never spend (PurchaseOrdersService::totals()'s rule);
 *   - amounts are NEVER added across currencies - the spend chart is for one currency,
 *     chosen on the block; the summary gives one figure per currency;
 *   - how long an approval took is in WORKING days (Monday to Friday), from being sent
 *     to the final decision, as Overdue counts.
 * The blocks need the Purchase orders module ('module' on each handler).
 *
 * @wiki Purchase-Orders-Approvals-Developer-Guide
 */

require_once __DIR__ . '/../money.php';

/**
 * 7.1: the block's cost centres - every PO (cc_mode 'all', the default and what every pack did
 * before), only the ticked cost centres AND everything beneath them ('chosen'), or only the POs
 * with no cost centre ('none', so they can be found and fixed).
 *
 * TRAP: 'chosen' with nothing ticked shows NOTHING, never everything. A pack meant for one team's
 *   cost centres must not quietly become every cost centre because the list was left empty.
 *
 * @param array $o  the block's options: cc_mode, cost_centres (ids)
 * @return array{0: string, 1: array}  " AND ..." and its parameters
 */
function rpPoCostCentreClause(PDO $conn, array $o, string $col = 'po.cost_centre_id'): array
{
    $mode = $o['cc_mode'] ?? 'all';
    if ($mode === 'none') return [" AND $col IS NULL", []];
    if ($mode !== 'chosen') return ['', []];
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)($o['cost_centres'] ?? [])), fn($i) => $i > 0)));
    if (!$ids) return [' AND 1 = 0', []];
    // A cost centre includes the ones beneath it - walk the tree down (bounded).
    $all = $ids;
    $frontier = $ids;
    for ($depth = 0; $frontier && $depth < 10; $depth++) {
        $st = $conn->prepare("SELECT id FROM cost_centres WHERE parent_id IN (" . implode(',', array_fill(0, count($frontier), '?')) . ")");
        $st->execute($frontier);
        $frontier = array_values(array_diff(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)), $all));
        $all = array_merge($all, $frontier);
    }
    return [" AND $col IN (" . implode(',', array_fill(0, count($all), '?')) . ")", $all];
}

/** "po.tenant_id ..." and the period, by PO date (or registered date) - and, 7.1, the block's cost centres. */
function rpPoScope(PDO $conn, int $analystId, $tenant, array $range, array $o = []): array
{
    [$tSql, $tParams] = rpTenantClause($conn, $analystId, $tenant, 'po.tenant_id');
    [$cSql, $cParams] = rpPoCostCentreClause($conn, $o);
    return [" WHERE COALESCE(po.po_date, DATE(po.created_datetime)) BETWEEN ? AND ?$tSql$cSql", array_merge([$range['from_date'], $range['to_date']], $tParams, $cParams)];
}

/** Working days (Monday to Friday) between two UTC datetimes. */
function rpPoWorkingDays(string $fromUtc, string $toUtc): int
{
    $a = new DateTime(substr($fromUtc, 0, 10)); $b = new DateTime(substr($toUtc, 0, 10));
    if ($b <= $a) return 0;
    $n = 0;
    for ($d = clone $a; $d < $b; $d->modify('+1 day')) if ((int)$d->format('N') <= 5) $n++;
    return $n;
}

/** The approvals that ended in the period for POs in the pack's company (and, 7.1, the block's cost centres): [row + days]. */
function rpPoFinishedApprovals(PDO $conn, int $analystId, $tenant, array $range, array $o = []): array
{
    if (!function_exists('approvalsReady')) require_once __DIR__ . '/../approvals.php';
    if (!approvalsReady($conn)) return [];
    [$tSql, $tParams] = rpTenantClause($conn, $analystId, $tenant, 'po.tenant_id');
    [$cSql, $cParams] = rpPoCostCentreClause($conn, $o);
    $st = $conn->prepare("SELECT a.status, a.chain_name, a.started_datetime, a.finished_datetime, po.id, po.number, po.title
                            FROM approvals a JOIN purchase_orders po ON po.id = a.subject_id
                           WHERE a.subject_type = 'purchase_order' AND a.status IN ('approved', 'rejected')
                             AND DATE(a.finished_datetime) BETWEEN ? AND ?$tSql$cSql
                           ORDER BY a.finished_datetime DESC LIMIT 1000");
    $st->execute(array_merge([$range['from_date'], $range['to_date']], $tParams, $cParams));
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) $r['days'] = rpPoWorkingDays((string)$r['started_datetime'], (string)$r['finished_datetime']);
    return $rows;
}

/**
 * Purchase orders block: the period in figures.
 *
 * @param array $range  the pack's range (from_date, to_date)
 * @param mixed $tenant  the pack's company: 'active', 'all' or a company id
 */
function rpPoKpis(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    [$where, $params] = rpPoScope($conn, $analystId, $tenant, $range, $o);
    $st = $conn->prepare("SELECT COUNT(*) AS n, SUM(s.stage = 'approved') AS approved, SUM(s.stage = 'rejected') AS rejected
                            FROM purchase_orders po LEFT JOIN purchase_order_statuses s ON s.id = po.status_id $where");
    $st->execute($params);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: ['n' => 0, 'approved' => 0, 'rejected' => 0];
    $sp = $conn->prepare("SELECT po.currency, SUM(po.total) AS total FROM purchase_orders po LEFT JOIN purchase_order_statuses s ON s.id = po.status_id
                          $where AND (s.stage IS NULL OR s.stage <> 'rejected') AND po.total IS NOT NULL GROUP BY po.currency ORDER BY po.currency");
    $sp->execute($params);
    $spend = array_map(function ($x) { return Money::format((float)$x['total'], $x['currency']); }, $sp->fetchAll(PDO::FETCH_ASSOC));
    $done = array_filter(rpPoFinishedApprovals($conn, $analystId, $tenant, $range, $o), function ($x) { return $x['status'] === 'approved'; });
    $avg = $done ? round(array_sum(array_column($done, 'days')) / count($done), 1) : null;
    return ['kind' => 'kpi', 'tiles' => [
        ['label' => t('reporting.packs.po.kpi_registered'), 'value' => number_format((int)$r['n'])],
        ['label' => t('reporting.packs.po.kpi_approved'),   'value' => number_format((int)$r['approved'])],
        ['label' => t('reporting.packs.po.kpi_rejected'),   'value' => number_format((int)$r['rejected'])],
        ['label' => t('reporting.packs.po.kpi_spend'),      'value' => $spend ? implode(' + ', $spend) : '-', 'hint' => t('reporting.packs.po.kpi_spend_hint')],
        ['label' => t('reporting.packs.po.kpi_avg_days'),   'value' => $avg === null ? '-' : (string)$avg, 'hint' => t('reporting.packs.po.kpi_avg_hint')],
    ]];
}

/**
 * Purchase orders block: spend in ONE currency, by supplier / cost centre / category / month.
 * Rejected POs are left out; other currencies are not converted, so they are not shown.
 */
function rpPoSpend(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    [$where, $params] = rpPoScope($conn, $analystId, $tenant, $range, $o);
    $label = [
        'supplier'    => "COALESCE(NULLIF(sp.trading_name, ''), sp.legal_name, ct.name, po.party_name, '-')",
        'cost_centre' => "COALESCE(CONCAT(cc.code, ' ', cc.name), '-')",
        'category'    => "COALESCE(pc.name, '-')",
        'month'       => "DATE_FORMAT(COALESCE(po.po_date, DATE(po.created_datetime)), '%Y-%m')",
    ][$o['by']] ?? "COALESCE(NULLIF(sp.trading_name, ''), sp.legal_name, ct.name, po.party_name, '-')";
    $catJoin = '';
    try { $conn->query("SELECT category_id FROM purchase_orders LIMIT 0"); $catJoin = 'LEFT JOIN purchase_order_categories pc ON pc.id = po.category_id'; }
    catch (Throwable $e) { if ($o['by'] === 'category') $label = "'-'"; }
    $order = $o['by'] === 'month' ? 'label ASC' : 'value DESC';
    $st = $conn->prepare("SELECT $label AS label, ROUND(SUM(po.total)) AS value
                            FROM purchase_orders po
                            LEFT JOIN purchase_order_statuses s ON s.id = po.status_id
                            LEFT JOIN suppliers sp ON sp.id = po.supplier_id
                            LEFT JOIN tenants ct ON ct.id = po.customer_tenant_id
                            LEFT JOIN cost_centres cc ON cc.id = po.cost_centre_id
                            $catJoin
                            $where AND (s.stage IS NULL OR s.stage <> 'rejected') AND po.total IS NOT NULL AND po.currency = ?
                           GROUP BY label ORDER BY $order");
    $st->execute(array_merge($params, [$o['currency']]));
    $data = rpChartFromRows($st->fetchAll(PDO::FETCH_ASSOC), $o['by'] === 'month' ? 60 : $o['limit'], $o['chart'], t('reporting.packs.po.series_spend', ['currency' => $o['currency']]));
    $data['note'] = t('reporting.packs.po.spend_note', ['currency' => $o['currency']]);
    return $data;
}

/** Purchase orders block: each approval that ended in the period, and how long it took. */
function rpPoApprovalTimes(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    $rows = [];
    foreach (rpPoFinishedApprovals($conn, $analystId, $tenant, $range, $o) as $r) {
        $rows[] = [
            'po'      => trim(($r['number'] ?: 'PO #' . (int)$r['id']) . ' - ' . $r['title']),
            'chain'   => (string)$r['chain_name'],
            'sent'    => rpFmtDateTime($r['started_datetime']),
            'decided' => rpFmtDateTime($r['finished_datetime']),
            'days'    => (string)$r['days'],
            'outcome' => t('reporting.packs.po.outcome_' . $r['status']),
        ];
    }
    return ['kind' => 'table', 'rows' => $rows, 'empty' => t('reporting.packs.po.empty_approvals'), 'columns' => [
        ['key' => 'po',      'label' => t('reporting.packs.po.col_po'),      'w' => 34],
        ['key' => 'chain',   'label' => t('reporting.packs.po.col_chain'),   'w' => 18],
        ['key' => 'sent',    'label' => t('reporting.packs.po.col_sent'),    'w' => 14],
        ['key' => 'decided', 'label' => t('reporting.packs.po.col_decided'), 'w' => 14],
        ['key' => 'days',    'label' => t('reporting.packs.po.col_days'),    'w' => 8, 'align' => 'right'],
        ['key' => 'outcome', 'label' => t('reporting.packs.po.col_outcome'), 'w' => 12],
    ]];
}

/** Purchase orders block: the period's POs. */
function rpPoList(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    [$where, $params] = rpPoScope($conn, $analystId, $tenant, $range, $o);
    $st = $conn->prepare("SELECT po.id, po.number, po.title, po.po_date, po.created_datetime, po.total, po.currency, s.name AS status,
                                 COALESCE(NULLIF(sp.trading_name, ''), sp.legal_name, ct.name, po.party_name) AS party
                            FROM purchase_orders po
                            LEFT JOIN purchase_order_statuses s ON s.id = po.status_id
                            LEFT JOIN suppliers sp ON sp.id = po.supplier_id
                            LEFT JOIN tenants ct ON ct.id = po.customer_tenant_id
                            $where ORDER BY COALESCE(po.po_date, DATE(po.created_datetime)) DESC, po.id DESC LIMIT 1000");
    $st->execute($params);
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rows[] = [
            'po'     => trim(($r['number'] ?: 'PO #' . (int)$r['id']) . ' - ' . $r['title']),
            'party'  => (string)$r['party'],
            'date'   => rpFmtDate(substr((string)($r['po_date'] ?: $r['created_datetime']), 0, 10)),
            'total'  => $r['total'] !== null ? Money::format((float)$r['total'], $r['currency']) : '',
            'status' => (string)$r['status'],
        ];
    }
    return ['kind' => 'table', 'rows' => $rows, 'empty' => t('reporting.packs.po.empty_list'), 'columns' => [
        ['key' => 'po',     'label' => t('reporting.packs.po.col_po'),    'w' => 40],
        ['key' => 'party',  'label' => t('reporting.packs.po.col_party'), 'w' => 20],
        ['key' => 'date',   'label' => t('reporting.packs.po.col_date'),  'w' => 12],
        ['key' => 'total',  'label' => t('reporting.packs.po.col_total'), 'w' => 14, 'align' => 'right'],
        ['key' => 'status', 'label' => t('reporting.packs.col.status'),   'w' => 14],
    ]];
}
