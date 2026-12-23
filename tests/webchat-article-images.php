<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Web chat: pictures from Knowledge articles in answers (GH #605; Ed's decision of
 * 22 Dec 2026 - "chat-only images").
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<install> php tests/webchat-article-images.php
 *
 *   - which pictures the AI is offered: real PNG, JPEG, GIF and WebP pictures EMBEDDED as
 *     the article editor embeds them (data: addresses - 7.4.0 missed every one of these),
 *     and stored ones (this install's Knowledge image endpoint) that really belong to the
 *     article they are in; never an SVG or a fake picture; numbered 1, 2, 3 for the AI;
 *   - what survives in an answer: only pictures offered for that answer, at most three;
 *   - api/webchat/image.php serves a picture to the chat it was chosen for - and to
 *     nothing else: a wrong token, another chat, a picture never chosen, the widget's
 *     setting off, the article no longer public, all the same 404;
 *   - end to end through send.php with the stand-in model (tests/ai-compatible/mock.php,
 *     model webchat-end) when the test article reaches the AI (an install whose articles
 *     are found by embeddings may not pick a brand-new article - then that part is skipped).
 *
 * Writes ZZ605P articles, pictures, a widget and chats; removes them all.
 *
 * @wiki Web-Chat-Developer-Guide
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/tenancy.php';
require_once __DIR__ . '/../includes/ai_settings.php';
require_once __DIR__ . '/../includes/services/knowledge.php';
require_once __DIR__ . '/../includes/services/knowledge_images.php';
require_once __DIR__ . '/../includes/webchat/webchat.php';
require_once __DIR__ . '/../includes/webchat/images.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- {$detail}" : '') . "\n"; }
}

echo "\nWeb chat: pictures from the articles (GH #605)\n" . str_repeat('=', 72) . "\n";
// The AI's numbers (1, 2...) => the pictures' references (webchatNumberPictures()).
[$a1, $s1] = webchatFilterAnswerPictures("A\n![one](picture:1)\n![two](picture:2)\n![bad](picture:7)", [1 => '5', 2 => '6']);
ok('an answer keeps only pictures it was offered', $s1 === ['5', '6'] && strpos($a1, 'picture:7') === false && strpos($a1, 'picture:5') !== false, $a1);
[$a2, $s2] = webchatFilterAnswerPictures("![a](picture:1) ![b](picture:2) ![c](picture:3) ![d](picture:4)", [1 => '1', 2 => '2', 3 => '3', 4 => '4']);
ok('...at most three', $s2 === ['1', '2', '3'] && strpos($a2, 'picture:4') === false, $a2);
[$a3, $s3] = webchatFilterAnswerPictures("Text ![x](picture:9)", []);
ok('...and none at all when none were offered (the setting off)', $s3 === [] && strpos($a3, 'picture:') === false, $a3);
ok('the analyst\'s ticket copy says [picture: ...]', webchatAnswerForTicket('See ![Router lights](picture:12)') === 'See [picture: Router lights]');

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
$url = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected || $url === '') {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at, and FREEITSM_TEST_URL to that install.\n");
}
if (!webchatImagesReady($conn)) { echo "  SKIP  run Database Verification first\n"; exit(0); }
if (!moduleIsEnabled($conn, 'knowledge')) { echo "  SKIP  the Knowledge module is switched off\n"; exit(0); }
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$ctx = new ActorContext($admin, null, 'ui');

$api = function (string $file, array $body, bool $raw = false) use ($url): array {
    $ch = curl_init("$url/api/webchat/$file");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_TIMEOUT => 60]);
    $out = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $type = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    return $raw ? ['code' => $code, 'type' => $type, 'body' => $out] : ((json_decode($out, true) ?: []) + ['_code' => $code]);
};
$conv = function (string $token) use ($conn): array {
    $s = $conn->prepare("SELECT * FROM webchat_conversations WHERE token = ?"); $s->execute([$token]);
    return $s->fetch(PDO::FETCH_ASSOC) ?: [];
};

