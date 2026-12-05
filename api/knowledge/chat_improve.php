<?php
/**
 * API: Knowledge - improve an existing article from a web chat a person answered
 * (Ed's idea; stage 2 of wiki Learn-From-Web-Chats-Design; includes/knowledge/chat_learn.php).
 *
 *   GET  ?conversation_id=N                      the closest articles [{id, title, closeness}]
 *   POST { action: 'propose', conversation_id, article_id }
 *        the AI's proposal - nothing saved: {verdict: improve|no_change|unreadable, title,
 *        change, body_html, privacy[], before: {id, title, body_html, version}}
 *   POST { action: 'save', conversation_id, article_id, version, title, body_html, save_anyway? }
 *        saved as a NEW VERSION of the article (Knowledge Versions); {privacy: [...]} and
 *        nothing saved while the privacy check finds something and save_anyway is not set
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/encryption.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/service_context.php';
require_once '../../includes/services/knowledge.php';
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
    if (!chatLearnEnabled($conn)) throw new ServiceError('forbidden', 'forbidden', 'Learning from web chats is switched off (Knowledge -> Settings -> AI -> Assistant).');

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        $cid = (int)($_GET['conversation_id'] ?? 0);
        if (!chatLearnConversation($conn, $analystId, $cid)) throw new ServiceError('not_found', 'not_found', 'That chat was not found.');
        echo json_encode(['success' => true, 'articles' => chatLearnCandidates($conn, $analystId, $cid)]);
        exit;
    }

    csrfRequireWriteMethod();
    $in  = json_decode(file_get_contents('php://input'), true) ?: [];
    $cid = (int)($in['conversation_id'] ?? 0);
    $aid = (int)($in['article_id'] ?? 0);
    switch ((string)($in['action'] ?? '')) {
        case 'propose':
            echo json_encode(['success' => true] + chatLearnPropose($conn, $analystId, $cid, $aid));
            break;
        case 'save':
            $r = chatLearnSaveImprovement($conn, ActorContext::fromSession($conn), $analystId, $cid, $aid, (int)($in['version'] ?? 0),
                (string)($in['title'] ?? ''), (string)($in['body_html'] ?? ''), !empty($in['save_anyway']));
            echo json_encode($r['saved']
                ? ['success' => true] + $r
                : ['success' => false, 'privacy' => $r['privacy'], 'error' => 'The article may contain personal details: ' . implode(', ', $r['privacy']) . '.']);
            break;
        default:
            throw new ServiceError('validation', 'invalid_field', 'Unknown action.');
    }
} catch (ServiceError $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    // An AI provider's own message ("invalid API key", a timeout) is what the analyst needs to fix it.
    error_log('[knowledge/chat_improve] ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => $e instanceof RuntimeException ? $e->getMessage() : 'Something went wrong.']);
}
