<?php
/**
 * API Endpoint: Save an asset location (create or update) — multi-tenancy aware.
 *
 * A location is one node in an arbitrary-depth tree, and locations are PER
 * COMPANY (a client's sites are its own). A save in the Default context is the
 * Default company's (tenant_id NULL); a save in a client company's context is
 * that company's own. A node's parent must belong to the same company, or be
 * shared. Re-parenting rejects cycles (a node can't sit inside its own subtree).
 *
 * 2.6.0 SHARED locations (`is_shared`): every company can pick one. The rules
 * are in includes/asset_locations.php; AssetLocationsService
 * (includes/services/asset_locations.php) enforces them for this screen and REST.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/rbac.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/asset_locations.php';
require_once '../../includes/services/asset_locations.php';   // the rules, shared with the REST API

// Changes data: never on a GET, which a link on another site can send (csrf.php).
csrfRequireWriteMethod();

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}

// GH #311: an administrator (System -> Locations), or Assets plus the assets.locations
// permission (Assets -> Settings -> Locations) - see includes/asset_locations.php.
locationsRequireAccessJson(true);

try {
    $data = json_decode(file_get_contents('php://input'), true);
    if (!is_array($data)) $data = [];

    $id = !empty($data['id']) ? (int)$data['id'] : null;
    $conn = connectToDatabase();
    $analystId = (int)$_SESSION['analyst_id'];

    // The company this screen is acting for, and whether this person may share.
    // Every rule is in AssetLocationsService (also used by the REST API).
    // TRAP: the screen sends all four fields every time, and an unticked "Shared"
    // means unshare - so is_shared is always passed, never left out.
    $in = [
        'name'          => $data['name'] ?? '',
        'parent_id'     => (isset($data['parent_id']) && $data['parent_id'] !== '') ? (int)$data['parent_id'] : null,
        'display_order' => isset($data['display_order']) ? (int)$data['display_order'] : 0,
        'is_shared'     => !empty($data['is_shared']),
    ];
    $savedId = AssetLocationsService::save($conn, $in, $id, getActiveTenantId($conn, $analystId),
        analystHasAllTenantAccess($conn, $analystId));
    echo json_encode(['success' => true, 'id' => $savedId]);

} catch (ServiceError $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
