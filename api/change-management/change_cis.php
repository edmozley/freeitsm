<?php
/**
 * API: the configuration items a change touches (GH #509).
 *
 * GET  ?change_id=N                                   -> { success, ready, cis, affected, overlaps }
 * POST { change_id, cmdb_object_id, action: 'link' }  -> link a CI   (needs Changes write access)
 * POST { change_id, cmdb_object_id, action: 'unlink' }
 *
 * Thin adapter over ChangesService (linkCi, unlinkCi, ciPicture): the same company
 * rule as ticket links, and the blast radius walked within the change's company.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/services/changes.php';

header('Content-Type: application/json');
if (!isset($_SESSION['analyst_id'])) { echo json_encode(['success' => false, 'error' => 'Not authenticated']); exit; }
requireModuleAccessJson('changes');

try {
    $conn = connectToDatabase();
    $ctx = ActorContext::fromSession($conn);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        requireModuleWriteJson('changes');   // Read only access (#180) changes nothing here
        $d = json_decode(file_get_contents('php://input'), true) ?: [];
        $changeId = (int)($d['change_id'] ?? 0);
        if (($d['action'] ?? '') === 'unlink') {
            ChangesService::unlinkCi($conn, $ctx, $changeId, (int)($d['cmdb_object_id'] ?? 0));
        } else {
            ChangesService::linkCi($conn, $ctx, $changeId, ['cmdb_object_id' => (int)($d['cmdb_object_id'] ?? 0)]);
        }
    } else {
        $changeId = (int)($_GET['change_id'] ?? 0);
    }
    echo json_encode(['success' => true] + ChangesService::ciPicture($conn, $ctx, $changeId));
} catch (ServiceError $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('change_cis: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'The configuration items could not be read.']);
}
