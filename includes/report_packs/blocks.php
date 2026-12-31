<?php
/**
 * Report Packs: the block registry - everything that can be dragged into a pack.
 *
 * TWO LEVELS, ON PURPOSE
 * ----------------------
 *   handlers  what a block IS: its module, its options, and the PHP function that
 *             fetches its data. A pack stores the handler key and the options.
 *   toolbox   what the designer OFFERS: a searchable, previewable item that drops
 *             in a handler with options already chosen. "Tickets by status" and
 *             "Tickets by priority" are two toolbox items over one handler, so
 *             either can be turned into the other later from the Properties pane,
 *             the way a Word chart changes type without being re-inserted.
 *
 * Adding a block is one handler entry plus one or more toolbox entries, plus its
 * function in the area's file. Nothing in the designer or the PDF engine changes:
 * they draw by the data's `kind` (chart / kpi / table / uptime), not by block.
 *
 * MODULE ACCESS
 * -------------
 * Each handler names the module whose data it shows. The toolbox only offers what
 * the viewer may use, and api/reporting/packs/block_data.php refuses the rest - so
 * a pack shared with someone who lacks Contracts shows them a placeholder, never
 * the figures. 'reporting' is everyone who can open Report Packs at all.
 *
 * Every data function receives ($conn, $analystId, $opts, $range, $tenant) and
 * returns an array with a `kind`. $opts has already been validated against the
 * handler's option schema, so a function never sees a value it did not declare.
 */

require_once __DIR__ . '/criteria.php';
require_once __DIR__ . '/../rbac.php';      // Cap, for blocks that need a capability (rpBlockAllowed())
require_once __DIR__ . '/../money.php';   // GH #189: licence costs in the reader's format
require_once __DIR__ . '/blocks_tickets.php';
require_once __DIR__ . '/blocks_status.php';
require_once __DIR__ . '/blocks_software.php';
require_once __DIR__ . '/blocks_purchase_orders.php';   // 7.0.0 PO stage 2
require_once __DIR__ . '/blocks_logistics.php';   // #554, 22 Dec 2026
require_once __DIR__ . '/blocks_major_incidents.php';
require_once __DIR__ . '/blocks_news.php';   // News (wiki News-Design)
require_once __DIR__ . '/blocks_assets.php';
require_once __DIR__ . '/blocks_projects.php';
require_once __DIR__ . '/blocks_changes.php';   // Change Management
require_once __DIR__ . '/blocks_problems.php';  // Problem Management (GH #514)
require_once __DIR__ . '/blocks_knowledge.php'; // Knowledge (GH #470)
require_once __DIR__ . '/blocks_starters.php';  // Starters & leavers (GH #324)
require_once __DIR__ . '/blocks_checks.php';    // Morning Checks (5.11.0)
require_once __DIR__ . '/blocks_asset_tickets.php';   // assets and their tickets (GH #310)
require_once __DIR__ . '/blocks_lms.php';     // LMS policies (Policies-Design stage 2)
require_once __DIR__ . '/blocks_access.php';  // Access (Access-Module-Design stage 3)
require_once __DIR__ . '/../asset_retirement.php';   // retired assets leave the estate figures

const RP_CHART_TYPES = ['bar', 'hbar', 'line', 'doughnut', 'pie'];

/**
 * Option helpers, so the handler table below stays readable.
 *
 * @param string $label  the option's label in the Properties pane
 * @param array $values  the choices, value => label
 * @param string $default  the value chosen unless the author picks another
 */
function rpOptSelect(string $label, array $values, string $default): array
{
    return ['type' => 'select', 'label' => $label, 'values' => $values, 'default' => $default];
}
/**
 * A whole-number block option, between $min and $max.
 *
 * @param string $label  the option's label in the Properties pane
 * @param int $min  the smallest value allowed
 * @param int $max  the largest value allowed
 * @param int $default  the value used unless the author picks another
 */
function rpOptInt(string $label, int $min, int $max, int $default): array
{
    return ['type' => 'int', 'label' => $label, 'min' => $min, 'max' => $max, 'default' => $default];
}
/**
 * A yes/no block option.
 *
 * @param string $label  the option's label in the Properties pane
 * @param bool $default  whether it is ticked unless the author changes it
 */
function rpOptBool(string $label, bool $default): array
{
    return ['type' => 'bool', 'label' => $label, 'default' => $default];
}
/**
 * A multi-select block option whose choices come from the named source.
 *
 * @param string $label  the option's label in the Properties pane
 * @param string $source  where the choices come from, for rpOptionSource(): 'projects' or 'status_services'
 */
function rpOptMulti(string $label, string $source): array
{
    return ['type' => 'multi', 'label' => $label, 'source' => $source, 'default' => []];
}
/**
 * 7.1: the two cost centre options every Purchase orders block has - which POs (every one, the
 * ticked cost centres and those beneath them, or only those with no cost centre) and the ticks.
 * rpPoCostCentreClause() (blocks_purchase_orders.php) applies them.
 */
function rpPoCostCentreOpts(): array
{
    return [
        'cc_mode'      => rpOptSelect(t('reporting.packs.po.opt_cc_mode'), ['all' => t('reporting.packs.po.cc_all'), 'chosen' => t('reporting.packs.po.cc_chosen'), 'none' => t('reporting.packs.po.cc_none')], 'all'),
        'cost_centres' => rpOptMulti(t('reporting.packs.po.opt_cost_centres'), 'cost_centres'),
    ];
}
/**
 * The chart-type option for a block, offering every chart type with $default selected.
 *
 * @param string $default  the chart type chosen by default, one of RP_CHART_TYPES
 */
function rpChartOpt(string $default): array
{
    $v = [];
    foreach (RP_CHART_TYPES as $c) $v[$c] = t('reporting.packs.chart.' . $c);
    return rpOptSelect(t('reporting.packs.opt.chart'), $v, $default);
}

/**
 * Handlers, keyed. `module` gates the data; `kinds` lists what it can return (for
 * the designer's preview); `fn` fetches it; `opts` is the option schema.
 */
