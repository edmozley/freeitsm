<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Who sent a reply from a ticket (GH #452) - includes/reply_sender.php.
 *
 * WHAT THIS PINS DOWN, through the real endpoint (api/messaging/send_message.php) on a
 * web chat channel, which sends nothing outside the install:
 *   - the stored message records the analyst who sent it (emails.sent_by_analyst_id)
 *   - the ticket's audit says "Reply sent", by that analyst
 *   - the thread (api/tickets/get_ticket_thread.php) names them as sent_by_name
 *   - the channel's setting: 'none' sends the text as typed (the control), 'name' starts it
 *     "Name: ", 'name_team' starts it "Name (Team): ", and with no team just "Name: "
 *   - what is stored is exactly what was sent
 *   - an inbound message has no sender
 *   - the analyst lifecycle knows the column (history)
 *   - the channel list reports the setting, and an unknown value reads as 'none'
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_TEST_URL=http://localhost/freeitsm-prtest \
 *   FREEITSM_SESS_DIR=C:/wamp64/tmp php tests/reply-sender.php      (from the prtest folder)
 * Everything is tagged zzrs and removed at the end, also on failure.
 *
 * @wiki Messaging-Channels-Developer-Guide
 */

$root = dirname(__DIR__);
chdir($root);
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/reply_sender.php';
require_once 'includes/analyst_lifecycle.php';
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db = (string)$conn->query('SELECT DATABASE()')->fetchColumn();
if ($db === '' || $db !== getenv('FREEITSM_TEST_DATABASE')) { echo "SKIPPED: set FREEITSM_TEST_DATABASE to the database this may write to (this one is $db).\n"; exit(0); }
$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if ($base === '' || !in_array(parse_url($base, PHP_URL_HOST), ['localhost', '127.0.0.1'], true)) { echo "SKIPPED: set FREEITSM_TEST_URL to the local install that uses $db.\n"; exit(0); }
$sessDir = rtrim((string)(getenv('FREEITSM_SESS_DIR') ?: ''), '/');
if ($sessDir === '' || !is_dir($sessDir)) { echo "SKIPPED: set FREEITSM_SESS_DIR.\n"; exit(0); }
if (!replySenderReady($conn)) { echo "SKIPPED: run Database Verification first.\n"; exit(0); }

$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = '') { global $pass, $fail; if ($ok) { $pass++; echo "  [PASS] $what\n"; } else { $fail++; echo "  [FAIL] $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; } }
function req(string $method, string $url, ?array $json, string $sid, string $tok): array {
    $ch = curl_init($url);
    $h = ['Cookie: PHPSESSID=' . $sid, 'X-CSRF-Token: ' . $tok, 'User-Agent: FreeITSM-test/1.0 (reply-sender)'];
    if ($json !== null) { $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json)); }
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $h]);
    $body = (string)curl_exec($ch);
    $j = json_decode($body, true);
    return is_array($j) ? $j : ['raw' => substr($body, 0, 300)];
}

