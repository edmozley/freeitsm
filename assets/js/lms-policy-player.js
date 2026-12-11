/**
 * The player for a POLICY (Policies-Design, stage 1): the Knowledge article, its version, and the
 * Accept step. Shared by the analyst app (lms/policy-player.php, included by lms/player.php) and
 * the portal (self-service/course.php) - both give it a #policyStage and set window.API_BASE and
 * window.COURSE_ID; the portal also sets window.LMS_AS = 'portal'.
 *
 * TRAP: every call carries ?as= from window.LMS_AS. The analyst app and the portal share one PHP
 * session, so an administrator signed into both is two people; without it their portal
 * acceptance would be written onto their analyst record (see self-service/course.php).
 *
 * The article's body is analyst-written HTML going into another person's page, so it is shown
 * through safeHtmlFragment() (assets/js/safe-html.js), as the portal's Help Centre shows
 * articles - and as plain text if that file did not load (fails closed).
 *
 * What the person accepts is the VERSION ON THEIR SCREEN: it is sent with Accept, and the server
 * refuses if the article has changed since it was loaded (api/lms/policy.php).
 *
 * Work starts on DOMContentLoaded, never at parse time: on the portal this file loads before
 * window.translations, so window.t() does not exist yet while it is being read.
 *
 * @wiki Policies-Developer-Guide
 */
(function () {
    'use strict';

    const AS = window.LMS_AS ? '&as=' + encodeURIComponent(window.LMS_AS) : '';
    const AS_FIRST = window.LMS_AS ? '?as=' + encodeURIComponent(window.LMS_AS) : '';
    let data = null;

    /** HTML-escapes text, quotes included. */
    const esc = (s) => { const d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;'); };
    const T = (k, p) => window.t('lms.policy.' + k, p);

    /** A UTC 'YYYY-MM-DD HH:MM:SS' as the reader's local date and time. */
    function when(utc) {
        if (!utc) return '';
        const d = new Date(String(utc).replace(' ', 'T') + 'Z');
        return isNaN(d) ? String(utc) : d.toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });
    }

    /** The article body, cleaned - or as plain text when the cleaner is missing. */
    function bodyHtml(html) {
        if (typeof window.safeHtmlFragment === 'function') return window.safeHtmlFragment(html || '', { allowEmbeds: true });
        console.error('FreeITSM: assets/js/safe-html.js did not load - the policy is shown as plain text.');
        return esc(new DOMParser().parseFromString(html || '', 'text/html').body.textContent || '');
    }

    /** Draws the policy: where the person stands, the article, and the Accept box when needed. */
    function render() {
        const stage = document.getElementById('policyStage');
        if (!data.article) {
            stage.innerHTML = `<p class="lms-empty">${esc(T('unavailable'))}</p>`;
            return;
        }
        const a = data.article, mine = data.mine;
        let notice = '';
        if (mine && mine.counts) {
            notice = `<div class="policy-notice is-done" role="status">${esc(T('accepted_on', { version: mine.article_version, when: when(mine.accepted_datetime) }))}</div>`;
        } else if (mine) {
            // "What changed?" (stage 2): the difference worked out on the server, put into words
            // by LMS AI - offered only when it is set up.
            notice = `<div class="policy-notice is-again" role="status">${esc(T('changed_since', { old: mine.article_version, version: a.version }))}`
                + (data.ai_ready ? ` <button class="btn btn-secondary policy-what-btn" id="policyWhatBtn">${esc(T('what_changed'))}</button>` : '')
                + `<div class="policy-what" id="policyWhat" hidden></div></div>`;
        }
        const accept = mine && mine.counts ? '' : `
            <div class="policy-accept">
                <label class="policy-accept-tick">
                    <input type="checkbox" id="policyTick">
                    <span>${esc(T('accept_label', { title: a.title, version: a.version }))}</span>
                </label>
                <button class="btn btn-primary" id="policyAcceptBtn" disabled>${esc(T('accept'))}</button>
                <div class="policy-accept-error" id="policyError" role="alert" hidden></div>
            </div>`;
        stage.innerHTML = `
            <article class="policy-doc">
                <header class="policy-head">
                    <h1>${esc(a.title)}</h1>
                    <div class="policy-version">${esc(T('version', { version: a.version }))}</div>
                </header>
                ${notice}
                <div class="policy-body article-content-body">${bodyHtml(a.body)}</div>
                ${accept}
            </article>`;
        const what = document.getElementById('policyWhatBtn');
        if (what) what.addEventListener('click', whatChanged);
        const tick = document.getElementById('policyTick');
        if (tick) {
            const btn = document.getElementById('policyAcceptBtn');
            tick.addEventListener('change', () => { btn.disabled = !tick.checked; });
            btn.addEventListener('click', accept_);
        }
    }

    /** Accepts the version on screen, then draws the policy again with the record. */
    async function accept_() {
        const btn = document.getElementById('policyAcceptBtn');
        const err = document.getElementById('policyError');
        btn.disabled = true;
        err.hidden = true;
        try {
            const r = await fetch(window.API_BASE + 'policy.php' + AS_FIRST, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'accept', course_id: window.COURSE_ID, version: data.article.version }),
            });
            const d = await r.json();
            if (!d.success) throw new Error(d.error || T('failed'));
            data.mine = d.acceptance;
            render();
            window.scrollTo({ top: 0, behavior: 'smooth' });
        } catch (e) {
            err.textContent = e.message;
            err.hidden = false;
            btn.disabled = false;
        }
    }

    /** Asks the server what changed since the version this person accepted; shows it as plain lines. */
    async function whatChanged() {
        const btn = document.getElementById('policyWhatBtn'), box = document.getElementById('policyWhat');
        btn.disabled = true;
        box.hidden = false;
        box.textContent = T('what_working');
        try {
            const r = await fetch(window.API_BASE + 'policy.php' + AS_FIRST, {
                method: 'POST', headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'what_changed', course_id: window.COURSE_ID }),
            });
            const d = await r.json();
            if (!d.success) throw new Error(d.error || T('failed'));
            box.textContent = d.summary;   // text, never HTML - the line breaks are kept by CSS
            btn.hidden = true;
        } catch (e) {
            box.textContent = e.message;
            btn.disabled = false;
        }
    }

    /** Loads the policy. */
    async function load() {
        const stage = document.getElementById('policyStage');
        try {
            const r = await fetch(window.API_BASE + 'policy.php?course_id=' + encodeURIComponent(window.COURSE_ID) + AS);
            const d = await r.json();
            if (!d.success) { stage.innerHTML = `<p class="lms-empty">${esc(d.error || T('failed'))}</p>`; return; }
            data = d;
            render();
        } catch (e) {
            stage.innerHTML = `<p class="lms-empty">${esc(T('failed'))}</p>`;
        }
    }

    document.addEventListener('DOMContentLoaded', load);
    window.LMSPolicyPlayer = { load };
})();
