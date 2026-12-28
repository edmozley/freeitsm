<?php
/* NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * GH #635: a domain's Connections cards link through a dialog, never a list hanging under a
 * search box inside the card - `.dom-card` is `overflow: hidden`, so that list was cut off at
 * the card's edge and the results could not be seen or clicked.
 *
 *   php tests/domain-connections-link.php      (files only - no database, in CI)
 *
 * Control: on the 7.12.0 files (git show v7.12.0:... for domains-view.js, domains.css, view.php), checks 1-4 fail.
 *
 * @wiki Domains-Developer-Guide
 */
$root = dirname(__DIR__);
// Line endings normalised: a Windows checkout has CRLF, git show has LF.
$js   = str_replace("\r\n", "\n", (string)file_get_contents($root . '/assets/js/domains-view.js'));
$css  = (string)file_get_contents($root . '/assets/css/domains.css');
$view = (string)file_get_contents($root . '/domains/view.php');
$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  ok    $what\n"; } else { $fail++; echo "  FAIL  $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; }
}
echo "\nDomain Connections link through a dialog (GH #635)\n" . str_repeat('=', 60) . "\n";

$i = strpos($js, 'function renderConnections(');
$render = $i === false ? '' : substr($js, $i, (int)strpos($js, "\n    }\n", $i) - $i);
ok('CONTROL: found renderConnections()', $render !== '');
ok('1. no results list is drawn inside a Connections card', $render !== '' && strpos($render, 'dom-person-results') === false && strpos($render, 'data-results') === false);
ok('2. each card has a Link button that opens the dialog', strpos($render, 'data-link-open=') !== false);
ok('3. the dialog is on the page, with its search box and results list', strpos($view, 'id="mLink"') !== false && strpos($view, 'id="lkSearch"') !== false && strpos($view, 'id="lkResults"') !== false);
preg_match('/\.dom-link-results\s*\{([^}]*)\}/', $css, $m);
ok('4. the dialog\'s results are in the flow and scroll there (not absolutely placed)', $m && strpos($m[1], 'position') === false && strpos($m[1], 'overflow-y: auto') !== false, $m[1] ?? 'no rule');
ok('5. the cards still clip (why the dialog is needed - if this changes, the dialog may no longer be)', (bool)preg_match('/\.dom-card\s*\{[^}]*overflow:\s*hidden/', $css));

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
