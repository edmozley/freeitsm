<?php
/**
 * API Endpoint: Get Embedding Stats
 * Returns statistics on how many articles have embeddings
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/knowledge/visibility.php';
require_once '../../includes/rbac.php';
require_once '../../includes/knowledge/kb_embeddings.php';   // GH #449: current = made by the model set now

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

    // Must agree with get_articles_for_embedding.php, which is scoped — otherwise
    // the progress bar counts articles the backfill will never offer, and the
    // totals leak how many articles other companies have.
    [$tenantSql, $tenantParams] = knowledgeVisibilitySql($conn, KnowledgeViewer::forAnalyst($conn, (int)$_SESSION["analyst_id"]), "", ["lifecycle" => "live"]);

    // Get total published articles
    $totalSql = "SELECT COUNT(*) as total FROM knowledge_articles WHERE 1=1" . $tenantSql;
    $totalStmt = $conn->prepare($totalSql);
    $totalStmt->execute($tenantParams);
    $total = $totalStmt->fetch(PDO::FETCH_ASSOC)['total'];

    // With a vector made by the model configured NOW - another model's vector cannot
    // be compared with a question, so it counts as missing (GH #449).
    $cfg = kbEmbedConfig($conn);
    [$curSql, $curParams] = kbEmbedCurrentSql($conn, $cfg);
    $withStmt = $conn->prepare("SELECT COUNT(*) FROM knowledge_articles WHERE 1=1" . $tenantSql . $curSql);
    $withStmt->execute(array_merge($tenantParams, $curParams));
    $withEmbeddings = (int)$withStmt->fetchColumn();

    // ...and how many of the missing ones have an OLD model's vector, so the page can
    // say "made with a different model" rather than "not embedded".
    $anyStmt = $conn->prepare("SELECT COUNT(*) FROM knowledge_articles WHERE 1=1" . $tenantSql . " AND embedding IS NOT NULL AND LENGTH(embedding) > 0");
    $anyStmt->execute($tenantParams);
    $stale = max(0, (int)$anyStmt->fetchColumn() - $withEmbeddings);

    $missing = aiEmbeddingMissing($cfg);
    echo json_encode([
        'success' => true,
        'stats' => [
            'total' => (int)$total,
            'with_embeddings' => $withEmbeddings,
            'without_embeddings' => (int)$total - $withEmbeddings,
            'other_model' => $stale,
        ],
        // Generate is only offered when it can work (GH #449).
        'usable' => $missing === null,
        'reason' => $missing === null ? null : kbEmbedMissingMessage($missing),
        'model'  => kbEmbedModelId($cfg),
    ]);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
?>
