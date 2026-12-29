<?php
/* NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * GH #645: the Portal Designer's welcome tagline, Training at half width, and the preview's
 * own Light / Dark.
 *
 *   php tests/portal-designer-welcome-training.php      (no database - the model's rules and the files, in CI)
 *
 * Control: on the 7.13.0 files checks 1, 2 and 4-7 fail (3 passes there only because the old
 * model dropped the unknown option).
 *
 * @wiki Portal-Designer-Developer-Guide
 */
$root = dirname(__DIR__);
require_once $root . '/includes/portal_designer.php';
$read = function (string $p) use ($root): string { return str_replace("\r\n", "\n", (string)file_get_contents($root . '/' . $p)); };
$pass = 0; $fail = 0;
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    echo ($cond ? '  ok    ' : '  FAIL  ') . $what . ($cond || $detail === '' ? '' : '  <- ' . (is_string($detail) ? $detail : json_encode($detail))) . "\n";
    $cond ? $pass++ : $fail++;
}
echo "\nPortal Designer: tagline, Training half, preview Light/Dark (GH #645)\n" . str_repeat('=', 60) . "\n";

$design = function (array $welcomeOpts, string $trainingWidthLayout = 'one') {
    $d = portalDesignTemplate('classic');
    $d['sections'] = [
        ['layout' => 'one', 'columns' => [[portalDesignWidget('welcome', $welcomeOpts)]]],
        ['layout' => $trainingWidthLayout, 'columns' => $trainingWidthLayout === 'halves'
            ? [[portalDesignWidget('training')], [portalDesignWidget('status')]] : [[portalDesignWidget('training')]]],
    ];
    return portalDesignValidate($d);
};
$errs = $design([]);
ok('CONTROL: a plain design is valid', !$errs, $errs);

ok('1. the welcome block has a tagline option, empty by default', (portalDesignWidgets()['welcome']['options']['tagline'] ?? null) === '');
$w = portalDesignWidget('welcome', ['tagline' => 'IT help for every campus']);
ok('2. a tagline is kept', ($w['options']['tagline'] ?? '') === 'IT help for every campus', $w);
ok('3. up to 160 characters on one line', !$design(['tagline' => str_repeat('a', 160)]));
$long = $design(['tagline' => str_repeat('a', 161)]);
$nl = $design(['tagline' => "two\nlines"]);
ok('4. longer, or a line break, is refused', (bool)$long && (bool)$nl, [$long, $nl]);
ok('5. Training may sit in a half-width column', in_array('half', portalDesignWidgets()['training']['widths'], true) && !$design([], 'halves'), $design([], 'halves'));

$index = $read('self-service/index.php');
ok('6. the portal draws the tagline, else the usual line', strpos($index, "\$w['options']['tagline'] ?? ''") !== false && strpos($index, "t('self-service.dashboard.welcome_sub')") !== false);
$js = $read('assets/js/portal-designer.js');
$page = $read('system/portal-designer/index.php');
ok('7. the preview has its own Light / Dark, for the frame only', strpos($page, 'data-ptheme="light"') !== false && strpos($page, 'data-ptheme="dark"') !== false
    && strpos($js, 'let previewTheme = null') !== false && strpos($js, "d.documentElement.setAttribute('data-theme-mode', previewTheme || pageMode)") !== false);

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
