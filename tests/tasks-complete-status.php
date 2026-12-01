<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * GH #495: one-click "complete" - Mark complete, the Work view's Complete button and a
 * subtask's tick box - took the FIRST closed status in display order, so sorting Cancelled
 * above Done made them cancel tasks. Tasks -> Settings -> Statuses -> "Completing a task
 * sets" now decides; unset, it is the first closed status, as before.
 *
 *   FREEITSM_TEST_DATABASE=<test db> php tests/tasks-complete-status.php
 *
 * Checks TasksService::completeStatusId() and the is_completion flag the pages read from
 * get_task_statuses.php. The setting and the status order are put back in `finally`.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/tasks.php';

$pass = 0; $fail = 0;
/** Records and prints one PASS or FAIL line. */
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail ? "  <- {$detail}" : '') . "\n"; }
}

$conn = connectToDatabase();
if (!$expected = getenv('FREEITSM_TEST_DATABASE')) { echo "Set FREEITSM_TEST_DATABASE.\n"; exit(1); }
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "Wrong database.\n"; exit(1); }
// TRAP: print first, so get_task_statuses.php's session_start() cannot replace $_SESSION.
echo "Tasks: the status completing sets (GH #495)\n";

$closed = $conn->query("SELECT id, display_order FROM task_statuses WHERE is_closed = 1 AND is_active = 1 ORDER BY display_order, id")->fetchAll(PDO::FETCH_ASSOC);
$open = (int)$conn->query("SELECT id FROM task_statuses WHERE is_closed = 0 AND is_active = 1 ORDER BY display_order LIMIT 1")->fetchColumn();
if (count($closed) < 2) { echo "  SKIP  needs two active closed statuses\n"; exit(0); }
[$first, $second] = [(int)$closed[0]['id'], (int)$closed[1]['id']];

$saved = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'tasks_complete_status_id'")->fetchColumn();
$set = function (string $v) use ($conn) {
    $conn->prepare("DELETE FROM system_settings WHERE setting_key = 'tasks_complete_status_id'")->execute();
    $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('tasks_complete_status_id', ?)")->execute([$v]);
};
$flagged = function () {
    $_SESSION = ['analyst_id' => (int)$GLOBALS['conn']->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn()];
    $cwd = getcwd();
    set_error_handler(fn($no, $msg) => stripos($msg, 'session') !== false || stripos($msg, 'headers already sent') !== false);
    ob_start();
    try { chdir(__DIR__ . '/../api/tasks'); include __DIR__ . '/../api/tasks/get_task_statuses.php'; }
    finally { $raw = (string)ob_get_clean(); chdir($cwd); restore_error_handler(); }
    $d = json_decode(trim($raw), true);
    return array_map(fn($s) => (int)$s['id'], array_values(array_filter($d['statuses'] ?? [], fn($s) => !empty($s['is_completion']))));
};

try {
    $set('');
    ok('unset: the first closed status, as before', TasksService::completeStatusId($conn) === $first);
    ok('...and the statuses list flags that one, and only that one', $flagged() === [$first], json_encode($flagged()));

    $set((string)$second);
    ok('set to the second closed status: that one, whatever the order', TasksService::completeStatusId($conn) === $second);
    ok('...and the list flags it, so the menu and the Work view follow', $flagged() === [$second], json_encode($flagged()));

    $set((string)$open);
    ok('an open status saved by mistake is ignored - back to the first closed', TasksService::completeStatusId($conn) === $first);

    $set('999999');
    ok('a status that no longer exists is ignored too', TasksService::completeStatusId($conn) === $first);
} finally {
    $conn->prepare("DELETE FROM system_settings WHERE setting_key = 'tasks_complete_status_id'")->execute();
    if ($saved !== false) $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('tasks_complete_status_id', ?)")->execute([$saved]);
}
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
