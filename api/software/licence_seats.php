<?php
/**
 * API: a licence's seats (GH #437) - who uses them, and giving or taking one back.
 *
 * GET  ?licence_id=N                   -> { licence, seats, history }
 * GET  ?search=person|asset&q=...      -> { results: [{id, name, detail}] } (the analyst's companies)
 * POST { action: assign, licence_id, kind: person|asset, holder_id, note } -> { seat_id, used, quantity, over }
 * POST { action: remove, seat_id }
 * GET  ?search=group&q=...             -> { results: [{id, name, members}] }   (GH #578: directory groups)
 * POST { action: add_group|remove_group, licence_id, group_id } -> { added, removed }
 *
 * Thin adapter over SoftwareSeats (includes/services/software_seats.php).
 */
session_start(['read_and_close' => true]);
require_once __DIR__ . '/../../includes/service_context.php';
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/services/software_seats.php';
require_once '../../includes/services/software_seat_groups.php';   // GH #578

header('Content-Type: application/json');
if (!isset($_SESSION['analyst_id'])) { echo json_encode(['success' => false, 'error' => 'Not authenticated']); exit; }
requireModuleAccessJson('software');

try {
    $conn = connectToDatabase();
    $analystId = (int)$_SESSION['analyst_id'];
    if (!SoftwareSeats::ready($conn)) throw new ServiceError('validation', 'disabled', 'Run System → Database Verification first.');

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        if (($_GET['search'] ?? '') === 'group') {   // GH #578
            echo json_encode(['success' => true, 'results' => SoftwareSeatGroups::searchGroups($conn, (string)($_GET['q'] ?? ''))]);
            exit;
        }
        if (isset($_GET['search'])) {
            $kind = $_GET['search'] === 'asset' ? 'asset' : 'person';
            echo json_encode(['success' => true, 'results' => SoftwareSeats::search($conn, $analystId, $kind, (string)($_GET['q'] ?? ''))]);
            exit;
        }
        echo json_encode(['success' => true] + SoftwareSeats::forLicence($conn, $analystId, (int)($_GET['licence_id'] ?? 0)));
        exit;
    }

    requireModuleWriteJson('software');
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    switch ((string)($in['action'] ?? '')) {
        case 'assign':
            $r = SoftwareSeats::assign($conn, $analystId, (int)($in['licence_id'] ?? 0), (string)($in['kind'] ?? ''),
                                       (int)($in['holder_id'] ?? 0), (string)($in['note'] ?? ''));
            echo json_encode(['success' => true] + $r);
            break;
        case 'remove':
            SoftwareSeats::remove($conn, $analystId, (int)($in['seat_id'] ?? 0));
            echo json_encode(['success' => true]);
            break;
        case 'add_group':      // GH #578
            echo json_encode(['success' => true] + SoftwareSeatGroups::addGroup($conn, $analystId, (int)($in['licence_id'] ?? 0), (int)($in['group_id'] ?? 0)));
            break;
        case 'remove_group':   // GH #578
            echo json_encode(['success' => true] + SoftwareSeatGroups::removeGroup($conn, $analystId, (int)($in['licence_id'] ?? 0), (int)($in['group_id'] ?? 0)));
            break;
        default:
            throw new ServiceError('validation', 'invalid_field', 'Unknown action.');
    }
} catch (ServiceError $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage(), 'code' => $e->errorCode]);
} catch (Throwable $e) {
    error_log('[api/software/licence_seats] ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'The seats could not be loaded or saved.']);
}
