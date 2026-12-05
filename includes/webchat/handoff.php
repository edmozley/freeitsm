<?php
/**
 * Web chat: handing a conversation to a person (GH #525).
 *
 * Before this, the AI kept answering until the visitor gave up: it offered a person
 * but a "yes" did nothing, "Talk to a person" said they were through before anyone
 * was, an analyst's reply showed under the AI's name, and the AI answered the
 * visitor's replies to the analyst too.
 *
 * Now a conversation has three moments, each a column on webchat_conversations:
 *   handoff_offered_datetime  the AI has given its last answer (the widget's "AI
 *                             answers before offering a person") and offered a person
 *   handoff_datetime          a person was asked for - by the button, by saying so
 *                             (the AI answers [[HANDOFF]]), or by writing again after
 *                             the offer. From here the AI says nothing more.
 *   agent_joined_datetime     the first analyst reply; "<name> has joined the chat"
 *
 * TRAP: these are rules in CODE, not in the prompt. A model can ignore "stop after
 * three tries"; it cannot answer when send.php does not ask it.
 */
require_once __DIR__ . '/webchat.php';

const WEBCHAT_HANDOFF_TOKEN = '[[HANDOFF]]';

/** Has Database Verification added the hand-off columns yet? */
function webchatHandoffReady(PDO $conn): bool
{
    static $ready = [];
    $k = spl_object_id($conn);
    if (!isset($ready[$k])) {
        try { $conn->query("SELECT handoff_datetime, handoff_offered_datetime, agent_joined_datetime FROM webchat_conversations LIMIT 0"); $ready[$k] = true; }
        catch (Throwable $e) { $ready[$k] = false; }
    }
    return $ready[$k];
}

/** May the AI still answer in this conversation? Not once a person was asked for or has joined. */
function webchatAiMayAnswer(array $conv): bool
{
    return empty($conv['handoff_datetime']) && empty($conv['agent_joined_datetime']);
}

/** How many answers the AI has given in this conversation. */
function webchatAiReplyCount(PDO $conn, int $convId): int
{
    $s = $conn->prepare("SELECT COUNT(*) FROM webchat_messages WHERE conversation_id = ? AND sender = 'ai'");
    $s->execute([$convId]);
    return (int)$s->fetchColumn();
}

/**
 * Hand the conversation to a person: make sure it is a ticket (deflect mode makes it
 * now, with the transcript), stop the AI, and tell the visitor what happens next -
 * honestly: someone is being asked, not "you are through". Idempotent: the note is
 * added once. Returns the ticket id.
 *
 * @param array $conv  the webchat_conversations row; updated in place
 * @param bool  $personOffered  false when the widget does not let visitors ask for a
 *                              person - the ticket is still there for the team
 */
function webchatHandOff(PDO $conn, array &$conv, array $channel, bool $personOffered = true): int
{
    $ticketId = webchatPromoteToTicket($conn, $conv, $channel, 'agent');
    $conv['ticket_id'] = $ticketId;
    if (!webchatHandoffReady($conn) || !empty($conv['handoff_datetime'])) return $ticketId;
    $conn->prepare("UPDATE webchat_conversations SET handoff_datetime = UTC_TIMESTAMP() WHERE id = ? AND handoff_datetime IS NULL")
         ->execute([(int)$conv['id']]);
    $conv['handoff_datetime'] = gmdate('Y-m-d H:i:s');
    if (empty($conv['agent_joined_datetime'])) {
        webchatAddMessage($conn, (int)$conv['id'], 'system', $personOffered
            ? "I'm asking someone from our team to take over. Please stay on this chat - they'll reply here, and you'll see when they join."
            : "I've passed this to our team - someone will get back to you.");
    }
    return $ticketId;
}

/** Records that the AI reached its limit and offered a person (once). */
function webchatOfferHandOff(PDO $conn, array &$conv, bool $personOffered): void
{
    if (!webchatHandoffReady($conn) || !empty($conv['handoff_offered_datetime'])) return;
    $conn->prepare("UPDATE webchat_conversations SET handoff_offered_datetime = UTC_TIMESTAMP() WHERE id = ?")->execute([(int)$conv['id']]);
    $conv['handoff_offered_datetime'] = gmdate('Y-m-d H:i:s');
    webchatAddMessage($conn, (int)$conv['id'], 'ai', $personOffered
        ? "I haven't been able to sort this out for you. Would you like to talk to a person? Just reply here, or choose Talk to a person, and I'll put you through."
        : "I haven't been able to sort this out for you. Reply here and I'll pass the conversation to our team.");
}

/**
 * The name an analyst's reply shows in the chat, by the widget's setting:
 * 'first' (default), 'full', or 'widget' (the widget's own name, as before).
 */
function webchatAgentDisplayName(?string $fullName, string $widgetName, string $mode): string
{
    $fullName = trim((string)$fullName);
    if ($mode === 'widget' || $fullName === '') return $widgetName;
    if ($mode === 'full') return $fullName;
    return preg_split('/\s+/u', $fullName)[0];
}