function rpHandlers(): array
{
    static $h = null;
    if ($h !== null) return $h;

    $changeBy = [];
    foreach (RP_CHANGE_DIMENSIONS as $k => $_) $changeBy[$k] = t('reporting.packs.dim.change_' . $k);
    $problemBy = [];
    foreach (RP_PROBLEM_DIMENSIONS as $k => $_) $problemBy[$k] = t('reporting.packs.problems.by_' . $k);
    $problemBasis = ['opened' => t('reporting.packs.problems.basis_opened'), 'closed' => t('reporting.packs.problems.basis_closed')];
    $changeBasis = [
        'created'   => t('reporting.packs.change_basis.created'),
        'scheduled' => t('reporting.packs.change_basis.scheduled'),
    ];
    $ticketBy = [];
    foreach (RP_TICKET_DIMENSIONS as $k => $_) $ticketBy[$k] = t('reporting.packs.dim.' . $k);
    $basis = [
        'created' => t('reporting.packs.basis.created'),
        'closed'  => t('reporting.packs.basis.closed'),
        'open'    => t('reporting.packs.basis.open'),
    ];
    $grouping = [
        'auto'  => t('reporting.packs.group.auto'),
        'day'   => t('reporting.packs.group.day'),
        'week'  => t('reporting.packs.group.week'),
        'month' => t('reporting.packs.group.month'),
    ];
    $assetBy = [];
    foreach (RP_ASSET_DIMENSIONS as $k => $_) $assetBy[$k] = t('reporting.packs.dim.' . $k);
    $intuneBy = [];
    foreach (RP_INTUNE_DIMENSIONS as $k => $_) $intuneBy[$k] = t('reporting.packs.dim.' . $k);

    return $h = [
        // ── Tickets ─────────────────────────────────────────────────────
        'tickets.breakdown' => [
            'module' => 'tickets', 'kind' => 'chart', 'fn' => 'rpTicketsBreakdown',
            'opts' => [
                'by'    => rpOptSelect(t('reporting.packs.opt.by'), $ticketBy, 'status'),
                'basis' => rpOptSelect(t('reporting.packs.opt.basis'), $basis, 'created'),
                'chart' => rpChartOpt('doughnut'),
                'limit' => rpOptInt(t('reporting.packs.opt.limit'), 3, 50, 12),
            ],
        ],
        'tickets.trend' => [
            'module' => 'tickets', 'kind' => 'chart', 'fn' => 'rpTicketsTrend',
            'opts' => [
                'series'   => rpOptSelect(t('reporting.packs.opt.series'), [
                    'both'    => t('reporting.packs.series.both'),
                    'created' => t('reporting.packs.series.created'),
                    'closed'  => t('reporting.packs.series.closed'),
                ], 'both'),
                'grouping' => rpOptSelect(t('reporting.packs.opt.grouping'), $grouping, 'auto'),
                'chart'    => rpOptSelect(t('reporting.packs.opt.chart'), [
                    'line' => t('reporting.packs.chart.line'), 'bar' => t('reporting.packs.chart.bar'),
                ], 'line'),
            ],
        ],
        'tickets.kpis' => [
            'module' => 'tickets', 'kind' => 'kpi', 'fn' => 'rpTicketsKpis', 'opts' => [],
        ],
        // Enterprise readiness roadmap item 6: SLA compliance, by priority, team or month.
        'tickets.sla' => [
            'module' => 'tickets', 'kind' => 'table', 'fn' => 'rpTicketsSla',
            'opts' => [
                'by' => rpOptSelect(t('reporting.packs.opt.by'), [
                    'priority' => t('reporting.packs.sla.by_priority'),
                    'team'     => t('reporting.packs.sla.by_team'),
                    'month'    => t('reporting.packs.sla.by_month'),
                ], 'priority'),
            ],
        ],
        'tickets.list' => [
            'module' => 'tickets', 'kind' => 'table', 'fn' => 'rpTicketsList',
            'opts' => [
                'basis'  => rpOptSelect(t('reporting.packs.opt.basis'), $basis, 'created'),
                'limit'  => rpOptInt(t('reporting.packs.opt.rows'), 10, 2000, 200),
                'status' => rpOptBool(t('reporting.packs.opt.col_status'), true),
                'priority' => rpOptBool(t('reporting.packs.opt.col_priority'), true),
                'analyst'  => rpOptBool(t('reporting.packs.opt.col_analyst'), true),
                'category' => rpOptBool(t('reporting.packs.opt.col_category'), false),
                'closed'   => rpOptBool(t('reporting.packs.opt.col_closed'), true),
                'service'  => rpOptBool(t('reporting.packs.opt.col_service'), false),   // GH #653: off, so existing packs are unchanged
            ],
        ],

        // ── Service Status ──────────────────────────────────────────────
        'status.uptime' => [
            'module' => 'service-status', 'kind' => 'uptime', 'fn' => 'rpStatusUptime',
            'opts' => [
                'services'  => rpOptMulti(t('reporting.packs.opt.services'), 'status_services'),
                'strip'     => rpOptBool(t('reporting.packs.opt.strip'), true),
                'incidents' => rpOptBool(t('reporting.packs.opt.incidents'), true),
            ],
        ],
        'status.uptime_table' => [
            'module' => 'service-status', 'kind' => 'table', 'fn' => 'rpStatusUptimeTable',
            'opts' => [
                'services' => rpOptMulti(t('reporting.packs.opt.services'), 'status_services'),
            ],
        ],
        'status.incident_log' => [
            'module' => 'service-status', 'kind' => 'table', 'fn' => 'rpStatusIncidentLog',
            'opts' => [
                'internal' => rpOptBool(t('reporting.packs.opt.internal'), false),
                'comments' => rpOptBool(t('reporting.packs.opt.comments'), true),
            ],
        ],
        'status.incident_summary' => [
            'module' => 'service-status', 'kind' => 'table', 'fn' => 'rpStatusIncidentSummary', 'opts' => [],
        ],
        'status.kpis' => [
            'module' => 'service-status', 'kind' => 'kpi', 'fn' => 'rpStatusKpis', 'opts' => [],
        ],

        // ── Software ────────────────────────────────────────────────────
        'software.by_publisher' => [
            'module' => 'software', 'kind' => 'chart', 'fn' => 'rpSoftwareByPublisher',
            'opts' => [
                'chart'  => rpChartOpt('doughnut'),
                'limit'  => rpOptInt(t('reporting.packs.opt.limit'), 3, 50, 15),
                'system' => rpOptBool(t('reporting.packs.opt.system_components'), false),
            ],
        ],
        'software.top_apps' => [
            'module' => 'software', 'kind' => 'chart', 'fn' => 'rpSoftwareTopApps',
            'opts' => [
                'chart'  => rpChartOpt('bar'),
                'limit'  => rpOptInt(t('reporting.packs.opt.limit'), 3, 50, 20),
                'system' => rpOptBool(t('reporting.packs.opt.system_components'), false),
            ],
        ],
        'software.kpis' => [
            'module' => 'software', 'kind' => 'kpi', 'fn' => 'rpSoftwareKpis', 'opts' => [],
        ],
        'software.licences' => [
            'module' => 'software', 'kind' => 'table', 'fn' => 'rpSoftwareLicences',
            'opts' => [
                'renewing' => rpOptBool(t('reporting.packs.opt.renewing_only'), false),
            ],
        ],

        // ── Purchase orders (7.0.0) ─────────────────────────────────────
        'po.kpis' => [
            'module' => 'purchase-orders', 'kind' => 'kpi', 'fn' => 'rpPoKpis', 'opts' => rpPoCostCentreOpts(),
        ],
        'po.spend' => [
            'module' => 'purchase-orders', 'kind' => 'chart', 'fn' => 'rpPoSpend',
            'opts' => [
                'by'       => rpOptSelect(t('reporting.packs.opt.by'), ['supplier' => t('reporting.packs.po.by_supplier'), 'cost_centre' => t('reporting.packs.po.by_cost_centre'),
                                                                        'category' => t('reporting.packs.po.by_category'), 'month' => t('reporting.packs.po.by_month')], 'supplier'),
                // One currency per chart: amounts are never added across currencies.
                'currency' => rpOptSelect(t('reporting.packs.po.opt_currency'), array_combine(Money::favourites(), Money::favourites()), Money::defaultCurrency()),
                'chart'    => rpChartOpt('hbar'),
                'limit'    => rpOptInt(t('reporting.packs.opt.limit'), 3, 50, 12),
            ] + rpPoCostCentreOpts(),
        ],
        'po.approval_times' => [
            'module' => 'purchase-orders', 'kind' => 'table', 'fn' => 'rpPoApprovalTimes', 'opts' => rpPoCostCentreOpts(),
        ],
        'po.list' => [
            'module' => 'purchase-orders', 'kind' => 'table', 'fn' => 'rpPoList', 'opts' => rpPoCostCentreOpts(),
        ],

        // ── Logistics (#554) ────────────────────────────────────────────
        'lgx.kpis' => [
            'module' => 'logistics', 'kind' => 'kpi', 'fn' => 'rpLgxKpis', 'opts' => [],
        ],
        'lgx.couriers' => [
            'module' => 'logistics', 'kind' => 'table', 'fn' => 'rpLgxCouriers', 'opts' => [],
        ],
        'lgx.breakdown' => [
            'module' => 'logistics', 'kind' => 'chart', 'fn' => 'rpLgxBreakdown',
            'opts' => [
                'by'    => rpOptSelect(t('reporting.packs.opt.by'), ['purpose' => t('reporting.packs.lgx.by_purpose'), 'direction' => t('reporting.packs.lgx.by_direction')], 'purpose'),
                'chart' => rpChartOpt('hbar'),
                'limit' => rpOptInt(t('reporting.packs.opt.limit'), 3, 50, 12),
            ],
        ],
        'lgx.trend' => [
            'module' => 'logistics', 'kind' => 'chart', 'fn' => 'rpLgxTrend',
            'opts' => [
                'grouping' => rpOptSelect(t('reporting.packs.opt.grouping'), $grouping, 'auto'),
                'chart'    => rpOptSelect(t('reporting.packs.opt.chart'), ['bar' => t('reporting.packs.chart.bar'), 'line' => t('reporting.packs.chart.line')], 'bar'),
            ],
        ],
        'lgx.delivery_times' => [
            'module' => 'logistics', 'kind' => 'table', 'fn' => 'rpLgxDeliveryTimes', 'opts' => [],
        ],
        'lgx.list' => [
            'module' => 'logistics', 'kind' => 'table', 'fn' => 'rpLgxList',
            'opts' => [
                'which' => rpOptSelect(t('reporting.packs.lgx.opt_which'), [
                    'created'   => t('reporting.packs.lgx.which_created'),
                    'open'      => t('reporting.packs.lgx.which_open'),
                    'exception' => t('reporting.packs.lgx.which_exception'),
                    'overdue'   => t('reporting.packs.lgx.which_overdue'),
                ], 'created'),
                'limit' => rpOptInt(t('reporting.packs.opt.rows'), 10, 1000, 500),
            ],
        ],

        // ── Major incidents ─────────────────────────────────────────────
        'mi.kpis' => [
            'module' => 'major-incidents', 'kind' => 'kpi', 'fn' => 'rpMiKpis', 'opts' => [],
        ],
        'mi.trend' => [
            'module' => 'major-incidents', 'kind' => 'chart', 'fn' => 'rpMiTrend',
            'opts' => [
                'grouping' => rpOptSelect(t('reporting.packs.opt.grouping'), $grouping, 'auto'),
                'chart'    => rpOptSelect(t('reporting.packs.opt.chart'), ['bar' => t('reporting.packs.chart.bar'), 'line' => t('reporting.packs.chart.line')], 'bar'),
            ],
        ],
        'mi.reviews' => [   // stage 6
            'module' => 'major-incidents', 'kind' => 'kpi', 'fn' => 'rpMiReviews', 'opts' => [],
        ],
        'mi.list' => [
            'module' => 'major-incidents', 'kind' => 'table', 'fn' => 'rpMiList',
            'opts' => ['limit' => rpOptInt(t('reporting.packs.opt.rows'), 10, 1000, 200)],
        ],

        // ── News (wiki News-Design) ─────────────────────────────────────
        'news.kpis' => [
            'module' => 'news', 'kind' => 'kpi', 'fn' => 'rpNewsKpis', 'opts' => [],
        ],
        'news.trend' => [
            'module' => 'news', 'kind' => 'chart', 'fn' => 'rpNewsTrend',
            'opts' => [
                'grouping' => rpOptSelect(t('reporting.packs.opt.grouping'), $grouping, 'auto'),
                'chart'    => rpOptSelect(t('reporting.packs.opt.chart'), ['bar' => t('reporting.packs.chart.bar'), 'line' => t('reporting.packs.chart.line')], 'bar'),
            ],
        ],
        'news.stories' => [
            'module' => 'news', 'kind' => 'table', 'fn' => 'rpNewsStories',
            'opts' => ['limit' => rpOptInt(t('reporting.packs.opt.rows'), 10, 1000, 200)],
        ],
        'news.confirmations' => [
            'module' => 'news', 'kind' => 'table', 'fn' => 'rpNewsConfirmations', 'opts' => [],
        ],

        // ── Assets and Intune ───────────────────────────────────────────
        'assets.breakdown' => [
            'module' => 'assets', 'kind' => 'chart', 'fn' => 'rpAssetsBreakdown',
            'opts' => [
                'by'    => rpOptSelect(t('reporting.packs.opt.by'), $assetBy, 'type'),
                'chart' => rpChartOpt('bar'),
                'limit' => rpOptInt(t('reporting.packs.opt.limit'), 3, 50, 12),
            ],
        ],
        'assets.kpis' => [
            'module' => 'assets', 'kind' => 'kpi', 'fn' => 'rpAssetsKpis', 'opts' => [],
        ],
        'assets.expiring' => [
            'module' => 'assets', 'kind' => 'table', 'fn' => 'rpAssetsExpiring',
            'opts' => [
                'what' => rpOptSelect(t('reporting.packs.opt.expiry'), [
                    'warranty' => t('reporting.packs.expiry.warranty'),
                    'lease'    => t('reporting.packs.expiry.lease'),
                    'both'     => t('reporting.packs.expiry.both'),
                ], 'both'),
            ],
        ],
        'assets.retired' => [
            'module' => 'assets', 'kind' => 'table', 'fn' => 'rpAssetsRetired',
            'opts' => ['limit' => rpOptInt(t('reporting.packs.opt.rows'), 10, 2000, 500)],
        ],
        // Discussion #314: how old the estate is, by purchase date.
        'assets.age' => [
            'module' => 'assets', 'kind' => 'chart', 'fn' => 'rpAssetsByAge',
            'opts' => ['chart' => rpChartOpt('bar')],
        ],
        'assets.older' => [
            'module' => 'assets', 'kind' => 'table', 'fn' => 'rpAssetsOlder',
            'opts' => [
                'years' => rpOptInt(t('reporting.packs.opt.older_years'), 1, 20, 5),
                'limit' => rpOptInt(t('reporting.packs.opt.rows'), 10, 2000, 500),
            ],
        ],
        // GH #310: which assets cause the most tickets. Need Tickets too (checked in the functions).
        'assets.tickets_kpis' => [
            'module' => 'assets', 'kind' => 'kpi', 'fn' => 'rpAssetTicketsKpis',
            'opts' => ['basis' => rpOptSelect(t('reporting.packs.opt.basis'), $basis, 'created')],
        ],
        'assets.tickets_list' => [
            'module' => 'assets', 'kind' => 'table', 'fn' => 'rpAssetTicketsList',
            'opts' => [
                'basis'    => rpOptSelect(t('reporting.packs.opt.basis'), $basis, 'created'),
                'sort'     => rpOptSelect(t('reporting.packs.asset_tickets.opt_sort'), [
                    'count' => t('reporting.packs.asset_tickets.sort_count'),
                    'name'  => t('reporting.packs.asset_tickets.sort_name'),
                ], 'count'),
                'model'    => rpOptBool(t('reporting.packs.asset_tickets.opt_model'), true),
                'location' => rpOptBool(t('reporting.packs.asset_tickets.opt_location'), true),
                'limit'    => rpOptInt(t('reporting.packs.opt.rows'), 1, 2000, 10),
            ],
        ],
        'assets.tickets_breakdown' => [
            'module' => 'assets', 'kind' => 'chart', 'fn' => 'rpAssetTicketsBreakdown',
            'opts' => [
                'by'    => rpOptSelect(t('reporting.packs.opt.by'), [
                    'model'        => t('reporting.packs.asset_tickets.by_model'),
                    'type'         => t('reporting.packs.asset_tickets.by_type'),
                    'manufacturer' => t('reporting.packs.asset_tickets.by_manufacturer'),
                    'location'     => t('reporting.packs.asset_tickets.by_location'),
                    'category'     => t('reporting.packs.asset_tickets.by_category'),
                ], 'model'),
                'basis' => rpOptSelect(t('reporting.packs.opt.basis'), $basis, 'created'),
                'chart' => rpChartOpt('hbar'),
                'limit' => rpOptInt(t('reporting.packs.opt.limit'), 3, 50, 10),
            ],
        ],

        // ── Change Management ───────────────────────────────────────────
        'changes.breakdown' => [
            'module' => 'changes', 'kind' => 'chart', 'fn' => 'rpChangesBreakdown',
            'opts' => [
                'by'    => rpOptSelect(t('reporting.packs.opt.by'), $changeBy, 'status'),
                'basis' => rpOptSelect(t('reporting.packs.opt.change_basis'), $changeBasis, 'created'),
                'chart' => rpChartOpt('doughnut'),
                'limit' => rpOptInt(t('reporting.packs.opt.limit'), 3, 50, 12),
            ],
        ],
        'changes.list' => [
            'module' => 'changes', 'kind' => 'table', 'fn' => 'rpChangesList',
            'opts' => [
                'basis' => rpOptSelect(t('reporting.packs.opt.change_basis'), $changeBasis, 'scheduled'),
                'limit' => rpOptInt(t('reporting.packs.opt.rows'), 10, 2000, 200),
            ],
        ],

        // ── Knowledge (GH #470) - includes/report_packs/blocks_knowledge.php ──
        'knowledge.kpis' => [
            'module' => 'knowledge', 'kind' => 'kpi', 'fn' => 'rpKbKpis', 'opts' => ['audience' => rpKbAudienceOpt()],
        ],
        // LMS: policy acceptance (Policies-Design stage 2) - a snapshot of now.
        'lms.policies' => [
            'module' => 'lms', 'kind' => 'table', 'fn' => 'rpLmsPolicies',
            'opts' => [
                'show'  => rpOptSelect(t('reporting.packs.lms.opt_show'), [
                    'summary' => t('reporting.packs.lms.show_summary'),
                    'people'  => t('reporting.packs.lms.show_people'),
                ], 'summary'),
                'limit' => rpOptInt(t('reporting.packs.opt.rows'), 5, 2000, 200),
            ],
        ],
        // Access (Access-Module-Design stage 3) - includes/report_packs/blocks_access.php
        // 'cap': who has which access is its own permission (rpBlockAllowed()).
        'access.kpis' => ['module' => 'access', 'cap' => capKey(Cap::ACCESS_SERVICES), 'kind' => 'kpi', 'fn' => 'rpAccessKpis', 'opts' => []],
        'access.trend' => [
            'module' => 'access', 'cap' => capKey(Cap::ACCESS_SERVICES), 'kind' => 'chart', 'fn' => 'rpAccessTrend',
            'opts' => [
                'grouping' => rpOptSelect(t('reporting.packs.opt.grouping'), $grouping, 'auto'),
                'chart'    => rpOptSelect(t('reporting.packs.opt.chart'), ['bar' => t('reporting.packs.chart.bar'), 'line' => t('reporting.packs.chart.line')], 'bar'),
            ],
        ],
        'access.reviews'    => ['module' => 'access', 'cap' => capKey(Cap::ACCESS_SERVICES), 'kind' => 'table', 'fn' => 'rpAccessReviews', 'opts' => ['limit' => rpOptInt(t('reporting.packs.opt.rows'), 5, 500, 50)]],
        'access.privileged' => ['module' => 'access', 'cap' => capKey(Cap::ACCESS_SERVICES), 'kind' => 'table', 'fn' => 'rpAccessPrivileged', 'opts' => ['limit' => rpOptInt(t('reporting.packs.opt.rows'), 5, 2000, 200)]],
        'knowledge.most_read' => [
            'module' => 'knowledge', 'kind' => 'table', 'fn' => 'rpKbMostRead',
            'opts' => ['audience' => rpKbAudienceOpt(), 'limit' => rpOptInt(t('reporting.packs.opt.rows'), 3, 500, 20)],
        ],
        'knowledge.unread' => [
            'module' => 'knowledge', 'kind' => 'table', 'fn' => 'rpKbUnread',
            'opts' => ['audience' => rpKbAudienceOpt(), 'limit' => rpOptInt(t('reporting.packs.opt.rows'), 10, 2000, 200)],
        ],
        'knowledge.upkeep' => [
            'module' => 'knowledge', 'kind' => 'table', 'fn' => 'rpKbUpkeep',
            'opts' => [
                'show'     => rpOptSelect(t('reporting.packs.kb.opt_show'), [
                    'both'     => t('reporting.packs.kb.show_both'),
                    'overdue'  => t('reporting.packs.kb.show_overdue'),
                    'no_owner' => t('reporting.packs.kb.show_no_owner'),
                ], 'both'),
                'audience' => rpKbAudienceOpt(),
                'limit'    => rpOptInt(t('reporting.packs.opt.rows'), 10, 2000, 200),
            ],
        ],
        'knowledge.changes' => [
            'module' => 'knowledge', 'kind' => 'table', 'fn' => 'rpKbChanges',
            'opts' => ['audience' => rpKbAudienceOpt(), 'limit' => rpOptInt(t('reporting.packs.opt.rows'), 10, 2000, 300)],
        ],
        'knowledge.use_feedback' => [
            'module' => 'knowledge', 'kind' => 'table', 'fn' => 'rpKbUseAndFeedback',
            'opts' => ['audience' => rpKbAudienceOpt(), 'limit' => rpOptInt(t('reporting.packs.opt.rows'), 3, 500, 25)],
        ],

        // ── Problem Management (GH #514) - includes/report_packs/blocks_problems.php ──
        'problems.kpis' => [
            'module' => 'problems', 'kind' => 'kpi', 'fn' => 'rpProblemsKpis', 'opts' => [],
        ],
        'problems.breakdown' => [
            'module' => 'problems', 'kind' => 'chart', 'fn' => 'rpProblemsBreakdown',
            'opts' => [
                'by'    => rpOptSelect(t('reporting.packs.opt.by'), $problemBy, 'status'),
                'chart' => rpChartOpt('doughnut'),
                'limit' => rpOptInt(t('reporting.packs.opt.limit'), 3, 50, 12),
            ],
        ],
        'problems.known_errors' => [
            'module' => 'problems', 'kind' => 'table', 'fn' => 'rpProblemsKnownErrors',
            'opts' => ['limit' => rpOptInt(t('reporting.packs.opt.rows'), 10, 2000, 200)],
        ],
        'problems.list' => [
            'module' => 'problems', 'kind' => 'table', 'fn' => 'rpProblemsList',
            'opts' => [
                'basis' => rpOptSelect(t('reporting.packs.problems.opt_basis'), $problemBasis, 'opened'),
                'limit' => rpOptInt(t('reporting.packs.opt.rows'), 10, 2000, 200),
            ],
        ],
        'problems.top_tickets' => [
            'module' => 'problems', 'kind' => 'table', 'fn' => 'rpProblemsTopTickets',
            'opts' => ['limit' => rpOptInt(t('reporting.packs.opt.rows'), 3, 200, 10)],
        ],
        'problems.no_root_cause' => [
            'module' => 'problems', 'kind' => 'table', 'fn' => 'rpProblemsNoRootCause',
            'opts' => [
                'days'  => rpOptInt(t('reporting.packs.problems.opt_days'), 1, 3650, 30),
                'limit' => rpOptInt(t('reporting.packs.opt.rows'), 10, 2000, 200),
            ],
        ],

        'intune.breakdown' => [
            'module' => 'reporting', 'kind' => 'chart', 'fn' => 'rpIntuneBreakdown',
            'opts' => [
                'by'    => rpOptSelect(t('reporting.packs.opt.by'), $intuneBy, 'compliance'),
                'chart' => rpChartOpt('doughnut'),
                'limit' => rpOptInt(t('reporting.packs.opt.limit'), 3, 50, 12),
            ],
        ],
        'intune.kpis' => [
            'module' => 'reporting', 'kind' => 'kpi', 'fn' => 'rpIntuneKpis', 'opts' => [],
        ],

        // ── Projects (3.2.0) ────────────────────────────────────────────
        'projects.kpis' => [
            'module' => 'projects', 'kind' => 'kpi', 'fn' => 'rpProjectsKpis', 'opts' => [],
        ],
        'projects.health' => [
            'module' => 'projects', 'kind' => 'chart', 'fn' => 'rpProjectsHealth',
            'opts' => [
                'projects' => rpOptMulti(t('reporting.packs.opt.projects'), 'projects'),
                'chart'    => rpChartOpt('doughnut'),
            ],
        ],
        'projects.status' => [
            'module' => 'projects', 'kind' => 'table', 'fn' => 'rpProjectsStatus',
            'opts' => [
                'projects' => rpOptMulti(t('reporting.packs.opt.projects'), 'projects'),
                'scope'    => rpOptSelect(t('reporting.packs.opt.which_projects'), [
                    'live' => t('reporting.packs.projects.scope_live'),
                    'all'  => t('reporting.packs.projects.scope_all'),
                ], 'live'),
                'manager'  => rpOptBool(t('reporting.packs.opt.col_manager'), true),
                'notes'    => rpOptBool(t('reporting.packs.opt.health_notes'), true),
            ],
        ],
        'projects.milestones' => [
            'module' => 'projects', 'kind' => 'table', 'fn' => 'rpProjectsMilestones',
            'opts' => [
                'projects' => rpOptMulti(t('reporting.packs.opt.projects'), 'projects'),
            ],
        ],
        'projects.risks' => [
            'module' => 'projects', 'kind' => 'table', 'fn' => 'rpProjectsRisks',
            'opts' => [
                'projects' => rpOptMulti(t('reporting.packs.opt.projects'), 'projects'),
                'limit'    => rpOptInt(t('reporting.packs.opt.rows'), 3, 100, 10),
                'plans'    => rpOptBool(t('reporting.packs.opt.risk_plans'), true),
            ],
        ],
        // Projects on a timeline: a Gantt chart of projects, their stages and tasks.
        'projects.gantt' => [
            'module' => 'projects', 'kind' => 'gantt', 'fn' => 'rpProjectsGantt',
            'opts' => [
                'projects' => rpOptMulti(t('reporting.packs.opt.projects'), 'projects'),
                'scope'    => rpOptSelect(t('reporting.packs.opt.which_projects'), [
                    'live' => t('reporting.packs.projects.scope_live'),
                    'all'  => t('reporting.packs.projects.scope_all'),
                ], 'live'),
                'detail'   => rpOptSelect(t('reporting.packs.opt.gantt_detail'), [
                    'projects' => t('reporting.packs.projects.gantt_projects'),
                    'stages'   => t('reporting.packs.projects.gantt_stages'),
                    'tasks'    => t('reporting.packs.projects.gantt_tasks'),
                ], 'stages'),
                'window'   => rpOptSelect(t('reporting.packs.opt.gantt_window'), [
                    'fit'   => t('reporting.packs.projects.gantt_fit'),
                    'range' => t('reporting.packs.projects.gantt_range'),
                ], 'fit'),
            ],
        ],
        // #282: costs and income by chart-of-accounts account - the same figures as the Budget tab.
        'projects.accounts' => [
            'module' => 'projects', 'kind' => 'table', 'fn' => 'rpProjectsAccounts',
            'opts' => [
                'projects' => rpOptMulti(t('reporting.packs.opt.projects'), 'projects'),
                'scope'    => rpOptSelect(t('reporting.packs.opt.which_projects'), [
                    'live' => t('reporting.packs.projects.scope_live'),
                    'all'  => t('reporting.packs.projects.scope_all'),
                ], 'live'),
                'hours'    => rpOptBool(t('reporting.packs.opt.col_hours'), true),
                // 6.4.0: our accounts, or grouped by the second catalogue (System -> Chart of Accounts).
                'by'       => rpOptSelect(t('reporting.packs.opt.accounts_by'), [
                    'accounts'  => t('reporting.packs.projects.by_accounts'),
                    'catalogue' => t('reporting.packs.projects.by_catalogue'),
                ], 'accounts'),
            ],
        ],

        // ── Starters & leavers (GH #324) ───────────────────────────────
        'starters.kpis' => [
            'module' => 'starters', 'kind' => 'kpi', 'fn' => 'rpStartersKpis', 'opts' => [],
        ],
        'starters.breakdown' => [
            'module' => 'starters', 'kind' => 'chart', 'fn' => 'rpStartersBreakdown',
            'opts' => [
                'by'    => rpOptSelect(t('reporting.packs.opt.by'), [
                    'kind'     => t('reporting.packs.starters.by_kind'),
                    'status'   => t('reporting.packs.starters.by_status'),
                    'template' => t('reporting.packs.starters.by_template'),
                ], 'kind'),
                'chart' => rpChartOpt('doughnut'),
                'limit' => rpOptInt(t('reporting.packs.opt.limit'), 3, 50, 12),
            ],
        ],
        'starters.list' => [
            'module' => 'starters', 'kind' => 'table', 'fn' => 'rpStartersList',
            'opts' => [
                'kind'   => rpOptSelect(t('reporting.packs.starters.opt_kind'), rpStartersKindChoices(), 'all'),
                'status' => rpOptSelect(t('reporting.packs.starters.opt_status'), [
                    'all'  => t('reporting.packs.starters.status_all'),
                    'open' => t('reporting.packs.starters.status_open'),
                ], 'all'),
                'owner'  => rpOptBool(t('reporting.packs.starters.opt_owner'), true),
                'limit'  => rpOptInt(t('reporting.packs.opt.rows'), 10, 2000, 200),
            ],
        ],
        'starters.overdue' => [
            'module' => 'starters', 'kind' => 'table', 'fn' => 'rpStartersOverdue',
            'opts' => [
                'kind'  => rpOptSelect(t('reporting.packs.starters.opt_kind'), rpStartersKindChoices(), 'all'),
                'limit' => rpOptInt(t('reporting.packs.opt.rows'), 10, 2000, 200),
            ],
        ],

        // ── Morning Checks (5.11.0) - includes/report_packs/blocks_checks.php ──
        'checks.summary' => [
            'module' => 'morning-checks', 'kind' => 'table', 'fn' => 'rpChecksSummary',
            'opts' => ['group' => rpOptBool(t('reporting.packs.checks.opt_group'), true)],
        ],
        'checks.exceptions' => [
            'module' => 'morning-checks', 'kind' => 'table', 'fn' => 'rpChecksExceptions',
            'opts' => [
                'not_checked' => rpOptBool(t('reporting.packs.checks.opt_not_checked'), true),
                'limit'       => rpOptInt(t('reporting.packs.opt.rows'), 10, 2000, 300),
            ],
        ],
        'checks.by_status' => [
            'module' => 'morning-checks', 'kind' => 'chart', 'fn' => 'rpChecksByStatus',
            'opts' => [
                'chart'       => rpChartOpt('doughnut'),
                'not_checked' => rpOptBool(t('reporting.packs.checks.opt_not_checked'), true),
            ],
        ],
    ];
}

