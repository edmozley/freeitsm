<?php
/* 🔴 NEVER OVER THE WEB - it writes to the database. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Translate a ticket message (Enterprise readiness roadmap item 3; includes/ticket_ai.php,
 * api/tickets/ai_translate.php), through the real endpoint against the stand-in model server
 * (tests/ai-compatible/mock.php, model 'translate') - nothing paid, nothing leaves the machine.
 *
 * Proves: off until switched on; the message is read as plain text with its line breaks; the
 * translation comes back with the source language named; it is stored, so the second reader
 * gets it at once and nothing more is sent; a message already in the reader's language is
 * stored as such and never sent again; a message must belong to the ticket asked about;
 * confidential tickets are refused; each AI call is in the AI activity log against the ticket.
 *
 *   FREEITSM_TEST_DATABASE=<test db> FREEITSM_TEST_URL=http://localhost/<install> FREEITSM_SESS_DIR=C:/wamp64/tmp php tests/ticket-message-translate.php
 *
 * Its ZZTR messages (and their translations, by cascade) are deleted; the settings and the
 * ticket's sensitivity are put back as they were.
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/ai_settings.php';
require_once 'includes/ticket_ai.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    echo ($cond ? '  ok   ' : '  FAIL ') . $what . ($cond || $detail === '' ? '' : '  <- ' . substr(is_string($detail) ? $detail : json_encode($detail), 0, 400)) . "\n";
    $cond ? $pass++ : $fail++;
}

$conn = connectToDatabase();
$expected = getenv('FREEITSM_TEST_DATABASE');
$url = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected || $url === '') { echo "Set FREEITSM_TEST_DATABASE and FREEITSM_TEST_URL.\n"; exit(1); }

$admin = (int)$conn->query('SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1')->fetchColumn();
$ticket = (int)$conn->query("SELECT id FROM tickets WHERE COALESCE(sensitivity, 'normal') <> 'confidential' ORDER BY id DESC LIMIT 1")->fetchColumn();
$other = (int)$conn->query("SELECT id FROM tickets WHERE id <> $ticket ORDER BY id DESC LIMIT 1")->fetchColumn();
$sensitivity = $conn->query("SELECT sensitivity FROM tickets WHERE id = $ticket")->fetchColumn();

$st = $conn->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ?');
$keep = array_merge(['ticket_ai_translate_enabled', 'ticket_ai_confidential'], array_values(aiSettingsKeys(TICKET_AI_NS)));
$orig = [];
foreach ($keep as $k) { $st->execute([$k]); $v = $st->fetchColumn(); $orig[$k] = $v === false ? null : $v; }
$set = function (string $k, ?string $v) use ($conn) {
    if ($v === null) $conn->prepare('DELETE FROM system_settings WHERE setting_key = ?')->execute([$k]);
    else $conn->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$k, $v]);
};

$sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';
$sid = 'zztr' . bin2hex(random_bytes(6)); $csrf = bin2hex(random_bytes(32));
file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $admin . ';analyst_name|s:7:"ZZ Test";is_admin|i:1;csrf_token|s:64:"' . $csrf . '";language|s:2:"en";');
$post = function (array $body) use ($url, $sid, $csrf): array {
    $ch = curl_init("$url/api/tickets/ai_translate.php");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_POST => true, CURLOPT_TIMEOUT => 60,
        CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf]]);
    $b = (string)curl_exec($ch);
    return json_decode($b, true) ?: ['raw' => $b, 'code' => curl_getinfo($ch, CURLINFO_HTTP_CODE)];
};
$addEmail = function (int $ticketId, string $body, string $type) use ($conn): int {
    $conn->prepare("INSERT INTO emails (ticket_id, subject, from_name, from_address, received_datetime, body_content, body_type, direction)
                    VALUES (?, 'ZZTR', 'ZZ Sender', 'zz-tr@example.invalid', UTC_TIMESTAMP(), ?, ?, 'Inbound')")->execute([$ticketId, $body, $type]);
    return (int)$conn->lastInsertId();
};
$aiRows = fn() => (int)$conn->query("SELECT COUNT(*) FROM ai_activity_log WHERE feature = 'tickets_reply_cleanup' AND record_type = 'ticket' AND record_id = $ticket")->fetchColumn();

$port = 19500 + random_int(0, 199);
$mock = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", 'tests/ai-compatible/mock.php'],
    [1 => ['file', sys_get_temp_dir() . "/zztr-$port.out", 'w'], 2 => ['file', sys_get_temp_dir() . "/zztr-$port.err", 'w']], $pipes, getcwd());
usleep(700000);

try {
    echo "\nPlain text for the model and for the screen\n";
    $p = ticketAiMessagePlain("<p>Bonjour,<br>le serveur <b>SRV-DB01</b> est tombé.</p><div>Merci&nbsp;!</div><script>x()</script>", 'html');
    ok('HTML becomes plain text that keeps its line breaks', $p === "Bonjour,\nle serveur SRV-DB01 est tombé.\nMerci !", $p);
    ok('a text message is left as it is', ticketAiMessagePlain("one\r\ntwo", 'text') === "one\ntwo");

    $e1 = $addEmail($ticket, '<p>Bonjour,<br>le serveur SRV-DB01 est tombé.</p>', 'html');
    $e2 = $addEmail($ticket, 'ZZSAME this one is already English', 'text');
    $e3 = $addEmail($other, '<p>Ailleurs</p>', 'html');

    echo "\nSwitched off\n";
    $set('ticket_ai_translate_enabled', '0');
    $r = $post(['ticket_id' => $ticket, 'email_id' => $e1]);
    ok('it does nothing until an administrator switches it on', ($r['success'] ?? true) === false && ($r['error'] ?? '') === 'disabled', $r);

    echo "\nSwitched on\n";
    $set('ticket_ai_translate_enabled', '1');
    aiSettingsSave($conn, TICKET_AI_NS, ['provider' => 'openai_compatible', 'model' => 'translate', 'api_key' => '', 'clear_api_key' => true, 'compatible_base_url' => "http://127.0.0.1:$port/v1"]);
    $before = $aiRows();
    $r = $post(['ticket_id' => $ticket, 'email_id' => $e1]);
    ok('a message is translated into the reader\'s language', ($r['success'] ?? false) && ($r['text'] ?? '') === "[en] Bonjour,\nle serveur SRV-DB01 est tombé.", $r);
    ok('with its source language named for the reader', ($r['lang'] ?? '') === 'fr' && ($r['lang_name'] ?? '') === 'French' && ($r['same'] ?? true) === false, $r);
    ok('the AI call is in the AI activity log against the ticket', $aiRows() === $before + 1, [$before, $aiRows()]);

    $r = $post(['ticket_id' => $ticket, 'email_id' => $e1]);
    ok('asked again, it comes from the store', ($r['stored'] ?? false) === true && ($r['text'] ?? '') === "[en] Bonjour,\nle serveur SRV-DB01 est tombé.", $r);
    ok('and nothing more is sent to the AI', $aiRows() === $before + 1);

    $r = $post(['ticket_id' => $ticket, 'email_id' => $e2]);
    ok('a message already in the reader\'s language says so', ($r['success'] ?? false) && ($r['same'] ?? false) === true && array_key_exists('text', $r) && $r['text'] === null, $r);
    $post(['ticket_id' => $ticket, 'email_id' => $e2]);
    ok('and is never sent again', $aiRows() === $before + 2);

    $r = $post(['ticket_id' => $ticket, 'email_id' => $e3]);
    ok('a message of another ticket is refused', ($r['success'] ?? true) === false && ($r['error'] ?? '') === 'Message not found', $r);

    echo "\nConfidential tickets\n";
    $set('ticket_ai_confidential', null);   // never saved = block
    $conn->prepare("UPDATE tickets SET sensitivity = 'confidential' WHERE id = ?")->execute([$ticket]);
    $r = $post(['ticket_id' => $ticket, 'email_id' => $e1]);
    ok('a confidential ticket is not sent to AI', ($r['success'] ?? true) === false && !empty($r['confidential']), $r);
} catch (Throwable $e) {
    ok('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    $conn->prepare('UPDATE tickets SET sensitivity = ? WHERE id = ?')->execute([$sensitivity, $ticket]);
    $conn->exec("DELETE FROM emails WHERE subject = 'ZZTR' AND from_address = 'zz-tr@example.invalid'");
    $conn->exec("DELETE FROM ai_activity_log WHERE feature = 'tickets_reply_cleanup' AND record_type = 'ticket' AND record_id = $ticket AND model = 'translate'");
    foreach ($orig as $k => $v) $set($k, $v);
    proc_terminate($mock);
    @unlink("$sessDir/sess_$sid");
    $left = (int)$conn->query("SELECT COUNT(*) FROM emails WHERE subject = 'ZZTR' AND from_address = 'zz-tr@example.invalid'")->fetchColumn();
    ok('nothing left behind', $left === 0, $left);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
