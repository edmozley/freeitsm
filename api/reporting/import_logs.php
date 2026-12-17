<?php
/**
 * Verbose import logs - the API behind Reporting -> Logs -> Imports and its switch on
 * Reporting -> Settings (GH #557). See includes/import_log.php for what is logged and why.
 *
 *   GET  ?view=settings              the switch and how many days runs are kept
 *   POST {action: 'settings', on, keep_days}
 *   GET  ?view=list&limit=&offset=   the runs, newest first, with who ran them and for which company
 *   GET  ?view=run&id=N              one run and every line
 *
 * Who: administrators only - the same people who can run the imports (importLogMayView()).
 * The log holds what the files said, emails included.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/i18n.php';
require_once '../../includes/import_log.php';
I18n::initFromSession();

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
$analystId = (int)$_SESSION['analyst_id'];

try {
    $conn = connectToDatabase();
    requireModuleAccessJson('reporting');
    if (!importLogMayView($conn, $analystId)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => t('reporting.imports.no_permission'), 'code' => 'forbidden']);
        exit;
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $view = (string)($_GET['view'] ?? 'list');

    if ($method === 'POST') {
        $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
        if (($in['action'] ?? '') !== 'settings') throw new InvalidArgumentException('Unknown action.');
        $days = (int)($in['keep_days'] ?? IMPORT_LOG_DEFAULT_KEEP_DAYS);
        if ($days < 1 || $days > 3650) {
            echo json_encode(['success' => false, 'error' => t('reporting.imports.bad_days')]);
            exit;
        }
        $put = $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)
                               ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        $put->execute(['import_log_verbose', !empty($in['on']) ? '1' : '0']);
        $put->execute(['import_log_keep_days', (string)$days]);
        echo json_encode(['success' => true]);
        exit;
    }

    if ($view === 'settings') {
        $s = importLogSettings($conn);
        $count = 0;
        if (importLogReady($conn)) $count = (int)$conn->query('SELECT COUNT(*) FROM import_logs')->fetchColumn();
        echo json_encode(['success' => true, 'on' => $s['on'], 'keep_days' => $s['keep_days'], 'runs' => $count, 'ready' => importLogReady($conn)]);
        exit;
    }

    if (!importLogReady($conn)) {
        // Before Database Verification has created the tables: an empty log, and why.
        echo json_encode(['success' => true, 'runs' => [], 'total' => 0, 'ready' => false, 'on' => false]);
        exit;
    }

    if ($view === 'list') {
        $limit = max(1, min(200, (int)($_GET['limit'] ?? 50)));
        $offset = max(0, (int)($_GET['offset'] ?? 0));
        $total = (int)$conn->query('SELECT COUNT(*) FROM import_logs')->fetchColumn();
        $st = $conn->prepare("SELECT l.id, l.kind, l.mode, l.outcome, l.started_datetime, l.duration_ms, l.file_name, l.file_size,
                                     l.file_modified, l.file_sha256, l.row_count, l.counts_json, l.summary,
                                     a.full_name AS analyst_name, t.name AS company_name
                                FROM import_logs l
                                LEFT JOIN analysts a ON a.id = l.analyst_id
                                LEFT JOIN tenants t ON t.id = l.tenant_id
                               ORDER BY l.started_datetime DESC, l.id DESC
                               LIMIT $limit OFFSET $offset");
        $st->execute();
        $runs = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($runs as &$r) { $r['counts'] = $r['counts_json'] ? json_decode($r['counts_json'], true) : null; unset($r['counts_json']); }
        echo json_encode(['success' => true, 'runs' => $runs, 'total' => $total, 'ready' => true, 'on' => importLogSettings($conn)['on']]);
        exit;
    }

    if ($view === 'run') {
        $id = (int)($_GET['id'] ?? 0);
        $st = $conn->prepare("SELECT l.*, a.full_name AS analyst_name, t.name AS company_name
                                FROM import_logs l
                                LEFT JOIN analysts a ON a.id = l.analyst_id
                                LEFT JOIN tenants t ON t.id = l.tenant_id
                               WHERE l.id = ?");
        $st->execute([$id]);
        $run = $st->fetch(PDO::FETCH_ASSOC);
        if (!$run) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => t('reporting.imports.not_found')]);
            exit;
        }
        $run['counts'] = $run['counts_json'] ? json_decode($run['counts_json'], true) : null;
        unset($run['counts_json']);
        $ln = $conn->prepare('SELECT seq, step, outcome, line_no, message, detail_json, at_ms FROM import_log_lines WHERE log_id = ? ORDER BY seq');
        $ln->execute([$id]);
        $lines = $ln->fetchAll(PDO::FETCH_ASSOC);
        foreach ($lines as &$l) { $l['detail'] = $l['detail_json'] ? json_decode($l['detail_json'], true) : null; unset($l['detail_json']); }
        echo json_encode(['success' => true, 'run' => $run, 'lines' => $lines]);
        exit;
    }

    throw new InvalidArgumentException('Unknown view.');
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('import_logs: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => t('reporting.imports.load_failed')]);
}
