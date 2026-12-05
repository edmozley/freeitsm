<?php
/**
 * API: "Was this helpful?" in the portal's Help Centre (GH #468).
 *
 * GET  ?article_id=N                                -> { success, ready, mine }
 * POST { article_id, helpful, comment }             -> { success, mine }
 *
 * Signed-in portal users only (never anonymous, so votes cannot be flooded), and
 * only on an article they may read (portalCanReadArticle()). One vote per reader;
 * a second replaces the first. Returns the reader's OWN vote only - other people's
 * votes and every comment stay with the analysts.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/knowledge/portal_reader.php';
require_once '../../includes/knowledge/feedback.php';

header('Content-Type: application/json');
if (!isset($_SESSION['ss_user_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}

try {
    $conn = connectToDatabase();
    requireModuleOnJson($conn, 'knowledge');
    $userId = (int)$_SESSION['ss_user_id'];
    $post = $_SERVER['REQUEST_METHOD'] === 'POST';
    $in = $post ? (json_decode(file_get_contents('php://input'), true) ?: []) : $_GET;
    $articleId = (int)($in['article_id'] ?? 0);
    if ($articleId <= 0 || !portalCanReadArticle($conn, $userId, $articleId)) {
        echo json_encode(['success' => false, 'error' => 'Article not found']);
        exit;
    }
    if (!knowledgeFeedbackReady($conn)) {
        echo json_encode(['success' => true, 'ready' => false]);
        exit;
    }
    if ($post) {
        knowledgeFeedbackVote($conn, $articleId, ['user_id' => $userId], !empty($in['helpful']), (string)($in['comment'] ?? ''));
    }
    $all = knowledgeFeedbackFor($conn, $articleId, ['user_id' => $userId]);
    echo json_encode(['success' => true, 'ready' => true, 'mine' => $all['mine']]);
} catch (Throwable $e) {
    error_log('self-service knowledge_feedback: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Your feedback could not be saved.']);
}
