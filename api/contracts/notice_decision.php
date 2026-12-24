<?php
/**
 * API: record a contract's renewal decision and/or that notice was sent (GH #570).
 *
 *   POST {id, decision?: ''|renew|renegotiate|terminate, notice_sent_date?: ''|YYYY-MM-DD}
 *   -> {success, decision: {decision, decided_by_name, decided_datetime, notice_sent_date, sent_by_name}}
 *
 * Anyone who can change contracts may record it (the requester's answer, 18 Dec 2026); who
 * and when are stored with it. A contract the analyst cannot see is "not found".
 *
 * @wiki Contracts-Notice-Developer-Guide
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/contract_party.php';
require_once '../../includes/contracts/notice.php';

header('Content-Type: application/json');
if (!isset($_SESSION['analyst_id'])) { echo json_encode(['success' => false, 'error' => 'Not authenticated']); exit; }
requireModuleAccessJson('contracts');
csrfRequireWriteMethod();
requireModuleWriteJson('contracts');

try {
    $conn = connectToDatabase();
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $id = (int)($in['id'] ?? 0);
    [$visSql, $visParams] = contractVisibilitySql($conn, (int)$_SESSION['analyst_id'], 'c');
    $chk = $conn->prepare("SELECT 1 FROM contracts c WHERE c.id = ?$visSql");
    $chk->execute(array_merge([$id], $visParams));
    if (!$chk->fetchColumn()) throw new ServiceError('not_found', 'not_found', 'Contract not found.');
    $fields = array_intersect_key($in, ['decision' => 1, 'notice_sent_date' => 1]);
    $out = contractNoticeDecide($conn, $id, (int)$_SESSION['analyst_id'], $fields);
    echo json_encode(['success' => true, 'decision' => $out]);
} catch (ServiceError $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('notice_decision: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Could not record the decision.']);
}
