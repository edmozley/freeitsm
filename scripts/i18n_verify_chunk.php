<?php
/* 🔴 COMMAND LINE ONLY - see scripts/.htaccess. Over HTTP this would run for anyone, unauthenticated. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Verify one translated chunk against its English source. THE LOAD-BEARING PART.
 *
 *   php scripts/i18n_verify_chunk.php <en.tsv> <translated.tsv>
 *   php scripts/i18n_verify_chunk.php <en.tsv> <translated.tsv> --quiet
 *   php scripts/i18n_verify_chunk.php --self-test
 *
 * Exit 0 = safe to merge. Exit 1 = do not merge. Exit 2 = bad usage.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * WHY THIS IS THE MOST IMPORTANT FILE IN THE PIPELINE
 *
 * Nobody reads 69,000 translated strings, and nobody on this project reads
 * Malayalam. So every line is checked mechanically against its English source.
 * This is what makes it safe to let dozens of agents loose on a language the
 * maintainer cannot read.
 *
 * ⚠️ It checks STRUCTURE, never MEANING. A chunk that passes is safe to merge;
 * it is not certified as good Hindi. Those are different claims and this script
 * only makes the first one.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * What it checks, in the order the problems actually matter:
 *
 *  1. KEY SET      every English key present, none invented, none duplicated
 *  2. KEY ORDER    same order as English — cheap, and a reordered chunk is a
 *                  sign the agent rewrote rather than translated
 *  3. PLACEHOLDERS identical SETS of {curly} tokens, and identical printf
 *                  tokens IN THE SAME ORDER. 🔴 printf substitutes BY POSITION,
 *                  so swapping %s and %d prints the count where the name goes.
 *                  This is the one that renders wrongly rather than falling
 *                  back, so nobody ever reports it.
 *  4. HTML         same tags in the same order
 *  5. NEWLINES     same count of literal \n
 *  6. EMPTY        a non-empty English value must not come back empty
 *  7. IDENTICAL    >25% byte-identical to English is flagged, not failed —
 *                  "Email", "OK" and product names legitimately do not change
 *
 * ──────────────────────────────────────────────────────────────────────────
 * ⚠️ HTML ENTITIES: ONE NARROW CHECK, AND THE REST DELIBERATELY UNCHECKED.
 *
 * Both halves of this were measured, and they point opposite ways. Read the
 * whole note before widening it.
 *
 * ❌ WHY A GENERAL ENTITY COMPARISON IS NOT DONE — the French run of
 * 2026-09-22, 39 chunks. 34 lines had an entity sequence differing from the
 * English, and every single one was CORRECT:
 *
 *   - 33 were typographic. English writes a possessive with `&rsquo;` —
 *     "the service&rsquo;s impact" — and French rephrases to "le niveau
 *     d'impact de ce service", which has no possessive apostrophe to carry.
 *     Others swapped `&ldquo;&rdquo;` for `&laquo;&raquo;`, which is simply
 *     what French quotation marks are. Some merely reordered entities because
 *     the sentence reorders.
 *   - The 1 remaining case looked structural and was not: English had
 *     "(printers, TVs, headsets) &amp; importing" — an ampersand used as the
 *     word "and" — and French wrote "et". A French heading says "et".
 *
 * 🔑 A general check would have been 34 false positives and zero findings, and
 * a checker that cries wolf gets ignored along with the real fault it finds
 * later. So dropped, reordered and swapped entities all still pass.
 *
 * ✅ WHY ONE DIRECTION IS NOW CHECKED — the Malayalam run of 2026-09-23. A
 * translator's own byte-level check, written after this script had already
 * passed the chunks, found 23 values where English used a literal character and
 * the translation had substituted the ENTITY: `&mdash;` for —, `&hellip;` for
 * …, `&times;` for ×. Six of those chunks had already merged. Those strings are
 * not always rendered as HTML, so they show on screen as the text "&mdash;".
 *
 * 🔑 The two findings are reconciled by DIRECTION and by SET. Check only an
 * entity the translation INTRODUCED and English does not have (never one it
 * dropped), and only from a small list whose characters are trivially typeable:
 * `&mdash; &ndash; &hellip; &times;`. Quote and ampersand entities are outside
 * it by design — they are precisely the 34.
 *
 * Widen it only with the same kind of evidence: a real multi-locale run showing
 * the entity is never legitimately introduced.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * 🔑 SELF-TEST IT IN BOTH DIRECTIONS BEFORE TRUSTING IT. A verifier that has
 * never been shown to fail is decoration. `--self-test` builds a deliberately
 * broken chunk, asserts this script rejects it, then fixes it and asserts it
 * passes. Run it after any edit to this file.
 */

require __DIR__ . '/i18n_lib.php';

