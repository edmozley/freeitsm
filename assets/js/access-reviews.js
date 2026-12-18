/**
 * Access -> Reviews (Access-Module-Design, stage 2) - three views from the address:
 *   (none)   every review with progress, and Start a review (due now / all / chosen services)
 *   ?id=N    one review: each service, its reviewer and progress; Reassign; the CSV
 *   ?item=N  one service's review, drawn by AccessReviewItem (shared with the portal)
 * Talks to api/access/reviews.php. Strings are window.t('access.reviews.*').
 */
const AccessReviews = (function () {
    const ROOT = window.ACCESS_ROOT || '../';
    const API = ROOT + 'api/access/reviews.php';
    const PEOPLE = ROOT + 'api/forms/access_services.php?action=people';
    const T = (k, p) => window.t('access.reviews.' + k, p);
    const $ = id => document.getElementById(id);
    const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const day = v => v ? (window.fmtDate ? window.fmtDate(v) : String(v).slice(0, 10)) : '';
    const qs = new URLSearchParams(location.search);
    const getJson = async url => (await fetch(url, { credentials: 'same-origin' })).json();
    const post = async body => (await fetch(API, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })).json();

    function statePill(state, overdue) {
        if (state === 'closed' || state === 'done') return '<span class="asv-pill ok">' + esc(T('state_done')) + '</span>';
        return overdue ? '<span class="asv-pill bad">' + esc(T('state_overdue')) + '</span>' : '<span class="asv-pill wait">' + esc(T('state_open')) + '</span>';
    }

    // ── Every review ──────────────────────────────────────────────────────
    let listData = null;
    async function showList() {
        let d;
        try { d = await getJson(API + '?action=list'); } catch (e) { d = { success: false }; }
        if (!d.success) { showToast(d.error || T('load_failed'), 'error'); return; }
        if (!d.ready) { $('arvUnavailable').hidden = false; return; }
        listData = d;
        $('arvList').hidden = false;
        $('arvRows').innerHTML = d.campaigns.map(c => '<tr><td><a href="reviews.php?id=' + c.id + '">' + esc(c.name) + '</a>'
            + '<span class="asv-small">' + esc(c.auto ? T('auto') : (c.started_by ? T('by', { name: c.started_by }) : '')) + '</span></td>'
            + '<td>' + esc(day(c.started)) + '</td><td>' + esc(day(c.due)) + '</td>'
            + '<td>' + esc(T('n_of_m', { done: c.items_done, total: c.items })) + '</td>'
            + '<td>' + c.removed + '</td><td>' + statePill(c.state, c.overdue) + '</td></tr>').join('');
        if (qs.get('start')) openStart(true);
        $('arvTable').hidden = !d.campaigns.length;
        $('arvEmpty').hidden = !!d.campaigns.length;
        $('arvDueLabel').textContent = T('which_due', { n: d.due.length });
        $('arvDays').value = d.days;
        $('arvServices').innerHTML = d.services.map(s => '<label class="acc-check"><input type="checkbox" value="' + s.id + '"> ' + esc(s.name)
            + (d.multi && s.company ? ' <span class="asv-small" style="display:inline">' + esc(s.company) + '</span>' : '') + '</label>').join('');
    }

    function openStart(open) {
        $('arvStart').hidden = !open;
        $('arvStartBtn').hidden = open;
    }

    async function startReview() {
        const which = (document.querySelector('input[name="arvWhich"]:checked') || {}).value;
        const body = { action: 'start', name: $('arvName').value.trim(), days: +$('arvDays').value };
        if (which === 'due') body.due = true;
        else if (which === 'all') body.all = true;
        else body.service_ids = [...document.querySelectorAll('#arvServices input:checked')].map(i => +i.value);
        if (which === 'due' && !listData.due.length) { showToast(T('none_due'), 'error'); return; }
        if (which === 'chosen' && !body.service_ids.length) { showToast(T('pick_services'), 'error'); return; }
        $('arvStartGo').disabled = true;
        try {
            const d = await post(body);
            if (!d.success) { showToast(d.error || T('failed'), 'error'); return; }
            location.href = 'reviews.php?id=' + d.id;
        } finally { $('arvStartGo').disabled = false; }
    }

    // ── One review ────────────────────────────────────────────────────────
    async function showCampaign(id) {
        let d;
        try { d = await getJson(API + '?action=campaign&id=' + encodeURIComponent(id)); } catch (e) { d = { success: false }; }
        if (!d.success) { showToast(d.error || T('load_failed'), 'error'); return; }
        if (d.ready === false) { $('arvUnavailable').hidden = false; return; }
        $('arvCampaign').hidden = false;
        $('arvCampaignName').textContent = d.campaign.name;
        $('arvCampaignState').innerHTML = statePill(d.campaign.state, d.campaign.state === 'open' && d.campaign.due < new Date().toISOString().slice(0, 10));
        $('arvCampaignMeta').textContent = T('due_on', { date: day(d.campaign.due) });
        $('arvCsv').href = API + '?action=csv&id=' + d.campaign.id;
        document.title = d.campaign.name + ' - ' + document.title.split(' - ').slice(-1)[0];
        $('arvItems').innerHTML = d.items.map(i => {
            const who = i.reviewer_kind === 'managers' ? T('reviewer_managers') : (i.reviewer || '?');
            const done = i.total - i.pending;
            return '<tr><td><a href="service.php?id=' + i.service_id + '">' + esc(i.service) + '</a>'
                + '<span class="asv-small">' + esc(T(i.trust === 'directory' ? 'trust_directory_short' : 'trust_record_short')) + '</span></td>'
                + '<td>' + esc(who) + '<span class="asv-small">' + esc(T('rule_' + i.rule)) + '</span></td>'
                + '<td>' + esc(T('people_done', { done, total: i.total })) + (i.removals_open ? '<span class="asv-small">' + esc(T('removals_open', { n: i.removals_open })) + '</span>' : '') + '</td>'
                + '<td>' + statePill(i.state, i.overdue) + '</td>'
                + '<td class="coll-actions"><a class="btn btn-secondary btn-sm" href="reviews.php?item=' + i.id + '">' + esc(T('open')) + '</a>'
                + (i.state === 'open' ? ' <button type="button" class="btn btn-secondary btn-sm" data-reassign="' + i.id + '" data-company="' + i.company_id + '">' + esc(T('reassign')) + '</button>' : '')
                + '<div class="acc-reassign" id="arvRe' + i.id + '" hidden></div></td></tr>';
        }).join('');
        document.querySelectorAll('[data-reassign]').forEach(b => b.addEventListener('click', () => openReassign(+b.dataset.reassign, +b.dataset.company, id)));
    }

    /** Reassign: a search box under the row; choosing someone hands them the review. */
    function openReassign(itemId, companyId, campaignId) {
        const box = $('arvRe' + itemId);
        box.hidden = !box.hidden;
        if (box.hidden) return;
        box.innerHTML = '<div class="asv-pick"><input type="text" autocomplete="off" placeholder="' + esc(T('reassign_ph')) + '"><div class="asv-pick-results" hidden></div></div>';
        const input = box.querySelector('input'), results = box.querySelector('.asv-pick-results');
        input.focus();
        let timer = 0;
        input.addEventListener('input', () => {
            clearTimeout(timer);
            const q = input.value.trim();
            if (q.length < 2) { results.hidden = true; return; }
            timer = setTimeout(async () => {
                let d;
                try { d = await getJson(PEOPLE + '&company_id=' + companyId + '&q=' + encodeURIComponent(q)); } catch (e) { d = { success: false }; }
                const people = (d.success && d.people) || [];
                results.innerHTML = people.map(p => '<button type="button" data-id="' + p.id + '">' + esc(p.name) + ' <small>' + esc(p.email || '') + '</small></button>').join('')
                    || '<div class="asv-small">' + esc(T('nobody_found')) + '</div>';
                results.hidden = false;
                results.querySelectorAll('button').forEach(btn => btn.addEventListener('click', async () => {
                    const r = await post({ action: 'reassign', item_id: itemId, user_id: +btn.dataset.id });
                    if (!r.success) { showToast(r.error || T('failed'), 'error'); return; }
                    showToast(T('reassigned'), 'success');
                    showCampaign(campaignId);
                }));
            }, 250);
        });
    }

    // ── One service's review ──────────────────────────────────────────────
    async function showItem(id) {
        let d;
        try { d = await getJson(API + '?action=item&id=' + encodeURIComponent(id)); } catch (e) { d = { success: false }; }
        if (!d.success) { showToast(d.error || T('load_failed'), 'error'); return; }
        if (d.ready === false) { $('arvUnavailable').hidden = false; return; }
        $('arvItem').hidden = false;
        $('arvItemBack').href = 'reviews.php?id=' + d.item.campaign_id;
        AccessReviewItem.render($('arvItemBody'), d, {
            api: API, keepAll: d.options.keep_all, reasonKeep: d.options.reason_keep, onChanged: () => showItem(id),
        });
        if (!d.people.some(p => p.may_decide) && d.item.state === 'open') {
            $('arvItemBody').insertAdjacentHTML('afterbegin', '<p class="acc-preview">' + esc(T('owners_decide')) + '</p>');
        }
    }

    function init() {
        if (!$('arvList')) return;
        // New sits in the action row on every view; away from the list it goes back there
        // and opens the start form (?start=1, read at the end of showList).
        $('arvStartBtn').addEventListener('click', () => {
            if ($('arvList').hidden) location.href = 'reviews.php?start=1';
            else openStart(true);
        });
        $('arvStartCancel').addEventListener('click', () => openStart(false));
        $('arvStartGo').addEventListener('click', startReview);
        document.querySelectorAll('input[name="arvWhich"]').forEach(r => r.addEventListener('change', () => {
            $('arvServices').hidden = r.value !== 'chosen' || !r.checked;
        }));
        if (qs.get('item')) showItem(qs.get('item'));
        else if (qs.get('id')) showCampaign(qs.get('id'));
        else showList();
    }
    return { init };
})();
document.addEventListener('DOMContentLoaded', AccessReviews.init);
