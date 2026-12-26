/**
 * News - the stories list and the Dashboard (wiki News-Design, stage 1), and the New dialog
 * (pick a template) on both. Everything comes from api/news/stories.php, which only ever
 * returns the stories this analyst may see.
 *
 * TRAP: every value from the server goes into the page through esc() - titles and names are
 * what people typed.
 *
 * @wiki News-Developer-Guide
 */
(function () {
    'use strict';
    const API = window.NW_API;
    const T = (k, p) => window.t('news.' + k, p);
    const $ = id => document.getElementById(id);
    const esc = v => String(v == null ? '' : v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    const get = q => fetch(API + '?' + q, { credentials: 'same-origin' }).then(r => r.json());
    const fmt = iso => {
        if (!iso) return '';
        const d = new Date(String(iso).replace(' ', 'T') + 'Z');
        if (isNaN(d)) return '';
        const o = { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' };
        try { return d.toLocaleString(document.documentElement.lang || undefined, Object.assign(o, window.TZ && window.TZ.zone ? { timeZone: window.TZ.zone } : {})); }
        catch (e) { return d.toLocaleString(); }
    };
    const pill = s => '<span class="nw-pill nw-pill-' + esc(s) + '">' + esc(T('state.' + s)) + '</span>';
    const topic = t => t ? '<span class="nw-topic"><i style="--nw-dot:' + esc(t.colour) + '"></i>' + esc(t.name) + '</span>' : '';

    // ---- the New dialog
    const openModal = id => { $(id).classList.add('active'); $(id).setAttribute('aria-hidden', 'false'); };
    const closeModal = id => { $(id).classList.remove('active'); $(id).setAttribute('aria-hidden', 'true'); };
    document.addEventListener('click', e => {
        const c = e.target.closest('[data-nw-close]');
        if (c) closeModal(c.dataset.nwClose);
        else if (e.target.classList && e.target.classList.contains('modal')) closeModal(e.target.id);
    });
    document.addEventListener('keydown', e => { if (e.key === 'Escape') document.querySelectorAll('.modal.active').forEach(m => closeModal(m.id)); });
    let options = null;
    const loadOptions = () => options ? Promise.resolve(options) : get('action=options').then(r => (options = r.success ? r : { topics: [], templates: [] }));
    const newBtn = $('nwNew');
    if (newBtn) newBtn.addEventListener('click', () => loadOptions().then(o => {
        $('nwTemplates').innerHTML = '<button type="button" class="nw-tpl" data-tpl="0"><strong>' + esc(T('new.blank')) + '</strong><span class="nw-dim">' + esc(T('new.blank_hint')) + '</span></button>'
            + o.templates.map(t => '<button type="button" class="nw-tpl" data-tpl="' + t.id + '"><strong>' + esc(t.name) + '</strong><span class="nw-dim">' + esc(t.description || '') + '</span>'
                + '<span class="nw-dim">' + esc(T('new.blocks_n', { n: t.block_types.length })) + '</span></button>').join('');
        openModal('nwNewModal');
        const first = $('nwTemplates').querySelector('button'); if (first) first.focus();
    }));
    document.addEventListener('click', e => {
        const b = e.target.closest('[data-tpl]');
        if (b) location.href = 'edit.php?template=' + encodeURIComponent(b.dataset.tpl);
    });

    // ---- the list
    /** Everyone, or how many companies and groups it is aimed at. */
    function audienceText(s) {
        if (s.is_everyone) return T('list.everyone');
        // One company / group says so ("1 companies" read wrong on the list).
        const parts = [];
        if (s.company_count) parts.push(s.company_count === 1 ? T('list.companies_one') : T('list.companies_n', { n: s.company_count }));
        if (s.group_count) parts.push(s.group_count === 1 ? T('list.groups_one') : T('list.groups_n', { n: s.group_count }));
        return parts.join(', ');
    }
    function drawList(rows) {
        $('nwCount').textContent = rows.length === 1 ? T('list.count_one') : T('list.count', { n: rows.length });
        if (!rows.length) {
            $('nwList').innerHTML = '<div class="nw-empty">' + esc(($('nwSearch').value || $('nwState').value || $('nwTopic').value) ? T('list.none_match') : T('list.none')) + '</div>';
            return;
        }
        $('nwList').innerHTML = '<table class="nw-table"><thead><tr><th>' + esc(T('list.col_title')) + '</th><th>' + esc(T('list.col_state')) + '</th>'
            + '<th class="nw-hide-sm">' + esc(T('list.col_topic')) + '</th><th class="nw-hide-sm">' + esc(T('list.col_audience')) + '</th>'
            + '<th class="nw-hide-sm">' + esc(T('list.col_live')) + '</th><th>' + esc(T('list.col_reads')) + '</th><th class="nw-hide-sm">' + esc(T('list.col_confirm')) + '</th></tr></thead><tbody>'
            + rows.map(s => '<tr><td><a class="nw-name" href="edit.php?id=' + s.id + '">' + esc(s.title) + '</a>'
                + (s.is_pinned ? ' <span class="nw-pill">' + esc(T('list.pinned')) + '</span>' : '') + (s.is_demo ? ' <span class="nw-pill">' + esc(T('list.demo')) + '</span>' : '')
                + (s.summary ? '<div class="nw-dim">' + esc(s.summary) + '</div>' : '') + '</td>'
                + '<td>' + pill(s.state) + '</td><td class="nw-hide-sm">' + topic(s.topic) + '</td>'
                + '<td class="nw-hide-sm">' + esc(audienceText(s)) + '</td>'
                + '<td class="nw-hide-sm">' + esc(fmt(s.publish_at_utc || s.published_utc)) + '</td>'
                + '<td>' + s.reads + '</td><td class="nw-hide-sm">' + (s.confirm_required ? s.confirmed : '<span class="nw-dim">-</span>') + '</td></tr>').join('')
            + '</tbody></table>';
    }
    function loadList() {
        const q = new URLSearchParams({ action: 'list', q: $('nwSearch').value.trim(), state: $('nwState').value, topic_id: $('nwTopic').value });
        get(q.toString()).then(r => { if (r.success) drawList(r.stories); else $('nwList').innerHTML = '<div class="nw-empty">' + esc(r.error) + '</div>'; });
    }

    // ---- the Dashboard
    function drawDashboard(d) {
        const c = d.counts;
        const tile = (n, label, href, warn) => '<a class="nw-tile' + (warn && n ? ' warn' : '') + '" href="' + href + '"><span class="nw-tile-n">' + n + '</span><span class="nw-tile-l">' + esc(label) + '</span></a>';
        $('nwTiles').innerHTML = tile(c.live, T('dashboard.live'), './?state=live')
            + tile(c.scheduled, T('dashboard.scheduled'), './?state=scheduled')
            + tile(c.draft, T('dashboard.draft'), './?state=draft')
            + tile(c.confirmations_outstanding, T('dashboard.outstanding'), '#nwConfirm', true)
            + tile(c.confirmations_overdue, T('dashboard.overdue'), '#nwConfirm', true)
            + '<div class="nw-tile"><span class="nw-tile-n">' + c.reads_7_days + '</span><span class="nw-tile-l">' + esc(T('dashboard.reads_7')) + '</span></div>';
        $('nwConfirm').innerHTML = d.confirm.length ? d.confirm.map(s => {
            const pct = s.audience ? Math.round(100 * s.confirmed / s.audience) : 0;
            return '<a class="nw-card" href="edit.php?id=' + s.id + '"><strong>' + esc(s.title) + '</strong>'
                + '<span class="nw-dim">' + esc(T('dashboard.confirm_of', { done: s.confirmed, total: s.audience })) + (s.confirm_by ? ' &middot; ' + esc(T('dashboard.confirm_by', { date: s.confirm_by })) : '') + '</span>'
                + '<span class="nw-bar-track"><span class="nw-bar-fill" style="--nw-pct:' + pct + '%"></span></span></a>';
        }).join('') : '<div class="nw-calm">' + esc(T('dashboard.confirm_none')) + '</div>';
        $('nwRecent').innerHTML = d.recent.length ? '<table class="nw-table"><tbody>' + d.recent.map(s => '<tr><td><a class="nw-name" href="edit.php?id=' + s.id + '">' + esc(s.title) + '</a></td>'
            + '<td>' + pill(s.state) + '</td><td class="nw-hide-sm">' + topic(s.topic) + '</td><td class="nw-hide-sm">' + esc(fmt(s.publish_at_utc || s.published_utc)) + '</td><td>' + s.reads + '</td></tr>').join('') + '</tbody></table>'
            : '<div class="nw-calm">' + esc(T('dashboard.recent_none')) + '</div>';
    }

    if (window.NW_PAGE === 'list') {
        loadOptions().then(o => {
            $('nwTopic').innerHTML += (o.topics || []).map(t => '<option value="' + t.id + '">' + esc(t.name) + '</option>').join('');
            loadList();
        });
        let timer = null;
        $('nwSearch').addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(loadList, 250); });
        $('nwState').addEventListener('change', loadList);
        $('nwTopic').addEventListener('change', loadList);
    } else if (window.NW_PAGE === 'dashboard') {
        get('action=dashboard').then(r => { if (r.success) drawDashboard(r); });
    }
})();
