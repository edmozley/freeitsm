<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Hard-coded corners and spacing may only go DOWN (#544, point 2).
 *
 *   php tests/corner-spacing-guard.php            check against the baselines
 *   php tests/corner-spacing-guard.php --update   lower the baselines after a conversion
 *
 * The values are tokens in assets/css/theme.css: --radius-sm .. --radius-pill for
 * corners, --space-1 .. --space-8 for padding, margin and gap. The approved pattern
 * keeps the value as the var() fallback - padding: var(--space-2, 8px) - and that is
 * NOT counted. A literal "padding: 8px" is (0 is not).
 *
 * Every value on a scale was swapped in one pass (scripts/tokenise_corners_spacing.php);
 * what is left is the values BETWEEN the steps (10px, 6px, 14px spacing; 3px, 5px, 12px
 * corners), negative margins and the like, which move module by module with
 * screenshots. tests/baselines/corners.json and spacing.json hold each file's counts;
 * this fails if any file goes UP, and a new file must start at zero.
 *
 * Scope (what a browser renders - never email bodies or TinyMCE's iframe) is the
 * font-size tokens', via tests/support/corner_spacing_scope.php, shared with the
 * converter. No database, no web server.
 *
 * @wiki UI-Style-Guide
 */
require __DIR__ . '/support/corner_spacing_scope.php';
$root = dirname(__DIR__);
$baselineFiles = ['radius' => "$root/tests/baselines/corners.json", 'spacing' => "$root/tests/baselines/spacing.json"];
$update = in_array('--update', $argv, true);

$current = ['radius' => [], 'spacing' => []];
foreach (fontSizeScopeFiles($root) as $rel) {
    $c = cornerSpacingLiteralCount((string)file_get_contents("$root/$rel"), $rel);
    foreach ($c as $kind => $n) if ($n) $current[$kind][$rel] = $n;
}
$baseline = [];
foreach ($baselineFiles as $kind => $f) {
    ksort($current[$kind]);
    $baseline[$kind] = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
}

$pass = 0; $fail = 0; $lowered = [];
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; } else { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- {$detail}" : '') . "\n"; }
}
echo "\nHard-coded corners and spacing\n" . str_repeat('=', 72) . "\n";
ok('control: literals count, tokens with a fallback, 0, functions and other units do not',
   cornerSpacingLiteralCount(".a{padding:8px 10px;margin:0 auto;gap:var(--space-2, 8px);border-radius:3px 50%}\n.b{margin-top:-8px;padding:calc(100% - 16px);grid-gap:8px}", 'x.css')
   === ['radius' => 1, 'spacing' => 3]);
$swaps = 0; $left = [];
ok('control: the converter swaps only values on the scale and keeps the old value as the fallback',
   cornerSpacingTokeniseLine('.a{padding:8px 10px;margin:-8px;border-radius:999px 3px;gap:12px}', 'x.css', $swaps, $left)
   === '.a{padding:var(--space-2, 8px) 10px;margin:-8px;border-radius:var(--radius-pill, 999px) 3px;gap:var(--space-3, 12px)}' && $swaps === 3);
ok('control: an email file is out of scope', !in_array('includes/sla_notifications.php', fontSizeScopeFiles($root), true));
// The swap is invisible only while each token holds the value it replaced.
$theme = (string)file_get_contents("$root/assets/css/theme.css");
foreach (RADIUS_TOKENS as $px => $tok) ok("theme.css defines $tok as {$px}px", (bool)preg_match('/' . preg_quote($tok, '/') . '\s*:\s*' . $px . 'px\s*;/', $theme));
foreach (SPACE_TOKENS as $px => $tok) ok("theme.css defines $tok as {$px}px", (bool)preg_match('/' . preg_quote($tok, '/') . '\s*:\s*' . $px . 'px\s*;/', $theme));

foreach (['radius' => 'corners', 'spacing' => 'spacing values'] as $kind => $label) {
    foreach ($current[$kind] as $rel => $n) {
        $was = $baseline[$kind][$rel] ?? 0;
        ok($was ? "$rel has no more hard-coded $label than before ($was)" : "$rel has no hard-coded $label (use the tokens)",
           $n <= $was, "now $n");
        if ($n < $was) $lowered[] = "$kind $rel: $was -> $n";
    }
    foreach ($baseline[$kind] as $rel => $was) if (!isset($current[$kind][$rel]) && is_file("$root/$rel")) $lowered[] = "$kind $rel: $was -> 0";
    echo "  " . array_sum($current[$kind]) . " hard-coded $label across " . count($current[$kind]) . " files (baseline " . array_sum($baseline[$kind]) . ").\n";
}
foreach ($lowered as $l) echo "  ↓ $l - run with --update to lock that in.\n";

if ($update) {
    // The very first run has no baseline to compare with: it writes one. After that,
    // --update only ever locks in a fall.
    if ($fail && ($baseline['radius'] || $baseline['spacing'])) { echo "\nNot updating the baselines: something went UP.\n"; exit(1); }
    foreach ($baselineFiles as $kind => $f) {
        @mkdir(dirname($f), 0755, true);
        file_put_contents($f, json_encode($current[$kind], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    }
    echo "\nBaselines written: " . implode(', ', $baselineFiles) . "\n";
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
