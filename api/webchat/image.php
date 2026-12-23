<?php
/**
 * PUBLIC endpoint: one Knowledge picture for a web chat conversation (GH #605).
 *
 * POST {"key", "token", "id"} - id is the picture's reference: "N" for a stored picture
 * (knowledge_images), "e<article id>-<sha1>" for one embedded in the article, which is
 * every picture added in the editor (includes/webchat/images.php). The widget fetches the picture with the chat's token in the
 * body (never in an address, which would end up in logs and history) and shows it from a
 * blob. A picture is served only when ALL of these hold (includes/webchat/images.php):
 *   - the widget is active and the request comes from an allowed website (the usual guard);
 *   - the token is a conversation of this widget;
 *   - the widget's "Show pictures from the articles in answers" is on;
 *   - the picture was chosen for one of THIS conversation's answers (webchat_answer_images,
 *     webchat_answer_embedded_images);
 *   - a web chat visitor may still read its article - live, public, the widget's company
 *     (KnowledgeViewer::forWebChat());
 *   - an embedded picture is still in the article and really is PNG, JPEG, GIF or WebP.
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
$ref     = webchatParsePictureRef(trim((string) ($data['id'] ?? '')));

$widget = webchatPublicResolve($conn, $key);

try {
    if (!$ref || !webchatImagesAllowed($conn, $widget) || !moduleIsEnabled($conn, 'knowledge')) {
        throw new RuntimeException('Unavailable');
    }
    $conv = webchatLoadConversation($conn, $token, (int) $widget['channel_id']);
    if (!$conv) throw new RuntimeException('Unavailable');
    $tenantId = ($widget['tenant_id'] ?? null) !== null ? (int) $widget['tenant_id'] : null;
    $viewer   = KnowledgeViewer::forWebChat($conn, $tenantId);
    if ($ref[0] === 'stored') {
        if (!webchatConversationMayView($conn, (int) $conv['id'], $ref[1])) throw new RuntimeException('Unavailable');
        $row = KnowledgeImageService::load($conn, $viewer, $ref[1], 'live');
        KnowledgeImageService::serve($row);
    } else {
        [, $articleId, $hash] = $ref;
        if (!webchatConversationMayViewEmbedded($conn, (int) $conv['id'], $articleId, $hash)
            || !knowledgeCanRead($conn, $viewer, $articleId, ['lifecycle' => 'live'])) {
            throw new RuntimeException('Unavailable');
        }
        $pic = webchatEmbeddedPicture($conn, $articleId, $hash);
        if (!$pic) throw new RuntimeException('Unavailable');
        // The same headers as KnowledgeImageService::serve().
        header('Content-Type: ' . $pic['mime']);
        header('Content-Length: ' . strlen($pic['bytes']));
        header('Content-Disposition: inline');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        header('Content-Security-Policy: default-src \'none\'; sandbox');
        echo $pic['bytes'];
    }
} catch (Throwable $e) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: private, no-store');
    echo 'Not found';
}
