<?php
/**
 * API: Logistics -> Settings (#554). Couriers' services, purposes and states, each saved under
 * the SAME capability as its tab (logistics/settings/manifest.php) - the only way these are
 * written; the manifest declares no setting_keys, so the generic settings endpoint cannot.
 *
 *   GET  ?action=all                    services, purposes, states, suppliers (the couriers - see
 *                                       LogisticsService::courierSuppliers), supplier types + which are couriers, asset statuses
 *   POST {action: save_service | save_purpose | save_state, item: {...}}  |  {action: save_courier_types, ids: [...]}
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/rbac.php';
require_once '../../includes/service_context.php';
require_once '../../includes/services/logistics.php';

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('logistics');

try {
    $conn = connectToDatabase();
    if (!LogisticsService::ready($conn)) {
        echo json_encode(['success' => false, 'error' => 'Run System -> Database Verification to set up Logistics.', 'code' => 'schema_not_ready']);
        exit;
    }
    $ctx = ActorContext::fromSession($conn);

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $couriers = LogisticsService::courierSuppliers($conn);
        $types = $conn->query("SELECT id, name FROM supplier_types WHERE is_active = 1 ORDER BY display_order, name")->fetchAll(PDO::FETCH_ASSOC);
        $ast = $conn->query("SELECT id, name FROM asset_status_types WHERE is_active = 1 ORDER BY display_order, name")->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['success' => true,
            'services' => LogisticsService::services($conn), 'purposes' => LogisticsService::purposes($conn), 'states' => LogisticsService::states($conn),
            'suppliers' => $couriers['suppliers'], 'suppliers_filtered' => $couriers['filtered'],
            'supplier_types' => array_map(function ($r) { return ['id' => (int)$r['id'], 'name' => $r['name']]; }, $types),
            'courier_type_ids' => LogisticsService::courierTypeIds($conn),
            'asset_statuses' => array_map(function ($r) { return ['id' => (int)$r['id'], 'name' => $r['name']]; }, $ast),
            'meanings' => LogisticsService::MEANINGS, 'directions' => LogisticsService::DIRECTIONS]);
        exit;
    }

    csrfRequireWriteMethod();
    requireModuleWriteJson('logistics');
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $item = (array)($in['item'] ?? []);
    switch ($in['action'] ?? '') {
        case 'save_service':
            requireCapabilityJson(Cap::LOGISTICS_SERVICES, $conn);
            $out = ['id' => LogisticsService::saveService($conn, $ctx, $item)];
            break;
        case 'save_courier_types':
            requireCapabilityJson(Cap::LOGISTICS_SERVICES, $conn);
            $out = ['ids' => LogisticsService::saveCourierTypes($conn, $ctx, (array)($in['ids'] ?? []))];
            break;
        case 'save_purpose':
            requireCapabilityJson(Cap::LOGISTICS_PURPOSES, $conn);
            $out = ['id' => LogisticsService::savePurpose($conn, $ctx, $item)];
            break;
        case 'save_state':
            requireCapabilityJson(Cap::LOGISTICS_STATES, $conn);
            $out = ['id' => LogisticsService::saveState($conn, $ctx, $item)];
            break;
        default:
            throw new ServiceError('validation', 'invalid_field', 'Unknown action.');
    }
    echo json_encode(['success' => true] + $out);
} catch (ServiceError $e) {
    if ($e->kind === 'forbidden') http_response_code(403);
    echo json_encode(['success' => false, 'error' => $e->getMessage(), 'code' => $e->errorCode]);
} catch (Throwable $e) {
    error_log('api/logistics/settings.php: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Something went wrong. Please try again.']);
}
