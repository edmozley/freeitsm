<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. Touches no database. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Global Search keywords: in:, after:, before:, company: - typed anywhere in
 * the box, pulled out before the words go to the full-text parser.
 *
 *   php tests/global-search-keywords.php
 */
require_once __DIR__ . '/../includes/search/keywords.php';

$pass = 0; $fail = 0;
function check(string $label, $got, $want): void {
    global $pass, $fail;
    if ($got === $want) { $pass++; echo "  ok   $label\n"; return; }
    $fail++;
    echo "  FAIL $label\n         got:  " . var_export($got, true) . "\n         want: " . var_export($want, true) . "\n";
}
$k = fn(string $q) => searchExtractKeywords($q);

$r = $k('invoice');
check('plain words pass through', [$r['text'], $r['groups'], $r['after'], $r['before'], $r['company'], $r['notices']],
      ['invoice', [], null, null, null, []]);

$r = $k('in:tasks in:Changes invoice');
check('in: repeats, lower-cased, in order', $r['groups'], ['tasks', 'changes']);
check('...and leaves the words', $r['text'], 'invoice');
check('in: dedupes', $k('in:tasks IN:TASKS x')['groups'], ['tasks']);

$r = $k('company:"Acme Ltd" -draft "credit note"');
check('company:"Two Words"', $r['company'], 'Acme Ltd');
check('...exclusions and phrases untouched', $r['text'], '-draft "credit note"');
check('company:OneWord', $k('x company:Acme')['company'], 'Acme');

$r = $k('after:2026-01-01 before:2026-03-31 invoice');
check('after: and before:', [$r['after'], $r['before'], $r['text']], ['2026-01-01', '2026-03-31', 'invoice']);
check('the last after: wins', $k('after:2026-01-01 after:2026-02-01 x')['after'], '2026-02-01');

$r = $k('after:2026-02-30 x');
check('an impossible date is ignored', $r['after'], null);
check('...with a notice', $r['notices'], ['bad_date:after:2026-02-30']);
check('a malformed date too', $k('before:yesterday x')['notices'], ['bad_date:before:yesterday']);

$r = $k('in:widgets foo');
check('unknown module ignored', $r['groups'], []);
check('...with a notice', $r['notices'], ['unknown_module:widgets']);

$r = $k('"in:tasks" foo');
check('a keyword inside quotes is text', [$r['groups'], $r['text']], [[], '"in:tasks" foo']);

$r = $k('in:tasks after:2026-01-01');
check('keywords only leave no text', $r['text'], '');

check('a bare keyword with no value is dropped', $k('in: invoice')['text'], 'invoice');
check('keywords are case-insensitive', $k('AFTER:2026-01-05 x')['after'], '2026-01-05');
check('every group is known', $k('in:tickets in:tasks in:changes in:problems in:contracts in:projects in:knowledge in:documents x')['groups'],
      ['tickets', 'tasks', 'changes', 'problems', 'contracts', 'projects', 'knowledge', 'documents']);
check('a word that merely contains a colon stays text', $k('ratio 3:1 error')['text'], 'ratio 3:1 error');

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
