<?php
/**
 * Talk - live voice (voice assistant stage 2b, Ed 5 Dec 2026; wiki Voice-Assistant-Design,
 * Talk-Developer-Guide "Live voice").
 *
 * A natural, interruptible spoken conversation with OpenAI's live voice models, over WebRTC
 * straight from the browser - and the SAME shared tools as everything else (mcpTools()).
 * Two OpenAI systems, chosen on System -> Talk (talk_live_model):
 *
 *   gpt-realtime-*  one model listens, talks AND calls the tools.
 *                   POST /v1/realtime/calls (multipart: sdp + session JSON).
 *   gpt-live-*      a voice model that only talks, handing the thinking to a BACKEND model
 *                   ("delegation") - the model under "The AI it uses" (e.g. gpt-6-luna), which
 *                   calls the tools. POST /v1/live/sessions (JSON: session + transport.sdp).
 *
 * THE API KEY NEVER REACHES THE BROWSER: the browser sends its SDP offer here, this server makes
 * the call to OpenAI with the key and the session (instructions + tools), and hands back only the
 * answer SDP. Tool calls arrive in the browser over the call's data channel and are run HERE
 * (talkLiveRunTool()), as the signed-in person, through the same gate as the MCP server.
 *
 * Cost: paid per minute. The page reports minutes as they pass (talkLiveBeat()) and is refused
 * once today's allowance (talk_live_minutes) is used. Like every allowance this one counts
 * what the browser reports - it limits cost, it is not a security boundary.
 */

require_once __DIR__ . '/talk.php';

const TALK_LIVE_OPENAI = 'https://api.openai.com';

/** The live models offered (System -> Talk dropdown) => which OpenAI system they use. */
function talkLiveModels(): array
{
    return [
        'gpt-realtime-2.1'      => 'realtime',
        'gpt-realtime-2.1-mini' => 'realtime',
        'gpt-live-1.1'          => 'live',
        'gpt-live-1'            => 'live',
    ];
}

/** Voices for the gpt-realtime models (OpenAI recommends marin and cedar). gpt-live uses its own default. */
function talkLiveVoices(): array
{
    return ['marin', 'cedar', 'alloy', 'ash', 'ballad', 'coral', 'echo', 'sage', 'shimmer', 'verse'];
}

function talkMode(PDO $conn): string { return talkSetting($conn, 'talk_mode', 'chain') === 'live' ? 'live' : 'chain'; }
function talkLiveModel(PDO $conn): string { $m = talkSetting($conn, 'talk_live_model', 'gpt-realtime-2.1'); return isset(talkLiveModels()[$m]) ? $m : 'gpt-realtime-2.1'; }
function talkLiveFamily(string $model): string { return talkLiveModels()[$model] ?? 'realtime'; }
function talkLiveVoice(PDO $conn): string { $v = talkSetting($conn, 'talk_live_voice', 'marin'); return in_array($v, talkLiveVoices(), true) ? $v : 'marin'; }
function talkLiveMinutes(PDO $conn): int { return max(1, min(1440, (int)talkSetting($conn, 'talk_live_minutes', '30'))); }

/** Seconds of live voice this analyst has used today (UTC). */
function talkLiveSecondsToday(PDO $conn, int $analystId): int
{
    $st = $conn->prepare('SELECT live_seconds FROM talk_usage WHERE analyst_id = ? AND day = UTC_DATE()');
    $st->execute([$analystId]);
    return (int)$st->fetchColumn();
}

function talkLiveSecondsLeft(PDO $conn, int $analystId): int
{
    return max(0, talkLiveMinutes($conn) * 60 - talkLiveSecondsToday($conn, $analystId));
}

/**
 * Add the seconds the page reports (capped - a beat is sent every 30 seconds) and say how many
 * are left today. The page hangs up at 0.
 */
