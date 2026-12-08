<?php
/* 🔴 NEVER OVER THE WEB - it writes to the database. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * MCP expansion Wave 3 - LMS (wiki MCP-Expansion-Design): training_due over lmsTrainingDueFor()
 * (My Courses' own list) and lmsTeamTrainingDueFor() (LMS managers only).
 *
 *   FREEITSM_TEST_DATABASE=<test db> php tests/mcp-lms-tools.php
 *
 * ZZ analysts (a learner, a teammate, an LMS manager - an administrator), a ZZ team, a ZZ
 * learning group and ZZ courses with deadlines; all removed after.
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/mcp/tools.php';
require_once 'includes/lms_access.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    echo ($cond ? '  ok   ' : '  FAIL ') . $what . ($cond || $detail === '' ? '' : '  <- ' . substr(is_string($detail) ? $detail : json_encode($detail), 0, 900)) . "\n";
    $cond ? $pass++ : $fail++;
}

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: set FREEITSM_TEST_DATABASE)\n"; exit(0); }

$tag = 'ZZML' . strtoupper(bin2hex(random_bytes(2)));
$made = ['analysts' => [], 'courses' => [], 'groups' => [], 'teams' => []];
try {
    $mk = function (string $who, int $admin) use ($conn, $tag, &$made): int {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants, created_datetime)
                        VALUES (?, '!', ?, ?, 1, ?, 1, 1, UTC_TIMESTAMP())")->execute(["$tag$who", "ZZ $who", strtolower("$tag$who@example.invalid"), $admin]);
        return $made['analysts'][$who] = (int)$conn->lastInsertId();
    };
    $me = $mk('learner', 0);
    $mate = $mk('mate', 0);
    $boss = $mk('manager', 1);
    $conn->prepare("INSERT INTO teams (name) VALUES (?)")->execute(["$tag Team"]);
    $team = $made['teams'][] = (int)$conn->lastInsertId();
    foreach ([$me, $mate, $boss] as $a) $conn->prepare("INSERT INTO analyst_teams (analyst_id, team_id) VALUES (?, ?)")->execute([$a, $team]);
    $conn->prepare("INSERT INTO lms_learning_groups (name, is_active) VALUES (?, 1)")->execute(["$tag Group"]);
    $grp = $made['groups'][] = (int)$conn->lastInsertId();
    foreach ([$me, $mate] as $a) $conn->prepare("INSERT INTO lms_learning_group_members (group_id, analyst_id) VALUES (?, ?)")->execute([$grp, $a]);

    $course = function (string $title, ?string $deadline) use ($conn, $tag, $grp, &$made): int {
        $conn->prepare("INSERT INTO lms_courses (title, content_type, is_active) VALUES (?, 'native', 1)")->execute(["$tag $title"]);
        $id = $made['courses'][] = (int)$conn->lastInsertId();
        $conn->prepare("INSERT INTO lms_course_assignments (course_id, target_type, group_id, deadline) VALUES (?, 'learning_group', ?, ?)")->execute([$id, $grp, $deadline]);
        return $id;
    };
    $d = fn(string $rel) => date('Y-m-d 00:00:00', strtotime($rel));
    $gdpr = $course('Data protection', $d('+10 days'));
    $fire = $course('Fire safety', $d('-5 days'));
    $phish = $course('Phishing', $d('+3 days'));
    $course('Far away', $d('+200 days'));
    $course('No deadline', null);
    $todayC = $course('Due today', $d('today'));
    $conn->prepare("INSERT INTO lms_progress (analyst_id, learner_type, learner_id, course_id, status) VALUES (?, 'analyst', ?, ?, 'completed')")->execute([$me, $me, $phish]);
    $conn->prepare("INSERT INTO lms_progress (analyst_id, learner_type, learner_id, course_id, status) VALUES (?, 'analyst', ?, ?, 'in_progress')")->execute([$me, $me, $gdpr]);

    $key = fn(int $a) => ['analyst_id' => $a, 'company_scope' => null, 'permissions' => ['mcp' => ['read']]];

    echo "\ntraining_due - mine\n";
    $r = mcpToolTrainingDue($conn, [], $me, $key($me));
    ok('overdue says OVERDUE since', (bool)preg_match('/"' . preg_quote("$tag Fire safety", '/') . '" - OVERDUE since .* \(not started\)/', $r), $r);
    ok('due in 10 days, in progress', str_contains($r, "\"$tag Data protection\" - due") && str_contains($r, '(in progress'), $r);
    ok('due today is due, not overdue (a deadline is a day)', str_contains($r, "\"$tag Due today\" - due "), $r);
    ok('not the finished one, the far one or the one with no deadline', !str_contains($r, "$tag Phishing") && !str_contains($r, "$tag Far away") && !str_contains($r, "$tag No deadline"), $r);
    ok('overdue first', strpos($r, "$tag Fire safety") < strpos($r, "$tag Data protection"), $r);
    ok('days 250 includes the far one', str_contains(mcpToolTrainingDue($conn, ['days' => 250], $me, $key($me)), "$tag Far away"));

    echo "\ntraining_due - team\n";
    ok('a learner may not see the team\'s', str_contains(mcpToolTrainingDue($conn, ['whose' => 'team'], $me, $key($me)), 'Only someone who manages the LMS'));
    $r = mcpToolTrainingDue($conn, ['whose' => 'team'], $boss, $key($boss));
    ok("POSITIVE CONTROL: the LMS manager sees both people's", str_contains($r, "ZZ learner: \"$tag Fire safety\" - OVERDUE") && str_contains($r, "ZZ mate: \"$tag Phishing\""), $r);
    ok("...but not the learner's finished course", !str_contains($r, "ZZ learner: \"$tag Phishing\""), $r);
    ok('...nor the far one', !str_contains($r, "$tag Far away"), $r);

    echo "\nWho is offered it\n";
    $t = mcpTools();
    ok('training_due: LMS, company safe, not sensitive, offered (and to Talk)', ($t['training_due']['module'] ?? '') === 'lms' && !empty($t['training_due']['company_safe'])
        && empty($t['training_due']['sensitive']) && mcpToolAllowed($conn, $key($me), $t['training_due']) && mcpToolAllowed($conn, mcpPersonContext($conn, $me), $t['training_due']));
} catch (Throwable $e) {
    ok('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($made['courses'] as $id) {
        $conn->prepare('DELETE FROM lms_progress WHERE course_id = ?')->execute([$id]);
        $conn->prepare('DELETE FROM lms_course_assignments WHERE course_id = ?')->execute([$id]);
        $conn->prepare('DELETE FROM lms_courses WHERE id = ?')->execute([$id]);
    }
    foreach ($made['groups'] as $id) { $conn->prepare('DELETE FROM lms_learning_group_members WHERE group_id = ?')->execute([$id]); $conn->prepare('DELETE FROM lms_learning_groups WHERE id = ?')->execute([$id]); }
    foreach ($made['teams'] as $id) { $conn->prepare('DELETE FROM analyst_teams WHERE team_id = ?')->execute([$id]); $conn->prepare('DELETE FROM teams WHERE id = ?')->execute([$id]); }
    foreach ($made['analysts'] as $id) $conn->prepare('DELETE FROM analysts WHERE id = ?')->execute([$id]);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