$args  = array_slice($argv, 1);
$quiet = in_array('--quiet', $args, true);
$args  = array_values(array_filter($args, function ($a) { return $a !== '--quiet'; }));

if (in_array('--self-test', $args, true)) { exit(i18nVerifySelfTest()); }

if (count($args) < 2) {
    fwrite(STDERR, "usage: i18n_verify_chunk.php <en.tsv> <translated.tsv> [--quiet]\n");
    fwrite(STDERR, "       i18n_verify_chunk.php --self-test\n");
    exit(2);
}

[$enPath, $trPath] = $args;
$res = i18nVerifyChunk($enPath, $trPath);

if (!$quiet || !$res['ok']) {
    foreach ($res['errors'] as $e)   echo "  FAIL  $e\n";
    foreach ($res['warnings'] as $w) echo "  warn  $w\n";
    printf("%s  %s  (%d keys)\n", $res['ok'] ? 'PASS' : 'FAIL', basename($trPath), $res['checked']);
}
exit($res['ok'] ? 0 : 1);


/**
 * @return array{ok:bool,errors:string[],warnings:string[],checked:int}
 */
function i18nVerifyChunk(string $enPath, string $trPath): array
{
    if (!is_file($enPath)) return ['ok'=>false,'errors'=>["missing English source $enPath"],'warnings'=>[],'checked'=>0];
    if (!is_file($trPath)) return ['ok'=>false,'errors'=>["missing translation $trPath"],'warnings'=>[],'checked'=>0];

    $enProb = []; $trProb = [];
    $en = i18nReadTsv($enPath, $enProb);
    $tr = i18nReadTsv($trPath, $trProb);
    $errors = [];
    foreach ($enProb as $p) $errors[] = "English source malformed: $p";
    foreach ($trProb as $p) $errors[] = "translation malformed: $p";
    // The checks themselves: includes/i18n_check.php (shared with the upload, GH #329).
    return i18nVerifyRows($en, $tr, $errors);
}


/**
 * Prove the verifier can fail, and then pass. Both directions, every check.
 */
