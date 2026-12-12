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
 * Access reviews (Access-Module-Design, stage 2) - the reviewer decides here:
 *   GET  ?view=reviews                      the reviews waiting for me
 *   GET  ?view=review&item=N                one service's review, with what I may decide
 *   POST { action: 'review_decide', decision_id, decision: 'keep'|'remove', reason }
 *   POST { action: 'review_keep_all', item_id }   (only when Access -> Settings allows it)
 *
 * The person is the session's; every rule is in includes/services/access_portal.php.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/service_context.php';
require_once '../../includes/services/access_portal.php';
require_once '../../includes/services/access_reviews.php';

header('Content-Type: application/json');
if (!isset($_SESSION['ss_user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
$userId = (int)$_SESSION['ss_user_id'];

try {
    $conn = connectToDatabase();
    requireModuleOnJson($conn, 'access');   // access services: the Access module (Access-Module-Design; they were Forms')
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
            case 'review_decide':
                $r = AccessReviewsService::decide($conn, (int)($in['decision_id'] ?? 0), (string)($in['decision'] ?? ''), $reason, ['user' => $userId]);
                break;
            case 'review_keep_all':
                $item = AccessReviewsService::itemRow($conn, (int)($in['item_id'] ?? 0));
                if (!$item || !AccessReviewsService::userMayDecide($conn, $item, $userId)) throw new ServiceError('forbidden', 'forbidden', 'You cannot decide this review.');
                $r = ['kept' => AccessReviewsService::keepAll($conn, (int)$item['id'], ['user' => $userId])];
                break;
            case 'owner_set_end':
                // Stage 4: the owner changes or extends when a member's access ends ('' = until removed).
                AccessPortal::setEnd($conn, $userId, (int)($in['grant_id'] ?? 0), (string)($in['until'] ?? ''));
                $r = ['done' => true];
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
        case 'reviews':
            echo json_encode(['success' => true, 'ready' => AccessReviewsService::ready($conn),
                'reviews' => array_map(fn($i) => ['id' => (int)$i['id'], 'service' => $i['service_name'], 'campaign' => $i['campaign_name'], 'due' => $i['due_date'],
                    'total' => (int)$i['total'], 'pending' => (int)$i['pending'], 'overdue' => $i['due_date'] < gmdate('Y-m-d')],
                    AccessReviewsService::myItems($conn, $userId))]);
            break;
        case 'review':
            $item = AccessReviewsService::itemRow($conn, (int)($_GET['item'] ?? 0));
            // Only a reviewer of an open item - or anyone who answers for the service - may see it.
            if (!$item || !AccessReviewsService::userMayDecide($conn, $item, $userId)) throw new ServiceError('not_found', 'not_found', 'That review was not found.');
            $data = AccessReviewsService::loadItem($conn, (int)$item['id']);
            $set = AccessReviewsService::settings($conn);
            foreach ($data['people'] as &$p) {
                // Never one's own access (somebody else decides it).
                $p['may_decide'] = $p['decision'] === 'pending' && !in_array('self', $p['flags'], true) && $p['user_id'] !== $userId;
                if ($p['user_id'] === $userId && !in_array('self', $p['flags'], true)) $p['flags'][] = 'self';
            }
            unset($p);
            echo json_encode(['success' => true] + $data + ['options' => ['keep_all' => AccessReviewsService::keepAllAllowed($set, $data['item']['sensitivity'] ?? 'medium'),
                                                                          'reason_keep' => AccessReviewsService::reasonKeepNeeded($set, $data['item']['sensitivity'] ?? 'medium')]]);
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
