<?php
/* NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * GH #643: the Portal Designer's heading reaches every widget, and dark mode keeps its backgrounds.
 *
 *   - The designer offers a Heading for every widget; the live portal (self-service/index.php)
 *     ignored it on four - action buttons, approvals, training and ticket counts. Every widget
 *     closure must now use $ssHeading, $ssOwnHeading or $w['title'], and every case of the
 *     designer's preview (assets/js/portal-designer.js mockWidget) must use the title too.
 *   - Dark mode lifts the accent, which turned the Dusk background bright: portal-styles.css
 *     has a dark-mode Dusk rule, keyed on data-theme-mode (light/dark) - never data-theme.
 *   - The preview frame copies data-theme-mode (the dark rules are keyed on it), and loads the
 *     portal's stylesheets at the same ?v= as the portal (it had fallen two versions behind).
 *
 *   php tests/portal-designer-headings.php      (files only - no database, in CI)
 *
 * Control: on the 7.13.0 files, checks 1-6 fail (1 and 2 name exactly the four widgets).
 *
 * @wiki Portal-Designer-Developer-Guide
 */
$root = dirname(__DIR__);
$read = function (string $p) use ($root): string { return str_replace("\r\n", "\n", (string)file_get_contents($root . '/' . $p)); };
$index  = $read('self-service/index.php');
$js     = $read('assets/js/portal-designer.js');
$styles = $read('assets/css/portal-styles.css');
$header = $read('self-service/includes/header.php');
$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  ok    $what\n"; } else { $fail++; echo "  FAIL  $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; }
}
echo "\nPortal Designer: headings and dark mode (GH #643)\n" . str_repeat('=', 60) . "\n";

// The widgets the designer knows.
require_once $root . '/includes/portal_designer.php';
$types = array_keys(portalDesignWidgets());
ok('CONTROL: the designer has widgets', count($types) >= 12, implode(',', $types));

// 1. Every live widget uses its heading.
$parts = preg_split('/\$ssWidgets\[\'(\w+)\'\]\s*=\s*function/', $index, -1, PREG_SPLIT_DELIM_CAPTURE);
$bodies = [];
for ($i = 1; $i < count($parts); $i += 2) $bodies[$parts[$i]] = $parts[$i + 1];
$deaf = [];
foreach ($types as $t) {
    $b = $bodies[$t] ?? '';
    if ($b === '' || !preg_match('/\$ssHeading|\$ssOwnHeading|\$w\[\'title\'\]|\$trTitle/', $b)) $deaf[] = $t;
}
ok('1. every widget on the live portal uses the design\'s heading', !$deaf, implode(', ', $deaf));

// 2. Every case of the designer's preview uses it too.
$m = strpos($js, 'function mockWidget(');
$mock = $m === false ? '' : substr($js, $m, (int)strpos($js, "\n    function ", $m + 10) - $m);
$cases = preg_split("/\n\s*case '(\w+)':/", $mock, -1, PREG_SPLIT_DELIM_CAPTURE);
$deafMock = [];
for ($i = 1; $i < count($cases); $i += 2) {
    if (!preg_match('/w\.title|heading\(w|ownHeading\(w/', $cases[$i + 1])) $deafMock[] = $cases[$i];
}
ok('2. every widget in the designer\'s preview uses the heading', $mock !== '' && !$deafMock, implode(', ', $deafMock));
ok('3. an empty heading adds nothing (today\'s look kept)', strpos($index, "return \$t === '' ? '' :") !== false);

// 4. Dusk in dark mode.
ok('4. Dusk has a dark-mode rule, keyed on data-theme-mode', (bool)preg_match('/\[data-theme-mode="dark"\]\s*body\.pds-background-dusk\s*\{/', $styles));

// 5. The preview copies the mode.
ok('5. the preview frame copies data-theme-mode', strpos($js, "setAttribute('data-theme-mode'") !== false);

// 6. The preview loads the portal's stylesheets at the portal's version.
$bad = [];
foreach (['theme', 'inbox', 'self-service', 'portal-styles'] as $css) {
    preg_match('/' . preg_quote($css, '/') . '\.css\?v=(\d+)/', $header, $h);
    preg_match('/assets\/css\/' . preg_quote($css, '/') . '\.css\?v=(\d+)/', $js, $p);
    if (($h[1] ?? 'x') !== ($p[1] ?? 'y')) $bad[] = "$css: portal v" . ($h[1] ?? '?') . ', preview v' . ($p[1] ?? '?');
}
ok('6. the preview\'s stylesheets match the portal\'s versions', !$bad, implode('; ', $bad));

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
