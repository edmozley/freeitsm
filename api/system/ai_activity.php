<?php
/**
 * System -> AI activity (includes/ai_activity.php): the log of every call FreeITSM made to
 * an AI provider, its settings, and - for the named readers only - stored prompts.
 *
 * GET  ?action=list&feature=&outcome=&kind=&actor=&from=&to=&page=   rows, totals and names
 * GET  ?action=export&(same filters)                                  CSV of the filtered rows (up to 50,000)
 * GET  ?action=settings                                               settings, analysts, whether you may read text
 * POST {"action":"save_settings", keep_days, text_days, file, readers:[ids]}
 * GET  ?action=text&id=N                                              a call's stored prompt and response
 *
 * Administrators only, like every System endpoint. Reading stored text needs MORE: the
 * analyst must be named in "Who may read them" - an administrator is not enough - and every
 * reading is written to system_logs ('ai_activity_text_read'). Settings changes are logged
 * too ('ai_activity_settings').
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/admin_api_guard.php';
require_once '../../includes/functions.php';
require_once '../../includes/i18n.php';
require_once '../../includes/ai_settings.php';
require_once '../../includes/ai_activity.php';
I18n::initFromSession();

$action = (string)($_GET['action'] ?? ($_SERVER['REQUEST_METHOD'] === 'POST' ? 'save_settings' : 'list'));
if ($action !== 'export') header('Content-Type: application/json');

/** The WHERE clause and parameters for the filters in the query string. */
function aiActFilters(): array
{
    $w = ['1=1']; $p = [];
    $feature = (string)($_GET['feature'] ?? '');
    if ($feature !== '' && preg_match('/^[a-z0-9_]{1,40}$/', $feature)) { $w[] = 'l.feature = ?'; $p[] = $feature; }
    $outcome = (string)($_GET['outcome'] ?? '');
    if (in_array($outcome, ['ok', 'error'], true)) { $w[] = 'l.outcome = ?'; $p[] = $outcome; }
    $kind = (string)($_GET['kind'] ?? '');
    if (in_array($kind, ['chat', 'tools', 'stream', 'embedding', 'voice'], true)) { $w[] = 'l.kind = ?'; $p[] = $kind; }
    $actor = (string)($_GET['actor'] ?? '');
    if (preg_match('/^(analyst|portal|api_key):(\d{1,10})$/', $actor, $m)) { $w[] = 'l.actor_type = ? AND l.actor_id = ?'; $p[] = $m[1]; $p[] = (int)$m[2]; }
    elseif ($actor === 'system') { $w[] = "l.actor_type = 'system'"; }
    foreach (['from' => '>=', 'to' => '<'] as $k => $op) {
        $d = (string)($_GET[$k] ?? '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
            $w[] = "l.created_datetime $op ?";
            $p[] = $k === 'to' ? date('Y-m-d', strtotime($d . ' +1 day')) . ' 00:00:00' : $d . ' 00:00:00';
        }
    }
    return [implode(' AND ', $w), $p];
}

/** A feature's name for people: the translated one, else the name on its settings page. */
function aiActFeatureLabel(string $ns): string
{
    $key = 'system.ai_activity.features.' . $ns;
    $t = t($key);
    if ($t !== $key) return $t;
    $reg = aiSettingsRegistry();
    return isset($reg[$ns]['label']) ? $reg[$ns]['label'] : $ns;
}

