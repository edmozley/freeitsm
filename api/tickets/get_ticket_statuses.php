<?php
/**
 * API Endpoint: Get ticket statuses
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/ticket_status_snooze.php';

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('tickets');

try {
    $conn = connectToDatabase();

    // GH #562: the snooze columns once Database Verification has added them.
    $snoozeReady = statusSnoozeReady($conn);
    $snoozeCols  = $snoozeReady ? ', snooze_mode, snooze_max_days, wake_status_id' : '';
    $sql = "SELECT id, name, is_closed, pauses_sla, colour, is_default, display_order, is_active, created_datetime$snoozeCols
            FROM ticket_statuses
            ORDER BY display_order, name";

    $stmt = $conn->prepare($sql);
    $stmt->execute();
    $statuses = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($statuses as &$s) {
        $s['is_closed']  = (bool)$s['is_closed'];
        $s['pauses_sla'] = (bool)$s['pauses_sla'];
        $s['is_default'] = (bool)$s['is_default'];
        $s['is_active']  = (bool)$s['is_active'];
        if ($snoozeReady) {
            $s['snooze_max_days'] = $s['snooze_max_days'] !== null ? (int)$s['snooze_max_days'] : null;
            $s['wake_status_id']  = $s['wake_status_id'] !== null ? (int)$s['wake_status_id'] : null;
        }
    }

    echo json_encode([
        'success' => true,
        'statuses' => $statuses,
        'snooze_ready' => $snoozeReady,
    ]);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
?>
