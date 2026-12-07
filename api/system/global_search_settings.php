<?php
/**
 * API: Global Search on/off, and its home page box (System → Search).
 * Administrators only.
 *
 *   get  → { success, enabled, home_box, index_current }
 *   save → { enabled: bool, home_box: bool }; POST only
 *
 * Off by default, so an upgrade changes nothing anybody can see until an
 * administrator turns it on. The search index keeps the new record types current
 * either way, so switching on needs one rebuild at most (index_current says
 * whether it has run).
 *
 * home_box ("Show a search box on the home page", D7) is off until ticked too,
 * and is saved only while the search is on: the page greys it out while the
 * search is off, and the server refuses the same change (a stale page or a
 * hand-made request cannot set it then).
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
        // Only what was sent: a save naming just home_box must not switch the search off.
        if (array_key_exists('enabled', $in)) {
            globalSearchSettingPut($conn, GLOBAL_SEARCH_SETTING, !empty($in['enabled']) ? '1' : '0');
        }
        $on = globalSearchEnabled($conn);
        if ($on && array_key_exists('home_box', $in)) {
            globalSearchSettingPut($conn, GLOBAL_SEARCH_HOME_BOX_SETTING, !empty($in['home_box']) ? '1' : '0');
        }
    } elseif ($action !== 'get') {
        echo json_encode(['success' => false, 'error' => 'Unknown action']);
        exit;
    }

    echo json_encode([
        'success'       => true,
        'enabled'       => globalSearchEnabled($conn),
        'home_box'      => globalSearchSettingGet($conn, GLOBAL_SEARCH_HOME_BOX_SETTING) === '1',
        'index_current' => searchIndexCurrent($conn),
    ]);
} catch (Throwable $e) {
    error_log('[global_search_settings] ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'The setting could not be read or saved.']);
}
