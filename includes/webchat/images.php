<?php
/**
 * Pictures from Knowledge articles in web chat answers (GH #605).
 *
 * IN PLAIN TERMS
 * --------------
 * When a widget has "Show pictures from the articles in answers" on (off by default), the
 * AI is told which pictures are in the articles its answer is built from, as
 * [picture N: description] (N = 1, 2, 3... for this answer), and may show up to three by
 * writing ![description](picture:N). FreeITSM keeps only pictures it offered for THAT
 * answer, swaps N for the picture's own reference, remembers it against the conversation,
 * and api/webchat/image.php hands a picture to the widget only for a conversation that
 * holds a row for it.
 *
 * TWO KINDS OF PICTURE IN AN ARTICLE
 * ----------------------------------
 *  - EMBEDDED - <img src="data:image/png;base64,...">. Every picture added in the article
 *    editor is one of these: the Upload tab, paste, drag and drop, and Insert picture from
 *    Files all embed a copy (knowledge.js kbEmbedImage()). Reference: "e<article id>-<sha1
 *    of the base64>"; remembered in webchat_answer_embedded_images; served by decoding it
 *    from the article as it is NOW (webchatEmbeddedPicture()).
 *  - STORED - <img src=".../api/knowledge/image.php?id=N">, a knowledge_images row. Only the
 *    REST API makes these (POST /knowledge/articles/{id}/images). Reference: "N";
 *    remembered in webchat_answer_images.
 * TRAP: 7.4.0 read only the STORED kind, so pictures added in the editor were never offered
 * (found 23 Dec 2026 when @acelr22 tried it; both tests had made their pictures through the
 * REST API). Any new way of putting a picture into an article must be recognised in
 * webchatPictureRef(), or the chat silently shows nothing.
 *
 * THE RULES (Ed, 22 Dec 2026 - an exception to "no content without authentication",
 * 19 Nov 2026, chosen as "chat-only images")
 * ---------
 *  - The chat's private token is the visitor's credential: a picture is served only with
 *    it, only to the conversation it was chosen for, only while the widget's setting is
 *    on, and only while a web chat visitor may still read the article (live, public, the
 *    widget's company - knowledgeCanRead() with KnowledgeViewer::forWebChat()).
 *  - The visitor sees nothing they could not already read: the AI was given the article's
 *    text for this answer; the picture is part of that article.
 *  - No walking ids: a reference the conversation was never shown is 404, like a missing one.
 *  - An embedded picture is served only as PNG, JPEG, GIF or WebP whose bytes really are
 *    that format - never SVG or anything else a data: address could hold.
 *
 * DESCRIPTIONS (optional, #605 follow-up): when a picture-description model is set up
 * (includes/knowledge/picture_descriptions.php), a picture already described is offered
 * as [picture N: <alt> - <what the model saw>]. The chat never waits for one: a picture
 * not described yet is offered by its alt text, exactly as without the model.
 *
 * TRAP: never serve a picture by its reference alone here, and never put the chat token in
 * a picture's address - the widget fetches pictures with the token in the request body.
 */
require_once __DIR__ . '/webchat.php';
// The picture finder and the optional descriptions are shared with Knowledge (#605 follow-up).
require_once __DIR__ . '/../knowledge/picture_descriptions.php';

/** The most pictures one answer may show. */
const WEBCHAT_MAX_ANSWER_IMAGES = 3;

/** Has Database Verification added the pictures column and tables? */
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

