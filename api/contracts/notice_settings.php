<?php
/**
 * GET / POST - Contracts -> Settings -> Contract statuses -> Renewal decisions (GH #570).
 *   GET  -> {success, watchtower, calendar_contracts_only}
 *   POST {watchtower?: 0|1, calendar_contracts_only?: 0|1} - only the keys sent are changed
 * watchtower: whether Watchtower shows contracts whose last day to give notice is within 30
 * days and that have no decision yet (on unless switched off).
 * calendar_contracts_only: whether a contract's calendar events show only to analysts with the
 * Contracts module (off = anyone with Calendar who may see the contract's company; read by
 * CalendarService::contractClause()).
 * Behind the same permission as the Contract statuses tab they sit on.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/rbac.php';
require_once '../../includes/contracts/notice.php';

header('Content-Type: application/json');
if (!isset($_SESSION['analyst_id'])) { echo json_encode(['success' => false, 'error' => 'Not authenticated']); exit; }
requireModuleAccessJson('contracts');

try {
    $conn = connectToDatabase();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrfRequireWriteMethod();
        requireModuleWriteJson('contracts');
        requireCapabilityJson(Cap::CONTRACTS_CONTRACT_STATUSES);
        $in = json_decode(file_get_contents('php://input'), true) ?: [];
        foreach (['watchtower' => 'contracts_notice_watchtower', 'calendar_contracts_only' => 'contracts_calendar_contracts_only'] as $field => $key) {
            if (!array_key_exists($field, $in)) continue;
            $v = !empty($in[$field]) ? '1' : '0';
            $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([$key]);
            $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)")->execute([$key, $v]);
        }
    }
    require_once '../../includes/services/calendar.php';
    echo json_encode(['success' => true, 'watchtower' => contractNoticeWatchtowerOn($conn),
                      'calendar_contracts_only' => CalendarService::contractEventsForContractsOnly($conn)]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
