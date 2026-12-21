<?php
/**
 * GET / POST - Contracts -> Settings -> Contract terms -> Data protection (GH #569).
 *   GET  -> {success, toms_review_months}
 *   POST {toms_review_months: 0-120}
 * The months after which reviewed TOMs count as due again (0 = no reminder). Behind the
 * same permission as the Contract terms tab it sits on.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/rbac.php';
require_once '../../includes/contracts/data_protection.php';

header('Content-Type: application/json');
if (!isset($_SESSION['analyst_id'])) { echo json_encode(['success' => false, 'error' => 'Not authenticated']); exit; }
requireModuleAccessJson('contracts');

try {
    $conn = connectToDatabase();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrfRequireWriteMethod();
        requireModuleWriteJson('contracts');
        requireCapabilityJson(Cap::CONTRACTS_CONTRACT_TERMS);
        $in = json_decode(file_get_contents('php://input'), true) ?: [];
        $m = filter_var($in['toms_review_months'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 120]]);
        if ($m === false) throw new Exception('Choose a number of months from 0 to 120.');
        $conn->prepare("DELETE FROM system_settings WHERE setting_key = 'contracts_toms_review_months'")->execute();
        $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('contracts_toms_review_months', ?)")->execute([(string)$m]);
        echo json_encode(['success' => true, 'toms_review_months' => $m]);
        exit;
    }
    echo json_encode(['success' => true, 'toms_review_months' => contractTomsReviewMonths($conn)]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
