/**
 * Major incidents (wiki Major-Incidents-Design, stage 1) - the Dashboard (MI_PAGE 'dashboard'),
 * the list (MI_PAGE 'list') and one major incident (MI_PAGE 'view': Declare when MI_ID is 0,
 * otherwise run it - roles, summary, meeting link, updates, Resolve, Stand down).
 *
 * Everything is checked again in includes/services/major_incidents.php - nothing here is a rule
 * or a permission; can_run / can_declare only hide buttons the API would refuse anyway.
 *
 * @wiki Major-Incidents-Developer-Guide
 */
(function () {
    'use strict';
    const API = window.MI_API;
    const BASE = window.MI_BASE || '../';
    const T = (k, p) => window.t('major-incidents.' + k, p);
    const $ = id => document.getElementById(id);
    const esc = s => { const d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;'); };
    const when = s => s ? (typeof window.fmtDateTime === 'function' ? window.fmtDateTime(s) : String(s).slice(0, 16)) : '';
    const get = qs => fetch(API + '?' + qs, { credentials: 'same-origin' }).then(r => r.json());
    const post = b => fetch(API, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(b) }).then(r => r.json());
    const toast = (m, k) => { if (typeof window.showToast === 'function') window.showToast(m, k || 'success'); };
    const ticketUrl = id => BASE + 'tickets/?ticket_id=' + encodeURIComponent(id);
    const pill = st => `<span class="mi-pill mi-pill-${esc(st)}">${esc(T('status.' + st))}</span>`;
    // A meeting link opens the meeting - never anything else (the service accepts http(s) only).
    const bridgeLink = u => /^https?:\/\//i.test(u || '') ? `<a class="btn btn-secondary mi-join" href="${esc(u)}" target="_blank" rel="noopener noreferrer">${esc(T('view.join'))}</a> <span class="mi-dim mi-url">${esc(u)}</span>` : '';

    /** How long from one UTC time to another (or now): "2 h 15 min", "3 d 4 h". */
    function duration(from, to) {
        const a = window.parseUTCDate ? window.parseUTCDate(from) : new Date(from);
        const b = to ? (window.parseUTCDate ? window.parseUTCDate(to) : new Date(to)) : new Date();
        let m = Math.max(0, Math.round((b - a) / 60000));
        const d = Math.floor(m / 1440); m -= d * 1440;
        const h = Math.floor(m / 60); m -= h * 60;
        if (d) return T('duration.dh', { d, h });
        if (h) return T('duration.hm', { h, m });
        return T('duration.m', { m });
    }

    // ============================================================= the Dashboard
    async function dashboard() {
        const d = await get('action=dashboard');
        if (!d.success) { $('miTiles').innerHTML = `<div class="mi-empty">${esc(d.error)}</div>`; return; }
        const n = d.numbers;
        const tiles = [
            ['active', n.active, 'index.php?status=active', n.active > 0],
            ['this_month', n.this_month, 'index.php', false],
            ['resolved_30d', n.resolved_30d, 'index.php?status=resolved', false],
            ['stood_down_30d', n.stood_down_30d, 'index.php?status=stood_down', false],
        ];
        $('miTiles').innerHTML = tiles.map(([k, v, href, warn]) => `<a class="mi-tile${warn ? ' warn' : ''}" href="${href}">
                <span class="mi-tile-n">${v}</span><span class="mi-tile-l">${esc(T('dashboard.tile.' + k))}</span></a>`).join('')
            + `<div class="mi-tile mi-tile-static"><span class="mi-tile-n">${n.avg_hours_90d === null ? '-' : esc(T('dashboard.hours', { n: n.avg_hours_90d }))}</span>
                <span class="mi-tile-l">${esc(T('dashboard.tile.avg_90d'))}</span></div>`;
        $('miActive').innerHTML = d.active.length ? d.active.map(m => `<a class="mi-active-card" href="view.php?id=${m.id}">
                <span class="mi-active-top"><strong>${esc(m.reference)}</strong> <span class="mi-dim">${esc(T('dashboard.running', { time: duration(m.declared_datetime) }))}</span></span>
                <span class="mi-active-subject">${esc(m.subject)}</span>
                ${m.summary ? `<span class="mi-dim">${esc(m.summary)}</span>` : ''}
                <span class="mi-dim">${esc(T('list.manager'))}: ${esc(m.manager_name || '-')}</span></a>`).join('')
            : `<div class="mi-calm">${esc(T('dashboard.none_active'))}</div>`;
        $('miRecent').innerHTML = d.recent.length ? table(d.recent) : `<div class="mi-empty">${esc(T('list.none'))}</div>`;
    }

    // ============================================================= the list
    function table(rows) {
        return `<table class="mi-table"><thead><tr><th>${esc(T('list.reference'))}</th><th>${esc(T('list.subject'))}</th><th>${esc(T('list.status'))}</th>
            <th>${esc(T('list.manager'))}</th><th>${esc(T('list.declared'))}</th><th>${esc(T('list.duration'))}</th></tr></thead><tbody>`
            + rows.map(m => `<tr><td><a class="mi-name" href="view.php?id=${m.id}">${esc(m.reference)}</a></td>
                <td>${esc(m.subject)}<span class="mi-sub">${esc(m.ticket_number)}</span></td>
                <td>${pill(m.status)}</td><td>${esc(m.manager_name || '-')}</td><td>${esc(when(m.declared_datetime))}</td>
                <td>${esc(duration(m.declared_datetime, m.resolved_datetime))}</td></tr>`).join('')
            + '</tbody></table>';
    }
    let listTimer = null;
    async function list() {
        const qs = new URLSearchParams({ action: 'list', status: $('miStatus').value, q: $('miSearch').value.trim() });
        const d = await get(qs.toString());
        if (!d.success) { $('miList').innerHTML = `<div class="mi-empty">${esc(d.error)}</div>`; return; }
        $('miCount').textContent = T('list.count', { n: d.major_incidents.length });
        $('miList').innerHTML = d.major_incidents.length ? table(d.major_incidents) : `<div class="mi-empty">${esc(T('list.none'))}</div>`;
    }

    // ============================================================= Declare
    async function declareForm() {
        const d = await get('action=declare_form');
        if (!d.success) { showError(d.error); return; }
        $('miCriteriaPick').innerHTML = d.criteria.length ? d.criteria.map(c => `<label class="mi-check"><input type="checkbox" value="${c.id}">
                <span><strong>${esc(c.name)}</strong>${c.description ? `<span class="mi-sub">${esc(c.description)}</span>` : ''}</span></label>`).join('')
            : `<span class="mi-dim">${esc(T('declare.no_criteria'))}</span>`;
        if ($('miReporter')) $('miReporter').value = d.me_email || '';
        $('miManager').innerHTML = d.analysts.map(a => `<option value="${a.id}"${a.id === d.me ? ' selected' : ''}>${esc(a.name)}</option>`).join('');
        $('miDeclareForm').addEventListener('submit', async e => {
            e.preventDefault();
            const btn = $('miDeclareBtn');
            btn.disabled = true;
            const body = { action: 'declare', summary: $('miSummary').value, bridge_url: $('miBridge').value.trim(),
                manager_analyst_id: parseInt($('miManager').value, 10) || 0,
                criteria_ids: [...document.querySelectorAll('#miCriteriaPick input:checked')].map(i => parseInt(i.value, 10)) };
            if (window.MI_TICKET_ID) body.ticket_id = window.MI_TICKET_ID;
            else body.new_ticket = { subject: $('miSubject').value, description: $('miDescription').value, requester_email: $('miReporter').value.trim() };
            const r = await post(body);
            btn.disabled = false;
            if (!r.success) { showError(r.error); return; }
            location.href = 'view.php?id=' + r.id;
        });
    }
    function showError(msg) { const el = $('miError'); if (el) { el.textContent = msg; el.hidden = false; } else toast(msg, 'error'); }

    // ============================================================= one major incident
    let mi = null, analysts = null;
    const openModal = id => { $(id).classList.add('active'); $(id).setAttribute('aria-hidden', 'false'); };
    const closeModal = id => { $(id).classList.remove('active'); $(id).setAttribute('aria-hidden', 'true'); };
    document.addEventListener('click', e => {
        const c = e.target.closest('[data-mi-close]');
        if (c) closeModal(c.dataset.miClose);
        else if (e.target.classList && e.target.classList.contains('modal')) closeModal(e.target.id);
    });
    document.addEventListener('keydown', e => { if (e.key === 'Escape') document.querySelectorAll('.modal.active').forEach(m => closeModal(m.id)); });

    async function view() {
        const d = await get('action=get&id=' + window.MI_ID);
        if (!d.success) { $('miView').hidden = false; $('miView').innerHTML = `<div class="mi-empty">${esc(d.error)}</div>`; return; }
        mi = d.major_incident;
        if (mi.can_run && !analysts) {
            const f = await get('action=declare_form');
            analysts = f.success ? f.analysts : [];
        }
        drawView();
        children();
    }

    // ---- Stage 2: the children ----
    let kids = { children: [], suggestions: [], on_resolve: 'ask', resolve_status: null };
    async function children() {
        const d = await get('action=children&id=' + window.MI_ID);
        if (d.success) kids = d;
        drawChildren();
    }
    function drawChildren() {
        const run = mi && mi.can_run;
        const open = kids.children.filter(c => !c.is_closed);
        $('miChildCount').textContent = kids.children.length ? '(' + kids.children.length + ')' : '';
        $('miChildActions').hidden = !run;
        $('miMessageBtn').disabled = !open.length;
        $('miChildren').innerHTML = kids.children.length ? '<table class="mi-table mi-children"><tbody>' + kids.children.map(c => `<tr>
                <td><a class="mi-name" href="${ticketUrl(c.id)}">${esc(c.number)}</a></td>
                <td>${esc(c.subject)}</td>
                <td class="mi-dim">${esc(c.requester || c.requester_email || '-')}</td>
                <td class="mi-dim">${esc(c.status || '')}</td>
                <td class="mi-nowrap">${run ? `<button type="button" class="mi-link" data-unlink="${c.id}" data-num="${esc(c.number)}">${esc(T('view.children_remove'))}</button>` : ''}</td></tr>`).join('') + '</tbody></table>'
            : `<div class="mi-dim">${esc(T('view.children_none'))}</div>`;
        $('miSuggestions').innerHTML = run && kids.suggestions.length ? `<div class="mi-suggest"><h3>${esc(T('view.suggestions'))}</h3>
                <p class="mi-dim">${esc(T('view.suggestions_hint'))}</p>` + kids.suggestions.map(s => `<div class="mi-suggest-row">
                <a class="mi-name" href="${ticketUrl(s.id)}">${esc(s.number)}</a> <span>${esc(s.subject)}</span>
                <span class="mi-dim">${esc(s.why === 'ci' ? T('view.suggest_ci') : T('view.suggest_words', { words: s.words.join(', ') }))}</span>
                <button type="button" class="btn btn-secondary btn-sm" data-suggest="${s.id}">${esc(T('view.children_add'))}</button></div>`).join('') + '</div>' : '';
    }
    async function linkChildren(ids) {
        const r = await post({ action: 'add_children', id: mi.id, ticket_ids: ids });
        if (!r.success) { toast(r.error, 'error'); return false; }
        if (r.added.length) toast(T('view.children_added', { n: r.added.length }));
        if (r.refused.length) toast(T('view.children_refused', { list: r.refused.map(x => x[0] + ' - ' + x[1]).join('; ') }), 'error');
        view();
        return true;
    }

    function drawView() {
        $('miView').hidden = false;
        $('miTitle').textContent = mi.reference + (mi.ticket ? ' - ' + mi.ticket.subject : '');
        $('miStatusPill').innerHTML = pill(mi.status);
        $('miClock').textContent = mi.status === 'active'
            ? T('view.running', { time: duration(mi.declared_datetime) })
            : T('view.lasted', { time: duration(mi.declared_datetime, mi.resolved_datetime) });
        $('miEnded').innerHTML = mi.status === 'stood_down'
            ? `<div class="mi-note">${esc(T('view.stood_down_by', { name: mi.resolved_by_name || '-', when: when(mi.resolved_datetime) }))}<br>${esc(mi.stood_down_reason || '')}</div>`
            : mi.status === 'resolved' ? `<div class="mi-note mi-note-ok">${esc(T('view.resolved_by', { name: mi.resolved_by_name || '-', when: when(mi.resolved_datetime) }))}</div>` : '';
        const editBtn = mi.can_run ? ` <button type="button" class="mi-link" id="miEditDetails">${esc(T('view.edit'))}</button>` : '';
        $('miSummaryOut').innerHTML = (mi.summary ? `<div class="mi-text">${esc(mi.summary)}</div>` : `<span class="mi-dim">${esc(T('view.no_summary'))}</span>`) + editBtn;
        $('miBridgeOut').innerHTML = mi.bridge_url ? bridgeLink(mi.bridge_url) : `<span class="mi-dim">${esc(T('view.no_bridge'))}</span>`;
        if ($('miEditDetails')) $('miEditDetails').addEventListener('click', () => {
            $('mdSummary').value = mi.summary || ''; $('mdBridge').value = mi.bridge_url || '';
            openModal('miDetailsModal');
        });

        const t = mi.ticket;
        $('miTicketCard').innerHTML = `<h2>${esc(T('view.ticket'))}</h2>` + (t
            ? `<a class="mi-name" href="${ticketUrl(t.id)}">${esc(t.number)}</a> <span class="mi-dim">${esc(t.status || '')}</span>
               <div>${esc(t.subject)}</div>
               <div class="mi-dim">${esc(T('view.priority'))}: ${esc(t.priority || '-')} &middot; ${esc(T('view.assignee'))}: ${esc(t.assignee || '-')}</div>
               <p class="mi-dim mi-ticket-hint">${esc(T('view.ticket_hint'))}</p>`
            : `<span class="mi-dim">-</span>`);

        $('miRoles').innerHTML = mi.roles.map(r => {
            const holder = r.holder ? esc(r.holder.name || '-') : `<span class="${r.is_required ? 'mi-missing' : 'mi-dim'}">${esc(T(r.is_required ? 'view.role_needed' : 'view.role_empty'))}</span>`;
            const pick = mi.can_run && analysts ? `<select class="mi-role-pick" data-role="${r.id}" aria-label="${esc(r.name)}">
                    ${r.is_manager ? '' : `<option value="">${esc(T('view.role_nobody'))}</option>`}
                    ${analysts.map(a => `<option value="${a.id}"${r.holder && r.holder.analyst_id === a.id ? ' selected' : ''}>${esc(a.name)}</option>`).join('')}</select>` : '';
            const blank = mi.can_run && !r.holder && !r.is_manager;
            return `<div class="mi-role"><div class="mi-role-name">${esc(r.name)}${r.is_required ? ' <span class="mi-req">*</span>' : ''}</div>
                <div class="mi-role-holder">${pick ? pick : holder}</div>${blank && r.description ? `<div class="mi-sub">${esc(r.description)}</div>` : ''}</div>`;
        }).join('');
        document.querySelectorAll('.mi-role-pick').forEach(sel => {
            const role = mi.roles.find(r => r.id === Number(sel.dataset.role));
            if (!role.holder && !role.is_manager) sel.value = '';
            sel.addEventListener('change', async () => {
                const r = await post({ action: 'set_role', id: mi.id, role_id: role.id, analyst_id: sel.value === '' ? null : parseInt(sel.value, 10) });
                if (!r.success) { toast(r.error, 'error'); }
                else toast(T('view.saved'));
                view();
            });
        });

        $('miCriteriaMet').innerHTML = mi.criteria.length ? mi.criteria.map(c => `<li>${esc(c)}</li>`).join('') : `<li class="mi-dim">${esc(T('view.no_criteria'))}</li>`;
        $('miTimeline').innerHTML = mi.timeline.slice().reverse().map(e => `<li class="mi-ev mi-ev-${esc(e.event)}">
                <div class="mi-ev-what">${esc(T('event.' + e.event))}${e.detail ? `: <span class="mi-ev-detail">${esc(e.detail)}</span>` : ''}</div>
                <div class="mi-dim">${esc(when(e.created_datetime))}${e.analyst_name ? ' - ' + esc(e.analyst_name) : ''}</div></li>`).join('');
        $('miUpdateForm').hidden = !mi.can_update;
        $('miEndCard').hidden = !mi.can_run;
    }

    function wireView() {
        $('mdSave').addEventListener('click', async () => {
            const r = await post({ action: 'set_details', id: mi.id, summary: $('mdSummary').value, bridge_url: $('mdBridge').value.trim() });
            if (!r.success) { toast(r.error, 'error'); return; }
            closeModal('miDetailsModal'); toast(T('view.saved')); view();
        });
        $('miUpdateForm').addEventListener('submit', async e => {
            e.preventDefault();
            const r = await post({ action: 'update', id: mi.id, text: $('miUpdateText').value });
            if (!r.success) { toast(r.error, 'error'); return; }
            $('miUpdateText').value = ''; view();
        });
        let how = '';
        const closeDialog = h => {
            how = h;
            $('mcTitle').textContent = T(h === 'resolved' ? 'view.resolve_title' : 'view.stand_down_title');
            $('mcHint').textContent = T(h === 'resolved' ? 'view.resolve_hint' : 'view.stand_down_hint');
            $('mcNoteLabel').textContent = T(h === 'resolved' ? 'view.resolve_note' : 'view.stand_down_reason');
            $('mcSave').textContent = T(h === 'resolved' ? 'view.resolve' : 'view.stand_down');
            $('mcNote').value = '';
            const openKids = kids.children.filter(c => !c.is_closed).length;
            const showKids = h === 'resolved' && openKids > 0 && kids.resolve_status;
            $('mcChildrenRow').hidden = !(showKids && kids.on_resolve === 'ask');
            $('mcChildrenAlways').hidden = !(showKids && kids.on_resolve === 'always');
            $('mcChildrenLabel').textContent = T('view.resolve_children', { n: openKids, status: kids.resolve_status || '' });
            $('mcChildrenAlways').textContent = T('view.resolve_children_always', { n: openKids, status: kids.resolve_status || '' });
            $('mcChildren').checked = true;
            openModal('miCloseModal');
            setTimeout(() => $('mcNote').focus(), 50);
        };
        $('miResolveBtn').addEventListener('click', () => closeDialog('resolved'));
        // Stage 2 wiring
        let pickTimer = null;
        const pick = async () => {
            const d = await get('action=linkable&id=' + mi.id + '&q=' + encodeURIComponent($('mkSearch').value.trim()));
            const have = new Set(kids.children.map(c => c.id));
            const rows = (d.tickets || []).filter(t => !have.has(Number(t.id)) && (!mi.ticket || Number(t.id) !== mi.ticket.id));
            $('mkList').innerHTML = rows.length ? rows.map(t => `<label class="mi-pick"><input type="checkbox" value="${Number(t.id)}"> <strong>${esc(t.ticket_number)}</strong> ${esc(t.subject)} <span class="mi-dim">${esc(t.status || '')}</span></label>`).join('')
                : `<div class="mi-dim">${esc(T('view.children_none_found'))}</div>`;
        };
        $('miAddChildBtn').addEventListener('click', () => { $('mkSearch').value = ''; pick(); openModal('miChildrenModal'); setTimeout(() => $('mkSearch').focus(), 50); });
        $('mkSearch').addEventListener('input', () => { clearTimeout(pickTimer); pickTimer = setTimeout(pick, 250); });
        $('mkLink').addEventListener('click', async () => {
            const ids = Array.from(document.querySelectorAll('#mkList input:checked')).map(i => parseInt(i.value, 10));
            if (!ids.length) return;
            if (await linkChildren(ids)) closeModal('miChildrenModal');
        });
        $('miSuggestions').addEventListener('click', e => { const b = e.target.closest('[data-suggest]'); if (b) linkChildren([parseInt(b.dataset.suggest, 10)]); });
        $('miChildren').addEventListener('click', async e => {
            const b = e.target.closest('[data-unlink]');
            if (!b) return;
            const go = typeof window.showConfirm === 'function' ? await window.showConfirm(T('view.children_remove_confirm', { number: b.dataset.num })) : window.confirm(T('view.children_remove_confirm', { number: b.dataset.num }));
            if (!go) return;
            const r = await post({ action: 'remove_child', id: mi.id, ticket_id: parseInt(b.dataset.unlink, 10) });
            if (!r.success) { toast(r.error, 'error'); return; }
            view();
        });
        $('miMessageBtn').addEventListener('click', () => { $('mmText').value = ''; openModal('miMessageModal'); setTimeout(() => $('mmText').focus(), 50); });
        $('mmSend').addEventListener('click', async () => {
            const r = await post({ action: 'message_children', id: mi.id, text: $('mmText').value });
            if (!r.success) { toast(r.error, 'error'); return; }
            closeModal('miMessageModal');
            toast(T('view.message_result', { sent: r.sent }));
            const why = { closed: 'skip_closed', no_email: 'skip_no_email', no_mailbox: 'skip_no_mailbox' };
            if (r.skipped.length) toast(T('view.message_skipped', { list: r.skipped.map(x => T('view.' + why[x[1]], { number: x[0] })).join(', ') }), 'warning');
            if (r.failed.length) toast(T('view.message_failed', { list: r.failed.map(x => x[0] + ' - ' + x[1]).join('; ') }), 'error');
            view();
        });
        $('miStandDownBtn').addEventListener('click', () => closeDialog('stood_down'));
        $('mcSave').addEventListener('click', async () => {
            const body = { action: 'close', id: mi.id, how, note: $('mcNote').value };
            if (!$('mcChildrenRow').hidden) body.resolve_children = $('mcChildren').checked;
            const r = await post(body);
            if (!r.success) { toast(r.error, 'error'); return; }
            closeModal('miCloseModal'); toast(T('view.saved')); view();
        });
    }

    // ============================================================= start
    if (window.MI_PAGE === 'dashboard') dashboard();
    if (window.MI_PAGE === 'list') {
        $('miStatus').addEventListener('change', list);
        $('miSearch').addEventListener('input', () => { clearTimeout(listTimer); listTimer = setTimeout(list, 250); });
        list();
    }
    if (window.MI_PAGE === 'view') {
        if (window.MI_ID) { wireView(); view(); setInterval(() => { if (mi && mi.status === 'active' && !document.querySelector('.modal.active')) $('miClock').textContent = T('view.running', { time: duration(mi.declared_datetime) }); }, 60000); }
        else declareForm();
    }
})();
