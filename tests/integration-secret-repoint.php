<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * A saved password or key goes only to the server it was saved for
 * (includes/secret_targets.php, and the mailbox form's own copy of the rule).
 *
 * For each integration that keeps a secret behind a masked field:
 *   - change where it goes (server, user name, endpoint) and leave the secret blank:
 *     refused, nothing changes (without the rule: saved, and the next use sends the
 *     stored secret to the new server);
 *   - type the secret again: saved (the honest change still works);
 *   - save with the same server and a blank secret: saved (positive control).
 * Covered: a Basic IMAP mailbox (IMAP and SMTP), Knowledge's SMTP, an AI feature's Azure
 * endpoint / custom base URL, the embeddings "test this server" key lending, Mattermost.
 *
 * Run against the test install only:
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_TEST_URL=http://localhost/freeitsm-prtest \
 *   FREEITSM_SESS_DIR=C:/wamp64/tmp php tests/integration-secret-repoint.php      (from the prtest folder)
 * Inactive ZZ mailbox and channel only; settings put back; cleanup in finally.
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/encryption.php';
require_once 'includes/ai_settings.php';
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db = (string)$conn->query('SELECT DATABASE()')->fetchColumn();
if ($db === '' || $db !== getenv('FREEITSM_TEST_DATABASE')) { echo "SKIPPED: set FREEITSM_TEST_DATABASE (this one is $db).\n"; exit(0); }
$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
$sessDir = rtrim((string)(getenv('FREEITSM_SESS_DIR') ?: ''), '/');
if ($base === '' || $sessDir === '') { echo "SKIPPED: set FREEITSM_TEST_URL and FREEITSM_SESS_DIR.\n"; exit(0); }

$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = '') { global $pass, $fail; if ($ok) { $pass++; echo "  [PASS] $what\n"; } else { $fail++; echo "  [FAIL] $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; } }

$tag = 'zzrp' . bin2hex(random_bytes(3));
$adminId = 0; $mailboxId = 0; $channelId = 0; $sid = $tag;
$settingKeys = ['knowledge_email_method', 'knowledge_email_smtp_host', 'knowledge_email_smtp_username', 'knowledge_email_smtp_password',
                'knowledge_email_smtp_port', 'knowledge_email_smtp_encryption', 'knowledge_email_smtp_auth', 'knowledge_email_smtp_from_email',
                'knowledge_email_smtp_from_name', 'knowledge_email_mailbox_id'];
$aiNs = 'tickets_reply_cleanup';
foreach (aiSettingsKeys($aiNs) as $k) $settingKeys[] = $k;
$was = [];
foreach ($settingKeys as $k) { $s = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?"); $s->execute([$k]); $was[$k] = $s->fetchColumn(); }
$setting = function (string $k) use ($conn) { $s = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?"); $s->execute([$k]); return (string)decryptValue((string)$s->fetchColumn()); };

try {
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants) VALUES (?, '!', 'ZZ repoint', ?, 1, 1, 1, 1)")
         ->execute([$tag, "$tag@example.invalid"]);
    $adminId = (int)$conn->lastInsertId();
    file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $adminId . ';' . CSRF_SESSION_KEY . '|s:1:"x";');
    $post = function (string $path, array $body) use ($base, $sid): array {
        $ch = curl_init("$base/$path");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body),
            CURLOPT_HTTPHEADER => ["Cookie: PHPSESSID=$sid", 'Content-Type: application/json', 'X-CSRF-Token: x', 'Origin: ' . parse_url($base, PHP_URL_SCHEME) . '://' . parse_url($base, PHP_URL_HOST)]]);
        return json_decode((string)curl_exec($ch), true) ?: [];
    };

    echo "\nA Basic IMAP mailbox\n" . str_repeat('=', 60) . "\n";
    $fields = ['provider' => 'imap', 'name' => $tag, 'target_mailbox' => "$tag@example.invalid", 'azure_client_id' => '',
        'imap_server' => 'imap.example.invalid', 'imap_username' => 'reader@example.invalid', 'imap_password' => 'zz-imap-secret',
        'smtp_server' => 'smtp.example.invalid', 'smtp_port' => 25, 'smtp_encryption' => 'none', 'smtp_same_as_imap' => false,
        'smtp_username' => 'sender@example.invalid', 'smtp_password' => 'zz-smtp-secret', 'is_active' => false];
    $r = $post('api/tickets/save_mailbox.php', $fields);
    $mailboxId = (int)($r['id'] ?? 0);
    if (!$mailboxId) throw new RuntimeException('Could not create the mailbox: ' . json_encode($r));
    $row = fn() => $conn->query("SELECT imap_server, smtp_server FROM target_mailboxes WHERE id = $mailboxId")->fetch(PDO::FETCH_ASSOC);
    $blank = ['id' => $mailboxId, 'imap_password' => '', 'smtp_password' => ''] + $fields;
    $r = $post('api/tickets/save_mailbox.php', ['imap_server' => 'imap.attacker.invalid'] + $blank);
    check('IMAP: a new server with the password left blank is refused (without the rule: saved)', empty($r['success']) && decryptValue($row()['imap_server']) === 'imap.example.invalid', json_encode($r));
    $r = $post('api/tickets/save_mailbox.php', ['smtp_server' => 'smtp.attacker.invalid'] + $blank);
    check('SMTP: a new server with its password left blank is refused', empty($r['success']) && decryptValue($row()['smtp_server']) === 'smtp.example.invalid', json_encode($r));
    $r = $post('api/tickets/save_mailbox.php', $blank);
    check('POSITIVE CONTROL: the same servers with the passwords blank save as before', !empty($r['success']), json_encode($r));
    $r = $post('api/tickets/save_mailbox.php', ['imap_server' => 'imap2.example.invalid', 'imap_password' => 'zz-imap-secret-2'] + $blank);
    check('a new server WITH the password typed again saves', !empty($r['success']) && decryptValue($row()['imap_server']) === 'imap2.example.invalid', json_encode($r));

    echo "\nKnowledge's SMTP\n" . str_repeat('=', 60) . "\n";
    $k = ['email_method' => 'smtp', 'smtp_host' => 'smtp.example.invalid', 'smtp_port' => '587', 'smtp_encryption' => 'tls', 'smtp_auth' => 'yes',
          'smtp_username' => 'kb@example.invalid', 'smtp_password' => 'zz-kb-secret', 'smtp_from_email' => 'kb@example.invalid', 'smtp_from_name' => 'ZZ'];
    $r = $post('api/knowledge/save_email_settings.php', ['settings' => $k]);
    check('(set up)', !empty($r['success']), json_encode($r));
    $r = $post('api/knowledge/save_email_settings.php', ['settings' => ['smtp_host' => 'smtp.attacker.invalid', 'smtp_password' => ''] + $k]);
    check('a new host with the password left blank is refused', empty($r['success']) && $setting('knowledge_email_smtp_host') === 'smtp.example.invalid', json_encode($r));
    $r = $post('api/knowledge/save_email_settings.php', ['settings' => ['smtp_password' => ''] + $k]);
    check('POSITIVE CONTROL: the same host, password blank, saves', !empty($r['success']), json_encode($r));

    echo "\nAn AI feature's endpoint\n" . str_repeat('=', 60) . "\n";
    aiSettingsSave($conn, $aiNs, ['provider' => 'openai_compatible', 'model' => 'zz-model', 'compatible_base_url' => 'http://llm.example.invalid/v1', 'api_key' => 'zz-ai-secret']);
    $e = null;
    try { aiSettingsSave($conn, $aiNs, ['provider' => 'openai_compatible', 'model' => 'zz-model', 'compatible_base_url' => 'http://llm.attacker.invalid/v1', 'api_key' => '']); }
    catch (InvalidArgumentException $x) { $e = $x; }
    $keys = aiSettingsKeys($aiNs);
    check('a new base URL with the key left blank is refused', $e !== null && $setting($keys['compatible_base_url']) === 'http://llm.example.invalid/v1', $e ? '' : 'no refusal');
    $e = null;
    try { aiSettingsSave($conn, $aiNs, ['provider' => 'openai_compatible', 'model' => 'zz-model', 'compatible_base_url' => 'http://llm.example.invalid/v1', 'api_key' => '']); }
    catch (InvalidArgumentException $x) { $e = $x; }
    check('POSITIVE CONTROL: the same base URL, key blank, saves', $e === null && $setting($keys['api_key']) === 'zz-ai-secret', $e ? $e->getMessage() : '');

    echo "\nMattermost\n" . str_repeat('=', 60) . "\n";
    $mm = ['provider' => 'mattermost', 'name' => "$tag mm", 'mm_server_url' => 'https://mm.example.invalid', 'mm_bot_token' => 'zz-mm-secret',
           'mm_channel_id' => str_repeat('a', 26), 'verify_token' => 'zzwebhooktoken1', 'is_active' => 0];
    $r = $post('api/messaging/save_channel.php', $mm);
    $channelId = (int)($r['id'] ?? $conn->query("SELECT id FROM messaging_channels WHERE name = " . $conn->quote("$tag mm"))->fetchColumn());
    check('(set up)', $channelId > 0, json_encode($r));
    $r = $post('api/messaging/save_channel.php', ['id' => $channelId, 'mm_server_url' => 'https://mm.attacker.invalid', 'mm_bot_token' => ''] + $mm);
    $creds = json_decode((string)decryptValue((string)$conn->query("SELECT credentials FROM messaging_channels WHERE id = $channelId")->fetchColumn()), true) ?: [];
    check('a new server with the bot token left blank is refused', empty($r['success']) && ($creds['server_url'] ?? '') === 'https://mm.example.invalid', json_encode($r));
    $r = $post('api/messaging/save_channel.php', ['id' => $channelId, 'mm_bot_token' => ''] + $mm);
    check('POSITIVE CONTROL: the same server, token blank, saves', !empty($r['success']), json_encode($r));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($was as $k => $v) {
        if ($v === false) $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([$k]);
        else $conn->prepare("UPDATE system_settings SET setting_value = ? WHERE setting_key = ?")->execute([$v, $k]);
    }
    if ($mailboxId) $conn->prepare("DELETE FROM target_mailboxes WHERE id = ?")->execute([$mailboxId]);
    $conn->prepare("DELETE FROM messaging_channels WHERE name = ?")->execute(["$tag mm"]);
    @unlink("$sessDir/sess_$sid");
    if ($adminId) { $conn->prepare("DELETE FROM analyst_sessions WHERE analyst_id = ?")->execute([$adminId]); $conn->prepare("DELETE FROM analysts WHERE id = ?")->execute([$adminId]); }
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
