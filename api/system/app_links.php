<?php
/**
 * API: the app launcher's Links (GH #591) - System -> Links.
 *
 * GET   this company's links, the built-in icons, the colours (with their gradients) and the roles
 * POST  {action: save, id?, name, url, icon, colour, roles[], group_id?, description?, audience?, locations[]?, departments[]?}
 *       | {action: delete, id} | {action: order, ids[]}
 *       | {action: group_save, id?, name} | {action: group_delete, id} | {action: group_order, ids[]}   (discussion #599)
 *       | {action: group_editors, id, editors[]} | {action: personal, on}                                (stage 2)
 * GET ?history=1  the latest changes to this company's links and groups, and who made them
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

    if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['history'])) {
        echo json_encode(['success' => true, 'history' => appLinkHistory($conn, $tenantId)]);
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $colours = [];
        foreach (array_keys(APP_LINK_COLOURS) as $k) $colours[] = ['key' => $k, 'gradient' => appLinkGradient($k)];
        $roles = $conn->query("SELECT id, name FROM rbac_roles WHERE is_active = 1 ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
        // Discussion #599: groups, and what a portal link can be aimed at (this company's locations,
        // the departments recorded on its people).
        $grouped = appLinksGroupsReady($conn);
        $locations = [];
        if ($grouped) {
            require_once '../../includes/record_locations.php';
            try { $locations = recordLocationOptions($conn, $tenantId); } catch (Throwable $e) { $locations = []; }
        }
        echo json_encode(['success' => true, 'ready' => appLinksReady($conn), 'links' => appLinksForCompany($conn, $tenantId),
                          'grouped' => $grouped, 'groups' => appLinkGroupsForCompany($conn, $tenantId),
                          'locations' => $locations, 'departments' => $grouped ? appLinkDepartmentsInUse($conn, $tenantId) : [],
                          'icons' => APP_LINK_ICONS, 'colours' => $colours, 'roles' => $roles,
                          // Stage 2: My links on or off, each group's editors, and who can be one.
                          'stage2' => appLinksPersonalReady($conn), 'personal_on' => appLinksPersonalOn($conn),
                          'editors' => (object)appLinkGroupEditors($conn, $tenantId),
                          'analysts' => appLinksPersonalReady($conn) ? $conn->query("SELECT id, full_name AS name FROM analysts WHERE is_active = 1 ORDER BY full_name")->fetchAll(PDO::FETCH_ASSOC) : [],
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
            appLinkDelete($conn, $tenantId, (int)($in['id'] ?? 0), $analystId);
            echo json_encode(['success' => true, 'links' => appLinksForCompany($conn, $tenantId)]);
            break;
        case 'order':
            appLinkOrder($conn, $tenantId, is_array($in['ids'] ?? null) ? $in['ids'] : [], $analystId);
            echo json_encode(['success' => true, 'links' => appLinksForCompany($conn, $tenantId)]);
            break;
        case 'group_save':
            $gid = appLinkGroupSave($conn, $analystId, $tenantId, $in);
            echo json_encode(['success' => true, 'id' => $gid, 'groups' => appLinkGroupsForCompany($conn, $tenantId), 'links' => appLinksForCompany($conn, $tenantId)]);
            break;
        case 'group_delete':
            appLinkGroupDelete($conn, $tenantId, (int)($in['id'] ?? 0), $analystId);
            echo json_encode(['success' => true, 'groups' => appLinkGroupsForCompany($conn, $tenantId), 'links' => appLinksForCompany($conn, $tenantId)]);
            break;
        case 'group_order':
            appLinkGroupOrder($conn, $tenantId, is_array($in['ids'] ?? null) ? $in['ids'] : [], $analystId);
            echo json_encode(['success' => true, 'groups' => appLinkGroupsForCompany($conn, $tenantId), 'links' => appLinksForCompany($conn, $tenantId)]);
            break;
        case 'group_editors':
            appLinkGroupEditorsSet($conn, $analystId, $tenantId, (int)($in['id'] ?? 0), is_array($in['editors'] ?? null) ? $in['editors'] : []);
            echo json_encode(['success' => true, 'editors' => (object)appLinkGroupEditors($conn, $tenantId)]);
            break;
        case 'personal':
            if (!appLinksPersonalReady($conn)) throw new ServiceError('validation', 'invalid_field', 'Run Database Verification first.');
            appLinksPersonalSet($conn, !empty($in['on']));
            echo json_encode(['success' => true, 'personal_on' => appLinksPersonalOn($conn)]);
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
