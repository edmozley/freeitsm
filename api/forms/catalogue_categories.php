<?php
/**
 * API: the portal catalogue's categories (#628) - Forms -> Settings -> Catalogue categories.
 * Thin adapter over CatalogueCategoriesService.
 *
 *   GET                                            every category (in use or not), in order, with counts
 *   POST {action: save, item: {id?, name, is_active}}
 *   POST {action: move, id, dir: -1|1}
 *
 * Reading the list needs only the module (the form editor and the catalogue items dialog offer
 * the categories); changing them needs Cap::FORMS_CATALOGUE, the tab's capability.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/rbac.php';
require_once '../../includes/service_context.php';
require_once '../../includes/services/catalogue_categories.php';

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('forms');

try {
    $conn = connectToDatabase();
    if (!CatalogueCategoriesService::ready($conn)) {
        echo json_encode(['success' => false, 'error' => 'Run System -> Database Verification to set up catalogue categories.', 'code' => 'schema_not_ready']);
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        echo json_encode(['success' => true, 'categories' => CatalogueCategoriesService::all($conn)]);
        exit;
    }
    csrfRequireWriteMethod();
    requireModuleWriteJson('forms');
    requireCapabilityJson(Cap::FORMS_CATALOGUE, $conn);
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    switch ($in['action'] ?? '') {
        case 'save':
            $out = ['id' => CatalogueCategoriesService::save($conn, ActorContext::fromSession($conn), (array)($in['item'] ?? []))];
            break;
        case 'move':
            CatalogueCategoriesService::move($conn, (int)($in['id'] ?? 0), (int)($in['dir'] ?? 1));
            $out = [];
            break;
        default:
            throw new ServiceError('validation', 'invalid_field', 'Unknown action.');
    }
    echo json_encode(['success' => true] + $out + ['categories' => CatalogueCategoriesService::all($conn)]);
} catch (ServiceError $e) {
    http_response_code(serviceErrorHttpStatus($e->kind));
    echo json_encode(['success' => false, 'error' => $e->getMessage(), 'code' => $e->errorCode]);
} catch (Throwable $e) {
    error_log('api/forms/catalogue_categories.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Something went wrong. Please try again.']);
}
