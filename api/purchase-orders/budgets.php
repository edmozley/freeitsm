<?php
/**
 * API: Purchase orders -> Budgets (7.0.0 stage 3, discussion #533) - the screens' endpoint.
 *
 * GET  action=list&year&q | get&id | lookups
 *      action=options&tenant_id&currency&date&keep (the budgets a PO form may offer)
 * POST action=save (id?) | delete&id - Cap::PURCHASE_ORDERS_BUDGETS
 *
 * Seeing budgets is module access; adding, changing and deleting them is
 * Cap::PURCHASE_ORDERS_BUDGETS. Everything is checked again in PurchaseOrderBudgets
 * (includes/services/purchase_order_budgets.php) - this file only translates.
 *
 * @wiki Purchase-Orders-Developer-Guide
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/rbac.php';
require_once '../../includes/services/purchase_orders.php';

$in = $_POST;
if (empty($in) && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($raw = file_get_contents('php://input'))) $in = json_decode($raw, true) ?: [];
$action = (string)($_GET['action'] ?? $in['action'] ?? '');
header('Content-Type: application/json');
if (!isset($_SESSION['analyst_id'])) { echo json_encode(['success' => false, 'error' => 'Not authenticated']); exit; }
requireModuleAccessJson('purchase-orders');

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$analystId = (int)$_SESSION['analyst_id'];
$ctx = ActorContext::fromSession($conn);
$ok = function (array $data = []) { echo json_encode(['success' => true] + $data); exit; };
$canManage = function () use ($conn, $analystId) { return analystHasCapability($conn, $analystId, Cap::PURCHASE_ORDERS_BUDGETS); };

try {
    if (!PurchaseOrderBudgets::ready($conn)) throw new ServiceError('validation', 'not_ready', 'Run System -> Database Verification to switch budgets on.');
    switch ($action) {
        case 'list':
            $ok(['items' => PurchaseOrderBudgets::list($conn, $ctx, $_GET), 'years' => PurchaseOrderBudgets::years($conn, $ctx), 'can_manage' => $canManage()]);
        case 'get':
            $ok(['budget' => PurchaseOrderBudgets::get($conn, $ctx, (int)($_GET['id'] ?? 0)), 'can_manage' => $canManage()]);
        case 'lookups':
            $s = PurchaseOrdersService::settings($conn);
            $pf = PurchaseOrderBudgets::numberingProfile();
            $owners = $conn->query("SELECT id, full_name FROM analysts WHERE is_active = 1 ORDER BY full_name")->fetchAll(PDO::FETCH_ASSOC);
            $ok([
                'settings' => $s,
                'this_year' => PurchaseOrderBudgets::yearOf(gmdate('Y-m-d'), $s['budget_year_month'], $s['budget_year_day']),
                'currencies' => Money::favourites(),
                'company_id' => getActiveTenantId($conn, $analystId),
                'owners' => array_map(function ($o) { return ['id' => (int)$o['id'], 'name' => $o['full_name']]; }, $owners),
                'numbering_lists' => NumberingEngine::lists($conn, $pf, true),
                'numbering_format_lists' => NumberingEngine::formatLists(NumberingEngine::config($conn, $pf)['parts']),
                'can_manage' => $canManage(),
            ]);
        case 'options':
            // The PO form (an issued PO): this company, this currency, the budget year of its date.
            $tid = (int)($_GET['tenant_id'] ?? 0) ?: getActiveTenantId($conn, $analystId);
            if ($tid && !analystCanAccessTenant($conn, $analystId, $tid)) throw new ServiceError('not_found', 'not_found', 'Company not found.');
            $date = (string)($_GET['date'] ?? '');
            if ($date !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $date = '';
            $ok(['items' => PurchaseOrderBudgets::optionsFor($conn, $tid ?: null, Money::normalise($_GET['currency'] ?? '') ?: PurchaseOrdersService::settings($conn)['default_currency'],
                                                             $date ?: null, (int)($_GET['keep'] ?? 0) ?: null)]);

        case 'save':
            csrfRequireWriteMethod();
            requireCapabilityJson(Cap::PURCHASE_ORDERS_BUDGETS, $conn);
            $id = PurchaseOrderBudgets::save($conn, $ctx, $in, (int)($in['id'] ?? 0) ?: null);
            $ok(['id' => $id, 'budget' => PurchaseOrderBudgets::get($conn, $ctx, $id)]);
        case 'delete':
            csrfRequireWriteMethod();
            requireCapabilityJson(Cap::PURCHASE_ORDERS_BUDGETS, $conn);
            PurchaseOrderBudgets::delete($conn, $ctx, (int)($in['id'] ?? 0));
            $ok();
    }
    echo json_encode(['success' => false, 'error' => 'Unknown action']);
} catch (ServiceError $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('purchase order budgets: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Something went wrong. It has been logged.']);
}