/**
 * The toolbox: [key => [handler, preset opts, area, default span, keywords]].
 * Titles and descriptions come from lang/en/reporting.php (packs.tool.<key>).
 *
 * TRAP: a NEW area also needs its line in AREAS in assets/js/report-packs/designer.js and its
 *   label (packs.designer.area.<area>) - the designer draws only the areas it lists, so blocks
 *   in an unlisted area are silently missing from the toolbox (Logistics, 22 Dec 2026, was caught
 *   before release). tests/report-packs-logistics.php checks every area here is in that list.
 */
function rpToolboxItems(): array
{
    return [
        // Layout - no data, no module
        'heading'   => ['handler' => null, 'type' => 'heading',   'area' => 'layout', 'span' => 12, 'kw' => 'title section h1 h2'],
        'text'      => ['handler' => null, 'type' => 'text',      'area' => 'layout', 'span' => 12, 'kw' => 'paragraph rich text box summary write'],
        'pagebreak' => ['handler' => null, 'type' => 'pagebreak', 'area' => 'layout', 'span' => 12, 'kw' => 'new page break'],
        'spacer'    => ['handler' => null, 'type' => 'spacer',    'area' => 'layout', 'span' => 12, 'kw' => 'gap space blank'],
        'divider'   => ['handler' => null, 'type' => 'divider',   'area' => 'layout', 'span' => 12, 'kw' => 'line rule separator'],

        // Tickets
        'tickets_kpis'        => ['handler' => 'tickets.kpis',      'area' => 'tickets', 'span' => 12, 'opts' => [], 'kw' => 'summary totals numbers created closed open resolution first time fix'],
        'tickets_trend'       => ['handler' => 'tickets.trend',     'area' => 'tickets', 'span' => 12, 'opts' => [], 'kw' => 'created closed over time line volume'],
        'tickets_by_status'   => ['handler' => 'tickets.breakdown', 'area' => 'tickets', 'span' => 6,  'opts' => ['by' => 'status',   'chart' => 'doughnut'], 'kw' => 'status pie'],
        'tickets_by_priority' => ['handler' => 'tickets.breakdown', 'area' => 'tickets', 'span' => 6,  'opts' => ['by' => 'priority', 'chart' => 'doughnut'], 'kw' => 'priority urgent'],
        'tickets_by_category' => ['handler' => 'tickets.breakdown', 'area' => 'tickets', 'span' => 12, 'opts' => ['by' => 'category', 'chart' => 'hbar'], 'kw' => 'category classification'],
        'tickets_by_analyst'  => ['handler' => 'tickets.breakdown', 'area' => 'tickets', 'span' => 12, 'opts' => ['by' => 'analyst',  'chart' => 'hbar', 'basis' => 'closed'], 'kw' => 'analyst workload who'],
        'tickets_by_team'     => ['handler' => 'tickets.breakdown', 'area' => 'tickets', 'span' => 6,  'opts' => ['by' => 'team',     'chart' => 'bar'], 'kw' => 'team group'],
        'tickets_by_department' => ['handler' => 'tickets.breakdown', 'area' => 'tickets', 'span' => 6, 'opts' => ['by' => 'department', 'chart' => 'bar'], 'kw' => 'department'],
        'tickets_by_origin'   => ['handler' => 'tickets.breakdown', 'area' => 'tickets', 'span' => 6,  'opts' => ['by' => 'origin',   'chart' => 'pie'], 'kw' => 'origin channel source email phone portal'],
        'tickets_list'        => ['handler' => 'tickets.list',      'area' => 'tickets', 'span' => 12, 'opts' => [], 'kw' => 'table list rows tickets'],
        'tickets_sla'         => ['handler' => 'tickets.sla',       'area' => 'tickets', 'span' => 12, 'opts' => ['by' => 'priority'], 'kw' => 'sla service level response resolution target met breached compliance'],

        // Service Status
        'status_kpis'             => ['handler' => 'status.kpis',             'area' => 'status', 'span' => 12, 'opts' => [], 'kw' => 'summary outage downtime incidents availability'],
        'status_uptime'           => ['handler' => 'status.uptime',           'area' => 'status', 'span' => 12, 'opts' => [], 'kw' => 'uptime availability services bars history disponibilidad'],
        'status_uptime_table'     => ['handler' => 'status.uptime_table',     'area' => 'status', 'span' => 12, 'opts' => [], 'kw' => 'uptime percentage table services'],
        'status_incident_log'     => ['handler' => 'status.incident_log',     'area' => 'status', 'span' => 12, 'opts' => [], 'kw' => 'incidents updates log timeline incidencias'],
        'status_incident_summary' => ['handler' => 'status.incident_summary', 'area' => 'status', 'span' => 12, 'opts' => [], 'kw' => 'incidents list affected services status'],

        // Purchase orders (7.0.0)
        'po_kpis'           => ['handler' => 'po.kpis',           'area' => 'purchase_orders', 'span' => 12, 'opts' => [], 'kw' => 'purchase orders summary spend approved rejected approval time'],
        'po_spend_supplier' => ['handler' => 'po.spend',          'area' => 'purchase_orders', 'span' => 12, 'opts' => ['by' => 'supplier', 'chart' => 'hbar'], 'kw' => 'spend supplier vendor money cost'],
        'po_spend_cc'       => ['handler' => 'po.spend',          'area' => 'purchase_orders', 'span' => 12, 'opts' => ['by' => 'cost_centre', 'chart' => 'hbar'], 'kw' => 'spend cost centre budget money'],
        'po_spend_month'    => ['handler' => 'po.spend',          'area' => 'purchase_orders', 'span' => 12, 'opts' => ['by' => 'month', 'chart' => 'bar'], 'kw' => 'spend per month trend money'],
        'po_approval_times' => ['handler' => 'po.approval_times', 'area' => 'purchase_orders', 'span' => 12, 'opts' => [], 'kw' => 'approval how long days sign off'],
        'po_list'           => ['handler' => 'po.list',           'area' => 'purchase_orders', 'span' => 12, 'opts' => [], 'kw' => 'purchase orders list table'],

        // Logistics (#554)
        'lgx_kpis'           => ['handler' => 'lgx.kpis',           'area' => 'logistics', 'span' => 12, 'opts' => [], 'kw' => 'logistics shipments summary dispatched arrived late courier delivery'],
        'lgx_couriers'       => ['handler' => 'lgx.couriers',       'area' => 'logistics', 'span' => 12, 'opts' => [], 'kw' => 'courier performance late on time exceptions delivery days'],
        'lgx_by_purpose'     => ['handler' => 'lgx.breakdown',      'area' => 'logistics', 'span' => 12, 'opts' => ['by' => 'purpose', 'chart' => 'hbar'], 'kw' => 'shipments purpose new joiner repair leaver'],
        'lgx_trend'          => ['handler' => 'lgx.trend',          'area' => 'logistics', 'span' => 12, 'opts' => [], 'kw' => 'shipments per month trend in out transfer'],
        'lgx_delivery_times' => ['handler' => 'lgx.delivery_times', 'area' => 'logistics', 'span' => 12, 'opts' => [], 'kw' => 'delivery time how long late on time expected'],
        'lgx_list'           => ['handler' => 'lgx.list',           'area' => 'logistics', 'span' => 12, 'opts' => [], 'kw' => 'shipments list table open exceptions overdue stuck'],

        // Major incidents
        'mi_kpis'  => ['handler' => 'mi.kpis',  'area' => 'major_incidents', 'span' => 12, 'opts' => [], 'kw' => 'major incidents summary declared resolved stood down time to resolve live outage'],
        'mi_trend' => ['handler' => 'mi.trend', 'area' => 'major_incidents', 'span' => 12, 'opts' => [], 'kw' => 'major incidents per month trend over time outages'],
        'mi_list'  => ['handler' => 'mi.list',  'area' => 'major_incidents', 'span' => 12, 'opts' => [], 'kw' => 'major incidents list table manager how long outage'],
        'mi_reviews' => ['handler' => 'mi.reviews', 'area' => 'major_incidents', 'span' => 12, 'opts' => [], 'kw' => 'major incidents post-incident review root cause actions on time lessons'],

        // News (wiki News-Design)
        'news_kpis'          => ['handler' => 'news.kpis',          'area' => 'news', 'span' => 12, 'opts' => [], 'kw' => 'news stories summary published reads confirmed portal announcements'],
        'news_trend'         => ['handler' => 'news.trend',         'area' => 'news', 'span' => 12, 'opts' => [], 'kw' => 'news reads over time trend engagement'],
        'news_stories'       => ['handler' => 'news.stories',       'area' => 'news', 'span' => 12, 'opts' => [], 'kw' => 'news stories list published readership reads confirmed'],
        'news_confirmations' => ['handler' => 'news.confirmations', 'area' => 'news', 'span' => 12, 'opts' => [], 'kw' => 'news confirm read policy outstanding overdue acknowledged'],

        // Software
        'software_kpis'         => ['handler' => 'software.kpis',         'area' => 'software', 'span' => 12, 'opts' => [], 'kw' => 'summary applications machines installs'],
        'software_by_publisher' => ['handler' => 'software.by_publisher', 'area' => 'software', 'span' => 6,  'opts' => [], 'kw' => 'publisher vendor doughnut'],
        'software_top_apps'     => ['handler' => 'software.top_apps',     'area' => 'software', 'span' => 12, 'opts' => [], 'kw' => 'top installed applications most common'],
        'software_licences'     => ['handler' => 'software.licences',     'area' => 'software', 'span' => 12, 'opts' => [], 'kw' => 'licences licenses renewals cost'],

        // Assets / Intune
        'assets_kpis'        => ['handler' => 'assets.kpis',      'area' => 'assets', 'span' => 12, 'opts' => [], 'kw' => 'summary devices total warranty'],
        'assets_by_type'     => ['handler' => 'assets.breakdown', 'area' => 'assets', 'span' => 6,  'opts' => ['by' => 'type',   'chart' => 'doughnut'], 'kw' => 'type devices laptops desktops'],
        'assets_by_os'       => ['handler' => 'assets.breakdown', 'area' => 'assets', 'span' => 6,  'opts' => ['by' => 'os',     'chart' => 'bar'], 'kw' => 'operating system windows'],
        'assets_by_status'   => ['handler' => 'assets.breakdown', 'area' => 'assets', 'span' => 6,  'opts' => ['by' => 'status', 'chart' => 'pie'], 'kw' => 'status in use stock'],
        'assets_expiring'    => ['handler' => 'assets.expiring',  'area' => 'assets', 'span' => 12, 'opts' => [], 'kw' => 'warranty lease expiring expiry renewals'],
        'assets_retired'     => ['handler' => 'assets.retired',   'area' => 'assets', 'span' => 12, 'opts' => [], 'kw' => 'retired disposed decommissioned transferred removed serial'],
        'assets_by_age'      => ['handler' => 'assets.age',       'area' => 'assets', 'span' => 6,  'opts' => ['chart' => 'bar'], 'kw' => 'age old purchase date bought years replacement refresh lifecycle'],
        'assets_older'       => ['handler' => 'assets.older',     'area' => 'assets', 'span' => 12, 'opts' => ['years' => 5], 'kw' => 'old older than years purchase date bought replacement refresh lifecycle warranty'],
        // GH #310: assets and their tickets
        'assets_tickets_kpis'        => ['handler' => 'assets.tickets_kpis',      'area' => 'assets', 'span' => 12, 'opts' => [], 'kw' => 'tickets per asset devices faults incidents summary busiest'],
        'assets_tickets_top'         => ['handler' => 'assets.tickets_list',      'area' => 'assets', 'span' => 12, 'opts' => ['sort' => 'count', 'limit' => 10], 'kw' => 'top most tickets problem devices faulty assets worst'],
        'assets_tickets_all'         => ['handler' => 'assets.tickets_list',      'area' => 'assets', 'span' => 12, 'opts' => ['sort' => 'name', 'limit' => 500], 'kw' => 'every asset with tickets list devices faults'],
        'assets_tickets_by_model'    => ['handler' => 'assets.tickets_breakdown', 'area' => 'assets', 'span' => 6,  'opts' => ['by' => 'model', 'chart' => 'hbar'], 'kw' => 'tickets by model manufacturer laptop faulty'],
        'assets_tickets_by_type'     => ['handler' => 'assets.tickets_breakdown', 'area' => 'assets', 'span' => 6,  'opts' => ['by' => 'type', 'chart' => 'doughnut'], 'kw' => 'tickets by asset type category devices'],
        'assets_tickets_by_category' => ['handler' => 'assets.tickets_breakdown', 'area' => 'assets', 'span' => 6,  'opts' => ['by' => 'category', 'chart' => 'hbar'], 'kw' => 'asset tickets by ticket category what goes wrong hardware'],

        // Change Management
        'changes_by_status'  => ['handler' => 'changes.breakdown', 'area' => 'changes', 'span' => 6,  'opts' => ['by' => 'status', 'chart' => 'doughnut'], 'kw' => 'change status cab'],
        'changes_by_type'    => ['handler' => 'changes.breakdown', 'area' => 'changes', 'span' => 6,  'opts' => ['by' => 'type',   'chart' => 'doughnut'], 'kw' => 'change type standard normal emergency'],
        'changes_by_risk'    => ['handler' => 'changes.breakdown', 'area' => 'changes', 'span' => 6,  'opts' => ['by' => 'risk',   'chart' => 'bar'], 'kw' => 'change risk high low'],
        'changes_list'       => ['handler' => 'changes.list',      'area' => 'changes', 'span' => 12, 'opts' => [], 'kw' => 'changes list schedule cab'],

        // Knowledge (GH #470)
        'knowledge_kpis'         => ['handler' => 'knowledge.kpis',         'area' => 'knowledge', 'span' => 12, 'opts' => [], 'kw' => 'knowledge base articles summary reads views published overdue reviews owner'],
        'lms_policies'           => ['handler' => 'lms.policies', 'area' => 'lms', 'span' => 12, 'opts' => ['show' => 'summary'], 'kw' => 'policy policies acceptance accepted attestation sign-off compliance audit acceptable use'],
        'lms_policies_people'    => ['handler' => 'lms.policies', 'area' => 'lms', 'span' => 12, 'opts' => ['show' => 'people'], 'kw' => 'policy outstanding overdue not accepted who has not'],
        // Access (Access-Module-Design stage 3)
        'access_kpis'       => ['handler' => 'access.kpis',       'area' => 'access', 'span' => 12, 'opts' => [], 'kw' => 'access services who has access people privileged leavers reviews overdue given removed summary'],
        'access_trend'      => ['handler' => 'access.trend',      'area' => 'access', 'span' => 12, 'opts' => ['grouping' => 'auto', 'chart' => 'bar'], 'kw' => 'access given removed per month trend joiners leavers'],
        'access_reviews'    => ['handler' => 'access.reviews',    'area' => 'access', 'span' => 12, 'opts' => [], 'kw' => 'access reviews recertification attestation progress kept removed audit'],
        'access_privileged' => ['handler' => 'access.privileged', 'area' => 'access', 'span' => 12, 'opts' => [], 'kw' => 'privileged access management pam admin rights sensitive who holds audit'],
        'knowledge_most_read'    => ['handler' => 'knowledge.most_read',    'area' => 'knowledge', 'span' => 12, 'opts' => [], 'kw' => 'most read popular articles views analysts portal readers'],
        'knowledge_unread'       => ['handler' => 'knowledge.unread',       'area' => 'knowledge', 'span' => 12, 'opts' => [], 'kw' => 'unread unused stale articles nobody read archive merge'],
        'knowledge_upkeep'       => ['handler' => 'knowledge.upkeep',       'area' => 'knowledge', 'span' => 12, 'opts' => [], 'kw' => 'overdue reviews no owner ownerless articles upkeep'],
        'knowledge_changes'      => ['handler' => 'knowledge.changes',      'area' => 'knowledge', 'span' => 12, 'opts' => [], 'kw' => 'articles written created changed edited authors'],
        'knowledge_use_feedback' => ['handler' => 'knowledge.use_feedback', 'area' => 'knowledge', 'span' => 12, 'opts' => [], 'kw' => 'articles used in tickets helpful feedback outdated reports'],

        // Problem Management (GH #514)
        'problems_kpis'          => ['handler' => 'problems.kpis',          'area' => 'problems', 'span' => 12, 'opts' => [], 'kw' => 'problem summary open closed known errors age oldest median review'],
        'problems_by_status'     => ['handler' => 'problems.breakdown',     'area' => 'problems', 'span' => 6,  'opts' => ['by' => 'status', 'chart' => 'doughnut'], 'kw' => 'open problems status chart'],
        'problems_by_priority'   => ['handler' => 'problems.breakdown',     'area' => 'problems', 'span' => 6,  'opts' => ['by' => 'priority', 'chart' => 'doughnut'], 'kw' => 'open problems priority chart'],
        'problems_known_errors'  => ['handler' => 'problems.known_errors',  'area' => 'problems', 'span' => 12, 'opts' => [], 'kw' => 'known errors workaround kedb list'],
        'problems_list'          => ['handler' => 'problems.list',          'area' => 'problems', 'span' => 12, 'opts' => [], 'kw' => 'problems opened closed raised resolved list period'],
        'problems_top_tickets'   => ['handler' => 'problems.top_tickets',   'area' => 'problems', 'span' => 12, 'opts' => [], 'kw' => 'problems most tickets incidents recurring linked top'],
        'problems_no_root_cause' => ['handler' => 'problems.no_root_cause', 'area' => 'problems', 'span' => 12, 'opts' => [], 'kw' => 'problems no root cause old stuck overdue investigation'],
        'intune_kpis'        => ['handler' => 'intune.kpis',      'area' => 'assets', 'span' => 12, 'opts' => [], 'kw' => 'intune devices compliance encrypted stale'],
        'intune_compliance'  => ['handler' => 'intune.breakdown', 'area' => 'assets', 'span' => 6,  'opts' => ['by' => 'compliance', 'chart' => 'doughnut'], 'kw' => 'intune compliance compliant'],
        'intune_os'          => ['handler' => 'intune.breakdown', 'area' => 'assets', 'span' => 6,  'opts' => ['by' => 'os', 'chart' => 'bar'], 'kw' => 'intune operating system'],
        'intune_encryption'  => ['handler' => 'intune.breakdown', 'area' => 'assets', 'span' => 6,  'opts' => ['by' => 'encryption', 'chart' => 'pie'], 'kw' => 'intune bitlocker encryption'],

        // Projects
        'projects_kpis'       => ['handler' => 'projects.kpis',       'area' => 'projects', 'span' => 12, 'opts' => [], 'kw' => 'summary portfolio on track at risk off track rag'],
        'projects_health'     => ['handler' => 'projects.health',     'area' => 'projects', 'span' => 6,  'opts' => [], 'kw' => 'health rag green amber red doughnut portfolio'],
        'projects_status'     => ['handler' => 'projects.status',     'area' => 'projects', 'span' => 12, 'opts' => [], 'kw' => 'status highlight report progress health rag board'],
        'projects_milestones' => ['handler' => 'projects.milestones', 'area' => 'projects', 'span' => 12, 'opts' => [], 'kw' => 'milestones stages deadlines dates met missed gates'],
        'projects_risks'      => ['handler' => 'projects.risks',      'area' => 'projects', 'span' => 12, 'opts' => [], 'kw' => 'risks raid top risk register score'],
        'projects_accounts'   => ['handler' => 'projects.accounts',   'area' => 'projects', 'span' => 12, 'opts' => [], 'kw' => 'accounts chart of accounts nominal ledger gl budget costs income finance capex opex'],
        'projects_gantt'      => ['handler' => 'projects.gantt',      'area' => 'projects', 'span' => 12, 'opts' => [], 'kw' => 'gantt timeline roadmap schedule plan dates bars stages tasks'],

        // Starters & leavers (GH #324)
        'starters_kpis'     => ['handler' => 'starters.kpis',      'area' => 'starters', 'span' => 12, 'opts' => [], 'kw' => 'summary joiners starters movers leavers onboarding offboarding ready on time overdue hr'],
        'starters_by_kind'  => ['handler' => 'starters.breakdown', 'area' => 'starters', 'span' => 6,  'opts' => ['by' => 'kind', 'chart' => 'doughnut'], 'kw' => 'joiners movers leavers onboarding offboarding chart'],
        'starters_list'     => ['handler' => 'starters.list',      'area' => 'starters', 'span' => 12, 'opts' => [], 'kw' => 'cases list joiners new starters leavers onboarding offboarding progress hr'],
        'starters_overdue'  => ['handler' => 'starters.overdue',   'area' => 'starters', 'span' => 12, 'opts' => [], 'kw' => 'overdue late steps onboarding offboarding behind'],

        // Morning Checks (5.11.0)
        'checks_summary'    => ['handler' => 'checks.summary',    'area' => 'checks', 'span' => 12, 'opts' => [], 'kw' => 'morning checks daily checks weekly monthly green amber red summary round'],
        'checks_exceptions' => ['handler' => 'checks.exceptions', 'area' => 'checks', 'span' => 12, 'opts' => [], 'kw' => 'morning checks daily checks amber red failed missed not checked notes problems'],
        'checks_by_status'  => ['handler' => 'checks.by_status',  'area' => 'checks', 'span' => 6,  'opts' => [], 'kw' => 'morning checks daily checks status chart green amber red doughnut'],
    ];
}

