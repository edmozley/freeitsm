/**
 * Access -> Leavers (Access-Module-Design, stage 3).
 *
 * People whose account is no longer active but who still have access, each with the
 * services they hold; Remove takes all of it away, every one through its service's normal
 * removal. Reads api/forms/access_services.php?action=leavers; posts action=remove_all.
 */
const AccessLeavers = (function () {
    const ROOT = window.ACCESS_ROOT || '../';
    const API = ROOT + 'api/forms/access_services.php';
    const T = (k, p) => window.t('access.leavers.' + k, p);
    const $ = id => document.getElementById(id);
    const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const day = v => v ? (window.fmtDate ? window.fmtDate(v) : String(v).slice(0, 10)) : '';
    let leavers = [];

    async function load() {
        let d;
        try { d = await (await fetch(API + '?action=leavers', { credentials: 'same-origin' })).json(); } catch (e) { d = { success: false }; }
        if (!d.success) { showToast(d.error || T('load_failed'), 'error'); return; }
        leavers = d.leavers || [];
        $('alvTable').hidden = !leavers.length;
        $('alvEmpty').hidden = !!leavers.length;
        $('alvRows').innerHTML = leavers.map(p => '<tr><td><strong>' + esc(p.name) + '</strong><span class="asv-small">' + esc(p.email || '') + '</span></td><td>'
            + p.services.map(s => '<div><a href="' + ROOT + 'access/service.php?id=' + Number(s.service_id) + '">' + esc(s.name) + '</a>'
                + (s.sensitivity === 'high' ? ' <span class="asv-pill bad">' + esc(window.t('access.service.privileged')) + '</span>' : '')
                + ' <span class="acc-muted">' + esc(T('since', { date: day(s.since) })) + '</span></div>').join('')
            + '</td><td class="acc-actions-cell"><button type="button" class="btn btn-secondary" data-user="' + Number(p.user_id) + '">' + esc(T('remove')) + '</button></td></tr>').join('');
        $('alvRows').querySelectorAll('[data-user]').forEach(b => b.addEventListener('click', () => removeAll(+b.dataset.user, b)));
    }

    async function removeAll(userId, btn) {
        const p = leavers.find(x => x.user_id === userId);
        if (!p || !confirm(T('confirm', { n: p.services.length, name: p.name }))) return;
        btn.disabled = true;
        let d;
        try {
            d = await (await fetch(API, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'remove_all', user_id: userId, reason: T('reason') }) })).json();
        } catch (e) { d = { success: false }; }
        if (!d.success) { btn.disabled = false; showToast(d.error || T('failed'), 'error'); return; }
        showToast(d.failed ? T('done_some_failed', { n: d.started, failed: d.failed }) : T('done', { n: d.started }), d.failed ? 'error' : 'success');
        load();
    }

    function init() {
        if ($('alvRows')) load();
    }
    return { init, load };
})();
document.addEventListener('DOMContentLoaded', AccessLeavers.init);
