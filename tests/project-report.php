<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * The project report (discussion #394) - projects/report.php, includes/projects/report.php.
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest FREEITSM_URL=http://localhost/freeitsm-prtest/ php tests/project-report.php
 *
 * Proves, with a ZZ members-only project (a stage, two tasks, a milestone-free plan, a
 * member with an email address, a risk and a decision) and two ZZ analysts, all removed:
 *   - the choices: the defaults leave risks out; a ticked set is exactly what is ticked;
 *   - the report is built only for someone who may open the project (members-only:
 *     an outsider gets null - "not found" - exactly as the project page refuses them);
 *   - over HTTP the page shows the project, its tasks and its people, and NEVER the
 *     member's email address; risks only when ticked, and never a decision;
 *   - "finished tasks too" unticked leaves the finished task out;
 *   - ?print=1 writes one "printed a project report" line in the project's history;
 *   - an id that does not exist is a 404.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/projects/report.php';

$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $expected !== DB_NAME) {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at - this test writes a project.\n");
}

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- {$detail}" : '') . "\n"; }
}

$conn = connectToDatabase();
$base = rtrim(getenv('FREEITSM_URL') ?: 'http://localhost/' . basename(dirname(__DIR__)) . '/', '/') . '/';
$sessDir = rtrim(getenv('FREEITSM_SESS_DIR') ?: (ini_get('session.save_path') ?: 'c:/wamp64/tmp'), '/\\');
$tag = bin2hex(random_bytes(3));
$made = ['analysts' => [], 'project' => 0, 'tasks' => [], 'sessions' => []];

