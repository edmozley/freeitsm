<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * The web chat widget's formatting (GH #605), in a real browser.
 *
 *   FREEITSM_TEST_URL=http://localhost/<a test install> php tests/webchat-formatting.php
 *
 * Writes a one-off page into the install, which fetches api/webchat/widget.js and runs the
 * widget's OWN formatting functions (cut out between their section markers) against the
 * issue's example and hostile input: HTML in an answer, javascript: links, quotes breaking
 * out of a link, bare addresses with a full stop after them, arithmetic stars, nested and
 * numbered lists, and a person's reply (links only). Loads it in headless Chrome with
 * --dump-dom, reads the results and deletes the page. No database.
 */
chdir(__DIR__ . '/..');
$pass = 0; $fail = 0;
$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if (!$base) { echo "(skipped: set FREEITSM_TEST_URL)\n"; exit(0); }
$chrome = null;
foreach (['C:\Program Files\Google\Chrome\Application\chrome.exe', 'C:\Program Files (x86)\Google\Chrome\Application\chrome.exe'] as $c) if (is_file($c)) { $chrome = $c; break; }
if ($chrome === null) { echo "(skipped: Chrome not found)\n"; exit(0); }

$script = <<<'JS'
// Scratch test for GH #605 (prtest only, deleted after): runs the widget's own formatting
// functions, cut from widget.js between its two section markers, against hostile input.
(async function () {
    const src = await (await fetch('api/webchat/widget.js?' + Date.now())).text();
    const a = src.indexOf('    /** Escapes text for safe use inside HTML. */');
    const b = src.indexOf('    // ---- shadow-DOM shell + styles');
    const fns = new Function(src.slice(a, b) + '; return { esc: esc, markdownHtml: markdownHtml, plainWithLinks: plainWithLinks };')();
    const res = [];
    const ok = (name, cond, detail) => res.push((cond ? 'PASS ' : 'FAIL ') + name + (cond ? '' : '  <- ' + detail));
    const md = fns.markdownHtml, pl = fns.plainWithLinks;

    const shot = "* **Step 1: Log off from Citrix Workspace**\n        + Right-click the Citrix Workspace icon on the Windows taskbar\n        + Select Connection Center\n* **Step 2: Sign out of the Citrix Portal**\n        + Open the Citrix website portal\n        + Click Sign Out";
    let h = md(shot);
    const d = document.createElement('div'); d.innerHTML = h;
    ok('the issue example: one outer list of 2, each with a nested list', d.querySelectorAll(':scope > ul > li').length === 2 && d.querySelectorAll('ul ul').length === 2, h);
    ok('...bold step titles, no raw ** or + left', d.querySelectorAll('strong').length === 2 && !d.textContent.includes('**') && !/(^|\n)\s*\+ /.test(d.textContent), h);
    ok('...nested items are list items', d.querySelectorAll('ul ul li').length === 4, h);

    h = md('<img src=x onerror="alert(1)"> and <scr' + 'ipt>alert(2)</scr' + 'ipt>');
    d.innerHTML = h;
    ok('HTML in an answer is shown as text, never run', !d.querySelector('img, script') && d.textContent.includes('<img'), h);
    h = md('[click me](javascript:alert(1))');
    d.innerHTML = h;
    ok('a javascript: link is not made a link', !d.querySelector('a'), h);
    h = md('[docs](https://example.com/a?b=1&c=2)');
    d.innerHTML = h;
    const a1 = d.querySelector('a');
    ok('a Markdown link: http(s), new tab, noopener', a1 && a1.getAttribute('href') === 'https://example.com/a?b=1&c=2' && a1.target === '_blank' && /noopener/.test(a1.rel) && a1.textContent === 'docs', h);
    h = md('See https://example.com/help. Then (https://x.example/y) too.');
    d.innerHTML = h;
    const links = [...d.querySelectorAll('a')].map(x => x.getAttribute('href'));
    ok('bare addresses become links, without the full stop or bracket after them', links.join(' ') === 'https://example.com/help https://x.example/y', links.join(' ') + ' | ' + h);
    h = md('[x" onmouseover="alert(1)](https://e.example/")');
    d.innerHTML = h;
    ok('quotes cannot break out of a link', ![...d.querySelectorAll('*')].some(e => e.hasAttribute('onmouseover')), h);
    h = md('**bold**, *italic*, _also_ and `a < b`');
    d.innerHTML = h;
    ok('bold, italic and code', d.querySelector('strong') && d.querySelectorAll('em').length === 2 && d.querySelector('code').textContent === 'a < b', h);
    h = md('## Before you start\n1. Save your work\n2. Close Outlook\n\nThen restart.');
    d.innerHTML = h;
    ok('a heading, a numbered list, then a paragraph', d.querySelector('.mh').textContent === 'Before you start' && d.querySelectorAll('ol > li').length === 2 && d.querySelector('ol + p').textContent === 'Then restart.', h);
    h = md('2 * 3 = 6 and 4 * 5 = 20');
    d.innerHTML = h;
    ok('arithmetic stars are not italics', !d.querySelector('em') && d.textContent === '2 * 3 = 6 and 4 * 5 = 20', h);
    h = md('- a\n\n- b');
    d.innerHTML = h;
    ok('a blank line between items keeps one list', d.querySelectorAll('ul').length === 1 && d.querySelectorAll('li').length === 2, h);
    h = pl('Hi **there** - see https://example.com/x\nThanks <b>!</b>');
    d.innerHTML = h;
    ok('a person\'s reply: link made, nothing else formatted, HTML shown as text', d.querySelector('a') && !d.querySelector('strong, b') && d.textContent.includes('**there**') && d.textContent.includes('<b>'), h);
    // GH #605: a picture reference becomes a slot (the widget then fetches the picture);
    // anything else in that shape is left alone, and a person's reply never gets one.
    h = md('See:\n![Router lights](picture:12)\n![x](https://evil.example/x.png)');
    d.innerHTML = h;
    const slot = d.querySelector('.pic');
    ok('an AI picture reference becomes a picture slot - and an outside image does not', slot && slot.getAttribute('data-pic') === '12' && slot.getAttribute('data-alt') === 'Router lights'
        && d.querySelectorAll('.pic').length === 1 && !d.querySelector('img'), h);
    h = pl('![Router lights](picture:12)');
    d.innerHTML = h;
    ok('a person\'s reply never gets a picture slot', !d.querySelector('.pic') && d.textContent === '![Router lights](picture:12)', h);
    document.getElementById('out').textContent = res.join('\n');
})().catch(e => { document.getElementById('out').textContent = 'ERROR ' + e.message; });
JS;
$page = 'zzwcfmt_' . bin2hex(random_bytes(3)) . '.html';
$tmp = sys_get_temp_dir() . '/zzwcfmt_' . bin2hex(random_bytes(3));
@mkdir($tmp);
file_put_contents($page, "<!DOCTYPE html><html><head><meta charset=\"utf-8\"></head><body><pre id=\"out\">running</pre><script>\n$script\n</script></body></html>");
try {
    $cmd = '"' . $chrome . '" --headless --disable-gpu --no-sandbox --no-first-run --user-data-dir="' . $tmp . '/profile" --dump-dom --virtual-time-budget=8000 "' . $base . '/' . $page . '" 2>&1';
    $dom = (string)shell_exec($cmd);
} finally {
    @unlink($page);
    @exec('rmdir /s /q "' . str_replace('/', '\\', $tmp) . '" 2>nul');
}
$out = preg_match('#<pre id="out">(.*?)</pre>#s', $dom, $m) ? html_entity_decode($m[1], ENT_QUOTES, 'UTF-8') : '';
if ($out === '' || $out === 'running') { echo "  [FAIL] the page did not run  <- " . substr(strip_tags($dom), 0, 200) . "\n"; exit(1); }
foreach (explode("\n", trim($out)) as $line) {
    if (strpos($line, 'PASS ') === 0) { $pass++; echo '  [PASS] ' . substr($line, 5) . "\n"; }
    else { $fail++; echo '  [FAIL] ' . preg_replace('/^FAIL /', '', $line) . "\n"; }
}
echo "\n$pass passed, $fail failed\n";
exit($fail || $pass === 0 ? 1 : 0);