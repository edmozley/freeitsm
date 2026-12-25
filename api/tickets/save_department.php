<?php
/**
 * API Endpoint: Save department (create or update)
 *
 * Tickets -> Settings -> Departments. Every rule (unique name, the GH #218 guard,
 * confidential departments, the default team) is in DepartmentsService
 * (includes/services/departments.php), shared with the REST API.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/rbac.php';
require_once '../../includes/services/departments.php';

// Changes data: never on a GET, which a link on another site can send (csrf.php).
csrfRequireWriteMethod();

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('tickets');
requireCapabilityJson(Cap::TICKETS_DEPARTMENTS);   // settings tab — see docs/design/rbac.md

try {
    $data = json_decode(file_get_contents('php://input'), true);
    if (!is_array($data)) $data = [];

    $conn = connectToDatabase();
    $id = !empty($data['id']) ? (int)$data['id'] : null;

    // The form always sends these four; their old defaults stand for a caller that does not.
    $in = [
        'name'          => $data['name'] ?? '',
        'description'   => $data['description'] ?? '',
        'display_order' => $data['display_order'] ?? 0,
        'is_active'     => $data['is_active'] ?? 1,
    ];
    // Only when the form sent them, exactly as before. The screen has always been
    // lenient about the sensitivity value: anything not 'confidential' is normal.
    if (array_key_exists('default_sensitivity', $data)) {
        $in['default_sensitivity'] = ticketSensitivityNormalise($data['default_sensitivity']);
    }
    if (array_key_exists('default_team_id', $data)) {
        $in['default_team_id'] = $data['default_team_id'];
    }

    $r = DepartmentsService::save($conn, $in, $id);
    echo json_encode(['success' => true, 'raised' => $r['raised']]);

} catch (Exception $e) {
    // ServiceError is an Exception: its message is the sentence the screen shows.
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
