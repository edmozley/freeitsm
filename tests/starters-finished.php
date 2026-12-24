<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Discussion #548: when every step of a Starters & leavers case is finished.
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest php tests/starters-finished.php
 *
 * Proves, with ZZ templates, cases and one ZZ workflow (no actions), all removed at the end:
 *   - the template tick is saved and read back, off by default;
 *   - closing the last step through Tasks (announceStatusMove - the board drag) fires
 *     jml.steps_finished ONCE (a history line, the workflow's run count) and, with the
 *     tick, marks the case done; without the tick the case stays open;
 *   - a step closed with no event at all (plain SQL - as a merge or import would) is
 *     caught by sweepFinished(), the background job's pass;
 *   - a step reopened unflags the case, so it can finish again;
 *   - a case with no steps never "finishes".
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../workflow/includes/engine.php';
require_once __DIR__ . '/../includes/starters/service.php';

$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $expected !== DB_NAME) {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at - this test writes cases, tasks and a workflow.\n");
}

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- {$detail}" : '') . "\n"; }
}

$conn = connectToDatabase();
$tag = bin2hex(random_bytes(3));
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$ctx = new ActorContext(actorId: $admin, companyScope: null, source: 'ui', actorName: 'test');
$made = ['templates' => [], 'cases' => [], 'workflows' => []];

