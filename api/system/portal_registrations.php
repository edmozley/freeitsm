<?php
/**
 * Portal sign-ups held for an administrator, and the record of every attempt
 * (5.12.0, System -> Security -> Portal sign-ups). Administrators only.
 *
 *   GET                                                       { pending: [...], recent: [...], companies: [...] | null }
 *   POST { "user_id": N, "decision": "approved", "tenant_id": T|null }   let them in, optionally filed under a company
 *   POST { "user_id": N, "decision": "declined" }                        keep them out
 *
 * companies is null on a single-company install: there is nothing to choose.
 * The rules themselves live in includes/portal_registration.php.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/portal_registration.php';

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}

try {
    $conn = connectToDatabase();
    requireAdminJson($conn);
    $me = (int)$_SESSION['analyst_id'];

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        $companies = null;
        if (isMultiTenant($conn)) {
            $companies = [];
            foreach (getAllTenants($conn, true) as $t) {
                if (analystCanAssignTenant($conn, $me, (int)$t['id'])) $companies[] = ['id' => (int)$t['id'], 'name' => (string)$t['name']];
            }
        }
        echo json_encode([
            'success'   => true,
            'pending'   => portalRegistrationPending($conn),
            'recent'    => portalRegistrationRecent($conn, (int)($_GET['limit'] ?? 100)),
            'companies' => $companies,
        ]);
        exit;
    }

    csrfRequireWriteMethod();   // changes data: never on a GET (csrf.php)
    $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
    $tenantId = isset($in['tenant_id']) && $in['tenant_id'] !== '' && $in['tenant_id'] !== null ? (int)$in['tenant_id'] : null;
    $r = portalRegistrationDecide($conn, (int)($in['user_id'] ?? 0), (string)($in['decision'] ?? ''), $me, $tenantId);
    if (!$r['ok']) {
        http_response_code(400);
        $words = [
            'bad_decision' => 'Approve or Decline only.',
            'not_held'     => 'This account is not waiting for a decision.',
            'company'      => 'You cannot file people under that company.',
        ];
        echo json_encode(['success' => false, 'error' => $words[$r['error']] ?? 'Could not save the decision.']);
        exit;
    }
    echo json_encode(['success' => true]);
} catch (Throwable $e) {
    error_log('system/portal_registrations.php: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Could not read the list. Try again.']);
}
