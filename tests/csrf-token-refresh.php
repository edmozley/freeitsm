<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * GH #507: a page whose CSRF token went out of date - the session behind it changed while
 * it stayed open ("Keep me signed in" after a browser restored its tabs) - had every save,
 * Check mail and Assign refused with "Your page is out of date" until somebody reloaded.
 *
 * Runs the shipped assets/js/csrf.js in Chrome against a stand-in server that keeps its own
 * token and refuses any other with 403 + X-CSRF-Refused: token, as includes/csrf.php does:
 *   - a refused request fetches the session's current token and is sent again ONCE, with
 *     the same body, and succeeds;
 *   - two requests refused together share one token request;
 *   - later requests use the new token straight away;
 *   - never retried: a refusal because the request came from another site, a signed-out
 *     session, a token header the caller set itself, or a safe GET.
 * The XMLHttpRequest path (fetch the new token, do not resend) is checked against a real
 * install in the #507 write-up. No database or real data.
 *
 * Control: with csrf.js from before the fix, the "sent again" checks fail.
 *   FREEITSM_CSRF_JS=<path to an older csrf.js> php tests/csrf-token-refresh.php
 */
require __DIR__ . '/support/ticket-workspace-browser.php';

$csrfJs = file_get_contents(getenv('FREEITSM_CSRF_JS') ?: dirname(__DIR__) . '/assets/js/csrf.js');
if ($csrfJs === false) throw new RuntimeException('Cannot read csrf.js.');

$html = '<!doctype html><html><head><meta name="csrf-token" content="old-token">'
      . '<meta name="csrf-refresh" content="/zzapp/api/system/csrf_token.php"><script>' . <<<'JS'
// The stand-in server, installed BEFORE csrf.js wraps fetch - as the browser's own fetch is.
let serverToken = 'old-token', signedIn = true, refreshCalls = 0, refuseOrigin = false;
const log = [];
window.fetch = async (input, init) => {
    const url = String(input), method = String((init && init.method) || 'GET').toUpperCase();
    const sent = init && init.headers ? new Headers(init.headers).get('X-CSRF-Token') : null;
    log.push({ url, method, token: sent, body: init && init.body });
    if (url.endsWith('csrf_token.php')) {
        refreshCalls++;
        await new Promise(r => setTimeout(r, 30));
        return signedIn
            ? new Response(JSON.stringify({ success: true, token: serverToken }), { status: 200 })
            : new Response(JSON.stringify({ success: false }), { status: 401 });
    }
    if (method === 'GET') return new Response('{"success":true}', { status: 200 });
    if (refuseOrigin) return new Response('{"success":false}', { status: 403, headers: { 'X-CSRF-Refused': 'origin' } });
    if (sent !== serverToken) return new Response('{"success":false,"code":"csrf_token"}', { status: 403, headers: { 'X-CSRF-Refused': 'token' } });
    return new Response('{"success":true}', { status: 200 });
};
JS
    . "\n" . $csrfJs . "\n</script></head><body><pre id=\"result\">RUNNING</pre><script>" . <<<'JS'
const checks = [], check = (label, pass, detail) => checks.push({label, pass: !!pass, detail});
const post = (body, headers) => fetch('/zzapp/api/tickets/check_mailbox_email.php',
    { method: 'POST', headers: Object.assign({ 'Content-Type': 'application/json' }, headers || {}), body });
(async () => {
    try {
        let r = await post('{"mailbox_id":1}');
        check('a request with the page\'s token goes through', r.status === 200, r.status);

        // The session changed behind the page: the server now wants another token.
        serverToken = 'new-token'; log.length = 0;
        r = await post('{"mailbox_id":2}');
        check('refused for an out-of-date token, it is sent again and succeeds', r.status === 200, r.status);
        const posts = log.filter(l => l.method === 'POST');
        check('...once, after one token request', posts.length === 2 && refreshCalls === 1, JSON.stringify({ posts: posts.length, refreshCalls }));
        check('...the second time with the new token and the same body',
            posts[1] && posts[1].token === 'new-token' && posts[1].body === '{"mailbox_id":2}', JSON.stringify(posts[1]));
        check('the page\'s token is the new one', window.__freeitsmCsrf.token === 'new-token'
            && document.querySelector('meta[name="csrf-token"]').content === 'new-token');

        log.length = 0;
        r = await post('{"mailbox_id":3}');
        check('the next request uses the new token straight away', r.status === 200 && log.length === 1 && log[0].token === 'new-token', JSON.stringify(log));

        serverToken = 'newer-token'; refreshCalls = 0;
        const both = await Promise.all([post('{"a":1}'), post('{"b":2}')]);
        check('two requests refused together: both succeed, with ONE token request',
            both.every(x => x.status === 200) && refreshCalls === 1, JSON.stringify({ s: both.map(x => x.status), refreshCalls }));

        refuseOrigin = true; log.length = 0; refreshCalls = 0;
        r = await post('{"c":3}');
        check('refused because it came from another site: not retried, no token request',
            r.status === 403 && log.length === 1 && refreshCalls === 0, JSON.stringify(log));
        refuseOrigin = false;

        serverToken = 'after-signout'; signedIn = false; log.length = 0; refreshCalls = 0;
        r = await post('{"d":4}');
        check('signed out: the refusal comes back as it was, sent once', r.status === 403
            && log.filter(l => l.method === 'POST').length === 1, JSON.stringify(log));
        signedIn = true;

        log.length = 0; refreshCalls = 0;
        r = await post('{"e":5}', { 'X-CSRF-Token': 'callers-own' });
        check('a token header the caller set itself is left alone', r.status === 403 && refreshCalls === 0
            && log.length === 1 && log[0].token === 'callers-own', JSON.stringify(log));

        log.length = 0;
        r = await fetch('/zzapp/api/tickets/get_mailboxes.php');
        check('a GET gets no token and no retry', r.status === 200 && log.length === 1 && !log[0].token, JSON.stringify(log));
    } catch (error) {
        check('csrf.js executes: ' + error.message, false);
    }
    document.getElementById('result').textContent = JSON.stringify(checks);
})();
</script></body></html>
JS;

exit(ticketWorkspaceBrowser(['index.html' => $html]));
