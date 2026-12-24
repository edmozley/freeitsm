/**
 * The Purchase orders panel other modules show (7.0.0, discussion #559): the POs on a
 * record - an asset, a change, a contract (by the PO's own contract) - each with its
 * number, title, other party, status and total, and what they add up to.
 *
 *   PoLinks.mount(hostEl, {
 *       kind:  'asset' | 'change' | 'project' | 'software_licence' | 'contract' | 'supplier'
 *              (a supplier: its own POs, and #603 those it is involved in - each says as what),
 *       id:    the record's id,
 *       base:  BASE_URL,
 *       bare:  true when the host draws its own heading - just the body,
 *       hideEmpty: true to draw nothing at all when there are no POs,
 *       totals: true to add "Spent so far" under the list - contracts only: on an asset or a
 *               change the PO's total covers more than that one record, so it would mislead,
 *       value: { amount, currency } - a contract's value, to show the spend against it,
 *   });
 *
 * List only: a PO is linked from its own page (Purchase orders -> a PO -> Links), where the
 * Register permission is checked. Every rule - the module, the companies the analyst can
 * reach - lives in PurchaseOrdersService::linkedTo(), behind api/purchase-orders/po.php
 * (action=linked). A host page only mounts this for an analyst who can open Purchase
 * orders, so nothing here has to ask.
 *
 * Words are common.po_panel.* (exported on every page) with English fallbacks.
 */
(function () {
    'use strict';
    if (window.PoLinks) return;

    const L = (k, en, p) => (window.tf ? window.tf('common.po_panel.' + k, en, p) : en);
    const esc = v => (v === null || v === undefined) ? '' : String(v).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    // A status colour reaches a style attribute, so only a #hex gets through.
    const colour = c => (typeof c === 'string' && /^#[0-9a-f]{3,8}$/i.test(c)) ? c : 'var(--text-faint, #bbb)';

    /** An amount in its own currency; no currency means no symbol, never a guessed GBP. */
    function money(amount, cur) {
        if (amount === null || amount === undefined) return '';
        if (window.Money) return cur ? window.Money.format(amount, cur) : window.Money.number(amount);
        try {
            if (cur) return new Intl.NumberFormat(undefined, { style: 'currency', currency: cur }).format(amount);
            return new Intl.NumberFormat(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(Number(amount));
        } catch (e) { return (cur ? cur + ' ' : '') + Number(amount).toFixed(2); }
    }

    /** Rejected POs were never spent; currencies are never added together. */
    function totals(rows) {
        const by = {};
        rows.forEach(p => {
            if (p.stage === 'rejected' || p.total === null) return;
            by[p.currency] = (by[p.currency] || 0) + Number(p.total);
        });
        return by;
    }

    function row(p, base) {
        return '<li class="pol-row">'
            + '<a class="pol-main" href="' + esc(base + 'purchase-orders/view.php?id=' + p.id) + '">'
            +   '<span class="pol-name">' + esc(p.number) + ' - ' + esc(p.title) + '</span>'
            +   '<span class="pol-sub">' + esc(p.party) + (p.po_date ? ' &middot; ' + esc(window.fmtNaiveDate ? window.fmtNaiveDate(p.po_date + 'T00:00:00') : p.po_date) : '')
            // #603: on a supplier's page, a PO it is involved in (not its own) says as what
            +     (p.involved_as !== undefined ? ' &middot; ' + esc(p.involved_as ? L('involved_as', 'As {role}', { role: p.involved_as }) : L('involved', 'Involved')) : '') + '</span>'
            + '</a>'
            + (window.FreeITSMPreview ? window.FreeITSMPreview.badge('purchase_order', p.id) : '')
            + '<span class="pol-status"><span class="pol-dot" style="background:' + colour(p.status_colour) + '"></span>' + esc(p.status) + '</span>'
            + '<span class="pol-total">' + esc(money(p.total, p.currency)) + '</span>'
            + '</li>';
    }

    /** "Spent so far" - against the contract's value when the host passes one in the same currency. */
    function foot(rows, value) {
        const by = totals(rows);
        const curs = Object.keys(by);
        if (!curs.length) return '';
        const parts = curs.map(c => {
            const spent = money(by[c], c);
            return (value && value.amount !== null && value.amount !== undefined && value.currency === c)
                ? L('spent_of', 'Spent so far: {spent} of {value}', { spent: spent, value: money(value.amount, c) })
                : L('spent', 'Spent so far: {spent}', { spent: spent });
        });
        return '<div class="pol-foot">' + parts.map(esc).join('<br>') + '</div>';
    }

    function mount(host, o) {
        if (!host) return;
        const base = o.base || window.APP_BASE || '/';
        fetch(base + 'api/purchase-orders/po.php?action=linked&type=' + encodeURIComponent(o.kind) + '&entity_id=' + encodeURIComponent(o.id), { credentials: 'same-origin' })
            .then(r => r.json())
            .then(d => draw(d && d.success ? (d.items || []) : []))
            .catch(() => draw([]));

        function draw(rows) {
            if (!rows.length && o.hideEmpty) { host.innerHTML = ''; host.hidden = true; return; }
            host.hidden = false;
            const body = rows.length
                ? '<ul class="pol-list">' + rows.map(p => row(p, base)).join('') + '</ul>' + (o.totals ? foot(rows, o.value) : '')
                : '<p class="pol-empty">' + esc(L('none', 'No purchase orders yet.')) + '</p>';
            if (o.bare) { host.innerHTML = body; return; }
            host.innerHTML = '<div class="pol-card"><div class="pol-head"><span class="pol-title">' + esc(L('title', 'Purchase orders'))
                + (rows.length ? ' <span class="pol-count">' + rows.length + '</span>' : '') + '</span></div>'
                + '<div class="pol-body">' + body + '</div></div>';
        }
    }

    window.PoLinks = { mount: mount };
})();
