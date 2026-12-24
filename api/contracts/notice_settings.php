<?php
/**
 * GET / POST - Contracts -> Settings -> Contract statuses -> Renewal decisions (GH #570).
 *   GET  -> {success, watchtower}
 *   POST {watchtower: 0|1}
 * Whether Watchtower shows contracts whose last day to give notice is within 30 days and
 * that have no decision yet (on unless switched off). Behind the same permission as the
 * Contract statuses tab it sits on.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/rbac.php';
require_once '../../includes/contracts/notice.php';

header('Content-Type: application/json');
if (!isset($_SESSION['analyst_id'])) { echo json_encode(['success' => false, 'error' => 'Not authenticated']); exit; }
requireModuleAccessJson('contracts');

try {
    $conn = connectToDatabase();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrfRequireWriteMethod();
        requireModuleWriteJson('contracts');
        requireCapabilityJson(Cap::CONTRACTS_CONTRACT_STATUSES);
        $in = json_decode(file_get_contents('php://input'), true) ?: [];
        $v = !empty($in['watchtower']) ? '1' : '0';
        $conn->prepare("DELETE FROM system_settings WHERE setting_key = 'contracts_notice_watchtower'")->execute();
        $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('contracts_notice_watchtower', ?)")->execute([$v]);
        echo json_encode(['success' => true, 'watchtower' => $v === '1']);
        exit;
    }
    echo json_encode(['success' => true, 'watchtower' => contractNoticeWatchtowerOn($conn)]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
