<?php
/**
 * The AI activity log (Enterprise readiness roadmap, item 4; decided with Ed 21 Dec 2026).
 *
 * One row for every call FreeITSM makes to an AI provider, whatever feature made it:
 * the feature, provider, model, outcome, tokens, duration, who it was for, which record
 * it was about and the page it came from. System -> AI activity shows it.
 *
 * WHAT IS RECORDED IS METADATA. The prompt and the answer can carry personal data from
 * tickets, so they are kept only when an administrator switches on "Keep prompts and
 * responses" (ai_activity_text_days > 0, off by default), in their own table, purged
 * after that many days, and readable only by the analysts named in
 * ai_activity_text_readers - every reading of the text is itself written to system_logs.
 *
 * Optionally (ai_activity_file, off by default) each row is also written as one JSON line
 * to logs/ai-activity/ai-activity-YYYY-MM-DD.jsonl, for a SIEM agent to collect. Metadata
 * only, whatever the text setting.
 *
 * The hooks: aiProviderChat(), aiProviderChatTools() (includes/ai_provider.php),
 * rfpAiCall() and rfpAiCallAnthropicStreaming() (includes/rfp_ai.php), aiEmbedBatch()
 * (includes/ai_embeddings.php) and talkLiveConnect() (includes/talk_live.php) - every
 * route by which text leaves for an AI provider.
 *
 * TRAP: recording must never break the AI call. Everything here catches its own errors,
 * and it writes through its OWN connection so a caller's rolled-back transaction cannot
 * take the audit row with it.
 */

const AI_ACTIVITY_DEFAULTS = [
    'ai_activity_keep_days'    => '365',   // metadata kept this many days (0 = for ever)
    'ai_activity_text_days'    => '0',     // prompts and responses: 0 = not kept (default)
    'ai_activity_text_readers' => '',      // JSON list of analyst ids who may read the text
    'ai_activity_file'         => '0',     // 1 = also write JSON lines for a SIEM
];
const AI_ACTIVITY_KEEP_CHOICES = [30, 90, 180, 365, 730, 1825, 0];
const AI_ACTIVITY_TEXT_CHOICES = [0, 7, 30, 90, 365];
/** Stored text is cut to this many characters per side - a guard, not a design limit. */
const AI_ACTIVITY_TEXT_MAX = 200000;

/** Its own connection (see the TRAP above), made once per request; null when there is no database to reach. */
function aiActivityConn(): ?PDO
{
    static $conn = false;
    if ($conn !== false) return $conn;
    $conn = null;
    try {
        if (function_exists('connectToDatabase') && defined('DB_SERVER')) $conn = connectToDatabase();
    } catch (Throwable $e) {
        error_log('[ai_activity] no connection: ' . $e->getMessage());
    }
    return $conn;
}

/** Both tables exist (Database Verification has run since this release). */
function aiActivityReady(PDO $conn): bool
{
    static $ok = null;
    if ($ok !== null) return $ok;
    try { $conn->query('SELECT id FROM ai_activity_log LIMIT 0'); $conn->query('SELECT log_id FROM ai_activity_text LIMIT 0'); return $ok = true; }
    catch (Throwable $e) { return $ok = false; }
}

/** The settings with their defaults. */
function aiActivitySettings(PDO $conn): array
{
    $s = AI_ACTIVITY_DEFAULTS;
    try {
        $in = implode(',', array_fill(0, count($s), '?'));
        $st = $conn->prepare("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ($in)");
        $st->execute(array_keys($s));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $s[$r['setting_key']] = (string)$r['setting_value'];
    } catch (Throwable $e) { /* defaults: nothing kept, no file */ }
    return $s;
}

/** The analyst ids allowed to read stored prompts and responses. */
function aiActivityTextReaders(array $settings): array
{
    $ids = json_decode((string)($settings['ai_activity_text_readers'] ?? ''), true);
    return is_array($ids) ? array_values(array_unique(array_filter(array_map('intval', $ids), fn($i) => $i > 0))) : [];
}

/**
 * The feature the next calls belong to, when the caller's settings do not say. Set by
 * aiSettingsLoad() - the streaming path is handed a settings copy without the name.
 */
