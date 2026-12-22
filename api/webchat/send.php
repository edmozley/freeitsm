<?php
/**
 * PUBLIC endpoint: a visitor sends a message.
 *
 * Two shapes, chosen by the widget's config:
 *
 *  • Plain widget (ai_enabled = 0) — the message is ingested straight onto the ticket
 *    membrane (creating the ticket on the first message), exactly like an email or
 *    WhatsApp message. When outside business hours it still becomes a ticket, and the
 *    offline message is returned so the visitor knows it'll be answered later.
 *
 *  • AI widget (ai_enabled = 1) — webchat_messages is the visitor-facing transcript.
 *    The message is recorded there, and (in assist mode, or once escalated, or when
 *    closed) also ingested onto a ticket so an analyst has the full picture. While open
 *    and not yet handed to a human, the KB-grounded AI drafts a reply.
 *
 * Needs the conversation token.
 */
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/webchat/public.php';

webchatHandlePreflight();

$conn = connectToDatabase();
$data = json_decode(file_get_contents('php://input'), true) ?: [];

$key     = trim((string) ($data['key'] ?? ''));
$token   = trim((string) ($data['token'] ?? ''));
$message = trim((string) ($data['message'] ?? ''));

$widget = webchatPublicResolve($conn, $key);

if ($message === '') {
    webchatFail('Message is empty');
}
$message = mb_substr($message, 0, 5000);

$conv = webchatLoadConversation($conn, $token, (int) $widget['channel_id']);
if (!$conv) {
    webchatFail('Chat session not found — please refresh and start again', 404);
}
// GH #605: an ended chat takes no more messages - a new chat is a new ticket.
require_once '../../includes/webchat/end_chat.php';
if (webchatIsEnded($conv)) {
    webchatFail('This chat has ended. Start a new chat to carry on.', 409);
}

webchatRateLimitSend($conn, (int) ($conv['ticket_id'] ?? 0));

// The messaging_channels row (id / name / tenant_id) is what the ingest helper needs.
$channel = loadMessagingChannel($conn, (int) $widget['channel_id']);
if (!$channel) {
    webchatFail('This chat widget is no longer available', 410);
}

$aiEnabled = !empty($widget['ai_enabled']);
$mode      = (($widget['ai_mode'] ?? 'assist') === 'deflect') ? 'deflect' : 'assist';
$calId     = ($widget['business_calendar_id'] ?? null) !== null ? (int) $widget['business_calendar_id'] : null;
$isOpen    = webchatIsOpenNow($conn, $calId);
$hasTicket = !empty($conv['ticket_id']);
$offline   = webchatOfflineMessage($widget); // custom message, or a sensible default

$resp = ['success' => true];

if (!$aiEnabled) {
    // ---- Plain widget: every message is a ticket message. --------------------
    $emailId = null;
    $resp['ticket_id'] = webchatIngestMessage($conn, $conv, $channel, $message, $emailId);
    $resp['msg_id']    = $emailId; // emails.id — the plain-widget poll cursor
    if (!$isOpen && $offline !== '') {
        $resp['notice'] = $offline;
    }
    echo json_encode($resp);
    exit;
}

// ---- AI widget: webchat_messages is the transcript the visitor sees. ---------
require_once '../../includes/webchat/ai.php';

// Conversation history BEFORE recording this turn (so the AI prompt isn't handed the
// latest message twice — webchatAiReply appends it itself).
$history = [];
foreach (webchatGetMessages($conn, (int) $conv['id']) as $m) {
    $history[] = [
        'sender' => $m['sender'] === 'visitor' ? 'visitor' : 'agent',
        'body'   => (string) $m['body'],
    ];
}

// The webchat_messages id of the visitor's message is the AI-widget poll cursor — the
// widget advances past it so its optimistic echo isn't re-fetched as a duplicate.
$resp['msg_id'] = webchatAddMessage($conn, (int) $conv['id'], 'visitor', $message);

// Does this message also land on a ticket now? assist always; deflect only once the
// visitor has escalated (hasTicket) or when we're closed (capture to answer later).
if ($mode === 'assist' || !$isOpen || $hasTicket) {
    $ticketId = webchatIngestMessage($conn, $conv, $channel, $message);
    $conv['ticket_id'] = $ticketId;
    $resp['ticket_id'] = $ticketId;
}

// The AI answers only while open and while the conversation is still bot-handled — never
// after a hand-off to a human (deflect + already ticketed), and never out of hours.
$aiShouldAnswer = $isOpen && ($mode === 'assist' || !$hasTicket);
// GH #217: the AI answers from the knowledge base, so not while Knowledge is
// switched off for the install - the visitor reaches a person as usual.
if (!moduleIsEnabled($conn, 'knowledge')) $aiShouldAnswer = false;

