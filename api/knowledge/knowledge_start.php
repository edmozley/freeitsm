<?php
/**
 * API: the Knowledge start page (GH #480) - what an analyst usually wants first.
 *
 * GET -> { success, recent, mine, drafts, most_read, pinned, pins_ready }
 *
 *   recent     the 15 articles changed last
 *   mine       articles I own, overdue then soon-due reviews first, then by title
 *   drafts     unpublished articles I wrote
 *   most_read  the 10 most read in the last 30 days (knowledge_audit 'view' rows,
 *              each reader once a day, analysts and portal readers together)
 *   pinned     the articles I pinned (knowledge_pins), newest pin first
 *
 * EVERY LIST goes through knowledgeVisibilitySql() inside its own query - the same
 * clause the article list uses - so the start page never shows a title the analyst
 * could not open. Archived articles are left out ('unarchived' keeps drafts).
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/knowledge/visibility.php';
require_once '../../includes/knowledge/review_state.php';

header('Content-Type: application/json');
requireAnyModuleAccessJson(['knowledge'], null, 'knowledge');

try {
    $conn = connectToDatabase();
    $me = (int)$_SESSION['analyst_id'];
    $viewer = KnowledgeViewer::forAnalyst($conn, $me);
    [$vis, $visParams] = knowledgeVisibilitySql($conn, $viewer, 'a', ['lifecycle' => 'unarchived']);
    $cols = "a.id, a.title, a.folder_id, a.modified_datetime, a.is_published, a.owner_id, " . knowledgeReviewStateSql('a') . " AS review_state";
    $list = function (string $where, array $params, string $order, int $limit, string $extraCols = '', string $join = '') use ($conn, $cols, $vis, $visParams): array {
        $st = $conn->prepare("SELECT $cols$extraCols FROM knowledge_articles a$join WHERE 1=1$vis$where ORDER BY $order LIMIT $limit");
        $st->execute(array_merge($visParams, $params));
        return $st->fetchAll(PDO::FETCH_ASSOC);
    };

    $recent = $list('', [], 'a.modified_datetime DESC', 15);
    $mine   = $list(' AND a.owner_id = ?', [$me],
        "CASE " . knowledgeReviewStateSql('a') . " WHEN 'overdue' THEN 0 WHEN 'soon' THEN 1 ELSE 2 END, a.title", 30);
    $drafts = $list(' AND a.is_published = 0 AND a.author_id = ?', [$me], 'a.modified_datetime DESC', 20);

    // Reads in the last 30 days - knowledge_audit records each reader once a day.
    $mostRead = $list('', [], 'r.read_count DESC, a.title', 10, ', r.read_count',
        " JOIN (SELECT object_id, COUNT(*) AS read_count FROM knowledge_audit
                 WHERE object_type = 'article' AND action = 'view' AND created_datetime >= UTC_TIMESTAMP() - INTERVAL 30 DAY
                 GROUP BY object_id) r ON r.object_id = a.id");

    // Pins: before Database Verification the table is missing - say so, list nothing.
    $pinned = []; $pinsReady = true;
    try {
        $pinned = $list('', [], 'p.created_datetime DESC', 50, '',
            " JOIN knowledge_pins p ON p.article_id = a.id AND p.analyst_id = " . $me);
    } catch (PDOException $e) {
        $pinsReady = false;
    }

    echo json_encode(['success' => true, 'recent' => $recent, 'mine' => $mine, 'drafts' => $drafts,
                      'most_read' => $mostRead, 'pinned' => $pinned, 'pins_ready' => $pinsReady]);
} catch (Throwable $e) {
    error_log('knowledge_start: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'The start page could not be read.']);
}
