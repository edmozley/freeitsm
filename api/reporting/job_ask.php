<?php
/**
 * API: a background job run's Problems panel and Ask AI (Job-Logs-Design, point 4).
 *
 * @input view  GET: problems - the run's digest for the panel on the log viewer: its failed
 *     sources, failed items, lines per level and every distinct error and warning, worked out
 *     in code (no AI), plus whether Ask AI is set up and whether this person may write articles
 * @input id  GET: the run
 * @input run, question  POST JSON: Ask AI about the run - question is optional
 * @output JSON {success, ...}
 *
 * Who may use it: whoever may see job health (jobHealthMayView() - an administrator, or the
 * "View background job health" permission and every company), as the log viewer itself.
 * CSRF: the central guard (includes/request_guard.php) checks every POST.
 *
 * @wiki Background-Jobs-Developer-Guide
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/i18n.php';
require_once '../../includes/job_ask.php';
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
    if (!jobHealthMayView($conn, $analystId)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => t('reporting.jobs.no_permission'), 'code' => 'forbidden']);
        exit;
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $in = json_decode(file_get_contents('php://input'), true) ?: [];
        $res = jobAsk($conn, $analystId, (int)($in['run'] ?? 0), (string)($in['question'] ?? ''));
        echo json_encode(['success' => true] + $res);
        exit;
    }

    if (($_GET['view'] ?? '') === 'problems') {
        $d = jobRunDigest($conn, (int)($_GET['id'] ?? 0));
        if (!$d) throw new InvalidArgumentException('Run not found.');
        echo json_encode(['success' => true,
            'run' => ['id' => (int)$d['run']['id'], 'job_key' => $d['run']['job_key'], 'job_name' => $d['run']['job_name'], 'outcome' => $d['run']['outcome']],
            'sources' => $d['sources'], 'details' => $d['details'],
            'log' => ['exists' => $d['log']['exists'], 'lines' => $d['log']['lines'], 'levels' => $d['log']['levels'],
                      'groups' => $d['log']['groups'], 'groups_total' => $d['log']['groups_total'] ?? 0, 'cut' => $d['log']['cut']],
            'ask_ready' => jobAskReady($conn),
            'can_write' => analystCanAccessModule($conn, $analystId, 'knowledge'),
        ]);
        exit;
    }
    throw new InvalidArgumentException('Unknown view.');
} catch (ServiceError $e) {
    http_response_code($e->kind === 'forbidden' ? 403 : ($e->kind === 'not_found' ? 404 : 400));
    echo json_encode(['success' => false, 'error' => $e->getMessage(), 'code' => $e->errorCode]);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    // An AI provider that failed (a wrong key, a model that does not exist) says so in its own words.
    error_log('job_ask: ' . $e->getMessage());
    http_response_code(502);
    echo json_encode(['success' => false, 'error' => t('reporting.ask.failed', ['why' => mb_substr($e->getMessage(), 0, 300)])]);
}
