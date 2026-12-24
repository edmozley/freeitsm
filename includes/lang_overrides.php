<?php
/**
 * Translations uploaded from System -> Translations (GH #329, from @pappas81's idea in #303).
 *
 * Download the strings a language is missing, translate them anywhere - by hand or with
 * an AI tool - and upload the result: FreeITSM checks every line exactly as the project's
 * own pipeline does (includes/i18n_check.php, i18nVerifyRows()) and uses what passes.
 * Agreed design: wiki Translations-Upload-Design (Ed, 5 Dec 2026).
 *
 *   lang_overrides        the master copy: (locale, namespace, string_key) -> value
 *   cache file            what pages read: uploads/lang/<locale>/<namespace>.json, plain
 *                         data (JSON, never PHP), written on every change. I18n::loadNamespace()
 *                         lays it over lang/<locale>/<namespace>.php. Pages never query the
 *                         database for this (Ed asked about performance).
 *
 * NOTHING IS WRITTEN INTO THE APPLICATION: lang/*.php are never touched, so it works on a
 * read-only or Docker install and survives an upgrade - and a bug here can never write code.
 *
 * TRAP: the cache folder is rebuilt from the table (langOverridesRebuild()) after every
 * upload and remove, and whenever System -> Translations opens. If uploads/ cannot be
 * written, the cache goes to the server's temp folder instead (langOverridesCacheDir()) -
 * still plain data, still read the same way; a temp folder emptied by a restart is filled
 * again the next time the page opens.
 *
 * @wiki Translations-Upload-Developer-Guide
 */
require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/i18n_check.php';
require_once __DIR__ . '/service_context.php';

function langOverridesReady(PDO $conn): bool
{
    static $r = [];
    $k = spl_object_id($conn);
    if (!isset($r[$k])) {
        try { $conn->query("SELECT 1 FROM lang_overrides LIMIT 0"); $r[$k] = true; } catch (Throwable $e) { $r[$k] = false; }
    }
    return $r[$k];
}

/** The locales that can be translated here: every supported one but English (the source). */
function langOverridesLocales(): array
{
    $out = [];
    foreach (I18n::getSupportedLocales() as $code => $name) if ($code !== 'en') $out[$code] = $name;
    return $out;
}

function langOverridesCheckLocale(string $locale): string
{
    if (!isset(langOverridesLocales()[$locale])) throw new ServiceError('validation', 'invalid_field', 'Choose a language.');
    return $locale;
}

/** Every namespace (lang/en/<namespace>.php), sorted. */
function langOverridesNamespaces(): array
{
    $out = [];
    foreach (glob(__DIR__ . '/../lang/en/*.php') ?: [] as $f) {
        $ns = basename($f, '.php');
        if (preg_match('/^[a-z0-9_-]+$/', $ns)) $out[] = $ns;
    }
    sort($out);
    return $out;
}

/** A namespace's strings as dotted key => value, from the shipped file only. */
function langOverridesShipped(string $locale, string $ns): array
{
    $f = __DIR__ . "/../lang/$locale/$ns.php";
    $a = is_file($f) ? (require $f) : [];
    return is_array($a) ? i18nFlatten($a) : [];
}

/** The uploaded strings for a locale (and a namespace): [namespace => [key => value]]. */
function langOverridesStored(PDO $conn, string $locale, ?string $ns = null): array
{
    if (!langOverridesReady($conn)) return [];
    $s = $conn->prepare("SELECT namespace, string_key, value FROM lang_overrides WHERE locale = ?" . ($ns !== null ? ' AND namespace = ?' : '') . " ORDER BY id");
    $s->execute($ns !== null ? [$locale, $ns] : [$locale]);
    $out = [];
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$r['namespace']][$r['string_key']] = (string)$r['value'];
    return $out;
}

/**
 * How complete a language is, per namespace: English keys, translated in the shipped
 * file, uploaded here, and still missing (falling back to English).
 */
