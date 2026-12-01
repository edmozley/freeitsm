<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Report Packs: the Project timeline (Gantt) block - rpProjectsGantt() in
 * includes/report_packs/blocks_projects.php.
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> php tests/report-pack-project-gantt.php
 *
 * A ZZ project with known dates: a stage, a task in it, a task in no stage, a milestone.
 * Pins down: the project's bar (its own dates; else worked out from its stages and tasks), its
 * code first in the label, stage and task rows for each "Show" choice, a task's colour (done,
 * overdue, still to do), the milestone mark, the window ("fit" = whole months around everything,
 * "range" = the pack's period), month ticks and quarter ticks beyond two years, and a project
 * with no dates still getting a row. The drawing itself (assets/js/report-packs/engine.js) was
 * checked in the designer and through Export PDF when it was built.
 * Everything is ZZPG and removed in finally.
 */
chdir(__DIR__ . '/..');
$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = ''): void { global $pass, $fail; echo ($ok ? '  [PASS] ' : '  [FAIL] ') . $what . ($ok || $detail === '' ? '' : "  <- $detail") . "\n"; $ok ? $pass++ : $fail++; }

$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected) { echo "(skipped: set FREEITSM_TEST_DATABASE)\n"; exit(0); }
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/tenancy.php';
require_once 'includes/services/projects.php';
require_once 'includes/services/project_tools.php';
require_once 'includes/report_packs/blocks.php';
foreach (glob('includes/report_packs/blocks_*.php') as $f) require_once $f;
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: config.php does not use $expected)\n"; exit(0); }

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_admin = 1 AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
$_SESSION = ['analyst_id' => $admin, 'analyst_name' => 'ZZPG test', 'is_admin' => 1];
$ctx = ActorContext::fromSession($conn);
$projects = []; $tasks = [];
// TRAP: a plain closure with &$projects - an arrow fn would capture the list while it is still empty,
// and an empty list means EVERY project.
$gantt = function (array $o, array $range = ['from_date' => '2027-01-01', 'to_date' => '2027-03-31']) use ($conn, $admin, &$projects) {
    return rpProjectsGantt($conn, $admin, $o + ['projects' => $projects, 'scope' => 'all', 'detail' => 'stages', 'window' => 'fit'], $range, 'all');
};
$row = fn(array $d, string $starts) => array_values(array_filter($d['rows'], fn($r) => str_starts_with($r['label'], $starts)))[0] ?? null;

