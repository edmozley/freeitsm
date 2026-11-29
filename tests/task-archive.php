<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Archiving done tasks (GH #442) - includes/task_archive.php, api/tasks/archive.php,
 * api/tasks/list.php?archived=, and the follow-up search (api/tasks/search_links.php?type=task).
 *
 * WHAT THIS PINS DOWN
 *   The rule (taskArchivedSql)
 *     - a done task finished more than N days ago is archived; one finished sooner is not
 *     - TRAP: an OPEN task is never archived, even with the archive mark set (reopening brings it back)
 *     - restoring gives it another N days; after them the automatic rule takes it again
 *     - N = 0: only tasks archived by hand
 *   Through the real endpoints, on the test install
 *     - the board's list leaves archived tasks out, ?archived=only lists them, and the count agrees
 *     - a subtask of an archived task is not listed on its own
 *     - Archive refuses (skips) an open task and archives a done one, with a history entry
 *     - Restore puts it back, with a history entry, and refuses a task that is not archived
 *     - a read-only analyst cannot archive
 *     - the setting saves only a whole number of days, 0-3650
 *     - the follow-up search finds a task by TASK-number and by title, and leaves the open task out
 * The controls: each "left out" check is paired with the same task being IN the list
 * before it was archived, so an empty list cannot pass.
 *
 * Writes to the database: run it against the test install only.
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_TEST_URL=http://localhost/freeitsm-prtest \
 *   FREEITSM_SESS_DIR=C:/wamp64/tmp php tests/task-archive.php      (from the prtest folder)
 * Everything it makes is titled zzarc and removed at the end, also on failure.
 *
 * @wiki Tasks-Archive-Developer-Guide
 */

$root = dirname(__DIR__);
chdir($root);
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/tenancy.php';
require_once 'includes/task_archive.php';
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db = (string)$conn->query('SELECT DATABASE()')->fetchColumn();
if ($db === '' || $db !== getenv('FREEITSM_TEST_DATABASE')) { echo "SKIPPED: set FREEITSM_TEST_DATABASE to the database this may write to (this one is $db).\n"; exit(0); }
$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if ($base === '' || !in_array(parse_url($base, PHP_URL_HOST), ['localhost', '127.0.0.1'], true)) { echo "SKIPPED: set FREEITSM_TEST_URL to the local install that uses $db.\n"; exit(0); }
$sessDir = rtrim((string)(getenv('FREEITSM_SESS_DIR') ?: ''), '/');
if ($sessDir === '' || !is_dir($sessDir)) { echo "SKIPPED: set FREEITSM_SESS_DIR.\n"; exit(0); }
if (!taskArchiveReady($conn)) { echo "SKIPPED: run Database Verification first.\n"; exit(0); }

$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = '') { global $pass, $fail; if ($ok) { $pass++; echo "  [PASS] $what\n"; } else { $fail++; echo "  [FAIL] $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; } }

function req(string $method, string $url, ?array $json, string $sid, string $tok): array {
    $ch = curl_init($url);
    $h = ['Cookie: PHPSESSID=' . $sid, 'X-CSRF-Token: ' . $tok, 'User-Agent: FreeITSM-test/1.0 (task-archive)'];
    if ($json !== null) { $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json)); }
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $h]);
    $body = (string)curl_exec($ch);
    $j = json_decode($body, true);
    return is_array($j) ? $j : ['raw' => substr($body, 0, 300)];
}

$open   = (int)$conn->query("SELECT id FROM task_statuses WHERE is_closed = 0 AND is_active = 1 ORDER BY display_order, id LIMIT 1")->fetchColumn();
$closed = (int)$conn->query("SELECT id FROM task_statuses WHERE is_closed = 1 AND is_active = 1 ORDER BY display_order, id LIMIT 1")->fetchColumn();
$admin  = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
if (!$open || !$closed || !$admin) { echo "SKIPPED: needs an open and a closed task status and an administrator.\n"; exit(0); }

