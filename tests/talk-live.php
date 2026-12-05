<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Talk - live voice (voice assistant stage 2b; includes/talk_live.php, api/talk/live.php).
 *
 *   FREEITSM_TEST_DATABASE=<test db> FREEITSM_TEST_URL=http://localhost/<install> php tests/talk-live.php
 *
 * No real OpenAI call (that needs a microphone and a key): a ZZ fake OpenAI, written into the
 * install folder and deleted at the end, plays both systems - /v1/realtime/calls (multipart) and
 * /v1/live/sessions (JSON) - and records what it was sent. What a browser does with the answer
 * (the sound, the data channel) is not tested here.
 *
 *   - the session: gpt-realtime gets the instructions, the voice and the shared tools as functions;
 *     gpt-live gets a voice persona and delegates to the backend model (the voice_ai model) with the tools;
 *   - connect: the key goes to OpenAI and never back to the browser; the answer SDP comes back;
 *     refused when live voice is off, without an OpenAI key, with no minutes left, for a non-offer;
 *     retried without transcription when OpenAI refuses that part;
 *   - beats add minutes (capped), the page is told when they run out;
 *   - a tool asked for during a call runs as the person; refused when live voice is off;
 *   - System -> Talk saves the choices, from the lists only; the page shows the call button.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/encryption.php';
require_once __DIR__ . '/../includes/talk_live.php';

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
echo "Talk - live voice (stage 2b)\n";
if (!talkReady($conn)) { echo "Run Database Verification first.\n"; exit(1); }

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';
$sid = 'zztl' . bin2hex(random_bytes(6)); $csrf = bin2hex(random_bytes(32));
file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $admin . ';analyst_name|s:7:"ZZ Test";is_admin|i:1;csrf_token|s:64:"' . $csrf . '";');
$http = function (string $path, ?array $post = null) use ($url, $sid, $csrf): array {
    $ch = curl_init("$url/$path");
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 60];
    if ($post !== null) $o += [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($post), CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf]];
    curl_setopt_array($ch, $o);
    $body = (string)curl_exec($ch);
    return ['code' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE), 'body' => $body, 'json' => json_decode($body, true) ?: []];
};
$keys = ['talk_enabled', 'talk_mode', 'talk_live_model', 'talk_live_voice', 'talk_live_minutes', 'voice_ai_provider', 'voice_ai_model', 'voice_ai_api_key'];
$old = [];
foreach ($keys as $k) { $s = $conn->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ?'); $s->execute([$k]); $old[$k] = $s->fetchColumn(); }
$setting = function (string $k, ?string $v) use ($conn) {
    if ($v === null) $conn->prepare('DELETE FROM system_settings WHERE setting_key = ?')->execute([$k]);
    else $conn->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$k, $v]);
};
$oldAccess = $conn->query('SELECT id FROM analysts WHERE talk_access = 1')->fetchAll(PDO::FETCH_COLUMN);
$oldUsage = $conn->prepare('SELECT live_seconds, questions FROM talk_usage WHERE analyst_id = ? AND day = UTC_DATE()'); $oldUsage->execute([$admin]); $oldUsage = $oldUsage->fetch(PDO::FETCH_ASSOC);
$fakeName = 'zz_fake_openai_' . bin2hex(random_bytes(4)) . '.php';
$fakePath = __DIR__ . '/../' . $fakeName;
$logPath = sys_get_temp_dir() . '/' . $fakeName . '.log';
$flagPath = sys_get_temp_dir() . '/' . $fakeName . '.refuse-transcription';
$key = 'sk-zz-' . bin2hex(random_bytes(8));
$offer = "v=0\r\no=- 1 2 IN IP4 127.0.0.1\r\ns=-\r\n";

