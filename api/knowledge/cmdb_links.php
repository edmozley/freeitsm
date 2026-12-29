<?php
/**
 * API: knowledge articles linked to a CMDB configuration item (GH #639).
 *
 *   GET  ?ci=N                        -> {ready, articles:[{id,title,audience,is_published,linked_by,linked_at}]}
 *   GET  ?ci=N&pick=1&q=text          -> {articles:[{id,title}]}   readable, not yet linked
 *   POST {action:'link'|'unlink', ci, article}
 *
 * Needs Knowledge and the CMDB. Every rule - only articles the analyst may read, only CIs they can
 * reach, not with read-only CMDB access - is in includes/knowledge/cmdb_links.php.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/knowledge/cmdb_links.php';

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('knowledge');
requireModuleAccessJson('cmdb');

try {
    $conn = connectToDatabase();
    $analystId = (int)$_SESSION['analyst_id'];
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $ci = (int)($_GET['ci'] ?? 0);
        if (!empty($_GET['pick'])) {
            echo json_encode(['success' => true, 'articles' => kbCmdbSearch($conn, $analystId, $ci, (string)($_GET['q'] ?? ''))]);
        } else {
            echo json_encode(['success' => true, 'ready' => kbCmdbReady($conn), 'articles' => kbCmdbArticlesFor($conn, $analystId, $ci)]);
        }
        exit;
    }
    csrfRequireWriteMethod();
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = (string)($in['action'] ?? '');
    if ($action !== 'link' && $action !== 'unlink') throw new ServiceError('validation', 'invalid_field', 'Invalid action.');
    kbCmdbSetLink($conn, ActorContext::fromSession($conn), (int)($in['article'] ?? 0), (int)($in['ci'] ?? 0), $action === 'link');
    echo json_encode(['success' => true]);
} catch (ServiceError $e) {
    http_response_code(serviceErrorHttpStatus($e->kind));
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Exception $e) {
    error_log('[knowledge/cmdb_links] ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Could not change the link.']);
}