$made = []; $sessions = [];
$settingWas = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'tasks_archive_after_days'")->fetchColumn();
$setDays = function (?string $v) use ($conn) {
    if ($v === null) { $conn->exec("DELETE FROM system_settings WHERE setting_key = 'tasks_archive_after_days'"); return; }
    $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('tasks_archive_after_days', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$v]);
};
$task = function (string $title, int $statusId, ?string $completedAgo = null, ?int $parent = null) use ($conn, $admin, &$made): int {
    $conn->prepare("INSERT INTO tasks (title, status_id, assigned_analyst_id, created_by_id, parent_task_id, completed_datetime)
                    VALUES (?, ?, ?, ?, ?, " . ($completedAgo === null ? 'NULL' : "UTC_TIMESTAMP() - INTERVAL $completedAgo") . ")")
         ->execute(['zzarc ' . $title, $statusId, $admin, $admin, $parent]);
    return $made[] = (int)$conn->lastInsertId();
};
$isArchived = function (int $id) use ($conn): bool {
    $st = $conn->prepare("SELECT " . taskArchivedSql($conn) . " FROM tasks t LEFT JOIN task_statuses ts ON ts.id = t.status_id WHERE t.id = ?");
    $st->execute([$id]);
    return (bool)$st->fetchColumn();
};
$forge = function (int $analystId) use ($sessDir, &$sessions): array {
    $sid = 'zzarc' . bin2hex(random_bytes(10)); $tok = bin2hex(random_bytes(16));
    file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $analystId . ';is_admin|i:1;' . CSRF_SESSION_KEY . '|s:' . strlen($tok) . ':"' . $tok . '";');
    $sessions[] = "$sessDir/sess_$sid";
    return [$sid, $tok];
};
$ids = fn(array $r) => array_map('intval', array_column($r['tasks'] ?? [], 'id'));

