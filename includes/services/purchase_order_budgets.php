<?php
/**
 * Purchase orders - budgets (7.0.0 stage 3, discussion #533 from @Shadowtech87; wiki
 * Purchase-Orders-Design, "Stage 3 - issued POs, budgets and tax").
 *
 * THE SHAPE (Ed, 19 Dec 2026): named budget POOLS within a BUDGET YEAR, each optionally
 * tied to a cost centre - "BDGT-2026-SW_LIC, software licences, 40,000". An issued PO picks
 * one budget; the budget shows what is committed, spent and left.
 *
 *   committed  issued POs on this budget whose status means Approved or Ordered (or only
 *              Ordered - Settings -> Budgets, "Count a PO against its budget once it is")
 *   spent      issued POs that have been delivered (delivered_date, stamped when they reach a
 *              Delivered status - so archiving one later keeps it spent), at their actual
 *              cost when one is entered, else their amount
 *   remaining  amount - committed - spent. It MAY go below zero (#533) - shown in red.
 *   amount     a PO counts net or gross (Settings -> Budgets, "Budgets count", default net:
 *              most organisations reclaim the tax). Without tax a PO's net is its total.
 *
 * THE RULES, and why:
 *  - Only ISSUED POs count. A received PO is someone else's order to you - money in.
 *  - A PO only counts against a budget in ITS OWN CURRENCY. FreeITSM keeps no exchange
 *    rates, so a sum across currencies would be wrong (same rule as Report Packs).
 *  - The budget year starts on a day you choose (default 1 January). A budget STAMPS its
 *    start and end when it is made, so moving the year's start later never moves it.
 *  - The id (`code`) comes from the shared NumberingEngine with its own lists; for budgets
 *    the counter may be left out (BDGT-2026-SW_LIC) - a clash is then refused.
 *  - Going over: "warn" (default) or "block" - block refuses Send for approval (and, from
 *    slice 3, marking it Ordered) when the PO would take the budget below zero.
 *
 * Companies: a budget belongs to one company (tenant_id), read through the same
 * readerCompanySql() as POs. Who may see budgets: anyone with the Purchase orders module;
 * who may add and change them: Cap::PURCHASE_ORDERS_BUDGETS.
 */

require_once __DIR__ . '/../service_context.php';
require_once __DIR__ . '/../tenancy.php';
require_once __DIR__ . '/../numbering_engine.php';
require_once __DIR__ . '/../money.php';
require_once __DIR__ . '/../cost_centre_assign.php';
require_once __DIR__ . '/../rbac.php';

final class PurchaseOrderBudgets
{
    /** The status stages a PO is committed in, by the "count once it is" setting. */
    // #603: Partially delivered is still on its way - committed, like Ordered.
    public const COMMIT_STAGES = ['approved' => ['approved', 'ordered', 'part_delivered'], 'ordered' => ['ordered', 'part_delivered']];
    /** The status stages a PO is spent in. */
    public const SPENT_STAGES = ['delivered'];

    public static function ready(PDO $conn): bool
    {
        static $known = null;
        if ($known !== null) return $known;
        try {
            $conn->query("SELECT budget_id FROM purchase_orders LIMIT 0");
            $conn->query("SELECT id, code, starts_on FROM purchase_order_budgets LIMIT 0");
            $conn->query("SELECT 1 FROM purchase_order_budget_number_counters LIMIT 0");
            return $known = true;
        } catch (Throwable $e) {
            return $known = false;
        }
    }

    private static function need(PDO $conn): void
    {
        if (!self::ready($conn)) throw new ServiceError('validation', 'not_ready', 'Run System -> Database Verification first.');
    }

    /** Is the actual cost column there (stage 3 slice 3)? Spent uses it when it is. */
    private static function hasActual(PDO $conn): bool
    {
        static $known = null;
        if ($known !== null) return $known;
        try { $conn->query("SELECT actual_cost, actual_net, delivered_date FROM purchase_orders LIMIT 0"); return $known = true; }
        catch (Throwable $e) { return $known = false; }
    }

