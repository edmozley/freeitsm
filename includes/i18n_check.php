<?php
/**
 * The translation checks, shared (GH #329).
 *
 * Pure functions - no files, no database, no output - so they can be used from
 * the web (System -> Translations, uploads checked before they are stored) and from
 * the command-line pipeline (scripts/i18n_lib.php, scripts/i18n_verify_chunk.php),
 * which require this file. Moved here unchanged from scripts/i18n_lib.php and
 * scripts/i18n_verify_chunk.php, whose CLI-only guard stops them being included by
 * a web page. `php scripts/i18n_verify_chunk.php --self-test` proves they still
 * fail what they should and pass what they should.
 *
 * TRAP: no PHP_SAPI guard here, and nothing here may read or write a file - it is
 * reachable from web code.
 */

if (!defined('I18N_SEP')) define('I18N_SEP', '.');

/**
 * Flatten a nested lang array to dotted key => string value.
 *
 * @return array<string,string>
 */
function i18nFlatten(array $a, string $prefix = ''): array
{
    $out = [];
    foreach ($a as $k => $v) {
        $key = $prefix === '' ? (string)$k : $prefix . I18N_SEP . $k;
        if (is_array($v)) {
            foreach (i18nFlatten($v, $key) as $kk => $vv) $out[$kk] = $vv;
        } else {
            $out[$key] = (string)$v;
        }
    }
    return $out;
}

/**
 * Rebuild a nested array from dotted keys.
 *
 * ⚠️ Insertion order is preserved, which is what lets the emitted file keep
 * English's key order — the verifier checks order, so this has to be stable.
 */
function i18nUnflatten(array $flat): array
{
    $out = [];
    foreach ($flat as $dotted => $val) {
        $parts = explode(I18N_SEP, $dotted);
        $ref = &$out;
        foreach ($parts as $i => $p) {
            if ($i === count($parts) - 1) { $ref[$p] = $val; break; }
            if (!isset($ref[$p]) || !is_array($ref[$p])) $ref[$p] = [];
            $ref = &$ref[$p];
        }
        unset($ref);
    }
    return $out;
}

/**
 * Escape a value for one TSV cell.
 *
 * 13 English values contain a real newline. A raw newline would end the record,
 * so it travels as a literal backslash-n and the verifier counts them on both
 * sides — a lost line break changes the rendering of a multi-line hint.
 */
function i18nTsvEscape(string $s): string
{
    return str_replace(["\\", "\r\n", "\n", "\t"], ['\\\\', '\\n', '\\n', ' '], $s);
}

/** Inverse of i18nTsvEscape(). */
function i18nTsvUnescape(string $s): string
{
    // Order matters: decode \\ last so "\\n" does not become a newline.
    $s = str_replace('\\n', "\n", $s);
    return str_replace('\\\\', '\\', $s);
}

/** The placeholder tokens in a string: {name} style and printf style, in order. */
function i18nPlaceholders(string $s): array
{
    $curly = [];
    if (preg_match_all('/\{[a-zA-Z0-9_]+\}/', $s, $m)) $curly = $m[0];
    $printf = [];
    /* %s %d %1$s %02d %-10s — the conversion, as written, in the order it appears.
       ⚠️ THE SPACE FLAG IS DELIBERATELY NOT SUPPORTED. C allows "% d", but no
       English string in this product uses it, and matching it made every prose
       percentage look like a placeholder: "~10% of normal cost" parsed as the
       token "% o", so a correct translation that moved the word "of" was
       rejected. Measured before removing it — all five `% <letter>` occurrences
       in the corpus are literal percent signs ("{pct}% uploaded", "this % of
       their SLA elapsed"), and none is a conversion. */
    if (preg_match_all('/%(?:\d+\$)?[-+0#\']*[0-9]*(?:\.\d+)?[bcdeEfFgGosuxX%]/', $s, $m)) {
        $printf = array_values(array_filter($m[0], function ($t) { return $t !== '%%'; }));
    }
    return ['curly' => $curly, 'printf' => $printf];
}

/** The HTML tag names in a string, in order of appearance. */
function i18nHtmlTags(string $s): array
{
    $tags = [];
    if (preg_match_all('#</?([a-zA-Z][a-zA-Z0-9]*)\b#', $s, $m)) $tags = array_map('strtolower', $m[1]);
    return $tags;
}

