<?php
/**
 * Global Search keywords: in:, after:, before:, company:.
 *
 * Gmail-style filters typed into the search box, anywhere among the words.
 * They are pulled out HERE, before the remaining text goes to
 * searchParseQuery(), so the full-text language (words, "phrases", -exclusions)
 * stays exactly what it was. Pure: no database, no session.
 *
 * A keyword inside a quoted phrase is text ("in:tasks" searches for those
 * words). A bad value is ignored with a notice, never an error - a typo in a
 * date should narrow nothing rather than fail the search.
 */

/** The results-page groups `in:` accepts, in display order. */
const SEARCH_KEYWORD_GROUPS = ['tickets', 'tasks', 'changes', 'problems', 'contracts', 'projects', 'knowledge', 'documents'];

/**
 * Split what was typed into keywords and the words left to search for.
 *
 * @param string $raw  the search box text - untrusted
 * @return array{text:string, groups:string[], after:?string, before:?string, company:?string, notices:string[]}
 *   notices: 'unknown_module:<value>', 'bad_date:<key>:<value>'
 */
function searchExtractKeywords(string $raw): array
{
    $out = ['text' => '', 'groups' => [], 'after' => null, 'before' => null, 'company' => null, 'notices' => []];
    $keep = [];

    // A keyword with a quoted value, then a quoted phrase, then any other token.
    preg_match_all('~(?:in|after|before|company):"[^"]*"|"[^"]*"|\S+~iu', $raw, $m);
    foreach ($m[0] as $tok) {
        if ($tok[0] === '"' || !preg_match('~^(in|after|before|company):(.*)$~isu', $tok, $kv)) {
            $keep[] = $tok;
            continue;
        }
        $key = strtolower($kv[1]);
        $val = trim($kv[2]);
        if (strlen($val) >= 2 && $val[0] === '"' && substr($val, -1) === '"') $val = trim(substr($val, 1, -1));
        if ($val === '') continue;   // "in:" on its own - half-typed, nothing to apply

        if ($key === 'in') {
            $g = mb_strtolower($val, 'UTF-8');
            if (!in_array($g, SEARCH_KEYWORD_GROUPS, true)) { $out['notices'][] = 'unknown_module:' . $val; continue; }
            if (!in_array($g, $out['groups'], true)) $out['groups'][] = $g;
        } elseif ($key === 'company') {
            $out['company'] = $val;
        } else {   // after / before
            if (preg_match('~^(\d{4})-(\d{2})-(\d{2})$~', $val, $d) && checkdate((int)$d[2], (int)$d[3], (int)$d[1])) {
                $out[$key] = $val;   // the last one wins
            } else {
                $out['notices'][] = 'bad_date:' . $key . ':' . $val;
            }
        }
    }

    $out['text'] = implode(' ', $keep);
    return $out;
}