function talkLiveBeat(PDO $conn, int $analystId, int $seconds): int
{
    $seconds = max(0, min(90, $seconds));
    $conn->prepare('INSERT INTO talk_usage (analyst_id, day, live_seconds) VALUES (?, UTC_DATE(), ?)
                    ON DUPLICATE KEY UPDATE live_seconds = live_seconds + VALUES(live_seconds)')
         ->execute([$analystId, $seconds]);
    return talkLiveSecondsLeft($conn, $analystId);
}

/** The shared tools this person may use, as OpenAI function tools. */
function talkLiveTools(PDO $conn, array $ctx): array
{
    require_once __DIR__ . '/warbot/tools.php';
    require_once __DIR__ . '/mcp/tools.php';
    $out = [];
    foreach (mcpToolsFor($conn, $ctx) as $t) {
        $schema = json_decode(json_encode($t['inputSchema']), true) ?: ['type' => 'object'];
        if (empty($schema['properties'])) $schema['properties'] = new stdClass();
        $out[] = ['type' => 'function', 'name' => $t['name'], 'description' => $t['description'], 'parameters' => $schema];
    }
    return $out;
}

/**
 * The session OpenAI is given - instructions (the same rules as typed Talk) and the tools.
 *
 * @param array $cfg  the voice_ai settings (its model is the gpt-live BACKEND model)
 */
function talkLiveSession(PDO $conn, int $analystId, array $cfg, bool $withTranscription = true): array
{
    require_once __DIR__ . '/mcp/tools.php';
    require_once __DIR__ . '/ai_conversation.php';
    $ctx = mcpPersonContext($conn, $analystId);
    $nameSt = $conn->prepare('SELECT full_name FROM analysts WHERE id = ?');
    $nameSt->execute([$analystId]);
    $prompt = talkSystemPrompt((string)($nameSt->fetchColumn() ?: 'the analyst'), aiConversationLanguage());
    $model = talkLiveModel($conn);
    $tools = talkLiveTools($conn, $ctx);

    if (talkLiveFamily($model) === 'live') {
        return [
            'model'        => $model,
            'instructions' => 'You are the voice of FreeITSM, an IT service desk system, talking with someone who may be driving. '
                            . 'Keep it natural and short. For anything about their tickets, approvals, projects, Knowledge or the service desk, '
                            . 'ask your backend - never guess. ' . 'Speak in ' . aiConversationLanguage() . '.',
            'delegation'   => ['type' => 'responses', 'responses' => [
                'model'        => (string)$cfg['model'],
                'instructions' => $prompt,
                'tools'        => $tools,
                'tool_choice'  => 'auto',
            ]],
        ];
    }
    $session = [
        'type'         => 'realtime',
        'model'        => $model,
        'instructions' => $prompt,
        'audio'        => ['output' => ['voice' => talkLiveVoice($conn)], 'input' => ['turn_detection' => ['type' => 'semantic_vad']]],
        'tools'        => $tools,
        'tool_choice'  => 'auto',
    ];
    // What the person said, written into the transcript on the page.
    if ($withTranscription) $session['audio']['input']['transcription'] = ['model' => 'gpt-4o-mini-transcribe'];
    return $session;
}

/**
 * Connect a call: the browser's SDP offer in, OpenAI's SDP answer out. The key and the session
 * stay on this server.
 *
 * @param string $base  OpenAI's address - only tests pass another (a ZZ fake)
 * @return array ['sdp' => answer, 'family' => 'realtime'|'live', 'seconds_left' => int]
 */
function talkLiveConnect(PDO $conn, int $analystId, string $offerSdp, string $base = TALK_LIVE_OPENAI): array
{
    /* The AI activity log (includes/ai_activity.php): one record per live session opened.
       The audio itself goes from the browser to OpenAI, so there is no text to keep; the
       lookups the session makes are recorded where they read tickets (ai_text_reads). */
    require_once __DIR__ . '/ai_activity.php';
    $start = microtime(true);
    $base0 = ['feature' => defined('TALK_NS') ? TALK_NS : 'voice_ai', 'kind' => 'voice', 'provider' => 'openai', 'model' => talkLiveModel($conn)];
    try {
        $r = talkLiveConnectUnlogged($conn, $analystId, $offerSdp, $base);
    } catch (Throwable $e) {
        aiActivityLog($base0 + ['ok' => false, 'error' => $e->getMessage(), 'duration_ms' => (int)((microtime(true) - $start) * 1000)]);
        throw $e;
    }
    aiActivityLog($base0 + ['ok' => true, 'duration_ms' => (int)((microtime(true) - $start) * 1000)]);
    return $r;
}

/** talkLiveConnect() without the activity record. */
function talkLiveConnectUnlogged(PDO $conn, int $analystId, string $offerSdp, string $base = TALK_LIVE_OPENAI): array
{
    require_once __DIR__ . '/service_context.php';
    if (talkMode($conn) !== 'live') throw new ServiceError('validation', 'invalid_field', 'Live voice is not switched on - System -> Talk.');
    if (!str_starts_with(ltrim($offerSdp), 'v=0')) throw new ServiceError('validation', 'invalid_field', 'That is not a call offer.');
    $left = talkLiveSecondsLeft($conn, $analystId);
    if ($left <= 0) throw new ServiceError('validation', 'limit', 'You have used today\'s ' . talkLiveMinutes($conn) . ' minutes of live voice. It resets at midnight UTC - typing still works.');
    $cfg = aiSettingsLoad($conn, TALK_NS);
    if (($cfg['provider'] ?? '') !== 'openai' || (string)($cfg['api_key'] ?? '') === '') {
        throw new ServiceError('validation', 'not_configured', 'Live voice needs an OpenAI key under System -> Talk -> The AI it uses (provider OpenAI).');
    }
    $model = talkLiveModel($conn);
    $family = talkLiveFamily($model);
    $base = rtrim($base, '/');

    if ($family === 'live') {
        [$code, $body] = talkLiveHttp("$base/v1/live/sessions", (string)$cfg['api_key'],
            json_encode(['session' => talkLiveSession($conn, $analystId, $cfg), 'transport' => ['type' => 'webrtc', 'sdp' => $offerSdp]]), 'application/json');
        $data = json_decode($body, true);
        $answer = (string)($data['transport']['sdp'] ?? '');
        if ($code < 200 || $code >= 300 || $answer === '') throw new RuntimeException(talkLiveError($code, $body));
        return ['sdp' => $answer, 'family' => $family, 'seconds_left' => $left];
    }

    $send = function (bool $transcribe) use ($conn, $analystId, $cfg, $base, $offerSdp) {
        $fields = ['sdp' => $offerSdp, 'session' => json_encode(talkLiveSession($conn, $analystId, $cfg, $transcribe))];
        return talkLiveHttp("$base/v1/realtime/calls", (string)$cfg['api_key'], $fields, null);
    };
    [$code, $body] = $send(true);
    // Writing out what the person said is a nicety: if OpenAI refuses its settings, connect without it.
    if ($code === 400 && stripos($body, 'transcription') !== false) [$code, $body] = $send(false);
    if ($code < 200 || $code >= 300 || !str_starts_with(ltrim($body), 'v=0')) throw new RuntimeException(talkLiveError($code, $body));
    return ['sdp' => $body, 'family' => $family, 'seconds_left' => $left];
}

/** One POST to OpenAI - JSON (string body) or multipart (array). Returns [code, body]. Never retried: an offer is single-use. */
function talkLiveHttp(string $url, string $apiKey, $body, ?string $contentType): array
{
    $ch = curl_init($url);
    $headers = ['Authorization: Bearer ' . $apiKey];
    if ($contentType) $headers[] = 'Content-Type: ' . $contentType;
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
    ]);
    if (function_exists('sslApplyCurl')) sslApplyCurl($ch);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($resp === false) throw new RuntimeException('Could not reach OpenAI: ' . curl_error($ch));
    return [$code, (string)$resp];
}

