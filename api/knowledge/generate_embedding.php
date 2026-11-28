<?php
/**
 * API Endpoint: Generate Embedding
 * Embeds one knowledge article with the model set on Knowledge -> Settings ->
 * Embeddings (any provider that can embed - GH #449) and stores it with that
 * model's identity (includes/knowledge/kb_embeddings.php).
 *
 * The answer carries `fatal`: true when the failure is the setup's (no key, a key
 * refused, no connection, an unknown model, a quota) - the page stops the run there
 * rather than send one doomed request per article.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/knowledge/visibility.php';
require_once '../../includes/rbac.php';
require_once '../../includes/encryption.php';
require_once '../../includes/knowledge/kb_embeddings.php';   // kbEmbedConfig(), kbEmbedArticle()

// Changes data: never on a GET, which a link on another site can send (csrf.php).
csrfRequireWriteMethod();

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('knowledge');
requireCapabilityJson(Cap::KNOWLEDGE_EMBEDDINGS);   // Knowledge settings tab — see docs/design/rbac.md

$input = json_decode(file_get_contents('php://input'), true);
$articleId = intval($input['article_id'] ?? 0);

if (!$articleId) {
    echo json_encode(['success' => false, 'error' => 'Article ID is required']);
    exit;
}

try {
    $conn = connectToDatabase();

    $cfg = kbEmbedConfig($conn);
    if (($missing = aiEmbeddingMissing($cfg)) !== null) {
        echo json_encode(['success' => false, 'error' => kbEmbedMissingMessage($missing), 'fatal' => true]);
        exit;
    }

    // Reads a body by id, so it needs the same ownership check as any other
    // by-id read — an id is a guess away.
    // lifecycle 'any': the published test lives in the query below and stays
    // there, so this guard keeps meaning exactly what it meant before — "may you
    // reach this article at all", now including the audience rung and the access
    // list rather than the company alone.
    if (!knowledgeCanRead($conn, KnowledgeViewer::forAnalyst($conn, (int)$_SESSION["analyst_id"]), $articleId, ["lifecycle" => "any"])) {
        echo json_encode(['success' => false, 'error' => 'Article not found']);
        exit;
    }

    // Get article content
    $articleSql = "SELECT id, title, body FROM knowledge_articles WHERE id = ? AND is_published = 1";
    $articleStmt = $conn->prepare($articleSql);
    $articleStmt->execute([$articleId]);
    $article = $articleStmt->fetch(PDO::FETCH_ASSOC);

    if (!$article) {
        echo json_encode(['success' => false, 'error' => 'Article not found or not published']);
        exit;
    }

    // Title + plain-text body, sent to the configured provider by the shared embedding code.
    $result = kbEmbedArticle($conn, $cfg, $articleId, (string)$article['title'], (string)$article['body']);
    if (!$result['ok']) {
        echo json_encode(['success' => false, 'error' => $result['error'], 'fatal' => $result['fatal']]);
        exit;
    }

    echo json_encode([
        'success' => true,
        'article_id' => $articleId,
        'dimensions' => $result['dimensions'],
        'model' => kbEmbedModelId($cfg),
    ]);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
?>
