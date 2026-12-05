<?php
/**
 * API: the Knowledge articles a ticket used (GH #467).
 *
 * GET  ?ticket_id=N                               -> { success, ready, articles: [{id, title, readable, source, created_datetime}] }
 * GET  ?ticket_id=N&pick=1&for=requester|analyst&q= -> { success, articles: [{id, title, url}] }
 *        requester: only what the ticket's requester can read in the portal, with the full portal address (a reply);
 *        analyst:   what this analyst may read, with the Knowledge link (a note, or Link to...)
 * POST { ticket_id, article_id, action: 'link' | 'unlink' }
 *
 * Needs Tickets and Knowledge, and access to the ticket (company and department).
 * The rules live in includes/knowledge/ticket_articles.php.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/knowledge/ticket_articles.php';

header('Content-Type: application/json');
if (!isset($_SESSION['analyst_id'])) { echo json_encode(['success' => false, 'error' => 'Not authenticated']); exit; }
requireModuleAccessJson('tickets');
requireModuleAccessJson('knowledge');

try {
    $conn = connectToDatabase();
    $me = (int)$_SESSION['analyst_id'];
    $post = $_SERVER['REQUEST_METHOD'] === 'POST';
    $in = $post ? (json_decode(file_get_contents('php://input'), true) ?: []) : $_GET;
    $ticketId = (int)($in['ticket_id'] ?? 0);
    if ($ticketId <= 0 || !analystCanAccessTicket($conn, $me, $ticketId)) {
        echo json_encode(['success' => false, 'error' => 'Ticket not found']);
        exit;
    }
    if ($post) {
        if (!ticketArticlesReady($conn)) throw new RuntimeException('Run Database Verification first.');
        $articleId = (int)($in['article_id'] ?? 0);
        if (($in['action'] ?? '') === 'unlink') {
            ticketArticlesUnlink($conn, $ticketId, $articleId);
        } else {
            // By hand: only an article this analyst may read.
            if (!knowledgeCanRead($conn, KnowledgeViewer::forAnalyst($conn, $me), $articleId)) {
                echo json_encode(['success' => false, 'error' => 'Article not found']);
                exit;
            }
            ticketArticlesRecord($conn, $ticketId, [$articleId], 'manual', $me);
        }
        echo json_encode(['success' => true, 'ready' => true, 'articles' => ticketArticlesFor($conn, $ticketId, $me)]);
        exit;
    }
    if (!empty($in['pick'])) {
        $for = ($in['for'] ?? '') === 'requester' ? 'requester' : 'analyst';
        echo json_encode(['success' => true, 'articles' => ticketArticleSearch($conn, $ticketId, $me, $for, trim((string)($in['q'] ?? '')))]);
        exit;
    }
    echo json_encode(['success' => true, 'ready' => ticketArticlesReady($conn), 'articles' => ticketArticlesFor($conn, $ticketId, $me)]);
} catch (Throwable $e) {
    error_log('ticket_articles: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => $e instanceof RuntimeException ? $e->getMessage() : 'The articles could not be read.']);
}