function aiActivityFeature(?string $set = null): ?string
{
    static $ns = null;
    if ($set !== null) $ns = $set;
    return $ns;
}

/**
 * The record the next AI calls are about - a caller that knows says so before calling:
 * aiActivityRecordContext('ticket', 1234). Cleared with (null, null).
 */
function aiActivityRecordContext(?string $type = null, ?int $id = null, bool $read = false): ?array
{
    static $ctx = null;
    if (!$read) $ctx = ($type !== null && $id) ? ['type' => substr($type, 0, 40), 'id' => $id] : null;
    return $ctx;
}

/** Who the call was for: an analyst, a portal user, an API/MCP key, or the system (a background job). */
function aiActivityActor(): array
{
    if (!empty($GLOBALS['FREEITSM_API_KEY']['id'])) return ['api_key', (int)$GLOBALS['FREEITSM_API_KEY']['id']];
    if (session_status() !== PHP_SESSION_NONE || isset($_SESSION)) {
        if (!empty($_SESSION['analyst_id'])) return ['analyst', (int)$_SESSION['analyst_id']];
        if (!empty($_SESSION['ss_user_id'])) return ['portal', (int)$_SESSION['ss_user_id']];
    }
    return ['system', null];
}

/** The page or script the call came from, relative to the install. */
function aiActivityEndpoint(): string
{
    if (PHP_SAPI === 'cli') return 'cli:' . basename((string)($_SERVER['argv'][0] ?? $_SERVER['SCRIPT_NAME'] ?? 'php'));
    $root = str_replace('\\', '/', dirname(__DIR__));
    $file = str_replace('\\', '/', (string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
    if ($file !== '' && str_starts_with($file, $root)) return ltrim(substr($file, strlen($root)), '/');
    return (string)($_SERVER['SCRIPT_NAME'] ?? '');
}

/**
 * Record one AI call. Never throws.
 *
 * @param array $e  feature, kind (chat|tools|stream|embedding|voice), provider, model, ok (bool),
 *                  error, tokens_in, tokens_out, duration_ms, items (embeddings: how many texts),
 *                  prompt, response (only stored when the text setting is on)
 */
function aiActivityLog(array $e): void
{
    static $busy = false;
    if ($busy) return;   // never record the recording
    $busy = true;
    try {
        $conn = aiActivityConn();
        if (!$conn || !aiActivityReady($conn)) return;
        $s = aiActivitySettings($conn);
        [$actorType, $actorId] = aiActivityActor();
        $ctx = aiActivityRecordContext(null, null, true);
        $row = [
            'feature'     => substr((string)($e['feature'] ?? aiActivityFeature() ?? 'unknown'), 0, 40),
            'kind'        => substr((string)($e['kind'] ?? 'chat'), 0, 12),
            'provider'    => substr((string)($e['provider'] ?? ''), 0, 30),
            'model'       => substr((string)($e['model'] ?? ''), 0, 120),
            'outcome'     => !empty($e['ok']) ? 'ok' : 'error',
            'error'       => isset($e['error']) && $e['error'] !== '' ? mb_substr((string)$e['error'], 0, 500) : null,
            'tokens_in'   => isset($e['tokens_in']) ? (int)$e['tokens_in'] : null,
            'tokens_out'  => isset($e['tokens_out']) ? (int)$e['tokens_out'] : null,
            'duration_ms' => isset($e['duration_ms']) ? (int)$e['duration_ms'] : null,
            'items'       => isset($e['items']) ? (int)$e['items'] : null,
            'actor_type'  => $actorType,
            'actor_id'    => $actorId,
            'record_type' => $ctx['type'] ?? null,
            'record_id'   => $ctx['id'] ?? null,
            'endpoint'    => substr(aiActivityEndpoint(), 0, 190),
            'ip_address'  => PHP_SAPI === 'cli' ? null : substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
        ];
        $cols = array_keys($row);
        $conn->prepare('INSERT INTO ai_activity_log (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')
             ->execute(array_values($row));
        $id = (int)$conn->lastInsertId();

        $textOn = (int)$s['ai_activity_text_days'] > 0;
        if ($textOn && (isset($e['prompt']) || isset($e['response']))) {
            $conn->prepare('INSERT INTO ai_activity_text (log_id, prompt, response) VALUES (?, ?, ?)')
                 ->execute([$id, mb_substr((string)($e['prompt'] ?? ''), 0, AI_ACTIVITY_TEXT_MAX), mb_substr((string)($e['response'] ?? ''), 0, AI_ACTIVITY_TEXT_MAX)]);
        }
        if ($s['ai_activity_file'] === '1') aiActivityWriteFile(['id' => $id, 'time' => gmdate('Y-m-d\TH:i:s\Z')] + $row);
    } catch (Throwable $ex) {
        error_log('[ai_activity] not recorded: ' . $ex->getMessage());
    } finally {
        $busy = false;
    }
}

/** The folder the optional JSON-lines files go in: the install's protected logs folder. */
function aiActivityFileDir(): string
{
    require_once __DIR__ . '/job_log.php';
    return JobLog::dir() . '/ai-activity';
}

/** Append one JSON line for a SIEM agent - metadata only. */
function aiActivityWriteFile(array $row): void
{
    require_once __DIR__ . '/app_logs.php';
    $dir = aiActivityFileDir();
    if (!is_dir($dir)) { @mkdir($dir, 0775, true); appLogProtect($dir); }
    @file_put_contents($dir . '/ai-activity-' . gmdate('Y-m-d') . '.jsonl', json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
}

/** A prompt as text, for the optional store: the system prompt, earlier turns and the user's message. */
function aiActivityPromptText(array $opts): string
{
    $parts = [];
    if (!empty($opts['system'])) $parts[] = "[system]\n" . (string)$opts['system'];
    foreach ((array)($opts['history'] ?? []) as $h) {
        if (is_array($h)) $parts[] = '[' . ($h['role'] ?? '?') . "]\n" . (is_string($h['content'] ?? null) ? $h['content'] : json_encode($h['content'] ?? ''));
    }
    if (isset($opts['user'])) $parts[] = "[user]\n" . (is_string($opts['user']) ? $opts['user'] : json_encode($opts['user']));
    if (isset($opts['messages']) && is_array($opts['messages'])) $parts[] = "[messages]\n" . json_encode($opts['messages'], JSON_UNESCAPED_UNICODE);
    return implode("\n\n", $parts);
}

/**
 * The daily tidy (job ai_activity_tidy): metadata older than ai_activity_keep_days,
 * stored text older than ai_activity_text_days - all stored text when that is 0, so
 * switching it off empties the store at the next run - and JSON-line files older than
 * the metadata.
 *
 * @return array{rows:int, texts:int, files:int}
 */
function aiActivityTidy(PDO $conn): array
{
    $out = ['rows' => 0, 'texts' => 0, 'files' => 0];
    if (!aiActivityReady($conn)) return $out;
    $s = aiActivitySettings($conn);
    $textDays = max(0, (int)$s['ai_activity_text_days']);
    if ($textDays === 0) {
        $out['texts'] = $conn->exec('DELETE FROM ai_activity_text');
    } else {
        $st = $conn->prepare('DELETE t FROM ai_activity_text t JOIN ai_activity_log l ON l.id = t.log_id WHERE l.created_datetime < UTC_TIMESTAMP() - INTERVAL ? DAY');
        $st->execute([$textDays]);
        $out['texts'] = $st->rowCount();
    }
    $keep = max(0, (int)$s['ai_activity_keep_days']);
    if ($keep > 0) {
        $conn->prepare('DELETE t FROM ai_activity_text t JOIN ai_activity_log l ON l.id = t.log_id WHERE l.created_datetime < UTC_TIMESTAMP() - INTERVAL ? DAY')->execute([$keep]);
        $st = $conn->prepare('DELETE FROM ai_activity_log WHERE created_datetime < UTC_TIMESTAMP() - INTERVAL ? DAY');
        $st->execute([$keep]);
        $out['rows'] = $st->rowCount();
        foreach (glob(aiActivityFileDir() . '/ai-activity-*.jsonl') ?: [] as $f) {
            if (preg_match('/ai-activity-(\d{4}-\d{2}-\d{2})\.jsonl$/', $f, $m) && $m[1] < gmdate('Y-m-d', time() - $keep * 86400) && @unlink($f)) $out['files']++;
        }
    }
    return $out;
}