function langOverridesCoverage(PDO $conn, string $locale): array
{
    $locale = langOverridesCheckLocale($locale);
    $stored = langOverridesStored($conn, $locale);
    $rows = [];
    $tot = ['english' => 0, 'shipped' => 0, 'uploaded' => 0, 'missing' => 0];
    foreach (langOverridesNamespaces() as $ns) {
        $en = langOverridesShipped('en', $ns);
        $sh = array_intersect_key(langOverridesShipped($locale, $ns), $en);
        $up = array_diff_key(array_intersect_key($stored[$ns] ?? [], $en), $sh);
        $missing = count($en) - count($sh) - count($up);
        $r = ['namespace' => $ns, 'english' => count($en), 'shipped' => count($sh), 'uploaded' => count($up), 'missing' => max(0, $missing)];
        foreach ($tot as $k => $v) $tot[$k] += $r[$k];
        $rows[] = $r;
    }
    return ['locale' => $locale, 'namespaces' => $rows, 'total' => $tot];
}

/** The strings a locale is missing, per namespace, in English order: [ns => [key => English]]. */
function langOverridesMissing(PDO $conn, string $locale): array
{
    $stored = langOverridesStored($conn, $locale);
    $out = [];
    foreach (langOverridesNamespaces() as $ns) {
        $en = langOverridesShipped('en', $ns);
        $have = langOverridesShipped($locale, $ns) + ($stored[$ns] ?? []);
        $miss = array_diff_key($en, $have);
        if ($miss) $out[$ns] = $miss;
    }
    return $out;
}

/**
 * A few terms the language already uses - the glossary in the download, so a
 * translator (or an AI) keeps to the words the rest of the screens use.
 */
function langOverridesGlossary(string $locale, int $max = 60): array
{
    $en = langOverridesShipped('en', 'common');
    $tr = langOverridesShipped($locale, 'common');
    $out = [];
    foreach ($en as $k => $v) {
        if (!isset($tr[$k]) || $tr[$k] === $v || mb_strlen($v) > 30 || preg_match('/[{<]/', $v)) continue;
        $out[$v] = $tr[$k];
        if (count($out) >= $max) break;
    }
    return $out;
}

/** The download: a zip of the missing strings as TSV, one file per namespace, plus a guide. Returns the zip's path (a temp file). */
function langOverridesDownloadZip(PDO $conn, string $locale): string
{
    $locale = langOverridesCheckLocale($locale);
    $name = langOverridesLocales()[$locale];
    $zipPath = tempnam(sys_get_temp_dir(), 'fitsm-lang');
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Could not make the zip.');
    $count = 0;
    foreach (langOverridesMissing($conn, $locale) as $ns => $rows) {
        $tsv = '';
        foreach ($rows as $k => $v) $tsv .= $k . "\t" . i18nTsvEscape($v) . "\n";
        $zip->addFromString("{$locale}__{$ns}.tsv", $tsv);
        $count += count($rows);
    }
    $gloss = '';
    foreach (langOverridesGlossary($locale) as $en => $tr) $gloss .= "  $en  =>  $tr\n";
    $zip->addFromString('README.txt', str_replace(["\r\n", "\n"], "\r\n",
        "FreeITSM - strings to translate into $name ($locale)\n"
        . "==========================================================\n\n"
        . "$count strings are not translated into $name yet. Each .tsv file holds one\n"
        . "part of FreeITSM: one string per line, the key, a TAB, then the English.\n\n"
        . "WHAT TO DO\n"
        . "  1. Replace the English after each TAB with $name. By hand, or give a file\n"
        . "     to an AI tool together with these rules.\n"
        . "  2. Upload the files (or this zip) under System -> Translations.\n"
        . "     FreeITSM checks every line, uses what passes and lists anything it could not.\n\n"
        . "THE RULES - a line that breaks one is not used\n"
        . "  - Never change the key (the part before the TAB), and keep the TAB.\n"
        . "  - Keep every {placeholder} exactly as it is, e.g. {name} or {count}.\n"
        . "  - Keep HTML tags such as <strong>...</strong> and the text inside translated.\n"
        . "  - Keep %s and %d in the same order.\n"
        . "  - Keep \\n (a line break) wherever the English has one.\n"
        . "  - One line per string. Do not add or remove lines.\n"
        . "  - Save as UTF-8 text.\n\n"
        . "WORDS $name ALREADY USES (keep to them)\n" . ($gloss !== '' ? $gloss : "  (none yet)\n")));
    $zip->close();
    return $zipPath;
}

