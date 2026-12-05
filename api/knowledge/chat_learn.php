<?php
/**
 * API: Knowledge - the chats a person answered, for the assistant's "From web chats"
 * list (Ed's idea; includes/knowledge/chat_learn.php).
 *
 *   GET  ?status=open|written|dismissed     the list (empty and enabled=false when switched off)
 *   POST { conversation_id, action: 'dismiss' | 'restore' }
 *
 * Writing one up uses writeup_stream.php with the chat's ticket_id, and writeup_save.php
 * with its conversation_id (which runs the privacy check and marks it written).
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/service_context.php';
require_once '../../includes/knowledge/chat_learn.php';

header('Content-Type: application/json');
if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('knowledge');
$analystId = (int)$_SESSION['analyst_id'];

try {
    $conn = connectToDatabase();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrfRequireWriteMethod();
        $in = json_decode(file_get_contents('php://input'), true) ?: [];
        $action = (string)($in['action'] ?? '');
        if (!in_array($action, ['dismiss', 'restore'], true)) throw new ServiceError('validation', 'invalid_field', 'Unknown action.');
        chatLearnMark($conn, $analystId, (int)($in['conversation_id'] ?? 0), $action === 'dismiss' ? 'dismissed' : 'open');
        echo json_encode(['success' => true]);
        exit;
    }
    $status = in_array($_GET['status'] ?? '', ['open', 'written', 'dismissed'], true) ? $_GET['status'] : 'open';
    $on = chatLearnEnabled($conn);
    echo json_encode(['success' => true, 'enabled' => $on, 'chats' => $on ? chatLearnList($conn, $analystId, $status) : []]);
} catch (ServiceError $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('[knowledge/chat_learn] ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Something went wrong.']);
}
