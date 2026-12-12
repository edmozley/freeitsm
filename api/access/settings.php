<?php
/**
 * Access API: Access -> Settings -> Reviews (Access-Module-Design, stage 2).
 *
 * GET                   every review setting (saved or default), the companies, the named
 *                       fallback reviewer for each, and a DRY RUN of the scheduled job - how
 *                       many services would start a review and how many emails would go now
 * POST {action:'save', settings:{...}}   save them (AccessReviewsService::saveSettings checks
 *                       every value and logs each change in system_logs)
 *
 * The dry run is produced by the code that does the work (runScheduled), never a separate
 * estimate, so the number on the screen is the number that would go.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/rbac.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/service_context.php';
require_once '../../includes/services/access_reviews.php';

header('Content-Type: application/json');
if (!isset($_SESSION['analyst_id'])) { echo json_encode(['success' => false, 'error' => 'Not authenticated']); exit; }
requireModuleAccessJson('access');
requireCapabilityJson(Cap::ACCESS_SERVICES);
$analystId = (int)$_SESSION['analyst_id'];

try {
    $conn = connectToDatabase();
    if (!AccessReviewsService::ready($conn)) {
        echo json_encode(['success' => true, 'ready' => false]);
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrfRequireWriteMethod();
        $in = json_decode(file_get_contents('php://input'), true) ?: [];
        if (($in['action'] ?? '') !== 'save') throw new ServiceError('validation', 'bad_request', 'Unknown action');
        AccessReviewsService::saveSettings($conn, (array)($in['settings'] ?? []), $analystId);
        echo json_encode(['success' => true]);
        exit;
    }

    // Access -> Settings -> History: every change to these settings, newest first.
    if (($_GET['view'] ?? '') === 'history') {
        echo json_encode(['success' => true, 'ready' => AccessServicesService::auditReady($conn), 'history' => AccessServicesService::auditTrail($conn, null)]);
        exit;
    }

    $s = AccessReviewsService::settings($conn);
    $fallback = json_decode($s['access_review_fallback'], true) ?: [];
    $companies = [];
    foreach ($conn->query('SELECT id, name, is_default FROM tenants ORDER BY is_default DESC, name')->fetchAll(PDO::FETCH_ASSOC) as $t) {
        $who = null;
        if (!empty($fallback[(int)$t['id']])) {
            $u = $conn->prepare('SELECT id, display_name AS name, email FROM users WHERE id = ?');
            $u->execute([(int)$fallback[(int)$t['id']]]);
            $who = $u->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($who) $who['id'] = (int)$who['id'];
        }
        $companies[] = ['id' => (int)$t['id'], 'name' => $t['name'], 'fallback' => $who];
    }
    echo json_encode([
        'success'   => true,
        'ready'     => true,
        'settings'  => $s,
        'rules'     => AccessReviewsService::rules($s),
        'companies' => $companies,
        'multi'     => isMultiTenant($conn),
        'preview'   => AccessReviewsService::runScheduled($conn, true),
    ]);
} catch (ServiceError $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('access settings: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Could not load the review settings.']);
}
