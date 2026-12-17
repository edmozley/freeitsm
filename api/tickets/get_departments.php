<?php
/**
 * API Endpoint: Get departments
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireAnyModuleAccessJson(['tickets', 'morning-checks', 'system']);

try {
    $conn = connectToDatabase();

    require_once '../../includes/ticket_sensitivity.php';
    // Guarded: this list is read all over Tickets, so it must still load before
    // Database Verification has added the column (discussion #62).
    $sensCol = ticketSensitivityReady($conn) ? 'default_sensitivity' : "'normal' AS default_sensitivity";
    // GH #560: the department's default team, once Database Verification has added it.
    try { $conn->query('SELECT default_team_id FROM departments LIMIT 0'); $teamCol = ', default_team_id'; }
    catch (Throwable $e) { $teamCol = ', NULL AS default_team_id'; }
    $sql = "SELECT id, name, description, is_active, display_order, $sensCol, created_datetime$teamCol
            FROM departments
            ORDER BY display_order, name";

    $stmt = $conn->prepare($sql);
    $stmt->execute();
    $departments = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($departments as &$dept) {
        $dept['is_active'] = (bool)$dept['is_active'];
        $dept['default_team_id'] = $dept['default_team_id'] !== null ? (int)$dept['default_team_id'] : null;
    }

    echo json_encode([
        'success' => true,
        'departments' => $departments
    ]);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}

?>