echo "\nProject timeline (Gantt) block\n" . str_repeat('=', 70) . "\n";
try {
    $pid = $projects[] = ProjectsService::createProject($conn, $ctx, ['name' => 'ZZPG Network refresh'], null);
    $conn->prepare("UPDATE projects SET start_date = '2027-02-03', target_end_date = '2027-06-20', status = 'active' WHERE id = ?")->execute([$pid]);
    $stage = ProjectsService::saveStage($conn, $ctx, $pid, ['name' => 'ZZPG Licence renewals', 'start_date' => '2027-02-03', 'end_date' => '2027-03-31']);
    $done = (int)$conn->query("SELECT id FROM task_statuses WHERE is_closed = 1 ORDER BY id LIMIT 1")->fetchColumn();
    $tDone = $tasks[] = ProjectsService::createTaskInProject($conn, $ctx, $pid, $stage, ['title' => 'ZZPG Cisco renewal', 'start_date' => '2027-02-03', 'due_date' => '2027-02-10']);
    $conn->prepare("UPDATE tasks SET status_id = ? WHERE id = ?")->execute([$done, $tDone]);
    $tLate = $tasks[] = ProjectsService::createTaskInProject($conn, $ctx, $pid, $stage, ['title' => 'ZZPG Old overdue job', 'due_date' => '2020-01-15']);
    $tLoose = $tasks[] = ProjectsService::createTaskInProject($conn, $ctx, $pid, null, ['title' => 'ZZPG Loose task', 'start_date' => '2027-05-01', 'due_date' => '2027-05-09']);
    ProjectToolsService::saveMilestone($conn, $ctx, $pid, ['name' => 'ZZPG Budget approved', 'due_date' => '2027-02-01']);
    $code = projectCode($pid);

    echo "Projects and their stages\n";
    $d = $gantt([]);
    $p = $row($d, $code);
    check('the project row starts with its code', $p !== null && $p['label'] === $code . ' ZZPG Network refresh', json_encode($p['label'] ?? null));
    check('its bar is its own start to its target finish', ($p['bars'][0] ?? null) === ['s' => '2027-02-03', 'e' => '2027-06-20'], json_encode($p['bars'] ?? null));
    check('its milestone is a mark on it', count($p['marks'] ?? []) === 1 && $p['marks'][0]['d'] === '2027-02-01');
    $s = $row($d, 'ZZPG Licence renewals');
    check('the stage has a row beneath, with its dates', $s !== null && $s['level'] === 1 && $s['bars'][0] === ['s' => '2027-02-03', 'e' => '2027-03-31']);
    check('no task rows when Show is projects and stages', $row($d, 'ZZPG Cisco renewal') === null);

    echo "Projects, stages and tasks\n";
    $d = $gantt(['detail' => 'tasks']);
    $t = $row($d, 'ZZPG Cisco renewal');
    check('a task in a stage is beneath it, level 2', $t !== null && $t['level'] === 2);
    check('a done task is green', ($t['colour'] ?? '') === '#16a34a');
    $l = $row($d, 'ZZPG Old overdue job');
    check('an overdue task is red, and a task with only a due date is a one-day bar', ($l['colour'] ?? '') === '#dc2626' && $l['bars'][0] === ['s' => '2020-01-15', 'e' => '2020-01-15'], json_encode($l));
    $lo = $row($d, 'ZZPG Loose task');
    check('a task in no stage is level 1, grey (still to do)', $lo !== null && $lo['level'] === 1 && $lo['colour'] === '#94a3b8');
    check('projects only: no stage rows', $row($gantt(['detail' => 'projects']), 'ZZPG Licence renewals') === null);

    echo "The window\n";
    check('fit: whole months from the earliest date shown to the latest', $d['from'] === '2020-01-01' && $d['to'] === '2024-12-31', $d['from'] . ' - ' . $d['to'] . ' (five years at most from the start)');
    check('...beyond two years the ticks are quarters', str_starts_with($d['ticks'][0]['label'], 'Q1 '), json_encode($d['ticks'][0]));
    $conn->prepare("DELETE FROM tasks WHERE id = ?")->execute([$tLate]);
    $tasks = array_values(array_diff($tasks, [$tLate]));
    $d = $gantt(['detail' => 'tasks']);
    // Everything is in the future, so the window starts this month and the today line shows.
    $thisMonth = gmdate('Y-m-01');
    $want = min($thisMonth, '2027-02-01');
    check('fit without the old task: to Jun 2027, from this month (so today shows) or Feb 2027', $d['from'] === $want && $d['to'] === '2027-06-30', $d['from'] . ' - ' . $d['to']);
    check('...in month ticks', !str_starts_with($d['ticks'][0]['label'], 'Q') && end($d['ticks'])['label'] === DateFmt::render(new DateTime('2027-06-01'), 'MON YYYY'), json_encode(array_column($d['ticks'], 'label')));
    $r = $gantt(['window' => 'range'], ['from_date' => '2027-01-01', 'to_date' => '2027-03-31']);
    check('range: the pack\'s own period', $r['from'] === '2027-01-01' && $r['to'] === '2027-03-31');

    echo "A project with no dates\n";
    $bare = $projects[] = ProjectsService::createProject($conn, $ctx, ['name' => 'ZZPG Not planned yet'], null);
    $b = $row($gantt([]), projectCode($bare));
    check('it still has a row, with no bar', $b !== null && $b['bars'] === []);
    check('the block says what it shows', $d['kind'] === 'gantt' && $d['snapshot'] === true && $d['todayLabel'] !== '' && $d['noDates'] !== '');
} catch (Throwable $e) {
    check('no unexpected error', false, $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($projects as $p) { try { ProjectsService::deleteProject($conn, $ctx, $p); } catch (Throwable $e) { echo "  cleanup: $p " . $e->getMessage() . "\n"; } }
    foreach ($tasks as $t) { try { $conn->prepare("DELETE FROM tasks WHERE id = ?")->execute([$t]); } catch (Throwable $e) { echo "  cleanup: task $t\n"; } }
    check('cleaned up', (int)$conn->query("SELECT COUNT(*) FROM projects WHERE name LIKE 'ZZPG%'")->fetchColumn() === 0);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
