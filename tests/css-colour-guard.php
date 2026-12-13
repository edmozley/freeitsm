<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Hard-coded colours in stylesheets, and in pages' <style> blocks, may only go DOWN
 * (discussion #363; <style> blocks from #544).
 *
 *   php tests/css-colour-guard.php            check against the baseline
 *   php tests/css-colour-guard.php --update   lower the baseline after a conversion
 *
 * A colour written into a stylesheet ignores dark mode, the palettes and System ->
 * Module colours. The way out is a token - var(--accent, #0078d4) - and a colour
 * there, as the var() fallback, is the approved pattern and is NOT counted. What
 * is counted is a colour value anywhere else: #hex, rgb(), rgba(), hsl(), hsla().
 *
 * Nobody has to convert everything at once. tests/baselines/css-colours.json holds
 * each stylesheet's count as it was; this fails if any file goes UP, and a new
 * stylesheet must start at zero. When a conversion lowers a count, run --update so
 * the lower number becomes the new ceiling (--update refuses while anything has
 * gone up).
 *
 * Not counted: assets/css/theme.css (where the colours ARE defined - it is the
 * palette), and third-party CSS (tinymce, vendor). No database, no web server.
 *
 * <STYLE> BLOCKS (#544, decided 11 Dec 2026). Pages carry about twice as many colours in
 * their own <style> blocks as assets/css does, and nothing watched them. Counted the same
 * way (cssHardCodedColours()), over the same files as the font-size guard -
 * fontSizeScopeFiles(), so emails and the other exceptions stay excluded in ONE place -
 * with their own baseline, tests/baselines/style-block-colours.json, per file: a count may
 * only go down, and a new page starts at zero. Only the CSS inside <style>...</style> is
 * counted, never the rest of the file (colours in JS objects and PHP arrays are not CSS),
 * and PHP tags inside a block are taken out first. Inline style="" is not counted yet
 * (decided: later).
 *
 * @wiki UI-Style-Guide
 */
$root = dirname(__DIR__);
$baselineFile = "$root/tests/baselines/css-colours.json";
$styleBaselineFile = "$root/tests/baselines/style-block-colours.json";
require_once __DIR__ . '/support/font_size_scope.php';   // fontSizeScopeFiles() - the shared scope
$update = in_array('--update', $argv, true);

/** Colour values in a stylesheet that are not inside a var() - i.e. not a fallback. */
function cssHardCodedColours(string $css): int
{
    $css = preg_replace('#/\*.*?\*/#s', '', $css);             // comments
    // Blank out every var( ... ) including nested parentheses - a colour there is a fallback.
    $out = ''; $n = strlen($css);
    for ($i = 0; $i < $n; $i++) {
        if (substr_compare($css, 'var(', $i, 4, true) === 0) {
            $depth = 0;
            for ($j = $i + 3; $j < $n; $j++) {
                if ($css[$j] === '(') $depth++;
                elseif ($css[$j] === ')' && --$depth === 0) break;
            }
            $i = $j; $out .= ' ';
            continue;
        }
        $out .= $css[$i];
    }
    // Only declaration values: text after a ':' up to ';' or '}' inside a block. Selectors
    // (#id) and @rules are never values.
    $count = 0;
    if (preg_match_all('/\{([^{}]*)\}/', $out, $blocks)) {
        foreach ($blocks[1] as $body) {
            foreach (explode(';', $body) as $decl) {
                $p = strpos($decl, ':');
                if ($p === false) continue;
                $prop = strtolower(trim(substr($decl, 0, $p)));
                if (str_starts_with($prop, '--')) continue;           // defining a token is not using a colour
                $value = substr($decl, $p + 1);
                $count += preg_match_all('/#[0-9a-fA-F]{3,8}\b|\b(?:rgba?|hsla?)\s*\(/i', $value);
            }
        }
    }
    return $count;
}

/**
 * The CSS inside a page's <style> blocks, PHP tags taken out (an echo inside a block is not a
 * colour). TRAP: never count the whole file - colours in JS objects and PHP arrays are not
 * CSS, and counting them would make every unrelated edit look like a new colour.
 */
function styleBlocksCss(string $text): string
{
    if (!preg_match_all('#<style\b[^>]*>(.*?)</style>#is', $text, $m)) return '';
    return preg_replace('#<\?(?:php|=).*?(?:\?>|$)#s', ' ', implode("\n", $m[1]));
}

$files = glob("$root/assets/css/*.css") ?: [];
$current = [];
foreach ($files as $f) {
    $name = basename($f);
    if ($name === 'theme.css') continue;
    $current[$name] = cssHardCodedColours((string)file_get_contents($f));
}
ksort($current);
$baseline = is_file($baselineFile) ? (json_decode((string)file_get_contents($baselineFile), true) ?: []) : [];

$pass = 0; $fail = 0; $lowered = [];
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; } else { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- {$detail}" : '') . "\n"; }
}
echo "\nHard-coded colours in stylesheets\n" . str_repeat('=', 72) . "\n";
ok('control: the counter sees a colour outside var() and not one inside it',
   cssHardCodedColours('.a{color:#fff;background:var(--x, #000);border:1px solid rgba(0,0,0,.1)}#bad{--t:#abc}') === 2);
foreach ($current as $name => $n) {
    if (!array_key_exists($name, $baseline)) {
        ok("$name is new, so it starts with no hard-coded colours (use tokens)", $n === 0, "$n found");
        continue;
    }
    ok("$name has no more hard-coded colours than before ({$baseline[$name]})", $n <= $baseline[$name], "now $n");
    if ($n < $baseline[$name]) $lowered[$name] = [$baseline[$name], $n];
}
$total = array_sum($current);
echo "  $total hard-coded colours across " . count($current) . " stylesheets (baseline " . array_sum($baseline) . ").\n";
foreach ($lowered as $name => [$was, $now]) echo "  ↓ $name: $was -> $now - run with --update to lock that in.\n";

// ── <style> blocks in pages (#544) ──────────────────────────────────────────
echo "\nHard-coded colours in pages' <style> blocks\n" . str_repeat('=', 72) . "\n";
ok('control: only CSS inside <style> is counted, not JS or PHP around it, and PHP tags inside are ignored',
   cssHardCodedColours(styleBlocksCss('<script>const c = {a: "#fff"};</script><style>.a{color:#123;border-color:<?php echo $c ?>}.b{background:var(--x,#000)}</style><?php $x = "#abc"; ?>')) === 1);
$styleCurrent = [];
foreach (fontSizeScopeFiles($root) as $rel) {
    if (!preg_match('/\.(php|html)$/', $rel)) continue;          // stylesheets are counted above
    $css = styleBlocksCss((string)file_get_contents("$root/$rel"));
    if ($css === '') continue;
    $n = cssHardCodedColours($css);
    if ($n > 0 || array_key_exists($rel, ($styleBaselineMap ??= (is_file($styleBaselineFile) ? (json_decode((string)file_get_contents($styleBaselineFile), true) ?: []) : [])))) $styleCurrent[$rel] = $n;
}
ksort($styleCurrent);
$styleBaseline = $styleBaselineMap ?? [];
$styleLowered = [];
// No baseline yet (the first run after this check was added): today's counts become it via
// --update; nothing can have "gone up" from a baseline that does not exist.
$styleFirst = !is_file($styleBaselineFile);
if ($styleFirst) echo "  No <style> baseline yet - run with --update to write today's counts as the ceiling.\n";
foreach ($styleFirst ? [] : $styleCurrent as $rel => $n) {
    if (!array_key_exists($rel, $styleBaseline)) {
        ok("$rel is new (or had none), so its <style> starts with no hard-coded colours (use tokens)", $n === 0, "$n found");
        continue;
    }
    ok("$rel <style> has no more hard-coded colours than before ({$styleBaseline[$rel]})", $n <= $styleBaseline[$rel], "now $n");
    if ($n < $styleBaseline[$rel]) $styleLowered[$rel] = [$styleBaseline[$rel], $n];
}
echo "  " . array_sum($styleCurrent) . " hard-coded colours in <style> blocks across " . count(array_filter($styleCurrent)) . " pages (baseline " . array_sum($styleBaseline) . ").\n";
foreach ($styleLowered as $rel => [$was, $now]) echo "  ↓ $rel: $was -> $now - run with --update to lock that in.\n";

if ($update) {
    // The very first run has no baseline to compare with: it writes one. After that,
    // --update only ever locks in a fall.
    if ($fail && $baseline) { echo "\nNot updating the baseline: something went UP.\n"; exit(1); }
    @mkdir(dirname($baselineFile), 0755, true);
    file_put_contents($baselineFile, json_encode($current, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    // A page whose <style> colours all went is kept at 0, so it can never grow them back.
    file_put_contents($styleBaselineFile, json_encode($styleCurrent, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    echo "\nBaselines written: $baselineFile, $styleBaselineFile\n";
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
