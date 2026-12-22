<?php
/**
 * PUBLIC endpoint: one Knowledge picture for a web chat conversation (GH #605).
 *
 * POST {"key", "token", "id"} - the widget fetches the picture with the chat's token in the
 * body (never in an address, which would end up in logs and history) and shows it from a
 * blob. A picture is served only when ALL of these hold (includes/webchat/images.php):
 *   - the widget is active and the request comes from an allowed website (the usual guard);
 *   - the token is a conversation of this widget;
 *   - the widget's "Show pictures from the articles in answers" is on;
 *   - the picture was chosen for one of THIS conversation's answers (webchat_answer_images);
 *   - a web chat visitor may still read its article - live, public, the widget's company
 *     (KnowledgeImageService::load() with KnowledgeViewer::forWebChat()).
 * Anything else is the same plain 404, so nothing can be learned by trying ids.
 */
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/webchat/public.php';
require_once '../../includes/webchat/images.php';
require_once '../../includes/services/knowledge_images.php';
require_once '../../includes/knowledge/visibility.php';

webchatHandlePreflight();

$conn = connectToDatabase();
$data = json_decode(file_get_contents('php://input'), true) ?: [];
$key     = trim((string) ($data['key'] ?? ''));
$token   = trim((string) ($data['token'] ?? ''));
$imageId = (int) ($data['id'] ?? 0);

$widget = webchatPublicResolve($conn, $key);

try {
    if ($imageId <= 0 || !webchatImagesAllowed($conn, $widget) || !moduleIsEnabled($conn, 'knowledge')) {
        throw new RuntimeException('Unavailable');
    }
    $conv = webchatLoadConversation($conn, $token, (int) $widget['channel_id']);
    if (!$conv || !webchatConversationMayView($conn, (int) $conv['id'], $imageId)) {
        throw new RuntimeException('Unavailable');
    }
    $tenantId = ($widget['tenant_id'] ?? null) !== null ? (int) $widget['tenant_id'] : null;
    $row = KnowledgeImageService::load($conn, KnowledgeViewer::forWebChat($conn, $tenantId), $imageId, 'live');
    KnowledgeImageService::serve($row);
} catch (Throwable $e) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: private, no-store');
    echo 'Not found';
}
