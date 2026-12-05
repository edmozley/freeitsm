<?php
/**
 * Knowledge from web chats a person answered (Ed's idea, 5 Dec 2026; wiki
 * Learn-From-Web-Chats-Design, stage 1).
 *
 * When a web chat is handed to a person and they answer, that answer is knowledge the
 * AI did not have. The Knowledge assistant gets a "From web chats" list: each chat a
 * person answered, with Write it up - the SAME write-up engine a solved ticket uses
 * (writeup_ai.php: it refuses first, asks questions when the answer is thin, and its
 * prompt bans personal details), run on the chat's ticket, saved as an UNPUBLISHED draft.
 *
 * Privacy, three layers: (1) that prompt; (2) chatLearnPrivacyHits() here - a check in
 * CODE before a draft is saved, for the visitor's own name and email and anything that
 * looks like an email address, phone number or IP address; (3) a person always reviews
 * and publishes. Nothing is published automatically.
 *
 * Settings (Knowledge -> Settings -> AI -> Assistant):
 *   knowledge_chat_learn           1 = the list is offered. Default 0: no change for
 *                                  existing installs.
 *   knowledge_chat_learn_answered  1 = a chat joins as soon as a person has answered;
 *                                  0 (default) = once its ticket is closed or resolved.
 *
 * @wiki Learn-From-Web-Chats-Design
 */
require_once __DIR__ . '/../tenancy.php';
require_once __DIR__ . '/../ticket_department_scope.php';   // ticketScopeFilter()
require_once __DIR__ . '/../service_context.php';

function chatLearnReady(PDO $conn): bool
{
    static $r = [];
    $k = spl_object_id($conn);
    if (!isset($r[$k])) {
        try { $conn->query('SELECT 1 FROM webchat_learn LIMIT 0'); $conn->query('SELECT agent_joined_datetime FROM webchat_conversations LIMIT 0'); $r[$k] = true; }
        catch (Throwable $e) { $r[$k] = false; }
    }
    return $r[$k];
}

function chatLearnSetting(PDO $conn, string $key): int
{
    try {
        $s = $conn->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ?');
        $s->execute([$key]);
        return (int)$s->fetchColumn();
    } catch (Throwable $e) { return 0; }
}

function chatLearnEnabled(PDO $conn): bool
{
    return chatLearnReady($conn) && chatLearnSetting($conn, 'knowledge_chat_learn') === 1;
}

/**
 * The chats a person answered, in the analyst's companies and departments: [{conversation_id,
 * ticket_id, ticket_ref, subject, visitor, answered_by, when, status, article_id}].
 *
 * @param string $status  'open' | 'written' | 'dismissed'
 */
