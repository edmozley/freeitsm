<?php
/**
 * Ending a web chat (GH #605).
 *
 * IN PLAIN TERMS
 * --------------
 * When the widget allows it (Tickets -> Settings -> Web chat -> the widget -> "Let the
 * visitor end the chat", off by default), the visitor sees an End chat button beside Talk
 * to a person, and the AI offers to end the chat once the problem is solved or the visitor
 * says goodbye. Ending it:
 *   - stops the conversation taking any more messages (send.php refuses; poll says closed);
 *   - notes on the ticket that the visitor ended the chat;
 *   - optionally sets the ticket to a chosen status - ONLY while no person has been asked
 *     for or has joined, so an analyst's ticket is never closed under them;
 * and the widget then offers Start a new chat, which is a new conversation and so a new
 * ticket, through the usual start.
 *
 * TRAP: the AI's offer is a TOKEN the code acts on (like the hand-off, #525), never words
 * the widget has to recognise. The token is always stripped before anything is stored or
 * shown.
 */
require_once __DIR__ . '/webchat.php';

const WEBCHAT_END_OFFER_TOKEN = '[[END_OFFER]]';

/** Has Database Verification added the end-chat columns yet? */
function webchatEndReady(PDO $conn): bool
{
    static $ready = [];
    $k = spl_object_id($conn);
    if (!isset($ready[$k])) {
        try {
            $conn->query('SELECT allow_end_chat, end_chat_status_id FROM webchat_widgets LIMIT 0');
            $conn->query('SELECT end_offered_datetime, ended_datetime FROM webchat_conversations LIMIT 0');
            $ready[$k] = true;
        } catch (Throwable $e) {
            $ready[$k] = false;
        }
    }
    return $ready[$k];
}

/** May visitors end this widget's chats? */
function webchatEndAllowed(PDO $conn, array $widget): bool
{
    return webchatEndReady($conn) && !empty($widget['allow_end_chat']);
}

/** Has the visitor ended this conversation? */
function webchatIsEnded(array $conv): bool
{
    return !empty($conv['ended_datetime']);
}

/** The instruction the AI gets when the widget lets visitors end the chat. */
function webchatEndOfferPrompt(): string
{
    return " If the visitor says their problem is solved, thanks you as though they are finished, or says goodbye, "
        . "reply briefly and end your reply with " . WEBCHAT_END_OFFER_TOKEN . " on its own line. Never add it while "
        . "the problem is still open.";
}

/**
 * Takes the end-offer token out of an AI answer. Returns [the answer without it, whether it was there].
 * An answer that was only the token becomes a short closing line, so the visitor never sees an empty bubble.
 */
function webchatStripEndOffer(string $answer): array
{
    if (strpos($answer, WEBCHAT_END_OFFER_TOKEN) === false) return [$answer, false];
    $clean = trim(str_replace(WEBCHAT_END_OFFER_TOKEN, '', $answer));
    if ($clean === '') $clean = "Glad I could help. You can end the chat whenever you're ready.";
    return [$clean, true];
}

/** Records that the AI offered to end the chat (the widget shows an End chat button under its answer). */
function webchatMarkEndOffered(PDO $conn, array &$conv): void
{
    if (!webchatEndReady($conn)) return;
    $conn->prepare('UPDATE webchat_conversations SET end_offered_datetime = UTC_TIMESTAMP() WHERE id = ?')->execute([(int)$conv['id']]);
    $conv['end_offered_datetime'] = gmdate('Y-m-d H:i:s');
}

/**
 * Ends a conversation for the visitor. Safe to call twice (the second call changes nothing).
 * Returns what happened: ['ended' => bool (true when this call ended it), 'status_set' => ?string].
 *
 * @param array $widget  the widget row (allow_end_chat, end_chat_status_id)
 * @param array $conv    the conversation row - updated in place
 */
function webchatEndChat(PDO $conn, array $widget, array &$conv): array
{
    if (webchatIsEnded($conv)) return ['ended' => false, 'status_set' => null];
    $st = $conn->prepare('UPDATE webchat_conversations SET ended_datetime = UTC_TIMESTAMP() WHERE id = ? AND ended_datetime IS NULL');
    $st->execute([(int)$conv['id']]);
    if ($st->rowCount() === 0) return ['ended' => false, 'status_set' => null];   // a second click that lost the race
    $conv['ended_datetime'] = gmdate('Y-m-d H:i:s');
    webchatAddMessage($conn, (int)$conv['id'], 'system', 'You ended the chat.');

    $statusSet = null;
    $ticketId = (int)($conv['ticket_id'] ?? 0);
    if ($ticketId > 0) {
        require_once __DIR__ . '/../services/tickets.php';
        $ctx = ActorContext::system('Web chat');
        try {
            TicketsService::auditWriteBy($conn, $ticketId, $ctx, 'Web chat', null, 'The visitor ended the chat');
        } catch (Throwable $e) {
            error_log('[webchat] could not note the end of the chat on ticket ' . $ticketId . ': ' . $e->getMessage());
        }
        // TRAP: only while no person is involved - ending must never close a ticket an
        // analyst has been asked to take, or is working on.
        $personInvolved = !empty($conv['handoff_datetime']) || !empty($conv['agent_joined_datetime']);
        $statusId = (int)($widget['end_chat_status_id'] ?? 0);
        if ($statusId > 0 && !$personInvolved) {
            try {
                TicketsService::updateTicket($conn, $ctx, $ticketId, ['status_id' => $statusId], true);
                $n = $conn->prepare('SELECT name FROM ticket_statuses WHERE id = ?');
                $n->execute([$statusId]);
                $statusSet = (string)$n->fetchColumn();
            } catch (Throwable $e) {
                // A checklist that blocks closing, or a status since deleted: the chat still ends.
                error_log('[webchat] ticket ' . $ticketId . ' kept its status when the visitor ended the chat: ' . $e->getMessage());
            }
        }
    }
    return ['ended' => true, 'status_set' => $statusSet];
}
