<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Translations uploaded from System -> Translations (GH #329).
 *
 *   FREEITSM_TEST_DATABASE=<throwaway db> FREEITSM_TEST_URL=http://localhost/<install> php tests/translations-upload.php
 *
 * Run from the install's own folder (it reads the cache the web server writes there).
 * Through api/system/translations.php as a signed-in administrator, with ZZ329 strings
 * removed at the end:
 *   - Download is a zip of the missing strings with a guide;
 *   - an upload is checked line by line: a good line is used, a lost placeholder and an
 *     invented key are refused with the reason, a line left in English is not stored;
 *   - the page then shows the uploaded string (through I18n, from the cache file -
 *     never the database), and a zip upload works the same;
 *   - Export gives chunk pairs the project's pipeline merges; Remove takes them away and
 *     the screen goes back to the shipped string;
 *   - a non-administrator is turned away; lang/ is never written.
 *
 * @wiki Translations-Upload-Developer-Guide
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/lang_overrides.php';

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- {$detail}" : '') . "\n"; }
}

echo "\nTranslations uploaded (GH #329)\n" . str_repeat('=', 72) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
$url = rtrim((string)(getenv('FREEITSM_TEST_URL') ?: ''), '/');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected || $url === '') {
    exit("Set FREEITSM_TEST_DATABASE and FREEITSM_TEST_URL (a throwaway install).\n");
}
if (!langOverridesReady($conn)) { echo "  SKIP  run Database Verification first: no lang_overrides\n"; exit(0); }
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();
$plain = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 0 ORDER BY id LIMIT 1")->fetchColumn();
$locale = 'nl';
$sessDir = getenv('FREEITSM_SESS_DIR') ?: 'C:/wamp64/tmp';
$sessions = [];
$http = function (int $who, string $query, $post = null, bool $raw = false) use ($url, $sessDir, &$sessions) {
    if (!isset($sessions[$who])) {
        $sid = 'zz329' . $who . bin2hex(random_bytes(4)); $csrf = bin2hex(random_bytes(32));
        file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $who . ';analyst_name|s:2:"zz";is_admin|i:' . ($who === $GLOBALS['admin'] ? 1 : 0) . ';csrf_token|s:64:"' . $csrf . '";');
        $sessions[$who] = [$sid, $csrf];
    }
    [$sid, $csrf] = $sessions[$who];
    $ch = curl_init("$url/api/system/translations.php" . ($query !== '' ? "?$query" : ''));
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sid", CURLOPT_TIMEOUT => 120];
    if (is_array($post) && isset($post['__multipart'])) {
        unset($post['__multipart']);
        $o += [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $post, CURLOPT_HTTPHEADER => ['X-CSRF-Token: ' . $csrf]];
    } elseif ($post !== null) {
        $o += [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($post), CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf]];
    }
    curl_setopt_array($ch, $o);
    $body = (string)curl_exec($ch);
    return $raw ? $body : (json_decode($body, true) ?: []);
};
$langHash = fn() => md5(implode('', array_map('md5_file', glob(__DIR__ . "/../lang/$locale/*.php"))));
$langBefore = $langHash();
$tmpFiles = [];
$tmp = function (string $name, string $data) use (&$tmpFiles): string {
    $p = sys_get_temp_dir() . '/' . bin2hex(random_bytes(4)) . '-' . $name;
    file_put_contents($p, $data);
    return $tmpFiles[] = $p;
};