/** OpenAI's own words for a refusal, for the person and the administrator. */
function talkLiveError(int $code, string $body): string
{
    $d = json_decode($body, true);
    $msg = $d['error']['message'] ?? (is_string($d['error'] ?? null) ? $d['error'] : trim(mb_substr(strip_tags($body), 0, 200)));
    // TRAP: OpenAI repeats part of a wrong key ("sk-ab12****0a60") - never pass that to the page.
    $msg = preg_replace('/\b(?:sk|rk|ek)-[A-Za-z0-9_*-]{4,}/', '[the key]', (string)$msg);
    return 'OpenAI refused the call' . ($msg !== '' ? ': ' . $msg : '') . " (HTTP $code).";
}

/**
 * Run a tool the live model asked for, as the signed-in person - the same gate as everywhere
 * (mcpRunTool() checks the tool is one they may use). $arguments is the model's JSON string.
 */
function talkLiveRunTool(PDO $conn, int $analystId, string $name, string $arguments): string
{
    require_once __DIR__ . '/warbot/tools.php';
    require_once __DIR__ . '/mcp/tools.php';
    $args = json_decode($arguments, true);
    if (!is_array($args)) $args = [];
    $r = mcpRunTool($conn, mcpPersonContext($conn, $analystId), $name, $args);
    return $r === null ? 'That tool is not available to you.' : $r[0];
}
