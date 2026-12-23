<?php
/**
 * API: Knowledge -> Settings -> AI -> Picture descriptions (#605 follow-up).
 *
 * GET  -> { success, status }  how many pictures in public articles are described, waiting, failed
 * POST { action: 'describe', retry? } -> { success, result, status }
 *      describes the next few pictures (the settings page calls it again while some are
 *      waiting, so the browser shows progress and no request runs long); retry = also try
 *      again the pictures that gave up.
 * Both need the Knowledge AI capability, like the rest of the tab: POST spends money on the
 * picture-description model. The background job does the same work on a schedule.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/rbac.php';
require_once '../../includes/knowledge/picture_descriptions.php';

header('Content-Type: application/json');
if (!isset($_SESSION['analyst_id'])) { echo json_encode(['success' => false, 'error' => 'Not authenticated']); exit; }
requireModuleAccessJson('knowledge');
requireCapabilityJson(Cap::KNOWLEDGE_AI);

/** Pictures per request: a few seconds each, so a request stays well under a minute. */
const PICTURES_PER_REQUEST = 4;

try {
    $conn = connectToDatabase();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $in = json_decode(file_get_contents('php://input'), true) ?: [];
        if (($in['action'] ?? '') !== 'describe') {
            echo json_encode(['success' => false, 'error' => 'Unknown action']);
            exit;
        }
        set_time_limit(180);
        if (!empty($in['retry'])) kbPictureDescriptionsRetryFailed($conn);
        $result = kbDescribePictures($conn, PICTURES_PER_REQUEST);
        echo json_encode(['success' => true, 'result' => $result, 'status' => kbPictureDescriptionStatus($conn)]);
        exit;
    }
    echo json_encode(['success' => true, 'status' => kbPictureDescriptionStatus($conn)]);
} catch (Throwable $e) {
    error_log('knowledge picture_descriptions: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'The picture descriptions could not be read.']);
}
