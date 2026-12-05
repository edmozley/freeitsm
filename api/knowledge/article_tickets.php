<?php
/**
 * API: the tickets that used a Knowledge article (GH #467).
 *
 * GET ?id=N -> { success, ready, total, tickets: [{id, ticket_number, subject, status, source, created_datetime}] }
 *
 * total counts every ticket (outside the bin); the list is only the tickets this
 * analyst may open - company and department, as everywhere (ticketScopeFilter).
 * Needs Knowledge and read access to the article; Tickets access for the list.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/knowledge/ticket_articles.php';

header('Content-Type: application/json');
if (!isset($_SESSION['analyst_id'])) { echo json_encode(['success' => false, 'error' => 'Not authenticated']); exit; }
requireModuleAccessJson('knowledge');

try {
    $conn = connectToDatabase();
    $me = (int)$_SESSION['analyst_id'];
    $id = (int)($_GET['id'] ?? 0);
    if ($id <= 0 || !knowledgeCanRead($conn, KnowledgeViewer::forAnalyst($conn, $me), $id, ['lifecycle' => 'any'])) {
        echo json_encode(['success' => false, 'error' => 'Article not found']);
        exit;
    }
    if (!ticketArticlesReady($conn)) { echo json_encode(['success' => true, 'ready' => false, 'total' => 0, 'tickets' => []]); exit; }
    $r = ticketArticleTickets($conn, $id, $me);
    if (!analystCanAccessModule($conn, $me, 'tickets')) $r['tickets'] = [];
    echo json_encode(['success' => true, 'ready' => true] + $r);
} catch (Throwable $e) {
    error_log('article_tickets: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'The tickets could not be read.']);
}
