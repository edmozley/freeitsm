<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * The shared HTML cleaner (assets/js/safe-html.js, safeHtmlFragment()) in a REAL browser:
 * markup that changes meaning between the cleaner's parse and the page's (a mutation -
 * <noscript> is read one way with scripting off and another with it on) must not run script
 * once the cleaned result is put into the live page. This is how an outsider's email ran
 * script in an analyst's session (GHSA-q84q; also reported by KVC).
 *
 * Each payload is cleaned, the result is inserted into the page as the ticket view does, and
 * the test waits for any handler to fire. Ordinary email formatting must come through.
 * The control: the same test against the cleaner before the fix fires the noscript payload.
 * TRAP: a mutation hidden in an ATTRIBUTE no longer fires in current Chrome, which now escapes
 *   < and > in attribute values when it re-serialises - so a test with only that shape passes
 *   against the OLD cleaner too and proves nothing. Comments are not escaped: that shape is
 *   the one that still fires, and is the case that must stay. And INSIDE an element, as in
 *   any real email body: a <noscript> at the very start of a document is moved into <head>
 *   by the parser and never reaches the page, so a bare payload proves nothing either.
 *
 *   php tests/safe-html-mutation-browser.php [cleaner.js]   (needs Chrome, Chromium or Edge; CHROME_BIN to choose)
 */
require __DIR__ . '/support/ticket-workspace-browser.php';

// argv[1]: another copy of the cleaner to test instead - how the control is run (the version before the fix).
$cleaner = file_get_contents($argv[1] ?? (__DIR__ . '/../assets/js/safe-html.js'));
$payloads = [
    'noscript + comment (the reported one)' => '<div><noscript><!--</noscript><img src=x onerror=window.__fired.push(11)>--></noscript></div>',
    'noscript + comment, in a paragraph'    => '<p>Hello</p><p><noscript><!--</noscript><img src=x onerror=window.__fired.push(12)>--></noscript></p>',
    'noscript + attribute (older browsers)' => '<noscript><p title="</noscript><img src=x onerror=window.__fired.push(1)>"></noscript>',
    'noscript, style inside'               => '<noscript><style></noscript><img src=x onerror=window.__fired.push(2)></style></noscript>',
    'a comment that ends inside a value'   => '<!--<img title="--><img src=x onerror=window.__fired.push(3)>">',
    'svg style'                            => '<svg><style><img src=x onerror=window.__fired.push(4)></style></svg>',
    'math namespace confusion'             => '<math><mtext><table><mglyph><style><img src=x onerror=window.__fired.push(5)></style></mglyph></table></mtext></math>',
    'template content'                     => '<template><img src=x onerror=window.__fired.push(6)></template>',
    'noembed'                              => '<noembed><p title="</noembed><img src=x onerror=window.__fired.push(7)>"></noembed>',
    'xmp'                                  => '<xmp><p title="</xmp><img src=x onerror=window.__fired.push(8)>"></xmp>',
    'plain handler (baseline)'             => '<img src=x onerror=window.__fired.push(9)><a href="javascript:window.__fired.push(10)">x</a>',
];
$good = '<p>Hello,</p><p>The <strong>printer</strong> on <em>floor 2</em> is broken.</p><ul><li>Model HP 400</li></ul>'
      . '<table><tbody><tr><td>Asset</td><td>PR-0042</td></tr></tbody></table><p><a href="https://example.com/manual">manual</a></p><blockquote>quoted</blockquote>';

$html = '<!doctype html><html><head><meta charset="utf-8"></head><body><div id="out"></div><pre id="result"></pre>'
      . '<script>window.__fired = [];</script><script>' . $cleaner . '</script><script>'
      . 'const P = ' . json_encode($payloads, JSON_HEX_TAG | JSON_HEX_AMP) . '; const GOOD = ' . json_encode($good, JSON_HEX_TAG | JSON_HEX_AMP) . ';'
      . <<<'JS'
(async () => {
  const out = document.getElementById('out'), checks = [];
  for (const [label, p] of Object.entries(P)) {
    const before = window.__fired.length;
    const box = document.createElement('div');
    box.innerHTML = safeHtmlFragment(p);          // as the ticket view puts a message on the page
    out.appendChild(box);
    await new Promise(r => setTimeout(r, 400));   // an onerror fires once the broken image fails
    checks.push({ label: 'does not run: ' + label, pass: window.__fired.length === before, detail: box.innerHTML.slice(0, 160) });
  }
  const g = document.createElement('div'); g.innerHTML = safeHtmlFragment(GOOD);
  const kept = ['strong', 'em', 'ul', 'li', 'table', 'td', 'blockquote'].every(t => g.querySelector(t)) && g.querySelector('a[href="https://example.com/manual"]');
  checks.push({ label: 'ordinary email formatting comes through (positive control)', pass: !!kept, detail: g.innerHTML.slice(0, 200) });
  document.getElementById('result').textContent = JSON.stringify(checks);
})();
JS
      . '</script></body></html>';

exit(ticketWorkspaceBrowser(['index.html' => $html]));
