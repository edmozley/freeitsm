<?php
/**
 * Purchase orders - tax (7.0.0 stage 3, discussion #559 / #533; wiki Purchase-Orders-Design,
 * "Stage 3 - issued POs, budgets and tax").
 *
 * Two things live here:
 *   - the TAX RATES list (Purchase orders -> Settings -> Tax rates): a name and a percent,
 *     one marked as the default. No rows = no tax anywhere - an install that never adds a
 *     rate sees exactly what it saw before stage 3;
 *   - the ONE calculation (split()) that turns an amount as typed into net, tax and gross.
 *     PurchaseOrdersService::save() calls it for the total and for every line, and the
 *     browser (assets/js/purchase-orders.js, taxSplit()) mirrors it only to show a preview.
 *
 * WHAT IS STORED (never worked out again on reading):
 *   purchase_orders  total (= gross, what the PO costs - unchanged meaning), total_net,
 *                    total_tax, tax_rate_id + tax_percent (line items off), prices_include_tax
 *   purchase_order_lines  line_total (quantity x unit price, as typed), line_net, line_tax,
 *                    tax_rate_id + tax_percent
 *
 * TRAP: the percent is COPIED onto the PO and its lines. A rate edited next year (20% ->
 * 22%) must never change what an old PO says it cost - so nothing reads the rates table to
 * show an existing PO's tax; it reads the copy.
 *
 * SEVERAL COMPANIES (Ed, 19 Dec 2026): a rate can be kept to some companies
 * (purchase_order_tax_rate_companies) - UK VAT for the UK company, Irish VAT for the Irish
 * one. No rows = every company, which is all a single-company install ever has.
 *
 * TRAP: prices_include_tax is stamped on the PO when tax is first applied to it, from
 * Settings -> Tax rates -> "Amounts are entered". Changing the setting later changes new
 * POs only: an old PO keeps being edited the way it was typed, or its numbers would shift.
 */

require_once __DIR__ . '/../service_context.php';   // ServiceError

final class PurchaseOrderTax
{
    /** Are the stage 3 tax columns and table there (Database Verification)? */
    public static function ready(PDO $conn): bool
    {
        static $known = null;
        if ($known !== null) return $known;
        try {
            $conn->query("SELECT tax_rate_id, tax_percent, total_net, total_tax, prices_include_tax FROM purchase_orders LIMIT 0");
            $conn->query("SELECT tax_rate_id, tax_percent, line_net, line_tax FROM purchase_order_lines LIMIT 0");
            $conn->query("SELECT id FROM purchase_order_tax_rates LIMIT 0");
            return $known = true;
        } catch (Throwable $e) {
            return $known = false;
        }
    }

    /**
     * Net, tax and gross from an amount as typed.
     *
     * @param float      $amount  what was typed (a total, or quantity x unit price)
     * @param float|null $percent the rate; NULL = no tax (net = gross = amount, tax 0)
     * @param bool       $gross   true when $amount already includes tax
     * @return array{net: float, tax: float, gross: float}
     *
     * Rounded to cents at each step, the way an invoice is: with gross typed, the net is
     * rounded first and the tax is what is left, so net + tax is always exactly the gross
     * that was typed (never a cent out).
     */
    public static function split(float $amount, ?float $percent, bool $gross): array
    {
        $amount = round($amount, 2);
        if ($percent === null || $percent == 0.0) return ['net' => $amount, 'tax' => 0.0, 'gross' => $amount];
        if ($gross) {
            $net = round($amount / (1 + $percent / 100), 2);
            return ['net' => $net, 'tax' => round($amount - $net, 2), 'gross' => $amount];
        }
        $tax = round($amount * $percent / 100, 2);
        return ['net' => $amount, 'tax' => $tax, 'gross' => round($amount + $tax, 2)];
    }

    // ---------------------------------------------------------------- the rates

