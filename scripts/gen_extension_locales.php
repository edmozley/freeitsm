<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * The browser needs a local copy before it can connect to FreeITSM.
 * After translating lang/<locale>/watchtower.php, run
 *   php scripts/gen_extension_locales.php
 * before packaging browser-extension/. Use --check to detect stale copies.
 */
// The locale folders Chrome accepts (developer.chrome.com, "Locale-specific messages").
const CHROME_LOCALES = ['ar', 'am', 'bg', 'bn', 'ca', 'cs', 'da', 'de', 'el', 'en', 'en_AU', 'en_GB', 'en_US',
    'es', 'es_419', 'et', 'fa', 'fi', 'fil', 'fr', 'gu', 'he', 'hi', 'hr', 'hu', 'id', 'it', 'ja', 'kn', 'ko',
    'lt', 'lv', 'ml', 'mr', 'ms', 'nl', 'no', 'pl', 'pt_BR', 'pt_PT', 'ro', 'ru', 'sk', 'sl', 'sr', 'sv', 'sw',
    'ta', 'te', 'th', 'tr', 'uk', 'vi', 'zh_CN', 'zh_TW'];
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
    // TRAP: only folders Chrome knows. FreeITSM has languages Chrome does not (af,
    // nn, pa); a folder it does not recognise is at best ignored and risks a load
    // or Web Store error, so those languages use the English copy (PR #667 review).
    if (!in_array($folder, CHROME_LOCALES, true)) {
        if ($check) fwrite(STDERR, "Skipped $locale: Chrome has no '$folder' locale\n");
        continue;
    }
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
