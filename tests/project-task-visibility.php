<?php
/* 🔴 NEVER OVER THE WEB - see tests/README.md. Run against a TEST database: it writes three
   ZZPTV analysts, a members-only ZZPTV project, its tasks and the setting, all put back in a
   finally. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * GH #585: Projects -> Settings -> "Who sees the tasks of a members-only project".
 *
 * Off (the default) nothing changes: anyone the Tasks module shows a task to sees it. On:
 * a members-only project's tasks - and subtasks that carry no project of their own - are
 * seen only by those who may see the project and by the people on the task (assignee,
 * collaborators). Tasks of an everyone project, or of no project, are untouched. Checked
 * through taskVisibleTo/taskVisibleSql, the shared gate analystCanAccessTask(), and
 * TasksService::canRead()/listFor() (the AI doors); then the wiring of every read door.
 *
 * Run:  FREEITSM_TEST_DATABASE=<test db> php tests/project-task-visibility.php
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/tenancy.php';
require_once 'includes/projects/task_visibility.php';
require_once 'includes/services/tasks.php';

$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $what\n"; } else { $fail++; echo "  FAIL  $what" . ($detail !== '' ? " - $detail" : '') . "\n"; }
}
$conn = connectToDatabase();
echo "\nWho sees the tasks of a members-only project (#585)\n" . str_repeat('=', 78) . "\n";
if (!projectVisibilityReady($conn)) { echo "  SKIP  projects.visibility not created - run Database Verification\n"; exit(0); }

$key = 'project_task_visibility';
$old = $conn->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ?');
$old->execute([$key]);
$saved = $old->fetchColumn();
$set = function (?string $v) use ($conn, $key) {
    $conn->prepare('DELETE FROM system_settings WHERE setting_key = ?')->execute([$key]);
    if ($v !== null) projectSettingWrite($conn, $key, $v);
    projectSettings($conn, true);   // the settings are cached per request
};
$tag = bin2hex(random_bytes(3));
$analysts = []; $tasks = []; $proj = [];
$mk = function (string $name) use ($conn, $tag, &$analysts) {
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin) VALUES (?, 'x', ?, ?, 1, 0)")
         ->execute(["zzptv_{$name}_$tag", "ZZPTV $name", "zzptv.$name.$tag@example.invalid"]);
    return $analysts[] = (int)$conn->lastInsertId();
};
try {
    $member = $mk('member'); $outsider = $mk('outsider'); $helper = $mk('helper');
    $conn->prepare("INSERT INTO projects (name, visibility, owner_analyst_id, created_by_id) VALUES (?, 'members', ?, ?)")->execute(["ZZPTV Restructure $tag", $member, $member]);
    $secret = $proj[] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO projects (name, visibility, owner_analyst_id, created_by_id) VALUES (?, 'everyone', ?, ?)")->execute(["ZZPTV Open $tag", $member, $member]);
    $open = $proj[] = (int)$conn->lastInsertId();
    $task = function (string $title, ?int $project, ?int $parent = null, ?int $assignee = null) use ($conn, $member, &$tasks) {
        $conn->prepare("INSERT INTO tasks (title, created_by_id, project_id, parent_task_id, assigned_analyst_id) VALUES (?, ?, ?, ?, ?)")
             ->execute(["ZZPTV $title", $member, $project, $parent, $assignee]);
        return $tasks[] = (int)$conn->lastInsertId();
    };
    $tSecret = $task('secret task', $secret, null, $helper);   // given to someone outside the team
    $tSub    = $task('secret subtask', null, $tSecret);          // no project of its own
    $tOpen   = $task('open project task', $open);
    $tLoose  = $task('no project task', null);

    echo "\nOff (the default): nothing changes\n";
    $set(null);
    check('the setting reads as off when never saved', !taskProjectVisibilityOn($conn));
    check('an outsider sees the members-only project\'s task, as always', taskVisibleTo($conn, $outsider, $tSecret) && analystCanAccessTask($conn, $outsider, $tSecret));
    check('...and the query filter adds nothing', taskVisibleSql($conn, $outsider, 't') === ['', []]);

    echo "\nOn: only the project's team, and the people on the task\n";
    $set('project');
    $sees = fn(int $who, int $t) => taskVisibleTo($conn, $who, $t);
    check('an outsider no longer sees the members-only project\'s task', !$sees($outsider, $tSecret));
    check('...nor its subtask that carries no project of its own (the parent\'s counts)', !$sees($outsider, $tSub));
    check('the project manager (a team member) sees both', $sees($member, $tSecret) && $sees($member, $tSub));
    check('the person the task is given to, outside the team, still sees it', $sees($helper, $tSecret));
    check('...but not the subtask that is not theirs', !$sees($helper, $tSub));
    check('an everyone project\'s task, and a task with no project, are untouched', $sees($outsider, $tOpen) && $sees($outsider, $tLoose));
    $conn->prepare("INSERT INTO task_collaborators (task_id, analyst_id) VALUES (?, ?)")->execute([$tSub, $outsider]);
    check('a collaborator sees the task they are on', $sees($outsider, $tSub));
    $conn->prepare("DELETE FROM task_collaborators WHERE task_id = ? AND analyst_id = ?")->execute([$tSub, $outsider]);
    check('the system (no analyst) sees everything; search fails closed', taskVisibleSql($conn, 0, 't') === ['', []] && taskVisibleSql($conn, 0, 't', false)[0] !== '');

    echo "\nThe shared gates follow it:\n";
    check('analystCanAccessTask() - previews, the trail, every task endpoint', !analystCanAccessTask($conn, $outsider, $tSecret) && analystCanAccessTask($conn, $member, $tSecret));
    $reader = fn(int $who) => ['analyst_id' => $who, 'company_scope' => null];
    check('TasksService::canRead() - opening a task, the AI doors', !TasksService::canRead($conn, $reader($outsider), $tSecret) && TasksService::canRead($conn, $reader($helper), $tSecret));
    $ids = array_map(fn($t) => (int)$t['id'], TasksService::listFor($conn, $reader($outsider), ['who' => 'any', 'limit' => 100, 'include_done' => true])['tasks'] ?? []);
    check('TasksService::listFor() leaves it out of an outsider\'s list', !in_array($tSecret, $ids, true) && !in_array($tSub, $ids, true));

    echo "\nEvery read door asks:\n";
    $has = fn(string $f, string $needle) => strpos((string)file_get_contents($f), $needle) !== false;
    foreach ([
        'api/tasks/list.php'                    => 'taskVisibleSql($conn, (int) $analystId, \'t\')',
        'api/tickets/get_ticket_tasks.php'      => 'taskVisibleSql($conn, (int)$analystId, \'tk\')',
        'api/tickets/search_linkable_tasks.php' => 'taskVisibleSql($conn, (int)$analystId, \'tk\')',
        'api/tasks/search_links.php'            => 'taskVisibleSql($conn, (int)$analystId, \'t\')',
        'api/v1/resources/tasks.php'            => 'taskVisibleTo($conn, (int)($apiKey[\'analyst_id\'] ?? 0), $taskId)',
        'api/v1/resources/ticket_related.php'   => 'taskVisibleTo($conn, $who, $id)',
        'includes/search/records.php'           => 'taskVisibleSql($conn, $analystId, \'x\', false)',
        'includes/tenancy.php'                  => 'taskVisibleTo($conn, $analystId, (int) $taskId)',
        'includes/services/tasks.php'           => 'taskVisibleSql($conn, (int)($reader[\'analyst_id\'] ?? 0), \'t\')',
    ] as $f => $needle) check("$f", $has($f, $needle));
    check('api/tasks/get.php opens through TasksService::canRead()', $has('api/tasks/get.php', 'TasksService::canRead('));
} finally {
    $set($saved === false ? null : (string)$saved);
    foreach (array_reverse($tasks) as $t) { try { $conn->prepare("DELETE FROM task_collaborators WHERE task_id = ?")->execute([$t]); $conn->prepare("DELETE FROM tasks WHERE id = ?")->execute([$t]); } catch (Throwable $e) { echo "  note: task $t: " . $e->getMessage() . "\n"; } }
    foreach ($proj as $p) { try { $conn->prepare("DELETE FROM projects WHERE id = ?")->execute([$p]); } catch (Throwable $e) { echo "  note: project $p: " . $e->getMessage() . "\n"; } }
    foreach ($analysts as $a) { try { $conn->prepare("DELETE FROM analysts WHERE id = ?")->execute([$a]); } catch (Throwable $e) { echo "  note: analyst $a: " . $e->getMessage() . "\n"; } }
    $left = (int)$conn->query("SELECT COUNT(*) FROM tasks WHERE title LIKE 'ZZPTV%'")->fetchColumn() + (int)$conn->query("SELECT COUNT(*) FROM projects WHERE name LIKE 'ZZPTV%'")->fetchColumn();
    check('nothing left behind', $left === 0, "$left row(s)");
}
echo "\n" . str_repeat('-', 78) . "\n$pass passed, $fail failed\n\n";
exit($fail ? 1 : 0);
