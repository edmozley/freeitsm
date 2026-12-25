<?php
/**
 * API Endpoint: Save teams assigned to a department
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/rbac.php';
require_once '../../includes/services/departments.php';

// Changes data: never on a GET, which a link on another site can send (csrf.php).
csrfRequireWriteMethod();

header('Content-Type: application/json');

// Check if user is logged in
if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('tickets');
requireCapabilityJson(Cap::TICKETS_DEPARTMENTS);   // settings tab — see docs/design/rbac.md

// Get POST data
$input = json_decode(file_get_contents('php://input'), true);

$departmentId = $input['department_id'] ?? null;
$teamIds = $input['team_ids'] ?? [];

if (!$departmentId) {
    echo json_encode(['success' => false, 'error' => 'Department ID is required']);
    exit;
}

try {
    $conn = connectToDatabase();
    // The rules (the department exists, every team exists, one transaction) are in
    // DepartmentsService::setTeams(), shared with the REST API.
    DepartmentsService::setTeams($conn, (int)$departmentId, is_array($teamIds) ? $teamIds : []);

    echo json_encode([
        'success' => true,
        'message' => 'Department teams updated successfully'
    ]);

} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}

?>