    // ---------------------------------------------------------------- numbering

    /** Budgets' profile for the shared NumberingEngine - its own lists, values and counters. */
    public static function numberingProfile(): array
    {
        return [
            'settings'   => ['enabled' => 'po_budget_number_enabled', 'format' => 'po_budget_number_format',
                             'separator' => 'po_budget_number_separator', 'scope' => 'po_budget_number_scope',
                             'reset' => 'po_budget_number_reset', 'year' => 'po_budget_number_year'],
            // BDGT-2026-0001 until a team builds its own (BDGT-2026-SW_LIC: text, year, a list).
            // The year is the BUDGET year (starts_on), not the day the id is issued.
            'defaults'   => [
                'po_budget_number_enabled'   => '1',
                'po_budget_number_format'    => '[{"t":"text","v":"BDGT"},{"t":"year"},{"t":"seq","digits":4}]',
                'po_budget_number_separator' => '-',
                'po_budget_number_scope'     => 'all',
                'po_budget_number_reset'     => 'yearly',
                'po_budget_number_year'      => 'start',
            ],
            'lists'      => 'purchase_order_budget_number_lists',
            'values'     => 'purchase_order_budget_number_list_values',
            'chosen'     => 'purchase_order_budget_number_values',
            'record_col' => 'budget_id',
            'counters'   => 'purchase_order_budget_number_counters',
            'records'    => 'purchase_order_budgets',
            'number_col' => 'code',
            'issued_col' => 'code_issued_datetime',
            'date_col'   => 'starts_on',
            'noun'       => 'budget',
            'counter_optional' => true,   // TRAP: budgets only - see NumberingEngine::validate()
        ];
    }

    // ---------------------------------------------------------------- the budget year

