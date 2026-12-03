<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * GH #501: a tab left in the background kept its session only while it made requests, and
 * LivePulse made none while hidden - so the session was deleted after 24 minutes and every
 * update after that failed silently. Runs the shipped assets/js/live-pulse.js in Chrome with
 * a stand-in server, a clock the test moves and a tab the test hides:
 *   - hidden, it checks in once every 10 minutes, not every 15 seconds;
 *   - a 401 shows "signed out" with a Sign in link back to this page;
 *   - a later good answer (signed in from another tab) takes the notice away.
 * No database or real data.
 */
require __DIR__ . '/support/ticket-workspace-browser.php';

$pulse = file_get_contents(dirname(__DIR__) . '/assets/js/live-pulse.js');
if ($pulse === false) throw new RuntimeException('Cannot read live-pulse.js.');

$html = '<!doctype html><html><body><pre id="result">RUNNING</pre><script>' . <<<'JS'
window.FREEITSM_LIVE = { seconds: 15, url: '/zzapp/' };
window.t = k => null;   // the script's own English fallbacks
let hidden = false, now = 1e12, status = 200, calls = 0;
Object.defineProperty(document, 'hidden', { get: () => hidden });
Date.now = () => now;
window.fetch = async () => { calls++; return { status, ok: status === 200, json: async () => status === 200 ? { success: true, sig: { notifications: 'a' } } : { success: false } }; };
JS
    . $pulse . <<<'JS'
const checks = [], check = (label, pass, detail) => checks.push({label, pass: !!pass, detail});
const wait = ms => new Promise(r => setTimeout(r, ms));
const beat = async () => { LivePulse.now(); await wait(150); };
(async () => {
    try {
        LivePulse.watch('notifications', () => {});
        await wait(500);
        const first = calls;
        check('a visible tab checks straight away', first >= 1, first);

        hidden = true;
        now += 60 * 1000; await beat();
        check('hidden: no check a minute later', calls === first, calls);
        now += 8 * 60 * 1000; await beat();
        check('hidden: still none at nine minutes', calls === first, calls);
        now += 2 * 60 * 1000; await beat();
        check('hidden: one check once ten minutes have passed - the session is kept alive', calls === first + 1, calls);
        await beat();
        check('...and not another straight after', calls === first + 1, calls);

        hidden = false; status = 401;
        await beat();
        const bar = document.getElementById('livePulseSignedOut');
        check('a 401 shows the signed-out notice', bar && /signed out/i.test(bar.textContent), bar && bar.textContent);
        const link = bar && bar.querySelector('a');
        check('...with Sign in back to this very page', link && link.getAttribute('href') === '/zzapp/auth/login.php?return=' + encodeURIComponent(location.pathname + location.search + location.hash), link && link.getAttribute('href'));
        await beat();
        check('only one notice however many checks fail', document.querySelectorAll('#livePulseSignedOut').length === 1);

        status = 200;
        await beat();
        check('signed in again (another tab): the notice goes by itself', !document.getElementById('livePulseSignedOut'));
    } catch (error) {
        check('LivePulse executes: ' + error.message, false);
    }
    document.getElementById('result').textContent = JSON.stringify(checks);
})();
</script></body></html>
JS;

exit(ticketWorkspaceBrowser(['index.html' => $html]));
