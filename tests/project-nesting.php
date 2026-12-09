<?php
/* 🔴 NEVER OVER THE WEB. See tests/web-exposure-guard.php. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Nested projects (6.4.0) - wiki Project-Numbering-Nesting-Accounts-Design stage 2.
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest php tests/project-nesting.php
 *
 * The rule that matters, proven both ways: the team of a project ABOVE a members-only
 * project may SEE it - through the one-project check (projectVisibleTo, what opening a
 * project asks) AND the list filter (projectVisibleSql, what the portfolio, search,
 * REST and AI tools ask) - but may NOT CHANGE it (projectCanChange). Then the tree
 * rules the service enforces: you must see and change a parent to use it, never a
 * loop or itself, at most 4 levels counting what is beneath, and a parent with
 * sub-projects cannot be deleted.
 *
 * Tree:  TOP (members-only; the DIRECTOR is a member)
 *          └ DEPT (members-only; STAFF is a member)
 *              └ TEAM (members-only; nobody)
 *        SIB (members-only, no parent; nobody) - a control: the director must NOT see it.
 *
 * ZZNEST analysts and projects, all deleted in finally; the change policy restored.
 */
chdir(__DIR__ . '/..');
$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = ''): void { global $pass, $fail; echo ($ok ? '  [PASS] ' : '  [FAIL] ') . $what . ($ok || $detail === '' ? '' : "  <- $detail") . "\n"; $ok ? $pass++ : $fail++; }
/** The message a refused call gave, or null when it was not refused. */
function refusal(callable $fn): ?string { try { $fn(); return null; } catch (ServiceError $e) { return $e->getMessage(); } }

$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected) { echo "(skipped: set FREEITSM_TEST_DATABASE)\n"; exit(0); }
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/tenancy.php';
require_once 'includes/services/projects.php';
require_once 'includes/projects/settings.php';
require_once 'includes/projects/visibility.php';
require_once 'includes/projects/hierarchy.php';
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: config.php does not use $expected)\n"; exit(0); }
if (!projectHierarchyReady($conn) || !projectVisibilityReady($conn)) { echo "(skipped: run Database Verification first)\n"; exit(1); }

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_admin = 1 AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
$_SESSION = ['analyst_id' => $admin, 'analyst_name' => 'ZZNEST test', 'is_admin' => 1];
$adminCtx = ActorContext::fromSession($conn);
$policyBefore = projectSetting($conn, 'project_change_policy');

$projects = []; $analysts = [];
$tag = bin2hex(random_bytes(3));
$person = function (string $who) use ($conn, $tag, &$analysts) {
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_tenants, can_access_all_modules) VALUES (?, '!', ?, ?, 1, 0, 1, 1)")
         ->execute(["zznest_{$who}_$tag", "ZZNEST $who", "zznest_{$who}_$tag@example.com"]);
    return $analysts[] = (int)$conn->lastInsertId();
};
$ctxFor = function (int $id) use ($conn) {
    $_SESSION = ['analyst_id' => $id, 'analyst_name' => 'ZZNEST', 'is_admin' => 0];
    return ActorContext::fromSession($conn);
};
$make = function (string $name, ?int $parent = null) use ($conn, $adminCtx, &$projects) {
    $in = ['name' => 'ZZNEST ' . $name, 'visibility' => 'members', 'owner_analyst_id' => null];
    if ($parent) $in['parent_project_id'] = $parent;
    return $projects[] = ProjectsService::createProject($conn, $adminCtx, $in, null);
};
$member = function (int $projectId, int $analystId) use ($conn) {
    $conn->prepare("INSERT INTO project_members (project_id, analyst_id) VALUES (?, ?)")->execute([$projectId, $analystId]);
};
$row = function (int $id) use ($conn) {
    $st = $conn->prepare("SELECT * FROM projects WHERE id = ?"); $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC);
};
/** Which of $ids the list filter lets $analyst see. */
$listed = function (int $analyst, array $ids) use ($conn) {
    [$sql, $args] = projectVisibleSql($conn, $analyst, 'p');
    $st = $conn->prepare("SELECT p.id FROM projects p WHERE p.id IN (" . implode(',', array_map('intval', $ids)) . ")$sql ORDER BY p.id");
    $st->execute($args);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
};

