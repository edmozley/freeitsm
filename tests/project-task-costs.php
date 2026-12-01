<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Costs on tasks: a budget line that is one task's cost (project_budget_lines.task_id).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> php tests/project-task-costs.php
 *
 * Enrique's example, through the real services:
 *  - Stage 1 "Licence renewals": Cisco 5,000.01 and Fortinet 3,750.65, both to one account;
 *  - Stage 2 "New equipment": a server 15,030.21 to another account, and VMware 3,750.65;
 *  - plus one cost of the project as a whole.
 * Pins down:
 *  - a line saves with its task, and the detail names the task and its stage;
 *  - the project's totals are the plain sum of every line, so nothing counts twice (positive
 *    control: the same lines without tasks give the same totals);
 *  - refused: another project's task, a subtask, a task in no project;
 *  - a save that leaves task_id out keeps it, null clears it;
 *  - a task moved out of the project leaves its cost behind as a cost of the whole project,
 *    and the totals do not change;
 *  - a deleted task's cost stays in the budget (the foreign key sets task_id NULL);
 *  - the REST API's line carries task_id and the task.
 * Two ZZPTC projects, deleted in finally (their lines and stages go with them; their tasks
 * are deleted too).
 */
chdir(__DIR__ . '/..');
$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = ''): void { global $pass, $fail; echo ($ok ? '  [PASS] ' : '  [FAIL] ') . $what . ($ok || $detail === '' ? '' : "  <- $detail") . "\n"; $ok ? $pass++ : $fail++; }
function throws(callable $fn): string { try { $fn(); return 'ok'; } catch (ServiceError $e) { return $e->errorCode . ': ' . $e->getMessage(); } }

$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected) { echo "(skipped: set FREEITSM_TEST_DATABASE)\n"; exit(0); }
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/tenancy.php';
require_once 'includes/services/projects.php';
require_once 'includes/services/project_tools.php';
require_once 'includes/projects/budget.php';
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: config.php does not use $expected)\n"; exit(0); }
if (!projectBudgetReady($conn) || !projectBudgetTaskReady($conn)) { echo "(skipped: run Database Verification first)\n"; exit(1); }

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_admin = 1 AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
$_SESSION = ['analyst_id' => $admin, 'analyst_name' => 'ZZPTC test', 'is_admin' => 1];
$ctx = ActorContext::fromSession($conn);
$projects = []; $tasks = [];

