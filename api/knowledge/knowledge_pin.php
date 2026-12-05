<?php
/**
 * API: pin or unpin a Knowledge article for myself (GH #480).
 *
 * POST { article_id, pinned: true|false } -> { success, pinned }
 * GET  ?article_id=N                      -> { success, pinned }
 *
 * A pin is the analyst's own (knowledge_pins), never anyone else's. Pinning needs
 * an article the analyst can read right now (knowledgeCanRead()); an article they
 * later lose access to simply drops out of their start page, which reads pins
 * through the visibility clause.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/knowledge/visibility.php';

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
    if ($post) {
        if (!empty($in['pinned'])) {
            $conn->prepare("INSERT IGNORE INTO knowledge_pins (analyst_id, article_id) VALUES (?, ?)")->execute([$me, $articleId]);
        } else {
            $conn->prepare("DELETE FROM knowledge_pins WHERE analyst_id = ? AND article_id = ?")->execute([$me, $articleId]);
        }
    }
    $st = $conn->prepare("SELECT 1 FROM knowledge_pins WHERE analyst_id = ? AND article_id = ?");
    $st->execute([$me, $articleId]);
    echo json_encode(['success' => true, 'pinned' => (bool)$st->fetchColumn()]);
} catch (PDOException $e) {
    error_log('knowledge_pin: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Pins need Database Verification first.']);
} catch (Throwable $e) {
    error_log('knowledge_pin: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'The pin could not be saved.']);
}
