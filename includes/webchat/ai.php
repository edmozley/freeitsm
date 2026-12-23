<?php
/**
 * Web chat AI answers — draft a reply from the Knowledge base for a visitor's message.
 *
 * Reuses the shared KB retrieval (includes/knowledge/kb_ai.php) + the shared AI client
 * (aiProviderChat) with the SAME provider/key the Knowledge module's AI chat uses
 * (namespace 'knowledge_ai'). The system prompt is webchat-specific: warm, short, and
 * strictly grounded in the retrieved articles — it must NOT invent answers, and it points
 * the visitor at a human when unsure (the widget renders the actual escalation buttons).
 */

require_once __DIR__ . '/../ai_settings.php';
require_once __DIR__ . '/../ai_provider.php';
require_once __DIR__ . '/../knowledge/kb_ai.php';
require_once __DIR__ . '/../knowledge/audience.php';   // Audience:: is used directly below
require_once __DIR__ . '/../knowledge/ai_rules.php';   // GH #525: the service desk's rules
require_once __DIR__ . '/handoff.php';                 // GH #525: WEBCHAT_HANDOFF_TOKEN
require_once __DIR__ . '/end_chat.php';                // GH #605: the end-offer instruction
require_once __DIR__ . '/images.php';                  // GH #605: pictures from the articles

/** GH #580: how much of the conversation the AI sees - enough to count its own steps. */
const WEBCHAT_AI_HISTORY_MESSAGES = 20;
const WEBCHAT_AI_HISTORY_CHARS    = 8000;

/** Is a Knowledge AI provider/key configured? (Cheap check before spending the budget.) */
function webchatAiConfigured(PDO $conn): bool
{
    try {
        $cfg = aiSettingsLoad($conn, 'knowledge_ai');
        return ($cfg['api_key'] ?? '') !== '';
    } catch (Exception) {
        return false;
    }
}

/**
 * Draft an AI answer to $question, given the recent $history (array of ['sender','body']).
 * Returns ['ok'=>bool, 'answer'=>string, 'articles'=>[{id,title}], 'error'=>?string].
 *
 * $tenantId is the widget's company (messaging_channels.tenant_id) — the SAME value
 * that already decides which company the resulting ticket belongs to. Without it, a
 * visitor on one client's website could be answered out of another client's articles.
 * NULL means the widget has no company, which scopes to shared articles only.
 *
 * The audience is always Audience::PUBLIC and is not a parameter: whoever is typing
 * into a website chat box is an anonymous stranger. They gave a name and an email;
 * we verified neither.
 *
 * @param string $question  the visitor's latest message - untrusted
 * @param array $history  earlier messages, each ['sender' => 'visitor'|..., 'body' => text]; the last
 *                        WEBCHAT_AI_HISTORY_MESSAGES are used, newest kept when over WEBCHAT_AI_HISTORY_CHARS
 * @param bool $personOffered  the widget lets visitors ask for a person (GH #525): the AI is told to answer
 *                             WEBCHAT_HANDOFF_TOKEN when they ask for one or agree to one
 */
