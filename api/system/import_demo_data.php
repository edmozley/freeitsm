<?php
/**
 * API Endpoint: Import Demo Data
 * Imports sample data for a specific module from database/demo-data/{module}.json
 * Accepts POST parameter: module (required); action=remove removes that module's demo data instead
 *
 * The import itself lives in includes/demo_import.php (6.9.0), shared with the command
 * line (scripts/demo_data_cli.php) so the button and a deploy script give the same result.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/admin_api_guard.php'; // System admins only (issue #34)
require_once '../../includes/functions.php';
require_once '../../includes/demo_import.php';  // demoImportModule(), DEMO_MODULES

header('Content-Type: application/json');

// Changes data: never on a GET, which a link on another site can send (csrf.php).
csrfRequireWriteMethod();

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}

$module = $_POST['module'] ?? '';
if (!in_array($module, DEMO_MODULES, true)) {
    echo json_encode(['success' => false, 'error' => 'Invalid module: ' . $module]);
    exit;
}

try {
    // Remove (a pack's demo rows only, refused while another pack points at them) - see demoRemoveModule().
    if (($_POST['action'] ?? '') === 'remove') {
        $result = demoRemoveModule(connectToDatabase(), $module);
        echo json_encode(['success' => true, 'module' => $module, 'removed' => $result['removed']]);
        exit;
    }
    $result = demoImportModule(connectToDatabase(), $module);
    echo json_encode([
        'success' => true,
        'module' => $module,
        'imported' => $result['imported'],
        'total' => $result['total']
    ]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
