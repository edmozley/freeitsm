<?php
/**
 * Self-Service Portal - a picture in a news story (wiki News-Design).
 *
 *   news-image.php?id=N   the picture, if THIS person may see its story now
 *
 * TRAP: always by id, through NewsService::userCanSee() on the picture's own story - never by a
 * stored name or path. A picture from a story aimed at another company must stay invisible.
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start(['read_and_close' => true]);
}
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/news.php';

if (empty($_SESSION['ss_user_id'])) { http_response_code(401); exit; }
$conn = connectToDatabase();
if (!portalModuleOn('news') || !NewsService::ready($conn)) { http_response_code(404); exit; }
$img = NewsService::imageFile($conn, (int)($_GET['id'] ?? 0));
if (!$img || !NewsService::userCanSee($conn, (int)$_SESSION['ss_user_id'], $img['story_id'])) { http_response_code(404); exit; }
header('Content-Type: ' . $img['mime']);
header('Content-Length: ' . filesize($img['path']));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=86400');
readfile($img['path']);
