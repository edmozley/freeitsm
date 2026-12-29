<?php
/* NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * GH #657 (from discussion #656): three Network Mapper faults, guarded.
 *
 *   php tests/network-mapper-export-and-layers.php      (files only - no database, in CI)
 *
 *  1. Double-clicking a layer's name did nothing: the row's click re-rendered the whole Layers
 *     panel, so by the second click the name under the mouse was a new element and the browser
 *     never fired dblclick. The click must mark the row in place.
 *  2. Deleting a layer (and a page, a background, an icon library, a picture) asked with the
 *     browser's own confirm(); it must use the shared dialog (showConfirm) like every other delete.
 *  3. PNG / PDF export: SVG pictures with a viewBox but no width/height (Fluent Emoji, Circle
 *     Flags) vanished and object-fit: contain was ignored - each <img> is now redrawn as a PNG the
 *     size of its box and swapped into html2canvas's copy; and a PDF with no paper size was drawn
 *     at the page's full width and height, stretching it - it is now fitted in proportion.
 *
 * Control: on the 7.13.0 files checks 1, 2, 3, 4, 5 and 6 fail.
 *
 * @wiki Issue-657-Network-Mapper-Layers-And-Export
 */
$root = dirname(__DIR__);
$js = str_replace("\r\n", "\n", (string)file_get_contents($root . '/assets/js/network-mapper.js'));
$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  ok    $what\n"; } else { $fail++; echo "  FAIL  $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; }
}
/** The body of a named function in the script, up to the next function at the same indent. */
function fnBody(string $js, string $name): string {
    if (!preg_match('/\n    (?:async )?function ' . preg_quote($name, '/') . '\(/', $js, $m, PREG_OFFSET_CAPTURE)) return '';
    $a = $m[0][1];
    $b = preg_match('/\n    (?:async )?function \w+\(|\n    \/\*\*/', $js, $n, PREG_OFFSET_CAPTURE, $a + 10) ? $n[0][1] : strlen($js);
    return substr($js, $a, $b - $a);
}
echo "\nNetwork Mapper layers and export (GH #657)\n" . str_repeat('=', 60) . "\n";

$panel = fnBody($js, 'renderLayersPanel');
ok('CONTROL: the Layers panel is in the script', $panel !== '');
// The row's click handler: from the listener to the dblclick line after it.
$a = strpos($panel, "row.addEventListener('click'");
$b = $a === false ? false : strpos($panel, "addEventListener('dblclick'", $a);
$click = ($a !== false && $b !== false) ? substr($panel, $a, $b - $a) : '';
$click = preg_replace('#//[^\n]*#', '', $click);   // the TRAP comment names the call it forbids
ok('1. a click on a layer row does not rebuild the panel (so dblclick can fire)',
    $click !== '' && strpos($click, 'renderLayersPanel()') === false && strpos($click, "classList.toggle('active'") !== false);

ok('2. no native confirm() left in the Network Mapper', !preg_match('/(?<![.\w])confirm\(/', preg_replace('#^\s*\*.*$#m', '', $js)));
$helper = fnBody($js, 'nmConfirm');
ok('3. the shared dialog asks, with a danger button', strpos($helper, 'window.showConfirm(') !== false && strpos($helper, "okClass: 'danger'") !== false);
$uses = 0;
foreach (['deleteLayer', 'deletePage', 'removeBackground', 'removeLibrary', 'deleteMyImage'] as $f) {
    if (strpos(fnBody($js, $f), 'await nmConfirm(') !== false) $uses++;
}
ok('4. layer, page, background, icon library and picture deletes all use it', $uses === 5, "$uses of 5");

$cap = fnBody($js, 'captureCanvas');
$img = fnBody($js, 'exportImagesAsPng');
ok('5. pictures are redrawn for the export and swapped into the copy only (onclone)',
    strpos($cap, 'exportImagesAsPng(') !== false && strpos($cap, 'onclone') !== false
    && strpos($img, "setAttribute('width'") !== false && strpos($img, 'Math.min(cw / nw, ch / nh)') !== false);

$pdf = fnBody($js, 'exportPdf');
ok('6. a PDF with no paper size is fitted in proportion, not stretched to the page',
    strpos($pdf, "addImage(result.canvas.toDataURL('image/png'), 'PNG', 0, 0, pageW, pageH)") === false
    && strpos($pdf, 'addImage(result.canvas.toDataURL(\'image/png\'), \'PNG\', ix, iy, iw, ih)') !== false
    && strpos($pdf, 'result.rect.width > result.rect.height') !== false);

echo "\n" . str_repeat('-', 60) . "\n" . ($fail ? "FAILED" : "PASSED") . ": $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
