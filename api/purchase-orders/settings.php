<?php
/**
 * API: Purchase orders -> Settings (6.10.0, discussion #559).
 *
 * Each tab is its own permission (purchase-orders/settings/manifest.php), checked here for
 * reading and writing alike. Every value is validated by PurchaseOrdersService or the
 * shared NumberingEngine - the manifest declares no setting_keys, so this is the only way in.
 *
 * GET  view=general | numbering | statuses
 * POST action=save_general | save_numbering | add_list | add_value | delete_list | delete_value
 *      | save_status | delete_status
 *
 * @wiki Purchase-Orders-Developer-Guide
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/rbac.php';
require_once '../../includes/services/purchase_orders.php';

header('Content-Type: application/json');
if (!isset($_SESSION['analyst_id'])) { echo json_encode(['success' => false, 'error' => 'Not authenticated']); exit; }
requireModuleAccessJson('purchase-orders');

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pf = PurchaseOrdersService::numberingProfile();
$ok = function (array $data = []) { echo json_encode(['success' => true] + $data); exit; };
$numberingView = function () use ($conn, $pf) {
    $cfg = NumberingEngine::config($conn, $pf, true);
    return ['config' => $cfg, 'example' => NumberingEngine::example($conn, $pf, $cfg), 'lists' => NumberingEngine::lists($conn, $pf),
            'separators' => array_keys(NumberingEngine::SEPARATORS), 'settings' => PurchaseOrdersService::settings($conn)];
};

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        switch ((string)($_GET['view'] ?? '')) {
            case 'general':
                requireCapabilityJson(Cap::PURCHASE_ORDERS_GENERAL, $conn);
                $ok(['settings' => PurchaseOrdersService::settings($conn), 'currencies' => Money::favourites()]);
            case 'numbering':
                requireCapabilityJson(Cap::PURCHASE_ORDERS_NUMBERING, $conn);
                $ok($numberingView());
            case 'statuses':
                requireCapabilityJson(Cap::PURCHASE_ORDERS_STATUSES, $conn);
                $ok(['statuses' => PurchaseOrdersService::statuses($conn), 'stages' => PurchaseOrdersService::STAGES]);
        }
        echo json_encode(['success' => false, 'error' => 'Unknown view']);
        exit;
    }

    csrfRequireWriteMethod();
    $in = $_POST;
    if (empty($in) && ($raw = file_get_contents('php://input'))) $in = json_decode($raw, true) ?: [];
    switch ((string)($in['action'] ?? '')) {
        case 'save_general':
            requireCapabilityJson(Cap::PURCHASE_ORDERS_GENERAL, $conn);
            $ok(['settings' => PurchaseOrdersService::saveSettings($conn, $in)]);

        case 'save_numbering':
            requireCapabilityJson(Cap::PURCHASE_ORDERS_NUMBERING, $conn);
            $parts = is_string($in['parts'] ?? null) ? json_decode($in['parts'], true) : ($in['parts'] ?? null);
            $reset = ($in['reset'] ?? 'yearly') === 'never' ? 'never' : 'yearly';
            try {
                $clean = NumberingEngine::validate($conn, $pf, $parts, $reset);
            } catch (InvalidArgumentException $e) {
                throw new ServiceError('validation', 'invalid_field', $e->getMessage());
            }
            $sep = (string)($in['separator'] ?? '-');
            if (!array_key_exists($sep, NumberingEngine::SEPARATORS)) throw new ServiceError('validation', 'invalid_field', 'Choose a separator from the list.');
            PurchaseOrdersService::writeSettings($conn, [
                'po_number_enabled'   => '1',
                'po_number_format'    => json_encode($clean),
                'po_number_separator' => $sep,
                'po_number_reset'     => $reset,
                'po_number_year'      => ($in['year'] ?? 'issued') === 'start' ? 'start' : 'issued',
            ]);
            $ok($numberingView());

        case 'add_list':
            requireCapabilityJson(Cap::PURCHASE_ORDERS_NUMBERING, $conn);
            $name = trim((string)($in['name'] ?? ''));
            if ($name === '' || mb_strlen($name) > 60) throw new ServiceError('validation', 'invalid_field', 'A list needs a name of up to 60 characters.');
            $conn->prepare("INSERT INTO purchase_order_number_lists (name, display_order) VALUES (?, (SELECT o FROM (SELECT COALESCE(MAX(display_order), 0) + 10 AS o FROM purchase_order_number_lists) x))")->execute([$name]);
            $ok($numberingView());
        case 'add_value':
            requireCapabilityJson(Cap::PURCHASE_ORDERS_NUMBERING, $conn);
            $code = strtoupper(trim((string)($in['code'] ?? '')));
            if (!preg_match('/^[A-Z0-9_.\-]{1,20}$/', $code)) throw new ServiceError('validation', 'invalid_field', 'A code is 1 to 20 letters, numbers, dots, hyphens or underscores.');
            $listId = (int)($in['list_id'] ?? 0);
            $chk = $conn->prepare("SELECT 1 FROM purchase_order_number_lists WHERE id = ?");
            $chk->execute([$listId]);
            if (!$chk->fetchColumn()) throw new ServiceError('validation', 'invalid_field', 'That list no longer exists.');
            $conn->prepare("INSERT INTO purchase_order_number_list_values (list_id, code, label) VALUES (?, ?, ?)")
                 ->execute([$listId, $code, mb_substr(trim((string)($in['label'] ?? '')), 0, 100) ?: null]);
            $ok($numberingView());
        case 'delete_list':
            requireCapabilityJson(Cap::PURCHASE_ORDERS_NUMBERING, $conn);
            $listId = (int)($in['list_id'] ?? 0);
            if (in_array($listId, NumberingEngine::formatLists(NumberingEngine::config($conn, $pf, true)['parts']), true)) {
                throw new ServiceError('conflict', 'in_use', 'Take the list out of the number format first.');
            }
            $conn->prepare("DELETE FROM purchase_order_number_lists WHERE id = ?")->execute([$listId]);
            $ok($numberingView());
        case 'delete_value':
            requireCapabilityJson(Cap::PURCHASE_ORDERS_NUMBERING, $conn);
            $valueId = (int)($in['value_id'] ?? 0);
            $chk = $conn->prepare("SELECT COUNT(*) FROM purchase_order_number_values WHERE value_id = ?");
            $chk->execute([$valueId]);
            if ((int)$chk->fetchColumn() > 0) {
                // In use on a numbered PO: switched off, never deleted - the numbers quote it.
                $conn->prepare("UPDATE purchase_order_number_list_values SET is_active = 0 WHERE id = ?")->execute([$valueId]);
            } else {
                $conn->prepare("DELETE FROM purchase_order_number_list_values WHERE id = ?")->execute([$valueId]);
            }
            $ok($numberingView());

        case 'save_status':
            requireCapabilityJson(Cap::PURCHASE_ORDERS_STATUSES, $conn);
            PurchaseOrdersService::saveStatus($conn, $in, (int)($in['id'] ?? 0) ?: null);
            $ok(['statuses' => PurchaseOrdersService::statuses($conn)]);
        case 'delete_status':
            requireCapabilityJson(Cap::PURCHASE_ORDERS_STATUSES, $conn);
            PurchaseOrdersService::deleteStatus($conn, (int)($in['id'] ?? 0));
            $ok(['statuses' => PurchaseOrdersService::statuses($conn)]);
    }
    echo json_encode(['success' => false, 'error' => 'Unknown action']);
} catch (ServiceError $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('purchase orders settings: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Something went wrong. It has been logged.']);
}
