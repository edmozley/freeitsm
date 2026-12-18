<?php
/* 🔴 NEVER OVER THE WEB. See tests/web-exposure-guard.php. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * scripts/demo_data_cli.php - demo data from the command line (6.9.0).
 *
 *   php tests/demo-data-cli.php                  static checks only (safe anywhere, CI)
 *   php tests/demo-data-cli.php --run            also runs the script in PREVIEW mode against
 *                                                this install's database and proves nothing changed
 *   FREEITSM_TEST_URL=http://localhost/freeitsm-prtest php tests/demo-data-cli.php --run
 *                                                ... and that the web server refuses the script
 *
 * What it guards:
 *  - the script refuses to run over HTTP: the PHP_SAPI guard is its first statement;
 *  - the Import button and the script share ONE importer (includes/demo_import.php), so a
 *    deploy script can never produce different data from the button;
 *  - --all covers every module exactly once, Core first, the bonus packs last;
 *  - preview (the default) changes nothing; bad arguments exit 2 without touching anything.
 * The full fresh-install import is a manual test on a throwaway database - see the
 * Unattended-Install wiki page - because it needs an empty database to prove anything.
 */
require_once __DIR__ . '/../includes/demo_data.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- {$detail}" : '') . "\n"; }
}
$root = dirname(__DIR__);
$script = $root . '/scripts/demo_data_cli.php';

echo "\nDemo data CLI - static\n" . str_repeat('=', 72) . "\n";
$src = (string)@file_get_contents($script);
ok('the script exists', $src !== '');
// The first statement after the doc comment must be the CLI guard.
$code = preg_replace('#^<\?php\s*/\*\*.*?\*/\s*#s', '', $src);
ok('its first statement refuses anything but the command line', strpos($code, "if (PHP_SAPI !== 'cli')") === 0);
ok('preview is the default (--apply needed to import)', strpos($src, "'apply' => false") !== false);
ok('the script uses the shared importer', strpos($src, 'demoImportModule(') !== false);
$endpoint = (string)@file_get_contents($root . '/api/system/import_demo_data.php');
ok('the Import button endpoint uses the shared importer', strpos($endpoint, 'demoImportModule(') !== false);
ok('the endpoint has no importer of its own any more', strpos($endpoint, 'INSERT INTO') === false);

$order = demoImportOrder();
ok('--all starts with Core', ($order[0] ?? '') === 'core');
ok('--all covers every demo module exactly once',
   count($order) === count(array_unique($order)) && !array_diff(DEMO_MODULES, $order) && !array_diff($order, DEMO_MODULES),
   implode(',', array_diff(DEMO_MODULES, $order)));
ok('the bonus packs come last', array_slice($order, -count(DEMO_BONUS_MODULES)) === DEMO_BONUS_MODULES);
$pos = array_flip($order);
ok('software-assets comes after Software and Assets', $pos['software-assets'] > $pos['software'] && $pos['software-assets'] > $pos['assets']);
ok('dashboards comes after Tickets', $pos['dashboards'] > $pos['tickets']);
ok('network-mapper comes after CMDB', $pos['network-mapper'] > $pos['cmdb']);

if (in_array('--run', $argv, true)) {
    echo "\nDemo data CLI - against this install's database (preview only)\n" . str_repeat('=', 72) . "\n";
    $php = escapeshellarg(PHP_BINARY);
    $run = function (string $args) use ($php, $script) {
        $out = []; $code = 0;
        exec("$php " . escapeshellarg($script) . " $args 2>&1", $out, $code);
        return [$code, implode("\n", $out)];
    };
    [$c, $before] = $run('--json');
    $b = json_decode(substr($before, (int)strpos($before, '{')), true);
    ok('status runs and exits 0', $c === 0, $before);
    ok('status --json is valid JSON listing every module', is_array($b) && isset($b['present']['core'], $b['present']['virtualisation']));
    [$c, $out] = $run('--all');
    ok('--all without --apply exits 0', $c === 0, $out);
    ok('--all without --apply says it is a preview', strpos($out, 'Preview only') !== false || strpos($out, 'Nothing to import') !== false, $out);
    [$c, $after] = $run('--json');
    $a = json_decode(substr($after, (int)strpos($after, '{')), true);
    ok('the preview changed nothing', is_array($a) && is_array($b) && $a['present'] === $b['present']);
    [$c, $out] = $run('--module=no-such-module --apply');
    ok('an unknown module exits 2', $c === 2, $out);
    [$c, $out] = $run('--all --module=core --apply');
    ok('--all with --module exits 2', $c === 2, $out);
    [$c, $out] = $run('--frobnicate');
    ok('an unknown option exits 2', $c === 2, $out);

    $base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
    if ($base !== '') {
        $ctx = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10]]);
        @file_get_contents($base . '/scripts/demo_data_cli.php?--all&--apply', false, $ctx);
        $status = isset($http_response_header[0]) ? $http_response_header[0] : '';
        ok('the web server refuses the script', (bool)preg_match('#\s(403|404)\s#', $status), $status);
    } else {
        echo "  SKIP  web refusal (set FREEITSM_TEST_URL to check it)\n";
    }
}

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
