<?php
/* 🔴 NEVER OVER THE WEB. See tests/web-exposure-guard.php. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Projects - strategic alignment (GH #592): a scope item contributes to an objective in a
 * project it sits inside.
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest php tests/project-alignment.php
 *
 * Tree:  PLAN (objectives: Grow, Save, Old [dropped])
 *          └ YEAR (deliverable: Website)
 *              └ TEAM (deliverable: Login page; members-only, nobody on it)
 *        SIB (no parent; item: Other) - never an objective for YEAR.
 *
 * Only upwards (a sibling's item, a dropped objective, an item that does not exist:
 * refused); many to many; the objective lists its deliverables from every level below,
 * with status; a project the reader may not see is left out of every list - and saving
 * never removes a link they could not see. ZZALIGN projects and analyst, deleted in finally.
 */
chdir(__DIR__ . '/..');
$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = ''): void { global $pass, $fail; echo ($ok ? '  [PASS] ' : '  [FAIL] ') . $what . ($ok || $detail === '' ? '' : "  <- $detail") . "\n"; $ok ? $pass++ : $fail++; }
function refusal(callable $fn): ?string { try { $fn(); return null; } catch (ServiceError $e) { return $e->getMessage(); } }

$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected) { echo "(skipped: set FREEITSM_TEST_DATABASE)\n"; exit(0); }
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/tenancy.php';
require_once 'includes/services/projects.php';
require_once 'includes/services/project_tools.php';
require_once 'includes/projects/alignment.php';
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: config.php does not use $expected)\n"; exit(0); }
if (!projectAlignmentReady($conn)) { echo "(skipped: run Database Verification first)\n"; exit(1); }

$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_admin = 1 AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
$_SESSION = ['analyst_id' => $admin, 'analyst_name' => 'ZZALIGN test', 'is_admin' => 1];
$ctx = ActorContext::fromSession($conn);
$projects = []; $analysts = []; $keyIds = [];
$tag = bin2hex(random_bytes(3));
$make = function (string $name, ?int $parent = null, string $vis = 'everyone') use ($conn, $ctx, &$projects) {
    $in = ['name' => 'ZZALIGN ' . $name, 'visibility' => $vis, 'owner_analyst_id' => null];
    if ($parent) $in['parent_project_id'] = $parent;
    return $projects[] = ProjectsService::createProject($conn, $ctx, $in, null);
};
$item = fn(int $pid, string $title, string $status = 'agreed') => ProjectToolsService::saveItem($conn, $ctx, $pid, ['title' => "ZZALIGN $title", 'status' => $status]);
$titles = fn(array $rows) => array_map(fn($r) => str_replace('ZZALIGN ', '', $r['title']), $rows);

