<?php
/**
 * API: a portal person's own links (discussion #599, stage 2) - the My links section of the
 * portal Links page. Seen only by them; System -> Links can switch links of your own off.
 *
 * GET   { personal_on, mine[], colours }
 * POST  {action: save, id?, name, url, colour} | {action: delete, id} | {action: order, ids[]}
 *
 * The person is always the session's: there is no user id parameter, and every statement pairs
 * the link id with the owner (includes/app_links.php).
 */
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/app_links.php';

header('Content-Type: application/json');
if (!isset($_SESSION['ss_user_id'])) { echo json_encode(['success' => false, 'error' => 'Not authenticated']); exit; }
$userId = (int)$_SESSION['ss_user_id'];

try {
    $conn = connectToDatabase();
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        $colours = [];
        foreach (array_keys(APP_LINK_COLOURS) as $k) $colours[] = ['key' => $k, 'gradient' => appLinkGradient($k)];
        echo json_encode(['success' => true, 'personal_on' => appLinksPersonalOn($conn), 'max' => APP_LINK_PERSONAL_MAX,
                          'mine' => appLinkPersonalList($conn, 'user', $userId), 'colours' => $colours]);
        exit;
    }

    csrfRequireWriteMethod();
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    switch ((string)($in['action'] ?? '')) {
        case 'save':   $id = appLinkPersonalSave($conn, 'user', $userId, $in); break;
        case 'delete': appLinkPersonalDelete($conn, 'user', $userId, (int)($in['id'] ?? 0)); $id = null; break;
        case 'order':  appLinkPersonalOrder($conn, 'user', $userId, is_array($in['ids'] ?? null) ? $in['ids'] : []); $id = null; break;
        default:       echo json_encode(['success' => false, 'error' => 'Unknown action']); exit;
    }
    echo json_encode(['success' => true, 'id' => $id, 'mine' => appLinkPersonalList($conn, 'user', $userId)]);
} catch (ServiceError $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('api/self-service/my_links: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Your links could not be saved']);
}
