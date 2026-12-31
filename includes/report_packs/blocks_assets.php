<?php
/**
 * Report Packs: Assets and Intune blocks.
 *
 * Assets are scoped to the pack's company (assets.tenant_id). Intune devices have
 * no company - Intune is connected once for the whole install - so the Intune
 * blocks report the install's devices, as the Intune dashboard does.
 *
 * Both are snapshots of now, except where a block is about dates (warranty and
 * lease expiry, which use the pack's range).
 */
require_once __DIR__ . '/../intune_device_filter.php';   // #674: intuneInScopeSource()

const RP_ASSET_DIMENSIONS = [
    'type'         => ["COALESCE(at.name, 'Not set')", 'LEFT JOIN asset_types at ON at.id = x.asset_type_id'],
    'status'       => ["COALESCE(ast.name, 'Not set')", 'LEFT JOIN asset_status_types ast ON ast.id = x.asset_status_id'],
    'os'           => ["COALESCE(NULLIF(x.operating_system, ''), 'Not recorded')", ''],
    'manufacturer' => ["COALESCE(NULLIF(x.manufacturer, ''), 'Not recorded')", ''],
    'model'        => ["COALESCE(NULLIF(x.model, ''), 'Not recorded')", ''],
    'location'     => ["COALESCE(loc.name, 'Not set')", 'LEFT JOIN asset_locations loc ON loc.id = x.location_id AND (loc.is_shared = 1 OR COALESCE(loc.tenant_id, (SELECT d.id FROM tenants d WHERE d.is_default = 1 ORDER BY d.id LIMIT 1)) = COALESCE(x.tenant_id, (SELECT d.id FROM tenants d WHERE d.is_default = 1 ORDER BY d.id LIMIT 1)))'],
];

const RP_INTUNE_DIMENSIONS = [
    'compliance'   => "COALESCE(NULLIF(compliance_state, ''), 'unknown')",
    'os'           => "COALESCE(NULLIF(operating_system, ''), 'Not recorded')",
    'os_version'   => "COALESCE(NULLIF(CONCAT(operating_system, ' ', os_version), ' '), 'Not recorded')",
    'owner'        => "COALESCE(NULLIF(managed_device_owner_type, ''), 'unknown')",
    'manufacturer' => "COALESCE(NULLIF(manufacturer, ''), 'Not recorded')",
    'encryption'   => "CASE WHEN is_encrypted = 1 THEN 'Encrypted' WHEN is_encrypted = 0 THEN 'Not encrypted' ELSE 'Unknown' END",
];

/**
 * Assets block: a chart of how many assets there are, grouped by the chosen dimension. A
 * snapshot of today, not the period.
 *
 * @param array $o  the block's cleaned options: by (dimension), limit, chart
 * @param array $range  the pack's range from rpResolveRange() (not used - a snapshot of today)
 * @param mixed $tenant  the pack's company: 'active', 'all' or a company id
 */
