<?php
/**
 * API: a picture in a news story, for analysts (wiki News-Design).
 *
 *   GET  ?id=N                                  the picture, if this analyst may see its story
 *   POST multipart: story_id, image (a file)    store one on a story this analyst may change
 *
 * Stored by uploadStoreFile() under a random name in the news-images file store; never SVG.
 * The portal has its own endpoint (self-service/news-image.php) that checks the PERSON may see
 * the story. TRAP: never serve a picture by its stored name or path - always by id, through a
 * check on its story.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/rbac.php';
require_once '../../includes/service_context.php';
require_once '../../includes/services/news.php';

if (!isset($_SESSION['analyst_id'])) { http_response_code(401); exit; }
requireModuleAccessJson('news');
$conn = connectToDatabase();
$aid = (int)$_SESSION['analyst_id'];

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $img = NewsService::ready($conn) ? NewsService::imageFile($conn, (int)($_GET['id'] ?? 0)) : null;
    if (!$img || !NewsService::canSee($conn, $aid, $img['story_id'])) { http_response_code(404); exit; }
    header('Content-Type: ' . $img['mime']);
    header('Content-Length: ' . filesize($img['path']));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=86400');
    readfile($img['path']);
    exit;
}

header('Content-Type: application/json');
try {
    csrfRequireWriteMethod();
    requireModuleWriteJson('news');
    if (!isset($_FILES['image'])) throw new ServiceError('validation', 'missing_field', 'No picture was chosen.');
    $out = NewsService::storeImage($conn, ActorContext::fromSession($conn), (int)($_POST['story_id'] ?? 0), $_FILES['image']);
    echo json_encode(['success' => true, 'image' => $out]);
} catch (ServiceError $e) {
    http_response_code(serviceErrorHttpStatus($e->kind));
    echo json_encode(['success' => false, 'error' => $e->getMessage(), 'code' => $e->errorCode]);
} catch (Throwable $e) {
    error_log('api/news/image.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Something went wrong. Please try again.']);
}
