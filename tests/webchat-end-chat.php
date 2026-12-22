<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Web chat: the visitor ends the chat (GH #605).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<install> php tests/webchat-end-chat.php
 *
 * Through the widget's real public endpoints (config, start, send, poll, escalate, end),
 * with the Knowledge AI pointed at the stand-in model server (tests/ai-compatible/mock.php,
 * model webchat-end) - nothing paid, nothing leaves the machine; the AI settings are put
 * back. A ZZ605 widget, its chats and tickets are removed at the end.
 *   - off (the default): no End chat in the config, end.php refused, and the AI is never
 *     told it may offer to end (a "thanks" gets no offer);
 *   - on: the AI's offer - a token - is stripped, never shown, and the poll says so;
 *   - ending: no more messages (send and escalate 409), poll closed + ended, a note on the
 *     ticket, the chosen status set; ending twice changes nothing;
 *   - a new chat is a new conversation and a new ticket;
 *   - once a person has been asked for, ending leaves the ticket's status alone.
 *
 * @wiki Web-Chat-Developer-Guide
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/tenancy.php';
require_once __DIR__ . '/../includes/ai_settings.php';
require_once __DIR__ . '/../includes/webchat/webchat.php';
require_once __DIR__ . '/../includes/webchat/end_chat.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- {$detail}" : '') . "\n"; }
}

echo "\nWeb chat: ending the chat (GH #605)\n" . str_repeat('=', 72) . "\n";
ok('the end token is stripped, and a bare token becomes a closing line', webchatStripEndOffer("Done!\n" . WEBCHAT_END_OFFER_TOKEN) === ['Done!', true]
    && webchatStripEndOffer(WEBCHAT_END_OFFER_TOKEN)[0] !== '' && webchatStripEndOffer('No token') === ['No token', false]);

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
$url = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected || $url === '') {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at, and FREEITSM_TEST_URL to that install.\n");
}
if (!webchatEndReady($conn)) { echo "  SKIP  run Database Verification first\n"; exit(0); }
if (!moduleIsEnabled($conn, 'knowledge')) { echo "  SKIP  the Knowledge module is switched off on this install (the AI answers from it)\n"; exit(0); }
$tag = 'ZZ605-' . bin2hex(random_bytes(3));
$closedStatus = (int)$conn->query("SELECT id FROM ticket_statuses WHERE is_closed = 1 AND is_active = 1 ORDER BY display_order LIMIT 1")->fetchColumn();
if (!$closedStatus) { echo "  SKIP  no closed ticket status\n"; exit(0); }

$api = function (string $file, array $body) use ($url): array {
    $ch = curl_init("$url/api/webchat/$file");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_TIMEOUT => 60]);
    $raw = (string)curl_exec($ch);
    return (json_decode($raw, true) ?: []) + ['_code' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE)];
};
$get = function (string $path) use ($url): array {
    $ch = curl_init("$url/api/webchat/$path");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60]);
    return json_decode((string)curl_exec($ch), true) ?: [];
};
$conv = function (string $token) use ($conn): array {
    $s = $conn->prepare("SELECT * FROM webchat_conversations WHERE token = ?"); $s->execute([$token]);
    return $s->fetch(PDO::FETCH_ASSOC) ?: [];
};
$msgs = fn(int $convId) => $conn->query("SELECT sender, body FROM webchat_messages WHERE conversation_id = $convId ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);

$ns = 'knowledge_ai';
$nsOrig = [];
$st = $conn->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ?');
foreach (aiSettingsKeys($ns) as $k) { $st->execute([$k]); $v = $st->fetchColumn(); $nsOrig[$k] = $v === false ? null : $v; }
$port = 19900 + random_int(0, 99);
$mock = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", 'tests/ai-compatible/mock.php'],
    [1 => ['file', sys_get_temp_dir() . "/wc605-$port.out", 'w'], 2 => ['file', sys_get_temp_dir() . "/wc605-$port.err", 'w']], $pipes, dirname(__DIR__));
usleep(700000);

