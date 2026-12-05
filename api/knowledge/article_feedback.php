<?php
/**
 * API: an article's feedback, for analysts (GH #468).
 *
 * GET  ?article_id=N   -> { success, ready, yes, no, mine, comments, open, can_resolve }
 * POST { article_id, action: 'vote', helpful, comment }
 *      { article_id, action: 'outdated', comment }
 *      { article_id, action: 'resolve', feedback_id, resolved }
 *
 * The reader must be able to read the article now (knowledgeCanRead()). Comments
 * are analysts' business only - the portal's endpoint never returns them.
 * Resolving needs the article's owner or a Knowledge manager (Cap::KNOWLEDGE_MANAGE).
 * The rules live in includes/knowledge/feedback.php.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/knowledge/visibility.php';
require_once '../../includes/knowledge/feedback.php';

header('Content-Type: application/json');
requireAnyModuleAccessJson(['knowledge'], null, 'knowledge');

try {
    $conn = connectToDatabase();
    $me = (int)$_SESSION['analyst_id'];
    $post = $_SERVER['REQUEST_METHOD'] === 'POST';
    $in = $post ? (json_decode(file_get_contents('php://input'), true) ?: []) : $_GET;
    $articleId = (int)($in['article_id'] ?? 0);
    if ($articleId <= 0 || !knowledgeCanRead($conn, KnowledgeViewer::forAnalyst($conn, $me), $articleId, ['lifecycle' => 'unarchived'])) {
        echo json_encode(['success' => false, 'error' => 'Article not found']);
        exit;
    }
    if (!knowledgeFeedbackReady($conn)) {
        echo json_encode(['success' => true, 'ready' => false]);
        exit;
    }
    $owner = $conn->prepare("SELECT owner_id FROM knowledge_articles WHERE id = ?");
    $owner->execute([$articleId]);
    $canResolve = (int)$owner->fetchColumn() === $me || (function_exists('analystHasCapability') && analystHasCapability($conn, $me, Cap::KNOWLEDGE_MANAGE));

    if ($post) {
        $action = (string)($in['action'] ?? '');
        if ($action === 'vote') {
            knowledgeFeedbackVote($conn, $articleId, ['analyst_id' => $me], !empty($in['helpful']), (string)($in['comment'] ?? ''));
        } elseif ($action === 'outdated') {
            knowledgeFeedbackReportOutdated($conn, $articleId, ['analyst_id' => $me], (string)($in['comment'] ?? ''));
        } elseif ($action === 'resolve') {
            if (!$canResolve) {
                echo json_encode(['success' => false, 'error' => 'Only the article\'s owner or a Knowledge manager can do that.']);
                exit;
            }
            knowledgeFeedbackResolve($conn, (int)($in['feedback_id'] ?? 0), $articleId, $me, !empty($in['resolved']));
        } else {
            throw new InvalidArgumentException('Unknown action.');
        }
    }
    echo json_encode(['success' => true, 'ready' => true, 'can_resolve' => $canResolve]
        + knowledgeFeedbackFor($conn, $articleId, ['analyst_id' => $me]));
} catch (InvalidArgumentException $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('article_feedback: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'The feedback could not be saved.']);
}