$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
$articles = []; $files = []; $images = []; $channelId = 0; $widgetId = 0; $tokens = [];
$mkImage = function (int $articleId) use ($conn, $png, $admin, &$files) {
    $stored = bin2hex(random_bytes(16)) . '.png';
    if (!is_dir(KnowledgeImageService::directory())) mkdir(KnowledgeImageService::directory(), 0775, true);
    $files[] = KnowledgeImageService::directory() . '/' . $stored;
    file_put_contents(end($files), $png);
    $conn->prepare('INSERT INTO knowledge_images (article_id, stored_name, original_name, mime_type, size_bytes, sha256, created_by_id) VALUES (?, ?, ?, ?, ?, ?, ?)')
         ->execute([$articleId, $stored, 'zz-router.png', 'image/png', strlen($png), hash('sha256', $png), $admin]);
    return (int)$conn->lastInsertId();
};
// Real pictures in each format, drawn with GD (a router with a row of lights), as the bytes
// a browser would embed.
$realPictures = function (): array {
    $im = imagecreatetruecolor(120, 60);
    imagefill($im, 0, 0, imagecolorallocate($im, 40, 44, 52));
    imagefilledrectangle($im, 10, 20, 110, 45, imagecolorallocate($im, 90, 96, 110));
    foreach ([25, 45, 65, 85] as $i => $x) imagefilledellipse($im, $x, 32, 9, 9, imagecolorallocate($im, $i === 2 ? 240 : 60, $i === 2 ? 150 : 200, 40));
    $out = [];
    foreach (['image/png' => 'imagepng', 'image/jpeg' => 'imagejpeg', 'image/gif' => 'imagegif', 'image/webp' => 'imagewebp'] as $type => $fn) {
        ob_start(); $fn($im); $out[$type] = ob_get_clean();
    }
    imagedestroy($im);
    return $out;
};
$ns = 'knowledge_ai';
$nsOrig = [];
$st = $conn->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ?');
foreach (aiSettingsKeys($ns) as $k) { $st->execute([$k]); $v = $st->fetchColumn(); $nsOrig[$k] = $v === false ? null : $v; }
$port = 19800 + random_int(0, 99);
$mock = null;

