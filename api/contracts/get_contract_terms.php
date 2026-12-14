<?php
/**
 * API Endpoint: Get contract term values for a contract
 *
 * TRAP: the contract is checked against the companies this analyst can see
 * (contractVisibilitySql, as get_contract.php does) before any term is read.
 * Module access alone is not enough on a multi-company install - without the
 * check, any contract's terms could be read by its id. A contract out of scope
 * is answered exactly like one that does not exist.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/contract_party.php';   // contractVisibilitySql()

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('contracts');

try {
    $contract_id = $_GET['contract_id'] ?? null;
    if (!$contract_id) {
        throw new Exception('contract_id is required');
    }

    $conn = connectToDatabase();
    [$visSql, $visParams] = contractVisibilitySql($conn, (int)$_SESSION['analyst_id'], 'c');
    $vis = $conn->prepare("SELECT 1 FROM contracts c WHERE c.id = ?$visSql");
    $vis->execute(array_merge([(int)$contract_id], $visParams));
    if (!$vis->fetchColumn()) {
        throw new Exception('Contract not found');
    }

    $stmt = $conn->prepare("SELECT id, contract_id, term_tab_id, content, created_datetime, updated_datetime FROM contract_term_values WHERE contract_id = ?");
    $stmt->execute([$contract_id]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode(['success' => true, 'contract_terms' => $items]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