try {
    // ---- the choices -------------------------------------------------------------
    $d = ProjectReport::options([]);
    ok('by default: overview, plan, timeline, people, tasks - and NOT risks', $d['sections'] === ['overview', 'plan', 'timeline', 'people', 'tasks'] && $d['done'] === true, json_encode($d));
    $s = ProjectReport::options(['set' => 1, 's' => ['tasks', 'raid', 'bogus']]);
    ok('once the panel is used, exactly what is ticked (unknown ones dropped, finished tasks off)', $s['sections'] === ['tasks', 'raid'] && $s['done'] === false, json_encode($s));
    ok('unticking everything is an empty choice, not the defaults', ProjectReport::options(['set' => 1])['sections'] === []);

    // ---- a members-only project ----------------------------------------------------
    $mk = function (string $who, int $admin) use ($conn, $tag, &$made) {
        $conn->prepare("INSERT INTO analysts (username, password_hash, full_name, email, is_active, is_admin) VALUES (?, 'x', ?, ?, 1, ?)")
             ->execute(["zzrep_{$who}_$tag", "ZZREP $who $tag", "zzrep.$who.$tag@example.invalid", $admin]);
        return $made['analysts'][] = (int)$conn->lastInsertId();
    };
    $member = $mk('member', 0); $outsider = $mk('outsider', 0);
    $admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
    $conn->prepare("INSERT INTO projects (name, summary, visibility, owner_analyst_id, created_by_id, methodology, status, start_date, target_end_date) VALUES (?, 'ZZREP summary', 'members', ?, ?, 'staged', 'active', ?, ?)")
         ->execute(["ZZREP Office move $tag", $member, $member, date('Y-m-d', strtotime('-10 days')), date('Y-m-d', strtotime('+40 days'))]);
    $pid = $made['project'] = (int)$conn->lastInsertId();
    $conn->prepare("INSERT INTO project_stages (project_id, kind, name, start_date, end_date, position, status) VALUES (?, 'stage', ?, ?, ?, 1, 'active')")
         ->execute([$pid, "ZZREP Build $tag", date('Y-m-d', strtotime('-10 days')), date('Y-m-d', strtotime('+20 days'))]);
    $stage = (int)$conn->lastInsertId();
    $closed = (int)$conn->query("SELECT id FROM task_statuses WHERE is_closed = 1 ORDER BY id LIMIT 1")->fetchColumn();
    $open   = (int)$conn->query("SELECT id FROM task_statuses WHERE is_closed = 0 ORDER BY id LIMIT 1")->fetchColumn();
    foreach ([["ZZREP open task $tag", $open], ["ZZREP finished task $tag", $closed]] as [$title, $st]) {
        $conn->prepare("INSERT INTO tasks (title, created_by_id, project_id, project_stage_id, status_id, assigned_analyst_id, due_date) VALUES (?, ?, ?, ?, ?, ?, ?)")
             ->execute([$title, $member, $pid, $stage, $st, $member, date('Y-m-d', strtotime('+5 days'))]);
        $made['tasks'][] = (int)$conn->lastInsertId();
    }
    $conn->prepare("INSERT INTO project_members (project_id, analyst_id) VALUES (?, ?)")->execute([$pid, $member]);
    try {
        $conn->prepare("INSERT INTO project_raid (project_id, type, title, probability, impact, status, raised_by_id) VALUES (?, 'risk', ?, 3, 4, 'open', ?)")->execute([$pid, "ZZREP risk $tag", $member]);
        $conn->prepare("INSERT INTO project_raid (project_id, type, title, status, raised_by_id) VALUES (?, 'decision', ?, 'open', ?)")->execute([$pid, "ZZREP decision $tag", $member]);
        $raidReady = true;
    } catch (Throwable $e) {
        $raidReady = false;
        echo "  note: no RAID log here ({$e->getMessage()})\n";
    }

    $ctxFor = fn(int $a) => new ActorContext(actorId: $a, companyScope: null, source: 'ui', actorName: 'test');
    ok('a member gets the report', ProjectReport::build($conn, $ctxFor($member), $pid, $d) !== null);
    ok('an outsider of a members-only project gets nothing (not found)', ProjectReport::build($conn, $ctxFor($outsider), $pid, $d) === null);
    ok('a project that does not exist gets nothing', ProjectReport::build($conn, $ctxFor($admin), 999999999, $d) === null);

    // ---- over HTTP, as the page ----------------------------------------------------------
    $sid = 'zzrep' . bin2hex(random_bytes(5));
    $made['sessions'][] = $sid;
    file_put_contents("$sessDir/sess_$sid", 'analyst_id|' . serialize($admin) . 'analyst_name|' . serialize('ZZ test') . 'is_admin|' . serialize(1) . 'csrf_token|' . serialize(bin2hex(random_bytes(32))));
    $get = function (string $qs) use ($base, $sid): array {
        $ch = curl_init($base . 'projects/report.php?' . $qs);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_COOKIE => 'PHPSESSID=' . $sid]);
        $b = (string)curl_exec($ch);
        return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), $b];
    };
    [$code, $html] = $get("id=$pid");
    ok('the page opens (200)', $code === 200, (string)$code);
    ok('...with the project, its stage and its tasks', str_contains($html, "ZZREP Office move $tag") && str_contains($html, "ZZREP Build $tag")
       && str_contains($html, "ZZREP open task $tag") && str_contains($html, "ZZREP finished task $tag"));
    ok('...and its people, by name', str_contains($html, "ZZREP member $tag"));
    ok('...but NEVER an email address', !str_contains($html, "zzrep.member.$tag@example.invalid") && !preg_match('/[a-z0-9._-]+@example\.invalid/i', $html));
    ok('...and, by default, no risks', !str_contains($html, "ZZREP risk $tag"));
    ok('no PHP warning or error on the page', !preg_match('/(Warning|Notice|Fatal error|Deprecated)<\/b>:/', $html));
    if ($raidReady) {
        [, $h2] = $get(http_build_query(['id' => $pid, 'set' => 1, 's' => ['raid']]));
        ok('ticked: the open risk is in', str_contains($h2, "ZZREP risk $tag"));
        ok('...but a decision never is (it is not something that could go wrong)', !str_contains($h2, "ZZREP decision $tag"));
    }
    [, $h3] = $get(http_build_query(['id' => $pid, 'set' => 1, 's' => ['tasks']]));
    ok('"Finished tasks too" unticked: only the open task', str_contains($h3, "ZZREP open task $tag") && !str_contains($h3, "ZZREP finished task $tag"));

    $lines = fn() => (int)$conn->query("SELECT COUNT(*) FROM project_audit WHERE project_id = $pid AND field_name = 'report_printed'")->fetchColumn();
    ok('looking at the report records nothing', $lines() === 0);
    $get("id=$pid&print=1");
    ok('printing (print=1) records one line in the project\'s history, by the reader', $lines() === 1
       && (int)$conn->query("SELECT analyst_id FROM project_audit WHERE project_id = $pid AND field_name = 'report_printed'")->fetchColumn() === $admin);

    [$code404] = $get('id=999999999');
    ok('an id that does not exist is a 404', $code404 === 404, (string)$code404);
} catch (Throwable $e) {
    ok('no unexpected error', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $pid = (int)$made['project'];
    foreach ($made['tasks'] as $t) { try { $conn->exec("DELETE FROM task_audit WHERE task_id = $t"); } catch (Throwable $e) {} $conn->exec("DELETE FROM tasks WHERE id = $t"); }
    if ($pid) {
        foreach (['project_raid', 'project_members', 'project_stages', 'project_audit'] as $tbl) { try { $conn->exec("DELETE FROM $tbl WHERE project_id = $pid"); } catch (Throwable $e) {} }
        $conn->exec("DELETE FROM projects WHERE id = $pid");
    }
    foreach ($made['analysts'] as $a) $conn->exec("DELETE FROM analysts WHERE id = $a");
    foreach ($made['sessions'] as $s) @unlink("$sessDir/sess_$s");
    $left = (int)$conn->query("SELECT COUNT(*) FROM projects WHERE name LIKE " . $conn->quote("ZZREP % $tag"))->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM tasks WHERE title LIKE " . $conn->quote("ZZREP % $tag"))->fetchColumn();
    ok('nothing left behind', $left === 0);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
