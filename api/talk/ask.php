<?php
/**
 * Talk: answer one question (voice assistant stage 2; includes/talk.php).
 *
 * POST {"question": "...", "history": [{"role": "user"|"assistant", "content": "..."}, ...]}
 *   -> {"success": true, "answer": "...", "tools": ["my_tickets", ...], "tickets": [{number, id}]}
 *
 * Nothing is stored but a count (talk_usage) - the conversation lives in the page, which
 * sends it back with each question (Ed: no transcripts). Read-only: the tools change nothing.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/i18n.php';
require_once '../../includes/encryption.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/service_context.php';
require_once '../../includes/talk.php';

header('Content-Type: application/json');
if (empty($_SESSION['analyst_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
I18n::initFromSession();
$analystId = (int)$_SESSION['analyst_id'];

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new ServiceError('validation', 'invalid_field', 'POST only');
    csrfRequireWriteMethod();
    $conn = connectToDatabase();
    if (!talkAllowed($conn, $analystId)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Talk is not turned on for you.']);
        exit;
    }
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $history = is_array($in['history'] ?? null) ? $in['history'] : [];
    echo json_encode(['success' => true] + talkAnswer($conn, $analystId, (string)($in['question'] ?? ''), $history));
} catch (ServiceError $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    // A provider's own message (a bad key, a timeout) is what the person needs, explained.
    error_log('[talk] ' . $e->getMessage());
    $msg = $e instanceof RuntimeException && isset($conn) && ($cfg = talkAiConfig($conn)) ? aiExplainFailure($cfg, $e->getMessage()) : 'Something went wrong - try again.';
    echo json_encode(['success' => false, 'error' => $msg]);
}
