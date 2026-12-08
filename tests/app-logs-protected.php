<?php
/* 🔴 NEVER OVER THE WEB. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * logs/ is never readable over the web (includes/app_logs.php).
 *
 *   php tests/app-logs-protected.php                     - the static checks (CI-safe)
 *   FREEITSM_TEST_URL=http://localhost/<install> php tests/app-logs-protected.php   - plus a real request
 *
 * Until after 6.1.0 the Intune syncs created logs/ with a bare mkdir() and their logs (device
 * names, error text, server paths) answered 200 to anyone. This holds the three layers that
 * stop it: the deny files shipped and tracked in git, every writer going through
 * appLogPath() (which writes them into a folder that lacks them), and the nginx rule.
 */
chdir(__DIR__ . '/..');
require_once 'includes/app_logs.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    echo ($cond ? '  ok   ' : '  FAIL ') . $what . ($cond || $detail === '' ? '' : '  <- ' . (is_string($detail) ? $detail : json_encode($detail))) . "\n";
    $cond ? $pass++ : $fail++;
}

echo "\nShipped deny files\n";
$ht = (string)@file_get_contents('logs/.htaccess');
ok('logs/.htaccess denies everything', str_contains($ht, 'Require all denied') && str_contains($ht, 'Deny from all'));
$wc = (string)@file_get_contents('logs/web.config');
$wcNoComments = preg_replace('/<!--.*?-->/s', '', $wc);
ok('logs/web.config refuses every file (denyUrlSequences ".") without the locked handlers section', str_contains($wcNoComments, '<add sequence="." />') && !str_contains($wcNoComments, '<clear'));
$tracked = trim((string)shell_exec('git ls-files logs 2>&1'));
ok('both are tracked in git (so an upgrade installs them), and no log file is', $tracked === "logs/.htaccess\nlogs/web.config" || $tracked === "logs/web.config\nlogs/.htaccess", $tracked);

echo "\nEvery writer goes through appLogPath()\n";
$bad = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator('.', FilesystemIterator::SKIP_DOTS)) as $f) {
    $path = str_replace('\\', '/', $f->getPathname());
    if ($f->getExtension() !== 'php' || preg_match('~^\./(vendor|node_modules|tests|\.git)/~', $path) || $path === './includes/app_logs.php') continue;
    foreach (file($path) as $n => $line) {
        // A path built into the top-level logs/ folder by hand: "/../logs/", "'logs/" - not reporting/logs/.
        // A file path into the top-level logs/: built from __DIR__ / dirname() - not a page link to reporting/logs/.
        if (preg_match('~(__DIR__|dirname\()[^;]*logs/~', $line) && !str_contains($line, 'reporting/logs')) $bad[] = "$path:" . ($n + 1);
    }
}
ok('no file builds a logs/ path itself', !$bad, implode(', ', $bad));

echo "\nappLogProtect() on a folder that has nothing\n";
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zz_app_logs_' . bin2hex(random_bytes(3));
mkdir($tmp);
appLogProtect($tmp);
ok('writes a deny-all .htaccess', str_contains((string)@file_get_contents("$tmp/.htaccess"), 'Require all denied'));
ok('writes the IIS web.config', str_contains((string)@file_get_contents("$tmp/web.config"), '<add sequence="." />'));
file_put_contents("$tmp/.htaccess", '# kept');
appLogProtect($tmp);
ok('leaves an existing .htaccess alone', file_get_contents("$tmp/.htaccess") === '# kept');
@unlink("$tmp/.htaccess"); @unlink("$tmp/web.config"); @rmdir($tmp);
ok('appLogPath() names a file inside logs/ and strips any folder from the name', appLogPath('../x/zz.log') === appLogDir() . DIRECTORY_SEPARATOR . 'zz.log');

echo "\nnginx\n";
ok('deploy/nginx/freeitsm.conf denies /logs/', str_contains((string)@file_get_contents('deploy/nginx/freeitsm.conf'), 'location ^~ /logs/'));

$url = getenv('FREEITSM_TEST_URL');
if ($url) {
    echo "\nOver HTTP ($url)\n";
    $probe = appLogPath('zz_probe.log');
    file_put_contents($probe, "ZZ secret line\n");
    $ctx = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10]]);
    $body = @file_get_contents(rtrim($url, '/') . '/logs/zz_probe.log', false, $ctx);
    $status = isset($http_response_header[0]) ? $http_response_header[0] : '(no answer)';
    ok('a log file is refused at its own URL', !str_contains((string)$body, 'ZZ secret line') && !preg_match('~\s200\s~', $status), $status);
    @unlink($probe);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
