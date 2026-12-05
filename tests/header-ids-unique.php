<?php
/* 🔴 NEVER OVER THE WEB. See tests/web-exposure-guard.php. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * No page reuses an element id of the shared header (includes/waffle-menu.php).
 *
 *   php tests/header-ids-unique.php      (files only - no database, no web server)
 *
 * The header is on every analyst page, so its ids are on every page too. When a page
 * uses one of them, getElementById() finds the header's - whichever comes first - and
 * the page writes into the wrong element. The signed-in devices dialog (GH #443) named
 * its list "devicesList", and the asset page's Devices tab, which already had that id,
 * spun for ever: its table went into the hidden dialog. tests/duplicate-element-ids.php
 * checks each page file on its own and so cannot see this.
 *
 * Control: rename the dialog's list back to devicesList and this test names
 * asset-management/index.php.
 */
$root = dirname(__DIR__);
$header = file_get_contents("$root/includes/waffle-menu.php");
preg_match_all('/\bid="([A-Za-z][\w-]*)"/', $header, $m);
$headerIds = array_fill_keys(array_unique($m[1]), true);

$clashes = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
    $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
    if ($file->getExtension() !== 'php' || $path === 'includes/waffle-menu.php'
        || preg_match('#^(vendor|node_modules|tests|engineering-wiki|lang|local)/#', $path)) continue;
    if (!preg_match_all('/\bid="([A-Za-z][\w-]*)"/', (string)file_get_contents($file->getPathname()), $p)) continue;
    foreach (array_unique($p[1]) as $id) {
        if (isset($headerIds[$id])) $clashes[] = "$path uses id=\"$id\", which the shared header has";
    }
}

echo "\nThe shared header's element ids are its own (" . count($headerIds) . " ids)\n";
foreach ($clashes as $c) echo "  FAIL  $c\n";
echo $clashes ? "\n" . count($clashes) . " clash(es)\n" : "  PASS  no page reuses one\n";
exit($clashes ? 1 : 0);
