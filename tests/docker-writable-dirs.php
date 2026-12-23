<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * The Docker image gives the web server write access to exactly the folders the app
 * writes to - and no more (PR #609 review).
 *
 *   php tests/docker-writable-dirs.php
 *
 * Since PR #609 the image no longer makes all of /var/www/html www-data's: the code
 * stays root's, so a file-write bug cannot rewrite the application. The price is a
 * list that must be complete - a folder the app writes to that is missing from it
 * fails in Docker only, where nobody develops. This reads the Dockerfile and checks:
 *   - no `chown -R www-data ... /var/www/html` of the whole web root comes back;
 *   - every file store (includes/file_stores.php) and every persistent folder
 *     (storagePersistenceDirectories()) is inside a folder that is chowned;
 *   - the other run-time writers are too: logs/, local/, engineering-wiki/code/;
 *   - every chowned folder is also made (mkdir -p), so a missing one is not root's.
 * Files only - no database, no web server. Runs in CI (web-exposure.yml).
 *
 * @wiki PR-609-Security-Fixes-Review
 */
$root = dirname(__DIR__);
require_once $root . '/includes/file_stores.php';
require_once $root . '/includes/storage_persistence.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- {$detail}" : '') . "\n"; }
}

echo "\nDocker: the folders the web server may write (PR #609)\n" . str_repeat('=', 72) . "\n";
$df = (string)file_get_contents($root . '/Dockerfile');
$df = str_replace("\r\n", "\n", $df);

// The RUN step that makes and hands over the folders: everything from "mkdir -p" to the chmod.
if (!preg_match('/RUN mkdir -p(.*?)&& chown -R www-data:www-data(.*?)&& chmod/s', $df, $m)) {
    ok('the Dockerfile still has its mkdir + chown step', false, 'pattern not found');
    exit(1);
}
$list = fn(string $s) => array_values(array_filter(array_map(fn($p) => rtrim(trim($p), '/'), preg_split('/[\s\\\\]+/', $s)), fn($p) => strpos($p, '/var/www/') === 0));
$made = $list($m[1]);
$owned = $list($m[2]);
ok('the step lists folders to make and to hand over', count($made) > 5 && count($owned) > 5, count($made) . ' / ' . count($owned));
ok('the web root folder itself is handed back to root (the base image makes it www-data\'s)', (bool)preg_match('/chown root:root \/var\/www\/html\s/', $m[1] . $m[2] . ' && ' ) || strpos($df, 'chown root:root /var/www/html ') !== false);
ok('the whole web root is NOT handed to www-data', !in_array('/var/www/html', $owned, true) && !preg_match('/chown -R www-data:www-data\s+\/var\/www\/html(\s|$)/m', $df));

$covered = function (string $rel) use ($owned): bool {
    $abs = '/var/www/html/' . trim($rel, '/');
    foreach ($owned as $o) if ($abs === $o || strpos($abs . '/', $o . '/') === 0) return true;
    return false;
};

$need = [];
foreach (FILE_STORES as $name => $s) $need[$s['folder']] = "file store $name";
foreach (storagePersistenceDirectories() as $d) {
    $rel = str_replace('\\', '/', (string)$d['rel']);
    if ($rel === '' || $rel[0] === '/' || preg_match('/^[A-Za-z]:/', $rel)) continue;   // the key folder lives outside the web root
    $need[$rel] = 'persistent folder';
}
$need['logs'] = 'background job output (includes/app_logs.php)';
$need['local'] = 'an administrator\'s own Feature Bingo cards';
$need['engineering-wiki/code'] = 'the engineering wiki code map';
foreach ($need as $rel => $why) ok("www-data may write $rel ($why)", $covered($rel));

foreach ($owned as $o) ok("$o is also made by mkdir -p", in_array($o, $made, true) || $o === '/var/www/html/uploads');
ok('the encryption key and TLS folders are still www-data\'s', in_array('/var/www/encryption_keys', $owned, true) && in_array('/var/www/tls', $owned, true));

echo "\n" . str_repeat('-', 72) . "\n  {$pass} passed, {$fail} failed\n\n";
exit($fail ? 1 : 0);
