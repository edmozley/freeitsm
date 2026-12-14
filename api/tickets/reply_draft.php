<?php
/**
 * API: the signed-in analyst's draft of a reply or forward on one ticket (GH #563).
 *
 *   GET  ?ticket_id=N&mode=reply|forward      -> { success, enabled, draft: {to, cc, subject, body, updated} | null }
 *   POST {ticket_id, mode, to, cc, subject, body}   keep it   -> { success, saved_at }
 *   POST {ticket_id, mode, discard: true}           forget it -> { success }
 *
 * Module access, then analystCanAccessTicket() - a draft names a ticket, and a
 * ticket the analyst cannot open is not one they can write to. Every row is keyed
 * on the SESSION's analyst id (see includes/ticket_reply_drafts.php), so nobody
 * can read or overwrite somebody else's draft by changing an id.
 *
 * With Tickets -> Settings -> "Keep unsent replies as drafts" off: GET answers
 * enabled = false and no draft, POST saves nothing (a discard still works).
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/rbac.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/ticket_reply_drafts.php';

header('Content-Type: application/json');
if (!isset($_SESSION['analyst_id'])) { http_response_code(401); echo json_encode(['success' => false, 'error' => 'Not authenticated']); exit; }
requireModuleAccessJson('tickets');

try {
    $conn      = connectToDatabase();
    $analystId = (int)$_SESSION['analyst_id'];
    $isPost    = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
    $in        = $isPost ? (json_decode(file_get_contents('php://input'), true) ?: []) : $_GET;

    $ticketId = (int)($in['ticket_id'] ?? 0);
    $mode     = (string)($in['mode'] ?? '');
    if ($ticketId <= 0 || !in_array($mode, TICKET_REPLY_DRAFT_MODES, true)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'A ticket and reply or forward are needed.']);
        exit;
    }
    if (!analystCanAccessTicket($conn, $analystId, $ticketId)) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Ticket not found']);
        exit;
    }

    $enabled = ticketReplyDraftsOn($conn) && ticketReplyDraftsAvailable($conn);

    if (!$isPost) {
        echo json_encode(['success' => true, 'enabled' => $enabled,
                          'draft' => $enabled ? ticketReplyDraftGet($conn, $analystId, $ticketId, $mode) : null]);
        exit;
    }

    // Discard works even with drafts switched off, so one kept before can still go.
    if (!empty($in['discard'])) {
        ticketReplyDraftDelete($conn, $analystId, $ticketId, $mode);
        echo json_encode(['success' => true]);
        exit;
    }
    if (!$enabled) {
        echo json_encode(['success' => false, 'code' => 'off', 'error' => 'Drafts are switched off in Tickets -> Settings.']);
        exit;
    }

    try {
        $at = ticketReplyDraftSave($conn, $analystId, $ticketId, $mode, [
            'to' => $in['to'] ?? '', 'cc' => $in['cc'] ?? '', 'subject' => $in['subject'] ?? '', 'body' => $in['body'] ?? '',
        ]);
    } catch (InvalidArgumentException $e) {
        echo json_encode(['success' => false, 'code' => $e->getMessage() === 'too_big' ? 'too_big' : 'invalid',
                          'error' => $e->getMessage() === 'too_big' ? 'This reply is too large to keep as a draft.' : 'That draft could not be kept.']);
        exit;
    }
    echo json_encode(['success' => true, 'saved_at' => $at]);

} catch (Throwable $e) {
    error_log('reply_draft: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'The draft could not be kept.']);
}
