<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * The browser needs a local copy before it can connect to FreeITSM.
 * After translating lang/<locale>/watchtower.php, run
 *   php scripts/gen_extension_locales.php
 * before packaging browser-extension/. Use --check to detect stale copies.
 */
$check = in_array('--check', $argv, true);
$root = dirname(__DIR__);
$english = (require $root . '/lang/en/watchtower.php')['extension_setup'];
$stale = 0;
foreach (glob($root . '/lang/*/watchtower.php') as $source) {
    $locale = basename(dirname($source));
    $strings = (require $source)['extension_setup'] ?? [];
    if (!$strings) continue;

    // Chrome uses underscores for regional locales and "no" for Norwegian.
    $folder = $locale === 'nb' ? 'no' : str_replace('-', '_', $locale);
    $messages = [];
    foreach ($english as $key => $original) {
        // Missing keys fall back to default_locale in the browser.
        if (!isset($strings[$key]) || $strings[$key] === '') continue;
        $messages[$key] = ['message' => str_replace('$', '$$', $strings[$key])];
    }
    $json = json_encode($messages, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    $dir = $root . '/browser-extension/_locales/' . $folder;
    $path = $dir . '/messages.json';
    if (is_file($path) && str_replace("\r\n", "\n", file_get_contents($path)) === $json) continue;
    if ($check) {
        fwrite(STDERR, "Regenerate browser-extension/_locales/$folder/messages.json\n");
        $stale++;
        continue;
    }
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) exit(1);
    if (file_put_contents($path, $json) !== strlen($json)) exit(1);
    echo "Updated browser-extension/_locales/$folder/messages.json\n";
}
exit($stale ? 1 : 0);
