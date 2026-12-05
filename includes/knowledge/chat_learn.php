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
                                l.status, l.article_id, an.full_name AS answered_by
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
        'status' => $r['status'] ?? 'open', 'article_id' => $r['article_id'] !== null ? (int)$r['article_id'] : null], $s->fetchAll(PDO::FETCH_ASSOC));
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