/** Has Database Verification added the table for embedded pictures (23 Dec 2026)? */
function webchatEmbeddedImagesReady(PDO $conn): bool
{
    static $ready = [];
    $k = spl_object_id($conn);
    if (!isset($ready[$k])) {
        try {
            $conn->query('SELECT conversation_id, article_id, picture_hash FROM webchat_answer_embedded_images LIMIT 0');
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
 * The reference of one <img> tag in an article, or null when it is not a picture a chat
 * may show: "N" for a stored picture, "e<article id>-<sha1>" for an embedded one.
 * Possessive quantifiers for the base64 run: an embedded picture can be megabytes in one attribute.
 * TRAP: never make the [^"'\s>]* before "api/knowledge" possessive - it would swallow the
 * address and never give it back, and no stored picture would match (a test caught it).
 */
function webchatPictureRef(string $tag, int $articleId): ?string
{
    if (preg_match('~\bsrc\s*=\s*["\']?[^"\'\s>]*api/knowledge/image\.php\?id=(\d{1,10})~i', $tag, $m)) {
        return (string)(int)$m[1];
    }
    $embedded = webchatEmbeddedFromTag($tag);
    return $embedded ? 'e' . $articleId . '-' . $embedded['hash'] : null;
}

/** An embedded picture in an <img> tag: ['type', 'base64', 'hash'], or null - kbEmbeddedPictureFromTag(). */
function webchatEmbeddedFromTag(string $tag): ?array
{
    return kbEmbeddedPictureFromTag($tag);
}

/** Splits a reference: ['stored', image id] / ['embedded', article id, sha1] / null. */
function webchatParsePictureRef(string $ref): ?array
{
    if (preg_match('~^\d{1,10}$~', $ref)) return ['stored', (int)$ref];
    if (preg_match('~^e(\d{1,10})-([0-9a-f]{40})$~', $ref, $m)) return ['embedded', (int)$m[1], $m[2]];
    return null;
}

/**
 * The pictures in each article, as the AI is told about them: [article id => [reference => description]].
 * Embedded pictures and stored ones; a stored picture only when it really belongs to that
 * article (knowledge_images.article_id) - an article cannot borrow another article's
 * picture by pasting its address.
 *
 * @param array $articles  rows with id, title and body (kbRetrieveArticles())
 */
function webchatArticlePictures(PDO $conn, array $articles): array
{
    $found = [];
    foreach ($articles as $a) {
        $body = (string)($a['body'] ?? '');
        if ($body === '' || (stripos($body, 'image.php') === false && stripos($body, 'data:image') === false)) continue;
        if (!preg_match_all('~<img\b[^>]*+>~i', $body, $tags)) continue;
        $title = trim((string)($a['title'] ?? ''));
        foreach ($tags[0] as $tag) {
            $ref = webchatPictureRef($tag, (int)$a['id']);
            if ($ref === null) continue;
            $alt = preg_match('~\balt\s*=\s*"([^"]*)"~i', $tag, $am) ? html_entity_decode($am[1], ENT_QUOTES, 'UTF-8') : '';
            $found[(int)$a['id']][$ref] = trim(preg_replace('/\s+/', ' ', $alt));
        }
        // A pasted picture has no description: say where it is from instead.
        if (!empty($found[(int)$a['id']])) {
            foreach ($found[(int)$a['id']] as $ref => $alt) {
                if ($alt === '' && $ref[0] === 'e') $found[(int)$a['id']][$ref] = $title !== '' ? 'a picture in ' . $title : 'picture';
            }
        }
    }
    if (!$found) return [];
    // Stored pictures: only those that belong to the article they are in.
    $ids = [];
    foreach ($found as $pics) foreach (array_keys($pics) as $ref) if (ctype_digit((string)$ref)) $ids[] = (int)$ref;
    $owner = [];
    if ($ids) {
        $st = $conn->prepare('SELECT id, article_id, original_name FROM knowledge_images WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $st->execute($ids);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $owner[(int)$r['id']] = [(int)$r['article_id'], (string)$r['original_name']];
    }
    $out = [];
    foreach ($found as $articleId => $pics) {
        foreach ($pics as $ref => $alt) {
            $ref = (string)$ref;   // PHP turns "12" keys into ints
            if (ctype_digit($ref)) {
                $id = (int)$ref;
                if (!isset($owner[$id]) || $owner[$id][0] !== $articleId) continue;
                if ($alt === '') $alt = preg_replace('/\.[a-z0-9]+$/i', '', $owner[$id][1]);
            }
            $out[$articleId][$ref] = mb_substr($alt !== '' ? $alt : 'picture', 0, 120);
        }
    }
    // Optional: what a picture-description model saw in each picture (never waited for).
    $keys = [];
    foreach ($out as $pics) foreach (array_keys($pics) as $ref) $keys[(string)$ref] = webchatDescriptionKey((string)$ref);
    $seen = kbPictureDescriptions($conn, array_filter($keys));
    foreach ($out as $articleId => $pics) {
        foreach ($pics as $ref => $label) {
            $d = $seen[$keys[(string)$ref] ?? ''] ?? '';
            if ($d === '') continue;
            // A pasted picture's stand-in label says nothing the description does not.
            $out[$articleId][$ref] = (str_starts_with($label, 'a picture in ') || $label === 'picture') ? $d : $label . ' - ' . $d;
        }
    }
    return $out;
}

/** The description key of a reference: "e:<sha1>" for an embedded picture, "s:<id>" for a stored one. */
function webchatDescriptionKey(string $ref): ?string
{
    $p = webchatParsePictureRef($ref);
    if (!$p) return null;
    return $p[0] === 'stored' ? 's:' . $p[1] : 'e:' . $p[2];
}

/**
 * The numbers the AI uses for this answer's pictures: [1 => reference, 2 => ...], in the
 * order they appear. Small numbers, never the references - the AI copies numbers reliably.
 *
 * @param array $pictures  webchatArticlePictures()
 */
function webchatNumberPictures(array $pictures): array
{
    $offered = [];
    foreach ($pictures as $pics) {
        foreach (array_keys($pics) as $ref) {
            $ref = (string)$ref;
            if (!in_array($ref, $offered, true)) $offered[count($offered) + 1] = $ref;
        }
    }
    return $offered;
}

/**
 * The AI's context with pictures marked where they are in each article: an <img> of a
 * picture on offer becomes " [picture N: description] " before the tags are stripped.
 * Everything else exactly as kbBuildContext().
 *
 * @param array $pictures  webchatArticlePictures()
 * @param array $offered   webchatNumberPictures()
 */
function webchatContextWithPictures(array $articles, array $pictures, array $offered): string
{
    $numbers = array_flip($offered);
    $ctx = '';
    foreach ($articles as $a) {
        $id = (int)($a['id'] ?? 0);
        $body = (string)($a['body'] ?? '');
        if (!empty($pictures[$id])) {
            $body = preg_replace_callback('~<img\b[^>]*+>~i', function ($m) use ($pictures, $numbers, $id) {
                $ref = webchatPictureRef($m[0], $id);
                return $ref !== null && isset($pictures[$id][$ref], $numbers[$ref])
                    ? ' [picture ' . $numbers[$ref] . ': ' . $pictures[$id][$ref] . '] ' : ' ';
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
 * Keeps only the pictures FreeITSM offered for this answer (at most three), writes each as
 * its own reference, and removes every other picture reference.
 * Returns [the answer, the references it shows].
 *
 * @param array $offered  webchatNumberPictures(): the AI's number => reference
 */
function webchatFilterAnswerPictures(string $answer, array $offered): array
{
    $shown = [];
    $answer = preg_replace_callback('~!\[([^\]\n]*)\]\(picture:(\d{1,10})\)~i', function ($m) use ($offered, &$shown) {
        $ref = isset($offered[(int)$m[2]]) ? (string)$offered[(int)$m[2]] : null;
        if ($ref === null || (count($shown) >= WEBCHAT_MAX_ANSWER_IMAGES && !in_array($ref, $shown, true))) return '';
        if (!in_array($ref, $shown, true)) $shown[] = $ref;
        return '![' . str_replace(['[', ']'], '', $m[1]) . '](picture:' . $ref . ')';
    }, $answer);
    return [trim(preg_replace("/\n{3,}/", "\n\n", $answer)), $shown];
}

/** An answer for the ticket the analyst reads: a picture becomes "[picture: description]". */
function webchatAnswerForTicket(string $answer): string
{
    return preg_replace('~!\[([^\]\n]*)\]\(picture:(?:\d{1,10}|e\d{1,10}-[0-9a-f]{40})\)~i', '[picture: $1]', $answer);
}

/** Remembers the pictures this conversation may be shown (references from webchatFilterAnswerPictures()). */
function webchatRememberAnswerPictures(PDO $conn, int $conversationId, array $refs): void
{
    if (!$refs || !webchatImagesReady($conn)) return;
    $stored = $conn->prepare('INSERT IGNORE INTO webchat_answer_images (conversation_id, image_id, created_datetime) VALUES (?, ?, UTC_TIMESTAMP())');
    $embedded = webchatEmbeddedImagesReady($conn)
        ? $conn->prepare('INSERT IGNORE INTO webchat_answer_embedded_images (conversation_id, article_id, picture_hash, created_datetime) VALUES (?, ?, ?, UTC_TIMESTAMP())')
        : null;
    foreach ($refs as $ref) {
        $p = webchatParsePictureRef((string)$ref);
        if (!$p) continue;
        if ($p[0] === 'stored') $stored->execute([$conversationId, $p[1]]);
        elseif ($embedded) $embedded->execute([$conversationId, $p[1], $p[2]]);
    }
}

/** May this conversation be shown this stored picture? (It was chosen for one of its answers.) */
function webchatConversationMayView(PDO $conn, int $conversationId, int $imageId): bool
{
    if (!webchatImagesReady($conn)) return false;
    $st = $conn->prepare('SELECT 1 FROM webchat_answer_images WHERE conversation_id = ? AND image_id = ?');
    $st->execute([$conversationId, $imageId]);
    return (bool)$st->fetchColumn();
}

/** May this conversation be shown this embedded picture? (It was chosen for one of its answers.) */
function webchatConversationMayViewEmbedded(PDO $conn, int $conversationId, int $articleId, string $hash): bool
{
    if (!webchatEmbeddedImagesReady($conn)) return false;
    $st = $conn->prepare('SELECT 1 FROM webchat_answer_embedded_images WHERE conversation_id = ? AND article_id = ? AND picture_hash = ?');
    $st->execute([$conversationId, $articleId, $hash]);
    return (bool)$st->fetchColumn();
}

/**
 * An embedded picture as the article holds it NOW: ['mime', 'bytes'], or null when the
 * article no longer has it, or its bytes are not really the format it claims.
 * The caller has already checked the visitor may read the article.
 */
function webchatEmbeddedPicture(PDO $conn, int $articleId, string $hash): ?array
{
    $st = $conn->prepare('SELECT body FROM knowledge_articles WHERE id = ?');
    $st->execute([$articleId]);
    $body = (string)$st->fetchColumn();
    if ($body === '' || !preg_match_all('~<img\b[^>]*+>~i', $body, $tags)) return null;
    foreach ($tags[0] as $tag) {
        $e = webchatEmbeddedFromTag($tag);
        if (!$e || !hash_equals($e['hash'], $hash)) continue;
        $bytes = base64_decode($e['base64'], true);
        if ($bytes === false || $bytes === '') return null;
        $info = @getimagesizefromstring($bytes);
        if (!$info || $info[2] !== KB_PICTURE_TYPES[$e['type']]) return null;
        return ['mime' => image_type_to_mime_type($info[2]), 'bytes' => $bytes];
    }
    return null;
}
