<?php
/**
 * API Endpoint: Get drill-down data for a software dashboard chart click
 * Params: widget_id (required), plus one of: version+app_id, app_id alone, or publisher
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('software');

$widget_id = $_GET['widget_id'] ?? '';
$app_id = $_GET['app_id'] ?? '';
$version = $_GET['version'] ?? '';
$publisher = $_GET['publisher'] ?? '';

if (empty($widget_id)) {
    echo json_encode(['success' => false, 'error' => 'widget_id is required']);
    exit;
}

try {
    $conn = connectToDatabase();

    if (!empty($publisher)) {
        // Publisher drill-down: show applications by this publisher
        $stmt = $conn->prepare("SELECT a.display_name AS app_name, COUNT(DISTINCT d.host_id) AS install_count
                                FROM software_inventory_apps a
                                INNER JOIN software_inventory_detail d ON d.app_id = a.id
                                WHERE a.publisher = ?
                                GROUP BY a.id, a.display_name
                                ORDER BY install_count DESC");
        $stmt->execute([$publisher]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode(['success' => true, 'type' => 'publisher', 'rows' => $rows]);

    } elseif (!empty($app_id) && !empty($version)) {
        // Version drill-down: machines with this specific version
        require_once '../../includes/services/software_seats.php';
        $res = SoftwareSeats::machinesFor($conn, ['analyst_id' => (int)$_SESSION['analyst_id'], 'company_scope' => null], (int)$app_id, (string)$version);
        echo json_encode(['success' => true, 'type' => 'machines', 'rows' => $res['rows'], 'hidden' => $res['hidden']]);

    } elseif (!empty($app_id)) {
        // App drill-down: all machines with this app
        require_once '../../includes/services/software_seats.php';
        $res = SoftwareSeats::machinesFor($conn, ['analyst_id' => (int)$_SESSION['analyst_id'], 'company_scope' => null], (int)$app_id);
        echo json_encode(['success' => true, 'type' => 'machines', 'rows' => $res['rows'], 'hidden' => $res['hidden']]);

    } else {
        echo json_encode(['success' => false, 'error' => 'Provide app_id, version, or publisher parameter']);
    }

} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
