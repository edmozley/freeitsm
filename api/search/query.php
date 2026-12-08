<?php
/**
 * API: Global Search for the results page (search/index.php).
 *
 * GET q (the box text, keywords included), offset (single-group paging),
 * sort (relevance | newest).
 * Searches every company the signed-in analyst may access, through
 * GlobalSearchService - the same service as GET /api/v1/search. Permission is
 * applied inside the search (includes/search/search.php), never here.
 *
 * 404 while Global Search is switched off (System → Search).
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/timezone.php';
require_once '../../includes/i18n.php';
require_once '../../includes/search/global.php';
require_once '../../includes/services/search.php';

header('Content-Type: application/json');

// Any module Global Search covers; each one is gated again, per row, in the query.
requireAnyModuleAccessJson(['tickets', 'tasks', 'changes', 'problems', 'contracts', 'projects', 'knowledge']);

try {
    $conn = connectToDatabase();
    if (!globalSearchEnabled($conn)) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'disabled']);
        exit;
    }
    Tz::init();
    I18n::initFromSession();

    $analystId = (int)$_SESSION['analyst_id'];
    // is_string first: ?q[]=x is an array, and casting one prints a warning before the JSON.
    $q = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';   // the service cuts it to MAX_QUERY_LENGTH
    $res = GlobalSearchService::search($conn, searchScopeForAnalystAllCompanies($conn, $analystId), $q, [
        'limit'  => 20,
        'offset' => (int)($_GET['offset'] ?? 0),
        'top'    => 3,
        'tz'     => Tz::current(),
        'sort'   => is_string($_GET['sort'] ?? null) ? $_GET['sort'] : '',   // anything but 'newest' is relevance
    ]);
    echo json_encode(['success' => true] + $res + [
        'index_current' => searchIndexCurrent($conn),
        'is_admin'      => analystIsAdmin($conn, $analystId),
    ]);
} catch (Throwable $e) {
    error_log('[api/search/query] ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'failed']);
}
