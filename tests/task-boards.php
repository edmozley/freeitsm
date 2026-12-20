<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Saved task boards (GH #441 stage 2).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<install> php tests/task-boards.php
 *
 * Through api/tasks/boards.php as two signed-in analysts, over ZZ441 boards removed
 * at the end:
 *   - a board needs a name and at least one column; its config is cleaned, never
 *     stored as sent;
 *   - Only me / A team / Everyone: who sees it - and a team must be one of your own;
 *   - only the owner (or an administrator) can change or delete it;
 *   - GH #584: a saved view also keeps the View group (board or list, columns by, hide
 *     done, card order, subtasks), each value from its fixed list; a view saved without
 *     one keeps none (null), and Update keeps the name, columns and sharing.
 *
 * @wiki Tasks
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/tasks/boards.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- {$detail}" : '') . "\n"; }
}

echo "\nSaved task boards (GH #441)\n" . str_repeat('=', 72) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
$url = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected || $url === '') {
    exit("Set FREEITSM_TEST_DATABASE and FREEITSM_TEST_URL (a throwaway install) - this test writes boards and removes them.\n");
}
if (!taskBoardsReady($conn)) { echo "  SKIP  run Database Verification first: no task_boards\n"; exit(0); }
// Two non-administrators with Tasks, one team the first is in and the second is not.
$people = [];
foreach ($conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 0 ORDER BY id")->fetchAll(PDO::FETCH_COLUMN) as $id) {
    if (analystCanAccessModule($conn, (int)$id, 'tasks')) $people[] = (int)$id;
    if (count($people) === 2) break;
}
$status = array_map('intval', $conn->query("SELECT id FROM task_statuses WHERE is_active = 1 ORDER BY display_order LIMIT 2")->fetchAll(PDO::FETCH_COLUMN));
if (count($people) < 2 || count($status) < 2) { echo "  SKIP  needs two non-administrators with Tasks and two statuses\n"; exit(0); }
[$p1, $p2] = $people;

$sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';
$sessions = [];
$as = function (int $who) use (&$sessions, $sessDir): array {
    if (!isset($sessions[$who])) {
        $sid = 'zz441b' . $who . bin2hex(random_bytes(4)); $csrf = bin2hex(random_bytes(32));
        file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $who . ';analyst_name|s:2:"zz";is_admin|i:0;csrf_token|s:64:"' . $csrf . '";');
        $sessions[$who] = [$sid, $csrf];
    }
    return $sessions[$who];
};
$api = function (int $who, ?array $post = null) use ($url, $as): array {
    [$sid, $csrf] = $as($who);
    $ch = curl_init("$url/api/tasks/boards.php");
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 60];
    if ($post !== null) $o += [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($post), CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf]];
    curl_setopt_array($ch, $o);
    return json_decode((string)curl_exec($ch), true) ?: [];
};
$names = fn(array $r) => array_values(array_filter(array_column($r['boards'] ?? [], 'name'), fn($n) => str_starts_with($n, 'ZZ441')));

