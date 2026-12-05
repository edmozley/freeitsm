<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Knowledge from web chats a person answered (Ed's idea, 5 Dec 2026; stages 1, 2 and 3).
 *
 *   FREEITSM_TEST_DATABASE=<test db> FREEITSM_TEST_URL=http://localhost/<install> php tests/knowledge-chat-learn.php
 *
 * Over a ZZ web chat (a ZZ ticket a person answered), removed at the end, through
 * api/knowledge/chat_learn.php and writeup_save.php as a signed-in administrator:
 *   - the list is off until the setting is on; a chat joins once its ticket is closed,
 *     or as soon as a person answered when set so;
 *   - the privacy check finds the visitor's name and email, email addresses, IPs and
 *     phone numbers - in code, whatever the AI wrote - and a draft with them is not
 *     saved until confirmed; a clean draft is saved unpublished and the chat marked written;
 *   - Dismiss and Restore.
 * Stage 2 (improve an existing article, api/knowledge/chat_improve.php): reading the AI's
 *   answer; the closest articles; a proposal for an article that does not exist is refused
 *   before any AI call; Save refuses an article changed meanwhile and personal details, strips
 *   a <script>, keeps the old text as a version and marks the chat written, pointing at it.
 * Stage 3 (hand-offs saved): web chat records the three closest articles behind an answer only
 *   from the embedding search and only while the setting is on; a later chat counts as saved
 *   only when that article was its CLOSEST, it came after the article, nobody was asked for,
 *   offered or joined, and it has gone quiet.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/knowledge/chat_learn.php';
require_once __DIR__ . '/../includes/webchat/ai.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? '  <- ' . json_encode($detail) : '') . "\n"; }
}

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
$url = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected || $url === '') { echo "Set FREEITSM_TEST_DATABASE and FREEITSM_TEST_URL.\n"; exit(1); }
echo "Knowledge from web chats (stage 1)\n";
if (!chatLearnReady($conn)) { echo "Run Database Verification first.\n"; exit(1); }

echo "\n- the privacy check\n";
$conv = ['visitor_name' => 'Jordan Blake', 'visitor_email' => 'jordan.blake@example.invalid'];
ok('a clean how-to finds nothing', chatLearnPrivacyHits($conv, '<h1>Reset your VPN</h1><p>Open the client, choose Settings, then Reset.</p>') === []);
$h = chatLearnPrivacyHits($conv, '<p>Ask jordan.blake@example.invalid to restart.</p>');
ok('the visitor\'s email is found', in_array("the visitor's email address", $h, true), $h);
ok('the visitor\'s name is found', (bool)array_filter(chatLearnPrivacyHits($conv, '<p>Jordan said it failed.</p>'), fn($x) => str_contains($x, 'name')));
ok('an email address is found', (bool)array_filter(chatLearnPrivacyHits($conv, '<p>Mail help@contoso.example</p>'), fn($x) => str_contains($x, 'email address (')));
ok('an IP address is found', (bool)array_filter(chatLearnPrivacyHits($conv, '<p>Ping 10.20.30.40 first.</p>'), fn($x) => str_contains($x, 'IP')));
ok('a phone number is found', (bool)array_filter(chatLearnPrivacyHits($conv, '<p>Call +44 20 7946 0123 now.</p>'), fn($x) => str_contains($x, 'phone')));
ok('a version number is not a phone number', chatLearnPrivacyHits($conv, '<p>Install version 6.0.0 or later.</p>') === []);

echo "\n- reading the AI's answer (stage 2)\n";
$pr = chatLearnParseImprove("NO_CHANGE: The person reset the account; nothing general to add.\nmore");
ok('NO_CHANGE is read, with its reason', $pr['verdict'] === 'no_change' && $pr['reason'] === 'The person reset the account; nothing general to add.', $pr);
$pr = chatLearnParseImprove("TITLE: Connect to the VPN from home\nCHANGE: Added the reset step.\n<p>Open the client.</p><p>Choose Reset.</p>");
ok('an improvement is read: title, change and body', $pr['verdict'] === 'improve' && $pr['title'] === 'Connect to the VPN from home'
    && $pr['change'] === 'Added the reset step.' && str_starts_with($pr['body_html'], '<p>Open the client.</p>'), $pr);