try {
    echo "\nThe tree\n";
    $plan = $make('Plan');
    $year = $make('Year', $plan);
    $team = $make('Team', $year, 'members');
    $sib  = $make('Sibling');
    $grow = $item($plan, 'Grow'); $save = $item($plan, 'Save'); $old = $item($plan, 'Old', 'dropped');
    $web = $item($year, 'Website'); $login = $item($team, 'Login page', 'in_progress'); $other = $item($sib, 'Other');

    $al = projectAlignment($conn, $admin, $year);
    check('the objectives on offer are the live items of the projects above', count($al['options']) === 1 && $al['options'][0]['project_id'] === $plan
          && $titles($al['options'][0]['items']) === ['Grow', 'Save'], json_encode($al['options']));
    $al = projectAlignment($conn, $admin, $team);
    check('...from every level above, nearest first', array_column($al['options'], 'project_id') === [$year, $plan], json_encode(array_column($al['options'], 'project_id')));
    check('a project with nothing above has nothing on offer', projectAlignment($conn, $admin, $plan)['options'] === []);

    echo "\nOnly upwards\n";
    check('a sibling\'s item is refused', refusal(fn() => ProjectToolsService::saveItem($conn, $ctx, $year, ['id' => $web, 'contributes_to' => [$other]])) !== null);
    check('a dropped objective is refused', refusal(fn() => ProjectToolsService::saveItem($conn, $ctx, $year, ['id' => $web, 'contributes_to' => [$old]])) !== null);
    check('an objective that does not exist is refused', refusal(fn() => ProjectToolsService::saveItem($conn, $ctx, $year, ['id' => $web, 'contributes_to' => [999999999]])) !== null);
    check('an item in the project below is refused (it is not above)', refusal(fn() => ProjectToolsService::saveItem($conn, $ctx, $year, ['id' => $web, 'contributes_to' => [$login]])) !== null);

    echo "\nMany to many\n";
    ProjectToolsService::saveItem($conn, $ctx, $year, ['id' => $web, 'contributes_to' => [$grow, $save]]);
    ProjectToolsService::saveItem($conn, $ctx, $team, ['id' => $login, 'contributes_to' => [$grow, $web]]);
    $al = projectAlignment($conn, $admin, $year);
    check('a deliverable contributes to two objectives', $titles($al['contributes']->$web ?? []) === ['Grow', 'Save'] || $titles($al['contributes']->$web ?? []) === ['Save', 'Grow'], json_encode($al['contributes']));
    check('...and is itself an objective for the project below', $titles($al['contributors']->$web ?? []) === ['Login page'], json_encode($al['contributors']));
    $al = projectAlignment($conn, $admin, $plan);
    $g = $al['contributors']->$grow ?? [];
    check('the objective lists its deliverables from every level below', count($g) === 2 && in_array('Website', $titles($g), true) && in_array('Login page', $titles($g), true), json_encode($g));
    $lp = array_values(array_filter($g, fn($r) => $r['title'] === 'ZZALIGN Login page'))[0] ?? [];
    check('...each with its status and its project', ($lp['status'] ?? '') === 'in_progress' && ($lp['project_id'] ?? 0) === $team, json_encode($lp));
    $hist = (int)$conn->query("SELECT COUNT(*) FROM project_audit WHERE project_id = $year AND field_name = 'item_contributes'")->fetchColumn();
    check('each link is in the project\'s history', $hist === 2, (string)$hist);

    echo "\nOnly what the reader can see\n";
    $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_tenants, can_access_all_modules) VALUES (?, '!', 'ZZALIGN Reader', ?, 1, 0, 1, 1)")
         ->execute(["zzalign_$tag", "zzalign_$tag@example.com"]);
    $reader = $analysts[] = (int)$conn->lastInsertId();
    check('control: the reader cannot see TEAM (members-only, not on it)', !projectIdVisibleTo($conn, $reader, $team) && projectIdVisibleTo($conn, $reader, $plan));
    $g = projectAlignment($conn, $reader, $plan)['contributors']->$grow ?? [];
    check('a deliverable in a project they cannot see is left out', $titles($g) === ['Website'], json_encode($g));
    // The reader (now on YEAR) saves the list without Save - it goes; only links they can see are theirs to remove.
    $conn->prepare("INSERT INTO project_members (project_id, analyst_id) VALUES (?, ?)")->execute([$year, $reader]);
    $_SESSION = ['analyst_id' => $reader, 'analyst_name' => 'ZZALIGN Reader', 'is_admin' => 0];
    [$added, $removed] = projectSetContributions($conn, $reader, $year, $web, [$grow]);
    check('the reader unticks Save: removed', $removed === ['ZZALIGN Save'] && $added === [], json_encode([$added, $removed]));
    $_SESSION = ['analyst_id' => $admin, 'analyst_name' => 'ZZALIGN test', 'is_admin' => 1];

    if ($base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/')) {
        echo "\nThe REST API\n";
        $key = 'fitsm_' . bin2hex(random_bytes(24));
        $conn->prepare('INSERT INTO api_keys (name, key_prefix, key_hash, analyst_id, permissions, company_ids, created_datetime) VALUES (?, ?, ?, ?, ?, NULL, UTC_TIMESTAMP())')
             ->execute(['ZZALIGN key', substr($key, 0, 12), hash('sha256', $key), $admin, json_encode(['projects' => ['read', 'update']])]);
        $keyIds[] = (int)$conn->lastInsertId();
        $rest = function (string $method, string $path, ?array $body = null) use ($base, $key): array {
            $ch = curl_init("$base/api/v1/index.php?path=" . rawurlencode($path));
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key, 'Content-Type: application/json'], CURLOPT_POSTFIELDS => $body === null ? null : json_encode($body)]);
            $raw = (string)curl_exec($ch);
            return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode($raw, true) ?: ['raw' => substr($raw, 0, 300)]];
        };
        [$st, $j] = $rest('PATCH', "/projects/$year/items/$web", ['contributes_to' => [$grow, $save]]);
        $got = $j['data']['contributes_to'] ?? null; if (is_array($got)) sort($got);
        $want = [$grow, $save]; sort($want);
        check('REST: PATCH contributes_to sets the list, and the item answers with it', $st === 200 && $got === $want, json_encode($j));
        [$st, $j] = $rest('PATCH', "/projects/$year/items/$web", ['contributes_to' => [$other]]);
        check('REST: a sibling\'s item is refused (422)', $st === 422, json_encode($j));
        [$st, $j] = $rest('GET', "/projects/$year/items");
        $row = array_values(array_filter($j['data'] ?? [], fn($r) => (int)$r['id'] === $web))[0] ?? [];
        check('REST: GET items lists contributes_to on each item', count($row['contributes_to'] ?? []) === 2, json_encode($row));
    }

    echo "\nDeleting an item takes its links\n";
    ProjectToolsService::deleteItem($conn, $ctx, $team, $login);
    $left = (int)$conn->query("SELECT COUNT(*) FROM project_item_contributions WHERE item_id = $login OR objective_item_id = $login")->fetchColumn();
    check('the deliverable\'s links went with it', $left === 0, (string)$left);
} finally {
    if ($projects) {
        $in = implode(',', array_map('intval', $projects));
        $conn->exec("UPDATE projects SET parent_project_id = NULL WHERE id IN ($in)");
        foreach (array_reverse($projects) as $pid) {
            try { ProjectsService::deleteProject($conn, $ctx, $pid); } catch (Throwable $e) { echo "  cleanup: project $pid: " . $e->getMessage() . "\n"; }
        }
    }
    foreach ($keyIds as $k) $conn->exec('DELETE FROM api_keys WHERE id = ' . (int)$k);
    foreach ($analysts as $a) {
        $conn->prepare("DELETE FROM project_members WHERE analyst_id = ?")->execute([$a]);
        $conn->prepare("DELETE FROM analysts WHERE id = ?")->execute([$a]);
    }
    $left = (int)$conn->query("SELECT COUNT(*) FROM projects WHERE name LIKE 'ZZALIGN %'")->fetchColumn();
    $links = (int)$conn->query("SELECT COUNT(*) FROM project_item_contributions c LEFT JOIN project_items i ON i.id = c.item_id WHERE i.id IS NULL")->fetchColumn();
    check('cleaned up', $left === 0 && $links === 0, "$left projects, $links orphan links");
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
