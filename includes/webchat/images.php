<?php
/**
 * Pictures from Knowledge articles in web chat answers (GH #605).
 *
 * IN PLAIN TERMS
 * --------------
 * When a widget has "Show pictures from the articles in answers" on (off by default), the
 * AI is told which pictures are in the articles its answer is built from, as
 * [picture N: description], and may show up to three by writing ![description](picture:N).
 * FreeITSM keeps only pictures it offered for THAT answer, remembers them against the
 * conversation (webchat_answer_images), and api/webchat/image.php hands a picture to the
 * widget only for a conversation that holds a row for it.
 *
 * THE RULES (Ed, 22 Dec 2026 - an exception to "no content without authentication",
 * 19 Nov 2026, chosen as "chat-only images")
 * ---------
 *  - The chat's private token is the visitor's credential: a picture is served only with
 *    it, only to the conversation it was chosen for, only while the widget's setting is
 *    on, and only while a web chat visitor may still read the article (live, public, the
 *    widget's company - KnowledgeImageService::load() with KnowledgeViewer::forWebChat()).
 *  - The visitor sees nothing they could not already read: the AI was given the article's
 *    text for this answer; the picture is part of that article.
 *  - No walking ids: an id the conversation was never shown is 404, like a missing one.
 *
 * TRAP: never serve a picture by its id alone here, and never put the chat token in a
 * picture's address - the widget fetches pictures with the token in the request body.
 */
require_once __DIR__ . '/webchat.php';

/** The most pictures one answer may show. */
const WEBCHAT_MAX_ANSWER_IMAGES = 3;

/** Has Database Verification added the pictures column and table? */
function webchatImagesReady(PDO $conn): bool
{
    static $ready = [];
    $k = spl_object_id($conn);
    if (!isset($ready[$k])) {
        try {
            $conn->query('SELECT show_article_images FROM webchat_widgets LIMIT 0');
            $conn->query('SELECT conversation_id, image_id FROM webchat_answer_images LIMIT 0');
            $ready[$k] = true;
        } catch (Throwable $e) {
            $ready[$k] = false;
        }
    }
    return $ready[$k];
}

/** Does this widget show pictures from the articles in its answers? */
function webchatImagesAllowed(PDO $conn, array $widget): bool
{
    return webchatImagesReady($conn) && !empty($widget['show_article_images']);
}

/**
 * The pictures in each article, as the AI is told about them: [article id => [image id => description]].
 * Only <img> tags pointing at this install's Knowledge image endpoint, and only pictures
 * that really belong to that article (knowledge_images.article_id) - an article cannot
 * borrow another article's picture by pasting its address.
 *
 * @param array $articles  rows with id and body (kbRetrieveArticles())
 */
