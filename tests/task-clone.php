<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Clone a task (GH #441 stage 3).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<install> php tests/task-clone.php
 *
 * Through api/tasks/clone.php as a signed-in administrator and POST /tasks/{id}/clone
 * with a throwaway key, over ZZ441C tasks removed at the end:
 *   - the copy keeps the work (title, description, priority, assignee, team, dates, tags)
 *     but starts fresh: default status, its own subtasks re-made open;
 *   - it is linked "cloned from" the original, read "cloned to" from the other end;
 *   - comments are not copied, and a subtask is not cloned on its own.
 *
 * @wiki Tasks
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/tenancy.php';
require_once __DIR__ . '/../includes/service_context.php';
require_once __DIR__ . '/../includes/services/tasks.php';
require_once __DIR__ . '/../includes/tasks/links.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- {$detail}" : '') . "\n"; }
}

echo "\nClone a task (GH #441)\n" . str_repeat('=', 72) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
$url = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected || $url === '') {
    exit("Set FREEITSM_TEST_DATABASE and FREEITSM_TEST_URL (a throwaway install) - this test writes tasks and removes them.\n");
}
if (!taskLinksReady($conn)) { echo "  SKIP  run Database Verification first: no task_links\n"; exit(0); }
$admin  = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$st     = $conn->query("SELECT id, is_closed FROM task_statuses WHERE is_active = 1 ORDER BY is_closed DESC, display_order")->fetchAll(PDO::FETCH_ASSOC);
$done   = (int)$st[0]['id'];
$prio   = (int)$conn->query("SELECT id FROM task_priorities ORDER BY id DESC LIMIT 1")->fetchColumn();
$tag    = (int)($conn->query("SELECT id FROM task_tags ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
$tenant = getActiveTenantId($conn, $admin);
$ctx    = new ActorContext($admin, null, 'ui', 'en', 'ZZ');

$sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';
$sid = 'zz441c' . bin2hex(random_bytes(6));
$csrf = bin2hex(random_bytes(32));
file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $admin . ';analyst_name|s:5:"zz441";is_admin|i:1;csrf_token|s:64:"' . $csrf . '";');
$clone = function (int $id) use ($url, $sid, $csrf): array {
    $ch = curl_init("$url/api/tasks/clone.php");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 60, CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['task_id' => $id]), CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf]]);
    return json_decode((string)curl_exec($ch), true) ?: [];
};
$row = function (int $id) use ($conn): array {
    $s = $conn->prepare("SELECT t.*, ts.is_closed FROM tasks t LEFT JOIN task_statuses ts ON ts.id = t.status_id WHERE t.id = ?");
    $s->execute([$id]);
    return $s->fetch(PDO::FETCH_ASSOC) ?: [];
};