$pr = chatLearnParseImprove("```html\nTITLE: X\n<p>Body</p>\n```");
ok('...also inside a code fence, and without a CHANGE line', $pr['verdict'] === 'improve' && $pr['body_html'] === '<p>Body</p>', $pr);
ok('anything else is unreadable - never saved', chatLearnParseImprove('Sure! Here is the article.')['verdict'] === 'unreadable');
ok('a title with no body is unreadable', chatLearnParseImprove("TITLE: X\n")['verdict'] === 'unreadable');

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';
$sid = 'zzcl' . bin2hex(random_bytes(6)); $csrf = bin2hex(random_bytes(32));
file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $admin . ';analyst_name|s:2:"zz";is_admin|i:1;csrf_token|s:64:"' . $csrf . '";');
$http = function (string $path, ?array $post = null) use ($url, $sid, $csrf): array {
    $ch = curl_init("$url/api/knowledge/$path");
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 60];
    if ($post !== null) $o += [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($post), CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf]];
    curl_setopt_array($ch, $o);
    return json_decode((string)curl_exec($ch), true) ?: [];
};
$setting = function (string $k, ?string $v) use ($conn) {
    if ($v === null) $conn->prepare('DELETE FROM system_settings WHERE setting_key = ?')->execute([$k]);
    else $conn->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$k, $v]);
};
$old = [];
foreach (['knowledge_chat_learn', 'knowledge_chat_learn_answered'] as $k) {
    $s = $conn->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ?'); $s->execute([$k]); $old[$k] = $s->fetchColumn();
}
$tag = 'ZZCL' . strtoupper(bin2hex(random_bytes(2)));
$made = ['channel' => 0, 'ticket' => 0, 'conv' => 0, 'article' => 0, 'kb' => 0, 'later' => []];
$ids = fn(array $r) => array_column($r['chats'] ?? [], 'conversation_id');

