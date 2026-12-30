<?php
/* NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * GH #654: the ticket workspace's Work tab, "Everything to do".
 *
 *   php tests/ticket-workspace-work-todo.php      (files only - no database, in CI)
 *
 * Checks the wiring and the rules a later edit could undo: mounted after every render and only
 * in the workspace; Classic is the default; a checklist step is drawn with the checklist panel's
 * OWN row (so ticking it runs the classic handler); the open-task area is never hidden; the
 * side panel is the Links tab's (one copy); only RECORDED problem-change links are sent; every
 * label exists. Control: on the 7.15.0 files checks 1-9 fail (none of it exists).
 *
 * @wiki Ticket-Workspace-Work-Tab-Developer-Guide
 */
$root = dirname(__DIR__);
$read = function (string $p) use ($root): string { return is_file("$root/$p") ? str_replace("\r\n", "\n", (string)file_get_contents("$root/$p")) : ''; };
$js    = $read('assets/js/ticket-work-todo.js');
$css   = $read('assets/css/ticket-work-todo.css');
$tlg   = $read('assets/js/ticket-links-groups.js');
$inbox = $read('assets/js/inbox.js');
$forms = $read('assets/js/ticket-forms.js');
$page  = $read('tickets/index.php');
$cfg   = $read('includes/ticket_workspace.php');
$api   = $read('api/tickets/get_email_detail.php');
$lang  = require "$root/lang/en/tickets.php";
$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  ok    $what\n"; } else { $fail++; echo "  FAIL  $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; }
}
echo "\nTicket workspace: Work tab, Everything to do (GH #654)\n" . str_repeat('=', 60) . "\n";

ok('CONTROL: the workspace script is on the page', strpos($page, 'ticket-workspace.js') !== false);
ok('1. the view\'s script and styles are on the Tickets page',
    preg_match('#assets/js/ticket-work-todo\.js\?v=\d+#', $page) === 1 && preg_match('#assets/css/ticket-work-todo\.css\?v=\d+#', $page) === 1);
ok('2. displayEmail() mounts it after every render, passing whether it is a workspace',
    strpos($inbox, 'window.TicketWorkTodo?.mount(readingPane, email, workspace);') !== false);
ok('3. only the workspace gets it', strpos($js, "panel = workspace ? pane.querySelector('#tw-panel-work') : null;") !== false);
ok('4. Classic is the default; Everything to do only when the analyst chose it',
    strpos($cfg, "\$workView = 'classic';") !== false && strpos($cfg, "=== 'todo') \$workView = 'todo';") !== false
    && strpos($js, "work_view === 'todo' ? 'todo' : 'classic'") !== false);
ok('5. a checklist step is the checklist panel\'s own row (the classic handler runs)',
    strpos($js, 'checklistStepRowHtml(ticketId, it, false)') !== false);
ok('6. the open-task area is never hidden by this view',
    strpos($css, '#twTaskArea') === false || strpos($css, '.twd-on > #twTaskArea') === false);
ok('7. the side panel is the Links tab\'s - one copy of the fetch and the markup',
    strpos($tlg, 'previewHtml') !== false && strpos($js, 'window.TicketLinksGroups.previewHtml(') !== false && strpos($js, 'record_preview.php') === false);
ok('8. only a RECORDED fix is sent - change_relations, related_type problem',
    strpos($api, "cr.related_type = 'problem' AND cr.related_id IN (") !== false && strpos($api, "\$p['linked_changes']") !== false);
ok('9. the forms list is handed over as a copy', strpos($forms, 'window.getTicketFormsList') !== false && strpos($forms, 'state.forms.slice()') !== false);
$wv = $lang['workspace']['work_view'] ?? [];
$used = [];
preg_match_all("#\\bT\\('([a-z_]+)'#", $js, $m1);
foreach ($m1[1] as $k) $used[$k] = true;
$missing = array_keys(array_filter($used, fn($v, $k) => !isset($wv[$k]), ARRAY_FILTER_USE_BOTH));
ok('10. every label the view uses exists in lang/en (tickets.workspace.work_view)', !$missing, implode(', ', $missing));
$lv = $lang['workspace']['links_view'] ?? [];
preg_match_all("#\\bL\\('([a-z_.]+)'#", $js, $m2);
$missingL = array_values(array_filter(array_unique($m2[1]), fn($k) => !isset($lv[$k])));
ok('11. every Links-tab label it borrows exists', !$missingL, implode(', ', $missingL));

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