/**
 * Check and store one uploaded file's strings. Every line is checked against English,
 * one at a time, so a mistake in one string does not lose the others: what passes is
 * stored, what fails is returned with the reason.
 *
 * @return array{namespace:string, stored:int, same:int, failed:list<array{key:string,error:string}>}
 */
/**
 * Is every tag in the translation one the English string already has, exactly?
 *
 * TRAP: pages print translated strings as HTML, so an uploaded string is markup. The
 * shared check (i18nVerifyRows) compares tag NAMES only, which lets a <strong> gain an
 * attribute the English never had. An upload may only reuse the English tags verbatim;
 * whitespace inside a tag is the one difference allowed.
 */
function langOverridesTagsAsShipped(string $english, string $translation): bool
{
    $norm = function (string $s): array {
        preg_match_all('#</?[a-zA-Z][^>]*>#', $s, $m);
        return array_unique(array_map(fn($t) => preg_replace('/\s+/', ' ', $t), $m[0]));
    };
    $allowed = array_flip($norm($english));
    foreach ($norm($translation) as $tag) {
        if (!isset($allowed[$tag])) return false;
    }
    // A "<" that does not open a well-formed tag (e.g. "<img src=x onerror=..." with no
    // closing ">") must not slip past the pattern above.
    $bare = preg_replace('#</?[a-zA-Z][^>]*>#', '', $translation);
    $bareEn = preg_replace('#</?[a-zA-Z][^>]*>#', '', $english);
    return !preg_match('#<[a-zA-Z/!?]#', $bare) || preg_match('#<[a-zA-Z/!?]#', $bareEn);
}

function langOverridesImportTsv(PDO $conn, ActorContext $ctx, string $locale, string $ns, string $text): array
{
    if (!preg_match('/^[a-z0-9_-]+$/', $ns) || !is_file(__DIR__ . "/../lang/en/$ns.php")) {
        throw new ServiceError('validation', 'invalid_field', "\"$ns\" is not a part of FreeITSM - keep the file's name as it was downloaded.");
    }
    $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);   // a BOM some editors add
    $problems = [];
    $tr = i18nParseTsv($text, $problems);
    $en = langOverridesShipped('en', $ns);
    $failed = [];
    foreach ($problems as $p) $failed[] = ['key' => '', 'error' => $p];
    $ok = []; $same = 0;
    foreach ($tr as $k => $v) {
        if (!array_key_exists($k, $en)) { $failed[] = ['key' => $k, 'error' => 'There is no such string in this part of FreeITSM.']; continue; }
        $r = i18nVerifyRows([$k => $en[$k]], [$k => $v]);
        if (!$r['ok']) { $failed[] = ['key' => $k, 'error' => preg_replace('/^' . preg_quote($k, '/') . ': /', '', $r['errors'][0])]; continue; }
        if (!langOverridesTagsAsShipped($en[$k], $v)) { $failed[] = ['key' => $k, 'error' => 'A tag differs from the English one. Keep each tag exactly as it is in English, and translate only the text around it.']; continue; }
        if ($v === $en[$k] && trim($v) !== '') { $same++; continue; }   // still English: nothing to store
        $ok[$k] = $v;
    }
    if ($ok) {
        $up = $conn->prepare("INSERT INTO lang_overrides (locale, namespace, string_key, value, updated_by_id, updated_datetime)
                              VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP())
                              ON DUPLICATE KEY UPDATE value = VALUES(value), updated_by_id = VALUES(updated_by_id), updated_datetime = VALUES(updated_datetime)");
        foreach ($ok as $k => $v) $up->execute([$locale, $ns, $k, $v, $ctx->actorId ?: null]);
    }
    return ['namespace' => $ns, 'stored' => count($ok), 'same' => $same, 'failed' => $failed];
}