/** The rows with who they were for, as names. */
function aiActRows(PDO $conn, string $where, array $params, int $limit, int $offset): array
{
    $sql = "SELECT l.*, a.full_name AS analyst_name, u.display_name AS portal_name, k.name AS key_name,
                   (SELECT 1 FROM ai_activity_text t WHERE t.log_id = l.id) AS has_text
            FROM ai_activity_log l
            LEFT JOIN analysts a ON l.actor_type = 'analyst' AND a.id = l.actor_id
            LEFT JOIN users u ON l.actor_type = 'portal' AND u.id = l.actor_id
            LEFT JOIN api_keys k ON l.actor_type = 'api_key' AND k.id = l.actor_id
            WHERE $where ORDER BY l.id DESC LIMIT " . (int)$limit . ' OFFSET ' . (int)$offset;
    $st = $conn->prepare($sql);
    $st->execute($params);
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $who = $r['actor_type'] === 'analyst' ? ($r['analyst_name'] ?: '#' . $r['actor_id'])
             : ($r['actor_type'] === 'portal' ? ($r['portal_name'] ?: '#' . $r['actor_id'])
             : ($r['actor_type'] === 'api_key' ? ($r['key_name'] ?: '#' . $r['actor_id']) : ''));
        $rows[] = [
            'id' => (int)$r['id'], 'when' => $r['created_datetime'], 'feature' => $r['feature'], 'feature_label' => aiActFeatureLabel($r['feature']),
            'kind' => $r['kind'], 'provider' => $r['provider'], 'model' => $r['model'], 'outcome' => $r['outcome'], 'error' => $r['error'],
            'tokens_in' => $r['tokens_in'] !== null ? (int)$r['tokens_in'] : null, 'tokens_out' => $r['tokens_out'] !== null ? (int)$r['tokens_out'] : null,
            'duration_ms' => $r['duration_ms'] !== null ? (int)$r['duration_ms'] : null, 'items' => $r['items'] !== null ? (int)$r['items'] : null,
            'actor_type' => $r['actor_type'], 'actor_id' => $r['actor_id'] !== null ? (int)$r['actor_id'] : null, 'who' => $who,
            'record_type' => $r['record_type'], 'record_id' => $r['record_id'] !== null ? (int)$r['record_id'] : null,
            'endpoint' => $r['endpoint'], 'ip' => $r['ip_address'], 'has_text' => !empty($r['has_text']),
        ];
    }
    return $rows;
}

