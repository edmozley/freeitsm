<?php
/**
 * API: Global Search on/off (System → Search). Administrators only.
 *
 *   get  → { success, enabled, index_current }
 *   save → { enabled: bool }; POST only
 *
 * Off by default, so an upgrade changes nothing anybody can see until an
 * administrator turns it on. The search index keeps the new record types current
 * either way, so switching on needs one rebuild at most (index_current says
 * whether it has run).
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/search/global.php';
require_once '../../includes/admin_api_guard.php';   // administrators only

header('Content-Type: application/json');

try {
    $conn   = connectToDatabase();
    $in     = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = (string)($in['action'] ?? $_GET['action'] ?? 'get');

    if ($action === 'save') {
        // A GET that saves would let any link switch it for an administrator (csrf.php).
        csrfRequireWriteMethod();
        globalSearchSettingPut($conn, GLOBAL_SEARCH_SETTING, !empty($in['enabled']) ? '1' : '0');
    } elseif ($action !== 'get') {
        echo json_encode(['success' => false, 'error' => 'Unknown action']);
        exit;
    }

    echo json_encode([
        'success'       => true,
        'enabled'       => globalSearchEnabled($conn),
        'index_current' => searchIndexCurrent($conn),
    ]);
} catch (Throwable $e) {
    error_log('[global_search_settings] ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'The setting could not be read or saved.']);
}
