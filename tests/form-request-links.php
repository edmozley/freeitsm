<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * A ticket or task made by a form keeps the way back to its request (GH #426).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> php tests/form-request-links.php
 *
 * Pins:
 *   - entityLink('form_submission', N) is forms/submissions.php?sub=N - by id, and
 *     the page finds the form itself (forms/submissions.php reads ?sub alone);
 *   - a form's "What happens next" Create a task, run through the real
 *     WorkflowEngine::runActionList() with the submission in the payload, stores
 *     tasks.source_submission_id; the same action with no submission stores none;
 *   - the ticket detail and the task detail read the request with the form's name,
 *     and send the link only to analysts with Forms (checked in the source: both
 *     endpoints need a session).
 * Its rows are named ZZ426 and removed at the end (the engine has its own connection).
 *
 * @wiki Forms-Developer-Guide
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/entity_links.php';
require_once __DIR__ . '/../workflow/includes/engine.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail ? "  <- {$detail}" : '') . "\n"; }
}

echo "\nForms: the request behind a ticket or task (GH #426)\n" . str_repeat('=', 70) . "\n";
ok('a submission links by its id', entityLink('form_submission', 42) === 'forms/submissions.php?sub=42', (string)entityLink('form_submission', 42));
ok('...and never for a non-id', entityLink('form_submission', 0) === null);
$page = file_get_contents(__DIR__ . '/../forms/submissions.php');
ok('the submissions page finds the form from ?sub alone', str_contains($page, "SELECT form_id FROM form_submissions WHERE id = ?") && str_contains($page, "params.get('id') || <?php echo \$subFormId"));
$detail = file_get_contents(__DIR__ . '/../api/tickets/get_email_detail.php');
ok('the ticket detail sends the link only with Forms', (bool)preg_match("/source_request.*?analystCanAccessModule\\(\\\$conn, \\(int\\)\\\$_SESSION\\['analyst_id'\\], 'forms'\\)/s", $detail));
$taskGet = file_get_contents(__DIR__ . '/../api/tasks/get.php');
ok('the task detail sends the link only with Forms', (bool)preg_match("/source_request.*?analystCanAccessModule\\(\\\$conn, \\(int\\)\\\$_SESSION\\['analyst_id'\\], 'forms'\\)/s", $taskGet));

$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at - this test writes forms, submissions and tasks (and rolls them back).\n");
}
try { $conn->query("SELECT source_submission_id FROM tasks LIMIT 0"); }
catch (PDOException $e) { echo "  SKIP  run Database Verification first: no tasks.source_submission_id\n"; exit(0); }

// TRAP: WorkflowEngine runs on its OWN connection, so a transaction here neither
// sees what it writes nor rolls it back (the first version of this test left tasks
// behind). Everything is named ZZ426 and removed in the finally block instead.
$made = ['forms' => [], 'tasks' => []];
try {
    $conn->prepare("INSERT INTO forms (title) VALUES (?)")->execute(['ZZ426 New laptop']);
    $formId = (int)$conn->lastInsertId();
    $made['forms'][] = $formId;
    $conn->prepare("INSERT INTO form_submissions (form_id) VALUES (?)")->execute([$formId]);
    $subId = (int)$conn->lastInsertId();

    $run = WorkflowEngine::runActionList('ZZ426 New laptop', 'form.submitted',
        [['type' => 'create_task', 'args' => ['title' => 'ZZ426 Order the laptop']]],
        ['submission' => ['id' => $subId, 'fields' => []], 'form' => ['id' => $formId, 'name' => 'ZZ426 New laptop']]);
    $taskId = (int)($run['steps'][0]['result']['task_id'] ?? 0);
    if ($taskId) $made['tasks'][] = $taskId;
    ok('the form\'s Create a task makes a task', $taskId > 0, json_encode($run));
    $src = $taskId ? $conn->query("SELECT source_submission_id FROM tasks WHERE id = $taskId")->fetchColumn() : false;
    ok('...which remembers the request it came from', (int)$src === $subId, var_export($src, true));

    $run2 = WorkflowEngine::runActionList('ZZ426 plain', 'zz.manual',
        [['type' => 'create_task', 'args' => ['title' => 'ZZ426 Not from a form']]], []);
    $t2 = (int)($run2['steps'][0]['result']['task_id'] ?? 0);
    if ($t2) $made['tasks'][] = $t2;
    $src2 = $t2 ? $conn->query("SELECT source_submission_id FROM tasks WHERE id = $t2")->fetchColumn() : false;
    ok('a task made with no submission in the run has none', $t2 > 0 && $src2 === null, var_export($src2, true));
} catch (Throwable $e) {
    ok('the scenario runs: ' . $e->getMessage(), false, $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($made['tasks'] as $id) $conn->prepare("DELETE FROM tasks WHERE id = ?")->execute([$id]);
    $conn->exec("DELETE FROM workflow_executions WHERE workflow_name LIKE 'ZZ426%'");
    foreach ($made['forms'] as $id) {
        $conn->prepare("DELETE FROM form_submissions WHERE form_id = ?")->execute([$id]);
        $conn->prepare("DELETE FROM forms WHERE id = ?")->execute([$id]);
    }
    $left = (int)$conn->query("SELECT COUNT(*) FROM tasks WHERE title LIKE 'ZZ426%'")->fetchColumn();
    ok('everything it made is gone again', $left === 0, (string)$left);
}

echo "\n" . str_repeat('-', 70) . "\n  {$pass} passed, {$fail} failed\n\n";
exit($fail ? 1 : 0);
