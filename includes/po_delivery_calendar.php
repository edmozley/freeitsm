<?php
/**
 * Purchase order expected deliveries -> the Calendar (7.0.0, PO stage 2, discussion #559).
 *
 * The same shape as includes/software_licence_calendar.php and asset_warranty_calendar.php:
 * calendar_events.source marks the entries this generator owns, so it clears and rewrites
 * ONLY its own ('po_delivery'), never anything a person typed.
 *
 * ⚠️ OFF BY DEFAULT (Purchase orders -> Settings -> General, po_calendar_deliveries; decided
 * with Ed on 19 Dec 2026). Calendar entries have no company and no module gate: everybody
 * who can open the Calendar sees them, including people without Purchase orders. So the
 * entry says only the PO's number and the other party - never its title or total - and a
 * team turns it on only if that is fine for them.
 *
 * Which POs: those with an expected delivery date that are still live - not rejected and
 * not archived. Rewritten after a PO is saved or its approval changes, and when the
 * setting changes.
 *
 * @wiki Purchase-Orders-Approvals-Developer-Guide
 */
require_once __DIR__ . '/asset_warranty_calendar.php';   // awcColumnExists

if (!function_exists('syncPurchaseOrderCalendar')) {
    /**
     * @return array{success:bool, synced?:int, error?:string}
     */
    function syncPurchaseOrderCalendar(PDO $conn): array
    {
        // Nothing at all while the Calendar is switched off - not even the clear-out (GH #217).
        if (function_exists('moduleIsEnabled') && !moduleIsEnabled($conn, 'calendar')) return ['success' => true, 'synced' => 0];
        try {
            if (!awcColumnExists($conn, 'calendar_events', 'source') || !awcColumnExists($conn, 'purchase_orders', 'expected_delivery_date')) {
                return ['success' => false, 'error' => 'Schema not ready'];
            }
            $conn->exec("DELETE FROM calendar_events WHERE source = 'po_delivery'");
            require_once __DIR__ . '/services/purchase_orders.php';
            $on = PurchaseOrdersService::settings($conn)['calendar_deliveries'];
            if (!$on || (function_exists('moduleIsEnabled') && !moduleIsEnabled($conn, 'purchase-orders'))) return ['success' => true, 'synced' => 0];

            // 7.0.0 stage 3: a delivered PO has arrived - off the Calendar, like rejected and archived.
            $rows = $conn->query(
                "SELECT po.id, po.number, po.expected_delivery_date, po.party_type, po.party_name,
                        COALESCE(NULLIF(sp.trading_name, ''), sp.legal_name) AS supplier, ct.name AS customer
                   FROM purchase_orders po
                   LEFT JOIN purchase_order_statuses s ON s.id = po.status_id
                   LEFT JOIN suppliers sp ON sp.id = po.supplier_id
                   LEFT JOIN tenants ct ON ct.id = po.customer_tenant_id
                  WHERE po.expected_delivery_date IS NOT NULL
                    AND (s.stage IS NULL OR s.stage NOT IN ('rejected', 'delivered', 'closed', 'archived'))"
            )->fetchAll(PDO::FETCH_ASSOC);
            if (!$rows) return ['success' => true, 'synced' => 0];

            $category = pocEnsureCategory($conn);
            $ins = $conn->prepare(
                "INSERT INTO calendar_events (title, description, category_id, start_datetime, end_datetime, all_day, created_by, source)
                 VALUES (?, ?, ?, ?, ?, 1, 0, 'po_delivery')"
            );
            $n = 0;
            foreach ($rows as $r) {
                $party = $r['party_type'] === 'supplier' ? $r['supplier'] : ($r['party_type'] === 'customer' ? $r['customer'] : $r['party_name']);
                $number = (string)$r['number'] !== '' ? (string)$r['number'] : ('PO #' . (int)$r['id']);
                $day = substr((string)$r['expected_delivery_date'], 0, 10) . ' 00:00:00';
                // TRAP: number and other party only - the Calendar is open to people without
                // Purchase orders, so the title, lines and total stay in the module.
                $ins->execute([
                    'Delivery due: ' . $number . ($party ? ' (' . $party . ')' : ''),
                    'Expected delivery for purchase order ' . $number . '. Change the date on the purchase order.',
                    $category, $day, $day,
                ]);
                $n++;
            }
            return ['success' => true, 'synced' => $n];
        } catch (Throwable $e) {
            error_log('purchase order calendar: ' . $e->getMessage());
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /** The "Purchase order deliveries" calendar category, made on first use. */
    function pocEnsureCategory(PDO $conn): ?int
    {
        $sel = $conn->prepare("SELECT id FROM calendar_categories WHERE name = ? LIMIT 1");
        $sel->execute(['Purchase order deliveries']);
        $id = $sel->fetchColumn();
        if ($id) return (int)$id;
        try {
            $conn->prepare("INSERT INTO calendar_categories (name, color, is_active) VALUES (?, ?, 1)")->execute(['Purchase order deliveries', '#065f46']);   // the module colour
            return (int)$conn->lastInsertId();
        } catch (Throwable $e) {
            return null;   // uncategorised rather than failing
        }
    }
}
