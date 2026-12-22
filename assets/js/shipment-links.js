/**
 * The Logistics panel other modules show (#554, 22 Dec 2026): the shipments a record has been
 * in - today an asset's journeys - each with its reference and what is in it, from -> to, the
 * state in its own colour and the dispatched date. Laid out with the Purchase orders panel's
 * classes (po-links.css), so the two tabs on the asset page look the same.
 *
 *   ShipmentLinks.mount(hostEl, { kind: 'asset' | 'ticket' | 'purchase_order' | 'jml_case', id, base: BASE_URL,
 *                                 bare: true (just the body), hideEmpty: true (nothing at all when there are none) });
 * An asset lists every shipment it was in; a ticket, PO or case the shipments LINKED to it.
 *
 * List only. Every rule - the module, the companies the analyst may see - lives in
 * LogisticsService::involving(), behind api/logistics/shipments.php (action=involving). A host
 * page only mounts this for an analyst who can open Logistics.
 *
 * Words are common.shipment_panel.* (exported on every page) with English fallbacks.
 */
(function () {
    'use strict';
    if (window.ShipmentLinks) return;

    const L = (k, en, p) => (window.tf ? window.tf('common.shipment_panel.' + k, en, p) : en);
    const esc = v => (v === null || v === undefined) ? '' : String(v).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    // A state colour reaches a style attribute, so only a #hex gets through.
    const colour = c => (typeof c === 'string' && /^#[0-9a-f]{3,8}$/i.test(c)) ? c : 'var(--text-faint, #bbb)';
    const day = d => d ? (window.fmtNaiveDate ? window.fmtNaiveDate(d + 'T00:00:00') : d) : '';

    /** One end of a shipment in words - a Location's path, a person, an address's first line. */
    function end(e) {
        if (!e || !e.type) return '-';
        const label = String(e.label || '').split('\n')[0].trim();
        return label || L('end_' + e.type, e.type);
    }

    function row(s, base) {
        return '<li class="pol-row">'
            + '<a class="pol-main" href="' + esc(base + 'logistics/view.php?id=' + s.id) + '">'
            +   '<span class="pol-name">' + esc(s.reference) + (s.title ? ' - ' + esc(s.title) : '') + '</span>'
            +   '<span class="pol-sub">' + esc(end(s.from)) + ' &rarr; ' + esc(end(s.to)) + '</span>'
            + '</a>'
            + (window.FreeITSMPreview ? window.FreeITSMPreview.badge('shipment', s.id) : '')
            + '<span class="pol-status"><span class="pol-dot" style="background:' + colour(s.state_colour) + '"></span>' + esc(s.state_name || '') + '</span>'
            + '<span class="pol-total">' + esc(day(s.dispatched_date || String(s.created_datetime || '').slice(0, 10))) + '</span>'
            + '</li>';
    }

    function mount(host, o) {
        if (!host) return;
        const base = o.base || window.APP_BASE || '/';
        fetch(base + 'api/logistics/shipments.php?action=involving&kind=' + encodeURIComponent(o.kind) + '&id=' + encodeURIComponent(o.id), { credentials: 'same-origin' })
            .then(r => r.json())
            .then(d => draw(d && d.success ? (d.shipments || []) : []))
            .catch(() => draw([]));

        function draw(rows) {
            if (!rows.length && o.hideEmpty) { host.innerHTML = ''; host.hidden = true; return; }
            host.hidden = false;
            const body = rows.length
                ? '<ul class="pol-list">' + rows.map(s => row(s, base)).join('') + '</ul>'
                : '<p class="pol-empty">' + esc(L('none', 'Not in any shipment yet.')) + '</p>';
            if (o.bare) { host.innerHTML = body; return; }
            host.innerHTML = '<div class="pol-card"><div class="pol-head"><span class="pol-title">' + esc(L('title', 'Shipments'))
                + (rows.length ? ' <span class="pol-count">' + rows.length + '</span>' : '') + '</span></div>'
                + '<div class="pol-body">' + body + '</div></div>';
        }
    }

    window.ShipmentLinks = { mount: mount };
})();
