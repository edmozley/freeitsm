<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Working on a task without leaving the page (GH #556) - the wiring that keeps it safe.
 *
 *   php tests/task-side-panel.php
 *
 * No database, no browser. The behaviour itself was proved on the test install's
 * screens (a 7-step starter case ticked and closed from the case page; a project task's
 * checklist filled and completed from the plan; a change's and a ticket's task opened in
 * place) - see the developer guide. This guards what a later edit could quietly break:
 *
 *  - every host page loads the panel and its CSS;
 *  - the panel opens the REAL editor (tasks/embedded.php?host=tasks), which checks the
 *    task by Tasks' own rule (analystCanAccessTask) - so permissions stay the task's;
 *  - closing asks the frame first, and every message is checked to come from our frame
 *    on our origin;
 *  - the panel writes nothing itself (no POST/fetch of its own);
 *  - the change filter on the tasks list is there.
 */

$ROOT = dirname(__DIR__);
$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- {$detail}" : '') . "\n"; }
}
$read = fn(string $f) => (string)@file_get_contents($ROOT . '/' . $f);

echo "\nHost pages\n";
foreach (['starters/view.php', 'projects/view.php', 'change-management/index.php', 'tickets/index.php'] as $page) {
    $s = $read($page);
    ok("$page loads the panel script", (bool)preg_match('#assets/js/task-side-panel\.js\?v=\d+#', $s));
    ok("$page loads the panel CSS", (bool)preg_match('#assets/css/task-side-panel\.css\?v=\d+#', $s));
}
ok('Starters attaches the panel to the case', strpos($read('assets/js/starters-view.js'), "TaskSidePanel.attach(document.getElementById('jmlCase')") !== false);
ok('Projects attaches it to the project page', strpos($read('assets/js/projects-view.js'), "TaskSidePanel.attach(document.getElementById('prjPage')") !== false);
ok('the project timeline opens it too', strpos($read('assets/js/projects-timeline.js'), 'window.PrjOpenTask(') !== false);
ok('Changes draws its tasks and attaches the panel', strpos($read('assets/js/change-management.js'), 'TaskSidePanel.attach(box') !== false);
ok('a ticket pill goes through openTicketTaskInPlace', strpos($read('assets/js/inbox.js'), 'openTicketTaskInPlace(${ticketId}, ${tk.id})') !== false);

echo "\nThe panel\n";
$js = $read('assets/js/task-side-panel.js');
ok('it opens the real editor (embedded.php?host=tasks)', strpos($js, "tasks/embedded.php?host=tasks&task=") !== false);
ok('which checks the task by Tasks\' own rule', (bool)preg_match("/host'\] \?\? ''\) === 'tasks'.*?analystCanAccessTask/s", $read('tasks/embedded.php')));
ok('closing asks the frame first', strpos($js, "type: 'freeitsm:task-embed:leave'") !== false && strpos($js, 'await mayLeave()') !== false);
ok('messages are checked: our frame, our origin', strpos($js, 'e.source !== frame.contentWindow || e.origin !== location.origin') !== false);
ok('it writes nothing itself', !preg_match("/method:\s*'POST'|fetch\(/", $js));
ok('a modified or middle click is left alone (new tab)', strpos($js, 'e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey') !== false);
ok('Open in Tasks is in its header', strpos($js, "T('open_in_tasks')") !== false);
ok('the strings exist', strpos($read('lang/en/common.php'), "'task_panel' => [") !== false);

echo "\nThe change filter\n";
ok('api/tasks/list.php has filter=change', (bool)preg_match("/\\\$filter === 'change' && isset\(\\\$_GET\['change_id'\]\)/", $read('api/tasks/list.php')));

printf("\n%d passed, %d failed\n", $pass, $fail);
exit($fail ? 1 : 0);