echo "\nNested projects\n" . str_repeat('=', 70) . "\n";
try {
    projectSettingWrite($conn, 'project_change_policy', 'team');
    $director = $person('director'); $staff = $person('staff'); $outsider = $person('outsider');

    $top  = $make('top');
    $dept = $make('dept', $top);
    $team = $make('team', $dept);
    $sib  = $make('sibling');
    $member($top, $director);
    $member($dept, $staff);
    $all = [$top, $dept, $team, $sib];

    check('created with a parent: DEPT sits inside TOP, TEAM inside DEPT',
        projectParentId($conn, $dept) === $top && projectParentId($conn, $team) === $dept);
    check('ancestors nearest first, levels counted from the top',
        projectAncestorIds($conn, $team) === [$dept, $top] && projectLevel($conn, $team) === 3 && projectLevel($conn, $top) === 1);
    check('descendants of TOP are DEPT and TEAM, height below is 2',
        array_values(array_diff(projectDescendantIds($conn, $top), [])) == [$dept, $team] && projectHeightBelow($conn, $top) === 2);

    echo "\n  Seeing\n";
    check('the director sees TOP, DEPT and TEAM (one-project check)',
        projectVisibleTo($conn, $director, $row($top)) && projectVisibleTo($conn, $director, $row($dept)) && projectVisibleTo($conn, $director, $row($team)));
    check('...and the list filter agrees', $listed($director, $all) === [$top, $dept, $team], json_encode($listed($director, $all)));
    check('CONTROL: the director does not see SIB, outside the tree', !projectVisibleTo($conn, $director, $row($sib)));
    check('staff see DEPT and TEAM beneath it, but not TOP above it',
        $listed($staff, $all) === [$dept, $team] && !projectVisibleTo($conn, $staff, $row($top)), json_encode($listed($staff, $all)));
    check('CONTROL: an outsider sees none of them', $listed($outsider, $all) === [] && !projectVisibleTo($conn, $outsider, $row($team)));
    check('opening through the service follows it: the director opens TEAM, the outsider gets not found',
        refusal(fn() => ProjectsService::loadForActor($conn, $ctxFor($director), $team)) === null
        && refusal(fn() => ProjectsService::loadForActor($conn, $ctxFor($outsider), $team)) === 'Project not found.');

    echo "\n  Changing\n";
    check('the director may change TOP (a member of it)', projectCanChange($conn, $director, $row($top)));
    check('...but NOT DEPT or TEAM beneath it - seeing only', !projectCanChange($conn, $director, $row($dept)) && !projectCanChange($conn, $director, $row($team)));
    check('...and the service refuses the director editing DEPT',
        refusal(fn() => ProjectsService::updateProject($conn, $ctxFor($director), $dept, ['goal' => 'x'])) !== null);
    check('staff may change DEPT but not TEAM', projectCanChange($conn, $staff, $row($dept)) && !projectCanChange($conn, $staff, $row($team)));

    echo "\n  The tree rules\n";
    check('refused: a project inside itself',
        str_contains((string)refusal(fn() => ProjectsService::updateProject($conn, $adminCtx, $dept, ['parent_project_id' => $dept])), 'itself'));
    check('refused: a loop (TOP inside TEAM, which is beneath it)',
        str_contains((string)refusal(fn() => ProjectsService::updateProject($conn, $adminCtx, $top, ['parent_project_id' => $team])), 'beneath'));
    $lvl4 = $make('level4', $team);
    check('a 4th level is allowed', projectLevel($conn, $lvl4) === 4);
    check('refused: a 5th level', str_contains((string)refusal(fn() => ProjectsService::createProject($conn, $adminCtx, ['name' => 'ZZNEST too deep', 'parent_project_id' => $lvl4], null)), 'levels'));
    $twoDeep = $make('twodeep');
    $make('twodeep-child', $twoDeep);
    check('refused: moving a project WITH a sub-project under level 3 (would make 5 levels)',
        str_contains((string)refusal(fn() => ProjectsService::updateProject($conn, $adminCtx, $twoDeep, ['parent_project_id' => $team])), 'levels'));
    check('refused: staff using TOP as a parent (they cannot see it)',
        refusal(fn() => ProjectsService::updateProject($conn, $ctxFor($staff), $dept, ['parent_project_id' => $sib])) !== null
        && str_contains((string)refusal(fn() => ProjectsService::createProject($conn, $ctxFor($staff), ['name' => 'ZZNEST staff new', 'parent_project_id' => $top], null)), 'not found'));
    $mine = $make('staff-own');
    $member($mine, $staff);
    check('refused: the director putting a project inside DEPT, which they can see but not change',
        str_contains((string)refusal(fn() => ProjectsService::createProject($conn, $ctxFor($director), ['name' => 'ZZNEST dir new', 'parent_project_id' => $dept], null)), 'change'));
    ProjectsService::updateProject($conn, $ctxFor($staff), $mine, ['parent_project_id' => $dept]);
    check('staff may put their own project inside DEPT (they can change both)', projectParentId($conn, $mine) === $dept);
    check('...and the director can now see it', projectVisibleTo($conn, $director, $row($mine)));
    ProjectsService::updateProject($conn, $ctxFor($staff), $mine, ['parent_project_id' => null]);
    check('taking it out again works, and the director loses sight of it',
        projectParentId($conn, $mine) === null && !projectVisibleTo($conn, $director, $row($mine)));
    $hist = $conn->prepare("SELECT COUNT(*) FROM project_audit WHERE project_id = ? AND field_name = 'parent_project_id'");
    $hist->execute([$mine]);
    check('the history records both moves', (int)$hist->fetchColumn() === 2);

    echo "\n  Roll-up and the parent list\n";
    $budget = function (int $pid, float $planned, float $actual) use ($conn) {
        $conn->prepare("INSERT INTO project_budget_lines (project_id, title, planned_amount, actual_amount) VALUES (?, 'ZZNEST line', ?, ?)")->execute([$pid, $planned, $actual]);
    };
    $dates = function (int $pid, string $start, string $end) use ($conn) {
        $conn->prepare("UPDATE projects SET start_date = ?, target_end_date = ? WHERE id = ?")->execute([$start, $end, $pid]);
    };
    $budget($top, 1000, 100); $budget($dept, 600, 200); $budget($team, 500, 50);
    $dates($top, '2027-01-10', '2027-06-30'); $dates($dept, '2027-01-01', '2027-05-31'); $dates($team, '2027-02-01', '2027-12-31');
    $n = projectNestDetail($conn, $row($top), $director);
    check('the director on TOP: own 1000, beneath 600 + 500, total adds up, nothing hidden',
        $n['rollup']['own']['planned'] == 1000 && $n['rollup']['beneath']['planned'] == 1100 && $n['rollup']['total']['planned'] == 2100 && $n['hidden'] === 0,
        json_encode($n['rollup']));
    check('...dates run from the earliest start to the latest end', $n['rollup']['total']['start'] === '2027-01-01' && $n['rollup']['total']['end'] === '2027-12-31');
    check("...and it warns: what sits beneath plans more than the top's own budget", $n['rollup']['over_budget'] === true);
    check('...one child listed directly beneath (DEPT), with what sits under it', count($n['children']) === 1 && $n['children'][0]['id'] === $dept && $n['children'][0]['sub_count'] === 1);
    $conn->prepare("UPDATE projects SET visibility = 'everyone' WHERE id = ?")->execute([$top]);
    $nOut = projectNestDetail($conn, $row($top), $outsider);
    check('an outsider on a public TOP: nothing beneath is listed OR counted - only how many are hidden',
        $nOut['children'] === [] && $nOut['rollup'] === null && $nOut['hidden'] === 3, json_encode([$nOut['hidden'], $nOut['rollup']]));
    $conn->prepare("UPDATE projects SET visibility = 'members' WHERE id = ?")->execute([$top]);
    $nStaff = projectNestDetail($conn, $row($team), $staff);
    check('the breadcrumb shows only what the person may open (staff on TEAM: DEPT, not TOP)',
        array_column($nStaff['ancestors'], 'id') === [$dept], json_encode($nStaff['ancestors']));
    $optsStaff = array_column(projectParentOptions($conn, $staff, $mine), 'id');
    check('parent list for staff: DEPT (they can change it), never TOP (cannot see) or TEAM (cannot change)',
        in_array($dept, $optsStaff, true) && !in_array($top, $optsStaff, true) && !in_array($team, $optsStaff, true), json_encode($optsStaff));
    $optsAdmin = array_column(projectParentOptions($conn, $admin, $dept), 'id');
    check('parent list never offers the project itself or anything beneath it, nor a full level 4',
        !in_array($dept, $optsAdmin, true) && !in_array($team, $optsAdmin, true) && !in_array($lvl4, $optsAdmin, true) && in_array($sib, $optsAdmin, true));

    echo "\n  Deleting\n";
    check('refused: deleting TOP while it has a sub-project',
        str_contains((string)refusal(fn() => ProjectsService::deleteProject($conn, $adminCtx, $top)), 'sub-project'));
    check('...and nothing was deleted', $row($top) !== false && $row($dept) !== false);
} catch (Throwable $e) {
    check('no unexpected error', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if ($projects) {
        $in = implode(',', array_map('intval', $projects));
        $conn->exec("UPDATE projects SET parent_project_id = NULL WHERE id IN ($in)");
        foreach (array_reverse($projects) as $pid) {
            try { ProjectsService::deleteProject($conn, $adminCtx, $pid); } catch (Throwable $e) { echo "  cleanup: project $pid: " . $e->getMessage() . "\n"; }
        }
    }
    foreach ($analysts as $a) {
        $conn->prepare("DELETE FROM project_members WHERE analyst_id = ?")->execute([$a]);
        $conn->prepare("DELETE FROM analysts WHERE id = ?")->execute([$a]);
    }
    projectSettingWrite($conn, 'project_change_policy', (string)$policyBefore);
    $left = (int)$conn->query("SELECT COUNT(*) FROM projects WHERE name LIKE 'ZZNEST %'")->fetchColumn();
    check('cleaned up', $left === 0, "$left left");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
