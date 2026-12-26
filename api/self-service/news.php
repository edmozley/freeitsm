<?php
/**
 * API: News on the self-service portal (wiki News-Design).
 *
 *   GET  ?action=list[&topic_id=&limit=]   the stories this person may see
 *   POST {action: confirm, id}              "I've read this" - returns confirmed_utc
 *
 * Everything is NewsService's decision for this person (forUser / confirm): a story they may
 * not see is never returned, and cannot be confirmed.
 */
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/services/news.php';
header('Content-Type: application/json');

if (empty($_SESSION['ss_user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Not signed in']);
    exit;
}
$userId = (int)$_SESSION['ss_user_id'];
session_write_close();

try {
    $conn = connectToDatabase();
    requireModuleOnJson($conn, 'news');
    if (!NewsService::ready($conn)) {
        echo json_encode(['success' => false, 'error' => 'News is not set up yet.']);
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        echo json_encode(['success' => true, 'stories' => NewsService::forUser($conn, $userId, ['topic_id' => (int)($_GET['topic_id'] ?? 0), 'limit' => (int)($_GET['limit'] ?? 20)])]);
        exit;
    }
    csrfRequireWriteMethod();
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    if (($in['action'] ?? '') !== 'confirm') throw new ServiceError('validation', 'invalid_field', 'Unknown action.');
    echo json_encode(['success' => true, 'confirmed_utc' => NewsService::confirm($conn, $userId, (int)($in['id'] ?? 0))]);
} catch (ServiceError $e) {
    http_response_code(serviceErrorHttpStatus($e->kind));
    echo json_encode(['success' => false, 'error' => $e->getMessage(), 'code' => $e->errorCode]);
} catch (Throwable $e) {
    error_log('api/self-service/news.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Something went wrong. Please try again.']);
}
