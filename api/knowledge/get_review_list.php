<?php
/**
 * API Endpoint: Get knowledge articles for review
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/knowledge/visibility.php';
require_once '../../includes/timezone.php';   // DateFmt - the analyst's date format

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
// Was reachable by ANY signed-in analyst with no module check at all.
requireModuleAccessJson('knowledge');

try {
    $conn = connectToDatabase();

    // Everything this analyst may read, applied to BOTH the list and the badge
    // count below — one clause, so the badge cannot disagree with what clicking it
    // returns. 'live' because a review queue is about articles that are actually
    // published: an unpublished draft is not overdue for review, it is unfinished.
    $viewer = KnowledgeViewer::forAnalyst($conn, (int)$_SESSION["analyst_id"]);
    [$tenantSql, $tenantParams] = knowledgeVisibilitySql($conn, $viewer, "ka", ["lifecycle" => "live"]);

    // GH #468: the Feedback tab - articles with an open "not helpful" comment or outdated report.
    require_once '../../includes/knowledge/feedback.php';
    $feedbackReady = knowledgeFeedbackReady($conn);

    // Get filter parameter (all, overdue, upcoming, no_date)
    $filter = $_GET['filter'] ?? 'all';

    $sql = "SELECT
                ka.id,
                ka.title,
                ka.next_review_date,
                ka.owner_id,
                ka.created_datetime,
                ka.modified_datetime,
                owner.full_name as owner_name,
                author.full_name as author_name
            FROM knowledge_articles ka
            LEFT JOIN analysts owner ON ka.owner_id = owner.id
            LEFT JOIN analysts author ON ka.author_id = author.id
            WHERE 1=1";

    switch ($filter) {
        case 'overdue':
            $sql .= " AND ka.next_review_date < DATE(UTC_TIMESTAMP())";
            break;
        case 'upcoming':
            $sql .= " AND ka.next_review_date >= DATE(UTC_TIMESTAMP()) AND ka.next_review_date <= DATE_ADD(UTC_TIMESTAMP(), INTERVAL 30 DAY)";
            break;
        case 'no_date':
            $sql .= " AND ka.next_review_date IS NULL";
            break;
        case 'feedback':   // GH #468
            $sql .= $feedbackReady ? " AND " . knowledgeFeedbackOpenSql('ka') : " AND 1=0";
            break;
        // 'all' shows everything
    }

    $sql .= $tenantSql;

    $sql .= " ORDER BY
                CASE WHEN ka.next_review_date IS NULL THEN 1 ELSE 0 END,
                ka.next_review_date ASC,
                ka.title ASC";

    $stmt = $conn->prepare($sql);
    $stmt->execute($tenantParams);
    $articles = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Format dates for display
    foreach ($articles as &$article) {
        if ($article['next_review_date']) {
            $reviewDate = new DateTime($article['next_review_date']);
            $today = new DateTime('today');
            $article['next_review_date_formatted'] = DateFmt::render($reviewDate, DateFmt::DATE_TEMPLATES[DateFmt::dateKey()]);
            $article['is_overdue'] = $reviewDate < $today;
            $article['days_until_review'] = $today->diff($reviewDate)->days * ($reviewDate < $today ? -1 : 1);
        } else {
            $article['next_review_date_formatted'] = null;
            $article['is_overdue'] = false;
            $article['days_until_review'] = null;
        }
    }

    // Get counts for filter badges
    $countsSql = "SELECT
        COUNT(*) as total,
        SUM(CASE WHEN next_review_date < DATE(UTC_TIMESTAMP()) THEN 1 ELSE 0 END) as overdue,
        SUM(CASE WHEN next_review_date >= DATE(UTC_TIMESTAMP()) AND next_review_date <= DATE_ADD(UTC_TIMESTAMP(), INTERVAL 30 DAY) THEN 1 ELSE 0 END) as upcoming,
        SUM(CASE WHEN next_review_date IS NULL THEN 1 ELSE 0 END) as no_date"
        . ($feedbackReady ? ",
        SUM(CASE WHEN " . knowledgeFeedbackOpenSql('ka') . " THEN 1 ELSE 0 END) as feedback" : ", 0 as feedback") . "
    FROM knowledge_articles ka
    WHERE 1=1" . $tenantSql;
    $countsStmt = $conn->prepare($countsSql);
    $countsStmt->execute($tenantParams);
    $counts = $countsStmt->fetch(PDO::FETCH_ASSOC);

    echo json_encode([
        'success' => true,
        'articles' => $articles,
        'counts' => $counts
    ]);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
?>
