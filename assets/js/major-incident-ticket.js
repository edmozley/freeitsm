/**
 * Major incidents on a ticket (wiki Major-Incidents-Design, stage 1). Loaded by tickets/index.php
 * only for analysts who can open the module (window.TICKETS_MI = {on, declare}).
 *
 *  - buildMajorIncidentButton(email): the toolbar's Declare button (inbox.js calls it while it
 *    draws the toolbar) - for someone allowed to declare. It opens Major incidents -> Declare for
 *    this ticket (view.php?new=1&ticket_id=N), the same form as declaring from the module.
 *  - loadTicketMajorIncident(ticketId): inbox.js calls it when a ticket opens. If the ticket is an
 *    ACTIVE major incident it draws the red banner above the toolbar (reference, how long, its
 *    manager, Open) and hides Declare.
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
    document.addEventListener('click', e => {
        const b = e.target.closest('[data-mi-declare]');
        if (b) location.href = '../major-incidents/view.php?new=1&ticket_id=' + encodeURIComponent(b.dataset.miDeclare);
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
        let mi = null;
        try {
            const r = await fetch('../api/major-incidents/incidents.php?action=for_ticket&ticket_id=' + encodeURIComponent(ticketId), { credentials: 'same-origin' });
            const d = await r.json();
            mi = d.success ? d.major_incident : null;
        } catch (e) {
            return;   // quiet: the banner is a pointer; the major incident's own page is the record
        }
        if (!isCurrent()) return;
        const pane = document.getElementById('readingPane');
        if (!pane) return;
        pane.querySelectorAll('.mi-ticket-banner').forEach(b => b.remove());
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
