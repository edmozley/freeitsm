<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * The 50 MiB screen-recording cap must survive every layer in front of it.
 *
 *   php tests/recording-upload-limits.php
 *
 * The recorder sends one whole multipart file. nginx and PHP must therefore
 * admit a little more than the application's 50 MiB cap: enough for the
 * multipart envelope, and enough that 50 MiB + 1 reaches the application's
 * upload validator for its own clear rejection rather than a bare server 413.
 *
 * Part 1 checks the endpoint, docker/php.ini, root .user.ini and the nginx config.
 * Part 2 writes a real 50 MiB temporary text file (about 100 MiB including the
 * stored copy), then exercises uploadStoreLocalFile() - whose size gate is
 * identical to the endpoint's uploadStoreFile() - to prove the exact cap is
 * accepted and one byte more is refused without another stored file. This is not
 * an HTTP test. No database or web server is used; all temporary files are removed
 * in finally. The ordinary attachment default stays 10 MiB.
 */
require_once __DIR__ . '/../includes/uploads.php';

$root = dirname(__DIR__);
$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  $what\n"; }
    else { $fail++; echo "  FAIL  $what" . ($detail !== '' ? "\n        $detail" : '') . "\n"; }
}

/** Read an integer PHP ini size, in bytes; null when the setting is absent. */
function recordingLimitIniBytes(string $path, string $key): ?int {
    $src = (string)file_get_contents($path);
    if (!preg_match('~^' . preg_quote($key, '~') . '\s*=\s*(\d+)\s*([kmg])?\s*$~mi', $src, $m)) return null;
    $n = (int)$m[1];
    switch (strtolower($m[2] ?? '')) {
        case 'g': $n *= 1024;
        case 'm': $n *= 1024;
        case 'k': $n *= 1024;
    }
    return $n;
}

/** Read nginx's client_max_body_size, in bytes; null when it is absent. */
function recordingLimitNginxBytes(string $path): ?int {
    $src = (string)file_get_contents($path);
    if (!preg_match('~^\s*client_max_body_size\s+(\d+)\s*([kmg])?\s*;~mi', $src, $m)) return null;
    $n = (int)$m[1];
    switch (strtolower($m[2] ?? '')) {
        case 'g': $n *= 1024;
        case 'm': $n *= 1024;
        case 'k': $n *= 1024;
    }
    return $n;
}

$endpoint = (string)file_get_contents($root . '/api/self-service/upload_recording.php');
$matched = preg_match('~uploadStoreFile\(\s*\$_FILES.*?(\d+)\s*\*\s*1024\s*\*\s*1024\s*\)~s', $endpoint, $m);
$appMax = $matched ? (int)$m[1] * 1048576 : 0;
$phpUpload = recordingLimitIniBytes($root . '/docker/php.ini', 'upload_max_filesize');
$phpPost = recordingLimitIniBytes($root . '/docker/php.ini', 'post_max_size');
$fpmUpload = recordingLimitIniBytes($root . '/.user.ini', 'upload_max_filesize');
$fpmPost = recordingLimitIniBytes($root . '/.user.ini', 'post_max_size');
$nginx = recordingLimitNginxBytes($root . '/deploy/nginx/freeitsm.conf');
$mib = 1048576;

ok('the recording endpoint cap is exactly 50 MiB', $appMax === 50 * $mib, (string)$appMax);
ok('Docker PHP leaves 2 MiB above the cap for a clean 50 MiB + 1 rejection',
   $phpUpload === 52 * $mib && $phpUpload - $appMax === 2 * $mib, var_export($phpUpload, true));
ok('Docker PHP post size leaves 4 MiB for the cap and multipart envelope',
   $phpPost === 54 * $mib && $phpPost - $appMax === 4 * $mib && $phpPost > $phpUpload, var_export($phpPost, true));
ok('root .user.ini gives PHP-FPM the same 52M/54M ceilings as Docker',
   $fpmUpload === 52 * $mib && $fpmPost === 54 * $mib
       && $fpmUpload === $phpUpload && $fpmPost === $phpPost,
   var_export([$fpmUpload, $fpmPost], true));
ok('nginx sits 1 MiB above PHP post size, not below the recording cap',
   $nginx === 55 * $mib && $nginx - $phpPost === $mib, var_export($nginx, true));
ok('the ordinary attachment default remains 10 MiB',
   UPLOAD_MAX_BYTES === 10 * $mib && ATTACHMENT_DEFAULT_MAX_MB === 10);

if ($appMax === 50 * $mib) {
    $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zz_recording_limit_' . bin2hex(random_bytes(6));
    try {
        if (!mkdir($tmp, 0700, true) && !is_dir($tmp)) throw new RuntimeException('Cannot create the temporary directory.');
        $source = $tmp . '/source.txt';
        $dest = $tmp . '/store';
        $line = "FreeITSM recording boundary test line\n";
        $chunk = substr(str_repeat($line, (int)ceil($mib / strlen($line))), 0, $mib);
        $out = fopen($source, 'wb');
        if (!$out) throw new RuntimeException('Cannot create the boundary fixture.');
        for ($i = 0; $i < 50; $i++) {
            if (fwrite($out, $chunk) !== $mib) { fclose($out); throw new RuntimeException('Could not write the complete boundary fixture.'); }
        }
        fclose($out);
        clearstatcache(true, $source);
        ok('the fixture is exactly 50 MiB', filesize($source) === $appMax, (string)filesize($source));

        $stored = uploadStoreLocalFile($source, 'boundary.txt', $dest, ['txt' => ['text/plain']], $appMax);
        ok('exactly 50 MiB is accepted by the real validator',
           $stored['size'] === $appMax && is_file($stored['path']), json_encode($stored));
        $before = count(glob($dest . '/*.txt') ?: []);

        file_put_contents($source, 'A', FILE_APPEND);
        clearstatcache(true, $source);
        $message = '';
        try {
            uploadStoreLocalFile($source, 'boundary.txt', $dest, ['txt' => ['text/plain']], $appMax);
        } catch (Exception $e) {
            $message = $e->getMessage();
        }
        ok('50 MiB + 1 is refused with the application\'s own size error',
           filesize($source) === $appMax + 1 && str_contains($message, 'too large') && str_contains($message, '50 MB'), $message);
        ok('the over-cap refusal stores no second file', count(glob($dest . '/*.txt') ?: []) === $before);
    } catch (Throwable $e) {
        ok('the boundary harness completed', false, get_class($e) . ': ' . $e->getMessage());
    } finally {
        if (is_dir($tmp)) {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($files as $file) {
                if ($file->isDir()) @rmdir($file->getPathname());
                else @unlink($file->getPathname());
            }
            @rmdir($tmp);
        }
        ok('temporary boundary files were removed', !is_dir($tmp), $tmp);
    }
} else {
    ok('the boundary harness reads the endpoint cap', false, 'Could not read the 50 MiB endpoint cap.');
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
