<?php
/* 🔴 NEVER OVER THE WEB - it writes to the database. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * The AI activity log (includes/ai_activity.php, System -> AI activity).
 *
 * Proves: every route records - a working call, a failing call (the exception still reaches
 * the caller), tool calls, embeddings; metadata only unless "Keep prompts and responses" is on;
 * the record a caller names is kept; the optional JSON-lines file holds no text; the endpoint
 * is for administrators, and stored text only for the named readers (an administrator is not
 * enough), each reading logged; settings are validated and logged; the tidy removes old rows,
 * and all stored text once the setting is off; the page loads.
 *
 *   FREEITSM_TEST_DATABASE=<test db> FREEITSM_TEST_URL=http://localhost/<install> FREEITSM_SESS_DIR=C:/wamp64/tmp php tests/ai-activity-log.php
 *
 * Its rows use the feature names zz_activity_*; they, its system_logs rows, a ZZ non-admin
 * analyst and the settings are put back as they were.
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/ai_provider.php';
require_once 'includes/ai_embeddings.php';
require_once 'includes/ai_activity.php';
require_once 'includes/ai_settings.php';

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
if (!aiActivityReady($conn)) { echo "Run Database Verification first.\n"; exit(1); }

$admin = (int)$conn->query('SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1')->fetchColumn();
$keys = array_keys(AI_ACTIVITY_DEFAULTS);
$original = [];
$st = $conn->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ?');
foreach ($keys as $k) { $st->execute([$k]); $v = $st->fetchColumn(); $original[$k] = $v === false ? null : $v; }
$set = function (array $vals) use ($conn) {
    $up = $conn->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
    foreach ($vals as $k => $v) $up->execute([$k, (string)$v]);
};
$last = fn(string $feature) => $conn->query("SELECT * FROM ai_activity_log WHERE feature = " . $conn->quote($feature) . " ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
$textOf = function (int $id) use ($conn) { $s = $conn->prepare('SELECT * FROM ai_activity_text WHERE log_id = ?'); $s->execute([$id]); return $s->fetch(PDO::FETCH_ASSOC) ?: null; };
$logFrom = (int)$conn->query('SELECT COALESCE(MAX(id), 0) FROM system_logs')->fetchColumn();
$fileToday = aiActivityFileDir() . '/ai-activity-' . gmdate('Y-m-d') . '.jsonl';
$fileExisted = is_file($fileToday);

$sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';
$sessions = [];
$session = function (int $analyst, int $isAdmin) use ($sessDir, &$sessions): array {
    $sid = 'zzaa' . bin2hex(random_bytes(6)); $csrf = bin2hex(random_bytes(32));
    file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $analyst . ';analyst_name|s:7:"ZZ Test";is_admin|i:' . $isAdmin . ';csrf_token|s:64:"' . $csrf . '";');
    $sessions[] = "$sessDir/sess_$sid";
    return [$sid, $csrf];
};
$http = function (array $s, string $path, ?array $post = null) use ($url): array {
    [$sid, $csrf] = $s;
    $ch = curl_init("$url/$path");
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 60, CURLOPT_FOLLOWLOCATION => false];
    if ($post !== null) $o += [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($post), CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf]];
    curl_setopt_array($ch, $o);
    $body = (string)curl_exec($ch);
    return ['code' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE), 'body' => $body, 'json' => json_decode($body, true) ?: []];
};
$zz = null;

try {
    $set(['ai_activity_keep_days' => 365, 'ai_activity_text_days' => 0, 'ai_activity_text_readers' => '', 'ai_activity_file' => 0]);

    echo "\nRecording\n";
    $fake = ['ns' => 'zz_activity_a', 'provider' => 'openai', 'model' => 'zz-model'];
    $r = aiActivityWrap($fake, 'chat', ['system' => 'ZZ system', 'user' => 'ZZ question'],
        fn() => ['content' => 'ZZ answer', 'tokens_in' => 5, 'tokens_out' => 7, 'duration_ms' => 12, 'model' => 'zz-model']);
    $row = $last('zz_activity_a');
    ok('a working call returns its own result', ($r['content'] ?? '') === 'ZZ answer');
    ok('and is recorded with feature, provider, model, tokens and outcome',
        $row && $row['provider'] === 'openai' && $row['model'] === 'zz-model' && (int)$row['tokens_in'] === 5 && (int)$row['tokens_out'] === 7 && $row['outcome'] === 'ok', $row);
    ok('it is for the command line (a background job)', ($row['actor_type'] ?? '') === 'system' && str_starts_with((string)$row['endpoint'], 'cli:'), $row);
    ok('with the text setting off, no prompt or answer is kept', $row && $textOf((int)$row['id']) === null);

    $threw = false;
    try { aiProviderChat(['ns' => 'zz_activity_b', 'provider' => 'openai', 'model' => 'x', 'api_key' => ''], ['user' => 'ZZ']); }
    catch (RuntimeException $e) { $threw = str_contains($e->getMessage(), 'No API key'); }
    $row = $last('zz_activity_b');
    ok('a failing call still throws to its caller', $threw);
    ok('and is recorded as failed, with the reason', ($row['outcome'] ?? '') === 'error' && str_contains((string)$row['error'], 'No API key'), $row);

    aiActivityRecordContext('ticket', 4242);
    aiActivityWrap(['ns' => 'zz_activity_c', 'provider' => 'anthropic', 'model' => 'm'], 'tools', ['user' => 'ZZ'],
        fn() => ['content' => 'x', 'calls' => [['name' => 'my_tickets']], 'tokens_in' => 1, 'tokens_out' => 1]);
    aiActivityRecordContext(null, null);
    $row = $last('zz_activity_c');
    ok('the record a caller names is kept', ($row['record_type'] ?? '') === 'ticket' && (int)$row['record_id'] === 4242 && $row['kind'] === 'tools', $row);
    aiActivityWrap(['ns' => 'zz_activity_c', 'provider' => 'anthropic', 'model' => 'm'], 'chat', ['user' => 'ZZ'], fn() => ['content' => 'x']);
    $c2 = $last('zz_activity_c');
    ok('and cleared afterwards', $c2 && array_key_exists('record_type', $c2) && $c2['record_type'] === null, $c2);

    $e = aiEmbedBatch(['ns' => 'zz_activity_d', 'provider' => 'anthropic', 'model' => 'm'], ['one', 'two']);
    $row = $last('zz_activity_d');
    ok('embeddings are recorded with how many texts, failure included', ($e['error'] ?? null) !== null && ($row['kind'] ?? '') === 'embedding' && (int)$row['items'] === 2 && $row['outcome'] === 'error', $row);

    aiSettingsLoad($conn, 'knowledge_ai');
    ok('the settings loader names the feature for callers that pass a bare copy', aiActivityFeature() === 'knowledge_ai');
    ok('and puts it on the settings it returns', (aiSettingsLoad($conn, 'cmdb_ai')['ns'] ?? '') === 'cmdb_ai');

    echo "\nKeeping prompts and responses\n";
    $set(['ai_activity_text_days' => 7, 'ai_activity_file' => 1]);
    aiActivityWrap(['ns' => 'zz_activity_e', 'provider' => 'openai', 'model' => 'm'], 'chat', ['system' => 'ZZ sys', 'user' => 'ZZ personal question'],
        fn() => ['content' => 'ZZ personal answer', 'tokens_in' => 1, 'tokens_out' => 1]);
    $row = $last('zz_activity_e');
    $text = $row ? $textOf((int)$row['id']) : null;
    ok('with the setting on, the prompt and the answer are kept', $text && str_contains($text['prompt'], 'ZZ personal question') && $text['response'] === 'ZZ personal answer', $text);
    $lines = is_file($fileToday) ? file($fileToday) : [];
    $mine = array_values(array_filter($lines, fn($l) => str_contains($l, 'zz_activity_e')));
    ok('the SIEM file gets one JSON line for the call', count($mine) === 1 && (json_decode($mine[0], true)['id'] ?? 0) === (int)$row['id'], $mine);
    ok('and the line holds no prompt or answer', $mine && !str_contains($mine[0], 'ZZ personal'));

    echo "\nThe screen and its endpoint\n";
    $a = $session($admin, 1);
    $list = $http($a, 'api/system/ai_activity.php?action=list&feature=zz_activity_e');
    ok('an administrator sees the log', ($list['json']['success'] ?? false) && ($list['json']['rows'][0]['feature'] ?? '') === 'zz_activity_e', $list['body']);
    ok('the row says text is stored', ($list['json']['rows'][0]['has_text'] ?? false) === true);
    $tx = $http($a, 'api/system/ai_activity.php?action=text&id=' . (int)$row['id']);
    ok('an administrator who is not a named reader cannot open the text', $tx['code'] === 403 && !str_contains($tx['body'], 'ZZ personal'), $tx);
    $set(['ai_activity_text_readers' => json_encode([$admin])]);
    $tx = $http($a, 'api/system/ai_activity.php?action=text&id=' . (int)$row['id']);
    ok('a named reader can', ($tx['json']['success'] ?? false) && ($tx['json']['response'] ?? '') === 'ZZ personal answer', $tx['body']);
    $read = (int)$conn->query("SELECT COUNT(*) FROM system_logs WHERE id > $logFrom AND log_type = 'ai_activity_text_read'")->fetchColumn();
    ok('and the reading is written to the system log', $read === 1, $read);
    $csv = $http($a, 'api/system/ai_activity.php?action=export&feature=zz_activity_e');
    ok('export gives a CSV of the filtered rows', str_contains($csv['body'], 'zz_activity_e') && str_contains($csv['body'], 'time_utc') && !str_contains($csv['body'], 'ZZ personal'));

    $bad = $http($a, 'api/system/ai_activity.php?action=save_settings', ['action' => 'save_settings', 'keep_days' => 12, 'text_days' => 0, 'readers' => []]);
    ok('a setting that is not one of the choices is refused', ($bad['json']['success'] ?? true) === false, $bad['body']);
    $good = $http($a, 'api/system/ai_activity.php?action=save_settings', ['action' => 'save_settings', 'keep_days' => 365, 'text_days' => 30, 'file' => true, 'readers' => [$admin, 99999999]]);
    $saved = aiActivitySettings($conn);
    ok('settings save, and readers that do not exist are dropped', ($good['json']['success'] ?? false) && $saved['ai_activity_text_days'] === '30' && aiActivityTextReaders($saved) === [$admin], [$good['body'], $saved]);
    $logged = (int)$conn->query("SELECT COUNT(*) FROM system_logs WHERE id > $logFrom AND log_type = 'ai_activity_settings'")->fetchColumn();
    ok('and the change is written to the system log', $logged >= 1);

    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin) VALUES ('zz_aiact', 'x', 'ZZ AI activity', 'zz-aiact@example.invalid', 1, 0)")->execute();
    $zz = (int)$conn->lastInsertId();
    $n = $http($session($zz, 0), 'api/system/ai_activity.php?action=list');
    ok('someone who is not an administrator gets nothing', ($n['json']['success'] ?? false) === false && !str_contains($n['body'], 'zz_activity'), $n['code']);
    $page = $http($a, 'system/ai-activity/');
    ok('the page loads for an administrator', $page['code'] === 200 && str_contains($page['body'], 'aiaRows'), $page['code']);

    echo "\nEnd to end: a real feature through its real endpoint\n";
    // Reply clean-up pointed at the stand-in model server (tests/ai-compatible/mock.php):
    // nothing paid, nothing leaves the machine. Its settings are put back below.
    $ns = 'tickets_reply_cleanup';
    $nsKeys = aiSettingsKeys($ns);
    $nsOrig = [];
    foreach ($nsKeys as $k) { $st->execute([$k]); $v = $st->fetchColumn(); $nsOrig[$k] = $v === false ? null : $v; }
    $port = 19700 + random_int(0, 199);
    $mock = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", 'tests/ai-compatible/mock.php'],
        [1 => ['file', sys_get_temp_dir() . "/aiact-$port.out", 'w'], 2 => ['file', sys_get_temp_dir() . "/aiact-$port.err", 'w']], $pipes, getcwd());
    usleep(700000);
    try {
        aiSettingsSave($conn, $ns, ['provider' => 'openai_compatible', 'model' => 'ok', 'api_key' => '', 'clear_api_key' => true, 'compatible_base_url' => "http://127.0.0.1:$port/v1"]);
        $ticket = (int)$conn->query("SELECT id FROM tickets WHERE COALESCE(sensitivity, 'normal') <> 'confidential' ORDER BY id DESC LIMIT 1")->fetchColumn();
        $before = (int)$conn->query('SELECT COALESCE(MAX(id), 0) FROM ai_activity_log')->fetchColumn();
        $resp = $http($a, 'api/tickets/ai_cleanup_reply.php', ['ticket_id' => $ticket, 'draft_text' => 'zz thanks fixed it restart pc']);
        $e2e = $conn->query("SELECT * FROM ai_activity_log WHERE id > $before AND feature = 'tickets_reply_cleanup' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
        ok('reply clean-up on a ticket is recorded under its feature', ($e2e['outcome'] ?? '') === 'ok' && $e2e['provider'] === 'openai_compatible', [$e2e, substr($resp['body'], 0, 300)]);
        ok('for the analyst who asked', ($e2e['actor_type'] ?? '') === 'analyst' && (int)$e2e['actor_id'] === $admin, $e2e);
        ok('about that ticket, from that page', ($e2e['record_type'] ?? '') === 'ticket' && (int)$e2e['record_id'] === $ticket && ($e2e['endpoint'] ?? '') === 'api/tickets/ai_cleanup_reply.php', $e2e);
        if ($e2e) $conn->prepare('DELETE FROM ai_activity_log WHERE id = ?')->execute([(int)$e2e['id']]);
    } finally {
        foreach ($nsOrig as $k => $v) {
            if ($v === null) $conn->prepare('DELETE FROM system_settings WHERE setting_key = ?')->execute([$k]);
            else $conn->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$k, $v]);
        }
        proc_terminate($mock);
    }

    echo "\nTidying\n";
    $conn->exec("INSERT INTO ai_activity_log (feature, kind, provider, model, outcome, actor_type, created_datetime) VALUES ('zz_activity_old', 'chat', 'openai', 'm', 'ok', 'system', UTC_TIMESTAMP() - INTERVAL 400 DAY)");
    $oldId = (int)$conn->lastInsertId();
    $conn->prepare('INSERT INTO ai_activity_text (log_id, prompt, response) VALUES (?, ?, ?)')->execute([$oldId, 'ZZ old', 'ZZ old']);
    $set(['ai_activity_keep_days' => 365, 'ai_activity_text_days' => 30]);
    aiActivityTidy($conn);
    ok('rows older than the days kept are removed, with their text', !$last('zz_activity_old') && $textOf($oldId) === null);
    ok('recent text within its days stays', $textOf((int)$row['id']) !== null);
    $set(['ai_activity_text_days' => 0]);
    aiActivityTidy($conn);
    ok('switching "Keep prompts and responses" off removes all stored text at the next tidy', (int)$conn->query('SELECT COUNT(*) FROM ai_activity_text')->fetchColumn() === 0);
    ok('the log itself stays', (bool)$last('zz_activity_e'));
} catch (Throwable $e) {
    ok('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    $conn->exec("DELETE FROM ai_activity_log WHERE feature LIKE 'zz\\_activity%'");
    $conn->exec("DELETE FROM system_logs WHERE id > $logFrom AND log_type IN ('ai_activity_settings', 'ai_activity_text_read')");
    if ($zz) $conn->prepare('DELETE FROM analysts WHERE id = ?')->execute([$zz]);
    foreach ($original as $k => $v) {
        if ($v === null) $conn->prepare('DELETE FROM system_settings WHERE setting_key = ?')->execute([$k]);
        else $conn->prepare('UPDATE system_settings SET setting_value = ? WHERE setting_key = ?')->execute([$v, $k]);
    }
    if (is_file($fileToday)) {
        if (!$fileExisted) @unlink($fileToday);
        else file_put_contents($fileToday, implode('', array_filter(file($fileToday), fn($l) => !str_contains($l, 'zz_activity'))));
    }
    foreach ($sessions as $s) @unlink($s);
    $left = (int)$conn->query("SELECT COUNT(*) FROM ai_activity_log WHERE feature LIKE 'zz\\_activity%'")->fetchColumn();
    ok('nothing left behind', $left === 0, $left);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