$tag = 'zzrs' . bin2hex(random_bytes(3));
$made = ['analyst' => 0, 'team' => 0, 'channel' => 0, 'tickets' => [], 'sessions' => []];
echo "\nWho sent a reply (GH #452)\n" . str_repeat('=', 70) . "\n";
try {
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin) VALUES (?, 'x', 'Zed Tester', ?, 1, 1)")
         ->execute([$tag, $tag . '@example.invalid']);
    $analyst = $made['analyst'] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO teams (name, is_active) VALUES (?, 1)")->execute(['ZZRS Desk ' . $tag]);
    $team = $made['team'] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO messaging_channels (name, channel_type, provider, is_active, reply_signature) VALUES (?, 'webchat', 'freeitsm', 1, 'none')")
         ->execute(['ZZRS chat ' . $tag]);
    $channel = $made['channel'] = (int)$conn->lastInsertId();
    $status = (int)$conn->query("SELECT id FROM ticket_statuses WHERE is_active = 1 ORDER BY is_default DESC, display_order, id LIMIT 1")->fetchColumn();
    $mkTicket = function (?int $teamId) use ($conn, $tag, $channel, $status, &$made): int {
        $conn->prepare("INSERT INTO tickets (ticket_number, subject, status_id, assigned_team_id, created_datetime, updated_datetime) VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())")
             ->execute([strtoupper($tag) . '-' . count($made['tickets']), 'ZZRS chat', $status, $teamId]);
        $id = $made['tickets'][] = (int)$conn->lastInsertId();
        $conn->prepare("INSERT INTO emails (subject, from_address, from_name, received_datetime, body_content, body_type, ticket_id, is_initial, direction, channel, channel_id)
                        VALUES (NULL, ?, 'ZZRS visitor', UTC_TIMESTAMP() - INTERVAL 1 MINUTE, 'hello', 'text', ?, 1, 'Inbound', 'webchat', ?)")
             ->execute(['visitor-' . $tag, $id, $channel]);
        return $id;
    };
    $sid = 'zzrs' . bin2hex(random_bytes(10)); $tok = bin2hex(random_bytes(16));
    file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $analyst . ';is_admin|i:1;' . CSRF_SESSION_KEY . '|s:' . strlen($tok) . ':"' . $tok . '";');
    $made['sessions'][] = "$sessDir/sess_$sid";
    $lastOut = fn(int $t) => $conn->query("SELECT id, body_content, sent_by_analyst_id FROM emails WHERE ticket_id = $t AND direction = 'Outbound' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $setMode = fn(string $m) => $conn->prepare("UPDATE messaging_channels SET reply_signature = ? WHERE id = ?")->execute([$m, $channel]);

    $withTeam = $mkTicket($team);
    $noTeam   = $mkTicket(null);

    $setMode('none');
    $r = req('POST', "$base/api/messaging/send_message.php", ['ticket_id' => $withTeam, 'body' => 'On it.'], $sid, $tok);
    check('the reply is sent', ($r['success'] ?? false) === true, json_encode($r));
    $o = $lastOut($withTeam);
    check('control - "none": the text goes as typed', ($o['body_content'] ?? '') === 'On it.', $o['body_content'] ?? '');
    check('the message records who sent it', (int)($o['sent_by_analyst_id'] ?? 0) === $analyst);
    $a = $conn->prepare("SELECT COUNT(*) FROM ticket_audit WHERE ticket_id = ? AND analyst_id = ? AND field_name = 'Reply sent'");
    $a->execute([$withTeam, $analyst]);
    check('the audit says "Reply sent", by that analyst', (int)$a->fetchColumn() === 1);
    $in = $conn->query("SELECT sent_by_analyst_id FROM emails WHERE ticket_id = $withTeam AND direction = 'Inbound'")->fetchColumn();
    check('an inbound message has no sender', $in === null);

    $setMode('name');
    req('POST', "$base/api/messaging/send_message.php", ['ticket_id' => $withTeam, 'body' => 'Fixed.'], $sid, $tok);
    check('"name": the reply starts with the analyst\'s name', ($lastOut($withTeam)['body_content'] ?? '') === 'Zed Tester: Fixed.', $lastOut($withTeam)['body_content'] ?? '');

    $setMode('name_team');
    req('POST', "$base/api/messaging/send_message.php", ['ticket_id' => $withTeam, 'body' => 'Done.'], $sid, $tok);
    check('"name_team": name and the ticket\'s team', ($lastOut($withTeam)['body_content'] ?? '') === 'Zed Tester (ZZRS Desk ' . $tag . '): Done.', $lastOut($withTeam)['body_content'] ?? '');
    req('POST', "$base/api/messaging/send_message.php", ['ticket_id' => $noTeam, 'body' => 'Done.'], $sid, $tok);
    check('"name_team" on a ticket with no team: just the name', ($lastOut($noTeam)['body_content'] ?? '') === 'Zed Tester: Done.', $lastOut($noTeam)['body_content'] ?? '');

    $th = req('GET', "$base/api/tickets/get_ticket_thread.php?ticket_id=$withTeam", null, $sid, $tok);
    $names = array_values(array_filter(array_map(fn($e) => $e['direction'] === 'Outbound' ? ($e['sent_by_name'] ?? null) : 'in', $th['emails'] ?? [])));
    check('the thread names the sender on every outbound message', $names && count(array_filter($names, fn($n) => $n === 'Zed Tester')) === 3, json_encode($names ?: ($th['error'] ?? $th)));

    $refs = array_filter(analystReferenceRegistry(), fn($r) => $r[0] === 'emails' && $r[1] === 'sent_by_analyst_id');
    check('the analyst lifecycle keeps the column as history', $refs && array_values($refs)[0][2] === 'history');

    // The channel save keeps the setting (the real endpoint, so the UI's path).
    $g = req('GET', "$base/api/messaging/get_channels.php", null, $sid, $tok);
    $mine = array_values(array_filter($g['channels'] ?? [], fn($c) => (int)$c['id'] === $channel))[0] ?? null;
    check('the channel list reports the setting', ($mine['reply_signature'] ?? null) === 'name_team', json_encode($mine ?: ($g['error'] ?? '')));
    $prefix = replySignaturePrefix($conn, ['reply_signature' => 'bogus'], $analyst, $withTeam);
    check('an unknown setting reads as "none"', $prefix === '');
} finally {
    foreach ($made['tickets'] as $t) {
        $conn->prepare("DELETE FROM ticket_audit WHERE ticket_id = ?")->execute([$t]);
        $conn->prepare("DELETE FROM emails WHERE ticket_id = ?")->execute([$t]);
        $conn->prepare("DELETE FROM tickets WHERE id = ?")->execute([$t]);
    }
    if ($made['channel']) $conn->prepare("DELETE FROM messaging_channels WHERE id = ?")->execute([$made['channel']]);
    if ($made['team']) $conn->prepare("DELETE FROM teams WHERE id = ?")->execute([$made['team']]);
    if ($made['analyst']) { try { $conn->prepare("DELETE FROM analysts WHERE id = ?")->execute([$made['analyst']]); } catch (Throwable $e) { echo "  (analyst left: " . $e->getMessage() . ")\n"; } }
    foreach ($made['sessions'] as $f) @unlink($f);
}
echo str_repeat('-', 70) . "\n  $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