    /**
     * The first and last day of budget year $year (named by the calendar year it starts in),
     * for a year starting on $month/$day. A day past the month's end (31 in a 30-day month)
     * is the month's last day.
     */
    public static function yearBounds(int $year, int $month, int $day): array
    {
        $month = max(1, min(12, $month));
        $dim = (int)(new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))->format('t');
        $start = new DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, max(1, min($dim, $day))));
        $nextDim = (int)(new DateTimeImmutable(sprintf('%04d-%02d-01', $year + 1, $month)))->format('t');
        $next = new DateTimeImmutable(sprintf('%04d-%02d-%02d', $year + 1, $month, max(1, min($nextDim, $day))));
        return [$start->format('Y-m-d'), $next->modify('-1 day')->format('Y-m-d')];
    }

    /** The budget year a date falls in. */
    public static function yearOf(string $date, int $month, int $day): int
    {
        $y = (int)substr($date, 0, 4);
        [$start] = self::yearBounds($y, $month, $day);
        return substr($date, 0, 10) >= $start ? $y : $y - 1;
    }

    // ---------------------------------------------------------------- figures

    /** The SQL for what a PO counts as: net (COALESCE: no tax = its total) or gross. */
    private static function amountSql(array $settings): string
    {
        return $settings['budget_counts'] === 'gross' ? 'po.total' : 'COALESCE(po.total_net, po.total)';
    }

    /**
     * Committed, spent and remaining for these budgets, keyed by id. $exceptPo leaves one
     * PO out (what is left BEFORE it - the over-budget check adds it back itself).
     */
    public static function figures(PDO $conn, array $budgetIds, ?int $exceptPo = null): array
    {
        $out = [];
        $ids = array_values(array_unique(array_filter(array_map('intval', $budgetIds))));
        if (!$ids || !self::ready($conn)) return $out;
        $s = PurchaseOrdersService::settings($conn);
        $amt = self::amountSql($s);
        $actual = self::hasActual($conn);
        $spentAmt = $actual ? ($s['budget_counts'] === 'gross' ? "COALESCE(po.actual_cost, $amt)" : "COALESCE(po.actual_net, $amt)") : $amt;
        $commit = self::COMMIT_STAGES[$s['budget_commit']] ?? self::COMMIT_STAGES['approved'];
        $in = implode(',', $ids);
        $cIn = "'" . implode("','", $commit) . "'";          // constants above, never input
        $sIn = "'" . implode("','", self::SPENT_STAGES) . "'";
        // Spent = delivered (the stamp survives archiving); committed = in a committing status and not yet delivered.
        $isSpent = $actual ? "po.delivered_date IS NOT NULL" : "st.stage IN ($sIn)";
        $sql = "SELECT b.id, b.amount,
                       COALESCE(SUM(CASE WHEN NOT ($isSpent) AND st.stage IN ($cIn) THEN $amt END), 0) AS committed,
                       COALESCE(SUM(CASE WHEN $isSpent THEN $spentAmt END), 0) AS spent,
                       COUNT(po.id) AS po_count
                  FROM purchase_order_budgets b
                  LEFT JOIN purchase_orders po ON po.budget_id = b.id AND po.direction = 'issued' AND po.currency = b.currency"
              . ($exceptPo ? " AND po.id <> " . (int)$exceptPo : "") . "
                  LEFT JOIN purchase_order_statuses st ON st.id = po.status_id
                 WHERE b.id IN ($in)
                 GROUP BY b.id, b.amount";
        foreach ($conn->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $committed = round((float)$r['committed'], 2); $spent = round((float)$r['spent'], 2);
            $out[(int)$r['id']] = ['committed' => $committed, 'spent' => $spent,
                                   'remaining' => round((float)$r['amount'] - $committed - $spent, 2),
                                   'po_count' => (int)$r['po_count']];
        }
        return $out;
    }

    /**
     * Would this PO take its budget below zero? NULL when it has no budget (or it is not
     * issued); otherwise the budget, what is left without the PO, the PO's amount, and
     * what would be left with it ('over' when that is below zero).
     */
    public static function checkPo(PDO $conn, int $poId): ?array
    {
        if (!self::ready($conn)) return null;
        $s = PurchaseOrdersService::settings($conn);
        // Delivered with an actual cost: that is what it takes from the budget (as figures() counts it).
        $amt = self::amountSql($s);
        if (self::hasActual($conn)) $amt = "CASE WHEN po.delivered_date IS NOT NULL THEN COALESCE(" . ($s['budget_counts'] === 'gross' ? 'po.actual_cost' : 'po.actual_net') . ", $amt) ELSE $amt END";
        $st = $conn->prepare("SELECT po.budget_id, po.direction, po.currency, $amt AS amt, b.code, b.name, b.currency AS b_currency
                                FROM purchase_orders po JOIN purchase_order_budgets b ON b.id = po.budget_id WHERE po.id = ?");
        $st->execute([$poId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r || $r['direction'] !== 'issued' || $r['currency'] !== $r['b_currency']) return null;
        $f = self::figures($conn, [(int)$r['budget_id']], $poId)[(int)$r['budget_id']] ?? null;
        if (!$f) return null;
        $after = round($f['remaining'] - (float)$r['amt'], 2);
        return ['budget_id' => (int)$r['budget_id'], 'code' => $r['code'], 'name' => $r['name'], 'currency' => $r['currency'],
                'remaining_before' => $f['remaining'], 'amount' => round((float)$r['amt'], 2), 'remaining_after' => $after,
                'over' => $after < 0, 'mode' => $s['budget_over']];
    }

    /** Refuses a PO that would take its budget over, when Settings say block. */
    public static function enforce(PDO $conn, int $poId): void
    {
        $c = self::checkPo($conn, $poId);
        if ($c && $c['over'] && $c['mode'] === 'block') self::refuse($c['code'] ?: $c['name'], -$c['remaining_after'], $c['remaining_before'], $c['currency']);
    }

    /**
     * The same check for a PO being SAVED (marking it Ordered - stage 3 slice 3): its new
     * amount, against what the budget has left without it.
     */
    public static function enforceAmount(PDO $conn, int $budgetId, ?int $exceptPo, float $amount, string $currency): void
    {
        if (!self::ready($conn) || PurchaseOrdersService::settings($conn)['budget_over'] !== 'block') return;
        $st = $conn->prepare("SELECT code, name, currency FROM purchase_order_budgets WHERE id = ?");
        $st->execute([$budgetId]);
        $b = $st->fetch(PDO::FETCH_ASSOC);
        if (!$b || $b['currency'] !== $currency) return;
        $f = self::figures($conn, [$budgetId], $exceptPo)[$budgetId] ?? null;
        if ($f && round($f['remaining'] - $amount, 2) < 0) self::refuse($b['code'] ?: $b['name'], round($amount - $f['remaining'], 2), $f['remaining'], $currency);
    }

    private static function refuse(string $budget, float $by, float $left, string $currency): void
    {
        throw new ServiceError('validation', 'over_budget', 'This would take the budget ' . $budget . ' over by ' . Money::format($by, $currency)
            . ' (only ' . Money::format($left, $currency) . ' is left), and Settings -> Budgets says a budget may not go over. Lower the PO, or raise or change its budget.');
    }

    // ---------------------------------------------------------------- reading

    private static function scopeSql(PDO $conn, ActorContext $ctx): array
    {
        return readerCompanySql($conn, ['analyst_id' => $ctx->actorId, 'company_scope' => $ctx->companyScope], 'b.tenant_id');
    }

    private static function select(): string
    {
        return "SELECT b.*, cc.code AS cc_code, cc.name AS cc_name, a.full_name AS owner_name
                  FROM purchase_order_budgets b
                  LEFT JOIN cost_centres cc ON cc.id = b.cost_centre_id
                  LEFT JOIN analysts a ON a.id = b.owner_analyst_id";
    }

    private static function shape(array $r, array $f): array
    {
        $fig = $f[(int)$r['id']] ?? ['committed' => 0.0, 'spent' => 0.0, 'remaining' => (float)$r['amount'], 'po_count' => 0];
        return [
            'id'          => (int)$r['id'],
            'code'        => $r['code'],
            'label'       => trim(($r['code'] ? $r['code'] . ' ' : '') . $r['name']),
            'name'        => $r['name'],
            'budget_year' => (int)$r['budget_year'],
            'starts_on'   => $r['starts_on'],
            'ends_on'     => $r['ends_on'],
            'amount'      => (float)$r['amount'],
            'currency'    => $r['currency'],
            'cost_centre_id' => $r['cost_centre_id'] !== null ? (int)$r['cost_centre_id'] : null,
            'cost_centre' => $r['cc_code'] !== null ? trim($r['cc_code'] . ' ' . $r['cc_name']) : null,
            'owner_analyst_id' => $r['owner_analyst_id'] !== null ? (int)$r['owner_analyst_id'] : null,
            'owner'       => $r['owner_name'],
            'notes'       => $r['notes'],
            'is_active'   => (bool)$r['is_active'],
            'tenant_id'   => $r['tenant_id'] !== null ? (int)$r['tenant_id'] : null,
            'committed'   => $fig['committed'],
            'spent'       => $fig['spent'],
            'remaining'   => $fig['remaining'],
            'po_count'    => $fig['po_count'],
            'over'        => $fig['remaining'] < 0,
        ];
    }

    /** The budgets this reader can see: f = year, q, cost_centre_id, active (1). */
    public static function list(PDO $conn, ActorContext $ctx, array $f = []): array
    {
        self::need($conn);
        [$scope, $args] = self::scopeSql($conn, $ctx);
        $where = '1=1' . $scope;
        if (!empty($f['year'])) { $where .= " AND b.budget_year = ?"; $args[] = (int)$f['year']; }
        if (!empty($f['cost_centre_id'])) { $where .= " AND b.cost_centre_id = ?"; $args[] = (int)$f['cost_centre_id']; }
        if (!empty($f['active'])) $where .= " AND b.is_active = 1";
        if (($q = trim((string)($f['q'] ?? ''))) !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            $where .= " AND (b.code LIKE ? OR b.name LIKE ?)";
            array_push($args, $like, $like);
        }
        $st = $conn->prepare(self::select() . " WHERE $where ORDER BY b.budget_year DESC, b.code, b.name");
        $st->execute($args);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $fig = self::figures($conn, array_column($rows, 'id'));
        return array_map(function ($r) use ($fig) { return self::shape($r, $fig); }, $rows);
    }

    /** The budget years there are budgets for, newest first (the year picker). */
    public static function years(PDO $conn, ActorContext $ctx): array
    {
        if (!self::ready($conn)) return [];
        [$scope, $args] = self::scopeSql($conn, $ctx);
        $st = $conn->prepare("SELECT DISTINCT b.budget_year FROM purchase_order_budgets b WHERE 1=1$scope ORDER BY b.budget_year DESC");
        $st->execute($args);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    /** One budget, with its POs (number, title, status, what it counts as and how). */
    public static function get(PDO $conn, ActorContext $ctx, int $id): array
    {
        self::need($conn);
        [$scope, $args] = self::scopeSql($conn, $ctx);
        $st = $conn->prepare(self::select() . " WHERE b.id = ?$scope");
        $st->execute(array_merge([$id], $args));
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) throw new ServiceError('not_found', 'not_found', 'Budget not found.');
        $b = self::shape($r, self::figures($conn, [$id]));
        $b['numbering_values'] = NumberingEngine::valuesFor($conn, self::numberingProfile(), $id);

        $s = PurchaseOrdersService::settings($conn);
        $commit = self::COMMIT_STAGES[$s['budget_commit']] ?? self::COMMIT_STAGES['approved'];
        $q = $conn->prepare("SELECT po.id, po.number, po.title, po.currency, po.direction, " . self::amountSql($s) . " AS amt"
            . (self::hasActual($conn) ? ", " . ($s['budget_counts'] === 'gross' ? 'po.actual_cost' : 'po.actual_net') . " AS actual_cost, po.delivered_date" : ", NULL AS actual_cost, NULL AS delivered_date") . ", st.name AS status_name, st.stage
              FROM purchase_orders po LEFT JOIN purchase_order_statuses st ON st.id = po.status_id
             WHERE po.budget_id = ? ORDER BY po.po_date DESC, po.id DESC");
        $q->execute([$id]);
        $b['purchase_orders'] = array_map(function ($p) use ($commit, $b) {
            $counts = $p['direction'] === 'issued' && $p['currency'] === $b['currency'];
            $spent = $p['delivered_date'] !== null;   // stamped on reaching Delivered (kept when archived)
            $how = !$counts ? 'not_counted' : ($spent ? 'spent' : (in_array($p['stage'], $commit, true) ? 'committed' : 'pending'));
            return ['id' => (int)$p['id'], 'number' => $p['number'] ?: ('PO #' . (int)$p['id']), 'title' => $p['title'],
                    'status' => $p['status_name'], 'amount' => round((float)$p['amt'], 2),
                    'actual_cost' => $p['actual_cost'] !== null ? (float)$p['actual_cost'] : null, 'counts_as' => $how];
        }, $q->fetchAll(PDO::FETCH_ASSOC));
        return $b;
    }

    /**
     * The budgets an issued PO may pick: this company, this currency, switched on, in the
     * budget year of $date (today when empty) - plus $keepId, the one it already has.
     */
    public static function optionsFor(PDO $conn, ?int $tenantId, string $currency, ?string $date, ?int $keepId = null): array
    {
        if (!self::ready($conn)) return [];
        $s = PurchaseOrdersService::settings($conn);
        $year = self::yearOf($date ?: gmdate('Y-m-d'), $s['budget_year_month'], $s['budget_year_day']);
        $st = $conn->prepare(self::select() . " WHERE ((b.tenant_id <=> ? AND b.currency = ? AND b.is_active = 1 AND b.budget_year = ?) OR b.id = ?)
                                                ORDER BY b.code, b.name");
        $st->execute([$tenantId, $currency, $year, (int)$keepId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $fig = self::figures($conn, array_column($rows, 'id'));
        return array_map(function ($r) use ($fig) { return self::shape($r, $fig); }, $rows);
    }

    /**
     * The budget_id a PO save should store - checked - or the one picked for it.
     * Picked for it: an issued PO saved WITHOUT budget_id (REST, workflows) and no budget yet,
     * whose cost centre has exactly one budget it may use.
     *
     * @param array|null $before the PO row before the save
     */
    public static function forPoSave(PDO $conn, array $in, ?array $before, ?int $tenantId, string $direction, string $currency, ?string $date, ?int $costCentre): ?int
    {
        if (!self::ready($conn)) return null;
        $keep = $before && $before['budget_id'] !== null ? (int)$before['budget_id'] : null;
        if ($direction !== 'issued') {
            if (!empty($in['budget_id'])) throw new ServiceError('validation', 'invalid_field', 'Only issued purchase orders count against a budget.');
            return null;
        }
        if (!array_key_exists('budget_id', $in)) {
            if ($keep || !$costCentre) return $keep;
            $mine = array_values(array_filter(self::optionsFor($conn, $tenantId, $currency, $date), function ($b) use ($costCentre) { return $b['cost_centre_id'] === $costCentre && $b['is_active']; }));
            return count($mine) === 1 ? $mine[0]['id'] : null;
        }
        $id = (int)$in['budget_id'];
        if (!$id) return null;
        $st = $conn->prepare("SELECT tenant_id, currency, is_active FROM purchase_order_budgets WHERE id = ?");
        $st->execute([$id]);
        $b = $st->fetch(PDO::FETCH_ASSOC);
        // One in another company reads as unknown, like one that does not exist.
        if (!$b || ($b['tenant_id'] === null ? null : (int)$b['tenant_id']) !== $tenantId) throw new ServiceError('validation', 'invalid_field', 'Choose a budget from the list.');
        if ($b['currency'] !== $currency) throw new ServiceError('validation', 'invalid_field', 'That budget is in ' . $b['currency'] . ' - a purchase order only counts against a budget in its own currency.');
        if (!(int)$b['is_active'] && $id !== $keep) throw new ServiceError('validation', 'invalid_field', 'That budget has been closed. Choose another.');
        return $id;
    }

    // ---------------------------------------------------------------- writing

    /**
     * Adds (id null) or changes a budget. Returns its id.
     *
     * @param array $in name, budget_year, amount, currency, cost_centre_id, owner_analyst_id,
     *                  notes, is_active, numbering [list_id => value_id]
     */
    public static function save(PDO $conn, ActorContext $ctx, array $in, ?int $id = null): int
    {
        self::need($conn);
        $before = null;
        if ($id) {
            self::get($conn, $ctx, $id);   // must see it
            $st = $conn->prepare("SELECT * FROM purchase_order_budgets WHERE id = ?");
            $st->execute([$id]);
            $before = $st->fetch(PDO::FETCH_ASSOC);
        }
        $cur = $before ?: [];
        $get = function (string $k, $default = null) use ($in, $cur) { return array_key_exists($k, $in) ? $in[$k] : ($cur[$k] ?? $default); };
        $tenantId = $before ? ($before['tenant_id'] !== null ? (int)$before['tenant_id'] : null) : getActiveTenantId($conn, $ctx->actorId);

        $name = trim((string)$get('name', ''));
        if ($name === '' || mb_strlen($name) > 150) throw new ServiceError('validation', 'invalid_field', 'A budget needs a name of up to 150 characters.');
        $s = PurchaseOrdersService::settings($conn);
        $year = (int)$get('budget_year', self::yearOf(gmdate('Y-m-d'), $s['budget_year_month'], $s['budget_year_day']));
        if ($year < 2000 || $year > 2200) throw new ServiceError('validation', 'invalid_field', 'Choose the budget year.');
        $rawAmt = str_replace([',', ' '], ['', ''], trim((string)$get('amount', '')));
        if ($rawAmt === '' || !is_numeric($rawAmt) || (float)$rawAmt < 0) throw new ServiceError('validation', 'invalid_field', 'Type the approved amount - a number, zero or more.');
        $amount = round((float)$rawAmt, 2);
        $currency = Money::normalise($get('currency', '')) ?: $s['default_currency'];
        if ($before && $currency !== $before['currency']) {
            $used = $conn->prepare("SELECT COUNT(*) FROM purchase_orders WHERE budget_id = ?");
            $used->execute([$id]);
            if ((int)$used->fetchColumn() > 0) throw new ServiceError('validation', 'invalid_field', 'Purchase orders count against this budget in ' . $before['currency'] . ', so its currency cannot change.');
        }
        $cc = costCentreCheck($conn, (int)$tenantId, $get('cost_centre_id'), $before && $before['cost_centre_id'] !== null ? (int)$before['cost_centre_id'] : null);
        $owner = (int)$get('owner_analyst_id', 0) ?: null;
        if ($owner) {
            $chk = $conn->prepare("SELECT 1 FROM analysts WHERE id = ? AND is_active = 1");
            $chk->execute([$owner]);
            if (!$chk->fetchColumn() && (!$before || (int)$before['owner_analyst_id'] !== $owner)) throw new ServiceError('validation', 'invalid_field', 'Choose the owner from the list.');
        }
        $notes = trim((string)$get('notes', ''));
        $active = array_key_exists('is_active', $in) ? (int)!empty($in['is_active']) : ($before ? (int)$before['is_active'] : 1);

        // The year's dates: stamped from today's setting when made, or when the year changes.
        if (!$before || (int)$before['budget_year'] !== $year) {
            [$startsOn, $endsOn] = self::yearBounds($year, $s['budget_year_month'], $s['budget_year_day']);
        } else {
            [$startsOn, $endsOn] = [$before['starts_on'], $before['ends_on']];
        }
        $row = ['name' => $name, 'budget_year' => $year, 'starts_on' => $startsOn, 'ends_on' => $endsOn, 'amount' => $amount,
                'currency' => $currency, 'cost_centre_id' => $cc, 'owner_analyst_id' => $owner, 'notes' => $notes !== '' ? $notes : null, 'is_active' => $active];

        $pf = self::numberingProfile();
        $conn->beginTransaction();
        try {
            if ($id) {
                $set = implode(', ', array_map(function ($k) { return "$k = ?"; }, array_keys($row)));
                $conn->prepare("UPDATE purchase_order_budgets SET $set WHERE id = ?")->execute(array_merge(array_values($row), [$id]));
            } else {
                $row['tenant_id'] = $tenantId;
                $row['created_by_analyst_id'] = $ctx->actorId ?: null;
                $cols = array_keys($row);
                $conn->prepare("INSERT INTO purchase_order_budgets (" . implode(', ', $cols) . ") VALUES (" . implode(', ', array_fill(0, count($cols), '?')) . ")")
                     ->execute(array_values($row));
                $id = (int)$conn->lastInsertId();
            }
            if (isset($in['numbering']) && is_array($in['numbering'])) NumberingEngine::setValues($conn, $pf, $id, $in['numbering']);
            $conn->commit();
        } catch (Throwable $e) {
            if ($conn->inTransaction()) $conn->rollBack();
            throw $e;
        }
        try {
            NumberingEngine::issueIfReady($conn, $pf, $id);
        } catch (ServiceError $e) {
            // The id it would get exists already (a format without a counter): a NEW budget
            // is not kept half-made; a changed one keeps its values and stays without an id.
            if (!$before) $conn->prepare("DELETE FROM purchase_order_budgets WHERE id = ?")->execute([$id]);
            throw $e;
        }
        return $id;
    }

    /** Deletes a budget no PO uses; one in use is closed instead (untick Open). */
    public static function delete(PDO $conn, ActorContext $ctx, int $id): void
    {
        self::need($conn);
        $b = self::get($conn, $ctx, $id);
        if ($b['purchase_orders']) throw new ServiceError('validation', 'in_use', 'Purchase orders use this budget. Untick Open to close it instead.');
        $conn->prepare("DELETE FROM purchase_order_budgets WHERE id = ?")->execute([$id]);
    }
}
