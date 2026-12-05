<?php
/* 🔴 COMMAND LINE ONLY - see scripts/.htaccess. Over HTTP this would run for anyone, unauthenticated. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// The pure checks (flatten, TSV escape and parse, placeholders, HTML, i18nVerifyRows) live in
// includes/ so the web upload (System -> Translations, GH #329) shares this one copy.
require_once __DIR__ . '/../includes/i18n_check.php';
/**
 * Shared helpers for the translation pipeline.
 *
 * The pipeline exists because English keeps moving and 24 locales do not follow
 * it. A missing key falls back to English and renders perfectly, so a
 * half-translated module looks finished until somebody who reads that language
 * opens it. `scripts/i18n_audit.php` finds the gap; these scripts fill it.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * THE SPLIT OF RESPONSIBILITY IS THE WHOLE DESIGN
 *
 *   Translating agents READ English and WRITE A TSV. They never touch a file
 *   under lang/. A bad agent therefore cannot damage anything.
 *
 *   The orchestrator verifies mechanically, then merges. Every destructive
 *   step stays under one pair of hands.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * 🔴 WHY A MERGE TOOL EXISTS AT ALL, rather than writing whole files:
 * a locale file that already holds 358 of 2,049 keys is PARTIAL, not absent.
 * Writing it wholesale discards what is there. And appending a second
 * `'section' => [...]` to a PHP array REPLACES the first — silently deleting
 * every translation in it — and still passes `php -l`. So merging is done by
 * parsing, deep-merging in memory, and re-emitting the whole file.
 *
 * ⚠️ TSV, not JSON or CSV: a translated UI string is full of apostrophes and
 * commas and the odd quote. Tab is the one character that does not occur in any
 * of the 12,523 English keys or values (verified), so it is the only separator
 * that needs no quoting rules for an agent to get wrong.
 */

/** Keys are flattened on dots. Verified: no English key contains a dot or a tab. */





/** Read a 2-column TSV into key => value, reporting malformed lines. */
function i18nReadTsv(string $path, array &$problems = []): array
{
    $text = @file_get_contents($path);
    if ($text === false) { $problems[] = "cannot open $path"; return []; }
    return i18nParseTsv($text, $problems);
}

/** Write key => value as TSV. */
function i18nWriteTsv(string $path, array $rows): int
{
    $buf = '';
    foreach ($rows as $k => $v) $buf .= $k . "\t" . i18nTsvEscape((string)$v) . "\n";
    @mkdir(dirname($path), 0777, true);
    file_put_contents($path, $buf);
    return count($rows);
}





/** Emit a lang array as a PHP file, stable and readable. */
function i18nEmitPhpFile(array $tree, string $header): string
{
    $out = "<?php\n" . $header . "\nreturn " . i18nExport($tree, 0) . ";\n";
    return $out;
}

/** var_export with the house style: short arrays, single quotes, 4-space indent. */
function i18nExport($v, int $depth): string
{
    $pad  = str_repeat('    ', $depth + 1);
    $padC = str_repeat('    ', $depth);
    if (!is_array($v)) {
        return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], (string)$v) . "'";
    }
    if ($v === []) return '[]';
    $lines = [];
    foreach ($v as $k => $vv) {
        $key = is_int($k) ? $k : "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], (string)$k) . "'";
        $lines[] = $pad . $key . ' => ' . i18nExport($vv, $depth + 1) . ',';
    }
    return "[\n" . implode("\n", $lines) . "\n" . $padC . ']';
}

/** Load a lang file, or [] when it does not exist. */
function i18nLoad(string $path): array
{
    if (!is_file($path)) return [];
    $v = require $path;
    return is_array($v) ? $v : [];
}

/**
 * Bytes a set of rows will occupy as TSV — key, tab, value, newline.
 *
 * 🔴 This is the number that decides whether an agent survives its chunk.
 * See the --maxbytes note in i18n_chunk.php: key count predicted neither of
 * the two output-token deaths on the French run; size predicted both.
 */
function i18nRowBytes(array $rows): int
{
    $b = 0;
    foreach ($rows as $k => $v) $b += strlen((string)$k) + strlen((string)$v) + 2;
    return $b;
}

/**
 * Split one oversized section into parts under $maxBytes, cutting only at
 * SECOND-level key boundaries.
 *
 * 🔑 The boundary choice is the whole point. `tickets.settings` is one section
 * of 39 KB, far too big for one agent, but `settings.modals`, `settings.sla`
 * and `settings.numbering` are each a coherent screen. Cutting there keeps a
 * dialogue whole; cutting at an arbitrary key count is how you get the first
 * half of a screen in one register and the second half in another.
 *
 * A single second-level group that is itself over the limit is returned whole
 * rather than cut mid-screen — it is reported as oversized and wants a human
 * deciding how to divide it.
 */
function i18nSplitSection(array $rows, int $maxBytes): array
{
    $groups = [];
    foreach ($rows as $k => $v) {
        $p = explode(I18N_SEP, (string)$k);
        $g = isset($p[1]) ? $p[0] . I18N_SEP . $p[1] : $p[0];
        $groups[$g][$k] = $v;
    }

    $parts = []; $cur = []; $curB = 0;
    foreach ($groups as $g) {
        $b = i18nRowBytes($g);
        if ($cur && $curB + $b > $maxBytes) { $parts[] = $cur; $cur = []; $curB = 0; }
        foreach ($g as $k => $v) $cur[$k] = $v;
        $curB += $b;
    }
    if ($cur) $parts[] = $cur;
    return $parts;
}
