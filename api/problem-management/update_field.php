<?php
/**
 * API: change ONE list field of a problem from the table view (GH #514).
 *
 * POST { id, field, value } where field is priority_id or assigned_analyst_id.
 *
 * Why only those two: the table carries a summary of each problem, so a generic
 * cell-save would blank the long texts it does not hold. Status stays in the
 * problem's own form - closing a problem offers to tell and close its tickets
 * (#513), which a table cell cannot. Goes through ProblemsService::updateProblem,
 * so the audit line is the same as the form's.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/services/problems.php';

header('Content-Type: application/json');
if (!isset($_SESSION['analyst_id'])) { echo json_encode(['success' => false, 'error' => 'Not authenticated']); exit; }
requireModuleAccessJson('problems');

const PROBLEM_TABLE_FIELDS = ['priority_id', 'assigned_analyst_id'];

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new Exception('POST only');
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $id = (int)($d['id'] ?? 0);
    $field = (string)($d['field'] ?? '');
    if ($id <= 0 || !in_array($field, PROBLEM_TABLE_FIELDS, true)) {
        echo json_encode(['success' => false, 'error' => 'That field cannot be changed here.']);
        exit;
    }
    $conn = connectToDatabase();
    ProblemsService::updateProblem($conn, ActorContext::fromSession($conn), $id, [$field => $d['value'] ?? null]);
    echo json_encode(['success' => true]);
} catch (ServiceError $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('problem update_field: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'The problem could not be saved.']);
}