try {
    $a1 = $articles[] = KnowledgeService::saveArticle($conn, $ctx, ['title' => 'ZZ605P Router lights', 'body_html' => '<p>x</p>', 'audience' => 'public']);
    $a2 = $articles[] = KnowledgeService::saveArticle($conn, $ctx, ['title' => 'ZZ605P Other article', 'body_html' => '<p>y</p>', 'audience' => 'public']);
    $a1 = is_array($a1) ? (int)($a1['id'] ?? 0) : (int)$a1; $a2 = is_array($a2) ? (int)($a2['id'] ?? 0) : (int)$a2;
    $articles = [$a1, $a2];
    $img1 = $images[] = $mkImage($a1);          // belongs to article 1
    $img2 = $images[] = $mkImage($a2);          // belongs to article 2
    $img3 = $images[] = $mkImage($a1);          // article 1, never chosen
    // Real pictures, embedded the way the article editor embeds them (knowledge.js
    // kbEmbedImage(): a data: address) - Upload, paste, drag and Insert picture from Files
    // all do this. 7.4.0 missed every one of them (23 Dec 2026, @acelr22).
    $real = $realPictures();
    $dataUrl = fn(string $type) => 'data:' . $type . ';base64,' . base64_encode($real[$type]);
    $svg = 'data:image/svg+xml;base64,' . base64_encode('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
    $fakePng = 'data:image/png;base64,' . base64_encode('this is not a picture at all');
    $body1 = '<p>If the router\'s lights are orange, restart it.</p><p><img src="' . $dataUrl('image/png') . '" alt="Router lights from above"></p>'
           . '<p><img src="' . BASE_URL . 'api/knowledge/image.php?id=' . $img1 . '" alt="Router lights"></p>'
           . '<p><img src="' . $dataUrl('image/jpeg') . '"></p><p><img src="' . $dataUrl('image/gif') . '" alt="Blinking light"></p>'
           . '<p><img src="' . $dataUrl('image/webp') . '" alt="Back panel"></p><p><img src="' . $svg . '" alt="Drawing"></p>'
           . '<p><img src="' . $fakePng . '" alt="Fake"></p>'
           . '<p><img src="' . BASE_URL . 'api/knowledge/image.php?id=' . $img2 . '" alt="Borrowed"></p><p><img src="https://elsewhere.example/x.png" alt="Outside"></p>';
    $conn->prepare('UPDATE knowledge_articles SET body = ? WHERE id = ?')->execute([$body1, $a1]);
    $ref = fn(string $type) => 'e' . $a1 . '-' . sha1(base64_encode($real[$type]));
    $fakeRef = 'e' . $a1 . '-' . sha1(base64_encode('this is not a picture at all'));

    echo "\nWhat the AI is offered\n";
    $rows = [['id' => $a1, 'title' => 'ZZ605P Router lights', 'body' => $body1]];
    $pics = webchatArticlePictures($conn, $rows);
    ok('the article\'s own stored picture is offered, with its description', ($pics[$a1][$img1] ?? '') === 'Router lights', json_encode($pics));
    ok('EMBEDDED pictures are offered - PNG, JPEG, GIF and WebP (the 7.4.0 gap)',
        isset($pics[$a1][$ref('image/png')], $pics[$a1][$ref('image/jpeg')], $pics[$a1][$ref('image/gif')], $pics[$a1][$ref('image/webp')]), json_encode($pics));
    ok('...with its description, or "a picture in <title>" when it has none (a pasted picture)',
        $pics[$a1][$ref('image/png')] === 'Router lights from above' && $pics[$a1][$ref('image/jpeg')] === 'a picture in ZZ605P Router lights', json_encode($pics));
    ok('...never an SVG, a "PNG" that is not one, another article\'s picture pasted in, or an outside address',
        !isset($pics[$a1][$img2]) && !in_array('Drawing', $pics[$a1], true) && !in_array('Fake', $pics[$a1], true)
        && !in_array('Outside', $pics[$a1], true) && count($pics[$a1]) === 5, json_encode($pics));
    $offered = webchatNumberPictures($pics);
    ok('the AI numbers them 1, 2, 3... in the order they appear', ($offered[1] ?? '') === $ref('image/png') && ($offered[2] ?? '') === (string)$img1, json_encode($offered));
    $ctxText = webchatContextWithPictures($rows, $pics, $offered);
    ok('the AI\'s context marks them [picture N: description], and nothing else',
        strpos($ctxText, '[picture 1: Router lights from above]') !== false && strpos($ctxText, '[picture 2: Router lights]') !== false
        && strpos($ctxText, 'Drawing') === false && strpos($ctxText, 'Borrowed') === false && strpos($ctxText, 'base64') === false, $ctxText);
    [$fa, $fs] = webchatFilterAnswerPictures("Look:\n![Lights](picture:1)\n![Panel](picture:2)\n![x](picture:99)", $offered);
    ok('an answer\'s numbers become the pictures\' own references', $fs === [$ref('image/png'), (string)$img1]
        && strpos($fa, 'picture:' . $ref('image/png')) !== false && strpos($fa, 'picture:99') === false, $fa);
    ok('the ticket copy says [picture: ...] for an embedded one too', webchatAnswerForTicket($fa) === "Look:\n[picture: Lights]\n[picture: Panel]", webchatAnswerForTicket($fa));

    echo "\nThe picture endpoint\n";
    $conn->prepare("INSERT INTO messaging_channels (name, channel_type, provider, tenant_id, is_active) VALUES ('ZZ605P Help', 'webchat', 'freeitsm', ?, 1)")->execute([getDefaultTenantId($conn)]);
    $channelId = (int)$conn->lastInsertId();
    $key = webchatGenerateKey();
    $conn->prepare("INSERT INTO webchat_widgets (channel_id, widget_key, require_email, ai_enabled, ai_mode, show_article_images) VALUES (?, ?, 0, 1, 'assist', 1)")->execute([$channelId, $key]);
    $widgetId = (int)$conn->lastInsertId();
    $t1 = $tokens[] = (string)($api('start.php', ['key' => $key])['token'] ?? '');
    $t2 = $tokens[] = (string)($api('start.php', ['key' => $key])['token'] ?? '');
    $c1 = $conv($t1);
    webchatRememberAnswerPictures($conn, (int)$c1['id'], [$img1]);
    $r = $api('image.php', ['key' => $key, 'token' => $t1, 'id' => $img1], true);
    ok('POSITIVE CONTROL: the chat it was chosen for gets the picture', $r['code'] === 200 && str_starts_with($r['type'], 'image/png') && $r['body'] === $png, $r['code'] . ' ' . $r['type']);
    $r = $api('image.php', ['key' => $key, 'token' => 'wc-not-a-token', 'id' => $img1], true);
    ok('a wrong token: 404', $r['code'] === 404, (string)$r['code']);
    $r = $api('image.php', ['key' => $key, 'token' => $t2, 'id' => $img1], true);
    ok('another chat on the same widget: 404', $r['code'] === 404, (string)$r['code']);
    $r = $api('image.php', ['key' => $key, 'token' => $t1, 'id' => $img3], true);
    ok('a picture of the same article never chosen for this chat: 404', $r['code'] === 404, (string)$r['code']);
    $conn->prepare('UPDATE webchat_widgets SET show_article_images = 0 WHERE id = ?')->execute([$widgetId]);
    $r = $api('image.php', ['key' => $key, 'token' => $t1, 'id' => $img1], true);
    ok('the widget\'s setting switched off: 404', $r['code'] === 404, (string)$r['code']);
    $conn->prepare('UPDATE webchat_widgets SET show_article_images = 1 WHERE id = ?')->execute([$widgetId]);
    $conn->prepare("UPDATE knowledge_articles SET audience = 'internal' WHERE id = ?")->execute([$a1]);
    $r = $api('image.php', ['key' => $key, 'token' => $t1, 'id' => $img1], true);
    ok('the article no longer public: 404', $r['code'] === 404, (string)$r['code']);
    $conn->prepare("UPDATE knowledge_articles SET audience = 'public' WHERE id = ?")->execute([$a1]);
    $r = $api('image.php', ['key' => $key, 'token' => $t1, 'id' => $img1], true);
    ok('...and public again: served again', $r['code'] === 200, (string)$r['code']);

    echo "\nThe picture endpoint - embedded pictures\n";
    webchatRememberAnswerPictures($conn, (int)$c1['id'], [$ref('image/png'), $ref('image/jpeg'), $ref('image/gif'), $ref('image/webp'), $fakeRef]);
    foreach (['image/png', 'image/jpeg', 'image/gif', 'image/webp'] as $type) {
        $r = $api('image.php', ['key' => $key, 'token' => $t1, 'id' => $ref($type)], true);
        ok("POSITIVE CONTROL: an embedded $type is served to its chat, byte for byte", $r['code'] === 200 && str_starts_with($r['type'], $type) && $r['body'] === $real[$type], $r['code'] . ' ' . $r['type']);
    }
    $r = $api('image.php', ['key' => $key, 'token' => $t2, 'id' => $ref('image/png')], true);
    ok('another chat: 404', $r['code'] === 404, (string)$r['code']);
    $r = $api('image.php', ['key' => $key, 'token' => $t1, 'id' => $fakeRef], true);
    ok('a "PNG" whose bytes are not a picture: 404, even though it was remembered', $r['code'] === 404, (string)$r['code']);
    $r = $api('image.php', ['key' => $key, 'token' => $t1, 'id' => 'e' . $a2 . '-' . sha1(base64_encode($real['image/png']))], true);
    ok('the same picture named under another article: 404', $r['code'] === 404, (string)$r['code']);
    $conn->prepare("UPDATE knowledge_articles SET audience = 'internal' WHERE id = ?")->execute([$a1]);
    $r = $api('image.php', ['key' => $key, 'token' => $t1, 'id' => $ref('image/png')], true);
    ok('the article no longer public: 404', $r['code'] === 404, (string)$r['code']);
    $conn->prepare("UPDATE knowledge_articles SET audience = 'public' WHERE id = ?")->execute([$a1]);
    $conn->prepare('UPDATE knowledge_articles SET body = ? WHERE id = ?')->execute([str_replace($dataUrl('image/gif'), 'x.gif', $body1), $a1]);
    $r = $api('image.php', ['key' => $key, 'token' => $t1, 'id' => $ref('image/gif')], true);
    ok('a picture since taken out of the article: 404', $r['code'] === 404, (string)$r['code']);
    $conn->prepare('UPDATE knowledge_articles SET body = ? WHERE id = ?')->execute([$body1, $a1]);

    echo "\nEnd to end, with the stand-in model\n";
    $mock = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", 'tests/ai-compatible/mock.php'],
        [1 => ['file', sys_get_temp_dir() . "/wc605p-$port.out", 'w'], 2 => ['file', sys_get_temp_dir() . "/wc605p-$port.err", 'w']], $pipes, dirname(__DIR__));
    usleep(700000);
    aiSettingsSave($conn, $ns, ['provider' => 'openai_compatible', 'model' => 'webchat-end', 'api_key' => '', 'clear_api_key' => true, 'compatible_base_url' => "http://127.0.0.1:$port/v1"]);
    $t3 = $tokens[] = (string)($api('start.php', ['key' => $key])['token'] ?? '');
    $api('send.php', ['key' => $key, 'token' => $t3, 'message' => 'show me a picture of the router lights']);
    $c3 = $conv($t3);
    $ai = (string)$conn->query("SELECT body FROM webchat_messages WHERE conversation_id = " . (int)$c3['id'] . " AND sender = 'ai' ORDER BY id DESC LIMIT 1")->fetchColumn();
    if (strpos($ai, 'no picture') !== false) {
        echo "  SKIP  the test article did not reach the AI on this install (articles found by embeddings) - the parts above still prove the rules\n";
    } else {
        ok('the answer keeps the picture it was offered (the embedded PNG, picture 1), and drops the one it was not',
            strpos($ai, 'picture:' . $ref('image/png')) !== false && strpos($ai, 'picture:999999') === false, $ai);
        ok('...and that picture is now this chat\'s to fetch', webchatConversationMayViewEmbedded($conn, (int)$c3['id'], $a1, sha1(base64_encode($real['image/png']))));
        $r = $api('image.php', ['key' => $key, 'token' => $t3, 'id' => $ref('image/png')], true);
        ok('...and the endpoint serves it to that chat', $r['code'] === 200 && $r['body'] === $real['image/png'], (string)$r['code']);
        $tk = (int)$c3['ticket_id'];
        $tb = (string)$conn->query("SELECT GROUP_CONCAT(body_content SEPARATOR '\n') FROM emails WHERE ticket_id = $tk AND direction = 'Outbound'")->fetchColumn();
        ok('the analyst\'s ticket says [picture: Router lights], with no raw reference', strpos($tb, '[picture: Router lights]') !== false && strpos($tb, '](picture:') === false, $tb);
    }
} catch (Throwable $e) {
    ok('no unexpected error', false, get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($nsOrig as $k => $v) {
        if ($v === null) $conn->prepare('DELETE FROM system_settings WHERE setting_key = ?')->execute([$k]);
        else $conn->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$k, $v]);
    }
    if ($mock) proc_terminate($mock);
    foreach ($tokens as $tok) {
        if ($tok === '') continue;
        $c = $conv($tok);
        if (!$c) continue;
        if (!empty($c['ticket_id'])) {
            $t = (int)$c['ticket_id'];
            foreach (["DELETE FROM email_attachments WHERE email_id IN (SELECT id FROM emails WHERE ticket_id = $t)", "DELETE FROM emails WHERE ticket_id = $t",
                      "DELETE FROM ticket_notes WHERE ticket_id = $t", "DELETE FROM ticket_audit WHERE ticket_id = $t", "DELETE FROM tickets WHERE id = $t"] as $sql) {
                try { $conn->exec($sql); } catch (Throwable $e) {}
            }
        }
        foreach (['webchat_answer_images', 'webchat_answer_embedded_images', 'webchat_ai_articles', 'webchat_messages'] as $tbl) {
            try { $conn->exec("DELETE FROM $tbl WHERE conversation_id = " . (int)$c['id']); } catch (Throwable $e) {}
        }
        $conn->exec("DELETE FROM webchat_conversations WHERE id = " . (int)$c['id']);
    }
    if ($widgetId) $conn->exec("DELETE FROM webchat_widgets WHERE id = $widgetId");
    if ($channelId) $conn->exec("DELETE FROM messaging_channels WHERE id = $channelId");
    foreach ($files as $f) if (is_file($f)) unlink($f);
    foreach ($articles as $id) {
        if (!$id) continue;
        foreach (['DELETE FROM knowledge_images WHERE article_id = ?', "DELETE FROM knowledge_acl WHERE object_type = 'article' AND object_id = ?",
                  'DELETE FROM knowledge_article_tags WHERE article_id = ?', 'DELETE FROM knowledge_article_versions WHERE article_id = ?',
                  "DELETE FROM knowledge_audit WHERE object_type = 'article' AND object_id = ?", 'DELETE FROM knowledge_articles WHERE id = ?'] as $sql) {
            try { $conn->prepare($sql)->execute([$id]); } catch (Throwable $e) {}
        }
    }
    try { $conn->exec("DELETE FROM ai_activity_log WHERE model = 'webchat-end'"); } catch (Throwable $e) {}
    ok('everything it made is gone again', (int)$conn->query("SELECT (SELECT COUNT(*) FROM knowledge_articles WHERE title LIKE 'ZZ605P%') + (SELECT COUNT(*) FROM messaging_channels WHERE name LIKE 'ZZ605P%')")->fetchColumn() === 0);
}

echo "\n" . str_repeat('-', 72) . "\n  {$pass} passed, {$fail} failed\n\n";
exit($fail ? 1 : 0);
