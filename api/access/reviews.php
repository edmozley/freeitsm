<?php
/**
 * Access API: Access -> Reviews, for Access managers (Access-Module-Design, stage 2).
 *
 * GET  ?action=list                  every review with progress, and the services (to start one)
 * GET  ?action=campaign&id=          one review: its services, reviewers and progress
 * GET  ?action=item&id=              one service's review: everyone in it, flags and decisions,
 *                                    and whether this analyst may decide (answer 7's setting, or
 *                                    a reviewer's own access, which an Access manager decides)
 * GET  ?action=csv&id=               every decision in a review, for auditors (formula-safe)
 * POST {action:'start', service_ids:[...] | all:true | due:true, days, name}
 * POST {action:'reassign', item_id, user_id}
 * POST {action:'review_decide', decision_id, decision:'keep'|'remove', reason}
 * POST {action:'review_keep_all', item_id}   (the same names as the portal's, for the shared screen)
 *
 * Gates: the Access module and Cap::ACCESS_SERVICES. Reviewers who are not analysts decide on
 * the portal (api/self-service/access.php), never here.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/rbac.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/service_context.php';
require_once '../../includes/services/access_reviews.php';

if (!isset($_SESSION['analyst_id'])) { header('Content-Type: application/json'); echo json_encode(['success' => false, 'error' => 'Not authenticated']); exit; }
requireModuleAccessJson('access');
requireCapabilityJson(Cap::ACCESS_SERVICES);
$analystId = (int)$_SESSION['analyst_id'];

try {
    $conn = connectToDatabase();
    if (!AccessReviewsService::ready($conn)) {
        header('Content-Type: application/json');
        echo json_encode(['success' => true, 'ready' => false]);
        exit;
    }
    $method = $_SERVER['REQUEST_METHOD'];
    $in = $method === 'POST' ? (json_decode(file_get_contents('php://input'), true) ?: []) : [];
    $action = $method === 'POST' ? (string)($in['action'] ?? '') : (string)($_GET['action'] ?? 'list');

    if ($method === 'GET' && $action === 'csv') {
        $id = (int)($_GET['id'] ?? 0);
        $name = $conn->prepare('SELECT name FROM access_review_campaigns WHERE id = ?');
        $name->execute([$id]);
        $title = (string)$name->fetchColumn();
        if ($title === '') { http_response_code(404); exit('Not found'); }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="access-review-' . $id . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");   // so Excel reads it as UTF-8
        foreach (AccessReviewsService::campaignCsv($conn, $id) as $row) fputcsv($out, $row);
        fclose($out);
        exit;
    }

    header('Content-Type: application/json');
    $settings = AccessReviewsService::settings($conn);

    if ($method === 'GET' && $action === 'list') {
        $services = $conn->query('SELECT s.id, s.name, s.review_months, t.name AS company_name FROM access_services s LEFT JOIN tenants t ON t.id = s.tenant_id
                                  WHERE s.is_active = 1 ORDER BY s.name')->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['success' => true, 'ready' => true,
            'campaigns' => array_map(fn($c) => [
                'id' => (int)$c['id'], 'name' => $c['name'], 'due' => $c['due_date'], 'state' => $c['state'], 'auto' => (bool)$c['is_auto'],
                'started' => $c['started_datetime'], 'started_by' => $c['started_by'], 'items' => (int)$c['items'], 'items_done' => (int)$c['items_done'],
                'removed' => (int)$c['removed'], 'overdue' => $c['state'] === 'open' && $c['due_date'] < gmdate('Y-m-d'),
            ], AccessReviewsService::campaigns($conn)),
            'services' => array_map(fn($s) => ['id' => (int)$s['id'], 'name' => $s['name'], 'company' => $s['company_name'], 'months' => (int)$s['review_months']], $services),
            'due' => AccessReviewsService::dueServiceIds($conn, $settings),
            'multi' => isMultiTenant($conn),   // a company name beside each service only when there is more than one
            'days' => (int)$settings['access_review_days'],
        ]);
        exit;
    }

    if ($method === 'GET' && $action === 'campaign') {
        $id = (int)($_GET['id'] ?? 0);
        $c = $conn->prepare('SELECT * FROM access_review_campaigns WHERE id = ?');
        $c->execute([$id]);
        $camp = $c->fetch(PDO::FETCH_ASSOC);
        if (!$camp) throw new ServiceError('not_found', 'not_found', 'That review was not found.');
        echo json_encode(['success' => true, 'campaign' => ['id' => (int)$camp['id'], 'name' => $camp['name'], 'due' => $camp['due_date'], 'state' => $camp['state']],
            'items' => array_map(fn($i) => [
                'id' => (int)$i['id'], 'service_id' => (int)$i['service_id'], 'service' => $i['service_name'], 'state' => $i['state'], 'company_id' => (int)$i['tenant_id'],
                'reviewer' => $i['reviewer_kind'] === 'managers' ? null : $i['reviewer_name'], 'reviewer_kind' => $i['reviewer_kind'], 'rule' => $i['reviewer_rule'],
                'trust' => $i['trust'], 'total' => (int)$i['total'], 'pending' => (int)$i['pending'], 'removing' => (int)$i['removing'],
                'removals_open' => (int)$i['removals_open'], 'overdue' => $i['state'] === 'open' && $i['due_date'] < gmdate('Y-m-d'),
            ], AccessReviewsService::campaignItems($conn, $id))]);
        exit;
    }

    if ($method === 'GET' && $action === 'item') {
        $data = AccessReviewsService::loadItem($conn, (int)($_GET['id'] ?? 0));
        if (!$data) throw new ServiceError('not_found', 'not_found', 'That review was not found.');
        $open = $data['item']['state'] === 'open';
        foreach ($data['people'] as &$p) {
            $p['may_decide'] = $open && $p['decision'] === 'pending'
                && AccessReviewsService::analystMayDecide($conn, $settings, $analystId, in_array('self', $p['flags'], true));
        }
        unset($p);
        echo json_encode(['success' => true] + $data + ['options' => [
            'keep_all' => $settings['access_review_analysts_decide'] === '1' && AccessReviewsService::keepAllAllowed($settings, $data['item']['sensitivity']),
            'reason_keep' => AccessReviewsService::reasonKeepNeeded($settings, $data['item']['sensitivity']),
        ]]);
        exit;
    }

    if ($method !== 'POST') throw new ServiceError('validation', 'bad_request', 'Unknown action');
    csrfRequireWriteMethod();
    switch ($action) {
        case 'start':
            if (!empty($in['due'])) $ids = AccessReviewsService::dueServiceIds($conn, $settings);
            elseif (!empty($in['all'])) $ids = $conn->query('SELECT id FROM access_services WHERE is_active = 1')->fetchAll(PDO::FETCH_COLUMN);
            else $ids = (array)($in['service_ids'] ?? []);
            $cid = AccessReviewsService::start($conn, $ids, (int)($in['days'] ?? $settings['access_review_days']), $analystId, false, (string)($in['name'] ?? ''));
            echo json_encode(['success' => true, 'id' => $cid]);
            break;
        case 'reassign':
            AccessReviewsService::reassign($conn, (int)($in['item_id'] ?? 0), (int)($in['user_id'] ?? 0), $analystId);
            echo json_encode(['success' => true]);
            break;
        case 'review_decide':
            AccessReviewsService::decide($conn, (int)($in['decision_id'] ?? 0), (string)($in['decision'] ?? ''), (string)($in['reason'] ?? ''), ['analyst' => $analystId]);
            echo json_encode(['success' => true]);
            break;
        case 'review_keep_all':
            if ($settings['access_review_analysts_decide'] !== '1') throw new ServiceError('forbidden', 'forbidden', 'Access managers cannot decide reviews here (Access -> Settings).');
            echo json_encode(['success' => true, 'kept' => AccessReviewsService::keepAll($conn, (int)($in['item_id'] ?? 0), ['analyst' => $analystId])]);
            break;
        default:
            throw new ServiceError('validation', 'bad_request', 'Unknown action');
    }
} catch (ServiceError $e) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('access reviews: ' . $e->getMessage());
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Something went wrong with the review.']);
}