function webchatAiReply(PDO $conn, string $question, array $history = [], ?int $tenantId = null, bool $personOffered = false, bool $endAllowed = false, bool $withPictures = false): array
{
    $cfg = aiSettingsLoad($conn, 'knowledge_ai');
    if (!aiConfigured($cfg)) {
        return ['ok' => false, 'answer' => '', 'articles' => [], 'error' => 'AI not configured'];
    }

    // forWebChat() fixes the rung at PUBLIC from the identity itself rather than
    // asserting it as an argument, and carries the company so the access list has
    // a principal to match when it lands.
    $ret     = kbRetrieveArticles($conn, $question, 5, null, KnowledgeViewer::forWebChat($conn, $tenantId));
    // GH #605: with the widget's "Show pictures" on, the articles' pictures are marked in
    // the context, and only those may appear in the answer (webchatFilterAnswerPictures()).
    $pictures = $withPictures ? webchatArticlePictures($conn, $ret['articles']) : [];
    // The AI numbers them 1, 2, 3... for this answer (webchatNumberPictures()).
    $offered  = webchatNumberPictures($pictures);
    $context  = $pictures ? webchatContextWithPictures($ret['articles'], $pictures, $offered) : kbBuildContext($ret['articles']);

    $system = "You are a friendly website support assistant. Answer the visitor's question using ONLY the "
        . "knowledge base articles below. If the answer is not clearly in them, say you're not certain and suggest "
        . "they speak to a person or raise a request — never invent details or use outside knowledge. Keep replies "
        . "short, warm and practical (2 to 4 sentences). Do not mention the words 'article' or 'knowledge base', "
        . "and do not add a sign-off."
        // GH #605: the widget now shows Markdown - steps read better as a list.
        . " When you give steps, write them as a short numbered or bulleted Markdown list; you may use **bold** "
        . "and links written as [text](https://...). No tables, images or HTML."
        // GH #525: a request for a person is handled by the code, not by words.
        . ($personOffered ? " If the visitor asks to speak to a person, a human or an agent, or says yes when you have "
            . "offered one, reply with exactly " . WEBCHAT_HANDOFF_TOKEN . " and nothing else." : "")
        // GH #605: offering to end the chat, when the widget lets the visitor end it.
        . ($endAllowed ? webchatEndOfferPrompt() : "")
        // GH #605: showing pictures, when the articles have some and the widget allows it.
        . ($offered ? webchatPicturesPrompt() : "")
        . "\n\nKNOWLEDGE BASE ARTICLES:\n" . $context
        // GH #525: the service desk's own rules (Knowledge -> Settings -> AI), last so they win.
        . knowledgeAiRulesPrompt($conn);

    $userMsg = $question;
    if (!empty($history)) {
        // GH #580: rules such as "after three troubleshooting steps, offer a technician" need
        // the whole conversation - with only the last six messages the AI could neither count
        // its steps nor see which ones it had already suggested, and went round in circles.
        // TRAP: keep the newest lines when trimming to the character cap, never the oldest.
        $kept = [];
        $chars = 0;
        foreach (array_reverse(array_slice($history, -WEBCHAT_AI_HISTORY_MESSAGES)) as $m) {
            $who  = ($m['sender'] ?? '') === 'visitor' ? 'Visitor' : 'Assistant';
            $line = $who . ': ' . trim((string) ($m['body'] ?? ''));
            if ($chars + mb_strlen($line) > WEBCHAT_AI_HISTORY_CHARS && $kept) break;
            $kept[] = $line;
            $chars += mb_strlen($line);
        }
        $answers = 0;
        foreach ($history as $m) { if (($m['sender'] ?? '') !== 'visitor') $answers++; }
        $userMsg = "Conversation so far:\n" . implode("\n", array_reverse($kept)) . "\n\n"
            . "You have already replied " . $answers . " time(s) in this conversation. Do not repeat a step "
            . "or suggestion you have already given; if the steps so far have not solved it, say so.\n\n"
            . "Visitor's latest message: " . $question;
    }

    try {
        $r = aiProviderChat($cfg, ['system' => $system, 'user' => $userMsg, 'max_tokens' => 600]);
        $answer = trim((string) ($r['content'] ?? ''));
    } catch (Exception $e) {
        return ['ok' => false, 'answer' => '', 'articles' => [], 'error' => $e->getMessage()];
    }

    // GH #605: only pictures offered for THIS answer survive - any other reference goes.
    [$answer, $shownPictures] = webchatFilterAnswerPictures($answer, $offered);
    if ($answer === '') {
        $answer = "I'm not certain about that one — would you like to speak to a person?";
    }
    $articles = array_map(function ($a) {
        return ['id' => (int) $a['id'], 'title' => $a['title'], 'similarity' => isset($a['similarity']) ? (float) $a['similarity'] : null];
    }, $ret['articles']);

    // 'method' = 'vector' when the articles are the closest by embedding, closest first;
    // 'all' when there are no embeddings and the AI was simply given every article.
    return ['ok' => true, 'answer' => $answer, 'articles' => $articles, 'method' => $ret['method'], 'error' => null,
            'pictures' => $shownPictures];   // GH #605
}

/**
 * Learning from web chats, stage 3: remember which articles an AI answer was built from -
 * the three closest, closest first - so the Knowledge assistant can count the chats an
 * article that came from a chat later answered without a person.
 *
 * Only while Knowledge -> Settings -> AI -> Suggest articles from web chats is on (no change
 * for anyone else), and only from the embedding search: without embeddings the AI is given
 * every article, so none of them is "the one that answered". Never stops the chat.
 *
 * @param array $reply  webchatAiReply()'s result
 */
function webchatAiRecordArticles(PDO $conn, int $conversationId, array $reply): void
{
    if (empty($reply['ok']) || ($reply['method'] ?? '') !== 'vector' || empty($reply['articles'])) return;
    try {
        $on = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'knowledge_chat_learn'")->fetchColumn();
        if ((string) $on !== '1') return;
        $ins = $conn->prepare('INSERT INTO webchat_ai_articles (conversation_id, article_id, article_rank, similarity, created_datetime) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())');
        foreach (array_slice($reply['articles'], 0, 3) as $i => $a) {
            $sim = $a['similarity'] ?? null;
            $ins->execute([$conversationId, (int) $a['id'], $i + 1, $sim === null ? null : round(max(-1, min(1, (float) $sim)), 4)]);
        }
    } catch (Throwable $e) {
        // Before Database Verification has made the table - the visitor still gets their answer.
        error_log('[webchat] could not record the articles behind an answer: ' . $e->getMessage());
    }
}

/**
 * Summarise a web chat transcript into a short support-ticket description for a human
 * agent — used as the ticket body on an "email me back" escalation. Returns '' when AI
 * is unconfigured or the call fails, so the caller can fall back to the raw transcript.
 *
 * @param string $transcript  the chat as plain text (webchatTranscriptText()); blank gives ''
 */
function webchatAiSummarise(PDO $conn, string $transcript): string
{
    if (trim($transcript) === '') {
        return '';
    }
    try {
        $cfg = aiSettingsLoad($conn, 'knowledge_ai');
    } catch (Exception) {
        return '';
    }
    if (!aiConfigured($cfg)) {
        return '';
    }

    $system = "You are helping a support team triage a website chat. Summarise the conversation below into a "
        . "short ticket description for a human agent: state the visitor's question or issue and any useful "
        . "details they gave (name, order, product, etc.). Write 2 to 4 plain sentences, no preamble, no sign-off.";

    try {
        $r = aiProviderChat($cfg, ['system' => $system, 'user' => $transcript, 'max_tokens' => 400]);
        return trim((string) ($r['content'] ?? ''));
    } catch (Exception) {
        return '';
    }
}
