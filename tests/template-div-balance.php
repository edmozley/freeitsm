<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Every PHP template's own HTML opens and closes the same number of <div>s (GH #453, #454).
 *
 * WHY
 *   5.12.0 shipped one stray </div> in the shared header (includes/waffle-menu.php,
 *   after the Signed-in devices dialog). The browser closed the page's layout box
 *   on it, so Tickets -> Settings drew nothing and System -> Analysts started half
 *   a screen down - on every install, from one tag. This is the cheap static half
 *   of the check, so it runs in CI with no install; tests/page-div-balance.php
 *   fetches the real pages.
 *
 * HOW
 *   Only the file's literal HTML counts (PHP's T_INLINE_HTML tokens) - divs built in
 *   PHP strings or JavaScript are not seen. Scripts, styles, comments and textareas
 *   are dropped first: their contents are text.
 *
 * A few partials open a wrapper that another file closes. They are listed below
 * with the exact difference they are allowed, so a change to one is caught too.
 * A template with a <div> on only one side of an if/else may need adding here.
 *
 *   php tests/template-div-balance.php
 *
 * @wiki Code-Traps
 */

$root = dirname(__DIR__);
chdir($root);

/** Partials that open what another file closes: path => opened minus closed. Each pair sums to 0. */
const ALLOWED_DIFFERENCE = [
    'forms/help/_top.php'              => 3,  'forms/help/_bottom.php'           => -3,
    'knowledge/help/_top.php'          => 3,  'knowledge/help/_bottom.php'       => -3,
    'system/help/_top.php'             => 3,  'system/help/_bottom.php'          => -3,
    'self-service/includes/header.php' => 1,  'self-service/includes/footer.php' => -1,   // the portal's page wrapper
];

$pass = 0; $fail = 0;
function check(string $what, bool $ok, string $detail = '') { global $pass, $fail; if ($ok) { $pass++; } else { $fail++; echo "  [FAIL] $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; } }

/** Opened minus closed <div>s in a PHP file's literal HTML. */
function divDifference(string $src): int {
    $html = '';
    foreach (token_get_all($src) as $t) {
        if (is_array($t) && $t[0] === T_INLINE_HTML) $html .= $t[1];
    }
    $s = preg_replace('~<!--.*?-->~s', '', $html);
    $s = preg_replace('~<(script|style|textarea)\b[^>]*>.*?</\1>~is', '', $s);
    return preg_match_all('~<div\b~i', $s) - preg_match_all('~</div>~i', $s);
}

echo "\nTemplate <div> balance (GH #453, #454)\n" . str_repeat('=', 64) . "\n";

// Controls: the counter must see the 5.12.0 mistake, and must not count text.
check('control: a stray </div> after a dialog is caught',
    divDifference("<?php \$x = 1; ?>\n<div class=\"m\"><div class=\"b\"></div></div>\n</div>\n<?php echo 1; ?>") === -1);
check('control: divs in PHP strings, scripts, styles and comments are not counted',
    divDifference("<?php echo '<div>'; ?><div><script>const s = '</div>';</script><style>/* </div> */</style><!-- </div> --></div>") === 0);

$files = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if ($f->getExtension() !== 'php') continue;
    $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1));
    if (preg_match('~^(vendor|tests|node_modules|\.git)/|/vendor/~', $rel)) continue;
    $files[] = $rel;
}
sort($files);

$checked = 0;
foreach ($files as $rel) {
    $src = (string)file_get_contents($rel);
    if (stripos($src, '<div') === false && stripos($src, '</div') === false) continue;
    $checked++;
    $want = ALLOWED_DIFFERENCE[$rel] ?? 0;
    $got = divDifference($src);
    check($rel, $got === $want, sprintf('opens %+d more <div> than it closes%s', $got,
        $want ? " (allowed: $want)" : ($got < 0 ? ' - a stray </div>' : ' - a <div> left open')));
}
foreach (array_keys(ALLOWED_DIFFERENCE) as $rel) check("allowed partial still exists: $rel", is_file($rel));
check("templates checked ($checked)", $checked > 300);

echo "  $checked templates\n" . str_repeat('-', 64) . "\n  $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
