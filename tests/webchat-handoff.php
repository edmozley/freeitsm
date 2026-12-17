<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Web chat: the hand-off to a person, the analyst's name, and web chat tickets
 * reaching workflows (GH #525).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<install> php tests/webchat-handoff.php
 *
 * Through the widget's real public endpoints (start, send, poll, escalate), over a
 * ZZ525 widget and a ZZ525 workflow, all removed at the end. No AI provider is
 * needed: the AI's earlier answers are written straight into the transcript, and the
 * limit is enforced before any AI call.
 *   - after the widget's "AI answers before offering a person", the next message gets
 *     the offer instead of an answer; the message after that hands over - a ticket
 *     (deflect mode), the AI stopped, an honest "I'm asking someone" note;
 *   - that ticket fires "a ticket is created" with origin Web chat: a workflow with
 *     the condition Origin = Web chat runs (it never could);
 *   - the poll says handed_off; the first analyst reply adds "<first name> has joined
 *     the chat" and is shown under that name, not the widget's;
 *   - in assist mode, Talk to a person now stops the AI and says so, once;
 *   - the Knowledge AI rules are saved and added to the prompt.
 *
 * Other active "ticket is created" workflows are paused for the run and put back.
 *
 * @wiki Web-Chat-Developer-Guide
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/tenancy.php';
require_once __DIR__ . '/../includes/webchat/webchat.php';
require_once __DIR__ . '/../includes/webchat/handoff.php';
require_once __DIR__ . '/../includes/knowledge/ai_rules.php';
require_once __DIR__ . '/../includes/messaging/ingest.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- {$detail}" : '') . "\n"; }
}

echo "\nWeb chat: hand-off, names, workflows (GH #525)\n" . str_repeat('=', 72) . "\n";
ok('the name an analyst reply shows: first, full, or the widget\'s', webchatAgentDisplayName('Sam Jones', 'Help', 'first') === 'Sam'
    && webchatAgentDisplayName('Sam Jones', 'Help', 'full') === 'Sam Jones' && webchatAgentDisplayName('Sam Jones', 'Help', 'widget') === 'Help'
    && webchatAgentDisplayName('', 'Help', 'first') === 'Help');

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
$url = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected || $url === '') {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at, and FREEITSM_TEST_URL to that install - this test writes a widget, chats, tickets and a workflow (and removes them).\n");
}
if (!webchatHandoffReady($conn) || !tenancyColumnExists($conn, 'webchat_widgets', 'ai_max_replies')) { echo "  SKIP  run Database Verification first\n"; exit(0); }
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$adminName = (string)$conn->query("SELECT full_name FROM analysts WHERE id = $admin")->fetchColumn();
$originId = getChannelOriginId($conn, 'webchat');
$tag = 'ZZ525-' . bin2hex(random_bytes(3));