/**
 * The tags as a multiset: name => count. This, not the sequence, is what must
 * match across a translation.
 *
 * 🔑 WHY NOT THE ORDER. Hindi, Tamil and the other Indian languages here are
 * subject-object-verb, so the emphasised phrase in a sentence legitimately
 * moves: `<strong>Reset</strong> to clear` becomes a clause where the
 * `<strong>` lands after the link rather than before it. Requiring the same
 * linear order rejected four correct translations in the first real run.
 *
 * What must NOT change is which tags appear, how many of each, and that they
 * still nest — so those are checked instead, and a pure reorder is reported as
 * a note rather than a failure.
 */
function i18nHtmlMultiset(string $s): array
{
    $c = array_count_values(i18nHtmlTags($s));
    ksort($c);
    return $c;
}

/**
 * Is the markup in this string balanced and properly nested?
 *
 * This is the half of the old order check that was actually load-bearing: a
 * translation that drops a closing tag renders the rest of the screen inside a
 * bold link, and nothing reports it.
 */
function i18nHtmlBalanced(string $s): bool
{
    $void = ['br','img','hr','input','meta','link'];
    $stack = [];
    if (preg_match_all('#<(/?)([a-zA-Z][a-zA-Z0-9]*)\b[^>]*?(/?)>#', $s, $m, PREG_SET_ORDER)) {
        foreach ($m as $t) {
            $name = strtolower($t[2]);
            if ($t[3] === '/' || in_array($name, $void, true)) continue;   // self-closing or void
            if ($t[1] === '') { $stack[] = $name; continue; }
            if (array_pop($stack) !== $name) return false;
        }
    }
    return $stack === [];
}

/**
 * Parse 2-column TSV text into key => value, reporting malformed lines (the body of
 * scripts' i18nReadTsv(), which now reads the file and calls this).
 */
function i18nParseTsv(string $text, array &$problems = []): array
{
    $out = [];
    $n = 0;
    foreach (preg_split('/\n/', str_replace("\r\n", "\n", $text)) as $line) {
        $n++;
        $line = rtrim($line, "\r\n");
        if ($line === '') continue;
        if (!str_contains($line, "\t")) {
            /* ⚠️ THE FAILURE MODE THAT ACTUALLY HAPPENS. A key whose English is
               an empty string looks like it needs nothing after the tab, so the
               tab gets dropped - reported, never guessed at. */
            $problems[] = "line $n has no tab: " . substr($line, 0, 60);
            continue;
        }
        [$k, $v] = explode("\t", $line, 2);
        $k = trim($k);
        if ($k === '') { $problems[] = "line $n has an empty key"; continue; }
        if (isset($out[$k])) $problems[] = "line $n duplicates key $k";
        $out[$k] = i18nTsvUnescape($v);
    }
    return $out;
}

/**
 * Check translated rows against their English source - THE LOAD-BEARING PART of the
 * translation pipeline (scripts/i18n_verify_chunk.php explains each rule). Pure: no files,
 * so the System -> Translations upload (GH #329) and the CLI share this one copy.
 *
 * @param array<string,string> $en  English key => value, in English order
 * @param array<string,string> $tr  translated key => value
 * @param string[] $errors  problems found before (malformed lines), carried into the result
 * @return array{ok:bool,errors:string[],warnings:string[],checked:int}
 */