/**
 * An upload: one or more .tsv files, or a .zip of them. The namespace comes from each
 * file's name - <locale>__<namespace>.tsv as downloaded (anything after the namespace is
 * ignored, so de__tickets.de.tsv works too).
 *
 * @param array<string,string> $files  name => contents
 */
function langOverridesUpload(PDO $conn, ActorContext $ctx, string $locale, array $files): array
{
    $locale = langOverridesCheckLocale($locale);
    if (!langOverridesReady($conn)) throw new ServiceError('conflict', 'not_ready', 'Run Database Verification first.');
    $tsvs = [];
    foreach ($files as $name => $data) {
        if (preg_match('/\.zip$/i', $name)) {
            $tmp = tempnam(sys_get_temp_dir(), 'fitsm-up');
            file_put_contents($tmp, $data);
            $zip = new ZipArchive();
            if ($zip->open($tmp) !== true) { @unlink($tmp); throw new ServiceError('validation', 'invalid_field', "$name is not a zip file that can be opened."); }
            for ($i = 0; $i < $zip->numFiles && $i < 500; $i++) {
                $n = $zip->getNameIndex($i);
                if (!preg_match('/\.tsv$/i', $n) || ($st = $zip->statIndex($i)) === false || $st['size'] > 5_000_000) continue;
                $tsvs[basename($n)] = (string)$zip->getFromIndex($i);
            }
            $zip->close();
            @unlink($tmp);
        } elseif (preg_match('/\.tsv$/i', $name)) {
            $tsvs[basename($name)] = $data;
        }
    }
    if (!$tsvs) throw new ServiceError('validation', 'invalid_field', 'Upload the .tsv files you translated, or a .zip of them.');
    $results = [];
    foreach ($tsvs as $name => $data) {
        $parts = explode('__', preg_replace('/\.tsv$/i', '', $name));
        $ns = count($parts) >= 2 ? explode('.', $parts[1])[0] : '';
        try {
            if (count($parts) >= 2 && $parts[0] !== $locale) throw new ServiceError('validation', 'invalid_field', "This file is for \"{$parts[0]}\", not $locale.");
            $results[] = ['file' => $name] + langOverridesImportTsv($conn, $ctx, $locale, $ns, $data);
        } catch (ServiceError $e) {
            $results[] = ['file' => $name, 'namespace' => $ns, 'stored' => 0, 'same' => 0, 'failed' => [['key' => '', 'error' => $e->getMessage()]]];
        }
    }
    langOverridesRebuild($conn, $locale);
    langOverridesLog($conn, $ctx, ['action' => 'upload', 'locale' => $locale,
        'files' => array_map(fn($r) => "{$r['file']}: {$r['stored']} stored, " . count($r['failed']) . ' refused', $results)]);
    return $results;
}

/** Take a language's uploaded strings away (all of them, or one namespace's). */
function langOverridesRemove(PDO $conn, ActorContext $ctx, string $locale, ?string $ns = null): int
{
    $locale = langOverridesCheckLocale($locale);
    if (!langOverridesReady($conn)) return 0;
    $s = $conn->prepare("DELETE FROM lang_overrides WHERE locale = ?" . ($ns !== null ? ' AND namespace = ?' : ''));
    $s->execute($ns !== null ? [$locale, $ns] : [$locale]);
    $n = $s->rowCount();
    langOverridesRebuild($conn, $locale);
    langOverridesLog($conn, $ctx, ['action' => 'remove', 'locale' => $locale, 'namespace' => $ns, 'rows' => $n]);
    return $n;
}

/**
 * The export: the uploaded strings as chunk pairs the project's own pipeline merges
 * (scripts/i18n_gated_merge.php) - <locale>__<ns>__upload.en.tsv and .<locale>.tsv.
 */