function chatLearnList(PDO $conn, int $analystId, string $status): array
{
    if (!chatLearnReady($conn)) return [];
    $answered = chatLearnSetting($conn, 'knowledge_chat_learn_answered') === 1;
    [$scope, $sArgs] = ticketScopeFilter($conn, $analystId, 't');
    $closed = $answered ? '' : ' AND COALESCE(ts.is_closed, 0) = 1';
    $statusSql = $status === 'open' ? 'l.conversation_id IS NULL' : 'l.status = ' . $conn->quote($status === 'written' ? 'written' : 'dismissed');
    $s = $conn->prepare("SELECT c.id, c.ticket_id, c.visitor_name, c.agent_joined_datetime, t.ticket_number, t.subject,
                                l.status, l.article_id, l.decided_datetime, an.full_name AS answered_by
                           FROM webchat_conversations c
                           JOIN tickets t ON t.id = c.ticket_id AND t.deleted_datetime IS NULL
                      LEFT JOIN analysts an ON an.id = t.assigned_analyst_id
                      LEFT JOIN ticket_statuses ts ON ts.id = t.status_id
                      LEFT JOIN webchat_learn l ON l.conversation_id = c.id
                          WHERE c.agent_joined_datetime IS NOT NULL AND $statusSql" . ($status === 'open' ? $closed : '') . " $scope
                       ORDER BY c.agent_joined_datetime DESC LIMIT 200");
    $s->execute($sArgs);
    return array_map(fn($r) => ['conversation_id' => (int)$r['id'], 'ticket_id' => (int)$r['ticket_id'], 'ticket_ref' => $r['ticket_number'],
        'subject' => $r['subject'], 'visitor' => $r['visitor_name'], 'answered_by' => $r['answered_by'], 'when' => $r['agent_joined_datetime'],
        'status' => $r['status'] ?? 'open', 'article_id' => $r['article_id'] !== null ? (int)$r['article_id'] : null,
        'decided' => $r['decided_datetime']], $s->fetchAll(PDO::FETCH_ASSOC));
}

/** A chat this analyst may see (through its ticket), or null. */
function chatLearnConversation(PDO $conn, int $analystId, int $conversationId): ?array
{
    $s = $conn->prepare('SELECT id, ticket_id, visitor_name, visitor_email FROM webchat_conversations WHERE id = ?');
    $s->execute([$conversationId]);
    $c = $s->fetch(PDO::FETCH_ASSOC);
    if (!$c || !$c['ticket_id'] || !analystCanAccessTicket($conn, $analystId, (int)$c['ticket_id'])) return null;
    return $c;
}

/** Mark a chat written (with its draft), dismissed, or back to open. */
function chatLearnMark(PDO $conn, int $analystId, int $conversationId, string $status, ?int $articleId = null): void
{
    if (!chatLearnConversation($conn, $analystId, $conversationId)) throw new ServiceError('not_found', 'not_found', 'That chat was not found.');
    if ($status === 'open') {
        $conn->prepare('DELETE FROM webchat_learn WHERE conversation_id = ?')->execute([$conversationId]);
        return;
    }
    $conn->prepare("INSERT INTO webchat_learn (conversation_id, status, article_id, decided_by_id, decided_datetime) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())
                    ON DUPLICATE KEY UPDATE status = VALUES(status), article_id = VALUES(article_id), decided_by_id = VALUES(decided_by_id), decided_datetime = VALUES(decided_datetime)")
         ->execute([$conversationId, $status === 'written' ? 'written' : 'dismissed', $articleId, $analystId ?: null]);
}

/**
 * Personal details in a draft written from a chat - checked in CODE, so it does not
 * depend on the AI having followed its instructions: the visitor's own name and email,
 * and anything that looks like an email address, a phone number or an IP address.
 * Returns what was found, as short labels the screen shows.
 */
function chatLearnPrivacyHits(array $conv, string $html): array
{
    $text = html_entity_decode(strip_tags(str_replace(['<br', '</p>', '</li>'], ["\n<br", "\n</p>", "\n</li>"], $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $hits = [];
    $email = trim((string)($conv['visitor_email'] ?? ''));
    if ($email !== '' && stripos($text, $email) !== false) $hits[] = 'the visitor\'s email address';
    foreach (preg_split('/\s+/', trim((string)($conv['visitor_name'] ?? ''))) as $part) {
        if (mb_strlen($part) >= 3 && preg_match('/\b' . preg_quote($part, '/') . '\b/iu', $text)) { $hits[] = 'the visitor\'s name (' . $part . ')'; break; }
    }
    if (preg_match('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $text, $m)) $hits[] = 'an email address (' . $m[0] . ')';
    if (preg_match('/\b(?:\d{1,3}\.){3}\d{1,3}\b/', $text, $m)) $hits[] = 'an IP address (' . $m[0] . ')';
    if (preg_match('/(?<![\w-])\+?\d[\d\s().-]{8,}\d(?![\w-])/', $text, $m) && strlen(preg_replace('/\D/', '', $m[0])) >= 9) $hits[] = 'a phone number (' . trim($m[0]) . ')';
    return array_values(array_unique($hits));
}


/* ------------------------------------------------------------------------------------
 * Stage 2: improve an existing article from a chat (wiki Learn-From-Web-Chats-Design).
 *
 * The closest articles to the chat's question, then the AI proposes a revised version of
 * the one the analyst picks, using the person's answer - shown as a before / after, and
 * saved only when the analyst presses Save, as a NEW VERSION (Knowledge Versions, #465),
 * so the old text can be compared and restored. The same privacy check as a new draft.
 * ---------------------------------------------------------------------------------- */

/** The chat as plain lines - who said what, never the visitor's name (the AI is told "the visitor"). */
function chatLearnTranscript(PDO $conn, int $conversationId, int $maxChars = 8000): string
{
    $s = $conn->prepare('SELECT sender, body FROM webchat_messages WHERE conversation_id = ? ORDER BY id');
    $s->execute([$conversationId]);
    $who = ['visitor' => 'Visitor', 'ai' => 'AI assistant', 'analyst' => 'Support person'];
    $out = '';
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $m) {
        $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string)$m['body']), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if ($text === '') continue;
        $out .= ($who[$m['sender']] ?? 'System') . ': ' . $text . "\n";
    }
    return mb_substr($out, 0, $maxChars);
}

/** What the visitor asked: the ticket subject and their own messages - the text the closest articles are found for. */
function chatLearnQuestion(PDO $conn, int $conversationId): string
{
    $s = $conn->prepare("SELECT t.subject FROM webchat_conversations c JOIN tickets t ON t.id = c.ticket_id WHERE c.id = ?");
    $s->execute([$conversationId]);
    $q = (string)$s->fetchColumn();
    $m = $conn->prepare("SELECT body FROM webchat_messages WHERE conversation_id = ? AND sender = 'visitor' ORDER BY id LIMIT 6");
    $m->execute([$conversationId]);
    foreach ($m->fetchAll(PDO::FETCH_COLUMN) as $b) $q .= "\n" . trim(strip_tags((string)$b));
    return mb_substr(trim($q), 0, 1500);
}

/**
 * The articles nearest the chat's question that this analyst may read: [{id, title,
 * closeness (0-100, or null when there are no search embeddings)}].
 *
 * With embeddings this is kbRetrieveArticles() - the same search web chat itself uses.
 * Without them, kbRetrieveArticles() returns articles by title, which says nothing about
 * closeness - so they are ranked here by the words they share with the question.
 */
function chatLearnCandidates(PDO $conn, int $analystId, int $conversationId, int $limit = 3): array
{
    require_once __DIR__ . '/kb_ai.php';
    require_once __DIR__ . '/visibility.php';
    $question = chatLearnQuestion($conn, $conversationId);
    if ($question === '') return [];
    $viewer = KnowledgeViewer::forAnalyst($conn, $analystId);
    $r = kbRetrieveArticles($conn, $question, $limit, null, $viewer);
    if ($r['method'] === 'vector') {
        return array_map(fn($a) => ['id' => (int)$a['id'], 'title' => (string)$a['title'],
            'closeness' => (int)round(max(0, min(1, (float)$a['similarity'])) * 100)], $r['articles']);
    }
    [$vis, $vArgs] = knowledgeVisibilitySql($conn, $viewer, '', ['lifecycle' => 'unarchived']);
    $st = $conn->prepare('SELECT id, title, body FROM knowledge_articles WHERE 1=1' . $vis . ' ORDER BY modified_datetime DESC LIMIT 2000');
    $st->execute($vArgs);
    $words = chatLearnWords($question);
    $scored = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) {
        $title = chatLearnWords((string)$a['title']);
        $body  = chatLearnWords(mb_substr(strip_tags((string)$a['body']), 0, 20000));
        // A word in the title counts three times: titles are what people search by.
        $score = 3 * count(array_intersect_key($words, $title)) + count(array_intersect_key($words, $body));
        if ($score > 0) $scored[] = ['id' => (int)$a['id'], 'title' => (string)$a['title'], 'closeness' => null, 'score' => $score];
    }
    usort($scored, fn($x, $y) => $y['score'] <=> $x['score']);
    return array_map(fn($a) => ['id' => $a['id'], 'title' => $a['title'], 'closeness' => null], array_slice($scored, 0, $limit));
}

/** Distinct words of 4+ letters, as array keys (common little words drop out by length). */
function chatLearnWords(string $text): array
{
    preg_match_all('/\p{L}[\p{L}\p{N}-]{3,}/u', mb_strtolower($text), $m);
    return array_fill_keys($m[0], true);
}

/** The instructions for "improve this article". The privacy rule is the write-up assistant's own. */
function chatLearnImprovePrompt(): string
{
    return <<<'PROMPT'
You maintain an IT knowledge base. A visitor asked a question in a website chat; the
AI assistant could not answer it, so a support person did. You are given ONE existing
article that is close to the question, and the chat. Decide whether the support
person's answer adds general, reusable knowledge to THIS article, and if so, rewrite
the article to include it.

Answer NO_CHANGE when:
  - the person's answer was an action on the visitor's own account or device
    ("I've reset it for you", "I've unlocked your account") rather than knowledge;
  - the answer is only about this visitor's case and would not help anyone else;
  - the article already says it;
  - the article is about a different subject - a new article would be better.

When you change it:
  - keep everything in the article that is still true, and its order and headings
    where you can; add or correct only what the answer teaches;
  - NEVER invent a step, a path, a setting or a version that is not in the article
    or the chat;
  - PRIVACY: articles get published, often to customers. Never include a person's
    name, email address, phone number, job title, physical location, individual
    machine name, IP address, ticket reference, or company name. Write about "the
    user" and "the affected machine";
  - British English, short sentences, plain words.

OUTPUT exactly one of these, and nothing else:

NO_CHANGE: <one sentence saying why>

or

TITLE: <the article's title - the same unless it is now wrong>
CHANGE: <one sentence saying what you added or corrected>
<the whole revised article as simple HTML using only these tags: <h2> <h3> <p> <ul>
<ol> <li> <strong> <em> <code> <pre>; no attributes, no markdown fences>
PROMPT;
}

/**
 * Read the AI's reply: ['verdict' => 'no_change', 'reason'] or ['verdict' => 'improve',
 * 'title', 'change', 'body_html']. Anything else is 'unreadable' - shown, never saved.
 */
function chatLearnParseImprove(string $raw): array
{
    $raw = trim(preg_replace('/^```(?:html)?\s*|\s*```$/i', '', trim($raw)));
    if (preg_match('/^NO_CHANGE:\s*(.*)$/is', $raw, $m)) {
        return ['verdict' => 'no_change', 'reason' => trim(strtok($m[1], "\n"))];
    }
    if (preg_match('/^TITLE:\s*(.+?)\R(?:CHANGE:\s*(.*?)\R)?(.*)$/s', $raw, $m) && trim(strip_tags($m[3])) !== '') {
        return ['verdict' => 'improve', 'title' => mb_substr(trim($m[1]), 0, 255), 'change' => trim($m[2]), 'body_html' => trim($m[3])];
    }
    return ['verdict' => 'unreadable', 'reason' => mb_substr($raw, 0, 300)];
}

/**
 * The article the analyst picked, if they may read it and it is not in the recycle bin:
 * ['id','title','body_html' (sanitised for showing),'version'] - else a ServiceError.
 */
function chatLearnArticle(PDO $conn, int $analystId, int $articleId): array
{
    require_once __DIR__ . '/visibility.php';
    if (!knowledgeCanRead($conn, KnowledgeViewer::forAnalyst($conn, $analystId), $articleId, ['lifecycle' => 'unarchived'])) {
        throw new ServiceError('not_found', 'not_found', 'Article not found.');
    }
    $s = $conn->prepare('SELECT id, title, body, version FROM knowledge_articles WHERE id = ?');
    $s->execute([$articleId]);
    $a = $s->fetch(PDO::FETCH_ASSOC);
    if (!$a) throw new ServiceError('not_found', 'not_found', 'Article not found.');
    require_once __DIR__ . '/../html_sanitise.php';
    return ['id' => (int)$a['id'], 'title' => (string)$a['title'], 'body_html' => sanitiseUserHtml((string)$a['body']), 'version' => (int)$a['version']];
}

/**
 * Ask the AI for an improved version of $articleId from this chat. Nothing is saved.
 * Returns chatLearnParseImprove()'s result plus 'before' (the article as it is now).
 *
 * TRAP: the proposed HTML goes through sanitiseUserHtml() here, before the page shows it
 * and again when it is saved: the chat is text a stranger typed, and a prompt-injected
 * model could be talked into returning a <script> or an onerror= attribute.
 */
function chatLearnPropose(PDO $conn, int $analystId, int $conversationId, int $articleId): array
{
    $conv = chatLearnConversation($conn, $analystId, $conversationId);
    if (!$conv) throw new ServiceError('not_found', 'not_found', 'That chat was not found.');
    require_once __DIR__ . '/../ticket_sensitivity.php';
    if (!ticketAiAllowed($conn, (int)$conv['ticket_id'])) throw new ServiceError('forbidden', 'forbidden', TICKET_AI_CONFIDENTIAL_ERROR);
    $before = chatLearnArticle($conn, $analystId, $articleId);

    require_once __DIR__ . '/writeup_ai.php';
    require_once __DIR__ . '/../ai_provider.php';
    $cfg = writeupAiConfig($conn);
    if (!aiConfigured($cfg)) throw new ServiceError('validation', 'not_configured', 'The Knowledge assistant has no AI set up yet (Knowledge -> Settings -> AI).');
    $user = "THE ARTICLE\nTitle: " . $before['title'] . "\n" . $before['body_html']
          . "\n\nTHE CHAT\n" . chatLearnTranscript($conn, $conversationId);
    $resp = aiProviderChat($cfg, ['system' => chatLearnImprovePrompt(), 'user' => $user, 'max_tokens' => 4096, 'temperature' => 0.2]);

    $out = chatLearnParseImprove((string)$resp['content']);
    if ($out['verdict'] === 'improve') {
        require_once __DIR__ . '/../html_sanitise.php';
        $out['body_html'] = sanitiseUserHtml($out['body_html']);
        $out['privacy'] = chatLearnPrivacyHits($conv, $out['title'] . "\n" . $out['body_html']);
    }
    return $out + ['before' => $before];
}

/**
 * Save the analyst's (possibly edited) improvement as a NEW VERSION of the article and mark
 * the chat written, pointing at it. Refuses when the article changed since the proposal
 * ($version - someone else saved meanwhile) and, unless $saveAnyway, when the privacy check
 * finds something: returns ['privacy' => [...]] then, saving nothing.
 */
function chatLearnSaveImprovement(PDO $conn, ActorContext $ctx, int $analystId, int $conversationId, int $articleId,
                                  int $version, string $title, string $bodyHtml, bool $saveAnyway): array
{
    $conv = chatLearnConversation($conn, $analystId, $conversationId);
    if (!$conv) throw new ServiceError('not_found', 'not_found', 'That chat was not found.');
    $current = chatLearnArticle($conn, $analystId, $articleId);
    if ($current['version'] !== $version) {
        throw new ServiceError('conflict', 'conflict', 'Someone saved this article while you were looking at it. Ask for the improvement again so it starts from their version.');
    }
    $title = trim($title);
    if ($title === '' || trim(strip_tags($bodyHtml)) === '') throw new ServiceError('validation', 'missing_field', 'The article needs a title and some text.');
    require_once __DIR__ . '/../html_sanitise.php';
    $bodyHtml = sanitiseUserHtml($bodyHtml);
    $hits = chatLearnPrivacyHits($conv, $title . "\n" . $bodyHtml);
    if ($hits && !$saveAnyway) return ['saved' => false, 'privacy' => $hits];

    require_once __DIR__ . '/../services/knowledge.php';
    KnowledgeService::saveArticle($conn, $ctx, ['id' => $articleId, 'title' => mb_substr($title, 0, 255), 'body_html' => $bodyHtml, 'save_as_version' => true]);
    chatLearnMark($conn, $analystId, $conversationId, 'written', $articleId);
    $v = (int)$conn->query('SELECT version FROM knowledge_articles WHERE id = ' . (int)$articleId)->fetchColumn();
    return ['saved' => true, 'article_id' => $articleId, 'version' => $v];
}


/* ------------------------------------------------------------------------------------
 * Stage 3: seeing it work - the hand-offs saved.
 * ---------------------------------------------------------------------------------- */

/** A chat counts once it has been quiet this long: it might still be handed to a person before then. */
const CHAT_LEARN_SETTLED_MINUTES = 30;

/**
 * Hand-offs saved: web chats, since an article was written or improved here, whose CLOSEST
 * article (rank 1 in webchat_ai_articles - web chat's own embedding search) was that article,
 * and that never needed a person - no hand-off asked for, none offered, nobody joined - and
 * have been quiet for CHAT_LEARN_SETTLED_MINUTES.
 *
 * TRAP: rank 1 only, and only chats after the article came from here. Counting every chat
 * the article was merely given to the AI for would claim chats it had nothing to do with,
 * and counting from before it was written would claim the AI's old successes.
 *
 * @param array $since  [article_id => 'Y-m-d H:i:s' (UTC) to count from]
 * @return array  ['by_article' => [article_id => n], 'total' => distinct chats across them]
 */
function chatLearnSavedCounts(PDO $conn, array $since): array
{
    $out = ['by_article' => [], 'total' => 0];
    if (!$since) return $out;
    try { $conn->query('SELECT 1 FROM webchat_ai_articles LIMIT 0'); } catch (Throwable $e) { return $out; }
    $from = []; $args = [];
    foreach ($since as $aid => $when) {
        $from[] = 'SELECT ? AS article_id, ? AS since_dt';
        $args[] = (int)$aid; $args[] = (string)$when;
    }
    $sql = "SELECT w.article_id, w.conversation_id
              FROM webchat_ai_articles w
              JOIN (" . implode(' UNION ALL ', $from) . ") s ON s.article_id = w.article_id AND w.created_datetime >= s.since_dt
              JOIN webchat_conversations c ON c.id = w.conversation_id
             WHERE w.article_rank = 1
               AND c.handoff_datetime IS NULL AND c.handoff_offered_datetime IS NULL AND c.agent_joined_datetime IS NULL
               AND c.last_activity_datetime < UTC_TIMESTAMP() - INTERVAL " . CHAT_LEARN_SETTLED_MINUTES . " MINUTE
             GROUP BY w.article_id, w.conversation_id";
    $st = $conn->prepare($sql);
    $st->execute($args);
    $chats = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out['by_article'][(int)$r['article_id']] = ($out['by_article'][(int)$r['article_id']] ?? 0) + 1;
        $chats[(int)$r['conversation_id']] = true;
    }
    $out['total'] = count($chats);
    return $out;
}

/**
 * The articles that came from chats this analyst can see, each from when it first did -
 * the input to chatLearnSavedCounts().
 */
function chatLearnArticlesSince(PDO $conn, int $analystId): array
{
    $since = [];
    foreach (chatLearnList($conn, $analystId, 'written') as $r) {
        if (!$r['article_id'] || !$r['decided']) continue;
        if (!isset($since[$r['article_id']]) || $r['decided'] < $since[$r['article_id']]) $since[$r['article_id']] = $r['decided'];
    }
    return $since;
}