$api = function (string $file, array $body) use ($url): array {
    $ch = curl_init("$url/api/webchat/$file");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_TIMEOUT => 60]);
    return json_decode((string)curl_exec($ch), true) ?: [];
};
$poll = function (string $key, string $token, int $after = 0) use ($url): array {
    $ch = curl_init("$url/api/webchat/poll.php?key=" . urlencode($key) . '&token=' . urlencode($token) . '&after=' . $after);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60]);
    return json_decode((string)curl_exec($ch), true) ?: [];
};
$conv = function (string $token) use ($conn): array {
    $s = $conn->prepare("SELECT * FROM webchat_conversations WHERE token = ?"); $s->execute([$token]);
    return $s->fetch(PDO::FETCH_ASSOC) ?: [];
};
$last = fn(int $convId) => $conn->query("SELECT sender, body FROM webchat_messages WHERE conversation_id = $convId ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];

$channelId = 0; $widgetId = 0; $wf = 0; $paused = []; $tokens = [];
$oldRules = knowledgeAiRules($conn);
try {
    $paused = $conn->query("SELECT id FROM workflows WHERE is_active = 1 AND trigger_event = 'ticket.created'")->fetchAll(PDO::FETCH_COLUMN);
    if ($paused) $conn->exec("UPDATE workflows SET is_active = 0 WHERE id IN (" . implode(',', array_map('intval', $paused)) . ")");
    $conn->prepare("INSERT INTO workflows (name, trigger_event, conditions, actions, is_active) VALUES (?, 'ticket.created', ?, ?, 1)")->execute([
        "$tag origin", json_encode([['field' => 'ticket.origin_id', 'op' => 'equals', 'value' => (string)$originId]]),
        json_encode([['type' => 'add_ticket_note', 'args' => ['ticket_id' => '{{ticket.id}}', 'note' => "$tag origin", 'write_to' => 'note']]]),
    ]);
    $wf = (int)$conn->lastInsertId();

    $conn->prepare("INSERT INTO messaging_channels (name, channel_type, provider, tenant_id, is_active) VALUES (?, 'webchat', 'freeitsm', ?, 1)")->execute(["$tag Help", getDefaultTenantId($conn)]);
    $channelId = (int)$conn->lastInsertId();
    $key = webchatGenerateKey();
    $conn->prepare("INSERT INTO webchat_widgets (channel_id, widget_key, require_email, ai_enabled, ai_mode, ai_offer_agent, ai_offer_email, ai_max_replies, agent_name_mode)
                    VALUES (?, ?, 0, 1, 'deflect', 1, 1, 2, 'first')")->execute([$channelId, $key]);
    $widgetId = (int)$conn->lastInsertId();

    // ── Deflect: the limit, the offer, the hand-off ──
    $s = $api('start.php', ['key' => $key, 'name' => 'ZZ Visitor', 'email' => 'zz.visitor@example.com']);
    $t1 = $tokens[] = (string)($s['token'] ?? '');
    $c = $conv($t1);
    ok('a chat starts', $t1 !== '' && !empty($c['id']), json_encode($s));
    webchatAddMessage($conn, (int)$c['id'], 'visitor', 'Bitwarden will not install');
    webchatAddMessage($conn, (int)$c['id'], 'ai', 'Try these steps...');
    webchatAddMessage($conn, (int)$c['id'], 'visitor', 'Still failing');
    webchatAddMessage($conn, (int)$c['id'], 'ai', 'Then try this...');
    $r = $api('send.php', ['key' => $key, 'token' => $t1, 'message' => 'It is still broken']);
    $c = $conv($t1); $m = $last((int)$c['id']);
    ok('after its 2 answers the AI offers a person instead of a third answer', !empty($r['success']) && !empty($c['handoff_offered_datetime'])
        && $m['sender'] === 'ai' && str_contains($m['body'], 'talk to a person') && empty($c['ticket_id']), json_encode([$r, $m]));
    $r = $api('send.php', ['key' => $key, 'token' => $t1, 'message' => 'yes please']);
    $c = $conv($t1); $m = $last((int)$c['id']);
    ok('replying after the offer hands over: a ticket, the AI stopped', !empty($c['ticket_id']) && !empty($c['handoff_datetime']), json_encode($c));
    ok('...and the visitor is told someone is being asked - not that they are through', $m['sender'] === 'system' && str_contains($m['body'], "I'm asking someone"), json_encode($m));
    $tk = (int)$c['ticket_id'];
    ok('the ticket\'s origin is Web chat', (int)$conn->query("SELECT origin_id FROM tickets WHERE id = $tk")->fetchColumn() === (int)$originId);
    ok('a workflow on "ticket is created" with Origin = Web chat ran', (int)$conn->query("SELECT COUNT(*) FROM ticket_notes WHERE ticket_id = $tk AND note_text = " . $conn->quote("$tag origin"))->fetchColumn() === 1);
    $p = $poll($key, $t1);
    ok('the poll says handed off (the widget takes its offer away)', !empty($p['handed_off']), json_encode(array_keys($p)));

    // ── The analyst joins ──
    $conn->prepare("INSERT INTO emails (exchange_message_id, from_address, from_name, received_datetime, body_content, body_type, is_read, ticket_id, is_initial, direction, channel, channel_id, sent_by_analyst_id)
                    VALUES (?, '', ?, UTC_TIMESTAMP(), 'Hi, I can help with Bitwarden', 'text', 1, ?, 0, 'Outbound', 'webchat', ?, ?)")
         ->execute(['wc_zz_' . bin2hex(random_bytes(6)), "$tag Help", $tk, $channelId, $admin]);
    $p = $poll($key, $t1, (int)($p['last_id'] ?? 0));
    $first = preg_split('/\s+/', trim($adminName))[0];
    $joined = array_values(array_filter($p['messages'] ?? [], fn($x) => $x['kind'] === 'system'))[0] ?? null;
    $reply = array_values(array_filter($p['messages'] ?? [], fn($x) => $x['kind'] === 'agent'))[0] ?? null;
    ok('the first analyst reply: "<first name> has joined the chat"', $joined && $joined['body'] === "$first has joined the chat.", json_encode($p['messages'] ?? []));
    ok('...and the reply shows under the analyst\'s name, not the widget\'s', $reply && $reply['name'] === $first, json_encode($reply));
    ok('...and the conversation records that a person joined', !empty($conv($t1)['agent_joined_datetime']));
    // GH #580: the visitor writes again while the analyst has the chat - send.php must say
    // no AI answer is coming, so the widget drops (and never shows) its typing dots.
    $r = $api('send.php', ['key' => $key, 'token' => $t1, 'message' => 'Thanks, it still says error 5']);
    ok('GH #580: a message after the analyst joined - send says ai: false and handed_off: true', !empty($r['success'])
        && array_key_exists('ai', $r) && $r['ai'] === false && !empty($r['handed_off']), json_encode($r));
    $wjs = (string) file_get_contents(__DIR__ . '/../api/webchat/widget.js');
    ok('GH #580: the widget shows no typing dots once handed off', str_contains($wjs, '!handedOff) { showTyping(); }')
        && str_contains($wjs, 'if (d.ai === false) { hideTyping(); }'));

    // ── Assist: Talk to a person ──
    $conn->prepare("UPDATE webchat_widgets SET ai_mode = 'assist', ai_max_replies = 0 WHERE id = ?")->execute([$widgetId]);
    $s = $api('start.php', ['key' => $key, 'name' => 'ZZ Visitor Two', 'email' => 'zz.visitor2@example.com']);
    $t2 = $tokens[] = (string)($s['token'] ?? '');
    $api('send.php', ['key' => $key, 'token' => $t2, 'message' => 'My printer is offline']);
    $c2 = $conv($t2);
    ok('assist mode raises the ticket at once, as before', !empty($c2['ticket_id']) && empty($c2['handoff_datetime']));
    $e1 = $api('escalate.php', ['key' => $key, 'token' => $t2, 'mode' => 'agent']);
    $e2 = $api('escalate.php', ['key' => $key, 'token' => $t2, 'mode' => 'agent']);
    $c2 = $conv($t2);
    $notes = (int)$conn->query("SELECT COUNT(*) FROM webchat_messages WHERE conversation_id = " . (int)$c2['id'] . " AND sender = 'system'")->fetchColumn();
    ok('Talk to a person in assist mode now stops the AI and says so - once', !empty($e1['success']) && !empty($e2['success']) && !empty($c2['handoff_datetime']) && $notes === 1, json_encode([$e1, $notes]));
    ok('...and the AI may no longer answer there', !webchatAiMayAnswer($c2));

    // ── The rules ──
    knowledgeAiRulesSave($conn, "  Never suggest installing or uninstalling software.  ");
    ok('the rules are saved trimmed and added to the prompt, last', knowledgeAiRules($conn) === 'Never suggest installing or uninstalling software.'
        && str_contains(knowledgeAiRulesPrompt($conn), 'Never suggest installing or uninstalling software.'));
    knowledgeAiRulesSave($conn, '');
    ok('...and no rules add nothing', knowledgeAiRulesPrompt($conn) === '');
} catch (Throwable $e) {
    ok('the scenario runs: ' . $e->getMessage(), false, $e->getFile() . ':' . $e->getLine());
} finally {
    knowledgeAiRulesSave($conn, $oldRules);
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
        $conn->exec("DELETE FROM webchat_messages WHERE conversation_id = " . (int)$c['id']);
        $conn->exec("DELETE FROM webchat_conversations WHERE id = " . (int)$c['id']);
    }
    if ($widgetId) $conn->exec("DELETE FROM webchat_widgets WHERE id = $widgetId");
    if ($channelId) $conn->exec("DELETE FROM messaging_channels WHERE id = $channelId");
    if ($wf) { $conn->exec("DELETE FROM workflow_executions WHERE workflow_id = $wf"); $conn->exec("DELETE FROM workflows WHERE id = $wf"); }
    if ($paused) $conn->exec("UPDATE workflows SET is_active = 1 WHERE id IN (" . implode(',', array_map('intval', $paused)) . ")");
    $conn->exec("DELETE FROM users WHERE email IN ('zz.visitor@example.com', 'zz.visitor2@example.com')");
    ok('everything it made is gone again', (int)$conn->query("SELECT COUNT(*) FROM messaging_channels WHERE name LIKE 'ZZ525%'")->fetchColumn() === 0
        && (int)$conn->query("SELECT COUNT(*) FROM workflows WHERE name LIKE 'ZZ525%'")->fetchColumn() === 0);
}

echo "\n" . str_repeat('-', 72) . "\n  {$pass} passed, {$fail} failed\n\n";
exit($fail ? 1 : 0);
