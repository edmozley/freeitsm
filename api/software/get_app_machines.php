<?php
/**
 * API Endpoint: Get machines with a specific software application
 * Returns hostname, version, install date, and last seen for each machine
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

$app_id = $_GET['app_id'] ?? '';

if (empty($app_id)) {
    echo json_encode(['success' => false, 'error' => 'app_id is required']);
    exit;
}

try {
    $conn = connectToDatabase();

    // The machines the reader may see, and how many others exist - one rule, in the
    // service, shared with the who_uses tool (SoftwareSeats::machinesFor()).
    require_once '../../includes/services/software_seats.php';
    $res = SoftwareSeats::machinesFor($conn, ['analyst_id' => (int)$_SESSION['analyst_id'], 'company_scope' => null], (int)$app_id);

    echo json_encode([
        'success'  => true,
        'machines' => $res['rows'],
        'hidden'   => $res['hidden'],   // in companies the reader may not see: counted, not named
    ]);

} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}