$teamId = 0; $made = [];
try {
    $conn->prepare("INSERT INTO teams (name) VALUES (?)")->execute(['ZZ441 Supplier team']);
    $teamId = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO analyst_teams (analyst_id, team_id) VALUES (?, ?)")->execute([$p1, $teamId]);

    $r = $api($p1, ['action' => 'save', 'name' => 'ZZ441 No columns', 'config' => ['statuses' => []]]);
    ok('a board needs at least one column', empty($r['success']), json_encode($r));
    $r = $api($p1, ['action' => 'save', 'name' => '', 'config' => ['statuses' => $status]]);
    ok('...and a name', empty($r['success']));

    $r = $api($p1, ['action' => 'save', 'name' => 'ZZ441 Mine', 'visibility' => 'private',
                    'config' => ['statuses' => [$status[0], 'x', -4], 'filter' => 'everything', 'tag' => '<b>', 'project' => 'none', 'extra' => 1]]);
    $mine = $made[] = (int)($r['id'] ?? 0);
    $b = array_values(array_filter($r['boards'] ?? [], fn($x) => (int)$x['id'] === $mine))[0] ?? null;
    ok('saved, with its config cleaned (bad statuses dropped, filter my, no tag, project none, nothing extra)',
        $b && $b['config'] === ['statuses' => [$status[0]], 'filter' => 'my', 'tag' => '', 'project' => 'none', 'jml' => '', 'view' => null], json_encode($b['config'] ?? $r));

    // GH #584: the View group's settings.
    $r = $api($p1, ['action' => 'save', 'name' => 'ZZ441 Open work', 'visibility' => 'private',
                    'config' => ['statuses' => $status, 'filter' => 'all',
                                 'view' => ['mode' => 'list', 'group' => 'analyst', 'hide_done' => 1, 'sort' => 'due', 'subtasks' => 'open', 'colour' => 'red']]]);
    $ow = $made[] = (int)($r['id'] ?? 0);
    $b = array_values(array_filter($r['boards'] ?? [], fn($x) => (int)$x['id'] === $ow))[0] ?? null;
    ok('GH #584: a view keeps the View settings (and nothing extra)',
        $b && $b['config']['view'] === ['mode' => 'list', 'group' => 'analyst', 'hide_done' => true, 'sort' => 'due', 'subtasks' => 'open'], json_encode($b['config'] ?? $r));
    $r = $api($p1, ['action' => 'save', 'name' => 'ZZ441 Odd values', 'config' => ['statuses' => $status,
                    'view' => ['mode' => 'grid', 'group' => 'x', 'hide_done' => 0, 'sort' => 'random', 'subtasks' => 'some']]]);
    $made[] = $odd = (int)($r['id'] ?? 0);
    $b = array_values(array_filter($r['boards'] ?? [], fn($x) => (int)$x['id'] === $odd))[0] ?? null;
    ok('...unknown values fall back to the defaults (board, status, shown, manual, all)',
        $b && $b['config']['view'] === ['mode' => 'board', 'group' => 'status', 'hide_done' => false, 'sort' => 'manual', 'subtasks' => 'all'], json_encode($b['config'] ?? $r));
    // Update this view: what the screen sends - same name, columns and sharing, new view and filter.
    $r = $api($p1, ['action' => 'save', 'id' => $ow, 'name' => 'ZZ441 Open work', 'visibility' => 'private',
                    'config' => ['statuses' => $status, 'filter' => 'my', 'view' => ['mode' => 'board', 'group' => 'status', 'hide_done' => true, 'sort' => 'manual', 'subtasks' => 'none']]]);
    $b = array_values(array_filter($r['boards'] ?? [], fn($x) => (int)$x['id'] === $ow))[0] ?? null;
    ok('...and Update this view replaces them in place (same id, same name)',
        $b && $b['name'] === 'ZZ441 Open work' && $b['config']['filter'] === 'my' && $b['config']['view']['subtasks'] === 'none' && $b['config']['view']['mode'] === 'board', json_encode($b ?? $r));
    ok('Only me: the other analyst does not see it', in_array('ZZ441 Mine', $names($api($p1)), true) && !in_array('ZZ441 Mine', $names($api($p2)), true));

    $r = $api($p2, ['action' => 'save', 'name' => 'ZZ441 Not my team', 'visibility' => 'team', 'team_id' => $teamId, 'config' => ['statuses' => $status]]);
    ok('a team board must be for one of your own teams', empty($r['success']), json_encode($r));
    $r = $api($p1, ['action' => 'save', 'name' => 'ZZ441 Team', 'visibility' => 'team', 'team_id' => $teamId, 'config' => ['statuses' => $status]]);
    $made[] = (int)($r['id'] ?? 0);
    ok('A team: its members see it, others do not', !empty($r['success']) && !in_array('ZZ441 Team', $names($api($p2)), true), json_encode($r));
    $conn->prepare("INSERT INTO analyst_teams (analyst_id, team_id) VALUES (?, ?)")->execute([$p2, $teamId]);
    ok('...until they join the team', in_array('ZZ441 Team', $names($api($p2)), true));

    $r = $api($p1, ['action' => 'save', 'name' => 'ZZ441 Everyone', 'visibility' => 'public', 'config' => ['statuses' => $status, 'filter' => 'all']]);
    $pub = $made[] = (int)($r['id'] ?? 0);
    ok('Everyone: the other analyst sees it, marked as someone else\'s', ($x = array_values(array_filter($api($p2)['boards'] ?? [], fn($b) => (int)$b['id'] === $pub))[0] ?? null) && $x['mine'] === false);
    $r = $api($p2, ['action' => 'save', 'id' => $pub, 'name' => 'ZZ441 Taken over', 'visibility' => 'public', 'config' => ['statuses' => $status]]);
    ok('only the owner can change it', empty($r['success']), json_encode($r));
    $r = $api($p2, ['action' => 'delete', 'id' => $pub]);
    ok('...or delete it', empty($r['success']) && (int)$conn->query("SELECT COUNT(*) FROM task_boards WHERE id = $pub")->fetchColumn() === 1);
    $r = $api($p1, ['action' => 'delete', 'id' => $pub]);
    ok('the owner can delete it', !empty($r['success']) && (int)$conn->query("SELECT COUNT(*) FROM task_boards WHERE id = $pub")->fetchColumn() === 0);
} catch (Throwable $e) {
    ok('the scenario runs: ' . $e->getMessage(), false, $e->getFile() . ':' . $e->getLine());
} finally {
    $conn->exec("DELETE FROM task_boards WHERE name LIKE 'ZZ441%'");
    if ($teamId) { $conn->exec("DELETE FROM analyst_teams WHERE team_id = $teamId"); $conn->exec("DELETE FROM teams WHERE id = $teamId"); }
    foreach ($sessions as [$sid]) @unlink("$sessDir/sess_$sid");
    ok('everything it made is gone again', (int)$conn->query("SELECT COUNT(*) FROM task_boards WHERE name LIKE 'ZZ441%'")->fetchColumn() === 0);
}

echo "\n" . str_repeat('-', 72) . "\n  {$pass} passed, {$fail} failed\n\n";
exit($fail ? 1 : 0);