/**
 * Validate a block's options against its handler's schema. Unknown keys are
 * dropped, out-of-range values clamped, missing ones defaulted - so the data
 * function, the PDF and the saved design all see the same, legal values.
 *
 * @param string $handler  the block's handler key in rpHandlers(), e.g. 'tickets.breakdown'
 * @param mixed $opts  the block's options as saved in the design (untrusted)
 */
function rpCleanOpts(string $handler, $opts): array
{
    $schema = rpHandlers()[$handler]['opts'] ?? [];
    $opts = is_array($opts) ? $opts : [];
    $out = [];
    foreach ($schema as $k => $def) {
        $v = $opts[$k] ?? $def['default'];
        switch ($def['type']) {
            case 'select': $out[$k] = (is_string($v) && isset($def['values'][$v])) ? $v : $def['default']; break;
            case 'int':    $out[$k] = max($def['min'], min($def['max'], is_numeric($v) ? (int)$v : $def['default'])); break;
            case 'bool':   $out[$k] = (bool)$v; break;
            case 'multi':  $out[$k] = is_array($v) ? array_values(array_unique(array_filter(array_map('intval', $v), fn($x) => $x > 0))) : []; break;
        }
    }
    return $out;
}

/**
 * May this viewer see a handler's data? Its module - and, when the handler names one, a
 * capability too ('cap'): who holds which access is its own permission in the Access
 * module (Access-Module-Design section 6), so its blocks need it as the module's pages do.
 * TRAP: every place that offers or fetches a block asks THIS, not the module alone - the
 * designer's toolbox, rpBlockData() and Ask AI's list (includes/report_packs/ai.php).
 */
