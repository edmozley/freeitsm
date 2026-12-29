<?php
/* NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * GH #648: the group pickers that limit who may request a form (Forms -> the form's
 * "Who can request this form") and a catalogue item ("Who may request it").
 *
 *   - Their filter boxes hid nothing: a row's `display: flex` / `display: block` came from
 *     a MORE specific rule than `[hidden] { display: none }`, so the hidden rows stayed on
 *     screen. The [hidden] rule must out-rank the rule that sets the row's display.
 *   - A catalogue item never offered a directory (Entra / AD) group: the page read
 *     `dir_groups` from api/forms/audience.php, which sends `directory_groups`.
 *   - What was ticked could not be seen without scrolling: ticked groups now come first and
 *     a "Chosen:" line names them; the filter never hides a ticked group.
 *
 *   php tests/forms-audience-group-picker.php      (files only - no database, in CI)
 *
 * Control: on the 7.13.0 files (git show v7.13.0:... for forms/index.php,
 * forms/catalogue-items.php, assets/css/forms.css) checks 1-8 fail.
 *
 * @wiki Forms-Developer-Guide
 */
$root = dirname(__DIR__);
$read = function (string $p) use ($root): string { return str_replace("\r\n", "\n", (string)file_get_contents($root . '/' . $p)); };
$list = $read('forms/index.php');
$item = $read('forms/catalogue-items.php');
$css  = $read('assets/css/forms.css');
$api  = $read('api/forms/audience.php');
$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  ok    $what\n"; } else { $fail++; echo "  FAIL  $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; }
}
echo "\nForms: the group pickers (GH #648)\n" . str_repeat('=', 60) . "\n";

ok('CONTROL: the endpoint still sends directory_groups', strpos($api, "'directory_groups' =>") !== false);
ok('CONTROL: the form dialog rows still get display: flex from `.ca-field label.aud-row`', (bool)preg_match('/\.ca-field label\.aud-row\s*\{[^}]*display:\s*flex/', $css));

// 1. Form dialog: a [hidden] rule at least as specific as the one that sets display: flex.
ok('1. form dialog: `.ca-field label.aud-row[hidden]` hides a filtered row', (bool)preg_match('/\.ca-field label\.aud-row\[hidden\][^{]*\{[^}]*display:\s*none/', $css));
// 2. Catalogue item: inbox.css's `.modal .form-group label:not()x3` is five classes - only an id beats it.
ok('2. catalogue item: `#citGroups label[hidden]` hides a filtered row', (bool)preg_match('/#citGroups label\[hidden\]\s*\{[^}]*display:\s*none/', $item));
ok('3. catalogue item reads directory_groups (what the endpoint sends)', strpos($item, 'd.directory_groups') !== false && strpos($item, 'd.dir_groups') === false);
ok('4. both form dialog lists have a filter box', strpos($list, 'id="audienceGroupFilter"') !== false && strpos($list, 'id="audienceDirFilter"') !== false);
ok('5. the filters never hide a ticked group', substr_count($list, "querySelector('input').checked") >= 1 && substr_count($item, "querySelector('input').checked") >= 1);
ok('6. both pickers show a "Chosen:" line', strpos($list, 'id="audienceChosen"') !== false && strpos($item, 'id="citChosen"') !== false && substr_count($list . $item, "forms.audience.chosen") >= 2);
ok('7. ticked groups are put first in both pickers', strpos($list, 'tickedFirst(') !== false && strpos($item, 'all.sort(') !== false);

$en = require $root . '/lang/en/forms.php';
ok('8. the English strings exist', !empty($en['audience']['chosen']) && strpos($en['audience']['chosen'], '{names}') !== false && !empty($en['audience']['none_chosen']));

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
