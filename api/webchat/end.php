<?php
/**
 * PUBLIC endpoint: the visitor ends the chat (GH #605).
 *
 * Only when the widget allows it ("Let the visitor end the chat"). Needs the conversation
 * token, like every call about a conversation. Ending stops the conversation taking any
 * more messages, notes it on the ticket, and - if the widget says so, and no person has
 * been asked for or has joined - sets the ticket's status (includes/webchat/end_chat.php).
 * Idempotent: ending an ended chat reports success and changes nothing.
 *
 * Never says which status the ticket took: that is the service desk's business, not the
 * visitor's.
 */
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/webchat/public.php';
require_once '../../includes/webchat/end_chat.php';

webchatHandlePreflight();

$conn = connectToDatabase();
$data = json_decode(file_get_contents('php://input'), true) ?: [];

$key   = trim((string) ($data['key'] ?? ''));
$token = trim((string) ($data['token'] ?? ''));

$widget = webchatPublicResolve($conn, $key);
if (!webchatEndAllowed($conn, $widget)) {
    webchatFail('Ending the chat is not available here', 400);
}

$conv = webchatLoadConversation($conn, $token, (int) $widget['channel_id']);
if (!$conv) {
    webchatFail('Chat session not found — please refresh and start again', 404);
}

webchatEndChat($conn, $widget, $conv);

echo json_encode(['success' => true, 'ended' => true]);