function i18nVerifySelfTest(): int
{
    $dir = sys_get_temp_dir() . '/i18n_selftest_' . getmypid();
    @mkdir($dir, 0777, true);
    $enP = "$dir/en.tsv";

    // English source exercising every rule at once.
    $en = [
        'a.greeting' => 'Hello {name}, you have {n} tickets',
        'a.counts'   => 'Imported %d of %s',
        'a.markup'   => 'See <strong>the guide</strong> for <em>details</em>',
        'a.lines'    => "First line\nSecond line",
        'a.blank'    => '',
        'a.brand'    => 'IMAP',
        // Regression guards from the first real run, both found by using it:
        'a.percent'  => 'served at ~10% of normal cost',          // NOT a "% o" token
        'a.reorder'  => 'Click <strong>Reset</strong> to clear <em>all</em> of it',
        // Entity vs character. English uses the CHARACTER here and the
        // ENTITY below, deliberately - the rule is "whichever English uses".
        'a.dashchar' => 'Leave it blank — nothing happens',
        'a.dashent'  => 'Leave it blank &mdash; nothing happens',
        'a.poss'     => 'the service&rsquo;s impact',
        'a.quoted'   => 'click &ldquo;Reset&rdquo; now',
        // Not HTML, but reads as an unclosed tag - in the English too.
        'a.pattern'  => 'Files are kept as yyyy/mm/dd/<random>.bin',
    ];
    i18nWriteTsv($enP, $en);

    // The good translation every case starts from.
    $base = [
        'a.greeting'=>'Hola {name}, tienes {n} tickets',
        'a.counts'  =>'Importados %d de %s',
        'a.markup'  =>'Ver <strong>la guia</strong> para <em>detalles</em>',
        'a.lines'   =>"Primera linea\nSegunda linea",
        'a.blank'   =>'',
        'a.brand'   =>'IMAP',
        'a.percent' =>'servido al ~10% del coste normal',
        'a.reorder' =>'<em>Todo</em> se borra al pulsar <strong>Reset</strong>',
        'a.dashchar'=>'Dejalo en blanco — no pasa nada',
        'a.dashent' =>'Dejalo en blanco &mdash; no pasa nada',
        'a.poss'    =>'el impacto del servicio&rsquo;s',
        'a.quoted'  =>'pulsa &ldquo;Reset&rdquo; ahora',
        'a.pattern' =>'Los archivos se guardan como yyyy/mm/dd/<random>.bin',
    ];

    /** Each case is the good translation with exactly one thing done to it. */
    $with = function (array $changes) use ($base) {
        $r = $base;
        foreach ($changes as $k => $v) {
            if ($v === null) unset($r[$k]); else $r[$k] = $v;
        }
        return $r;
    };

    $cases = [
        'a good translation'        => [$base, true],
        'a dropped {placeholder}'  => [$with(['a.greeting' => 'Hola, tienes {n} tickets']), false],
        'SWAPPED %d and %s'        => [$with(['a.counts'   => 'Importados %s de %d']), false],
        'a lost HTML tag'          => [$with(['a.markup'   => 'Ver la guia para <em>detalles</em>']), false],
        'UNBALANCED html'          => [$with(['a.markup'   => 'Ver <strong>la guia para <em>detalles</em>']), false],
        'a lost line break'        => [$with(['a.lines'    => 'Primera linea Segunda linea']), false],
        'a missing key'            => [$with(['a.brand'    => null]), false],
        'an invented key'          => [$with(['a.extra'    => 'nuevo']), false],
        'reordered keys'           => [array_reverse($base, true), false],
        'a blanked value'          => [$with(['a.greeting' => '']), false],

        /* ── regressions from the first real run (39 agents, 7,531 strings) ──
           Both of these were REJECTED by the original rules and should not be.
           They are the reason this self-test grew. */
        'prose % translated freely' => [$with(['a.percent' => 'servido a aproximadamente el 10 por ciento del coste']), true],
        'HTML reordered for SOV'    => [$with(['a.reorder' => '<strong>Reset</strong> pulsa para borrar <em>todo</em>']), true],
        /* ...and the one real fault the relaxed rule must STILL catch: an
           emphasised phrase dropped, so the multiset no longer matches. */
        'an <em> pair dropped'      => [$with(['a.reorder' => 'Click <strong>Reset</strong> to clear all of it']), false],

        /* ── entity vs character (23 real defects in one locale) ── */
        '&mdash; where English has —'  => [$with(['a.dashchar' => 'Dejalo en blanco &mdash; no pasa nada']), false],
        'dropping &mdash; for the char'=> [$with(['a.dashent'  => 'Dejalo en blanco — no pasa nada']), true],
        /* the French measurement: a rephrase that loses &rsquo;, and a
           locale using its own quotation marks, must BOTH still pass. */
        'a rephrase losing &rsquo;'     => [$with(['a.poss'      => 'el impacto del servicio']), true],
        '&laquo; for &ldquo;'           => [$with(['a.quoted'    => 'pulsa &laquo;Reset&raquo; ahora']), true],
        /* ...but punctuation STYLE is the translator's: an extra character
           dash English does not have is not a defect. */
        'an extra literal dash'       => [$with(['a.greeting' => 'Hola {name} — tienes {n} tickets']), true],

        /* ── a literal <random> that is not HTML (files.settings.storage_root_desc) ──
           The English is "unbalanced" in exactly the same way, so a faithful
           translation must pass - and one that drops the pattern must not. */
        '<random> kept as in English' => [$base, true],
        '<random> pattern dropped'    => [$with(['a.pattern' => 'Los archivos se guardan como yyyy/mm/dd/random.bin']), false],
    ];

    $pass = 0; $fail = 0;
    foreach ($cases as $label => [$rows, $expectOk]) {
        $p = "$dir/tr.tsv";
        i18nWriteTsv($p, $rows);
        $r = i18nVerifyChunk($enP, $p);
        $ok = ($r['ok'] === $expectOk);
        printf("  %-4s %-34s expected %s, got %s%s\n",
            $ok ? 'ok' : 'BAD', $label,
            $expectOk ? 'PASS' : 'FAIL', $r['ok'] ? 'PASS' : 'FAIL',
            (!$ok && $r['errors']) ? '   [' . $r['errors'][0] . ']' : '');
        $ok ? $pass++ : $fail++;
    }

    // The no-tab case needs a raw file, since i18nWriteTsv always writes one.
    file_put_contents("$dir/notab.tsv", "a.greeting\tHola {name}, tienes {n} tickets\na.blank\n");
    $r = i18nVerifyChunk($enP, "$dir/notab.tsv");
    $sawTab = false;
    foreach ($r['errors'] as $e) if (str_contains($e, 'no tab')) $sawTab = true;
    printf("  %-4s %-34s %s\n", $sawTab ? 'ok' : 'BAD', 'a key with no tab at all',
        $sawTab ? 'reported, not silently dropped' : 'NOT REPORTED');
    $sawTab ? $pass++ : $fail++;

    array_map('unlink', glob("$dir/*"));
    @rmdir($dir);

    printf("\n%d passed, %d failed\n", $pass, $fail);
    if ($fail) { echo "🔴 THE VERIFIER IS NOT TRUSTWORTHY. Do not run a fan-out until this is green.\n"; return 1; }
    echo "The verifier fails what it should fail and passes what it should pass.\n";
    return 0;
}