echo "\nCosts on tasks\n" . str_repeat('=', 70) . "\n";
try {
    $pid = $projects[] = ProjectsService::createProject($conn, $ctx, ['name' => 'ZZPTC network refresh'], null);
    $other = $projects[] = ProjectsService::createProject($conn, $ctx, ['name' => 'ZZPTC another project'], null);
    $s1 = ProjectsService::saveStage($conn, $ctx, $pid, ['name' => 'Licence renewals']);
    $s2 = ProjectsService::saveStage($conn, $ctx, $pid, ['name' => 'New equipment']);
    $mkTask = function (int $p, ?int $stage, string $title) use ($conn, $ctx, &$tasks) {
        return $tasks[] = ProjectsService::createTaskInProject($conn, $ctx, $p, $stage, ['title' => $title]);
    };
    $cisco = $mkTask($pid, $s1, 'Cisco licence renewal');
    $forti = $mkTask($pid, $s1, 'Fortinet licence renewal');
    $server = $mkTask($pid, $s2, 'Server purchase');
    $vmware = $mkTask($pid, $s2, 'VMware licence');
    $elsewhere = $mkTask($other, null, 'A task of another project');
    $save = fn(array $in) => ProjectToolsService::saveBudgetLine($conn, $ctx, $pid, $in);
    $detail = fn() => projectBudgetDetail($conn, ProjectsService::loadForActor($conn, $ctx, $pid), $admin);
    $lineOf = fn(int $id) => array_values(array_filter($detail()['lines'], fn($l) => $l['id'] === $id))[0] ?? null;

    $lc = $save(['title' => 'Cisco licence renewal', 'category' => 'software', 'planned' => '5000.01', 'task_id' => $cisco]);
    $lf = $save(['title' => 'Fortinet licence renewal', 'category' => 'software', 'planned' => '3750.65', 'task_id' => $forti]);
    $ls = $save(['title' => 'Server purchase', 'category' => 'hardware', 'planned' => '15030.21', 'task_id' => $server]);
    $lv = $save(['title' => 'VMware licence', 'category' => 'software', 'planned' => '3750.65', 'task_id' => $vmware]);
    $lp = $save(['title' => 'Project insurance', 'category' => 'other', 'planned' => '500']);

    $l = $lineOf($lc);
    check('a line saves with its task, and the detail names the task and its stage',
        ($l['task']['id'] ?? 0) === $cisco && ($l['task']['stage_id'] ?? 0) === $s1 && $l['task']['title'] === 'Cisco licence renewal', json_encode($l['task'] ?? null));
    check('a cost of the whole project has no task', $lineOf($lp)['task'] === null);
    check('the detail says costs on tasks are available', $detail()['task_costs'] === true);
    $d = $detail();
    check('the project total is the plain sum of every line - nothing counted twice', abs($d['planned'] - 28031.52) < 0.005, (string)$d['planned']);
    $stage1 = array_sum(array_map(fn($x) => $x['planned'], array_filter($d['lines'], fn($x) => ($x['task']['stage_id'] ?? 0) === $s1)));
    check('stage 1 adds up to Cisco + Fortinet', abs($stage1 - 8750.66) < 0.005, (string)$stage1);

    // Positive control: the same lines with no tasks give exactly the same totals.
    $ctrl = $projects[] = ProjectsService::createProject($conn, $ctx, ['name' => 'ZZPTC control'], null);
    foreach (['5000.01', '3750.65', '15030.21', '3750.65', '500'] as $i => $amt) ProjectToolsService::saveBudgetLine($conn, $ctx, $ctrl, ['title' => "L$i", 'planned' => $amt]);
    $dc = projectBudgetDetail($conn, ProjectsService::loadForActor($conn, $ctx, $ctrl), $admin);
    check('control: the same lines without tasks give the same planned and forecast', $dc['planned'] === $d['planned'] && $dc['forecast'] === $d['forecast'], $dc['planned'] . ' / ' . $d['planned']);

    echo "Refused\n";
    check('another project\'s task', str_contains(throws(fn() => $save(['title' => 'x', 'planned' => '1', 'task_id' => $elsewhere])), 'not part of this project'));
    $sub = $tasks[] = (int)TasksService::saveTask($conn, $ctx, ['title' => 'ZZPTC subtask', 'parent_task_id' => $cisco])['id'];
    check('a subtask (a cost goes on its parent)', str_contains(throws(fn() => $save(['title' => 'x', 'planned' => '1', 'task_id' => $sub])), 'not part of this project'));
    check('nothing half-saved', (int)$conn->query("SELECT COUNT(*) FROM project_budget_lines WHERE project_id = $pid AND title = 'x'")->fetchColumn() === 0);

    echo "Keeping and clearing\n";
    $save(['id' => $lc, 'title' => 'Cisco licence renewal (3 years)', 'category' => 'software', 'planned' => '5000.01']);
    check('a save that leaves task_id out keeps the task', ($lineOf($lc)['task']['id'] ?? 0) === $cisco);
    $save(['id' => $lp, 'title' => 'Project insurance', 'planned' => '500', 'task_id' => null]);
    check('null keeps a cost of the whole project as that', $lineOf($lp)['task'] === null);
    $save(['id' => $lv, 'title' => 'VMware licence', 'planned' => '3750.65', 'task_id' => $server]);
    check('a line can move to another task of the project', ($lineOf($lv)['task']['id'] ?? 0) === $server);
    $save(['id' => $lv, 'title' => 'VMware licence', 'planned' => '3750.65', 'task_id' => $vmware]);

    echo "A task leaving the project\n";
    $before = $detail()['planned'];
    ProjectsService::assignTask($conn, $ctx, $forti, $other, null);
    $lfNow = $lineOf($lf);
    check('its cost stays in this project, as a cost of the whole project', $lfNow !== null && $lfNow['task'] === null);
    check('...and the total does not change', $detail()['planned'] === $before);
    check('...and the other project did not get it', (int)$conn->query("SELECT COUNT(*) FROM project_budget_lines WHERE project_id = $other")->fetchColumn() === 0);
    check('...and task_id is cleared in the row, not just hidden', $conn->query("SELECT task_id FROM project_budget_lines WHERE id = $lf")->fetchColumn() === null);
    ProjectsService::assignTask($conn, $ctx, $forti, $pid, $s1);   // back again: its cost does not come back by itself
    check('putting the task back does not re-attach the old cost by itself', $lineOf($lf)['task'] === null);

    echo "A task deleted\n";
    $conn->prepare("DELETE FROM tasks WHERE id = ?")->execute([$vmware]);
    $tasks = array_values(array_diff($tasks, [$vmware]));
    $lvNow = $lineOf($lv);
    check('its cost stays in the budget, as a cost of the whole project', $lvNow !== null && $lvNow['task'] === null && abs($lvNow['planned'] - 3750.65) < 0.005);
    check('...and the total does not change', $detail()['planned'] === $before);

    echo "The REST API\n";
    require_once 'api/v1/resources/projects.php';
    $r = apiSerializeBudgetLine($lineOf($lc));
    check('a line carries task_id and the task', $r['task_id'] === $cisco && ($r['task']['stage_id'] ?? 0) === $s1);
    check('a cost of the whole project says task_id null', apiSerializeBudgetLine($lineOf($lp))['task_id'] === null);
} catch (Throwable $e) {
    check('no unexpected error', false, $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($projects as $p) {
        try { ProjectsService::deleteProject($conn, $ctx, $p); } catch (Throwable $e) { echo "  cleanup: project $p: " . $e->getMessage() . "\n"; }
    }
    foreach (array_reverse($tasks) as $t) {
        try { $conn->prepare("DELETE FROM tasks WHERE id = ?")->execute([$t]); } catch (Throwable $e) { echo "  cleanup: task $t: " . $e->getMessage() . "\n"; }
    }
    $left = (int)$conn->query("SELECT COUNT(*) FROM projects WHERE name LIKE 'ZZPTC%'")->fetchColumn();
    check('cleaned up', $left === 0);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
