<?php
/**
 * Swap hard-coded corners and spacing for the theme.css tokens (#544, point 2).
 *
 *   php scripts/tokenise_corners_spacing.php                 dry run: what would change, per file
 *   php scripts/tokenise_corners_spacing.php --apply         write the changes
 *   ... --skip=path/one.css,path/two.php                     leave these files out (e.g. a file
 *                                                            another open change is converting)
 *
 * Only values ON a scale are swapped, and the old value stays as the var() fallback,
 * so nothing on screen changes:
 *
 *     border-radius: 8px          ->  border-radius: var(--radius-lg, 8px)
 *     padding: 8px 12px           ->  padding: var(--space-2, 8px) var(--space-3, 12px)
 *     margin: 10px 16px           ->  margin: 10px var(--space-4, 16px)
 *
 * Corners: 4 6 8 10 999px (--radius-sm .. --radius-pill). Spacing (padding, margin,
 * gap): 4 8 12 16 20 24 32px (--space-1 .. --space-8). Values between the steps
 * (10px spacing, 3px corners, ...), negative margins, 0, and anything inside a
 * function (calc(), var()) are left for the module-by-module pass with screenshots.
 * 99px corners are left too: they only look like --radius-pill on short elements.
 *
 * Scope and exemptions (emails, TinyMCE's iframe) are the font-size tokens', via
 * tests/support/corner_spacing_scope.php, shared with tests/corner-spacing-guard.php.
 * Line endings are kept as they are.
 *
 * @wiki UI-Style-Guide
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../tests/support/corner_spacing_scope.php';

$root  = realpath(__DIR__ . '/..');
$apply = in_array('--apply', $argv, true);
$skip  = [];
foreach ($argv as $a) if (str_starts_with($a, '--skip=')) $skip = array_merge($skip, array_filter(explode(',', substr($a, 7))));

$totalFiles = 0; $totalSwaps = 0; $left = [];
foreach (fontSizeScopeFiles($root) as $rel) {
    if (in_array($rel, $skip, true)) continue;
    $path = "$root/$rel";
    $text = (string)file_get_contents($path);
    if (!preg_match('/radius|padding|margin|gap/i', $text)) continue;

    $swaps = 0;
    $parts = preg_split('/(\R)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE);   // keeps each line ending
    for ($i = 0; $i < count($parts); $i += 2) {
        $parts[$i] = cornerSpacingTokeniseLine($parts[$i], $rel, $swaps, $left);
    }
    if (!$swaps) continue;
    $totalFiles++; $totalSwaps += $swaps;
    if ($apply) file_put_contents($path, implode('', $parts));
    else echo str_pad((string)$swaps, 6, ' ', STR_PAD_LEFT) . "  $rel\n";
}
echo "\n" . ($apply ? 'Swapped' : 'Would swap') . " $totalSwaps values in $totalFiles files.\n";
foreach (['radius' => 'Corners', 'spacing' => 'Spacing'] as $kind => $label) {
    $l = $left[$kind] ?? [];
    arsort($l);
    echo "$label off the scale, left as they are (" . array_sum($l) . "): "
       . implode(', ', array_map(fn($k, $v) => "$k x$v", array_keys(array_slice($l, 0, 15, true)), array_slice($l, 0, 15, true)))
       . (count($l) > 15 ? ', ...' : '') . "\n";
}