try {
    $conn = connectToDatabase();
    $me = (int)$_SESSION['analyst_id'];
    if (!aiActivityReady($conn)) {
        echo json_encode(['success' => false, 'error' => t('system.ai_activity.not_ready')]);
        exit;
    }
    $settings = aiActivitySettings($conn);
    $readers = aiActivityTextReaders($settings);

    if ($action === 'list') {
        list($where, $params) = aiActFilters();
        $page = max(1, (int)($_GET['page'] ?? 1));
        $per = 50;
        $st = $conn->prepare("SELECT COUNT(*) AS n, SUM(l.outcome = 'error') AS errors, SUM(COALESCE(l.tokens_in,0)) AS tin, SUM(COALESCE(l.tokens_out,0)) AS tout FROM ai_activity_log l WHERE $where");
        $st->execute($params);
        $tot = $st->fetch(PDO::FETCH_ASSOC);
        $features = [];
        foreach ($conn->query('SELECT DISTINCT feature FROM ai_activity_log ORDER BY feature')->fetchAll(PDO::FETCH_COLUMN) as $f) $features[] = ['ns' => $f, 'label' => aiActFeatureLabel($f)];
        $actors = [];
        foreach ($conn->query("SELECT DISTINCT l.actor_type, l.actor_id, a.full_name FROM ai_activity_log l LEFT JOIN analysts a ON l.actor_type = 'analyst' AND a.id = l.actor_id WHERE l.actor_type = 'analyst' ORDER BY a.full_name")->fetchAll(PDO::FETCH_ASSOC) as $a) {
            $actors[] = ['value' => 'analyst:' . (int)$a['actor_id'], 'label' => $a['full_name'] ?: '#' . $a['actor_id']];
        }
        echo json_encode(['success' => true, 'rows' => aiActRows($conn, $where, $params, $per, ($page - 1) * $per),
            'total' => (int)$tot['n'], 'errors' => (int)$tot['errors'], 'tokens_in' => (int)$tot['tin'], 'tokens_out' => (int)$tot['tout'],
            'page' => $page, 'per_page' => $per, 'features' => $features, 'actors' => $actors,
            'can_read_text' => in_array($me, $readers, true), 'text_on' => (int)$settings['ai_activity_text_days'] > 0]);
        exit;
    }

    if ($action === 'export') {
        list($where, $params) = aiActFilters();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="ai-activity-' . gmdate('Y-m-d') . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");   // Excel reads UTF-8 with the byte-order mark
        fputcsv($out, ['id', 'time_utc', 'feature', 'kind', 'provider', 'model', 'outcome', 'error', 'tokens_in', 'tokens_out', 'duration_ms', 'items', 'who_type', 'who', 'record_type', 'record_id', 'page', 'ip_address']);
        foreach (aiActRows($conn, $where, $params, 50000, 0) as $r) {
            $row = [$r['id'], $r['when'], $r['feature'], $r['kind'], $r['provider'], $r['model'], $r['outcome'], $r['error'], $r['tokens_in'], $r['tokens_out'],
                    $r['duration_ms'], $r['items'], $r['actor_type'], $r['who'], $r['record_type'], $r['record_id'], $r['endpoint'], $r['ip']];
            // A cell starting = + - @ would be read by Excel as a formula.
            fputcsv($out, array_map(function ($v) { $v = (string)$v; return ($v !== '' && strpos('=+-@', $v[0]) !== false) ? "'" . $v : $v; }, $row));
        }
        fclose($out);
        exit;
    }

    if ($action === 'settings') {
        $analysts = [];
        foreach ($conn->query('SELECT id, full_name, username FROM analysts WHERE is_active = 1 ORDER BY full_name')->fetchAll(PDO::FETCH_ASSOC) as $a) {
            $analysts[] = ['id' => (int)$a['id'], 'name' => $a['full_name'], 'username' => $a['username'], 'on' => in_array((int)$a['id'], $readers, true)];
        }
        echo json_encode(['success' => true, 'keep_days' => (int)$settings['ai_activity_keep_days'], 'text_days' => (int)$settings['ai_activity_text_days'],
            'file' => $settings['ai_activity_file'] === '1', 'readers' => $readers, 'analysts' => $analysts,
            'keep_choices' => AI_ACTIVITY_KEEP_CHOICES, 'text_choices' => AI_ACTIVITY_TEXT_CHOICES]);
        exit;
    }

    if ($action === 'save_settings') {
        csrfRequireWriteMethod();
        $in = json_decode(file_get_contents('php://input'), true) ?: [];
        $keep = (int)($in['keep_days'] ?? 365);
        $text = (int)($in['text_days'] ?? 0);
        if (!in_array($keep, AI_ACTIVITY_KEEP_CHOICES, true) || !in_array($text, AI_ACTIVITY_TEXT_CHOICES, true)) throw new InvalidArgumentException(t('system.ai_activity.bad_choice'));
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)($in['readers'] ?? [])), function ($i) { return $i > 0; })));
        if ($ids) {   // only analysts that exist
            $st = $conn->prepare('SELECT id FROM analysts WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
            $st->execute($ids);
            $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        }
        $new = ['ai_activity_keep_days' => (string)$keep, 'ai_activity_text_days' => (string)$text,
                'ai_activity_file' => !empty($in['file']) ? '1' : '0', 'ai_activity_text_readers' => json_encode($ids)];
        $up = $conn->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
        foreach ($new as $k => $v) $up->execute([$k, $v]);
        $changes = [];
        foreach ($new as $k => $v) if ((string)$settings[$k] !== $v) $changes[$k] = ['from' => $settings[$k], 'to' => $v];
        if ($changes) {
            $conn->prepare("INSERT INTO system_logs (log_type, analyst_id, details, created_datetime) VALUES ('ai_activity_settings', ?, ?, UTC_TIMESTAMP())")
                 ->execute([$me, json_encode($changes)]);
        }
        echo json_encode(['success' => true, 'changed' => count($changes)]);
        exit;
    }

    if ($action === 'text') {
        $id = (int)($_GET['id'] ?? 0);
        // TRAP: being an administrator is NOT enough to read stored prompts - they can hold
        // personal data from tickets. Only the analysts named in "Who may read them".
        if (!in_array($me, $readers, true)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => t('system.ai_activity.text_not_allowed')]);
            exit;
        }
        $st = $conn->prepare('SELECT prompt, response FROM ai_activity_text WHERE log_id = ?');
        $st->execute([$id]);
        $t = $st->fetch(PDO::FETCH_ASSOC);
        if (!$t) { echo json_encode(['success' => false, 'error' => t('system.ai_activity.text_gone')]); exit; }
        $conn->prepare("INSERT INTO system_logs (log_type, analyst_id, details, created_datetime) VALUES ('ai_activity_text_read', ?, ?, UTC_TIMESTAMP())")
             ->execute([$me, json_encode(['log_id' => $id])]);
        echo json_encode(['success' => true, 'prompt' => $t['prompt'], 'response' => $t['response']]);
        exit;
    }

    throw new InvalidArgumentException('Unknown action.');
} catch (Throwable $e) {
    error_log('[system/ai_activity] ' . $e->getMessage());
    if ($action === 'export') { http_response_code(500); echo 'Export failed.'; exit; }
    echo json_encode(['success' => false, 'error' => $e instanceof InvalidArgumentException ? $e->getMessage() : t('system.ai_activity.failed')]);
}