function langOverridesExportZip(PDO $conn, string $locale): string
{
    $locale = langOverridesCheckLocale($locale);
    $zipPath = tempnam(sys_get_temp_dir(), 'fitsm-lang');
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Could not make the zip.');
    foreach (langOverridesStored($conn, $locale) as $ns => $rows) {
        $en = langOverridesShipped('en', $ns);
        $rows = array_intersect_key(array_replace(array_intersect_key($en, $rows), $rows), $en);   // English order
        $a = $b = '';
        foreach ($rows as $k => $v) { $a .= $k . "\t" . i18nTsvEscape($en[$k]) . "\n"; $b .= $k . "\t" . i18nTsvEscape($v) . "\n"; }
        $zip->addFromString("{$locale}__{$ns}__upload.en.tsv", $a);
        $zip->addFromString("{$locale}__{$ns}__upload.{$locale}.tsv", $b);
    }
    $zip->addFromString('README.txt', "Translations uploaded to this FreeITSM install, as chunk pairs the project merges with\r\nscripts/i18n_gated_merge.php $locale <this folder>. Offer them to the project at\r\nhttps://github.com/edmozley/freeitsm - thank you.\r\n");
    $zip->close();
    return $zipPath;
}

// ─── The cache the pages read ────────────────────────────────────────────────

/** Where the cache lives: uploads/lang, or the temp folder when uploads/ cannot be written. */
function langOverridesCacheDir(bool $forWriting = false): ?string
{
    $main = dirname(__DIR__) . '/uploads/lang';
    $temp = rtrim(sys_get_temp_dir(), '/\\') . '/freeitsm-lang-' . substr(md5(dirname(__DIR__)), 0, 12);
    if (!$forWriting) return is_dir($main) ? $main : (is_dir($temp) ? $temp : null);
    if (is_dir($main) ? is_writable($main) : @mkdir($main, 0775, true)) {
        if (!is_file("$main/.htaccess")) @file_put_contents("$main/.htaccess", "# Read by includes/i18n.php only (GH #329).\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n");
        return $main;
    }
    return (is_dir($temp) || @mkdir($temp, 0775, true)) ? $temp : null;
}

/** Write a locale's cache files from the table - every namespace it has, and none it does not. */
function langOverridesRebuild(PDO $conn, string $locale): bool
{
    $dir = langOverridesCacheDir(true);
    if ($dir === null) return false;
    $ldir = "$dir/$locale";
    $stored = langOverridesStored($conn, $locale);
    if (!$stored) {
        foreach (glob("$ldir/*.json") ?: [] as $f) @unlink($f);
        @rmdir($ldir);
        return true;
    }
    if (!is_dir($ldir) && !@mkdir($ldir, 0775, true)) return false;
    foreach (glob("$ldir/*.json") ?: [] as $f) if (!isset($stored[basename($f, '.json')])) @unlink($f);
    foreach ($stored as $ns => $rows) {
        $tmp = "$ldir/$ns.json." . getmypid();
        if (@file_put_contents($tmp, json_encode(i18nUnflatten($rows), JSON_UNESCAPED_UNICODE)) === false) return false;
        @rename($tmp, "$ldir/$ns.json");   // replaced whole, never half-written
    }
    return true;
}

/** Every locale's cache, from the table - when System -> Translations opens. */
function langOverridesRebuildAll(PDO $conn): void
{
    if (!langOverridesReady($conn)) return;
    foreach (array_keys(langOverridesLocales()) as $l) langOverridesRebuild($conn, $l);
}

function langOverridesLog(PDO $conn, ActorContext $ctx, array $details): void
{
    $conn->prepare("INSERT INTO system_logs (log_type, analyst_id, details, created_datetime) VALUES ('translations', ?, ?, UTC_TIMESTAMP())")
         ->execute([$ctx->actorId ?: null, json_encode($details, JSON_UNESCAPED_UNICODE)]);
}
