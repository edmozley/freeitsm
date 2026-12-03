<?php
/**
 * API Endpoint: announce a change's outage on Service Status as planned
 * maintenance, or withdraw an announcement that has not started.
 *
 * POST {action:'announce', change_id, title, comment?, start (ISO UTC), end?, services:[{service_id, impact_level_id}]}
 * POST {action:'withdraw', change_id, id}
 * Returns {success, announcements} - the section's data again, as get.php gives it.
 *
 * Thin UI adapter over ChangesService::announce() / withdrawAnnouncement(), which
 * check Changes (write) and Service Status and write the change_audit entry.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/services/changes.php';

// Changes data: never on a GET, which a link on another site can send (csrf.php).
csrfRequireWriteMethod();

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('changes');
requireModuleWriteJson('changes');   // Read only access (#180) changes nothing here

try {
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $changeId = (int)($in['change_id'] ?? 0);
    $conn = connectToDatabase();
    $ctx = ActorContext::fromSession($conn);
    $action = (string)($in['action'] ?? '');
    if ($action === 'announce') {
        ChangesService::announce($conn, $ctx, $changeId, $in);
    } elseif ($action === 'withdraw') {
        ChangesService::withdrawAnnouncement($conn, $ctx, $changeId, (int)($in['id'] ?? 0));
    } else {
        throw new ServiceError('validation', 'invalid_field', 'Unknown action.');
    }
    echo json_encode(['success' => true, 'announcements' => ChangesService::announcements($conn, $ctx->actorId, $changeId)]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
