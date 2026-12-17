<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Verbose import logs (GH #557) - what a run's lines say, and that every import is wired.
 *
 *   php tests/import-log.php
 *
 * No database, no web server: the ImportLog class keeps its lines in memory until finish(),
 * so the steps are driven directly and the lines read back by reflection.
 *
 *  1. The heading row: each heading mapped to its column or "ignored", the known columns not
 *     in the file listed, and a missing Code reported as an error.
 *  2. Every row gets exactly one line: an empty row is skipped, a refused row carries every
 *     reason, a planned row says create / update (with the fields) / unchanged, and a row
 *     made inactive because it was not in the file appears too.
 *  3. With logging off the temporary upload is still deleted (importLogDone(null, ...)).
 *  4. Both import endpoints are wired: they start a log, hand it the upload, the workbook,
 *     the columns and the rows, and end through importLogDone on success, on every refusal
 *     and on an exception. Control: the 6.7.0 copy of an endpoint (from git) must fail this.
 */

chdir(__DIR__ . '/..');
require 'includes/spreadsheet.php';
require 'includes/import_log.php';

$pass = 0; $fail = 0;
function check(bool $ok, string $what): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ok   $what\n"; } else { $fail++; echo "  FAIL $what\n"; }
}
/** A log with no database: the constructor is private-ish (start() needs settings), so build it bare. */
function bareLog(): ImportLog {
    $r = new ReflectionClass(ImportLog::class);
    $log = $r->newInstanceWithoutConstructor();
    foreach (['t0' => microtime(true), 'run' => ['kind' => 'cost_centres', 'row_count' => null], 'lines' => []] as $k => $v) {
        $p = $r->getProperty($k); $p->setAccessible(true); $p->setValue($log, $v);
    }
    return $log;
}
function linesOf(ImportLog $log): array {
    $p = (new ReflectionClass(ImportLog::class))->getProperty('lines'); $p->setAccessible(true);
    return array_map(fn($l) => ['step' => $l[0], 'outcome' => $l[1], 'message' => $l[2], 'line' => $l[3], 'detail' => $l[4] ? json_decode($l[4], true) : null], $p->getValue($log));
}

echo "1. The heading row\n";
$known = ['code' => ['code'], 'name' => ['name'], 'owner_email' => ['owneremail'], 'description' => ['description']];
$log = bareLog();
$log->columns(['Code', 'Name', 'Colour', 'Owner email'], ['code' => 0, 'name' => 1, 'owner_email' => 3], $known);
$l = linesOf($log)[0];
check($l['outcome'] === 'ok', 'all required columns: ok');
check(($l['detail']['headings'][2]['read_as'] ?? '') === 'ignored' && $l['detail']['headings'][2]['column'] === 'C', 'an unknown heading is "ignored", with its column letter');
check($l['detail']['not_in_file'] === ['description'], 'the known columns not in the file are listed');
$log = bareLog();
$log->columns(['Name'], ['name' => 0], $known);
check(linesOf($log)[0]['outcome'] === 'error' && str_contains(linesOf($log)[0]['message'], 'code'), 'no Code column: an error naming it');

echo "2. One line per row\n";
$log = bareLog();
$rows = [
    ['line' => 2, 'code' => 'A1', 'name' => 'One', 'owner_email' => 'nobody@example.invalid'],
    ['line' => 3, 'code' => 'A2', 'name' => 'Two', 'owner_email' => ''],
    ['line' => 4, 'code' => '', 'name' => '', 'owner_email' => ''],
    ['line' => 5, 'code' => 'A3', 'name' => 'Three renamed', 'owner_email' => ''],
    ['line' => 6, 'code' => 'A4', 'name' => 'Four', 'owner_email' => ''],
];
$report = ['applied' => false, 'errors' => [['line' => 2, 'code' => 'A1', 'message' => 'No person has the email address nobody@example.invalid (the owner).']],
           'rows' => [['line' => 3, 'code' => 'A2', 'action' => 'create', 'changes' => []],
                      ['line' => 5, 'code' => 'A3', 'action' => 'update', 'changes' => ['name']],
                      ['line' => 6, 'code' => 'A4', 'action' => 'unchanged', 'changes' => []],
                      ['line' => null, 'code' => 'OLD', 'action' => 'deactivate', 'changes' => ['is_active']]]];
$log->rows($rows, $report);
$by = []; foreach (linesOf($log) as $x) $by[$x['line'] ?? 'none'] = $x;
check(($by[2]['outcome'] ?? '') === 'refused' && str_contains($by[2]['message'], 'nobody@example.invalid'), 'line 2: refused, with the reason');
check(($by[2]['detail']['owner_email'] ?? '') === 'nobody@example.invalid', 'line 2: the value read is kept');
check(($by[3]['outcome'] ?? '') === 'create' && str_contains($by[3]['message'], 'Would create'), 'line 3: would create (a preview)');
check(($by[4]['outcome'] ?? '') === 'skipped', 'line 4: an empty row is skipped');
check(($by[5]['outcome'] ?? '') === 'update' && str_contains($by[5]['message'], 'name'), 'line 5: update, naming the field');
check(($by[6]['outcome'] ?? '') === 'unchanged', 'line 6: unchanged');
check(($by['none']['outcome'] ?? '') === 'deactivate' && str_contains($by['none']['message'], 'OLD'), 'a cost centre not in the file: made inactive, by code');
check(count(linesOf($log)) === 6, 'six lines for five rows and one deactivation - nothing twice, nothing missing');

echo "3. Logging off still deletes the upload\n";
$tmp = tempnam(sys_get_temp_dir(), 'zzimp');
file_put_contents($tmp, "Code,Name\n");
importLogDone(null, $tmp, 'ok', 'test');
check(!is_file($tmp), 'importLogDone(null, ...) deleted the temporary file');

echo "4. Both import endpoints are wired\n";
/**
 * What an endpoint's import action is missing; empty when it is wired.
 *
 * @param string $src  the endpoint source
 * @return string[]
 */
function wiringProblems(string $src): array {
    $out = [];
    foreach (["require_once '../../includes/import_log.php'", 'ImportLog::start(', '$log->upload(', '$log->workbook(', '$log->columns(', '$log->rows('] as $needle) {
        if (!str_contains($src, $needle)) $out[] = "no $needle";
    }
    if (substr_count($src, 'importLogDone(') < 3) $out[] = 'importLogDone is not called on success, on a refusal and on an exception';
    if (!preg_match('/\$fail\s*=\s*function[^;]*importLogDone/s', $src)) $out[] = 'the refusals do not end through importLogDone';
    return $out;
}
foreach (['api/system/cost_centres.php', 'api/system/accounts.php'] as $f) {
    $p = wiringProblems(file_get_contents($f));
    check(!$p, "$f: wired" . ($p ? ' - ' . implode('; ', $p) : ''));
}
$old = shell_exec('git show v6.7.0:api/system/cost_centres.php 2>' . (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null'));
if ($old) check((bool)wiringProblems($old), 'control: the 6.7.0 cost_centres.php fails the wiring check');
else echo "  -    control skipped (no v6.7.0 tag here)\n";

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
