<?php
/**
 * API: software on an asset added by hand (GH #437) - for machines the inventory agent
 * and Intune cannot reach. Rows are software_inventory_detail with source 'manual'.
 *
 * GET  ?q=...                                    -> { results: [{id, name, publisher}] } applications to choose from
 * POST { action: add,    asset_id, app_id, version }
 * POST { action: remove, asset_id, app_id }       (only what was added by hand)
 */
session_start(['read_and_close' => true]);
require_once __DIR__ . '/../../includes/service_context.php';
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/services/software_seats.php';

header('Content-Type: application/json');
if (!isset($_SESSION['analyst_id'])) { echo json_encode(['success' => false, 'error' => 'Not authenticated']); exit; }
requireModuleAccessJson('assets');

try {
    $conn = connectToDatabase();
    $analystId = (int)$_SESSION['analyst_id'];
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        echo json_encode(['success' => true, 'results' => SoftwareSeats::searchApps($conn, (string)($_GET['q'] ?? ''))]);
        exit;
    }
    requireModuleWriteJson('assets');
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $assetId = (int)($in['asset_id'] ?? 0);
    $appId = (int)($in['app_id'] ?? 0);
    switch ((string)($in['action'] ?? '')) {
        case 'add':    SoftwareSeats::addManualSoftware($conn, $analystId, $assetId, $appId, (string)($in['version'] ?? '')); break;
        case 'remove': SoftwareSeats::removeManualSoftware($conn, $analystId, $assetId, $appId); break;
        default: throw new ServiceError('validation', 'invalid_field', 'Unknown action.');
    }
    echo json_encode(['success' => true]);
} catch (ServiceError $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage(), 'code' => $e->errorCode]);
} catch (Throwable $e) {
    error_log('[api/assets/manual_software] ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'The software could not be saved.']);
}