function rpBlockAllowed(PDO $conn, int $analystId, array $h): bool
{
    if (!analystCanAccessModule($conn, $analystId, $h['module'])) return false;
    if (!empty($h['cap'])) {
        require_once __DIR__ . '/../rbac.php';
        return analystHasCapability($conn, $analystId, Cap::from($h['cap']));   // 'cap' is a capKey() string
    }
    return true;
}

/**
 * Fetch one block's data for this viewer. Throws RuntimeException with a message
 * fit to show in the block when the viewer may not see it.
 *
 * @param string $handler  the block's handler key in rpHandlers()
 * @param mixed $opts  the block's options as saved (cleaned here by rpCleanOpts())
 * @param array $criteria  the pack's criteria: range (preset, from, to) and tenant ('active', 'all' or a company id)
 */
function rpBlockData(PDO $conn, int $analystId, string $handler, $opts, array $criteria): array
{
    $h = rpHandlers()[$handler] ?? null;
    if (!$h) throw new RuntimeException(t('reporting.packs.err.unknown_block'));
    if (!rpBlockAllowed($conn, $analystId, $h)) {
        throw new RuntimeException(t('reporting.packs.err.no_module', ['module' => rpModuleName($h['module'])]));
    }
    $range  = rpResolveRange(is_array($criteria['range'] ?? null) ? $criteria['range'] : []);
    $tenant = $criteria['tenant'] ?? 'active';
    $data = call_user_func($h['fn'], $conn, $analystId, rpCleanOpts($handler, $opts), $range, $tenant);
    $data['kind'] = $data['kind'] ?? $h['kind'];
    return $data;
}

