<?php
/**
 * Self-service portal: My access and Services I own (GH #505 stage 3).
 *
 *   GET  ?view=mine                         my access, and second approvals waiting for me
 *   GET  ?view=owned                        the services I own: members and requests waiting for me
 *   GET  ?view=people&service=N&q=...       people I may add to a service I own
 *   POST { action: 'give_up', grant_id, reason }
 *   POST { action: 'owner_add', service_id, user_id, reason }
 *   POST { action: 'owner_remove', service_id, grant_id, reason }
 *   POST { action: 'decide', request_id, approve: true|false, note }
 *
 * The person is the session's; every rule is in includes/services/access_portal.php.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/service_context.php';
require_once '../../includes/services/access_portal.php';

header('Content-Type: application/json');
if (!isset($_SESSION['ss_user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
$userId = (int)$_SESSION['ss_user_id'];

try {
    $conn = connectToDatabase();
    requireModuleOnJson($conn, 'forms');   // access services live in Forms (GH #217)
    if (!AccessPortal::ready($conn)) { echo json_encode(['success' => true, 'ready' => false]); exit; }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrfRequireWriteMethod();
        $in = json_decode(file_get_contents('php://input'), true) ?: [];
        $reason = (string)($in['reason'] ?? '');
        switch ((string)($in['action'] ?? '')) {
            case 'give_up':
                $r = AccessPortal::askRemove($conn, $userId, (int)($in['grant_id'] ?? 0), $reason);
                break;
            case 'owner_add':
                $r = AccessPortal::ownerChange($conn, $userId, (int)($in['service_id'] ?? 0), 'add', (int)($in['user_id'] ?? 0), 0, $reason);
                break;
            case 'owner_remove':
                $r = AccessPortal::ownerChange($conn, $userId, (int)($in['service_id'] ?? 0), 'remove', 0, (int)($in['grant_id'] ?? 0), $reason);
                break;
            case 'decide':
                $r = AccessPortal::decide($conn, $userId, (int)($in['request_id'] ?? 0), !empty($in['approve']), (string)($in['note'] ?? ''));
                break;
            default:
                throw new ServiceError('validation', 'invalid_field', 'Unknown action.');
        }
        echo json_encode(['success' => true] + $r);
        exit;
    }
    switch ((string)($_GET['view'] ?? '')) {
        case 'mine':
            echo json_encode(['success' => true, 'ready' => true] + AccessPortal::myAccess($conn, $userId));
            break;
        case 'owned':
            echo json_encode(['success' => true, 'ready' => true, 'services' => AccessPortal::ownedServices($conn, $userId)]);
            break;
        case 'people':
            echo json_encode(['success' => true, 'people' => AccessPortal::peopleToAdd($conn, $userId, (int)($_GET['service'] ?? 0), (string)($_GET['q'] ?? ''))]);
            break;
        default:
            echo json_encode(['success' => false, 'error' => 'Unknown view.']);
    }
} catch (ServiceError $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage(), 'code' => $e->errorCode]);
} catch (Throwable $e) {
    error_log('[self-service/access] ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Something went wrong - nothing has been changed.']);
}
