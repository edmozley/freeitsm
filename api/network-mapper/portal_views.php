<?php
/**
 * API Endpoint: a map's portal views (discussion #503 - stage 3 of Network-Mapper-Viewing-Design).
 *
 *   GET  ?diagram_id=N                          the Portal dialog: views, companies, People groups,
 *                                               pages and layers, the CMDB classes and their properties
 *   POST {action:'save', diagram_id, view:{id?, name, is_everyone, companies[], groups[], layers[], hover{props, linked}}}
 *   POST {action:'delete', id}
 *
 * Every rule lives in NetworkPortalService (includes/services/network_portal.php). Reading needs
 * Network Mapper; every POST is a write (Read only is refused, here and in the service).
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/services/network_portal.php';

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}

requireModuleAccessJson('network-mapper');

try {
    $conn = connectToDatabase();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method === 'GET') {
        echo json_encode(['success' => true] + NetworkPortalService::options($conn, ActorContext::fromSession($conn), (int)($_GET['diagram_id'] ?? 0)));
        exit;
    }
    if ($method !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Unknown action']);
        exit;
    }
    // Every POST below is a write. Discussion #503: a Read only analyst is refused here.
    requireModuleWriteJson('network-mapper');
    $data = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = (string)($data['action'] ?? '');
    $ctx = ActorContext::fromSession($conn);
    if ($action === 'save') {
        $id = NetworkPortalService::saveView($conn, $ctx, (int)($data['diagram_id'] ?? 0), is_array($data['view'] ?? null) ? $data['view'] : []);
        echo json_encode(['success' => true, 'id' => $id]);
    } elseif ($action === 'delete') {
        NetworkPortalService::deleteView($conn, $ctx, (int)($data['id'] ?? 0));
        echo json_encode(['success' => true]);
    } else {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Unknown action']);
    }
} catch (ServiceError $e) {
    http_response_code(serviceErrorHttpStatus($e->kind));
    echo json_encode(['success' => false, 'error' => $e->getMessage(), 'code' => $e->errorCode]);
} catch (Throwable $e) {
    error_log('api/network-mapper/portal_views.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Something went wrong. Please try again.']);
}
