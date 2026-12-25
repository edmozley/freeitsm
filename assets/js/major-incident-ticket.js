/**
 * Major incidents on a ticket (wiki Major-Incidents-Design, stage 1). Loaded by tickets/index.php
 * only for analysts who can open the module (window.TICKETS_MI = {on, declare}).
 *
 *  - buildMajorIncidentButton(email): the toolbar's Declare button (inbox.js calls it while it
 *    draws the toolbar) - for someone allowed to declare. It opens Major incidents -> Declare for
 *    this ticket (view.php?new=1&ticket_id=N), the same form as declaring from the module.
 *  - loadTicketMajorIncident(ticketId): inbox.js calls it when a ticket opens. If the ticket is an
 *    ACTIVE major incident it draws the red banner above the toolbar (reference, how long, its
 *    manager, Open) and hides Declare. Stage 6: when a signal suggests this ticket may be a major
 *    incident, an amber banner says so, for someone allowed to declare, with Declare and Dismiss.
 *
 * TRAP: the ticket pane re-renders while the request is out - ticketReadGuard() (inbox.js) says
 * whether the answer still belongs to the ticket on screen; drawing without it put one ticket's
 * banner on another.
 *
 * @wiki Major-Incidents-Developer-Guide
 */
(function () {
    'use strict';
    const cfg = window.TICKETS_MI || { on: false, declare: false };
    const T = (k, p) => (typeof window.t === 'function' ? window.t('major-incidents.' + k, p) : k);
    const esc = s => { const d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;'); };

    window.buildMajorIncidentButton = function (email) {
        if (!cfg.on || !cfg.declare || !email || !email.ticket_id) return '';
        // A <button>, not an <a>: the toolbar's font and the More menu are styled for buttons (#394 lesson).
        return `<button type="button" class="action-btn pane-secondary" id="miDeclareTicketBtn" data-mi-declare="${esc(email.ticket_id)}" title="${esc(T('ticket.declare_tip'))}">
                <span class="action-btn-icon">🚨</span>
                <span>${esc(T('ticket.declare'))}</span>
            </button>`;
    };
    document.addEventListener('click', async e => {
        const b = e.target.closest('[data-mi-declare]');
        if (b) location.href = '../major-incidents/view.php?new=1&ticket_id=' + encodeURIComponent(b.dataset.miDeclare);
        // Stage 6: Dismiss on the suggestion banner.
        const x = e.target.closest('[data-mi-dismiss]');
        if (!x) return;
        const q = T('signals.dismiss_confirm');
        if (!(typeof window.showConfirm === 'function' ? await window.showConfirm(q) : window.confirm(q))) return;
        const r = await fetch('../api/major-incidents/incidents.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'dismiss_suggestion', suggestion_id: parseInt(x.dataset.miDismiss, 10) }) }).then(res => res.json()).catch(() => ({ success: false }));
        if (r.success) { const bn = x.closest('.mi-ticket-banner'); if (bn) bn.remove(); if (typeof window.showToast === 'function') window.showToast(T('signals.dismissed'), 'success'); }
        else if (typeof window.showToast === 'function') window.showToast(r.error || 'Error', 'error');
    });

    function since(utc) {
        const a = window.parseUTCDate ? window.parseUTCDate(utc) : new Date(utc);
        const m = Math.max(0, Math.round((Date.now() - a) / 60000));
        const d = Math.floor(m / 1440), h = Math.floor((m % 1440) / 60);
        return d ? T('duration.dh', { d, h }) : h ? T('duration.hm', { h, m: m % 60 }) : T('duration.m', { m });
    }

    window.loadTicketMajorIncident = async function (ticketId) {
        if (!cfg.on || !ticketId) return;
        const isCurrent = typeof ticketReadGuard === 'function' ? ticketReadGuard(ticketId) : () => true;
        let mi = null, suggestion = null;
        try {
            const r = await fetch('../api/major-incidents/incidents.php?action=for_ticket&ticket_id=' + encodeURIComponent(ticketId), { credentials: 'same-origin' });
            const d = await r.json();
            mi = d.success ? d.major_incident : null;
            suggestion = d.success ? d.suggestion : null;
        } catch (e) {
            return;   // quiet: the banner is a pointer; the major incident's own page is the record
        }
        if (!isCurrent()) return;
        const pane = document.getElementById('readingPane');
        if (!pane) return;
        pane.querySelectorAll('.mi-ticket-banner').forEach(b => b.remove());
        if (!mi && suggestion) {
            const toolbar0 = pane.querySelector('.action-toolbar');
            const sb = document.createElement('div');
            sb.className = 'mi-ticket-banner mi-suggest-banner';
            sb.setAttribute('role', 'status');
            sb.innerHTML = `<span>⚠️ ${esc(T('signals.banner', { detail: suggestion.detail || '' }))}</span>
                <a href="../major-incidents/view.php?new=1&amp;suggestion=${encodeURIComponent(suggestion.id)}">${esc(T('signals.declare'))}</a>
                <button type="button" class="mi-link" data-mi-dismiss="${esc(suggestion.id)}">${esc(T('signals.dismiss'))}</button>`;
            if (toolbar0 && toolbar0.parentNode) toolbar0.parentNode.insertBefore(sb, toolbar0); else pane.prepend(sb);
            return;
        }
        if (!mi) return;
        const btn = document.getElementById('miDeclareTicketBtn');
        if (btn) btn.remove();
        const toolbar = pane.querySelector('.action-toolbar');
        const banner = document.createElement('div');
        banner.className = 'mi-ticket-banner';
        banner.setAttribute('role', 'status');
        banner.innerHTML = `<span>🚨 <strong>${esc(T('ticket.banner', { ref: mi.reference }))}</strong></span>
            <span>${esc(T('ticket.banner_since', { time: since(mi.declared_datetime) }))}</span>
            ${mi.manager_name ? `<span>${esc(T('ticket.banner_manager', { name: mi.manager_name }))}</span>` : ''}
            <a href="../major-incidents/view.php?id=${encodeURIComponent(mi.id)}">${esc(T('ticket.open'))}</a>`;
        if (toolbar && toolbar.parentNode) toolbar.parentNode.insertBefore(banner, toolbar);
        else pane.prepend(banner);
    };
})();
