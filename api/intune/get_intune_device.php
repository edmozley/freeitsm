<?php
/**
 * API: return the cached intune_devices row for a given asset_id, if any.
 * Used by the asset detail panel's InTune tab.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('assets');

$assetId = isset($_GET['asset_id']) ? (int)$_GET['asset_id'] : 0;
if ($assetId <= 0) {
    echo json_encode(['success' => false, 'error' => 'asset_id required']);
    exit;
}

try {
    require_once '../../includes/tenancy.php';
    $conn = connectToDatabase();
    // Multi-tenancy: only an asset in this analyst's companies, like get_asset_users.php.
    if (!analystCanAccessAsset($conn, (int)$_SESSION['analyst_id'], $assetId)) {
        echo json_encode(['success' => false, 'error' => 'Asset not found']);
        exit;
    }

    // GH #512: when the import filter left this device out (NULL = still imported),
    // once Database Verification has added the column.
    require_once '../../includes/intune_device_filter.php';
    $excludedCol = intuneExcludedColumnReady($conn) ? ', excluded_datetime' : ', NULL AS excluded_datetime';

    $stmt = $conn->prepare(
        "SELECT id, intune_id, device_name, user_principal_name, user_display_name,
                operating_system, os_version, compliance_state, management_state,
                managed_device_owner_type, device_enrollment_type, device_registration_state,
                enrolled_datetime, last_sync_datetime, model, manufacturer, serial_number,
                imei, meid, wifi_mac_address, ethernet_mac_address, azure_ad_device_id,
                is_encrypted, is_supervised, jail_broken,
                total_storage_bytes, free_storage_bytes, last_seen_local$excludedCol
           FROM intune_devices
          WHERE asset_id = ?
          LIMIT 1"
    );
    $stmt->execute([$assetId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    // GH #335: every primary user it has had, and whether Intune's is its holder.
    $users = null;
    if ($row) {
        require_once '../../includes/intune_user_history.php';
        $users = intuneAssetUserInfo($conn, $assetId);
    }
    echo json_encode(['success' => true, 'device' => $row ?: null, 'users' => $users]);
} catch (Throwable $e) {
    // Never the exception's own text: it can carry SQL and column names.
    error_log('get_intune_device: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'The Intune device could not be read.']);
}
