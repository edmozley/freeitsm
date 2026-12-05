<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Knowledge from web chats a person answered (Ed's idea, 5 Dec 2026; stage 1).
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
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/knowledge/chat_learn.php';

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
$made = ['channel' => 0, 'ticket' => 0, 'conv' => 0, 'article' => 0];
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
} catch (Throwable $e) {
    ok('the scenario runs: ' . $e->getMessage(), false, $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($old as $k => $v) $setting($k, $v === false ? null : (string)$v);
    if ($made['conv']) { $conn->exec("DELETE FROM webchat_learn WHERE conversation_id = {$made['conv']}"); $conn->exec("DELETE FROM webchat_conversations WHERE id = {$made['conv']}"); }
    if ($made['article']) { foreach (['knowledge_article_tags', 'knowledge_article_versions', 'knowledge_audit'] as $t) { try { $conn->exec("DELETE FROM $t WHERE article_id = {$made['article']}"); } catch (Throwable $e) {} } $conn->exec("DELETE FROM knowledge_articles WHERE id = {$made['article']}"); }
    if ($made['ticket']) { try { $conn->exec("DELETE FROM ticket_audit WHERE ticket_id = {$made['ticket']}"); } catch (Throwable $e) {} $conn->exec("DELETE FROM tickets WHERE id = {$made['ticket']}"); }
    if ($made['channel']) $conn->exec("DELETE FROM messaging_channels WHERE id = {$made['channel']}");
    @unlink("$sessDir/sess_$sid");
    ok('everything it made is gone again', (int)$conn->query("SELECT COUNT(*) FROM tickets WHERE ticket_number LIKE '$tag%'")->fetchColumn() === 0
        && (int)$conn->query("SELECT COUNT(*) FROM knowledge_articles WHERE title LIKE '$tag%'")->fetchColumn() === 0);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