try {
    $open = (int)$conn->query("SELECT id FROM ticket_statuses WHERE is_closed = 0 ORDER BY id LIMIT 1")->fetchColumn();
    $closed = (int)$conn->query("SELECT id FROM ticket_statuses WHERE is_closed = 1 ORDER BY id LIMIT 1")->fetchColumn();
    $conn->prepare("INSERT INTO messaging_channels (name, channel_type, is_active) VALUES (?, 'webchat', 1)")->execute(["$tag chat"]);
    $made['channel'] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO tickets (ticket_number, subject, status_id, created_datetime) VALUES (?, ?, ?, UTC_TIMESTAMP())")->execute(["$tag-1", "$tag VPN will not connect from home", $open]);
    $made['ticket'] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO webchat_conversations (channel_id, token, ticket_id, visitor_name, visitor_email, handoff_datetime, agent_joined_datetime)
                    VALUES (?, ?, ?, 'Jordan Blake', 'jordan.blake@example.invalid', UTC_TIMESTAMP(), UTC_TIMESTAMP())")
         ->execute([$made['channel'], bin2hex(random_bytes(16)), $made['ticket']]);
    $conv = $made['conv'] = (int)$conn->lastInsertId();

    echo "\n- the list\n";
    $setting('knowledge_chat_learn', '0');
    $r = $http('chat_learn.php?status=open');
    ok('off by default: no list', !empty($r['success']) && $r['enabled'] === false && ($r['chats'] ?? null) === [], $r);
    $setting('knowledge_chat_learn', '1'); $setting('knowledge_chat_learn_answered', '0');
    ok('on: a chat whose ticket is still open is not listed yet', !in_array($conv, $ids($http('chat_learn.php?status=open')), true));
    $setting('knowledge_chat_learn_answered', '1');
    ok('...unless set to "as soon as a person has answered"', in_array($conv, $ids($http('chat_learn.php?status=open')), true));
    $setting('knowledge_chat_learn_answered', '0');
    $conn->exec("UPDATE tickets SET status_id = $closed WHERE id = {$made['ticket']}");
    ok('closed: listed', in_array($conv, $ids($http('chat_learn.php?status=open')), true));
    $http('chat_learn.php', ['conversation_id' => $conv, 'action' => 'dismiss']);
    ok('Dismiss moves it to Not needed', !in_array($conv, $ids($http('chat_learn.php?status=open')), true) && in_array($conv, $ids($http('chat_learn.php?status=dismissed')), true));
    $http('chat_learn.php', ['conversation_id' => $conv, 'action' => 'restore']);
    ok('Restore brings it back', in_array($conv, $ids($http('chat_learn.php?status=open')), true));

    echo "\n- saving a draft from it\n";
    $r = $http('writeup_save.php', ['title' => "$tag VPN from home", 'body_html' => '<p>Jordan should reconnect; call +44 20 7946 0123.</p>', 'conversation_id' => $conv]);
    ok('personal details: not saved, and says what it found', empty($r['success']) && count($r['privacy'] ?? []) >= 2, $r);
    $r = $http('writeup_save.php', ['title' => "$tag VPN from home", 'body_html' => '<p>Open the VPN client, choose Settings, then Reset, and sign in again.</p>', 'conversation_id' => $conv]);
    $made['article'] = (int)($r['article_id'] ?? 0);
    $pub = $made['article'] ? (int)$conn->query("SELECT is_published FROM knowledge_articles WHERE id = {$made['article']}")->fetchColumn() : -1;
    ok('a clean draft is saved - unpublished', !empty($r['success']) && $pub === 0, $r);
    ok('...and the chat is marked written, pointing at it', in_array($conv, $ids($http('chat_learn.php?status=written')), true)
        && (int)$conn->query("SELECT article_id FROM webchat_learn WHERE conversation_id = $conv")->fetchColumn() === $made['article']);

    echo "\n- improving an existing article (stage 2)\n";
    $conn->prepare("INSERT INTO webchat_messages (conversation_id, sender, body) VALUES (?, 'visitor', ?), (?, 'ai', ?), (?, 'analyst', ?)")
         ->execute([$conv, "$tag my zzvpnclient will not connect from home", $conv, 'I do not know.', $conv, 'Choose Settings, then Reset, and sign in again.']);
    $conn->prepare("INSERT INTO knowledge_articles (title, body, author_id, is_published, version, created_datetime, modified_datetime) VALUES (?, ?, ?, 1, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())")
         ->execute(["$tag Using the zzvpnclient from home", '<p>Open the zzvpnclient and sign in.</p>', $admin]);
    $kb = $made['kb'] = (int)$conn->lastInsertId();
    $r = $http('chat_improve.php?conversation_id=' . $conv);
    ok('the closest articles include the one about it', !empty($r['success']) && in_array($kb, array_column($r['articles'] ?? [], 'id'), true), $r);
    ok('transcript says who said what, never the visitor\'s name', str_contains(chatLearnTranscript($conn, $conv), 'Support person: Choose Settings')
        && !str_contains(chatLearnTranscript($conn, $conv), 'Jordan'));
    $r = $http('chat_improve.php', ['action' => 'propose', 'conversation_id' => $conv, 'article_id' => 99999999]);
    ok('a proposal for an article that is not there is refused (before any AI call)', empty($r['success']) && ($r['error'] ?? '') === 'Article not found.', $r);
    $save = fn(array $x) => $http('chat_improve.php', $x + ['action' => 'save', 'conversation_id' => $conv, 'article_id' => $kb, 'title' => "$tag Using the zzvpnclient from home"]);
    $r = $save(['version' => 7, 'body_html' => '<p>Open it.</p>']);
    ok('Save refuses when the article changed since the proposal', empty($r['success']) && str_contains($r['error'] ?? '', 'while you were looking'), $r);
    $r = $save(['version' => 1, 'body_html' => '<p>Jordan should reset it.</p>']);
    ok('Save refuses personal details, saying what', empty($r['success']) && !empty($r['privacy']), $r);
    $r = $save(['version' => 1, 'body_html' => '<p>Open the zzvpnclient and sign in.</p><p>If it will not connect, choose Settings, then Reset.</p><script>alert(1)</script>']);
    $row = $conn->query("SELECT body, version FROM knowledge_articles WHERE id = $kb")->fetch(PDO::FETCH_ASSOC);
    ok('a clean improvement is saved as version 2', !empty($r['success']) && (int)$r['version'] === 2 && (int)$row['version'] === 2, $r);
    ok('...with the <script> taken out', str_contains($row['body'], 'choose Settings, then Reset') && stripos($row['body'], '<script') === false, $row['body']);
    ok('...the old text kept as version 1', (string)$conn->query("SELECT body FROM knowledge_article_versions WHERE article_id = $kb AND version = 1")->fetchColumn() === '<p>Open the zzvpnclient and sign in.</p>');
    ok('...and the chat marked written, pointing at that article', (int)$conn->query("SELECT article_id FROM webchat_learn WHERE conversation_id = $conv")->fetchColumn() === $kb);

    echo "\n- hand-offs saved (stage 3)\n";
    // Five later chats on the same widget; only the first should count.
    $later = function (string $what, ?string $handoff, string $quietFor) use ($conn, &$made): int {
        $conn->prepare("INSERT INTO webchat_conversations (channel_id, token, visitor_name, handoff_datetime, created_datetime, last_activity_datetime)
                        VALUES (?, ?, ?, $handoff, UTC_TIMESTAMP(), UTC_TIMESTAMP() - INTERVAL $quietFor)")
             ->execute([$made['channel'], bin2hex(random_bytes(16)), "ZZ $what"]);
        return $made['later'][] = (int)$conn->lastInsertId();
    };
    $reply = fn(array $ids, string $method) => ['ok' => true, 'method' => $method,
        'articles' => array_map(fn($id) => ['id' => $id, 'title' => 'x', 'similarity' => 0.9], $ids)];
    $rows = fn(int $c) => (int)$conn->query("SELECT COUNT(*) FROM webchat_ai_articles WHERE conversation_id = $c")->fetchColumn();
    $a = $later('answered', 'NULL', '2 HOUR');
    webchatAiRecordArticles($conn, $a, $reply([$kb, 1, 2, 3, 4], 'vector'));
    ok('an answer from the embedding search records its three closest articles', $rows($a) === 3
        && (int)$conn->query("SELECT article_id FROM webchat_ai_articles WHERE conversation_id = $a AND article_rank = 1")->fetchColumn() === $kb);
    $x = $later('no embeddings', 'NULL', '2 HOUR');
    webchatAiRecordArticles($conn, $x, $reply([$kb], 'all'));
    ok('...nothing without embeddings (every article was given)', $rows($x) === 0);
    $setting('knowledge_chat_learn', '0');
    webchatAiRecordArticles($conn, $x, $reply([$kb], 'vector'));
    ok('...nothing while the setting is off', $rows($x) === 0);
    $setting('knowledge_chat_learn', '1');
    $b = $later('handed to a person', 'UTC_TIMESTAMP()', '2 HOUR');
    webchatAiRecordArticles($conn, $b, $reply([$kb], 'vector'));
    $c2 = $later('second closest', 'NULL', '2 HOUR');
    webchatAiRecordArticles($conn, $c2, $reply([1, $kb], 'vector'));
    $d = $later('still going', 'NULL', '1 MINUTE');
    webchatAiRecordArticles($conn, $d, $reply([$kb], 'vector'));
    $e = $later('before it was improved', 'NULL', '2 HOUR');
    $conn->prepare("INSERT INTO webchat_ai_articles (conversation_id, article_id, article_rank, created_datetime) VALUES (?, ?, 1, UTC_TIMESTAMP() - INTERVAL 1 DAY)")->execute([$e, $kb]);
    $r = $http('chat_learn.php?status=written');
    $mine = array_values(array_filter($r['chats'] ?? [], fn($x) => $x['conversation_id'] === $conv));
    ok('exactly one chat counts as saved: closest, after, no person, quiet', ($r['saved_total'] ?? null) === 1, $r['saved_total'] ?? $r);
    ok('...shown on the written-up chat too', ($mine[0]['saved'] ?? null) === 1, $mine);
    ok('...and the total is on the other views', ($http('chat_learn.php?status=open')['saved_total'] ?? null) === 1);

    $setting('knowledge_chat_learn', '0');
    $r = $http('chat_improve.php?conversation_id=' . $conv);
    ok('switched off: nothing offered', empty($r['success']), $r);
} catch (Throwable $e) {
    ok('the scenario runs: ' . $e->getMessage(), false, $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($old as $k => $v) $setting($k, $v === false ? null : (string)$v);
    foreach ($made['later'] as $lc) { $conn->exec("DELETE FROM webchat_ai_articles WHERE conversation_id = $lc"); $conn->exec("DELETE FROM webchat_conversations WHERE id = $lc"); }
    if ($made['kb']) { foreach (['knowledge_article_versions', 'knowledge_audit', 'knowledge_article_tags'] as $t) { try { $conn->exec("DELETE FROM $t WHERE article_id = {$made['kb']}"); } catch (Throwable $e) {} } $conn->exec("DELETE FROM knowledge_articles WHERE id = {$made['kb']}"); }
    if ($made['conv']) { $conn->exec("DELETE FROM webchat_messages WHERE conversation_id = {$made['conv']}"); $conn->exec("DELETE FROM webchat_learn WHERE conversation_id = {$made['conv']}"); $conn->exec("DELETE FROM webchat_conversations WHERE id = {$made['conv']}"); }
    if ($made['article']) { foreach (['knowledge_article_tags', 'knowledge_article_versions', 'knowledge_audit'] as $t) { try { $conn->exec("DELETE FROM $t WHERE article_id = {$made['article']}"); } catch (Throwable $e) {} } $conn->exec("DELETE FROM knowledge_articles WHERE id = {$made['article']}"); }
    if ($made['ticket']) { try { $conn->exec("DELETE FROM ticket_audit WHERE ticket_id = {$made['ticket']}"); } catch (Throwable $e) {} $conn->exec("DELETE FROM tickets WHERE id = {$made['ticket']}"); }
    if ($made['channel']) $conn->exec("DELETE FROM messaging_channels WHERE id = {$made['channel']}");
    @unlink("$sessDir/sess_$sid");
    ok('everything it made is gone again', (int)$conn->query("SELECT COUNT(*) FROM tickets WHERE ticket_number LIKE '$tag%'")->fetchColumn() === 0
        && (int)$conn->query("SELECT COUNT(*) FROM knowledge_articles WHERE title LIKE '$tag%'")->fetchColumn() === 0);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