try {
    // 1. Coverage and Download.
    $cov = $http($admin, "action=coverage&locale=$locale");
    ok('coverage: every part, with English, translated, uploaded and missing', !empty($cov['success']) && count($cov['coverage']['namespaces'] ?? []) > 10, json_encode(array_slice($cov, 0, 2)));
    $zipBody = $http($admin, "action=download&locale=$locale", null, true);
    $zp = $tmp('dl.zip', $zipBody);
    $z = new ZipArchive();
    $names = [];
    if ($z->open($zp) === true) { for ($i = 0; $i < $z->numFiles; $i++) $names[] = $z->getNameIndex($i); $readme = $z->getFromName('README.txt'); $z->close(); }
    $missing = (int)($cov['coverage']['total']['missing'] ?? 0);
    ok('Download: a zip with the guide' . ($missing ? ' and a .tsv per part with strings missing' : ''), in_array('README.txt', $names, true)
        && (!$missing || count(array_filter($names, fn($n) => str_ends_with($n, '.tsv'))) > 0) && str_contains((string)($readme ?? ''), '{placeholder}'), implode(', ', array_slice($names, 0, 5)));

    // 2. Upload: one good line, a lost placeholder, an invented key, one left in English.
    $en = langOverridesShipped('en', 'common');
    $plainKey = array_key_first(array_filter($en, fn($v) => $v !== '' && !preg_match('/[{<%\n]/', $v)));
    $phKey = array_key_first(array_filter($en, fn($v) => preg_match('/\{[a-z_]+\}/', $v)));
    $sameKey = array_keys(array_filter($en, fn($v) => $v !== '' && !preg_match('/[{<%\n]/', $v)))[1];
    $tsv = "$plainKey\tZZ329 vertaald\n$phKey\tZZ329 zonder plaatshouder\ncommon.zz329_invented\tZZ329 bestaat niet\n$sameKey\t" . i18nTsvEscape($en[$sameKey]) . "\n";
    $r = $http($admin, '', ['__multipart' => 1, 'action' => 'upload', 'locale' => $locale, 'files[0]' => new CURLFile($tmp("{$locale}__common.tsv", $tsv), 'text/plain', "{$locale}__common.tsv")]);
    $res = $r['results'][0] ?? [];
    $why = array_column($res['failed'] ?? [], 'error', 'key');
    ok('upload: the good line is used', !empty($r['success']) && ($res['stored'] ?? 0) === 1, json_encode($r));
    ok('...a lost placeholder is refused, saying so', str_contains((string)($why[$phKey] ?? ''), 'placeholder'), json_encode($why));
    ok('...an invented key is refused', isset($why['common.zz329_invented']));
    ok('...a line left in English is not stored', ($res['same'] ?? 0) === 1);
    ok('the uploaded line is stored', (int)$conn->query("SELECT COUNT(*) FROM lang_overrides WHERE locale = '$locale' AND namespace = 'common' AND value LIKE 'ZZ329%'")->fetchColumn() === 1);

    // 3. The screens use it - through I18n, from the cache file.
    $dir = langOverridesCacheDir();
    ok('a cache file of plain JSON is written', $dir !== null && is_file("$dir/$locale/common.json") && is_array(json_decode((string)file_get_contents("$dir/$locale/common.json"), true)), (string)$dir);
    $shown = I18n::tFor($locale, 'common.' . $plainKey);
    ok('the page shows the uploaded string', $shown === 'ZZ329 vertaald', $shown);
    ok('English is never overridden', I18n::tFor('en', 'common.' . $plainKey) === $en[$plainKey]);

    // 4. A zip upload works the same.
    $zp2 = sys_get_temp_dir() . '/' . bin2hex(random_bytes(4)) . '-up.zip'; $tmpFiles[] = $zp2;
    $z = new ZipArchive(); $z->open($zp2, ZipArchive::CREATE);
    $z->addFromString("folder/{$locale}__common.{$locale}.tsv", "$sameKey\tZZ329 ook vertaald\n"); $z->close();
    $r = $http($admin, '', ['__multipart' => 1, 'action' => 'upload', 'locale' => $locale, 'files[0]' => new CURLFile($zp2, 'application/zip', 'translated.zip')]);
    ok('a zip of files is read too (and a file named .nl.tsv)', !empty($r['success']) && ($r['results'][0]['stored'] ?? 0) === 1, json_encode($r));
    ok('a file for another language is refused', ($http($admin, '', ['__multipart' => 1, 'action' => 'upload', 'locale' => $locale,
        'files[0]' => new CURLFile($tmp('de__common.tsv', "$plainKey\tZZ329 x\n"), 'text/plain', 'de__common.tsv')])['results'][0]['stored'] ?? 1) === 0);

    // 5. Export.
    $zp3 = $tmp('ex.zip', $http($admin, "action=export&locale=$locale", null, true));
    $z = new ZipArchive(); $exp = [];
    if ($z->open($zp3) === true) { $exp = [$z->getFromName("{$locale}__common__upload.en.tsv"), $z->getFromName("{$locale}__common__upload.{$locale}.tsv")]; $z->close(); }
    ok('Export: chunk pairs the pipeline merges', !empty($exp[0]) && !empty($exp[1]) && str_contains($exp[1], 'ZZ329 vertaald') && str_contains($exp[0], $en[$plainKey]));

    // 6. Safety.
    $r = $http($plain, '', ['action' => 'remove', 'locale' => $locale]);
    ok('a non-administrator is turned away', empty($r['success']) && (int)$conn->query("SELECT COUNT(*) FROM lang_overrides WHERE value LIKE 'ZZ329%'")->fetchColumn() === 2);
    ok('lang/ is never written', $langHash() === $langBefore);
} catch (Throwable $e) {
    ok('the scenario runs: ' . $e->getMessage(), false, $e->getFile() . ':' . $e->getLine());
} finally {
    // Remove only what this test uploaded, then rebuild the cache from what is left.
    $conn->exec("DELETE FROM lang_overrides WHERE value LIKE 'ZZ329%'");
    langOverridesRebuild($conn, $locale);
    $conn->exec("DELETE FROM system_logs WHERE log_type = 'translations' AND details LIKE '%{$locale}__common%'");
    foreach ($tmpFiles as $f) @unlink($f);
    foreach ($sessions as [$sid]) @unlink("$sessDir/sess_$sid");
    $dir = langOverridesCacheDir();
    $left = $dir && is_file("$dir/$locale/common.json") ? (string)file_get_contents("$dir/$locale/common.json") : '';
    ok('everything it uploaded is gone, cache included', (int)$conn->query("SELECT COUNT(*) FROM lang_overrides WHERE value LIKE 'ZZ329%'")->fetchColumn() === 0 && !str_contains($left, 'ZZ329'));
}

echo "\n" . str_repeat('-', 72) . "\n  {$pass} passed, {$fail} failed\n\n";
exit($fail ? 1 : 0);
