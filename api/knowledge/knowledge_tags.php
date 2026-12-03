<?php
/**
 * API Endpoint: Get all knowledge base tags with article counts
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/knowledge/visibility.php';

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
// Was reachable by ANY signed-in analyst with no module check at all. Matches the
// list endpoint, which this must agree with (see the count note below).
requireAnyModuleAccessJson(['knowledge', 'tickets', 'lms'], null, 'knowledge');   // owner: GH #217

try {
    $conn = connectToDatabase();

    // GH #463: list and delete the tags no article uses. Knowledge administrators only.
    // "Unused" is decided HERE from knowledge_article_tags - every article, archived and
    // draft included - never from the sidebar's count, which leaves out archived articles
    // and the ones this analyst may not see. The delete re-checks each id, so a tag that
    // gained an article between the question and the answer is kept.
    $action = $_SERVER['REQUEST_METHOD'] === 'POST'
        ? ((json_decode((string)file_get_contents('php://input'), true) ?: [])['action'] ?? '')
        : ($_GET['action'] ?? '');
    if ($action === 'unused' || $action === 'delete_unused') {
        $viewer = KnowledgeViewer::forAnalyst($conn, (int)$_SESSION['analyst_id']);
        if (!knowledgeViewerHasAdminFloor($conn, $viewer)) {
            echo json_encode(['success' => false, 'error' => 'Only a Knowledge administrator can delete tags.']);
            exit;
        }
        $unusedSql = "FROM knowledge_tags t
                      WHERE NOT EXISTS (SELECT 1 FROM knowledge_article_tags kat WHERE kat.tag_id = t.id)";
        if ($action === 'unused') {
            $rows = $conn->query("SELECT t.id, t.name $unusedSql ORDER BY t.name")->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode(['success' => true, 'tags' => $rows]);
            exit;
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            echo json_encode(['success' => false, 'error' => 'Use POST.']);
            exit;
        }
        $body = json_decode((string)file_get_contents('php://input'), true) ?: [];
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)($body['ids'] ?? [])), fn($i) => $i > 0)));
        $deleted = 0;
        if ($ids) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            $st = $conn->prepare("DELETE t $unusedSql AND t.id IN ($in)");
            $st->execute($ids);
            $deleted = $st->rowCount();
        }
        echo json_encode(['success' => true, 'deleted' => $deleted, 'kept' => count($ids) - $deleted]);
        exit;
    }

    // article_count must match exactly what knowledge_articles.php returns
    // for the list view — same WHERE clause, including the company scope —
    // otherwise clicking a tag appears to show fewer matches than its sidebar
    // count suggests, and the counts themselves would leak how many articles
    // other companies have.
    // ⚠️ 'unarchived', matching knowledge_articles.php EXACTLY — and it did not.
    // The count required is_published = 1 while the list deliberately SHOWS
    // unpublished drafts (the assistant writes them, and a draft nobody can find
    // is a draft nobody publishes). So a tagged draft was listed but not
    // counted, and clicking a tag returned MORE articles than its badge claimed.
    // The comment above already said the two must share a clause; now they
    // literally do, because both ask this one function for it.
    $viewer = KnowledgeViewer::forAnalyst($conn, (int)$_SESSION['analyst_id']);
    [$visSql, $visParams] = knowledgeVisibilitySql($conn, $viewer, 'ka', ['lifecycle' => 'unarchived']);

    $sql = "SELECT t.id, t.name,
                   (SELECT COUNT(*) FROM knowledge_article_tags kat
                    INNER JOIN knowledge_articles ka ON ka.id = kat.article_id
                    WHERE kat.tag_id = t.id
                      $visSql) as article_count
            FROM knowledge_tags t
            ORDER BY t.name";

    $stmt = $conn->prepare($sql);
    $stmt->execute($visParams);
    $tags = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        'success' => true,
        'tags' => $tags
    ]);

} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}

?>
