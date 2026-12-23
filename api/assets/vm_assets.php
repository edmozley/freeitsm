<?php
/**
 * API Endpoint: virtual machines -> assets (#607). A thin adapter over VmAssetsService,
 * where every rule lives (includes/services/vm_assets.php).
 *
 *   GET  ?gone=1                 live assets whose VM has gone (the Servers page notice)
 *   GET  ?asset_id=N             this asset's VM, its state and the Retired statuses (the asset page)
 *   POST {action: 'preview' | 'create', vm_keys: [...], tenant_id, asset_type_id, asset_status_id, location_id}
 *   POST {action: 'retire', asset_ids: [...], asset_status_id, reason}
 *   POST {action: 'unlink', asset_id}
 *
 * Plain module access, like the New asset dialog: making, linking and retiring assets is
 * ordinary analyst work. Company rules are the service's (each asset, each VM's company).
 */
session_start(['read_and_close' => true]);
require_once __DIR__ . '/../../includes/service_context.php';
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/rbac.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/services/vm_assets.php';

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('assets');

try {
    $conn = connectToDatabase();
    $analystId = (int)$_SESSION['analyst_id'];

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        if (!empty($_GET['gone'])) {
            echo json_encode(['success' => true, 'ready' => VmAssetsService::ready($conn), 'gone' => VmAssetsService::gone($conn, $analystId)]);
            exit;
        }
        $assetId = (int)($_GET['asset_id'] ?? 0);
        if ($assetId <= 0 || !analystCanAccessAsset($conn, $analystId, $assetId)) {
            echo json_encode(['success' => false, 'error' => 'Asset not found']);
            exit;
        }
        echo json_encode(['success' => true, 'vm' => VmAssetsService::forAsset($conn, $assetId)]);
        exit;
    }

    $data = json_decode(file_get_contents('php://input'), true) ?: [];
    $ctx = ActorContext::fromSession($conn);
    $action = (string)($data['action'] ?? '');
    $opts = [
        'tenant_id'       => (int)($data['tenant_id'] ?? 0) ?: null,
        'asset_type_id'   => (int)($data['asset_type_id'] ?? 0) ?: null,
        'asset_status_id' => (int)($data['asset_status_id'] ?? 0) ?: null,
        'location_id'     => (int)($data['location_id'] ?? 0) ?: null,
    ];
    $keys = is_array($data['vm_keys'] ?? null) ? array_map('strval', $data['vm_keys']) : [];

    switch ($action) {
        case 'preview':
            echo json_encode(['success' => true, 'rows' => VmAssetsService::plan($conn, $analystId, $keys, $opts)]);
            break;
        case 'create':
            echo json_encode(['success' => true] + VmAssetsService::apply($conn, $ctx, $analystId, $keys, $opts, 'created'));
            break;
        case 'retire':
            $ids = is_array($data['asset_ids'] ?? null) ? $data['asset_ids'] : [];
            echo json_encode(['success' => true] + VmAssetsService::retire($conn, $ctx, $analystId, $ids,
                (int)($data['asset_status_id'] ?? 0), (string)($data['reason'] ?? '')));
            break;
        case 'unlink':
            VmAssetsService::unlink($conn, $ctx, $analystId, (int)($data['asset_id'] ?? 0));
            echo json_encode(['success' => true]);
            break;
        default:
            echo json_encode(['success' => false, 'error' => 'Unknown action']);
    }
} catch (ServiceError $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Exception $e) {
    error_log('api/assets/vm_assets.php: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
