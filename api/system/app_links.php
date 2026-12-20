<?php
/**
 * API: the app launcher's Links (GH #591) - System -> Links.
 *
 * GET   this company's links, the built-in icons, the colours (with their gradients) and the roles
 * POST  {action: save, id?, name, url, icon, colour, roles[]} | {action: delete, id} | {action: order, ids[]}
 *
 * For the company the administrator is working in (the company switcher), like other per-company
 * settings. Every rule lives in includes/app_links.php. Gated on System administrators like every
 * other System endpoint.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/admin_api_guard.php';
require_once '../../includes/functions.php';
require_once '../../includes/app_links.php';
header('Content-Type: application/json');

try {
    $conn = connectToDatabase();
    $analystId = (int)$_SESSION['analyst_id'];
    $tenantId = getActiveTenantId($conn, $analystId);

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $colours = [];
        foreach (array_keys(APP_LINK_COLOURS) as $k) $colours[] = ['key' => $k, 'gradient' => appLinkGradient($k)];
        $roles = $conn->query("SELECT id, name FROM rbac_roles WHERE is_active = 1 ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['success' => true, 'ready' => appLinksReady($conn), 'links' => appLinksForCompany($conn, $tenantId),
                          'icons' => APP_LINK_ICONS, 'colours' => $colours, 'roles' => $roles,
                          'company' => isMultiTenant($conn) ? (getTenantById($conn, $tenantId)['name'] ?? null) : null]);
        exit;
    }

    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    switch ((string)($in['action'] ?? '')) {
        case 'save':
            $id = appLinkSave($conn, $analystId, $tenantId, $in);
            echo json_encode(['success' => true, 'id' => $id, 'links' => appLinksForCompany($conn, $tenantId)]);
            break;
        case 'delete':
            appLinkDelete($conn, $tenantId, (int)($in['id'] ?? 0));
            echo json_encode(['success' => true, 'links' => appLinksForCompany($conn, $tenantId)]);
            break;
        case 'order':
            appLinkOrder($conn, $tenantId, is_array($in['ids'] ?? null) ? $in['ids'] : []);
            echo json_encode(['success' => true, 'links' => appLinksForCompany($conn, $tenantId)]);
            break;
        default:
            echo json_encode(['success' => false, 'error' => 'Unknown action']);
    }
} catch (ServiceError $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('api/system/app_links: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'The links could not be saved']);
}