echo "\nArchiving done tasks (GH #442)\n" . str_repeat('=', 70) . "\n";
try {
    echo "\nThe rule:\n";
    $setDays('30');
    $old    = $task('old done', $closed, '40 DAY');
    $recent = $task('recent done', $closed, '10 DAY');
    $marked = $task('open but marked', $open);
    $conn->prepare("UPDATE tasks SET archived_datetime = UTC_TIMESTAMP() WHERE id = ?")->execute([$marked]);
    check('done 40 days ago with N=30: archived', $isArchived($old));
    check('done 10 days ago: not archived (control)', !$isArchived($recent));
    check('TRAP: an open task with the archive mark is not archived', !$isArchived($marked));
    $conn->prepare("UPDATE tasks SET restored_datetime = UTC_TIMESTAMP() - INTERVAL 5 DAY WHERE id = ?")->execute([$old]);
    check('restored 5 days ago: back on the board for another N days', !$isArchived($old));
    $conn->prepare("UPDATE tasks SET restored_datetime = UTC_TIMESTAMP() - INTERVAL 31 DAY WHERE id = ?")->execute([$old]);
    check('restored 31 days ago: archived again', $isArchived($old));
    $setDays('0');
    check('N = 0: nothing archives by itself', !$isArchived($old));
    $conn->prepare("UPDATE tasks SET archived_datetime = UTC_TIMESTAMP() WHERE id = ?")->execute([$recent]);
    check('N = 0: a task archived by hand still is', $isArchived($recent));
    $conn->prepare("UPDATE tasks SET archived_datetime = NULL, restored_datetime = NULL WHERE id IN (?, ?)")->execute([$old, $recent]);
    $setDays('30');

    echo "\nThrough the endpoints:\n";
    [$sid, $tok] = $forge($admin);
    $done   = $task('to archive by hand', $closed, '1 DAY');
    $child  = $task('subtask of it', $closed, '1 DAY', $done);
    $live   = $task('still open', $open);
    $list = req('GET', "$base/api/tasks/list.php?filter=all&subtasks=both", null, $sid, $tok);
    check('before: the done task is on the board (control)', in_array($done, $ids($list), true), json_encode($list['error'] ?? $list['raw'] ?? ''));
    check('before: its subtask is listed too (control)', in_array($child, $ids($list), true));
    check('the old done task is NOT on the board', !in_array($old, $ids($list), true));
    $before = (int)($list['archived_count'] ?? -1);

    $r = req('POST', "$base/api/tasks/archive.php", ['action' => 'archive', 'task_ids' => [$done, $live]], $sid, $tok);
    check('Archive: the done task archived, the open one skipped', ($r['archived'] ?? null) === 1 && ($r['skipped'] ?? null) === 1, json_encode($r));
    $list = req('GET', "$base/api/tasks/list.php?filter=all&subtasks=both", null, $sid, $tok);
    check('after: the archived task has left the board', !in_array($done, $ids($list), true));
    check('after: its subtask went with it', !in_array($child, $ids($list), true));
    check('after: the open task is still there', in_array($live, $ids($list), true));
    check('the Archived count went up by one', (int)($list['archived_count'] ?? -1) === $before + 1, "$before -> " . ($list['archived_count'] ?? 'null'));
    $arch = req('GET', "$base/api/tasks/list.php?filter=all&archived=only", null, $sid, $tok);
    check('?archived=only lists it', in_array($done, $ids($arch), true));
    check('?archived=only lists the one archived by age too', in_array($old, $ids($arch), true));
    check('?archived=only does not list an open task', !in_array($live, $ids($arch), true));
    $h = $conn->prepare("SELECT COUNT(*) FROM task_events WHERE task_id = ? AND event_type = ?");
    $h->execute([$done, 'archived']);
    check('Archive recorded a history entry', (int)$h->fetchColumn() === 1);

    $r = req('POST', "$base/api/tasks/archive.php", ['action' => 'restore', 'task_id' => $done], $sid, $tok);
    check('Restore works', ($r['success'] ?? false) === true, json_encode($r));
    $h->execute([$done, 'restored']);
    check('Restore recorded a history entry', (int)$h->fetchColumn() === 1);
    $list = req('GET', "$base/api/tasks/list.php?filter=all", null, $sid, $tok);
    check('restored: back on the board', in_array($done, $ids($list), true));
    $r = req('POST', "$base/api/tasks/archive.php", ['action' => 'restore', 'task_id' => $live], $sid, $tok);
    check('Restore refuses a task that is not archived', ($r['success'] ?? true) === false);

    // Read-only: the analyst's module level is computed from roles; simulate with a forged
    // non-admin whose tasks access is read-only, if the install has one. Otherwise say so.
    $ro = (int)$conn->query("SELECT a.id FROM analysts a WHERE a.is_active = 1 AND a.is_admin = 0 ORDER BY a.id LIMIT 1")->fetchColumn();
    if ($ro && function_exists('analystModuleLevel') && analystModuleLevel($conn, $ro, 'tasks') === 'read') {
        [$rsid, $rtok] = $forge($ro);
        $r = req('POST', "$base/api/tasks/archive.php", ['action' => 'archive', 'task_ids' => [$done]], $rsid, $rtok);
        check('a read-only analyst cannot archive', ($r['success'] ?? true) === false, json_encode($r));
    } else {
        echo "  [----] read-only refusal not exercised: no read-only analyst on this install\n";
    }

    $r = req('POST', "$base/api/tasks/save_settings.php", ['settings' => ['archive_after_days' => '99999']], $sid, $tok);
    check('the setting is clamped to 3650 days', (string)$conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'tasks_archive_after_days'")->fetchColumn() === '3650', json_encode($r));
    req('POST', "$base/api/tasks/save_settings.php", ['settings' => ['archive_after_days' => 'soon']], $sid, $tok);
    check('a non-number is ignored', (string)$conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'tasks_archive_after_days'")->fetchColumn() === '3650');
    $g = req('GET', "$base/api/tasks/get_settings.php", null, $sid, $tok);
    check('get_settings reports it', ($g['settings']['archive_after_days'] ?? null) === '3650');

    echo "\nThe follow-up search:\n";
    $s = req('GET', "$base/api/tasks/search_links.php?type=task&q=" . urlencode('TASK-' . $live), null, $sid, $tok);
    check('finds a task by TASK-number', in_array($live, array_map('intval', array_column($s['results'] ?? [], 'id')), true), json_encode($s));
    $s = req('GET', "$base/api/tasks/search_links.php?type=task&q=" . urlencode('zzarc still') . "&exclude=$done", null, $sid, $tok);
    check('finds a task by title', in_array($live, array_map('intval', array_column($s['results'] ?? [], 'id')), true));
    $s = req('GET', "$base/api/tasks/search_links.php?type=task&q=" . urlencode('zzarc') . "&exclude=$live", null, $sid, $tok);
    check('leaves the open task out', !in_array($live, array_map('intval', array_column($s['results'] ?? [], 'id')), true)
        && count($s['results'] ?? []) > 0);
} finally {
    if ($made) {
        $in = implode(',', array_map('intval', $made));
        foreach (['task_events'] as $tbl) {
            try { $conn->exec("DELETE FROM $tbl WHERE task_id IN ($in)"); } catch (Throwable $e) {}
        }
        $conn->exec("DELETE FROM tasks WHERE parent_task_id IN ($in)");
        $conn->exec("DELETE FROM tasks WHERE id IN ($in)");
    }
    $setDays($settingWas === false ? null : (string)$settingWas);
    foreach ($sessions as $f) @unlink($f);
}
echo str_repeat('-', 70) . "\n  $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
