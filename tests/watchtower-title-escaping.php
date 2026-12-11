<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Watchtower never writes a record's own text into the page raw.
 *
 *   php tests/watchtower-title-escaping.php
 *
 * Why it exists (fixed in 6.5.0): the Knowledge card wrote the titles of recently published
 * articles as `${art.title}` and the Calendar card wrote event titles as `${ev.title}`, straight
 * into innerHTML. Anyone who could publish an article or add a calendar event - or a synced
 * outside calendar - could put HTML or script in a title and have it run in the browser of
 * whoever opened Watchtower, usually an administrator. Present since 1.0.0.
 *
 * The rule checked: in watchtower/index.php no template literal interpolates a property of a
 * record directly - `${x.something}`. Text from a record goes through escapeHtml() (or esc()),
 * numbers through metric() or a translation's {count}. Every such interpolation was found and
 * fixed, so the expected count is zero; a new card that writes `${row.name}` fails here.
 *
 * Reads files only. Control: the same scan of the 6.4.1 file must find the two old lines, or
 * "none found" proves nothing (skipped when git history is not available, as in a shallow CI
 * checkout - the hand-written control below still runs).
 */

chdir(__DIR__ . '/..');

$pass = 0; $fail = 0;
/** Prints one PASS or FAIL line and counts it. */
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- " . substr($detail, 0, 400) : '') . "\n"; }
}

/**
 * Raw `${ident.prop}` interpolations in some source, as "line: text".
 *
 * @return string[]
 */
function rawRecordInterpolations(string $src): array {
    $out = [];
    foreach (preg_split('/\r\n|\n/', $src) as $i => $line) {
        if (preg_match_all('/\$\{\s*[A-Za-z_$][\w$]*(?:\.[A-Za-z_$][\w$]*)+\s*\}/', $line, $m)) {
            foreach ($m[0] as $hit) $out[] = ($i + 1) . ': ' . $hit;
        }
    }
    return $out;
}

echo "\nWatchtower: record text is escaped\n" . str_repeat('=', 70) . "\n";

// Control 1 - written by hand, always runs: the scanner sees the old shape and not the new.
ok('the scanner flags `${art.title}`', count(rawRecordInterpolations('<span>${art.title}</span>')) === 1);
ok('...and not `${escapeHtml(art.title)}`', rawRecordInterpolations('<span>${escapeHtml(art.title)}</span>') === []);

// Control 2 - the real 6.4.1 file, when git history is there.
$old = @shell_exec('git show v6.4.1:watchtower/index.php 2>' . (DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null'));
if (is_string($old) && $old !== '') {
    $hits = rawRecordInterpolations($old);
    ok('the 6.4.1 file had the two raw titles (the bug)', in_array(true, array_map(fn($h) => str_contains($h, 'art.title'), $hits), true)
        && in_array(true, array_map(fn($h) => str_contains($h, 'ev.title'), $hits), true), implode(' | ', $hits));
} else {
    echo "  SKIP  the 6.4.1 control (no git history here)\n";
}

$now = rawRecordInterpolations((string)file_get_contents('watchtower/index.php'));
ok('watchtower/index.php interpolates no record property raw', $now === [], implode(' | ', $now));

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
