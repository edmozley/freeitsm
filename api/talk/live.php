<?php
/**
 * Talk - live voice (voice assistant stage 2b; includes/talk_live.php).
 *
 * POST {"action": "connect", "sdp": "<the browser's WebRTC offer>"}
 *      -> {sdp: "<OpenAI's answer>", family: "realtime"|"live", seconds_left}
 *      The API key and the session (instructions + tools) never leave this server.
 * POST {"action": "beat", "seconds": 30}  -> {seconds_left} - minutes used, every 30 seconds
 * POST {"action": "tool", "name": "my_tickets", "arguments": "{...}"}  -> {output}
 *      A tool the live model asked for, run as the signed-in person through the shared gate.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/i18n.php';
require_once '../../includes/encryption.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/service_context.php';
require_once '../../includes/talk_live.php';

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
    switch ((string)($in['action'] ?? '')) {
        case 'connect':
            echo json_encode(['success' => true] + talkLiveConnect($conn, $analystId, (string)($in['sdp'] ?? '')));
            break;
        case 'beat':
            echo json_encode(['success' => true, 'seconds_left' => talkLiveBeat($conn, $analystId, (int)($in['seconds'] ?? 0))]);
            break;
        case 'tool':
            if (talkMode($conn) !== 'live') throw new ServiceError('validation', 'invalid_field', 'Live voice is not switched on.');
            $name = (string)($in['name'] ?? '');
            if (!preg_match('/^[a-z_]{1,60}$/', $name)) throw new ServiceError('validation', 'invalid_field', 'Unknown tool.');
            echo json_encode(['success' => true, 'output' => talkLiveRunTool($conn, $analystId, $name, (string)($in['arguments'] ?? '{}'))]);
            break;
        default:
            throw new ServiceError('validation', 'invalid_field', 'Unknown action.');
    }
} catch (ServiceError $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('[talk/live] ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => $e instanceof RuntimeException ? $e->getMessage() : 'Something went wrong - try again.']);
}
