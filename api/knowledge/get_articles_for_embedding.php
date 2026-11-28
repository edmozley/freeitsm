<?php
/**
 * API Endpoint: Get Articles for Embedding
 * Returns list of published articles that don't have embeddings yet
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/knowledge/visibility.php';
require_once '../../includes/rbac.php';
require_once '../../includes/knowledge/kb_embeddings.php';   // GH #449

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}

// Settings-only: reached from the Embeddings tab and nowhere else. It had no module
// check at all — any logged-in analyst could enumerate the knowledge base this way.
requireModuleAccessJson('knowledge');
requireCapabilityJson(Cap::KNOWLEDGE_EMBEDDINGS);

try {
    $conn = connectToDatabase();

    // Scoped like every other list: you can only backfill embeddings for articles
    // you can see. An all-access analyst still covers the whole install.
    [$tenantSql, $tenantParams] = knowledgeVisibilitySql($conn, KnowledgeViewer::forAnalyst($conn, (int)$_SESSION["analyst_id"]), "", ["lifecycle" => "live"]);

    // Get articles without embeddings
    // Every article without a CURRENT vector - none at all, or one made by a model
    // that is no longer the one set (GH #449: it cannot be compared, so it is redone).
    [$curSql, $curParams] = kbEmbedCurrentSql($conn, kbEmbedConfig($conn), 'c.');
    $sql = "SELECT id, title FROM knowledge_articles
            WHERE id NOT IN (SELECT c.id FROM knowledge_articles c WHERE 1=1" . $curSql . ")"
            . $tenantSql . "
            ORDER BY id";
    $stmt = $conn->prepare($sql);
    $stmt->execute(array_merge($curParams, $tenantParams));
    $articles = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        'success' => true,
        'articles' => $articles
    ]);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
?>
