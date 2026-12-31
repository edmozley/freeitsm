/**
 * Major incidents (wiki Major-Incidents-Design, stage 1) - the Dashboard (MI_PAGE 'dashboard'),
 * the list (MI_PAGE 'list') and one major incident (MI_PAGE 'view': Declare when MI_ID is 0,
 * otherwise run it - roles, summary, meeting link, updates, Resolve, Stand down). Stage 2 adds the
 * child tickets; stage 3 the Communication card, the due / overdue banner and the Update dialog;
 * stage 4 the Post-incident review card; stage 5 the Playbook card and the playbook choice.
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
    // A date with no time (a review's due date, a task's): the chosen date format, no zone conversion.
    const day = s => s ? (typeof window.fmtNaiveDate === 'function' ? window.fmtNaiveDate(s) || s : s) : '';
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
        // Stage 4: reviews outstanding (amber when one is past its due date).
        if (n.reviews_open !== undefined) tiles.push(['reviews_open', n.reviews_open, 'index.php?status=' + (n.reviews_overdue ? 'review_overdue' : 'review_open'), n.reviews_overdue > 0]);
        $('miTiles').innerHTML = tiles.map(([k, v, href, warn]) => `<a class="mi-tile${warn ? ' warn' : ''}" href="${href}">
                <span class="mi-tile-n">${v}</span><span class="mi-tile-l">${esc(T('dashboard.tile.' + k))}</span></a>`).join('')
            + `<div class="mi-tile mi-tile-static"><span class="mi-tile-n">${n.avg_hours_90d === null ? '-' : esc(T('dashboard.hours', { n: n.avg_hours_90d }))}</span>
                <span class="mi-tile-l">${esc(T('dashboard.tile.avg_90d'))}</span></div>`;
        $('miActive').innerHTML = d.active.length ? d.active.map(m => `<a class="mi-active-card" href="view.php?id=${m.id}">
                <span class="mi-active-top"><strong>${esc(m.reference)}</strong> <span class="mi-dim">${esc(T('dashboard.running', { time: duration(m.declared_datetime) }))}</span></span>
                <span class="mi-active-subject">${esc(m.subject)}</span>
                ${m.summary ? `<span class="mi-dim">${esc(m.summary)}</span>` : ''}
                <span class="mi-dim">${esc(T('list.manager'))}: ${esc(m.manager_name || '-')}</span>
                ${m.update_overdue ? `<span class="mi-missing">${esc(T('comms.overdue', { time: fmtMins(-minsUntil(m.next_update_due)) }))}</span>` : ''}</a>`).join('')
            : `<div class="mi-calm">${esc(T('dashboard.none_active'))}</div>`;
        $('miRecent').innerHTML = d.recent.length ? table(d.recent) : `<div class="mi-empty">${esc(T('list.none'))}</div>`;
        // Stage 6: signals suggesting a major incident - Declare (prefilled) or Dismiss.
        const sg = d.suggestions || [];
        if ($('miSuggested')) $('miSuggested').innerHTML = sg.length ? `<section class="mi-suggested"><h2 class="mi-h2">${esc(T('signals.title'))}</h2>
                <p class="mi-dim">${esc(T('signals.hint'))}</p>` + sg.map(g => `<div class="mi-suggested-row" id="miSg${g.id}">
                <span class="mi-suggested-what"><strong>${esc(T('signals.signal_' + g.signal))}</strong><span class="mi-sub">${esc(g.detail || '')}</span>
                    <span class="mi-dim">${esc(when(g.created_datetime))}${g.ticket ? ` - <a class="mi-name" href="${ticketUrl(g.ticket.id)}">${esc(g.ticket.number)}</a>` : ''}</span></span>
                ${d.can_declare ? `<a class="btn btn-primary btn-sm mi-btn-declare" href="view.php?new=1&amp;suggestion=${g.id}">${esc(T('signals.declare'))}</a>
                <button type="button" class="btn btn-secondary btn-sm" data-dismiss="${g.id}">${esc(T('signals.dismiss'))}</button>` : ''}</div>`).join('') + '</section>' : '';
    }
    document.addEventListener('click', async e => {
        const b = e.target.closest('[data-dismiss]');
        if (!b) return;
        const q = T('signals.dismiss_confirm');
        if (!(typeof window.showConfirm === 'function' ? await window.showConfirm(q) : window.confirm(q))) return;
        const r = await post({ action: 'dismiss_suggestion', suggestion_id: parseInt(b.dataset.dismiss, 10) });
        if (!r.success) { toast(r.error, 'error'); return; }
        toast(T('signals.dismissed'));
        if (window.MI_PAGE === 'dashboard') dashboard();
    });

    // ============================================================= the list
    function table(rows) {
        return `<table class="mi-table"><thead><tr><th>${esc(T('list.reference'))}</th><th>${esc(T('list.subject'))}</th><th>${esc(T('list.status'))}</th>
            <th>${esc(T('list.manager'))}</th><th>${esc(T('list.declared'))}</th><th>${esc(T('list.duration'))}</th></tr></thead><tbody>`
            + rows.map(m => `<tr><td><a class="mi-name" href="view.php?id=${m.id}">${esc(m.reference)}</a></td>
                <td>${esc(m.subject)}<span class="mi-sub">${esc(m.ticket_number)}</span></td>
                <td>${pill(m.status)}${m.review_status === 'open' ? `<span class="mi-sub${m.review_overdue ? ' mi-missing' : ''}">${esc(T('review.title'))}: ${esc(T(m.review_overdue ? 'review.overdue' : 'review.due_on', { date: day(m.review_due) || '-' }))}</span>` : ''}</td><td>${esc(m.manager_name || '-')}</td><td>${esc(when(m.declared_datetime))}</td>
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
        const d = await get('action=declare_form' + (window.MI_SUGGESTION ? '&suggestion=' + window.MI_SUGGESTION : ''));
        if (!d.success) { showError(d.error); return; }
        $('miCriteriaPick').innerHTML = d.criteria.length ? d.criteria.map(c => `<label class="mi-check"><input type="checkbox" value="${c.id}">
                <span><strong>${esc(c.name)}</strong>${c.description ? `<span class="mi-sub">${esc(c.description)}</span>` : ''}</span></label>`).join('')
            : `<span class="mi-dim">${esc(T('declare.no_criteria'))}</span>`;
        if ($('miReporter')) $('miReporter').value = d.me_email || '';
        $('miManager').innerHTML = d.analysts.map(a => `<option value="${a.id}"${a.id === d.me ? ' selected' : ''}>${esc(a.name)}</option>`).join('');
        // Stage 6: declaring from a signal's suggestion - say so, and start from what it found.
        if (d.suggestion) {
            const note = document.createElement('p');
            note.className = 'mi-note';
            note.textContent = T('signals.prefill', { detail: d.suggestion.detail || '' });
            $('miDeclareIntro').after(note);
            if (!$('miSummary').value) $('miSummary').value = d.suggestion.detail || '';
            if ($('miSubject') && d.suggestion.status_incident) $('miSubject').value = d.suggestion.status_incident.title || '';
        }
        // Stage 5: the playbook - shown when there is a choice; the default is chosen.
        const pbs = d.playbooks || [];
        if ($('miPlaybookGroup')) {
            $('miPlaybookGroup').hidden = pbs.length < 2;
            $('miPlaybook').innerHTML = pbs.map(p => `<option value="${p.id}"${p.is_default ? ' selected' : ''}>${esc(p.name)}</option>`).join('');
            const hint = () => { const p = pbs.find(x => String(x.id) === $('miPlaybook').value); $('miPlaybookHint').textContent = p && p.description ? p.description : T('playbook.choose_hint'); };
            $('miPlaybook').addEventListener('change', hint);
            hint();
        }
        $('miDeclareForm').addEventListener('submit', async e => {
            e.preventDefault();
            const btn = $('miDeclareBtn');
            btn.disabled = true;
            const body = { action: 'declare', summary: $('miSummary').value, bridge_url: $('miBridge').value.trim(),
                manager_analyst_id: parseInt($('miManager').value, 10) || 0,
                criteria_ids: [...document.querySelectorAll('#miCriteriaPick input:checked')].map(i => parseInt(i.value, 10)) };
            if ($('miPlaybookGroup') && !$('miPlaybookGroup').hidden) body.playbook_id = parseInt($('miPlaybook').value, 10) || 0;
            if (d.suggestion) body.suggestion_id = d.suggestion.id;   // stage 6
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

    // ---- Stage 3: communication ----
    const AUDS = ['status', 'people', 'stakeholders', 'channel'];
    const minsUntil = s => ((window.parseUTCDate ? window.parseUTCDate(s) : new Date(s)) - new Date()) / 60000;
    const fmtMins = mins => {
        let m = Math.max(0, Math.round(mins));
        const d = Math.floor(m / 1440); m -= d * 1440;
        const h = Math.floor(m / 60); m -= h * 60;
        return d ? T('duration.dh', { d, h }) : h ? T('duration.hm', { h, m }) : T('duration.m', { m });
    };
    const minutesLabel = n => n > 0 ? T('comms.every_n', { n }) : T('comms.every_none');
    /** The due / overdue banner and the card's line - redrawn every minute by the clock below. */
    function drawDue() {
        const c = mi && mi.comms, el = $('miDueBanner');
        if (!el) return;
        if (!c || !c.next_due || mi.status !== 'active') { el.hidden = true; return; }
        const left = minsUntil(c.next_due), late = left <= 0;
        el.hidden = false;
        el.className = 'mi-due' + (late ? ' mi-due-late' : '');
        el.textContent = late ? T('comms.banner_overdue', { time: fmtMins(-left) }) : T('comms.banner_due', { time: fmtMins(left) });
        const line = $('miDueLine');
        if (line) { line.className = late ? 'mi-missing' : 'mi-dim'; line.textContent = late ? T('comms.overdue', { time: fmtMins(-left) }) : T('comms.due_in', { time: fmtMins(left) }); }
    }
    function drawComms() {
        const c = mi.comms, run = mi.can_run;
        if (!c) { $('miComms').innerHTML = `<p class="mi-dim">${esc(T('comms.not_ready'))}</p>`; $('miSendBtn').hidden = true; drawDue(); return; }
        $('miSendBtn').hidden = !c.can_send;
        const interval = run
            ? `<select id="miCadence" aria-label="${esc(T('comms.interval'))}">
                 <option value="">${esc(T('comms.every_default', { label: minutesLabel(c.default_minutes) }))}</option>
                 ${c.choices.map(n => `<option value="${n}"${c.every_own === n ? ' selected' : ''}>${esc(minutesLabel(n))}</option>`).join('')}</select>`
            : esc(minutesLabel(c.every_minutes));
        const st = c.status_incident;
        const statusOut = st ? (st.gone ? `<span class="mi-dim">${esc(T('comms.status_gone'))}</span>`
                : `<a class="mi-name" href="${BASE}service-status/">${esc(st.title)}</a> <span class="mi-dim">${esc(st.status || '')}</span>`)
            : `<span class="mi-dim">${esc(T('comms.status_none'))}</span>`;
        const statusBtns = run && c.can_status ? (st ? `<button type="button" class="mi-link" data-comms="unlink_status">${esc(T('comms.status_unlink'))}</button>`
            : `<button type="button" class="btn btn-secondary btn-sm" data-comms="new_status">${esc(T('comms.status_new'))}</button>
               <button type="button" class="btn btn-secondary btn-sm" data-comms="link_status">${esc(T('comms.status_link'))}</button>`) : '';
        const ch = c.channel;
        const chOut = ch ? (ch.gone ? `<span class="mi-dim">${esc(T('comms.channel_gone'))}</span>`
                : (ch.can_open ? `<a class="mi-name" href="${BASE}war-room/?channel=${ch.id}">${esc(ch.name)}</a>` : esc(ch.name)) + (ch.archived ? ` <span class="mi-dim">${esc(T('comms.channel_archived'))}</span>` : ''))
            : `<span class="mi-dim">${esc(T('comms.channel_none'))}</span>`;
        const chBtns = run && c.can_channel ? (ch ? `<button type="button" class="mi-link" data-comms="unlink_channel">${esc(T('comms.channel_unlink'))}</button>`
            : `<button type="button" class="btn btn-secondary btn-sm" data-comms="new_channel">${esc(T('comms.channel_new'))}</button>
               <button type="button" class="btn btn-secondary btn-sm" data-comms="link_channel">${esc(T('comms.channel_link'))}</button>`) : '';
        const stake = c.stakeholders.length ? esc(T('comms.stakeholders_n', { n: c.stakeholders.length })) + `<span class="mi-sub">${esc(c.stakeholders.join(', '))}</span>`
            : `<span class="mi-dim">${esc(T('comms.stakeholders_none'))}</span>`;
        $('miComms').innerHTML = `
            ${mi.status === 'active' && !st && run && c.can_status ? `<p class="mi-note mi-comms-prompt">${esc(T('comms.status_prompt'))}</p>` : ''}
            <div class="mi-comms-row"><div class="mi-label">${esc(T('comms.interval'))}</div><div>${interval}</div>
                ${mi.status === 'active' && c.next_due ? '<div id="miDueLine"></div>' : ''}</div>
            <div class="mi-comms-row"><div class="mi-label">${esc(T('comms.last'))}</div><div>${c.last_sent ? esc(when(c.last_sent)) : `<span class="mi-dim">${esc(T('comms.never'))}</span>`}</div></div>
            <div class="mi-comms-row"><div class="mi-label">${esc(T('comms.status'))}</div><div>${statusOut}</div><div class="mi-comms-btns">${statusBtns}</div></div>
            <div class="mi-comms-row"><div class="mi-label">${esc(T('comms.channel'))}</div><div>${chOut}</div><div class="mi-comms-btns">${chBtns}</div></div>
            <div class="mi-comms-row"><div class="mi-label">${esc(T('comms.stakeholders'))}</div><div>${stake}</div>
                ${run ? `<div class="mi-comms-btns"><button type="button" class="mi-link" data-comms="stakeholders">${esc(T('view.edit'))}</button></div>` : ''}</div>`;
        if ($('miCadence')) $('miCadence').addEventListener('change', async e => {
            const r = await post({ action: 'set_cadence', id: mi.id, minutes: e.target.value === '' ? null : parseInt(e.target.value, 10) });
            if (!r.success) toast(r.error, 'error'); else toast(T('view.saved'));
            view();
        });
        drawDue();
    }

    /** The Update dialog. `only` preticks one audience (the children card's Update everyone). */
    function sendDialog(only) {
        const c = mi.comms;
        const openKids = kids.children.filter(k => !k.is_closed).length;
        const can = {
            status: c.status_incident && !c.status_incident.gone ? T('comms.aud_status_hint', { title: c.status_incident.title }) : null,
            people: openKids ? T('comms.aud_people_hint', { n: openKids }) : null,
            stakeholders: c.stakeholders.length ? T('comms.aud_stakeholders_hint', { n: c.stakeholders.length }) : null,
            channel: c.channel && !c.channel.gone ? T('comms.aud_channel_hint', { name: c.channel.name }) : null,
        };
        const none = { status: 'aud_status_none', people: 'aud_people_none', stakeholders: 'aud_stakeholders_none', channel: 'aud_channel_none' };
        $('msText').value = '';
        $('msAudiences').innerHTML = AUDS.map(a => `<div class="mi-aud${can[a] ? '' : ' mi-aud-off'}">
                <label class="mi-check"><input type="checkbox" data-aud="${a}"${can[a] ? '' : ' disabled'}${can[a] && (only ? only === a : true) ? ' checked' : ''}>
                    <span><strong>${esc(T('comms.aud_' + a))}</strong><span class="mi-sub">${esc(can[a] || T('comms.' + none[a]))}</span></span></label>
                ${can[a] ? `<button type="button" class="mi-link" data-own="${a}">${esc(T('comms.own_wording'))}</button>
                <div class="form-group mi-own-wrap"><textarea class="mi-own" data-own-text="${a}" rows="3" maxlength="5000" hidden placeholder="${esc(T('comms.own_wording_ph'))}" aria-label="${esc(T('comms.own_wording'))}"></textarea></div>` : ''}</div>`).join('');
        openModal('miSendModal');
        setTimeout(() => $('msText').focus(), 50);
    }

    async function commsAction(what) {
        if (what === 'unlink_status' || what === 'unlink_channel') {
            const q = T(what === 'unlink_status' ? 'comms.status_unlink_confirm' : 'comms.channel_unlink_confirm');
            if (!(typeof window.showConfirm === 'function' ? await window.showConfirm(q) : window.confirm(q))) return;
            const r = await post({ action: what, id: mi.id });
            if (!r.success) toast(r.error, 'error');
            view();
        } else if (what === 'new_channel') {
            const q = T('comms.channel_new_confirm');
            if (!(typeof window.showConfirm === 'function' ? await window.showConfirm(q) : window.confirm(q))) return;
            const r = await post({ action: 'open_channel', id: mi.id });
            if (!r.success) toast(r.error, 'error'); else toast(T('view.saved'));
            view();
        } else if (what === 'new_status') {
            const d = await get('action=status_choices');
            if (!d.success) { toast(d.error, 'error'); return; }
            statusChoices = d;
            $('ssTitle').value = mi.ticket ? mi.ticket.subject : '';
            $('ssMessage').value = mi.summary || '';
            $('ssServices').innerHTML = '';
            addServiceRow();
            openModal('miStatusModal');
        } else if (what === 'link_status' || what === 'link_channel') {
            const st = what === 'link_status';
            const d = await get(st ? 'action=status_choices' : 'action=channel_choices');
            if (!d.success) { toast(d.error, 'error'); return; }
            const rows = st ? d.open.map(i => [i.id, i.title + (i.status ? ' (' + i.status + ')' : '')]) : d.channels.map(c => [c.id, c.name]);
            pickWhat = what;
            $('mpTitle').textContent = T(st ? 'comms.status_link_title' : 'comms.channel_link_title');
            $('mpHint').textContent = T(rows.length ? (st ? 'comms.status_link_hint' : 'comms.channel_link_hint') : (st ? 'comms.status_link_none' : 'comms.channel_link_none'));
            $('mpSelect').innerHTML = rows.map(([id, name]) => `<option value="${id}">${esc(name)}</option>`).join('');
            $('mpSelect').hidden = !rows.length;
            $('mpSave').disabled = !rows.length;
            openModal('miPickModal');
        } else if (what === 'stakeholders') {
            $('mshEmails').value = mi.comms.stakeholders.join('\n');
            openModal('miStakeModal');
            setTimeout(() => $('mshEmails').focus(), 50);
        }
    }
    let statusChoices = null, pickWhat = '';
    function addServiceRow() {
        const d = statusChoices;
        if (!d) return;
        const row = document.createElement('div');
        row.className = 'mi-svc-row';
        row.innerHTML = `<select class="ss-svc" aria-label="${esc(T('comms.status_services'))}">${d.services.map(s => `<option value="${s.id}">${esc(s.name)}</option>`).join('')}</select>
            <select class="ss-lvl" aria-label="${esc(T('comms.status_services'))}">${d.impact_levels.map(l => `<option value="${l.id}">${esc(l.name)}</option>`).join('')}</select>
            <button type="button" class="mi-link ss-del">${esc(T('comms.status_remove_service'))}</button>`;
        row.querySelector('.ss-del').addEventListener('click', () => row.remove());
        $('ssServices').appendChild(row);
    }

    function wireComms() {
        $('miSendBtn').addEventListener('click', () => sendDialog(null));
        $('miComms').addEventListener('click', e => { const b = e.target.closest('[data-comms]'); if (b) commsAction(b.dataset.comms); });
        $('msAudiences').addEventListener('click', e => {
            const b = e.target.closest('[data-own]');
            if (!b) return;
            const ta = document.querySelector(`[data-own-text="${b.dataset.own}"]`);
            ta.hidden = !ta.hidden;
            if (!ta.hidden) ta.focus();
        });
        $('msSend').addEventListener('click', async () => {
            const audiences = Array.from(document.querySelectorAll('#msAudiences input[data-aud]:checked')).map(i => i.dataset.aud);
            const wording = {};
            document.querySelectorAll('#msAudiences [data-own-text]').forEach(t => { if (!t.hidden && t.value.trim() && audiences.includes(t.dataset.ownText)) wording[t.dataset.ownText] = t.value; });
            const btn = $('msSend');
            btn.disabled = true;
            const r = await post({ action: 'send_update', id: mi.id, message: $('msText').value, audiences, wording });
            btn.disabled = false;
            if (!r.success) { toast(r.error, 'error'); return; }
            closeModal('miSendModal');
            const failed = Object.keys(r.results).filter(a => r.results[a].error);
            if (failed.length) toast(T('comms.sent_partly', { list: failed.map(a => T('comms.aud_' + a) + ': ' + r.results[a].error).join('; ') }), 'warning');
            else toast(T('comms.sent'));
            view();
        });
        $('ssAddService').addEventListener('click', addServiceRow);
        $('ssSave').addEventListener('click', async () => {
            const services = Array.from(document.querySelectorAll('#ssServices .mi-svc-row')).map(r => ({
                service_id: parseInt(r.querySelector('.ss-svc').value, 10), impact_level_id: parseInt(r.querySelector('.ss-lvl').value, 10) }));
            const r = await post({ action: 'open_status', id: mi.id, title: $('ssTitle').value, services, message: $('ssMessage').value });
            if (!r.success) { toast(r.error, 'error'); return; }
            closeModal('miStatusModal'); toast(T('view.saved')); view();
        });
        $('mpSave').addEventListener('click', async () => {
            const v = parseInt($('mpSelect').value, 10);
            if (!v) return;
            const body = pickWhat === 'link_status' ? { action: 'link_status', id: mi.id, status_incident_id: v } : { action: 'link_channel', id: mi.id, channel_id: v };
            const r = await post(body);
            if (!r.success) { toast(r.error, 'error'); return; }
            closeModal('miPickModal'); toast(T('view.saved')); view();
        });
        $('mshSave').addEventListener('click', async () => {
            const r = await post({ action: 'set_stakeholders', id: mi.id, emails: $('mshEmails').value });
            if (!r.success) { toast(r.error, 'error'); return; }
            closeModal('miStakeModal'); toast(T('view.saved')); view();
        });
    }

    // ---- Stage 4: the post-incident review ----
    let reviewAnalysts = null;
    async function drawReview() {
        const card = $('miReviewCard'), rv = mi.review;
        if (!rv) {
            const offer = mi.can_start_review && mi.review_mode === 'optional';
            card.hidden = !offer;
            if (offer) $('miReview').innerHTML = `<p class="mi-dim">${esc(T('review.start_hint'))}</p>
                <button type="button" class="btn btn-primary" id="mrStart">${esc(T('review.start'))}</button>`;
            return;
        }
        card.hidden = false;
        if (rv.can_edit && !reviewAnalysts) {
            const f = await get('action=declare_form');
            reviewAnalysts = f.success ? f.analysts : [];
        }
        const ed = rv.can_edit, people = reviewAnalysts || [];
        const f = rv.facts;
        const fact = (k, v) => `<div class="mi-fact"><span class="mi-dim">${esc(T('review.' + k))}</span><strong>${esc(v)}</strong></div>`;
        const state = rv.status === 'completed'
            ? `<span class="mi-pill mi-pill-resolved">${esc(T('review.status_completed'))}</span>`
            : `<span class="mi-pill mi-pill-active">${esc(T('review.status_open'))}</span>`;
        const owner = ed ? `<select id="mrOwner" aria-label="${esc(T('review.owner'))}">${people.map(a => `<option value="${a.id}"${rv.owner && rv.owner.id === a.id ? ' selected' : ''}>${esc(a.name)}</option>`).join('')}</select>`
            : esc(rv.owner ? rv.owner.name : '-');
        const due = ed ? `<input type="date" id="mrDue" value="${esc(rv.due_date || '')}" aria-label="${esc(T('review.due'))}">` : esc(day(rv.due_date) || '-');
        const answers = rv.answers.map(a => `<div class="mi-review-q"><label class="mi-label" for="mrA${a.id}">${esc(a.question)}</label>
                ${a.hint ? `<div class="mi-sub">${esc(a.hint)}</div>` : ''}
                ${ed ? `<textarea id="mrA${a.id}" data-answer="${a.id}" rows="3" maxlength="20000" placeholder="${esc(T('review.answer_ph'))}">${esc(a.answer || '')}</textarea>`
                     : `<div class="mi-text">${a.answer ? esc(a.answer) : '<span class="mi-dim">-</span>'}</div>`}</div>`).join('');
        const known = rv.root_cause_known;
        const radio = (v, k) => `<label class="mi-check"><input type="radio" name="mrKnown" value="${v}"${(known === null ? '' : known ? '1' : '0') === v ? ' checked' : ''}${ed ? '' : ' disabled'}> ${esc(T('review.' + k))}</label>`;
        const pr = rv.problem;
        const problem = pr ? (pr.gone ? `<span class="mi-dim">${esc(T('review.problem_gone'))}</span>`
                : `<a class="mi-name" href="${BASE}problem-management/?problem_id=${pr.id}">${esc(pr.reference)}</a> ${esc(pr.title)} <span class="mi-dim">${esc(pr.status || '')}</span>`)
            : (ed && rv.can_problems ? `<p class="mi-dim">${esc(T('review.root_problem_hint'))}</p><button type="button" class="btn btn-secondary btn-sm" id="mrProblem">${esc(T('review.problem_new'))}</button>` : '');
        const actions = rv.actions.length ? '<table class="mi-table mi-children"><tbody>' + rv.actions.map(a => a.gone
                ? `<tr><td colspan="4" class="mi-dim">${esc(T('review.action_gone'))}</td></tr>`
                : `<tr><td><a class="mi-name" href="${BASE}tasks/?task=${a.task_id}">${esc(a.title)}</a></td><td class="mi-dim">${esc(a.assignee || T('review.action_nobody'))}</td>
                   <td class="mi-dim">${esc(day(a.due_date))}</td><td class="mi-dim">${esc(a.status || '')}</td></tr>`).join('') + '</tbody></table>'
            : `<div class="mi-dim">${esc(T('review.no_actions'))}</div>`;
        const addAction = ed && rv.can_tasks ? `<div class="mi-review-add">
                <input type="text" id="mrActTitle" maxlength="255" autocomplete="off" placeholder="${esc(T('review.action_title_ph'))}" aria-label="${esc(T('review.action_title_ph'))}">
                <select id="mrActWho" aria-label="${esc(T('review.action_who'))}"><option value="">${esc(T('review.action_nobody'))}</option>${people.map(a => `<option value="${a.id}">${esc(a.name)}</option>`).join('')}</select>
                <input type="date" id="mrActBy" aria-label="${esc(T('review.action_by'))}">
                <button type="button" class="btn btn-secondary" id="mrActAdd">${esc(T('review.action_add'))}</button></div>` : '';
        $('miReview').innerHTML = `
            <div class="mi-review-head">${state}
                ${rv.overdue ? `<span class="mi-missing">${esc(T('review.overdue', { date: day(rv.due_date) }))}</span>` : ''}
                ${rv.status === 'completed' ? `<span class="mi-dim">${esc(T('review.completed_by', { name: rv.completed_by_name || '-', when: when(rv.completed_datetime) }))}</span>` : ''}</div>
            <div class="mi-grid">
                <div class="form-group"><div class="mi-label">${esc(T('review.owner'))}</div>${owner}</div>
                <div class="form-group"><div class="mi-label">${esc(T('review.due'))}</div>${due}</div>
            </div>
            <h3>${esc(T('review.facts'))}</h3>
            <div class="mi-facts">${fact('fact_declared', when(f.declared))}${fact('fact_resolved', when(f.resolved))}
                ${fact('fact_lasted', f.minutes === null ? '-' : duration(f.declared, f.resolved))}${fact('fact_updates', String(f.updates_sent))}
                ${fact('fact_late', String(f.late_reminders))}${fact('fact_children', String(f.children))}</div>
            <h3>${esc(T('review.questions'))}</h3>${answers}
            <h3>${esc(T('review.root'))}</h3>
            <div class="mi-review-root">${radio('1', 'root_known')}${radio('0', 'root_not_known')}${radio('', 'root_undecided')}</div>
            <div id="mrRootKnown"${known === true || (ed && known !== false) ? '' : ' hidden'}>${ed ? `<textarea id="mrRoot" rows="3" maxlength="20000" placeholder="${esc(T('review.root_ph'))}" aria-label="${esc(T('review.root'))}">${esc(rv.root_cause || '')}</textarea>` : `<div class="mi-text">${esc(rv.root_cause || '')}</div>`}</div>
            <div id="mrRootUnknown"${known === false ? '' : ' hidden'}>${problem}</div>
            <h3>${esc(T('review.actions'))}</h3><p class="mi-dim">${esc(T('review.actions_hint'))}</p>${actions}${addAction}
            ${ed ? `<div class="mi-actions"><button type="button" class="btn btn-primary" id="mrSave">${esc(window.t('common.save'))}</button>
                <button type="button" class="btn btn-secondary" id="mrComplete">${esc(T('review.complete'))}</button></div>` : ''}`;
        if (pr && !pr.gone) $('mrRootUnknown').hidden = false;
        document.querySelectorAll('input[name=mrKnown]').forEach(r => r.addEventListener('change', () => {
            const v = document.querySelector('input[name=mrKnown]:checked').value;
            $('mrRootKnown').hidden = v === '0';
            $('mrRootUnknown').hidden = v !== '0';
        }));
    }
    function reviewBody() {
        const answers = {};
        document.querySelectorAll('#miReview [data-answer]').forEach(t => { answers[t.dataset.answer] = t.value; });
        const k = document.querySelector('input[name=mrKnown]:checked');
        const body = { action: 'save_review', id: mi.id, answers, root_cause_known: !k || k.value === '' ? null : k.value === '1' };
        if ($('mrRoot')) body.root_cause = $('mrRoot').value;
        if ($('mrOwner') && $('mrOwner').value) body.owner_analyst_id = parseInt($('mrOwner').value, 10);
        if ($('mrDue') && $('mrDue').value) body.due_date = $('mrDue').value;
        return body;
    }
    function wireReview() {
        $('miReview').addEventListener('click', async e => {
            const id = e.target.id;
            if (id === 'mrStart') {
                const r = await post({ action: 'start_review', id: mi.id });
                if (!r.success) { toast(r.error, 'error'); return; }
                view();
            } else if (id === 'mrSave') {
                const r = await post(reviewBody());
                if (!r.success) { toast(r.error, 'error'); return; }
                toast(T('review.saved')); view();
            } else if (id === 'mrComplete') {
                const q = T('review.complete_confirm');
                if (!(typeof window.showConfirm === 'function' ? await window.showConfirm(q) : window.confirm(q))) return;
                const s = await post(reviewBody());   // what is on the screen is saved first
                if (!s.success) { toast(s.error, 'error'); return; }
                const r = await post({ action: 'complete_review', id: mi.id });
                if (!r.success) { toast(r.error, 'error'); view(); return; }
                toast(T('review.completed')); view();
            } else if (id === 'mrProblem') {
                const s = await post(reviewBody());
                if (!s.success) { toast(s.error, 'error'); return; }
                const r = await post({ action: 'review_problem', id: mi.id });
                if (!r.success) { toast(r.error, 'error'); return; }
                view();
            } else if (id === 'mrActAdd') {
                const title = $('mrActTitle').value.trim();
                if (!title) { $('mrActTitle').focus(); return; }
                const s = await post(reviewBody());   // keep what was typed above
                if (!s.success) { toast(s.error, 'error'); return; }
                const r = await post({ action: 'review_action', id: mi.id, title, assigned_analyst_id: parseInt($('mrActWho').value, 10) || 0, due_date: $('mrActBy').value });
                if (!r.success) { toast(r.error, 'error'); return; }
                view();
            }
        });
    }

    // ---- Stage 5: the playbook and its stages ----
    function drawStage() {
        const card = $('miStageCard'), sf = mi.stage;
        if (!sf) { card.hidden = true; return; }
        card.hidden = false;
        $('miPbName').textContent = sf.playbook.name;
        if (!sf.stages.length || !sf.current) {
            $('miStage').innerHTML = `<p class="mi-dim">${esc(T('playbook.no_stages'))}</p>`;
            $('miNextStage').hidden = true;
            return;
        }
        const now = sf.current, run = sf.can_move;
        const strip = '<ol class="mi-stages">' + sf.stages.map((s, i) => `<li class="${i < sf.index ? 'done' : i === sf.index ? 'now' : ''}">${esc(s.name)}</li>`).join('') + '</ol>';
        const items = now.items.length ? '<ul class="mi-checklist">' + now.items.map(it => `<li><label class="mi-check">
                <input type="checkbox" data-item="${it.id}"${it.done ? ' checked' : ''}${run ? '' : ' disabled'}>
                <span>${esc(it.item)}${it.done ? `<span class="mi-sub">${esc(T('playbook.done_by', { name: it.done_by || '-', when: when(it.done_datetime) }))}</span>` : ''}</span></label></li>`).join('') + '</ul>'
            : '';
        $('miStage').innerHTML = strip + `<div class="mi-stage-now"><div><span class="mi-label">${esc(T('playbook.stage'))}: ${esc(now.name)}</span>
                ${sf.since ? `<span class="mi-dim"> ${esc(T('playbook.since', { time: when(sf.since) }))}</span>` : ''}</div>
                ${now.description ? `<div class="mi-dim">${esc(now.description)}</div>` : ''}</div>`
            + (items ? `<h3>${esc(T('playbook.checklist'))}</h3>${items}` : '')
            + (!sf.next && mi.status === 'active' ? `<p class="mi-dim">${esc(T('playbook.last_stage'))}</p>` : '');
        $('miNextStage').hidden = !(run && sf.next);
        if (sf.next) $('miNextStage').title = sf.next;
    }
    function wireStage() {
        $('miStage').addEventListener('change', async e => {
            const box = e.target.closest('[data-item]');
            if (!box) return;
            const r = await post({ action: 'check_item', id: mi.id, item_id: parseInt(box.dataset.item, 10), done: box.checked });
            if (!r.success) { toast(r.error, 'error'); box.checked = !box.checked; return; }
            view();
        });
        $('miNextStage').addEventListener('click', async () => {
            const sf = mi.stage, next = sf.stages[sf.index + 1];
            if (!next) return;
            const open = sf.current.items.filter(i => !i.done).length;
            if (open) {
                const q = T('playbook.move_confirm', { n: open, stage: next.name });
                if (!(typeof window.showConfirm === 'function' ? await window.showConfirm(q) : window.confirm(q))) return;
            }
            const r = await post({ action: 'move_stage', id: mi.id, stage_id: next.id });
            if (!r.success) { toast(r.error, 'error'); return; }
            toast(T('playbook.moved', { stage: next.name }));
            view();
        });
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
        drawComms();
        drawReview();
        drawStage();
    }

    function wireView() {
        wireComms();
        wireReview();
        wireStage();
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
            // Stage 3: offer to resolve the linked Service Status incident too (ticked).
            const sti = mi.comms && mi.comms.status_incident;
            const showStatus = h === 'resolved' && sti && !sti.gone && !sti.is_resolved && mi.comms.can_status;
            $('mcStatusRow').hidden = !showStatus;
            $('mcStatus').checked = true;
            if (showStatus) $('mcStatusLabel').textContent = T('comms.resolve_status', { title: sti.title });
            // GH #653 (@Dr4inder): Resolve offers Service restored on the ticket - now, editable,
            // or unticked to skip. Not on Stand down, and not when a restoration is already recorded
            // (service_offer is null then).
            const offer = h === 'resolved' && mi.ticket && mi.service_offer;
            $('mcRestoredRow').hidden = !offer;
            $('mcRestored').checked = true;
            if (offer) {
                $('mcRestoredLabel').textContent = T('view.record_restored', { number: mi.ticket.number });
                $('mcRestoredAt').value = window.nowForInput ? window.nowForInput() : '';
            }
            // Stage 4: the review - started by itself when required (said so), offered when optional.
            $('mcReviewRow').hidden = !(h === 'resolved' && mi.review_mode === 'optional');
            $('mcReview').checked = false;
            $('mcReviewRequired').hidden = !(h === 'resolved' && mi.review_mode === 'required');
            $('mcReviewRequired').textContent = T('review.resolve_required', { n: mi.review_due_days || 5 });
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
        // Stage 3: Update everyone is the Update dialog with People affected ticked (stage 2's own dialog until Database Verification).
        $('miMessageBtn').addEventListener('click', () => {
            if (mi.comms) { sendDialog('people'); return; }
            $('mmText').value = ''; openModal('miMessageModal'); setTimeout(() => $('mmText').focus(), 50);
        });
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
            if (!$('mcStatusRow').hidden) body.resolve_status = $('mcStatus').checked;
            if (!$('mcReviewRow').hidden) body.start_review = $('mcReview').checked;
            const r = await post(body);
            if (!r.success) { toast(r.error, 'error'); return; }
            // GH #653: then the ticket's Service restored, through the ticket's own endpoint and rules.
            // A refusal is said, never silent - the incident itself is resolved either way.
            if (!$('mcRestoredRow').hidden && $('mcRestored').checked && $('mcRestoredAt').value && window.inputToUTC) {
                try {
                    const s = await fetch('../api/tickets/save_service_interruption.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ ticket_id: mi.ticket.id, interval_id: mi.service_offer.interval_id, milestone: 'restored',
                                               value: window.inputToUTC($('mcRestoredAt').value), tz: window.USER_TIMEZONE || '', note: '', reason: '' }) }).then(x => x.json());
                    if (!s.success) toast(T('view.record_restored_failed', { message: s.error || '' }), 'error');
                } catch (e) { toast(T('view.record_restored_failed', { message: e.message || '' }), 'error'); }
            }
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
        if (window.MI_ID) { wireView(); view(); setInterval(() => { if (mi && mi.status === 'active' && !document.querySelector('.modal.active')) { $('miClock').textContent = T('view.running', { time: duration(mi.declared_datetime) }); drawDue(); } }, 60000); }
        else declareForm();
    }
})();
