<?php
/**
 * System -> Talk (voice assistant stage 2; includes/talk.php): the install-wide switch, who
 * has it, speech input, the daily limit - and what it has been used for. The AI itself is set
 * up with the shared AI panel (namespace voice_ai, api/system/ai/save_settings.php, key encrypted).
 *
 * GET  -> {enabled, speech_input, daily_limit, ai_ready, analysts: [{id, name, username, on,
 *          today, last30}], reads: [{when, door, key_name, analyst, ticket, level}]}
 * POST {"action": "save", "enabled": bool, "speech_input": bool, "daily_limit": int, "analysts": [ids],
 *       "mode": "chain"|"live", "live_model", "live_voice", "live_minutes"}  (stage 2b)
 *      Saves the switch, the settings and exactly who has it (every active analyst not listed
 *      is turned off).
 *
 * Administrators only, like every System endpoint.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/admin_api_guard.php';
require_once '../../includes/functions.php';
require_once '../../includes/talk_live.php';

header('Content-Type: application/json');

function talkAdminState(PDO $conn): array
{
    $analysts = $conn->query("SELECT a.id, a.full_name, a.username, a.talk_access,
                                     COALESCE((SELECT questions FROM talk_usage u WHERE u.analyst_id = a.id AND u.day = UTC_DATE()), 0) AS today,
                                     COALESCE((SELECT SUM(questions) FROM talk_usage u WHERE u.analyst_id = a.id AND u.day > UTC_DATE() - INTERVAL 30 DAY), 0) AS last30,
                                     COALESCE((SELECT SUM(live_seconds) FROM talk_usage u WHERE u.analyst_id = a.id AND u.day > UTC_DATE() - INTERVAL 30 DAY), 0) AS live30
                                FROM analysts a WHERE COALESCE(a.is_active, 1) = 1 ORDER BY a.full_name, a.username")->fetchAll(PDO::FETCH_ASSOC);
    // The record every door keeps of the tickets whose text it read for an AI - Talk and MCP keys alike.
    $reads = [];
    try {
        $reads = $conn->query("SELECT r.created_datetime, r.door, r.level, k.name AS key_name, a.full_name AS analyst, t.ticket_number
                                 FROM ai_text_reads r
                            LEFT JOIN api_keys k ON k.id = r.api_key_id
                            LEFT JOIN analysts a ON a.id = r.analyst_id
                            LEFT JOIN tickets t ON t.id = r.ticket_id
                             ORDER BY r.id DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { /* before Database Verification */ }
    return [
        'success'      => true,
        'enabled'      => talkEnabled($conn),
        'speech_input' => talkSpeechInput($conn),
        'daily_limit'  => talkDailyLimit($conn),
        'ai_ready'     => talkAiConfig($conn) !== null,
        // Stage 2b - live voice.
        'mode'         => talkMode($conn),
        'live_model'   => talkLiveModel($conn),
        'live_models'  => array_keys(talkLiveModels()),
        'live_voice'   => talkLiveVoice($conn),
        'live_voices'  => talkLiveVoices(),
        'live_minutes' => talkLiveMinutes($conn),
        'analysts'     => array_map(fn($a) => ['id' => (int)$a['id'], 'name' => (string)$a['full_name'], 'username' => (string)$a['username'],
                              'on' => (bool)$a['talk_access'], 'today' => (int)$a['today'], 'last30' => (int)$a['last30'],
                              'live_minutes30' => (int)ceil((int)$a['live30'] / 60)], $analysts),
        'reads'        => array_map(fn($r) => ['when' => $r['created_datetime'], 'door' => $r['door'], 'level' => $r['level'],
                              'key_name' => $r['key_name'], 'analyst' => $r['analyst'], 'ticket' => $r['ticket_number']], $reads),
    ];
}

try {
    $conn = connectToDatabase();
    if (!talkReady($conn)) {
        echo json_encode(['success' => false, 'not_ready' => true, 'error' => 'Run Database Verification first (System -> Database Verification).']);
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrfRequireWriteMethod();
        $in = json_decode(file_get_contents('php://input'), true) ?: [];
        if (($in['action'] ?? '') !== 'save') throw new InvalidArgumentException('Unknown action.');
        $set = $conn->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
        $set->execute(['talk_enabled', !empty($in['enabled']) ? '1' : '0']);
        $set->execute(['talk_speech_input', !empty($in['speech_input']) ? '1' : '0']);
        $set->execute(['talk_daily_limit', (string)max(1, min(10000, (int)($in['daily_limit'] ?? 100)))]);
        // Stage 2b: only values from the lists - never a typed model name reaching OpenAI unchecked.
        $set->execute(['talk_mode', ($in['mode'] ?? '') === 'live' ? 'live' : 'chain']);
        if (isset(talkLiveModels()[$in['live_model'] ?? ''])) $set->execute(['talk_live_model', (string)$in['live_model']]);
        if (in_array($in['live_voice'] ?? '', talkLiveVoices(), true)) $set->execute(['talk_live_voice', (string)$in['live_voice']]);
        $set->execute(['talk_live_minutes', (string)max(1, min(1440, (int)($in['live_minutes'] ?? 30)))]);
        $ids = array_values(array_filter(array_map('intval', (array)($in['analysts'] ?? [])), fn($i) => $i > 0));
        $conn->beginTransaction();
        $conn->exec('UPDATE analysts SET talk_access = 0 WHERE talk_access = 1');
        if ($ids) {
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $conn->prepare("UPDATE analysts SET talk_access = 1 WHERE id IN ($ph) AND COALESCE(is_active, 1) = 1")->execute($ids);
        }
        $conn->commit();
    }
    echo json_encode(talkAdminState($conn));
} catch (Throwable $e) {
    if (isset($conn) && $conn->inTransaction()) $conn->rollBack();
    error_log('[system/talk] ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => $e instanceof InvalidArgumentException ? $e->getMessage() : 'Something went wrong.']);
}