try {
    file_put_contents($fakePath, '<?php
// ZZ fake OpenAI for tests/talk-live.php - deleted when it finishes.
$path = $_SERVER["PATH_INFO"] ?? "";
$auth = $_SERVER["HTTP_AUTHORIZATION"] ?? (function_exists("getallheaders") ? (getallheaders()["Authorization"] ?? "") : "");
$raw = file_get_contents("php://input");
$rec = ["path" => $path, "auth" => $auth, "post" => $_POST, "json" => json_decode($raw, true)];
file_put_contents(' . var_export($logPath, true) . ', json_encode($rec) . "\n", FILE_APPEND);
if ($path === "/v1/realtime/calls") {
    $s = json_decode($_POST["session"] ?? "{}", true);
    if (isset($s["audio"]["input"]["transcription"]) && file_exists(' . var_export($flagPath, true) . ')) { http_response_code(400); header("Content-Type: application/json"); echo json_encode(["error" => ["message" => "Invalid value for audio.input.transcription.model"]]); exit; }
    header("Content-Type: application/sdp"); echo "v=0\r\ns=ZZ-REALTIME-ANSWER\r\n"; exit;
}
if ($path === "/v1/live/sessions") { http_response_code(201); header("Content-Type: application/json"); echo json_encode(["session" => ["id" => "zz"], "transport" => ["type" => "webrtc", "sdp" => "v=0\r\ns=ZZ-LIVE-ANSWER\r\n"]]); exit;}
http_response_code(404); echo json_encode(["error" => ["message" => "no such path " . $path]]);');
    $sent = function () use ($logPath): array { $l = array_filter(explode("\n", (string)@file_get_contents($logPath))); return $l ? json_decode(end($l), true) : []; };
    $base = "$url/$fakeName";

    $setting('talk_enabled', '1');
    $conn->exec('UPDATE analysts SET talk_access = 0');
    $conn->exec("UPDATE analysts SET talk_access = 1 WHERE id = $admin");
    $setting('voice_ai_provider', 'openai'); $setting('voice_ai_model', 'gpt-6-luna');
    require_once __DIR__ . '/../includes/ai_settings.php';
    $conn->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute(['voice_ai_api_key', encryptValue($key)]);
    $conn->prepare('INSERT INTO talk_usage (analyst_id, day, live_seconds) VALUES (?, UTC_DATE(), 0) ON DUPLICATE KEY UPDATE live_seconds = 0')->execute([$admin]);
    $cfg = aiSettingsLoad($conn, TALK_NS);
    ok('(the ZZ OpenAI key reads back)', ($cfg['api_key'] ?? '') === $key);

    echo "\n- the session OpenAI is given\n";
    $setting('talk_live_model', 'gpt-realtime-2.1'); $setting('talk_live_voice', 'cedar');
    $s = talkLiveSession($conn, $admin, $cfg);
    $names = array_column($s['tools'], 'name');
    ok('gpt-realtime: the instructions, the voice, and the shared tools as functions', $s['type'] === 'realtime' && $s['model'] === 'gpt-realtime-2.1'
        && $s['audio']['output']['voice'] === 'cedar' && str_contains($s['instructions'], 'You can only read')
        && in_array('my_tickets', $names, true) && in_array('read_article', $names, true) && $s['tools'][0]['type'] === 'function', $names);
    $setting('talk_live_model', 'gpt-live-1.1');
    $s = talkLiveSession($conn, $admin, $cfg);
    ok('gpt-live: a voice that delegates to the backend model (the AI it uses) with the tools', $s['model'] === 'gpt-live-1.1'
        && $s['delegation']['type'] === 'responses' && $s['delegation']['responses']['model'] === 'gpt-6-luna'
        && in_array('ticket_summary', array_column($s['delegation']['responses']['tools'], 'name'), true)
        && str_contains($s['delegation']['responses']['instructions'], 'You can only read'), $s['delegation']['responses']['model'] ?? null);

    echo "\n- connect\n";
    $setting('talk_mode', 'chain');
    try { talkLiveConnect($conn, $admin, $offer, $base); ok('live voice off: refused', false); } catch (ServiceError $e) { ok('live voice off: refused', str_contains($e->getMessage(), 'not switched on')); }
    $setting('talk_mode', 'live');
    $setting('talk_live_model', 'gpt-realtime-2.1');
    $r = talkLiveConnect($conn, $admin, $offer, $base);
    $req = $sent();
    ok('gpt-realtime: the offer and the session go to /v1/realtime/calls, with the key', $req['path'] === '/v1/realtime/calls' && $req['auth'] === "Bearer $key"
        && $req['post']['sdp'] === $offer && (json_decode($req['post']['session'], true)['model'] ?? '') === 'gpt-realtime-2.1', [$req['path'] ?? null]);
    ok('...and the answer comes back', $r['family'] === 'realtime' && str_contains($r['sdp'], 'ZZ-REALTIME-ANSWER'));
    touch($flagPath);
    $r = talkLiveConnect($conn, $admin, $offer, $base);
    ok('OpenAI refuses the transcription settings: connected without them', str_contains($r['sdp'], 'ZZ-REALTIME-ANSWER') && !isset(json_decode($sent()['post']['session'], true)['audio']['input']['transcription']));
    @unlink($flagPath);
    $setting('talk_live_model', 'gpt-live-1.1');
    $r = talkLiveConnect($conn, $admin, $offer, $base);
    $req = $sent();
    ok('gpt-live: JSON to /v1/live/sessions - the session and the offer', $req['path'] === '/v1/live/sessions' && ($req['json']['transport']['sdp'] ?? '') === $offer
        && ($req['json']['session']['delegation']['responses']['model'] ?? '') === 'gpt-6-luna' && $req['auth'] === "Bearer $key");
    ok('...and the answer comes back', $r['family'] === 'live' && str_contains($r['sdp'], 'ZZ-LIVE-ANSWER'));
    try { talkLiveConnect($conn, $admin, 'hello', $base); ok('not an offer: refused', false); } catch (ServiceError $e) { ok('not an offer: refused', true); }
    $setting('voice_ai_provider', 'anthropic');
    try { talkLiveConnect($conn, $admin, $offer, $base); ok('the AI is not OpenAI: refused, saying why', false); } catch (ServiceError $e) { ok('the AI is not OpenAI: refused, saying why', str_contains($e->getMessage(), 'OpenAI key')); }
    $setting('voice_ai_provider', 'openai');

    echo "\n- minutes\n";
    $setting('talk_live_minutes', '1');
    ok('a beat adds the seconds and says what is left', talkLiveBeat($conn, $admin, 30) === 30);
    ok('a beat is capped (90 seconds)', talkLiveBeat($conn, $admin, 5000) === 0 && talkLiveSecondsToday($conn, $admin) === 120);
    try { talkLiveConnect($conn, $admin, $offer, $base); ok('no minutes left: refused', false); } catch (ServiceError $e) { ok('no minutes left: refused', str_contains($e->getMessage(), 'minutes')); }
    $setting('talk_live_minutes', '30');

    echo "\n- the endpoint\n";
    // Never the real OpenAI from a test: OpenAI's own refusal is checked through talkLiveError().
    $e = talkLiveError(401, json_encode(['error' => ['message' => "Incorrect API key provided: sk-zz-b1**********0a60. You can find your API key at https://platform.openai.com"]]));
    ok('OpenAI repeating part of a wrong key: masked before it reaches the page', !str_contains($e, 'sk-') && str_contains($e, '[the key]') && str_contains($e, 'HTTP 401'), $e);
    $r = $http('api/talk/live.php', ['action' => 'tool', 'name' => 'my_tickets', 'arguments' => '{"limit":3}']);
    ok('a tool asked for during a call runs as the person', !empty($r['json']['success']) && is_string($r['json']['output'] ?? null) && $r['json']['output'] !== '', $r['json']);
    $r = $http('api/talk/live.php', ['action' => 'tool', 'name' => 'drop_tables', 'arguments' => '{}']);
    ok('...a tool that is not theirs is not run', str_contains($r['json']['output'] ?? '', 'not available'), $r['json']);
    $r = $http('api/talk/live.php', ['action' => 'beat', 'seconds' => 30]);
    ok('beat over the endpoint', !empty($r['json']['success']) && isset($r['json']['seconds_left']));
    $setting('talk_mode', 'chain');
    $r = $http('api/talk/live.php', ['action' => 'tool', 'name' => 'my_tickets', 'arguments' => '{}']);
    ok('live voice off: tools over this endpoint refused', empty($r['json']['success']), $r['json']);

    echo "\n- System -> Talk and the page\n";
    $r = $http('api/system/talk.php', ['action' => 'save', 'enabled' => true, 'speech_input' => true, 'daily_limit' => 100, 'analysts' => [$admin],
        'mode' => 'live', 'live_model' => 'gpt-live-1.1', 'live_voice' => 'marin', 'live_minutes' => 45]);
    ok('saves live voice, the model, the voice and the minutes', ($r['json']['mode'] ?? '') === 'live' && $r['json']['live_model'] === 'gpt-live-1.1' && $r['json']['live_minutes'] === 45, $r['json']['error'] ?? '');
    $r = $http('api/system/talk.php', ['action' => 'save', 'enabled' => true, 'speech_input' => true, 'daily_limit' => 100, 'analysts' => [$admin],
        'mode' => 'live', 'live_model' => 'gpt-made-up', 'live_voice' => 'nobody', 'live_minutes' => 45]);
    ok('a model or voice not on the list is not saved', $r['json']['live_model'] === 'gpt-live-1.1' && $r['json']['live_voice'] === 'marin');
    $page = $http('talk/');
    ok('the page offers the call button, not the browser\'s Speak', str_contains($page['body'], 'id="tkCall"') && !str_contains($page['body'], 'id="tkMic"'));
} catch (Throwable $e) {
    ok('the scenario runs: ' . $e->getMessage(), false, $e->getFile() . ':' . $e->getLine());
} finally {
    @unlink($fakePath); @unlink($logPath); @unlink($flagPath);
    foreach ($old as $k => $v) $setting($k, $v === false ? null : (string)$v);
    $conn->exec('UPDATE analysts SET talk_access = 0');
    if ($oldAccess) $conn->exec('UPDATE analysts SET talk_access = 1 WHERE id IN (' . implode(',', array_map('intval', $oldAccess)) . ')');
    if ($oldUsage) $conn->prepare('UPDATE talk_usage SET live_seconds = ?, questions = ? WHERE analyst_id = ? AND day = UTC_DATE()')->execute([$oldUsage['live_seconds'], $oldUsage['questions'], $admin]);
    else $conn->prepare('DELETE FROM talk_usage WHERE analyst_id = ? AND day = UTC_DATE()')->execute([$admin]);
    @unlink("$sessDir/sess_$sid");
    ok('everything it made is gone again', !file_exists($fakePath));
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
