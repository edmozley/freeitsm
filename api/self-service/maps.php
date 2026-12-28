<?php
/**
 * API: network maps on the self-service portal (discussion #503 - stage 3 of the wiki page
 * Network-Mapper-Viewing-Design).
 *
 *   GET ?action=list                    the views this person may open
 *   GET ?action=map&view=N              one view's map, filtered for this person - the same shape
 *                                       as the editor's get_diagram.php, plus hover and map_links
 *   GET ?action=icon&view=N&id=I        a picture used by a shape this view shows (My images or
 *                                       an icon set), or 404
 *
 * Read only: there is no write here at all. Every decision is NetworkPortalService's, for this
 * person, on the server (includes/services/network_portal.php) - a view they may not open is a
 * 404 that says nothing about what exists.
 */
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/services/network_portal.php';

if (empty($_SESSION['ss_user_id'])) {
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Not signed in']);
    exit;
}
$userId = (int)$_SESSION['ss_user_id'];
session_write_close();

$action = (string)($_GET['action'] ?? 'list');
try {
    $conn = connectToDatabase();
    if (!requesterIsActive($conn, $userId) || !portalModuleOn('network-mapper')) {
        throw new ServiceError('not_found', 'not_found', 'That map is not available.');
    }
    if ($action === 'icon') {
        $icon = NetworkPortalService::iconFor($conn, $userId, (int)($_GET['view'] ?? 0), (int)($_GET['id'] ?? 0));
        $allowed = ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/svg+xml'];
        if (!$icon || !in_array($icon['mime'], $allowed, true)) {
            http_response_code(404);
            exit;
        }
        // The same headers as the editor's icon.php: an SVG can carry script, so it is sandboxed.
        header('Content-Type: ' . $icon['mime']);
        header('Content-Length: ' . strlen($icon['data']));
        header('Content-Disposition: inline');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, max-age=3600');
        header("Content-Security-Policy: default-src 'none'; img-src data:; style-src 'unsafe-inline'; sandbox");
        echo $icon['data'];
        exit;
    }
    header('Content-Type: application/json');
    if ($action === 'map') {
        echo json_encode(['success' => true] + NetworkPortalService::payload($conn, $userId, (int)($_GET['view'] ?? 0)));
        exit;
    }
    if ($action === 'list') {
        echo json_encode(['success' => true, 'views' => NetworkPortalService::viewsForUser($conn, $userId)]);
        exit;
    }
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Unknown action']);
} catch (ServiceError $e) {
    http_response_code(serviceErrorHttpStatus($e->kind));
    if ($action === 'icon') exit;
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => $e->getMessage(), 'code' => $e->errorCode]);
} catch (Throwable $e) {
    error_log('api/self-service/maps.php: ' . $e->getMessage());
    http_response_code(500);
    if ($action === 'icon') exit;
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Something went wrong. Please try again.']);
}