function i18nVerifyRows(array $en, array $tr, array $errors = []): array
{
    $warnings = [];

    // 1. key set
    $missing = array_keys(array_diff_key($en, $tr));
    $extra   = array_keys(array_diff_key($tr, $en));
    if ($missing) $errors[] = count($missing) . ' key(s) not translated: ' . implode(', ', array_slice($missing, 0, 6));
    if ($extra)   $errors[] = count($extra) . ' key(s) invented: ' . implode(', ', array_slice($extra, 0, 6));

    // 2. key order (only meaningful when the sets match)
    if (!$missing && !$extra && array_keys($en) !== array_keys($tr)) {
        $errors[] = 'keys are in a different order than English';
    }

    $identical = 0; $checked = 0;
    foreach ($en as $k => $enV) {
        if (!isset($tr[$k])) continue;
        $trV = $tr[$k];
        $checked++;

        // 3. placeholders
        $ep = i18nPlaceholders($enV); $tp = i18nPlaceholders($trV);
        $ec = $ep['curly']; $tc = $tp['curly'];
        sort($ec); sort($tc);
        if ($ec !== $tc) {
            $errors[] = "$k: placeholders differ — English has [" . implode(' ', $ep['curly'])
                      . '] translation has [' . implode(' ', $tp['curly']) . ']';
        }
        if ($ep['printf'] !== $tp['printf']) {
            $errors[] = "$k: printf tokens differ or are reordered — English [" . implode(' ', $ep['printf'])
                      . '] translation [' . implode(' ', $tp['printf']) . '] (they substitute by POSITION)';
        }

        // 4. HTML — the multiset and the nesting, NOT the linear order
        $em = i18nHtmlMultiset($enV); $tm = i18nHtmlMultiset($trV);
        if ($em !== $tm) {
            $fmt = function (array $c) {
                $p = []; foreach ($c as $n => $x) $p[] = "$n x$x";
                return $p ? implode(', ', $p) : 'none';
            };
            $errors[] = "$k: HTML tags lost or gained — English has [" . $fmt($em) . '] translation has [' . $fmt($tm) . ']';
        } elseif (i18nHtmlBalanced($enV) && !i18nHtmlBalanced($trV)) {
            /* Only when the English IS balanced. `yyyy/mm/dd/<random>.bin` in
               files.settings.storage_root_desc is not HTML at all, but it reads
               as an unclosed <random> tag - in the English and in every faithful
               translation alike. Flagging that sent a translator off to invent
               ‹random› to get past the gate (2026-10-18, de). The multiset check
               above still demands the translation carry the same <random>. */
            $errors[] = "$k: HTML is not balanced — a tag is left open or closed out of order";
        } elseif (i18nHtmlTags($enV) !== i18nHtmlTags($trV)) {
            /* Same tags, same counts, balanced, different sequence. Legitimate
               in a subject-object-verb language; noted so it stays visible. */
            $warnings[] = "$k: HTML tags reordered (same tags, still balanced) — normal for SOV word order";
        }

        // 4b. A PUNCTUATION ENTITY THE TRANSLATION INVENTED.
        //
        // Narrow on purpose, and the narrowness is the whole design. See the
        // header: comparing entities generally was measured across 39 French
        // chunks and produced 34 false positives and zero findings, because
        // `&rsquo;`, `&ldquo;`, `&laquo;` and `&amp;` all differ legitimately —
        // a language rephrases away a possessive, or uses its own quotation
        // marks, or writes "and" as a word.
        //
        // The opposite case is real, and cost 23 defects in one Malayalam run:
        // English writes a literal `—`, the translation writes `&mdash;`. That
        // string is not always rendered as HTML, so it shows on screen as the
        // text "&mdash;".
        //
        // 🔑 Two restrictions make it precise enough to keep:
        //
        //   DIRECTION — only an entity the translation has and English does
        //               NOT. Dropping one is a punctuation choice and none of
        //               this script's business.
        //   SET       — only these four. Each stands for a character anyone can
        //               type directly, so there is never a reason to introduce
        //               the entity form. Quote and ampersand entities are
        //               deliberately absent: those are the false positives.
        //
        // Add to the set only with the same evidence: check a real multi-locale
        // run and confirm the entity is never legitimately introduced.
        static $INVENTABLE = ['&mdash;', '&ndash;', '&hellip;', '&times;'];
        $invented = [];
        foreach ($INVENTABLE as $ent) {
            if (substr_count($trV, $ent) > 0 && substr_count($enV, $ent) === 0) $invented[] = $ent;
        }
        if ($invented) {
            $errors[] = "$k: the translation introduces " . implode(', ', $invented)
                      . ' where English uses the character itself — write the character,'
                      . ' or it renders as literal text wherever the string is escaped';
        }

        // 5. newlines
        $en_nl = substr_count($enV, "\n"); $tr_nl = substr_count($trV, "\n");
        if ($en_nl !== $tr_nl) $errors[] = "$k: $en_nl line break(s) in English, $tr_nl in the translation";

        // 6. empty
        /* ⚠️ Guarded on English being non-empty. A blank column header is
           legitimately blank in every language, and flagging those was a false
           positive that cost real time the first time round. */
        if (trim($enV) !== '' && trim($trV) === '') $errors[] = "$k: English is not empty but the translation is";

        if ($enV === $trV && trim($enV) !== '') $identical++;
    }

    // 7. identical — a signal, never a failure
    if ($checked > 0) {
        $pct = round($identical / $checked * 100);
        if ($pct > 25) {
            $warnings[] = "$pct% of values came back byte-identical to English ($identical of $checked) — read a sample before merging";
        }
    }

    return ['ok' => !$errors, 'errors' => $errors, 'warnings' => $warnings, 'checked' => $checked];
}
