<?php
/**
 * API: retire a configuration item, or return it to service (GH #510).
 *
 * POST { id, retire: true|false, with_descendants: true|false } -> { success, changed }
 *
 * Thin adapter over CmdbService::retireObject(): retired keeps the CI and everything
 * about it, but takes it out of the lists, pickers, counts and "If this failed".
 * with_descendants (ticked by default on the page) does the same to everything
 * beneath it. Needs CMDB write access, like saving a CI.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/services/cmdb.php';

header('Content-Type: application/json');
if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('cmdb');

try {
    $conn = connectToDatabase();
    $data = json_decode(file_get_contents('php://input'), true) ?: [];
    $changed = CmdbService::retireObject($conn, ActorContext::fromSession($conn), (int)($data['id'] ?? 0),
        !empty($data['retire']), !array_key_exists('with_descendants', $data) || !empty($data['with_descendants']));
    echo json_encode(['success' => true, 'changed' => $changed]);
} catch (ServiceError $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('retire_object: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'The CI could not be changed.']);
}