$keyId = 0;
try {
    // The original: done, with a priority, an assignee, dates, a tag, a comment and two subtasks (one done).
    $orig = TasksService::saveTask($conn, $ctx, ['title' => 'ZZ441C Monthly patching', 'description' => 'Patch the servers in the usual order.',
        'priority_id' => $prio, 'assigned_analyst_id' => $admin, 'start_date' => '2027-01-04', 'due_date' => '2027-01-08',
        'tags' => $tag ? [$tag] : [], 'tenant_id' => $tenant ?: null])['id'];
    $s1 = TasksService::saveTask($conn, $ctx, ['title' => 'ZZ441C Snapshot first', 'parent_task_id' => $orig])['id'];
    $s2 = TasksService::saveTask($conn, $ctx, ['title' => 'ZZ441C Reboot after', 'parent_task_id' => $orig])['id'];
    $conn->prepare("UPDATE tasks SET status_id = ? WHERE id IN (?, ?)")->execute([$done, $orig, $s1]);
    $conn->prepare("INSERT INTO task_comments (task_id, analyst_id, comment, created_datetime) VALUES (?, ?, 'ZZ441C done last month', UTC_TIMESTAMP())")->execute([$orig, $admin]);

    $r = $clone($orig);
    $new = (int)($r['id'] ?? 0);
    ok('cloned, with its two subtasks', !empty($r['success']) && $new > 0 && (int)$r['subtasks'] === 2, json_encode($r));
    $a = $row($orig); $b = $row($new);
    ok('the copy keeps the work: title, description, priority, assignee, dates',
        $b && $b['title'] === $a['title'] && $b['description'] === $a['description'] && (int)$b['priority_id'] === $prio
        && (int)$b['assigned_analyst_id'] === $admin && $b['start_date'] === '2027-01-04' && $b['due_date'] === '2027-01-08', json_encode($b));
    ok('...but starts open, in the default status', $b && !(int)$b['is_closed']);
    if ($tag) {
        ok('...with the same tags', (int)$conn->query("SELECT COUNT(*) FROM task_tag_map WHERE task_id = $new AND tag_id = $tag")->fetchColumn() === 1);
    }
    $subs = $conn->query("SELECT t.title, ts.is_closed FROM tasks t LEFT JOIN task_statuses ts ON ts.id = t.status_id WHERE t.parent_task_id = $new ORDER BY t.id")->fetchAll(PDO::FETCH_ASSOC);
    ok('its subtasks are re-made as fresh open steps', array_column($subs, 'title') === ['ZZ441C Snapshot first', 'ZZ441C Reboot after'] && !array_filter(array_column($subs, 'is_closed')), json_encode($subs));
    ok('comments are not copied', (int)$conn->query("SELECT COUNT(*) FROM task_comments WHERE task_id = $new")->fetchColumn() === 0);
    $kinds = fn(int $from, int $to) => array_values(array_map(fn($l) => $l['kind'], array_filter(taskLinksFor($conn, $from, $admin), fn($l) => (int)$l['other']['id'] === $to)));
    ok('the copy is "cloned from" the original, which reads "cloned to"', $kinds($new, $orig) === ['cloned_from'] && $kinds($orig, $new) === ['cloned_to'], json_encode([$kinds($new, $orig), $kinds($orig, $new)]));
    $r = $clone($s2);
    ok('a subtask is not cloned on its own', empty($r['success']), json_encode($r));

    // REST
    $k = 'fitsm_' . bin2hex(random_bytes(24));
    $conn->prepare('INSERT INTO api_keys (name, key_prefix, key_hash, analyst_id, permissions, company_ids, created_datetime) VALUES (?, ?, ?, ?, ?, NULL, UTC_TIMESTAMP())')
         ->execute(['ZZ441C key', substr($k, 0, 12), hash('sha256', $k), $admin, json_encode(['tasks' => ['read', 'create']])]);
    $keyId = (int)$conn->lastInsertId();
    $ch = curl_init("$url/api/v1/index.php?path=" . rawurlencode("/tasks/$orig/clone"));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CUSTOMREQUEST => 'POST', CURLOPT_POSTFIELDS => '{}',
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $k, 'Content-Type: application/json']]);
    $j = json_decode((string)curl_exec($ch), true) ?: [];
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    ok('REST: POST /tasks/{id}/clone gives 201 and the new task', $code === 201 && (int)($j['data']['id'] ?? 0) > $new && ($j['data']['title'] ?? '') === 'ZZ441C Monthly patching', $code . ' ' . json_encode($j));
} catch (Throwable $e) {
    ok('the scenario runs: ' . $e->getMessage(), false, $e->getFile() . ':' . $e->getLine());
} finally {
    if ($keyId) $conn->exec("DELETE FROM api_keys WHERE id = $keyId");
    foreach ($conn->query("SELECT id FROM tasks WHERE title LIKE 'ZZ441C%' AND parent_task_id IS NULL")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        try { TasksService::deleteTask($conn, $ctx, (int)$id); } catch (Throwable $e) { echo "  (cleanup: {$e->getMessage()})\n"; }
    }
    @unlink("$sessDir/sess_$sid");
    ok('everything it made is gone again', (int)$conn->query("SELECT COUNT(*) FROM tasks WHERE title LIKE 'ZZ441C%'")->fetchColumn() === 0);
}

echo "\n" . str_repeat('-', 72) . "\n  {$pass} passed, {$fail} failed\n\n";
exit($fail ? 1 : 0);