try {
    ok('Database Verification has added the columns', StartersService::finishedReady($conn));
    $closed = (int)$conn->query("SELECT id FROM task_statuses WHERE is_closed = 1 ORDER BY id LIMIT 1")->fetchColumn();
    $open   = (int)$conn->query("SELECT id FROM task_statuses WHERE is_closed = 0 ORDER BY id LIMIT 1")->fetchColumn();

    $conn->prepare("INSERT INTO workflows (name, trigger_event, conditions, actions, is_active) VALUES (?, 'jml.steps_finished', '[]', '[]', 1)")
         ->execute(["ZZ-JMLF watcher $tag"]);
    $wf = $made['workflows'][] = (int)$conn->lastInsertId();
    $runs = fn() => (int)$conn->query("SELECT run_count FROM workflows WHERE id = $wf")->fetchColumn();

    $steps = [['title' => 'ZZ-JMLF one', 'due_offset_days' => 0], ['title' => 'ZZ-JMLF two', 'due_offset_days' => 0]];
    $plain = $made['templates'][] = StartersService::saveTemplate($conn, $ctx, ['kind' => 'starter', 'name' => "ZZ-JMLF plain $tag", 'steps' => $steps]);
    $auto  = $made['templates'][] = StartersService::saveTemplate($conn, $ctx, ['kind' => 'starter', 'name' => "ZZ-JMLF auto $tag", 'steps' => $steps, 'auto_done' => true]);
    $byId = [];
    foreach (StartersService::templates($conn, 'starter') as $t) $byId[$t['id']] = $t;
    ok('the tick is off unless asked for, and saved when it is', ($byId[$plain]['auto_done'] ?? null) === false && ($byId[$auto]['auto_done'] ?? null) === true);

    $date = date('Y-m-d', strtotime('+7 days'));
    $open1 = function (int $tpl, string $who) use ($conn, $ctx, $date, $tag, &$made): array {
        $id = StartersService::createCase($conn, $ctx, ['kind' => 'starter', 'person_name' => "ZZ-JMLF $who $tag", 'effective_date' => $date, 'template_id' => $tpl]);
        $made['cases'][] = $id;
        $p = (int)$conn->query("SELECT parent_task_id FROM jml_cases WHERE id = $id")->fetchColumn();
        return [$id, $conn->query("SELECT id FROM tasks WHERE parent_task_id = $p ORDER BY id")->fetchAll(PDO::FETCH_COLUMN)];
    };
    $status = fn(int $id) => (string)$conn->query("SELECT status FROM jml_cases WHERE id = $id")->fetchColumn();
    $flag   = fn(int $id) => $conn->query("SELECT steps_finished_datetime FROM jml_cases WHERE id = $id")->fetchColumn();
    $lines  = fn(int $id) => (int)$conn->query("SELECT COUNT(*) FROM jml_audit WHERE case_id = $id AND field_name = 'steps_finished'")->fetchColumn();
    // Close a step the way the board drag does: the update, then the announcement.
    $closeByScreen = function (int $taskId) use ($conn, $closed, $open) {
        $conn->prepare("UPDATE tasks SET status_id = ? WHERE id = ?")->execute([$closed, $taskId]);
        TasksService::announceStatusMove($conn, $taskId, $open, $closed, true);
    };

    // ---- without the tick: fires once, stays open --------------------------------
    [$c1, $s1] = $open1($plain, 'plain');
    ok('a new case has two steps', count($s1) === 2, (string)count($s1));
    $before = $runs();
    $closeByScreen((int)$s1[0]);
    ok('one step of two closed: nothing yet', $flag($c1) === null && $lines($c1) === 0 && $runs() === $before);
    $closeByScreen((int)$s1[1]);
    ok('the last step closed on the screen: it says so at once (history line, flag)', $flag($c1) !== null && $lines($c1) === 1);
    ok('...and the jml.steps_finished workflow ran', $runs() === $before + 1, $runs() . ' vs ' . ($before + 1));
    ok('...and, without the tick, the case stays open', $status($c1) === 'open');
    StartersService::checkFinished($conn, $c1);
    StartersService::sweepFinished($conn);
    ok('looking again fires nothing more (once per finish)', $lines($c1) === 1 && $runs() === $before + 1);

    // ---- a step reopened, then finished again --------------------------------------
    $conn->prepare("UPDATE tasks SET status_id = ? WHERE id = ?")->execute([$open, (int)$s1[1]]);
    TasksService::announceStatusMove($conn, (int)$s1[1], $closed, $open, false);
    ok('a step reopened: the case is no longer flagged', $flag($c1) === null);
    $closeByScreen((int)$s1[1]);
    ok('...and finishing it again says so again', $lines($c1) === 2 && $flag($c1) !== null);

    // ---- with the tick: marked done ------------------------------------------------
    [$c2, $s2] = $open1($auto, 'auto');
    $closeByScreen((int)$s2[0]);
    ok('with the tick, one step of two: still open', $status($c2) === 'open');
    $closeByScreen((int)$s2[1]);
    ok('with the tick, the last step closed: the case is marked done', $status($c2) === 'done'
       && $conn->query("SELECT completed_datetime FROM jml_cases WHERE id = $c2")->fetchColumn() !== null);
    ok('...recorded in its history as done by nobody (System)', (int)$conn->query("SELECT COUNT(*) FROM jml_audit WHERE case_id = $c2 AND field_name = 'status' AND new_value = 'done' AND analyst_id IS NULL")->fetchColumn() === 1);

    // ---- closed with no event: the background job catches it -------------------------
    [$c3, $s3] = $open1($auto, 'quiet');
    $conn->prepare("UPDATE tasks SET status_id = ? WHERE id IN (" . implode(',', array_map('intval', $s3)) . ")")->execute([$closed]);
    ok('steps closed with no event (as a merge or import would): nothing happened yet', $status($c3) === 'open' && $flag($c3) === null);
    $r = StartersService::sweepFinished($conn);
    ok('the background job finds it: flagged and marked done', $flag($c3) !== null && $status($c3) === 'done' && $r['finished'] >= 1 && $r['done'] >= 1, json_encode($r));

    // ---- no steps: never finished -----------------------------------------------------
    $empty = $made['templates'][] = StartersService::saveTemplate($conn, $ctx, ['kind' => 'starter', 'name' => "ZZ-JMLF empty $tag", 'steps' => [], 'auto_done' => true]);
    [$c4] = $open1($empty, 'empty');
    StartersService::checkFinished($conn, $c4);
    ok('a case with no steps is never "finished" by itself', $status($c4) === 'open' && $flag($c4) === null);

    // ---- the job registry knows it -------------------------------------------------------
    require_once __DIR__ . '/../includes/job_registry.php';
    $reg = jobRegistry();
    ok('the background job is registered, needed while a template has the tick', isset($reg['starters_finished']) && ($reg['starters_finished']['needed'])($conn) === true);
} catch (Throwable $e) {
    ok('no unexpected error', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($made['cases'] as $id) {
        $p = $conn->query("SELECT parent_task_id FROM jml_cases WHERE id = $id")->fetchColumn();
        if ($p) {
            $ids = array_merge($conn->query("SELECT id FROM tasks WHERE parent_task_id = " . (int)$p)->fetchAll(PDO::FETCH_COLUMN), [(int)$p]);
            foreach ($ids as $t) {
                foreach (['task_checklists', 'task_audit', 'task_notes', 'task_forms', 'task_history'] as $tbl) {
                    try { $conn->exec("DELETE FROM $tbl WHERE task_id = " . (int)$t); } catch (Throwable $e) { /* not on this install */ }
                }
                $conn->exec("DELETE FROM tasks WHERE id = " . (int)$t);
            }
        }
        $conn->exec("DELETE FROM jml_audit WHERE case_id = $id");
        $conn->exec("DELETE FROM jml_cases WHERE id = $id");
    }
    foreach ($made['templates'] as $id) $conn->exec("DELETE FROM jml_templates WHERE id = $id");
    foreach ($made['workflows'] as $id) {
        try { $conn->exec("DELETE FROM workflow_executions WHERE workflow_id = $id"); } catch (Throwable $e) {}
        $conn->exec("DELETE FROM workflows WHERE id = $id");
    }
    $left = (int)$conn->query("SELECT COUNT(*) FROM jml_cases WHERE person_name LIKE " . $conn->quote("ZZ-JMLF % $tag"))->fetchColumn()
          + (int)$conn->query("SELECT COUNT(*) FROM jml_templates WHERE name LIKE " . $conn->quote("ZZ-JMLF % $tag"))->fetchColumn();
    ok('nothing left behind', $left === 0);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