/**
 * A module's display name, for "You do not have access to X".
 *
 * @param string $key  the module key, e.g. 'contracts'
 */
function rpModuleName(string $key): string
{
    $reg = function_exists('getModuleRegistry') ? getModuleRegistry() : [];
    return (string)($reg[$key] ?? $key);
}

/**
 * Choices for a 'multi' option's source (the Properties pane's checkboxes).
 *
 * @param string $source  the option's source: 'projects' or 'status_services'; anything else gives []
 */
function rpOptionSource(PDO $conn, string $source, int $analystId = 0): array
{
    if ($source === 'projects') {
        return rpProjectChoices($conn, $analystId);
    }
    // 7.1: the cost centres a Purchase orders block may be limited to - the active ones of every
    // company this analyst can reach, "CODE Name" (with the company when there is more than one).
    if ($source === 'cost_centres') {
        $out = [];
        $ids = getAccessibleTenantIds($conn, $analystId);
        if (!$ids) return [];
        $multi = isMultiTenant($conn);
        $st = $conn->prepare("SELECT c.id, c.code, c.name, t.name AS company FROM cost_centres c LEFT JOIN tenants t ON t.id = c.tenant_id
                               WHERE c.is_active = 1 AND c.tenant_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ") ORDER BY t.name, c.code");
        $st->execute(array_map('intval', $ids));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[] = ['id' => (int)$r['id'], 'name' => trim($r['code'] . ' ' . $r['name']) . ($multi && $r['company'] ? ' (' . $r['company'] . ')' : '')];
        }
        return $out;
    }
    if ($source === 'status_services') {
        $out = [];
        foreach ($conn->query("SELECT id, name FROM status_services WHERE is_active = 1 ORDER BY display_order, name") as $r) {
            $out[] = ['id' => (int)$r['id'], 'name' => $r['name']];
        }
        return $out;
    }
    return [];
}