$channelId = 0; $widgetId = 0; $tokens = []; $paused = [];
try {
    $paused = $conn->query("SELECT id FROM workflows WHERE is_active = 1 AND trigger_event = 'ticket.created'")->fetchAll(PDO::FETCH_COLUMN);
    if ($paused) $conn->exec("UPDATE workflows SET is_active = 0 WHERE id IN (" . implode(',', array_map('intval', $paused)) . ")");
    aiSettingsSave($conn, $ns, ['provider' => 'openai_compatible', 'model' => 'webchat-end', 'api_key' => '', 'clear_api_key' => true, 'compatible_base_url' => "http://127.0.0.1:$port/v1"]);

    $conn->prepare("INSERT INTO messaging_channels (name, channel_type, provider, tenant_id, is_active) VALUES (?, 'webchat', 'freeitsm', ?, 1)")->execute(["$tag Help", getDefaultTenantId($conn)]);
    $channelId = (int)$conn->lastInsertId();
    $key = webchatGenerateKey();
    $conn->prepare("INSERT INTO webchat_widgets (channel_id, widget_key, require_email, ai_enabled, ai_mode, ai_offer_agent, ai_offer_email)
                    VALUES (?, ?, 0, 1, 'assist', 1, 1)")->execute([$channelId, $key]);
    $widgetId = (int)$conn->lastInsertId();

    echo "\nOff - the default\n";
    $cfg = $get('config.php?key=' . urlencode($key));
    ok('the widget\'s config says no End chat', array_key_exists('allow_end_chat', $cfg['config'] ?? []) && $cfg['config']['allow_end_chat'] === false, json_encode($cfg));
    $s = $api('start.php', ['key' => $key]);
    $t0 = $tokens[] = (string)($s['token'] ?? '');
    $r = $api('end.php', ['key' => $key, 'token' => $t0]);
    ok('end.php is refused', empty($r['success']) && $r['_code'] === 400, json_encode($r));
    $r = $api('send.php', ['key' => $key, 'token' => $t0, 'message' => 'thanks, that fixed it']);
    $c0 = $conv($t0);
    ok('the AI is not told it may offer to end - "thanks" gets no offer', !empty($r['success']) && empty($r['end_offered']) && empty($c0['end_offered_datetime']), json_encode($r));

    echo "\nOn\n";
    $conn->prepare('UPDATE webchat_widgets SET allow_end_chat = 1, end_chat_status_id = ? WHERE id = ?')->execute([$closedStatus, $widgetId]);
    $cfg = $get('config.php?key=' . urlencode($key));
    ok('the config says End chat', ($cfg['config']['allow_end_chat'] ?? null) === true);
    $s = $api('start.php', ['key' => $key]);
    $t1 = $tokens[] = (string)($s['token'] ?? '');
    $r = $api('send.php', ['key' => $key, 'token' => $t1, 'message' => 'my wifi is down']);
    ok('a question gets an answer and no offer', !empty($r['success']) && empty($r['end_offered']), json_encode($r));
    $r = $api('send.php', ['key' => $key, 'token' => $t1, 'message' => 'thanks, that fixed it']);
    $c1 = $conv($t1);
    $bodies = implode("\n", array_column($msgs((int)$c1['id']), 'body'));
    ok('"thanks": the AI offers to end the chat', !empty($r['end_offered']) && !empty($c1['end_offered_datetime']), json_encode($r));
    ok('...and its token is never stored or shown', strpos($bodies, '[[END_OFFER]]') === false && strpos($bodies, 'Glad that sorted it!') !== false, $bodies);
    $tk1 = (int)$c1['ticket_id'];
    $tkBody = (string)$conn->query("SELECT GROUP_CONCAT(body_content SEPARATOR '\n') FROM emails WHERE ticket_id = $tk1")->fetchColumn();
    ok('...nor on the ticket the analyst reads', $tk1 > 0 && strpos($tkBody, '[[END_OFFER]]') === false, $tkBody);
    $p = $get('poll.php?key=' . urlencode($key) . '&token=' . urlencode($t1) . '&after=0');
    ok('the poll says the end was offered, the chat still open', !empty($p['end_offered']) && empty($p['closed']), json_encode(array_diff_key($p, ['messages' => 1])));

    echo "\nEnding it\n";
    $statusBefore = (int)$conn->query("SELECT status_id FROM tickets WHERE id = $tk1")->fetchColumn();
    $r = $api('end.php', ['key' => $key, 'token' => $t1]);
    $c1 = $conv($t1);
    ok('end.php: success, the conversation is ended', !empty($r['success']) && !empty($c1['ended_datetime']), json_encode($r));
    $m = $msgs((int)$c1['id']);
    ok('the visitor sees "You ended the chat."', end($m)['body'] === 'You ended the chat.' && end($m)['sender'] === 'system');
    ok('the ticket takes the widget\'s chosen status', (int)$conn->query("SELECT status_id FROM tickets WHERE id = $tk1")->fetchColumn() === $closedStatus && $statusBefore !== $closedStatus);
    ok('the ticket\'s history says the visitor ended the chat', (int)$conn->query("SELECT COUNT(*) FROM ticket_audit WHERE ticket_id = $tk1 AND field_name = 'Web chat' AND new_value = 'The visitor ended the chat'")->fetchColumn() === 1);
    $r = $api('end.php', ['key' => $key, 'token' => $t1]);
    ok('ending it again: success, nothing more written', !empty($r['success']) && count($msgs((int)$c1['id'])) === count($m)
        && (int)$conn->query("SELECT COUNT(*) FROM ticket_audit WHERE ticket_id = $tk1 AND field_name = 'Web chat'")->fetchColumn() === 1);
    $r = $api('send.php', ['key' => $key, 'token' => $t1, 'message' => 'one more thing']);
    ok('an ended chat takes no more messages (409)', empty($r['success']) && $r['_code'] === 409, json_encode($r));
    $r = $api('escalate.php', ['key' => $key, 'token' => $t1, 'mode' => 'agent']);
    ok('...and cannot be escalated (409)', empty($r['success']) && $r['_code'] === 409, json_encode($r));
    $p = $get('poll.php?key=' . urlencode($key) . '&token=' . urlencode($t1) . '&after=0');
    ok('the poll says closed and ended, with no offer', !empty($p['closed']) && !empty($p['ended']) && empty($p['end_offered']), json_encode(array_diff_key($p, ['messages' => 1])));

    echo "\nA new chat\n";
    $s = $api('start.php', ['key' => $key]);
    $t2 = $tokens[] = (string)($s['token'] ?? '');
    $r = $api('send.php', ['key' => $key, 'token' => $t2, 'message' => 'a new problem']);
    $c2 = $conv($t2);
    ok('a new chat is a new conversation and a new ticket', $t2 !== '' && $t2 !== $t1 && (int)$c2['ticket_id'] > 0 && (int)$c2['ticket_id'] !== $tk1, json_encode($c2));

    echo "\nA person involved\n";
    $r = $api('escalate.php', ['key' => $key, 'token' => $t2, 'mode' => 'agent']);
    $tk2 = (int)$conv($t2)['ticket_id'];
    $before2 = (int)$conn->query("SELECT status_id FROM tickets WHERE id = $tk2")->fetchColumn();
    $r = $api('end.php', ['key' => $key, 'token' => $t2]);
    ok('once a person has been asked for, ending leaves the ticket\'s status alone', !empty($r['success']) && !empty($conv($t2)['ended_datetime'])
        && (int)$conn->query("SELECT status_id FROM tickets WHERE id = $tk2")->fetchColumn() === $before2 && $before2 !== $closedStatus);
    ok('...but still notes it on the ticket', (int)$conn->query("SELECT COUNT(*) FROM ticket_audit WHERE ticket_id = $tk2 AND field_name = 'Web chat'")->fetchColumn() === 1);
} catch (Throwable $e) {
    ok('no unexpected error', false, get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($nsOrig as $k => $v) {
        if ($v === null) $conn->prepare('DELETE FROM system_settings WHERE setting_key = ?')->execute([$k]);
        else $conn->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$k, $v]);
    }
    proc_terminate($mock);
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
        try { $conn->exec("DELETE FROM webchat_ai_articles WHERE conversation_id = " . (int)$c['id']); } catch (Throwable $e) {}
        $conn->exec("DELETE FROM webchat_messages WHERE conversation_id = " . (int)$c['id']);
        $conn->exec("DELETE FROM webchat_conversations WHERE id = " . (int)$c['id']);
    }
    if ($widgetId) $conn->exec("DELETE FROM webchat_widgets WHERE id = $widgetId");
    if ($channelId) $conn->exec("DELETE FROM messaging_channels WHERE id = $channelId");
    if ($paused) $conn->exec("UPDATE workflows SET is_active = 1 WHERE id IN (" . implode(',', array_map('intval', $paused)) . ")");
    try { $conn->exec("DELETE FROM ai_activity_log WHERE feature = 'knowledge_ai' AND provider = 'openai_compatible' AND model = 'webchat-end'"); } catch (Throwable $e) {}
    ok('everything it made is gone again', (int)$conn->query("SELECT COUNT(*) FROM messaging_channels WHERE name LIKE 'ZZ605%'")->fetchColumn() === 0);
}

echo "\n" . str_repeat('-', 72) . "\n  {$pass} passed, {$fail} failed\n\n";
exit($fail ? 1 : 0);
