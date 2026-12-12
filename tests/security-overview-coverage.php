<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * System -> Security overview must list every way in. Files only (no database) - runs in CI.
 *
 *   - every endpoint tests/module-access-coverage.php lets past the module check ($EXEMPT_DIRS and
 *     $EXEMPT, apart from includes) belongs to a door (securityOverviewDoorFiles()) or to the
 *     signed-in-only list (securityOverviewSessionOnly()) - so a new public endpoint cannot ship
 *     without the overview saying so
 *   - every path a door names exists (no stale rows)
 *   - every door has its name and description in lang/en/system.php, every group a heading
 *   - the controls: a made-up public endpoint is caught, and a made-up door path is caught
 *
 *   php tests/security-overview-coverage.php
 *
 * @wiki Security-Overview
 */
$root = dirname(__DIR__);
chdir($root);
if (!function_exists('t')) { function t($k, $p = []) { return $k; } }
require_once 'includes/security_overview.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? '  <- ' . (is_string($detail) ? $detail : json_encode($detail)) : '') . "\n"; }
}
echo "\nSecurity overview covers every way in\n" . str_repeat('=', 60) . "\n";

// The exempt endpoints, read from the module-access test's own lists.
$src = (string)file_get_contents('tests/module-access-coverage.php');
$paths = [];
foreach (['EXEMPT_DIRS', 'EXEMPT'] as $var) {
    if (!preg_match('/\$' . $var . '\s*=\s*\[(.*?)\n\];/s', $src, $m)) { ok("read \$$var from module-access-coverage.php", false); continue; }
    preg_match_all("/^\s*'([^']+)'\s*=>\s*'([^']*)'/m", $m[1], $mm, PREG_SET_ORDER);
    foreach ($mm as $row) if (stripos($row[2], 'an include, not an endpoint') === false) $paths[] = $row[1];
}
ok('the exempt lists were read (positive control)', count($paths) > 20, count($paths));

$doors = securityOverviewDoorFiles();
$prefixes = array_merge(array_merge(...array_values($doors)), array_keys(securityOverviewSessionOnly()));
$covered = function (string $p) use ($prefixes): bool {
    foreach ($prefixes as $x) if ($p === $x || (str_ends_with($x, '/') && str_starts_with($p, $x))) return true;
    return false;
};
// A folder counts as covered when every PHP file in it is (a door may name its files one by one).
$expand = function (string $p) use ($root): array {
    if (!str_ends_with($p, '/') || !is_dir("$root/$p")) return [$p];
    $out = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$p", FilesystemIterator::SKIP_DOTS)) as $f) {
        if ($f->getExtension() === 'php') $out[] = str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1));
    }
    return $out ?: [$p];
};
$missing = [];
foreach ($paths as $p) foreach ($expand($p) as $f) if (!$covered($f) && !$covered($p)) $missing[] = $f;
ok('every endpoint past the module check is a door on the overview, or signed-in only', !$missing, $missing);
ok('control: a made-up public endpoint would be caught', !$covered('api/zz-new-public/hook.php'));

$stale = [];
foreach ($doors as $key => $files) foreach ($files as $f) if (!file_exists($root . '/' . rtrim($f, '/'))) $stale[] = "$key: $f";
ok('every path a door names exists', !$stale, $stale);
ok('control: a made-up door path would be caught', !file_exists($root . '/api/zz-no-such-door.php'));

$en = require 'lang/en/system.php';
$s = $en['secover'] ?? [];
$noName = [];
foreach (array_keys(secoverDoorIndex()) as $fn) {
    $k = secoverKeyOf($fn);
    if (!isset($doors[$k])) $noName[] = "$k has no endpoint list";
    if (empty($s['door'][$k]) || empty($s['door'][$k . '_what'])) $noName[] = "$k has no name/description";
}
foreach (SECURITY_OVERVIEW_GROUPS as $g) if (empty($s['group_' . $g])) $noName[] = "group $g has no heading";
ok('every door has a name and description, every group a heading', !$noName, $noName);
ok('the door list and the endpoint map agree', array_keys($doors) == array_map('secoverKeyOf', array_keys(secoverDoorIndex())), [array_keys($doors)]);

echo "\n" . str_repeat('=', 60) . "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
