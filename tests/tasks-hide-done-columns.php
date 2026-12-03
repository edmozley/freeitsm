<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * GH #460: Tasks -> Settings -> Archive -> "With Hide done on, the Done and Cancelled columns".
 * taskHideDoneColumns() reads it - 'keep' (the default, GH #442) unless it is exactly 'drop' -
 * and the board and the save endpoint agree on the two values.
 *
 *   FREEITSM_TEST_DATABASE=<test db> php tests/tasks-hide-done-columns.php
 *
 * The setting is put back exactly as it was.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/task_archive.php';

$pass = 0; $fail = 0;
/** Records and prints one PASS or FAIL line. */
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? '  <- ' . json_encode($detail) : '') . "\n"; }
}

$conn = connectToDatabase();
if (!$expected = getenv('FREEITSM_TEST_DATABASE')) { echo "Set FREEITSM_TEST_DATABASE.\n"; exit(1); }
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "Wrong database.\n"; exit(1); }
echo "Tasks: what Hide done does to the closed columns (GH #460)\n";

$key = 'tasks_hide_done_columns';
$get = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
$get->execute([$key]);
$before = $get->fetchColumn();
$set = function ($v) use ($conn, $key) {
    $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([$key]);
    if ($v !== null) $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)")->execute([$key, $v]);
};
try {
    $set(null);
    ok('never saved: keep - the columns stay, as since 5.13.0', taskHideDoneColumns($conn) === 'keep');
    $set('drop');
    ok('drop: the columns leave the board', taskHideDoneColumns($conn) === 'drop');
    $set('DROP ');
    ok('anything else reads as keep', taskHideDoneColumns($conn) === 'keep');

    $root = dirname(__DIR__);
    $save = file_get_contents($root . '/api/tasks/save_settings.php');
    ok('the save endpoint accepts only keep and drop', str_contains($save, "'hide_done_columns'") && str_contains($save, "in_array(\$value, ['keep', 'drop'], true)"));
    $js = file_get_contents($root . '/assets/js/tasks.js');
    ok('the board drops only closed columns, and only with Hide done on', str_contains($js, "hideDone && window.TASK_HIDE_DONE_COLUMNS === 'drop'") && str_contains($js, "all.filter(s => !Number(s.is_closed))"));
    ok('the page hands the board the setting', str_contains(file_get_contents($root . '/tasks/index.php'), 'window.TASK_HIDE_DONE_COLUMNS = <?php echo json_encode(taskHideDoneColumns('));
} finally {
    $set($before === false ? null : $before);
}
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
