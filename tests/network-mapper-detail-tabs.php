<?php
/* NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * GH #641: the Network Mapper node panel has two tabs - Diagram (how the node is drawn) and
 * CMDB (what the CI is) - instead of one long panel mixing them.
 *
 *   php tests/network-mapper-detail-tabs.php      (files only - no database, in CI)
 *
 * Checks each field sits in the right pane (by its id, which the script still uses), the
 * tabs and panes exist once each, and the script switches and remembers them.
 * Control: on the 7.13.0 files checks 1-5 fail (no tabs, no panes, no strings).
 *
 * @wiki Network-Mapper-Developer-Guide
 */
$root = dirname(__DIR__);
$read = function (string $p) use ($root): string { return str_replace("\r\n", "\n", (string)file_get_contents($root . '/' . $p)); };
$html = $read('network-mapper/includes/editor_markup.php');
$js   = $read('assets/js/network-mapper.js');
$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  ok    $what\n"; } else { $fail++; echo "  FAIL  $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; }
}
echo "\nNetwork Mapper node panel tabs (GH #641)\n" . str_repeat('=', 60) . "\n";

/** The markup of one pane: from its opening tag to the next pane or the end of the panel's body. */
$pane = function (string $name) use ($html): string {
    $a = strpos($html, 'data-dpane="' . $name . '"');
    if ($a === false) return '';
    $b = strpos($html, 'data-dpane="', $a + 20);
    $c = strpos($html, '<!-- Sticky footer:', $a);
    return substr($html, $a, (($b !== false && $b < $c) ? $b : $c) - $a);
};
$diagram = $pane('diagram');
$cmdb = $pane('cmdb');

ok('CONTROL: the node panel is on the page', strpos($html, 'id="nodeDetailPanel"') !== false);
ok('1. two tabs, Diagram and CMDB', substr_count($html, 'data-dtab="diagram"') === 1 && substr_count($html, 'data-dtab="cmdb"') === 1);
$inD = ['ndIconPreview', 'ndColours', 'ndIconSize', 'ndLabelPos', 'ndBoxSize', 'ndLayer', 'ndArticle', 'ndMapLink', 'ndStyle'];
$missD = array_values(array_filter($inD, fn($id) => strpos($diagram, 'id="' . $id . '"') === false));
ok('2. the Diagram tab holds the drawing settings', $diagram !== '' && !$missD, implode(', ', $missD));
$inC = ['ndClassValue', 'ndPlannedRow', 'ndCmdbLink', 'ndPropertiesSection', 'ndProperties'];
$missC = array_values(array_filter($inC, fn($id) => strpos($cmdb, 'id="' . $id . '"') === false));
ok('3. the CMDB tab holds what the CI is', $cmdb !== '' && !$missC, implode(', ', $missC));
ok('4. the script switches tabs, remembers them, and NM exposes it', strpos($js, 'function setDetailTab(') !== false
    && strpos($js, "localStorage.setItem(DETAIL_TAB_KEY") !== false && (bool)preg_match('/\n\s+setDetailTab,\n/', $js));
$en = require $root . '/lang/en/network-mapper.php';
ok('5. the tab names are in the English strings', ($en['detail']['tab_diagram'] ?? '') !== '' && ($en['detail']['tab_cmdb'] ?? '') !== '');

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
