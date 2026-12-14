<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * A two-step import (Preview, then Import) imports the bytes it previewed (GH #557).
 *
 *   php tests/import-file-snapshot.php
 *
 * Why it exists: System -> Cost centres and System -> Accounts sent
 * `input.files[0]` to both steps, so the disk was read twice. A file fixed and saved
 * after a failed preview could not be sent at all (Chrome: ERR_UPLOAD_FILE_CHANGED),
 * and the screen said only "The import failed" - which read as "it used my old file";
 * one fixed between Preview and Import was imported unpreviewed. Both screens now take
 * a snapshot with fileSnapshot() (assets/js/file-snapshot.js) at Preview, send that
 * snapshot to Import, and ask for the file again, by name, when it changed.
 *
 * Reads files only. Control: the same checks run against the 6.6.2 copy of a page
 * (from git) must FAIL, or a pass proves nothing.
 */

chdir(__DIR__ . '/..');

$pass = 0; $fail = 0;
function check(bool $ok, string $what): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ok   $what\n"; } else { $fail++; echo "  FAIL $what\n"; }
}

/**
 * The problems in one import page's source; empty when it follows the rule.
 *
 * @param string $src  the page source
 * @param string $p    the page's element prefix (cc, ac)
 * @return string[]
 */
function snapshotProblems(string $src, string $p): array {
    $out = [];
    if (!str_contains($src, 'assets/js/file-snapshot.js')) $out[] = 'does not load file-snapshot.js';
    if (!preg_match('/async function runImport\(apply\)\s*\{(.*?)\r?\n        \}\r?\n/s', $src, $m)) return array_merge($out, ['runImport(apply) not found']);
    $body = $m[1];
    if (!str_contains($body, 'fileSnapshot(')) $out[] = 'runImport does not snapshot the file';
    if (!preg_match('/apply\s*\?\s*previewed/', $body)) $out[] = 'Import does not send the previewed snapshot';
    if (preg_match("/fd\\.append\\('file',\\s*\\$\\('{$p}File'\\)\\.files\\[0\\]|const f = \\$\\('{$p}File'\\)\\.files\\[0\\]/", $body)) $out[] = 'sends input.files[0] straight to the server';
    if (!str_contains($body, "T('import_changed'")) $out[] = 'does not say the file changed';
    if (!preg_match("/\\$\\('{$p}File'\\)\\.addEventListener\\('change'/", $src)) $out[] = 'choosing another file does not forget the snapshot';
    return $out;
}

echo "Import pages:\n";
foreach (['cc' => 'system/cost-centres/index.php', 'ac' => 'system/accounts/index.php'] as $p => $f) {
    $probs = snapshotProblems(file_get_contents($f), $p);
    check(!$probs, "$f imports what it previewed" . ($probs ? ' - ' . implode('; ', $probs) : ''));
}

echo "Helper:\n";
$js = file_get_contents('assets/js/file-snapshot.js');
check(str_contains($js, 'window.fileSnapshot') && str_contains($js, 'arrayBuffer()') && str_contains($js, "code = 'changed'"),
      'fileSnapshot() copies the bytes and flags a changed file');

echo "Strings:\n";
$en = require 'lang/en/system.php';
foreach (['cost_centres', 'accounts'] as $ns) {
    check(str_contains((string)($en[$ns]['import_changed'] ?? ''), '{file}'), "system.$ns.import_changed names the file");
}

echo "Control (6.6.2 copy must fail):\n";
$old = @shell_exec('git show v6.6.2:system/cost-centres/index.php 2>' . (DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null'));
if ($old) check((bool)snapshotProblems($old, 'cc'), 'the old cost centre page is caught');
else echo "  skip v6.6.2 not available (shallow clone)\n";

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
