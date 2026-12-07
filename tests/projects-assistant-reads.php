<?php
/* 🔴 NEVER OVER THE WEB - it writes to the database. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * MCP expansion Wave 1 - the Projects assistant moved onto the shared reads. Its list_tasks,
 * list_stages, list_raid and list_milestones read through the same functions as the shared
 * project tools (projectAssistTaskRows(), projectAssistStageRows(), ProjectToolsService::raid(),
 * projectMilestones()), so the assistant and MCP / Talk / Warbot cannot disagree about a
 * project. The assistant's lines keep each record's id, which its proposals need.
 *
 *   FREEITSM_TEST_DATABASE=<test db> php tests/projects-assistant-reads.php
 *
 * A ZZPR project with two stages, three tasks (open, overdue, done), two milestones (missed,
 * to come) and two RAID entries (open, closed); all removed after.
 */
chdir(__DIR__ . '/..');
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected) { echo "(skipped: set FREEITSM_TEST_DATABASE)\n"; exit(0); }
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/projects/assistant_chat.php';
require_once 'includes/projects/assistant.php';
require_once 'includes/mcp/tools.php';
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: config.php does not use $expected)\n"; exit(0); }

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    echo ($cond ? '  ok   ' : '  FAIL ') . $what . ($cond || $detail === '' ? '' : "  <- " . substr($detail, 0, 500)) . "\n";
    $cond ? $pass++ : $fail++;
}

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_admin = 1 AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
$_SESSION = ['analyst_id' => $admin, 'analyst_name' => 'ZZPR test', 'is_admin' => 1];
$ctx = ActorContext::fromSession($conn);
$tag = 'ZZPR' . strtoupper(bin2hex(random_bytes(2)));
$pid = null;
try {
    $pid = ProjectsService::createProject($conn, $ctx, ['name' => "$tag reads test"], null);
    $code = projectCode($pid);
    $stage = function (string $name, int $pos) use ($conn, $pid): int {
        $conn->prepare("INSERT INTO project_stages (project_id, kind, name, position, status, start_date, end_date) VALUES (?, 'phase', ?, ?, 'active', UTC_DATE(), DATE_ADD(UTC_DATE(), INTERVAL 30 DAY))")->execute([$pid, $name, $pos]);
        return (int)$conn->lastInsertId();
    };
    $s1 = $stage("$tag Design", 1);
    $s2 = $stage("$tag Build", 2);
    $open   = (int)$conn->query("SELECT id FROM task_statuses WHERE is_closed = 0 ORDER BY display_order, id LIMIT 1")->fetchColumn();
    $closed = (int)$conn->query("SELECT id FROM task_statuses WHERE is_closed = 1 ORDER BY display_order, id LIMIT 1")->fetchColumn();
    $task = function (string $title, int $status, int $days, int $stageId) use ($conn, $pid, $admin): int {
        $conn->prepare("INSERT INTO tasks (title, status_id, project_id, project_stage_id, due_date, assigned_analyst_id, created_by_id, created_datetime, updated_datetime)
                        VALUES (?, ?, ?, ?, DATE_ADD(UTC_DATE(), INTERVAL ? DAY), ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())")->execute([$title, $status, $pid, $stageId, $days, $admin, $admin]);
        return (int)$conn->lastInsertId();
    };
    $tOpen = $task("$tag Write the spec", $open, 10, $s1);
    $tLate = $task("$tag Order hardware", $open, -3, $s2);
    $tDone = $task("$tag Kick-off", $closed, -10, $s1);
    $ms = function (string $name, int $days) use ($conn, $pid): int {
        $conn->prepare("INSERT INTO project_milestones (project_id, name, due_date) VALUES (?, ?, DATE_ADD(UTC_DATE(), INTERVAL ? DAY))")->execute([$pid, $name, $days]);
        return (int)$conn->lastInsertId();
    };
    $mMissed = $ms("$tag Design signed off", -2);
    $mLater  = $ms("$tag Go live", 40);
    $raid = function (string $type, string $title, string $status, ?int $p, ?int $i) use ($conn, $pid): int {
        $conn->prepare("INSERT INTO project_raid (project_id, type, title, status, probability, impact) VALUES (?, ?, ?, ?, ?, ?)")->execute([$pid, $type, $title, $status, $p, $i]);
        return (int)$conn->lastInsertId();
    };
    $rOpen   = $raid('risk', "$tag Supplier late", 'open', 4, 3);
    $rClosed = $raid('issue', "$tag Old issue", 'closed', null, 2);

    $key = ['analyst_id' => $admin, 'company_scope' => null, 'permissions' => ['mcp' => ['read']]];

    echo "\nTasks: the assistant and project_tasks read the same rows\n";
    $mine = projectChatRead($conn, $pid, 'list_tasks', []);
    $shared = mcpToolProjectTasks($conn, ['project' => $code], $admin, $key);
    foreach (["$tag Write the spec", "$tag Order hardware"] as $t) ok("both list '$t'", str_contains($mine, $t) && str_contains($shared, $t), "$mine\n---\n$shared");
    ok('neither lists the done task by default', !str_contains($mine, "$tag Kick-off") && !str_contains($shared, "$tag Kick-off"));
    ok('the assistant keeps ids for its proposals', str_contains($mine, "#$tOpen ") && str_contains($mine, "#$tLate "), $mine);
    ok('overdue first, in both', strpos($mine, "$tag Order hardware") < strpos($mine, "$tag Write the spec") && strpos($shared, "$tag Order hardware") < strpos($shared, "$tag Write the spec"));
    ok('the assistant still shows the stage and dates', str_contains($mine, "stage: $tag Build") && str_contains($mine, 'due '), $mine);
    ok("filter 'done': only the done task", ($d = projectChatRead($conn, $pid, 'list_tasks', ['filter' => 'done'])) && str_contains($d, "#$tDone ") && !str_contains($d, "#$tOpen "), $d);
    ok("filter 'overdue': only the late one", ($d = projectChatRead($conn, $pid, 'list_tasks', ['filter' => 'overdue'])) && str_contains($d, "#$tLate ") && !str_contains($d, "#$tOpen "), $d);
    ok('POSITIVE CONTROL: project_tasks with open_only off lists the done one', str_contains(mcpToolProjectTasks($conn, ['project' => $code, 'open_only' => false], $admin, $key), "$tag Kick-off"));

    echo "\nStages\n";
    $mine = projectChatRead($conn, $pid, 'list_stages', []);
    ok('both stages, in order, with ids', str_contains($mine, "#$s1 $tag Design") && strpos($mine, "#$s1 ") < strpos($mine, "#$s2 "), $mine);
    ok('project_overview lists the same stages', str_contains($ov = mcpToolProjectOverview($conn, ['project' => $code], $admin, $key), "$tag Design") && str_contains($ov, "$tag Build"), $ov);

    echo "\nRAID\n";
    $mine = projectChatRead($conn, $pid, 'list_raid', []);
    ok('the open risk, with its id and score', str_contains($mine, "#$rOpen [risk, open] $tag Supplier late - score 12"), $mine);
    ok('not the closed issue by default', !str_contains($mine, "$tag Old issue"));
    ok('open_only false: the closed one too', str_contains(projectChatRead($conn, $pid, 'list_raid', ['open_only' => false]), "#$rClosed "));
    ok('project_raid agrees', str_contains($r = mcpToolProjectRaid($conn, ['project' => $code], $admin, $key), "$tag Supplier late") && !str_contains($r, "$tag Old issue"), $r);

    echo "\nMilestones\n";
    $mine = projectChatRead($conn, $pid, 'list_milestones', []);
    ok('the missed one says MISSED, with its id', str_contains($mine, "#$mMissed $tag Design signed off") && str_contains($mine, 'MISSED'), $mine);
    ok('the later one is to come', str_contains($mine, "#$mLater $tag Go live") && str_contains($mine, 'to come'), $mine);
    ok('project_overview agrees on the missed milestone', str_contains($ov, "$tag Design signed off") && str_contains($ov, 'MISSED'), $ov);
} catch (Throwable $e) {
    ok('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if ($pid) {
        foreach (['project_raid', 'project_milestones'] as $t) { try { $conn->prepare("DELETE FROM $t WHERE project_id = ?")->execute([$pid]); } catch (Throwable) {} }
        foreach ($conn->query("SELECT id FROM tasks WHERE project_id = " . (int)$pid)->fetchAll(PDO::FETCH_COLUMN) as $tid) {
            foreach (['task_events', 'task_audit'] as $t) { try { $conn->prepare("DELETE FROM $t WHERE task_id = ?")->execute([$tid]); } catch (Throwable) {} }
            try { $conn->prepare("DELETE FROM search_documents WHERE source_type = 'task' AND source_id = ?")->execute([$tid]); } catch (Throwable) {}
            $conn->prepare("DELETE FROM tasks WHERE id = ?")->execute([$tid]);
        }
        $conn->prepare("DELETE FROM project_stages WHERE project_id = ?")->execute([$pid]);
        try { ProjectsService::deleteProject($conn, $ctx, $pid); } catch (Throwable $e) { echo "  cleanup: " . $e->getMessage() . "\n"; }
        ok('cleanup: the ZZPR project is gone', !(int)$conn->query("SELECT COUNT(*) FROM projects WHERE id = " . (int)$pid)->fetchColumn());
    }
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