function rpAssetsBreakdown(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    [$label, $join] = RP_ASSET_DIMENSIONS[$o['by']];
    [$tSql, $tParams] = rpTenantClause($conn, $analystId, $tenant, 'x.tenant_id');
    $tSql .= assetNotRetiredSql($conn, 'x');   // retired assets have left the estate
    $s = $conn->prepare("SELECT $label AS label, COUNT(*) AS value FROM assets x $join
                          WHERE 1=1$tSql GROUP BY label ORDER BY value DESC");
    $s->execute($tParams);
    $data = rpChartFromRows($s->fetchAll(PDO::FETCH_ASSOC), $o['limit'], $o['chart'], t('reporting.packs.series.assets'));
    $data['snapshot'] = true;
    return $data;
}

/**
 * Assets block: KPI tiles - total assets, assets added in the period, warranties ending in
 * the period and assets already out of warranty.
 *
 * @param array $o  the block's cleaned options (none are read)
 * @param array $range  the pack's range from rpResolveRange()
 * @param mixed $tenant  the pack's company: 'active', 'all' or a company id
 */
function rpAssetsKpis(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    [$tSql, $tParams] = rpTenantClause($conn, $analystId, $tenant, 'x.tenant_id');
    $s = $conn->prepare("SELECT COUNT(*) AS total,
                                SUM(x.first_seen >= ? AND x.first_seen < ?) AS added,
                                SUM(x.warranty_expiry >= ? AND x.warranty_expiry <= ?) AS warranty,
                                SUM(x.warranty_expiry IS NOT NULL AND x.warranty_expiry < ?) AS out_of_warranty
                           FROM assets x WHERE 1=1$tSql" . assetNotRetiredSql($conn, 'x'));
    $s->execute(array_merge([$range['from_utc'], $range['to_utc'], $range['from_date'], $range['to_date'], $range['to_date']], $tParams));
    $r = $s->fetch(PDO::FETCH_ASSOC) ?: [];
    return ['kind' => 'kpi', 'tiles' => [
        ['label' => t('reporting.packs.kpi.assets'),          'value' => number_format((int)($r['total'] ?? 0))],
        ['label' => t('reporting.packs.kpi.assets_added'),    'value' => number_format((int)($r['added'] ?? 0)), 'hint' => t('reporting.packs.kpi.in_period')],
        ['label' => t('reporting.packs.kpi.warranty_ending'), 'value' => number_format((int)($r['warranty'] ?? 0)), 'hint' => t('reporting.packs.kpi.in_period')],
        ['label' => t('reporting.packs.kpi.out_of_warranty'), 'value' => number_format((int)($r['out_of_warranty'] ?? 0)), 'hint' => t('reporting.packs.kpi.at_end')],
    ]];
}

/**
 * Assets whose warranty and/or lease ends inside the range.
 *
 * @param array $o  the block's cleaned options: what ('warranty', 'lease', or anything else for both)
 * @param array $range  the pack's range from rpResolveRange() - from_date and to_date are used
 * @param mixed $tenant  the pack's company: 'active', 'all' or a company id
 */
function rpAssetsExpiring(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    [$tSql, $tParams] = rpTenantClause($conn, $analystId, $tenant, 'x.tenant_id');
    $conds = []; $params = [];
    if ($o['what'] !== 'lease')    { $conds[] = '(x.warranty_expiry >= ? AND x.warranty_expiry <= ?)'; array_push($params, $range['from_date'], $range['to_date']); }
    if ($o['what'] !== 'warranty') { $conds[] = '(x.lease_expiry >= ? AND x.lease_expiry <= ?)';       array_push($params, $range['from_date'], $range['to_date']); }
    $s = $conn->prepare("SELECT x.hostname, x.asset_tag, x.manufacturer, x.model, x.warranty_expiry, x.lease_expiry, x.logged_in_user
                           FROM assets x
                          WHERE (" . implode(' OR ', $conds) . ")$tSql" . assetNotRetiredSql($conn, 'x') . "
                          ORDER BY LEAST(COALESCE(x.warranty_expiry, '9999-12-31'), COALESCE(x.lease_expiry, '9999-12-31'))
                          LIMIT 2000");
    $s->execute(array_merge($params, $tParams));
    $rows = [];
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rows[] = [
            'asset'    => trim($r['hostname'] . ($r['asset_tag'] ? ' (' . $r['asset_tag'] . ')' : '')),
            'model'    => trim($r['manufacturer'] . ' ' . $r['model']),
            'user'     => (string)$r['logged_in_user'],
            'warranty' => $r['warranty_expiry'] ? rpFmtDate(substr((string)$r['warranty_expiry'], 0, 10)) : '',
            'lease'    => $r['lease_expiry'] ? rpFmtDate(substr((string)$r['lease_expiry'], 0, 10)) : '',
        ];
    }
    $cols = [
        ['key' => 'asset', 'label' => t('reporting.packs.col.asset'), 'w' => 28],
        ['key' => 'model', 'label' => t('reporting.packs.col.model'), 'w' => 28],
        ['key' => 'user',  'label' => t('reporting.packs.col.user'),  'w' => 20],
    ];
    if ($o['what'] !== 'lease')    $cols[] = ['key' => 'warranty', 'label' => t('reporting.packs.col.warranty_ends'), 'w' => 14];
    if ($o['what'] !== 'warranty') $cols[] = ['key' => 'lease',    'label' => t('reporting.packs.col.lease_ends'),    'w' => 14];
    return ['kind' => 'table', 'rows' => $rows, 'columns' => $cols, 'empty' => t('reporting.packs.empty.expiring')];
}

/**
 * Intune block: a chart of Intune devices grouped by the chosen dimension. A snapshot of today.
 *
 * @param array $o  the block's cleaned options: by (dimension), limit, chart
 * @param array $range  the pack's range (not used - a snapshot of today)
 * @param mixed $tenant  the pack's company (not used - Intune devices are not split by company)
 */
function rpIntuneBreakdown(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    $label = RP_INTUNE_DIMENSIONS[$o['by']];
    $s = $conn->query("SELECT $label AS label, COUNT(*) AS value FROM " . intuneInScopeSource($conn) . " GROUP BY label ORDER BY value DESC");   // #674: in scope only
    $data = rpChartFromRows($s->fetchAll(PDO::FETCH_ASSOC), $o['limit'], $o['chart'], t('reporting.packs.series.devices'));
    $data['snapshot'] = true;
    return $data;
}

/**
 * Intune block: KPI tiles - device count, percentage compliant and encrypted, and devices
 * not synced for 30 days.
 *
 * @param array $o  the block's cleaned options (none are read)
 * @param array $range  the pack's range (not used - a snapshot of today)
 * @param mixed $tenant  the pack's company (not used - Intune devices are not split by company)
 */
function rpIntuneKpis(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    $r = $conn->query("SELECT COUNT(*) AS total,
                              SUM(compliance_state = 'compliant') AS compliant,
                              SUM(is_encrypted = 1) AS encrypted,
                              -- Never synced counts as stale, as on the Intune dashboard.
                              SUM(last_sync_datetime IS NULL OR last_sync_datetime < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 DAY)) AS stale
                         FROM " . intuneInScopeSource($conn))->fetch(PDO::FETCH_ASSOC) ?: [];   // #674: in scope only
    $total = (int)($r['total'] ?? 0);
    $pct = fn($n) => $total > 0 ? round(100 * (int)$n / $total) . '%' : '-';
    return ['kind' => 'kpi', 'snapshot' => true, 'tiles' => [
        ['label' => t('reporting.packs.kpi.devices'),   'value' => number_format($total)],
        ['label' => t('reporting.packs.kpi.compliant'), 'value' => $pct($r['compliant'] ?? 0)],
        ['label' => t('reporting.packs.kpi.encrypted'), 'value' => $pct($r['encrypted'] ?? 0)],
        ['label' => t('reporting.packs.kpi.stale'),     'value' => number_format((int)($r['stale'] ?? 0)), 'hint' => t('reporting.packs.kpi.stale_hint')],
    ]];
}
/**
 * Assets that left the estate in the period - moved into a retired status
 * (includes/asset_retirement.php) between the pack's dates. The list a transfer
 * of equipment to another organisation is made from: what went, its serial, when
 * and why.
 *
 * @param array $o  the block's cleaned options: limit (rows)
 * @param array $range  the pack's range from rpResolveRange() - from_utc and to_utc
 * @param mixed $tenant  the pack's company: 'active', 'all' or a company id
 */
function rpAssetsRetired(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    $cols = [
        ['key' => 'asset',   'label' => t('reporting.packs.col.asset'),   'w' => 22],
        ['key' => 'type',    'label' => t('reporting.packs.col.type'),    'w' => 12],
        ['key' => 'model',   'label' => t('reporting.packs.col.model'),   'w' => 20],
        ['key' => 'serial',  'label' => t('reporting.packs.col.serial'),  'w' => 14],
        ['key' => 'retired', 'label' => t('reporting.packs.col.retired'), 'w' => 14],
        ['key' => 'reason',  'label' => t('reporting.packs.col.reason'),  'w' => 18],
    ];
    if (!assetRetirementReady($conn)) return ['kind' => 'table', 'rows' => [], 'columns' => $cols, 'empty' => t('reporting.packs.empty.retired')];
    [$tSql, $tParams] = rpTenantClause($conn, $analystId, $tenant, 'x.tenant_id');
    $s = $conn->prepare("SELECT x.hostname, x.asset_tag, x.manufacturer, x.model, x.service_tag, x.retired_datetime, x.retired_reason,
                                aty.name AS type_name
                           FROM assets x
                      LEFT JOIN asset_types aty ON aty.id = x.asset_type_id
                          WHERE x.retired_datetime >= ? AND x.retired_datetime < ?$tSql
                          ORDER BY x.retired_datetime ASC, x.id ASC
                          LIMIT " . ((int)$o['limit'] + 1));
    $s->execute(array_merge([$range['from_utc'], $range['to_utc']], $tParams));
    $rows = $s->fetchAll(PDO::FETCH_ASSOC);
    $more = count($rows) > $o['limit'];
    if ($more) array_pop($rows);
    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'asset'   => trim($r['hostname'] . ($r['asset_tag'] ? ' (' . $r['asset_tag'] . ')' : '')),
            'type'    => (string)$r['type_name'],
            'model'   => trim($r['manufacturer'] . ' ' . $r['model']),
            'serial'  => (string)$r['service_tag'],
            'retired' => rpFmtDateTime($r['retired_datetime']),
            'reason'  => (string)$r['retired_reason'],
        ];
    }
    return ['kind' => 'table', 'rows' => $out, 'columns' => $cols,
            'note'  => $more ? t('reporting.packs.truncated', ['n' => $o['limit']]) : null,
            'empty' => t('reporting.packs.empty.retired')];
}

/**
 * Discussion #314 (JJKJEK: "show me all computers older than 5 yrs. Most only had a 3 yr
 * warranty"): assets grouped by how long ago they were bought - a snapshot of today. Assets
 * with no purchase date are their own bar, never left out (incomplete records shown, so the
 * gap gets fixed).
 *
 * @param array $o  the block's cleaned options: chart
 * @param array $range  the pack's range (not used - a snapshot of today)
 * @param mixed $tenant  the pack's company: 'active', 'all' or a company id
 */
function rpAssetsByAge(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    [$tSql, $tParams] = rpTenantClause($conn, $analystId, $tenant, 'x.tenant_id');
    $tSql .= assetNotRetiredSql($conn, 'x');
    $s = $conn->prepare("SELECT CASE
                                  WHEN x.purchase_date IS NULL THEN 'unknown'
                                  WHEN x.purchase_date > UTC_DATE() - INTERVAL 1 YEAR THEN 'under1'
                                  WHEN x.purchase_date > UTC_DATE() - INTERVAL 3 YEAR THEN '1to3'
                                  WHEN x.purchase_date > UTC_DATE() - INTERVAL 5 YEAR THEN '3to5'
                                  WHEN x.purchase_date > UTC_DATE() - INTERVAL 7 YEAR THEN '5to7'
                                  ELSE 'over7' END AS bucket, COUNT(*) AS value
                           FROM assets x WHERE 1=1$tSql GROUP BY bucket");
    $s->execute($tParams);
    $got = $s->fetchAll(PDO::FETCH_KEY_PAIR);
    $rows = [];
    // Youngest first, then the ones with no date - every bucket shown, so an empty one reads as 0.
    foreach (['under1', '1to3', '3to5', '5to7', 'over7', 'unknown'] as $b) {
        $rows[] = ['label' => t('reporting.packs.age.' . $b), 'value' => (int)($got[$b] ?? 0)];
    }
    $data = rpChartFromRows($rows, 6, $o['chart'], t('reporting.packs.series.assets'));
    $data['snapshot'] = true;
    return $data;
}

/**
 * Discussion #314: assets bought more than N years ago, oldest first - with when they were
 * bought, how old they are and when their warranty ended. Retired assets are left out (they
 * have left the estate); assets with no purchase date cannot be judged and are counted in
 * a note instead, so the gap is visible.
 *
 * @param array $o  the block's cleaned options: years, limit (rows)
 * @param array $range  the pack's range (not used - a snapshot of today)
 * @param mixed $tenant  the pack's company: 'active', 'all' or a company id
 */
function rpAssetsOlder(PDO $conn, int $analystId, array $o, array $range, $tenant): array
{
    [$tSql, $tParams] = rpTenantClause($conn, $analystId, $tenant, 'x.tenant_id');
    $tSql .= assetNotRetiredSql($conn, 'x');
    $years = (int)$o['years'];
    $s = $conn->prepare("SELECT x.hostname, x.asset_tag, x.manufacturer, x.model, x.logged_in_user, x.purchase_date, x.warranty_expiry,
                                aty.name AS type_name, TIMESTAMPDIFF(MONTH, x.purchase_date, UTC_DATE()) AS months
                           FROM assets x
                      LEFT JOIN asset_types aty ON aty.id = x.asset_type_id
                          WHERE x.purchase_date IS NOT NULL AND x.purchase_date <= UTC_DATE() - INTERVAL $years YEAR$tSql
                          ORDER BY x.purchase_date ASC, x.id ASC
                          LIMIT " . ((int)$o['limit'] + 1));
    $s->execute($tParams);
    $rows = $s->fetchAll(PDO::FETCH_ASSOC);
    $more = count($rows) > $o['limit'];
    if ($more) array_pop($rows);
    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'asset'     => trim($r['hostname'] . ($r['asset_tag'] ? ' (' . $r['asset_tag'] . ')' : '')),
            'type'      => (string)$r['type_name'],
            'model'     => trim($r['manufacturer'] . ' ' . $r['model']),
            'user'      => (string)$r['logged_in_user'],
            'purchased' => rpFmtDate(substr((string)$r['purchase_date'], 0, 10)),
            'age'       => number_format(((int)$r['months']) / 12, 1),
            'warranty'  => $r['warranty_expiry'] ? rpFmtDate(substr((string)$r['warranty_expiry'], 0, 10)) : '',
        ];
    }
    $u = $conn->prepare("SELECT COUNT(*) FROM assets x WHERE x.purchase_date IS NULL$tSql");
    $u->execute($tParams);
    $undated = (int)$u->fetchColumn();
    $notes = [];
    if ($more) $notes[] = t('reporting.packs.truncated', ['n' => $o['limit']]);
    if ($undated > 0) $notes[] = t('reporting.packs.age.undated_note', ['n' => $undated]);
    return ['kind' => 'table', 'rows' => $out,
            'columns' => [
                ['key' => 'asset',     'label' => t('reporting.packs.col.asset'),         'w' => 22],
                ['key' => 'type',      'label' => t('reporting.packs.col.type'),          'w' => 12],
                ['key' => 'model',     'label' => t('reporting.packs.col.model'),         'w' => 20],
                ['key' => 'user',      'label' => t('reporting.packs.col.user'),          'w' => 16],
                ['key' => 'purchased', 'label' => t('reporting.packs.col.purchased'),     'w' => 11],
                ['key' => 'age',       'label' => t('reporting.packs.col.age_years'),     'w' => 8],
                ['key' => 'warranty',  'label' => t('reporting.packs.col.warranty_ends'), 'w' => 11],
            ],
            'note'  => $notes ? implode(' ', $notes) : null,
            'empty' => t('reporting.packs.empty.older', ['n' => $years])];
}
