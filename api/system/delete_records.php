<?php
/**
 * Delete records - System -> Maintenance -> Delete records (GH #530).
 *
 *   GET  ?action=find&type=asset|person&q=...    records matching, in the analyst's companies
 *   GET  ?action=preview&type=...&id=N           everything a delete would touch, Retire, and why it is refused - changes nothing
 *   GET  ?action=bin                             what is in the bin, and how long it keeps things
 *   POST { action: 'retire',  type, id }
 *   POST { action: 'delete',  type, id, confirm }   confirm = the record's name, typed
 *   POST { action: 'restore', bin_id }
 *   POST { action: 'settings', days }               how long the bin keeps a record
 *
 * System administrators only. Every rule is in includes/record_delete.php. The bin
 * is purged of anything past its days each time the tool is used.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/admin_api_guard.php';   // System admins only
require_once '../../includes/functions.php';
require_once '../../includes/service_context.php';
require_once '../../includes/record_delete.php';

header('Content-Type: application/json');

try {
    $conn  = connectToDatabase();
    $actor = ActorContext::fromSession($conn);
    recordBinPurge($conn);
    $type = function ($v): string {
        $v = is_scalar($v) ? (string)$v : '';
        if (!in_array($v, RECORD_DELETE_TYPES, true)) throw new ServiceError('validation', 'invalid_field', 'Choose what kind of record.');
        return $v;
    };

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrfRequireWriteMethod();
        $in = json_decode(file_get_contents('php://input'), true) ?: [];
        switch ((string)($in['action'] ?? '')) {
            case 'retire':
                recordDeleteRetire($conn, $actor, $type($in['type'] ?? ''), (int)($in['id'] ?? 0));
                echo json_encode(['success' => true]);
                break;
            case 'delete':
                $binId = recordDeleteExecute($conn, $actor, $type($in['type'] ?? ''), (int)($in['id'] ?? 0), (string)($in['confirm'] ?? ''));
                echo json_encode(['success' => true, 'bin_id' => $binId, 'days' => recordBinDays($conn)]);
                break;
            case 'restore':
                echo json_encode(['success' => true] + recordBinRestore($conn, $actor, (int)($in['bin_id'] ?? 0)));
                break;
            case 'settings':
                recordBinSetDays($conn, (int)($in['days'] ?? 0));
                echo json_encode(['success' => true, 'days' => recordBinDays($conn)]);
                break;
            default:
                throw new ServiceError('validation', 'invalid_field', 'Unknown action.');
        }
        exit;
    }

    switch (is_scalar($_GET['action'] ?? null) ? (string)$_GET['action'] : '') {
        case 'find':
            echo json_encode(['success' => true, 'records' => recordDeleteFind($conn, $actor, $type($_GET['type'] ?? ''), is_scalar($_GET['q'] ?? null) ? (string)$_GET['q'] : '')]);
            break;
        case 'preview':
            echo json_encode(['success' => true, 'preview' => recordDeletePreview($conn, $actor, $type($_GET['type'] ?? ''), (int)($_GET['id'] ?? 0))]);
            break;
        case 'bin':
            echo json_encode(['success' => true, 'ready' => recordBinReady($conn), 'days' => recordBinDays($conn),
                              'choices' => RECORD_BIN_DAYS_CHOICES, 'entries' => recordBinList($conn, $actor)]);
            break;
        default:
            echo json_encode(['success' => false, 'error' => 'Unknown action.']);
    }
} catch (ServiceError $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage(), 'code' => $e->errorCode]);
} catch (Throwable $e) {
    error_log('delete_records: ' . $e->getMessage());
    // A foreign key this tool does not know about refuses the delete - and the transaction rolled back.
    $fk = $e instanceof PDOException && $e->getCode() === '23000';
    echo json_encode(['success' => false, 'error' => $fk
        ? 'Something else in the database still refers to this record, so nothing has been changed.'
        : 'Something went wrong - nothing has been changed.']);
}
