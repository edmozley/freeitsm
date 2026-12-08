<?php
/* 🔴 NEVER OVER THE WEB. See tests/web-exposure-guard.php. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Every file that draws the waffle button also prints the script it calls.
 *
 *   php tests/waffle-script-present.php      (files only - no database, no web server)
 *
 * renderWaffleMenuButton() draws onclick="toggleWaffleMenu()", and that function is
 * defined only by renderWaffleMenuJS(). A header that calls the first and not the
 * second gives a waffle that does nothing when clicked, with no error anyone sees
 * unless they open the console. The Global Search page (search/includes/header.php)
 * shipped that way in 6.2.0.
 */
$root = dirname(__DIR__);
$pass = 0; $fail = 0;

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
    $path = str_replace('\\', '/', $file->getPathname());
    if (substr($path, -4) !== '.php') continue;
    if (preg_match('#/(vendor|node_modules|tests|engineering-wiki)/#', $path)) continue;
    if (str_ends_with($path, '/includes/waffle-menu.php')) continue;   // where both are defined
    $src = file_get_contents($path);
    if (strpos($src, 'renderWaffleMenuButton(') === false) continue;
    $rel = substr($path, strlen(str_replace('\\', '/', $root)) + 1);
    if (strpos($src, 'renderWaffleMenuJS(') !== false) {
        $pass++;
    } else {
        $fail++;
        echo "  FAIL $rel draws the waffle button but never calls renderWaffleMenuJS()\n";
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
