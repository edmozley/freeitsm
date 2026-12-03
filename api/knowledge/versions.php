<?php
/**
 * API Endpoint: an article's saved versions (GH #465) - for the History window.
 *
 *   GET  ?article_id=N              the versions, newest first, the current one first
 *   GET  ?article_id=N&version=V    one version's title and body
 *   POST {action:'restore', article_id, version}
 *                                   put V back; the current text is kept as a version first
 *
 * Who: anyone with Knowledge who may read the article - the same people who may save it
 * (KnowledgeService checks the company and the article's access, and answers "not found"
 * for an article this person cannot read). An old version can hold text that was taken out
 * on purpose, so it is never offered more widely than the article itself.
 *
 * Thin adapter over KnowledgeService::listVersions / getVersion / restoreVersion.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/encryption.php';   // a restore is a save: the embedding step needs decryptValue()
require_once '../../includes/services/knowledge.php';
require_once '../../includes/db_errors.php';

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('knowledge');

try {
    $conn = connectToDatabase();
    $ctx  = ActorContext::fromSession($conn);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrfRequireWriteMethod();
        $in = json_decode(file_get_contents('php://input'), true) ?: [];
        if (($in['action'] ?? '') !== 'restore') {
            echo json_encode(['success' => false, 'error' => 'Unknown action']);
            exit;
        }
        $res = KnowledgeService::restoreVersion($conn, $ctx, (int)($in['article_id'] ?? 0), (int)($in['version'] ?? 0));
        echo json_encode(['success' => true, 'article_id' => $res['id'], 'version' => $res['version']]);
        exit;
    }
    $articleId = (int)($_GET['article_id'] ?? 0);
    if (isset($_GET['version'])) {
        echo json_encode(['success' => true, 'version' => KnowledgeService::getVersion($conn, $ctx, $articleId, (int)$_GET['version'])]);
    } else {
        echo json_encode(['success' => true, 'versions' => KnowledgeService::listVersions($conn, $ctx, $articleId)]);
    }
} catch (ServiceError $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => dbSafeClientMessage($e, 'Could not load the versions.')]);
}