/**
 * The toolbox and handler schemas as the designer needs them, filtered to what
 * this viewer may use. Blocks they cannot use are still DESCRIBED (so a shared
 * pack can show "needs Contracts") but marked unavailable.
 */
function rpCatalogue(PDO $conn, int $analystId): array
{
    $handlers = [];
    foreach (rpHandlers() as $key => $h) {
        $opts = [];
        foreach ($h['opts'] as $k => $def) {
            $o = $def;
            if ($def['type'] === 'select') {
                $o['values'] = array_map(fn($v, $l) => ['value' => $v, 'label' => $l], array_keys($def['values']), $def['values']);
            }
            if ($def['type'] === 'multi') {
                $o['choices'] = rpBlockAllowed($conn, $analystId, $h) ? rpOptionSource($conn, $def['source'], $analystId) : [];
            }
            $opts[$k] = $o;
        }
        $handlers[$key] = [
            'module'    => $h['module'],
            'kind'      => $h['kind'],
            'opts'      => $opts,
            'available' => rpBlockAllowed($conn, $analystId, $h),
            'module_name' => rpModuleName($h['module']),
        ];
    }
    $tools = [];
    foreach (rpToolboxItems() as $key => $it) {
        $available = $it['handler'] === null ? true : ($handlers[$it['handler']]['available'] ?? false);
        $tools[] = [
            'key'       => $key,
            'handler'   => $it['handler'],
            'type'      => $it['type'] ?? 'data',
            'area'      => $it['area'],
            'span'      => $it['span'],
            'opts'      => $it['opts'] ?? [],
            'title'     => t('reporting.packs.tool.' . $key . '.title'),
            'desc'      => t('reporting.packs.tool.' . $key . '.desc'),
            'keywords'  => $it['kw'],
            'available' => $available,
        ];
    }
    return ['handlers' => $handlers, 'tools' => $tools];
}
