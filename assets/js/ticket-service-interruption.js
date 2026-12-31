/**
 * Service interruption on a ticket's Time and SLA section (GH #653, from @Dr4inder's design).
 *
 * WHAT: when the impact started, when service was restored and when the technical work was
 * done - per interruption, a recurrence being another one - with who recorded each, when,
 * in which zone and why it was corrected. Shown in both layouts (the workspace's Time tab
 * and the classic reading pane), only for a ticket whose type records it or that already
 * holds an interruption (email.service_interruption from get_email_detail.php).
 *
 * Every rule lives in the service (includes/services/ticket_service_interruption.php): this
 * file shows what it answers and sends what was typed. Times are typed in the analyst's own
 * zone (utcToInput / inputToUTC, tz.js) and stored in UTC.
 *
 * TRAP: recording a time changes nothing else - no status, no closure, no notice, no
 * Service Status post. Do not "helpfully" close the ticket at Service restored.
 *
 * @wiki Service-Restoration-Times-Developer-Guide
 */
window.TicketServiceInterruption = (function () {
    'use strict';

    const M = ['impact_started', 'restored', 'technical_done'];
    let ticketId = 0, data = null, email = null, editing = null, busy = false, error = '';

    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
    const T = (key, args) => (typeof t === 'function' ? t('tickets.service_interruption.' + key, args) : key);
    const host = () => document.getElementById('serviceInterruptionContainer');
    const zone = () => window.USER_TIMEZONE || (Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC');
    const when = v => (v ? (window.fmtDateTime ? window.fmtDateTime(v) : v) : '');
    const mins = m => (typeof auditMinutes === 'function' ? auditMinutes(m) : m + ' min');
    const api = (window.API_BASE || '../api/tickets/');

    /** Called by displayEmail() after every render. Loads only when there is something to show. */
    async function load(ticket) {
        const el = host();
        email = ticket;
        const id = Number(ticket && ticket.ticket_id);
        if (id !== ticketId) { editing = null; error = ''; }
        ticketId = id;
        data = null;
        const si = ticket && ticket.service_interruption;
        if (!el) return;
        if (!si || !(si.enabled || si.count > 0)) { el.innerHTML = ''; el.hidden = true; return; }
        el.hidden = false;
        try {
            const res = await fetch(api + 'get_service_interruption.php?ticket_id=' + id);
            const d = await res.json();
            if (id !== ticketId) return;
            if (!d.success) throw new Error(d.error || '');
            data = d;
        } catch (e) {
            if (id !== ticketId) return;
            el.innerHTML = `<div class="tsi"><p class="tsi-failed">${esc(T('load_failed'))}</p></div>`;
            return;
        }
        render();
    }

    function total(s) {
        if (!s || s.impact_minutes === null || s.impact_minutes === undefined) return '';
        return s.count > 1 ? T('total', {time: mins(s.impact_minutes), n: s.count}) : T('total_one', {time: mins(s.impact_minutes)});
    }

    function render() {
        const el = host();
        if (!el || !data) return;
        const ivs = data.intervals || [];
        const per = new Map(((data.summary || {}).intervals || []).map(p => [p.id, p]));
        const opened = data.ticket && data.ticket.created;
        // No interruption yet: an unsaved first one, so the first Record creates it.
        const list = ivs.length ? ivs : [{id: 0, seq: 1, milestones: {}}];
        const drafting = editing && editing.interval === 'new';
        const blocks = list.map(iv => block(iv, per.get(iv.id), opened)).join('')
            + (drafting ? block({id: 'new', seq: (ivs.length ? ivs[ivs.length - 1].seq + 1 : 1), milestones: {}}, null, opened) : '');
        const s = data.summary || {};
        const head = total(s);
        const lastOpen = ivs.length && !(ivs[ivs.length - 1].milestones.restored || {}).utc;
        el.innerHTML = `<section class="tsi" aria-labelledby="tsiTitle">
            <div class="tsi-head"><h3 id="tsiTitle">${esc(T('title'))}</h3>
                <span class="tsi-total">${esc(head)}${s.incomplete && ivs.length ? ` <span class="tsi-incomplete">${esc(T('incomplete'))}</span>` : ''}</span></div>
            ${error ? `<p class="tsi-error" role="alert">${esc(error)}</p>` : ''}
            ${blocks}
            <div class="tsi-foot">
                ${ivs.length && !lastOpen && !drafting ? `<button type="button" class="tsi-btn" data-add>+ ${esc(T('add'))}</button>` : ''}
                ${(data.history || []).length ? historyHtml() : ''}
            </div>
            <p class="tsi-apart">${esc(T('apart', {opened: when(opened), closed: data.ticket && data.ticket.closed ? when(data.ticket.closed) : T('not_closed')}))}</p>
        </section>`;
        const f = el.querySelector('.tsi-form input[type="datetime-local"]');
        if (f) f.focus();
    }

    function block(iv, p, opened) {
        const key = String(iv.id || 0);
        const facts = [];
        if (p && p.impact_minutes !== null) facts.push(T('impact', {time: mins(p.impact_minutes)}));
        if (p && p.technical_minutes !== null) facts.push(T('technical', {time: mins(p.technical_minutes)}));
        if (p && p.open && (iv.milestones.impact_started || {}).utc) facts.push(T('still_open'));
        const rows = M.map(m => row(iv, key, m, opened)).join('');
        return `<div class="tsi-iv" data-iv="${esc(key)}">
            <div class="tsi-iv-head"><span class="tsi-iv-title">${esc(T('interval', {n: iv.seq}))}</span><span class="tsi-meta">${esc(facts.join(' · '))}</span></div>
            <dl class="tsi-rows">${rows}</dl></div>`;
    }

    function row(iv, key, m, opened) {
        const ms = iv.milestones[m] || {};
        const isEditing = editing && editing.interval === key && editing.milestone === m;
        let value;
        if (isEditing) {
            value = form(ms);
        } else if (ms.utc) {
            const before = m === 'impact_started' && opened && window.parseUTCDate && window.parseUTCDate(ms.utc) < window.parseUTCDate(opened);
            const zoneNote = ms.tz && ms.tz !== zone() ? ` (${ms.tz})` : '';
            value = `<span class="tsi-when">${esc(when(ms.utc))}${esc(zoneNote)}</span>`
                + (before ? ` <span class="tsi-tag">${esc(T('before_ticket'))}</span>` : '')
                + `<span class="tsi-by">${esc(T('recorded_by', {when: when(ms.recorded), name: ms.by_name || T('unknown')}))}</span>`
                + (ms.note ? `<span class="tsi-note">${esc(ms.note)}</span>` : '');
        } else {
            value = `<span class="tsi-unset">${esc(T('not_recorded'))}</span>`;
        }
        const btn = isEditing || busy ? '' : `<button type="button" class="tsi-btn" data-edit="${esc(key)}:${m}">${esc(ms.utc ? T('edit') : T('record'))}</button>`;
        return `<div class="tsi-row"><dt>${esc(T(m))}</dt><dd>${value}</dd><dd class="tsi-act">${btn}</dd></div>`;
    }

    function form(ms) {
        const correcting = !!ms.utc;
        return `<form class="tsi-form" data-form>
            <label>${esc(T('when_label', {zone: zone()}))}<input type="datetime-local" name="when" value="${esc(ms.utc && window.utcToInput ? window.utcToInput(ms.utc) : '')}"></label>
            <button type="button" class="tsi-btn" data-now>${esc(T('now'))}</button>
            <label>${esc(T('note_label'))}<input type="text" name="note" maxlength="500" autocomplete="off" value="${esc(ms.note || '')}"></label>
            ${correcting ? `<label>${esc(T('reason_label'))}<input type="text" name="reason" maxlength="500" autocomplete="off"></label>` : ''}
            <div class="tsi-form-act">
                <button type="submit" class="tsi-btn tsi-primary">${esc(T('save'))}</button>
                ${correcting ? `<button type="button" class="tsi-btn" data-clear>${esc(T('clear'))}</button>` : ''}
                <button type="button" class="tsi-btn" data-cancel>${esc(T('cancel'))}</button>
            </div></form>`;
    }

    function historyHtml() {
        const name = m => T(m.milestone);
        const seqOf = new Map((data.intervals || []).map(iv => [iv.id, iv.seq]));
        const items = (data.history || []).slice().reverse().map(h => {
            const z = h.tz && h.tz !== zone() ? ` (${h.tz})` : '';
            const text = !h.old_utc && h.new_utc ? T('history_set', {milestone: name(h), to: when(h.new_utc) + z})
                : h.old_utc && !h.new_utc ? T('history_cleared', {milestone: name(h), from: when(h.old_utc)})
                : h.old_utc !== h.new_utc ? T('history_changed', {milestone: name(h), from: when(h.old_utc), to: when(h.new_utc) + z})
                : T('history_note', {milestone: name(h)});
            return `<li><span class="tsi-h-what">${esc(T('interval', {n: seqOf.get(h.interval_id) || 1}))} · ${esc(text)}</span>
                <span class="tsi-by">${esc(T('history_by', {when: when(h.changed_datetime), name: h.by_name || T('unknown')}))}</span>
                ${h.reason ? `<span class="tsi-note">${esc(h.reason)}</span>` : ''}${h.new_note && h.new_note !== h.old_note ? `<span class="tsi-note">${esc(h.new_note)}</span>` : ''}</li>`;
        }).join('');
        return `<details class="tsi-history"><summary>${esc(T('history'))} <span class="tlg-count">${(data.history || []).length}</span></summary><ul>${items}</ul></details>`;
    }

    async function save(formEl, clear) {
        if (busy || !editing) return;
        const fd = new FormData(formEl);
        const local = String(fd.get('when') || '');
        const iv = editing.interval === 'new' || editing.interval === '0' ? null : Number(editing.interval);
        const body = {
            ticket_id: ticketId, interval_id: iv, milestone: editing.milestone,
            value: clear ? null : (local && window.inputToUTC ? window.inputToUTC(local) : null),
            tz: zone(), note: String(fd.get('note') || ''), reason: String(fd.get('reason') || ''),
        };
        if (!clear && !body.value) { error = T('errors.missing_time'); render(); return; }
        busy = true;
        const forTicket = ticketId;
        try {
            const res = await fetch(api + 'save_service_interruption.php', {method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify(body)});
            const d = await res.json();
            if (forTicket !== ticketId) return;
            if (!d.success) {
                const known = d.code && typeof t === 'function' ? t('tickets.service_interruption.errors.' + d.code) : '';
                error = known && known !== 'tickets.service_interruption.errors.' + d.code ? known : T('save_failed', {message: d.error || ''});
            } else {
                data = d; editing = null; error = '';
                // The Work tab's "Everything to do" reads the same summary (GH #654).
                if (email) {
                    const ivs = d.intervals || [];
                    email.service_interruption = Object.assign({}, d.summary, {enabled: d.enabled, latest: ivs.length ? ivs[ivs.length - 1].milestones : null});
                    window.TicketWorkTodo?.refresh?.();
                }
            }
        } catch (e) {
            error = T('save_failed', {message: e.message || ''});
        } finally {
            busy = false;
            if (forTicket === ticketId) render();
        }
    }

    // Delegated once on the document: the container is redrawn with every ticket.
    document.addEventListener('click', e => {
        const el = host();
        if (!el || !el.contains(e.target)) return;
        const ed = e.target.closest('[data-edit]');
        if (ed) { const [iv, m] = ed.dataset.edit.split(':'); editing = {interval: iv, milestone: m}; error = ''; render(); return; }
        if (e.target.closest('[data-add]')) { editing = {interval: 'new', milestone: 'impact_started'}; error = ''; render(); return; }
        if (e.target.closest('[data-cancel]')) { editing = null; error = ''; render(); return; }
        if (e.target.closest('[data-now]')) {
            const input = el.querySelector('.tsi-form input[name="when"]');
            if (input && window.nowForInput) input.value = window.nowForInput();
            return;
        }
        if (e.target.closest('[data-clear]')) { const f = e.target.closest('form'); if (f) save(f, true); }
    });
    document.addEventListener('submit', e => {
        const f = e.target.closest && e.target.closest('#serviceInterruptionContainer form[data-form]');
        if (!f) return;
        e.preventDefault();
        save(f, false);
    });
    document.addEventListener('keydown', e => {
        if (e.key === 'Escape' && editing && host() && host().contains(e.target)) { editing = null; error = ''; render(); }
    });

    return {load};
})();
