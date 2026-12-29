<?php
/* NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * GH #650: the ticket workspace's Links tab, grouped by kind of record.
 *
 *   php tests/ticket-workspace-links-groups.php      (files only - no database, in CI)
 *
 * Checks the wiring and the rules a later edit could undo: the view is mounted after every
 * render and only does anything in the workspace; Badges stays the default; the strip's picker
 * host is never hidden; every group has its words; Unlink asks once and puts showConfirm back;
 * the ticket payload's richer change / problem queries keep their plain fallbacks.
 * Control: on the 7.13.0 files checks 1-8 fail (none of it exists).
 *
 * @wiki Ticket-Workspace-Developer-Guide
 */
$root = dirname(__DIR__);
$read = function (string $p) use ($root): string { return is_file("$root/$p") ? str_replace("\r\n", "\n", (string)file_get_contents("$root/$p")) : ''; };
$js    = $read('assets/js/ticket-links-groups.js');
$css   = $read('assets/css/ticket-links-groups.css');
$inbox = $read('assets/js/inbox.js');
$page  = $read('tickets/index.php');
$cfg   = $read('includes/ticket_workspace.php');
$api   = $read('api/tickets/get_email_detail.php');
$lang  = require "$root/lang/en/tickets.php";
$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  ok    $what\n"; } else { $fail++; echo "  FAIL  $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; }
}
echo "\nTicket workspace: Links grouped (GH #650)\n" . str_repeat('=', 60) . "\n";

ok('CONTROL: the workspace script is on the page', strpos($page, 'ticket-workspace.js') !== false);
ok('1. the grouped view\'s script and styles are on the Tickets page',
    preg_match('#assets/js/ticket-links-groups\.js\?v=\d+#', $page) === 1 && preg_match('#assets/css/ticket-links-groups\.css\?v=\d+#', $page) === 1);
ok('2. displayEmail() mounts it after every render, passing whether it is a workspace',
    strpos($inbox, 'window.TicketLinksGroups?.mount(readingPane, email, workspace);') !== false);
ok('3. only the workspace gets it - the classic pane keeps its strip',
    strpos($js, "panel = workspace ? pane.querySelector('#tw-panel-links') : null;") !== false);
ok('4. Badges is the default, Grouped only when the analyst chose it',
    strpos($cfg, "\$linksView = 'badges';") !== false && strpos($cfg, "=== 'grouped') \$linksView = 'grouped';") !== false
    && strpos($cfg, "'links_view' => \$linksView") !== false && strpos($js, "key: 'ticket_workspace_links'") !== false);
ok('5. the strip\'s picker host is never hidden (Link to... opens its pickers there)',
    $css !== '' && !preg_match('/strip-picker-host[^{]*\{[^}]*display:\s*none/', $css)
    && strpos($css, '.tlg-on .links-strip > .links-strip-pills') !== false);
// Every group has a heading and a "kind" word; every key the script asks for exists.
$groupsSrc = preg_match('/const GROUPS = \[(.*?)\n    \];/s', $js, $gm) ? $gm[1] : '';
preg_match_all("/\{key: '([a-z_]+)'/", $groupsSrc, $g);
$lv = $lang['workspace']['links_view'] ?? [];
$missing = array_filter($g[1], fn($k) => !isset($lv['groups'][$k], $lv['kinds'][$k]));
ok('6. every group has its heading and its kind word', $g[1] && !$missing, implode(', ', $missing));
preg_match_all("/\bT\('([a-z_]+)'/", $js, $k);
$missingKeys = array_filter(array_unique($k[1]), fn($x) => !isset($lv[$x]));
ok('...and every other string it uses exists', !$missingKeys, implode(', ', $missingKeys));
ok('7. Unlink: one question, and showConfirm is put back whatever happens',
    strpos($js, 'finally { window.showConfirm = real; }') !== false && strpos($js, 'if (r.undo) { pressCross(r.cross); return; }') !== false);
ok('8. the richer change and problem queries keep the plain ones as their fallback',
    substr_count($api, '} catch (PDOException $e) {') >= 2 && strpos($api, 'c.risk_level, c.risk_score, c.work_start_datetime') !== false
    && strpos($api, 'ps.is_closed AS status_is_closed, pp.name AS priority') !== false);

echo "\n" . str_repeat('-', 60) . "\n" . ($fail ? 'FAILED' : 'PASSED') . ": $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