    /** The rates, in order, with how many POs and lines use each. */
    public static function rates(PDO $conn, bool $activeOnly = false): array
    {
        if (!self::ready($conn)) return [];
        $rows = $conn->query("SELECT r.id, r.name, r.percent, r.is_default, r.display_order, r.is_active,
                                     (SELECT COUNT(*) FROM purchase_orders po WHERE po.tax_rate_id = r.id)
                                   + (SELECT COUNT(*) FROM purchase_order_lines l WHERE l.tax_rate_id = r.id) AS in_use
                                FROM purchase_order_tax_rates r" . ($activeOnly ? " WHERE r.is_active = 1" : "") . "
                               ORDER BY r.display_order, r.name")->fetchAll(PDO::FETCH_ASSOC);
        $companies = self::companiesByRate($conn);
        return array_map(function ($r) use ($companies) {
            return ['id' => (int)$r['id'], 'name' => $r['name'], 'percent' => (float)$r['percent'],
                    'is_default' => (bool)$r['is_default'], 'display_order' => (int)$r['display_order'],
                    'is_active' => (bool)$r['is_active'], 'in_use' => (int)$r['in_use'],
                    'companies' => $companies[(int)$r['id']] ?? []];   // [] = every company
        }, $rows);
    }

    /** rate id => [tenant ids] for the rates kept to some companies (none at all on most installs). */
    private static function companiesByRate(PDO $conn): array
    {
        $out = [];
        try {
            foreach ($conn->query("SELECT rate_id, tenant_id FROM purchase_order_tax_rate_companies")->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['rate_id']][] = (int)$r['tenant_id'];
        } catch (Throwable $e) { /* before Database Verification: every rate is for every company */ }
        return $out;
    }

    /** id => percent for every rate (retired ones too - an old PO may still carry one). */
    public static function percentMap(PDO $conn): array
    {
        if (!self::ready($conn)) return [];
        $out = [];
        $companies = self::companiesByRate($conn);
        foreach ($conn->query("SELECT id, percent, is_active FROM purchase_order_tax_rates")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int)$r['id']] = ['percent' => (float)$r['percent'], 'active' => (bool)$r['is_active'], 'companies' => $companies[(int)$r['id']] ?? []];
        }
        return $out;
    }

    /** Is any rate in use (set up and switched on)? No = the screens show no tax at all. */
    public static function inUse(PDO $conn): bool
    {
        if (!self::ready($conn)) return false;
        return (bool)$conn->query("SELECT 1 FROM purchase_order_tax_rates WHERE is_active = 1 LIMIT 1")->fetchColumn();
    }

    public static function saveRate(PDO $conn, array $in, ?int $id = null): int
    {
        if (!self::ready($conn)) throw new ServiceError('validation', 'not_ready', 'Run System -> Database Verification first.');
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 80) throw new ServiceError('validation', 'invalid_field', 'A tax rate needs a name of up to 80 characters.');
        $raw = str_replace(',', '.', trim((string)($in['percent'] ?? '')));
        if ($raw === '' || !is_numeric($raw)) throw new ServiceError('validation', 'invalid_field', 'Type the rate as a number, such as 20 or 5.5.');
        $percent = round((float)$raw, 3);
        if ($percent < 0 || $percent > 100) throw new ServiceError('validation', 'invalid_field', 'A tax rate is between 0 and 100 percent.');
        $active = array_key_exists('is_active', $in) ? (int)!empty($in['is_active']) : 1;
        $default = !empty($in['is_default']) && $active ? 1 : 0;

        $conn->beginTransaction();
        try {
            if ($default) $conn->exec("UPDATE purchase_order_tax_rates SET is_default = 0");
            if ($id) {
                $conn->prepare("UPDATE purchase_order_tax_rates SET name = ?, percent = ?, is_active = ?, is_default = ? WHERE id = ?")
                     ->execute([$name, $percent, $active, $default, $id]);
            } else {
                $order = (int)$conn->query("SELECT COALESCE(MAX(display_order), 0) + 10 FROM purchase_order_tax_rates")->fetchColumn();
                $conn->prepare("INSERT INTO purchase_order_tax_rates (name, percent, is_default, display_order, is_active) VALUES (?, ?, ?, ?, ?)")
                     ->execute([$name, $percent, $default, $order, $active]);
                $id = (int)$conn->lastInsertId();
            }
            // Several companies: the ones that use it (none ticked = every company).
            if (array_key_exists('companies', $in) && is_array($in['companies'])) {
                $ids = array_values(array_unique(array_filter(array_map('intval', $in['companies']))));
                if ($ids) {
                    $chk = $conn->query("SELECT id FROM tenants WHERE id IN (" . implode(',', $ids) . ")")->fetchAll(PDO::FETCH_COLUMN);
                    if (count($chk) !== count($ids)) throw new ServiceError('validation', 'invalid_field', 'Choose companies from the list.');
                }
                $conn->prepare("DELETE FROM purchase_order_tax_rate_companies WHERE rate_id = ?")->execute([$id]);
                $ins = $conn->prepare("INSERT INTO purchase_order_tax_rate_companies (rate_id, tenant_id) VALUES (?, ?)");
                foreach ($ids as $t) $ins->execute([$id, $t]);
            }
            $conn->commit();
        } catch (Throwable $e) {
            if ($conn->inTransaction()) $conn->rollBack();
            throw $e;
        }
        return $id;
    }

    /** Delete a rate nothing uses; one in use is retired instead (untick In use). */
    public static function deleteRate(PDO $conn, int $id): void
    {
        foreach (self::rates($conn) as $r) {
            if ($r['id'] === $id && $r['in_use'] > 0) {
                throw new ServiceError('validation', 'in_use', 'Purchase orders use this rate. Untick In use to retire it instead.');
            }
        }
        $conn->prepare("DELETE FROM purchase_order_tax_rates WHERE id = ?")->execute([$id]);
    }

    public static function moveRate(PDO $conn, int $id, int $dir): void
    {
        $ids = array_column(self::rates($conn), 'id');
        $i = array_search($id, $ids, true);
        $j = $i === false ? false : $i + ($dir < 0 ? -1 : 1);
        if ($i === false || $j < 0 || $j >= count($ids)) return;
        [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
        $st = $conn->prepare("UPDATE purchase_order_tax_rates SET display_order = ? WHERE id = ?");
        foreach ($ids as $k => $rid) $st->execute([($k + 1) * 10, $rid]);
    }

    /**
     * A rate id a PO or line may be given: it exists, and is switched on unless it is the
     * one the record already has (a retired rate stays on the POs that used it).
     * Returns its percent, or NULL for "no tax".
     */
    public static function checkRate(array $map, $rateId, $keepId = null, ?int $tenantId = null): ?float
    {
        $rateId = (int)$rateId;
        if (!$rateId) return null;
        if (!isset($map[$rateId])) throw new ServiceError('validation', 'invalid_field', 'Choose a tax rate from the list.');
        $kept = $rateId === (int)$keepId;
        if (!$map[$rateId]['active'] && !$kept) throw new ServiceError('validation', 'invalid_field', 'That tax rate has been retired. Choose another.');
        // Several companies: a rate kept to some companies is not offered to the others.
        if (!$kept && $tenantId !== null && !empty($map[$rateId]['companies']) && !in_array($tenantId, $map[$rateId]['companies'], true)) {
            throw new ServiceError('validation', 'invalid_field', 'That tax rate is not used by this purchase order\'s company. Choose another.');
        }
        return $map[$rateId]['percent'];
    }
}