function webchatArticlePictures(PDO $conn, array $articles): array
{
    $found = [];
    foreach ($articles as $a) {
        $body = (string)($a['body'] ?? '');
        if ($body === '' || stripos($body, 'image.php') === false) continue;
        if (!preg_match_all('~<img\b[^>]*>~i', $body, $tags)) continue;
        foreach ($tags[0] as $tag) {
            if (!preg_match('~\bsrc\s*=\s*["\']?[^"\'\s>]*api/knowledge/image\.php\?id=(\d{1,10})~i', $tag, $m)) continue;
            $alt = preg_match('~\balt\s*=\s*"([^"]*)"~i', $tag, $am) ? html_entity_decode($am[1], ENT_QUOTES, 'UTF-8') : '';
            $found[(int)$a['id']][(int)$m[1]] = trim(preg_replace('/\s+/', ' ', $alt));
        }
    }
    if (!$found) return [];
    // Only pictures that belong to the article they are in.
    $ids = [];
    foreach ($found as $pics) foreach (array_keys($pics) as $id) $ids[] = $id;
    $st = $conn->prepare('SELECT id, article_id, original_name FROM knowledge_images WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
    $st->execute($ids);
    $owner = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $owner[(int)$r['id']] = [(int)$r['article_id'], (string)$r['original_name']];
    $out = [];
    foreach ($found as $articleId => $pics) {
        foreach ($pics as $id => $alt) {
            if (!isset($owner[$id]) || $owner[$id][0] !== $articleId) continue;
            $label = $alt !== '' ? $alt : preg_replace('/\.[a-z0-9]+$/i', '', $owner[$id][1]);
            $out[$articleId][$id] = mb_substr($label !== '' ? $label : 'picture', 0, 120);
        }
    }
    return $out;
}

/**
 * The AI's context with pictures marked where they are in each article: an <img> of a
 * picture that belongs to the article becomes " [picture N: description] " before the tags
 * are stripped. Everything else exactly as kbBuildContext().
 *
 * @param array $pictures  webchatArticlePictures()
 */
function webchatContextWithPictures(array $articles, array $pictures): string
{
    $ctx = '';
    foreach ($articles as $a) {
        $id = (int)($a['id'] ?? 0);
        $body = (string)($a['body'] ?? '');
        if (!empty($pictures[$id])) {
            $body = preg_replace_callback('~<img\b[^>]*>~i', function ($m) use ($pictures, $id) {
                if (!preg_match('~image\.php\?id=(\d{1,10})~i', $m[0], $x)) return ' ';
                $pid = (int)$x[1];
                return isset($pictures[$id][$pid]) ? ' [picture ' . $pid . ': ' . $pictures[$id][$pid] . '] ' : ' ';
            }, $body);
        }
        $plain = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($body), ENT_QUOTES, 'UTF-8')));
        if ($plain !== '') {
            $ctx .= '=== Article: ' . ($a['title'] ?? '') . " ===\n" . $plain . "\n\n";
        }
    }
    return $ctx;
}

/** The instruction the AI gets when it may show pictures. */
function webchatPicturesPrompt(): string
{
    return " Some articles mark pictures as [picture N: description]. Where a picture would really help the visitor, "
        . "show it by writing ![short description](picture:N) on its own line, using only picture numbers from the "
        . "articles. Show at most " . WEBCHAT_MAX_ANSWER_IMAGES . ".";
}

/**
 * Keeps only the pictures FreeITSM offered for this answer (at most three) and removes
 * every other picture reference. Returns [the answer, the picture ids it shows].
 *
 * @param int[] $offered  the picture ids that were in this answer's articles
 */
function webchatFilterAnswerPictures(string $answer, array $offered): array
{
    $offered = array_flip(array_map('intval', $offered));
    $shown = [];
    $answer = preg_replace_callback('~!\[([^\]\n]*)\]\(picture:(\d{1,10})\)~i', function ($m) use ($offered, &$shown) {
        $id = (int)$m[2];
        if (!isset($offered[$id]) || (count($shown) >= WEBCHAT_MAX_ANSWER_IMAGES && !in_array($id, $shown, true))) return '';
        if (!in_array($id, $shown, true)) $shown[] = $id;
        return '![' . str_replace(['[', ']'], '', $m[1]) . '](picture:' . $id . ')';
    }, $answer);
    return [trim(preg_replace("/\n{3,}/", "\n\n", $answer)), $shown];
}

/** An answer for the ticket the analyst reads: a picture becomes "[picture: description]". */
function webchatAnswerForTicket(string $answer): string
{
    return preg_replace('~!\[([^\]\n]*)\]\(picture:\d{1,10}\)~i', '[picture: $1]', $answer);
}

/** Remembers the pictures this conversation may be shown. */
function webchatRememberAnswerPictures(PDO $conn, int $conversationId, array $imageIds): void
{
    if (!$imageIds || !webchatImagesReady($conn)) return;
    $ins = $conn->prepare('INSERT IGNORE INTO webchat_answer_images (conversation_id, image_id, created_datetime) VALUES (?, ?, UTC_TIMESTAMP())');
    foreach ($imageIds as $id) $ins->execute([$conversationId, (int)$id]);
}

/** May this conversation be shown this picture? (It was chosen for one of its answers.) */
function webchatConversationMayView(PDO $conn, int $conversationId, int $imageId): bool
{
    if (!webchatImagesReady($conn)) return false;
    $st = $conn->prepare('SELECT 1 FROM webchat_answer_images WHERE conversation_id = ? AND image_id = ?');
    $st->execute([$conversationId, $imageId]);
    return (bool)$st->fetchColumn();
}