// GH #525: hard limits, in code. Once a person has been asked for or has joined, the AI
// says nothing more (assist mode too). Once it has offered a person after its last
// allowed answer, the visitor writing again IS the answer: they are handed over -
// so a "yes" no longer goes nowhere.
require_once '../../includes/webchat/handoff.php';
$personOffered = !empty($widget['ai_offer_agent']);
if ($aiShouldAnswer && !webchatAiMayAnswer($conv)) $aiShouldAnswer = false;
if ($aiShouldAnswer && !empty($conv['handoff_offered_datetime'])) {
    $resp['ticket_id'] = webchatHandOff($conn, $conv, $channel, $personOffered);
    // In deflect mode the ticket was made just now from the transcript, this message included.
    $aiShouldAnswer = false;
}
$maxReplies = (int) ($widget['ai_max_replies'] ?? 0);
if ($aiShouldAnswer && $maxReplies > 0 && webchatAiReplyCount($conn, (int) $conv['id']) >= $maxReplies) {
    webchatOfferHandOff($conn, $conv, $personOffered);
    $aiShouldAnswer = false;
}

if ($aiShouldAnswer) {
    // Scope the knowledge search to the widget's company — the same tenant_id that
    // already routes the ticket (see webchatIngestMessage). Otherwise this client's
    // visitor can be answered out of another client's knowledge base.
    $aiTenantId = ($channel['tenant_id'] ?? null) !== null ? (int) $channel['tenant_id'] : null;
    $endAllowed = webchatEndAllowed($conn, $widget);   // GH #605
    $withPictures = webchatImagesAllowed($conn, $widget);   // GH #605: pictures from the articles
    $r = webchatAiReply($conn, $message, $history, $aiTenantId, $personOffered, $endAllowed, $withPictures);
    // GH #605: the AI offers to end the chat with a token the code acts on - never shown.
    if ($r['ok']) {
        [$r['answer'], $offersEnd] = webchatStripEndOffer($r['answer']);
        if ($offersEnd && $endAllowed && str_contains($r['answer'], WEBCHAT_HANDOFF_TOKEN) === false) {
            webchatMarkEndOffered($conn, $conv);
            $resp['end_offered'] = true;
        }
    }
    // GH #525: the visitor asked for a person, or agreed to one - the AI answers with the
    // hand-off token instead of words, and the code does the handing over.
    if ($r['ok'] && str_contains($r['answer'], WEBCHAT_HANDOFF_TOKEN)) {
        $resp['ticket_id'] = webchatHandOff($conn, $conv, $channel, $personOffered);
        $r['answer'] = '';
    }
    if ($r['ok'] && $r['answer'] !== '') {
        // Learning from web chats, stage 3: which articles this answer came from.
        webchatAiRecordArticles($conn, (int) $conv['id'], $r);
        if (!empty($conv['ticket_id'])) {
            // Assist mode: post the bot's reply onto the ticket too, so the analyst sees
            // what the visitor was told. Linked by source_email_id so poll's mirror step
            // doesn't echo it back into the transcript a second time.
            $botName = ($widget['name'] ?? '') !== '' ? $widget['name'] . ' (AI)' : 'Assistant (AI)';
            // GH #605: the analyst's copy says "[picture: ...]" where the visitor sees the picture.
            $srcId   = webchatInsertOutbound($conn, (int) $conv['ticket_id'], $channel, webchatAnswerForTicket($r['answer']), $botName);
            webchatAddMessage($conn, (int) $conv['id'], 'ai', $r['answer'], $srcId);
        } else {
            webchatAddMessage($conn, (int) $conv['id'], 'ai', $r['answer']);
        }
        // GH #605: the pictures this answer shows may now be fetched by this conversation only.
        webchatRememberAnswerPictures($conn, (int) $conv['id'], $r['pictures'] ?? []);
    }
} elseif (!$isOpen && $offline !== '') {
    // Closed: no live answer — acknowledge with the offline message.
    $resp['notice'] = $offline;
}

// GH #580: tell the widget whether an AI answer was written, so it drops its typing dots
// straight away when none is coming (a person has taken over, the reply limit was
// reached), and whether the conversation is now with a person.
$resp['ai'] = $aiShouldAnswer && isset($r) && $r['ok'] && $r['answer'] !== '';
try {
    // Re-read: webchatHandOff() above may have just set it.
    $fresh = $conn->prepare('SELECT handoff_datetime, agent_joined_datetime FROM webchat_conversations WHERE id = ?');
    $fresh->execute([(int) $conv['id']]);
    $fr = $fresh->fetch(PDO::FETCH_ASSOC) ?: [];
    $resp['handed_off'] = !empty($fr['handoff_datetime']) || !empty($fr['agent_joined_datetime']);
} catch (Throwable $e) {
    // Columns not there yet (before Database Verification) - the poll will tell it later.
}

echo json_encode($resp);
