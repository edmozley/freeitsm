<?php
/* 🔴 NEVER OVER THE WEB - it writes to the database. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * The People page lists a person's tickets by the same rule as opening them:
 * company AND department (includes/ticket_department_scope.php). An analyst whose
 * team covers one department sees that department's tickets on a person's page,
 * not the other department's - and the company cards count only what they may open.
 *
 *   FREEITSM_TEST_DATABASE=<test db> php tests/people-ticket-departments.php
 *
 * ZZ departments, a ZZ team, two ZZ analysts (one in the team, one in none - so
 * unrestricted), a ZZ person and two ZZ tickets; all removed at the end. Every
 * denial has a positive control, and list, count and analystCanAccessTicket() must agree.
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/tenancy.php';
require_once 'includes/people.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    echo ($cond ? '  ok   ' : '  FAIL ') . $what . ($cond || $detail === '' ? '' : "  <- $detail") . "\n";
    $cond ? $pass++ : $fail++;
}

$expected = getenv('FREEITSM_TEST_DATABASE');
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "(skipped: set FREEITSM_TEST_DATABASE to this install's database)\n"; exit(0); }

$tag = 'ZZPTD' . strtoupper(bin2hex(random_bytes(2)));
$made = ['tickets' => [], 'depts' => [], 'teams' => [], 'analysts' => [], 'users' => []];
try {
    foreach (['In', 'Out'] as $d) {
        $conn->prepare("INSERT INTO departments (name, is_active, created_datetime) VALUES (?, 1, UTC_TIMESTAMP())")->execute(["$tag $d"]);
        $made['depts'][$d] = (int)$conn->lastInsertId();
    }
    $conn->prepare("INSERT INTO teams (name, is_active) VALUES (?, 1)")->execute(["$tag team"]);
    $team = $made['teams'][] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO department_teams (department_id, team_id, created_datetime) VALUES (?, ?, UTC_TIMESTAMP())")->execute([$made['depts']['In'], $team]);

    $mk = function (string $who) use ($conn, $tag, &$made): int {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants, created_datetime)
                        VALUES (?, '!', ?, ?, 1, 0, 1, 1, UTC_TIMESTAMP())")->execute(["$tag$who", "ZZ $who", strtolower("$tag$who@example.invalid")]);
        return $made['analysts'][$who] = (int)$conn->lastInsertId();
    };
    $inTeam = $mk('inteam');
    $free   = $mk('noteam');
    $conn->prepare("INSERT INTO analyst_teams (analyst_id, team_id, created_datetime) VALUES (?, ?, UTC_TIMESTAMP())")->execute([$inTeam, $team]);

    $conn->prepare("INSERT INTO users (email, display_name, is_active, created_at) VALUES (?, ?, 1, UTC_TIMESTAMP())")->execute([strtolower("$tag-person@example.invalid"), "$tag Person"]);
    $person = $made['users'][] = (int)$conn->lastInsertId();

    $open = (int)$conn->query("SELECT id FROM ticket_statuses WHERE is_closed = 0 ORDER BY id LIMIT 1")->fetchColumn();
    $tk = [];
    foreach (['In', 'Out'] as $d) {
        $conn->prepare("INSERT INTO tickets (ticket_number, subject, status_id, department_id, user_id, created_datetime, updated_datetime) VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())")
             ->execute(["$tag-$d", "$tag subject in $d", $open, $made['depts'][$d], $person]);
        $tk[$d] = $made['tickets'][] = (int)$conn->lastInsertId();
    }
    $subjects = fn(?array $detail) => array_column($detail['sections']['tickets']['rows'] ?? [], 'subject');

    echo "A person's page\n";
    $d = personDetail($conn, $inTeam, $person);
    ok('in the team: the ticket in their department is listed', in_array("$tag subject in In", $subjects($d), true), json_encode($subjects($d)));
    ok('in the team: the ticket in the other department is NOT listed', !in_array("$tag subject in Out", $subjects($d), true), json_encode($subjects($d)));
    ok('...and not counted', ($d['sections']['tickets']['total'] ?? -1) === 1, (string)($d['sections']['tickets']['total'] ?? 'none'));
    $f = personDetail($conn, $free, $person);
    ok('POSITIVE CONTROL: in no team (unrestricted): both listed', count(array_intersect(["$tag subject in In", "$tag subject in Out"], $subjects($f))) === 2, json_encode($subjects($f)));

    echo "\nThe list agrees with opening the ticket\n";
    foreach ([[$inTeam, 'in team'], [$free, 'no team']] as [$a, $name]) {
        $listed = $subjects(personDetail($conn, $a, $person));
        foreach (['In', 'Out'] as $dd) {
            ok("$name / $dd: listed === may open", in_array("$tag subject in $dd", $listed, true) === analystCanAccessTicket($conn, $a, $tk[$dd]));
        }
    }

    echo "\nThe company cards count what the reader may open\n";
    $count = function (int $a): int {
        global $conn;
        $n = 0;
        foreach (peopleCompanyCards($conn, $a) as $c) $n += (int)($c['open_tickets'] ?? $c['tickets'] ?? 0);
        return $n;
    };
    $diff = $count($free) - $count($inTeam);
    ok('the team member\'s count leaves out at least the other department\'s ticket', $diff >= 1, "unrestricted - in team = $diff");
} catch (Throwable $e) {
    ok('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($made['tickets'] as $id) $conn->prepare("DELETE FROM tickets WHERE id = ?")->execute([$id]);
    foreach ($made['users'] as $id) $conn->prepare("DELETE FROM users WHERE id = ?")->execute([$id]);
    foreach ($made['analysts'] as $id) { $conn->prepare("DELETE FROM analyst_teams WHERE analyst_id = ?")->execute([$id]); $conn->prepare("DELETE FROM analysts WHERE id = ?")->execute([$id]); }
    foreach ($made['teams'] as $id) { $conn->prepare("DELETE FROM department_teams WHERE team_id = ?")->execute([$id]); $conn->prepare("DELETE FROM teams WHERE id = ?")->execute([$id]); }
    foreach ($made['depts'] as $id) $conn->prepare("DELETE FROM departments WHERE id = ?")->execute([$id]);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
