/**
 * Purchase orders (7.0.0, discussion #559) - the list and dashboard, one PO, and the
 * register / edit form. window.PO_PAGE says which; everything goes through
 * api/purchase-orders/po.php (window.PO_API). CSRF is added by csrf.js.
 *
 * TRAP: every value from the server is escaped with esc(), which escapes quotes too -
 * never build an attribute from an unescaped value.
 */
(function () {
    'use strict';
    const API = window.PO_API;
    // TRAP: PO_ROOT was only set on some pages - on the list and the Dashboard the cost centre
    // options went to 'undefinedapi/...' and the filter silently offered nothing (GH #614). Every page
    // lives one folder down, so '../' is always right.
    if (!window.PO_ROOT) window.PO_ROOT = '../';
    const T = (k, p) => window.t('purchase-orders.' + k, p);
    const esc = (v) => String(v == null ? '' : v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    const $ = (id) => document.getElementById(id);
    const money = (n, cur) => {
        if (n == null) return '';
        if (window.Money) return cur ? window.Money.format(n, cur) : window.Money.number(n);
        try {
            if (cur) return new Intl.NumberFormat(undefined, { style: 'currency', currency: cur }).format(n);
            return new Intl.NumberFormat(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(Number(n));
        } catch (e) { return (cur ? cur + ' ' : '') + Number(n).toFixed(2); }
    };
    const date = (d) => d ? (window.fmtDate ? window.fmtDate(d) : d) : '';
    const when = (d) => d ? (window.fmtDateTime ? window.fmtDateTime(d) : d) : '';

    async function get(params) {
        const r = await fetch(API + '?' + new URLSearchParams(params));
        return r.json();
    }
    async function post(data) {
        const r = await fetch(API, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(data) });
        return r.json();
    }
    const toast = (m, type) => window.showToast ? window.showToast(m, type || 'success') : null;
    /** Currency codes from Money::favourites() - a plain list (older replies were keyed by code). */
    const curList = (c) => Array.isArray(c) ? c : Object.keys(c || {});
    /**
     * A currency dropdown's options: the shared list (assets/js/money.js - the install's favourites,
     * then every current currency, as Leases, Consumables and Projects offer) - or, on a page without
     * it, the favourites alone. The PO's own currency is always kept.
     */
    const curOptions = (selected, favs) => window.Money && window.Money.optionsHtml
        ? window.Money.optionsHtml(selected)
        : curList(favs).concat(selected && !curList(favs).includes(selected) ? [selected] : []).map(c => '<option' + (c === selected ? ' selected' : '') + '>' + esc(c) + '</option>').join('');

    function statusPill(po) {
        if (!po.status) return '';
        return '<span class="po-status"><i style="background:' + esc(po.status_colour || 'var(--text-dim)') + '"></i>' + esc(po.status) + '</span>';
    }

    // ------------------------------------------------------------------ list
    async function initList() {
        let tile = new URLSearchParams(location.search).get('tile') || '';
        let tileLabel = '';
        // 7.0.0: one organisation (its name clicked in From / to) - by its record's id, or a one-off's name.
        const qs = new URLSearchParams(location.search);
        let party = qs.get('supplier_id') ? { supplier_id: qs.get('supplier_id') } : qs.get('customer_tenant_id') ? { customer_tenant_id: qs.get('customer_tenant_id') }
                  : qs.get('party_name') ? { party_name: qs.get('party_name') } : null;
        let partyName = '';
        const partyOf = (po) => po.party_type === 'supplier' && po.supplier_id ? { supplier_id: String(po.supplier_id) }
            : po.party_type === 'customer' && po.customer_tenant_id ? { customer_tenant_id: String(po.customer_tenant_id) }
            : po.party_type === 'other' && po.party_name ? { party_name: po.party_name } : null;
        const setParty = (p, name) => {
            party = p; partyName = name || '';
            const u = new URL(location.href);
            ['supplier_id', 'customer_tenant_id', 'party_name'].forEach(k => u.searchParams.delete(k));
            if (!tile) u.searchParams.delete('tile');
            if (p) Object.keys(p).forEach(k => u.searchParams.set(k, p[k]));
            history.replaceState(null, '', u.pathname + u.search);
            partyPanel();
            load();
        };
        async function partyPanel() {
            const box = $('poParty');
            if (!party) { box.innerHTML = ''; return; }
            const r = await get(Object.assign({ action: 'party_summary' }, party));
            if (!r.success) { box.innerHTML = ''; return; }
            partyName = r.summary.name || partyName;
            box.innerHTML = partySummaryHtml(r.summary);
            wirePartySummary(box, r.summary);
            const chip = $('poShowing');
            if (chip && party) chip.firstChild && (chip.firstChild.textContent = T('list.showing', { name: partyName }));
        }
        const look = await get({ action: 'lookups' });
        if (look.success) {
            $('poStatus').insertAdjacentHTML('beforeend', look.statuses.map(s => '<option value="' + s.id + '">' + esc(s.name) + '</option>').join(''));
            if (look.can_register) $('poRegister').hidden = false;
            // 7.1: the cost centre filter - the working company's cost centres, after All and No cost centre.
            try {
                const cc = await (await fetch(window.PO_ROOT + 'api/cost-centres/options.php?company_id=' + look.company_id)).json();
                $('poCostCentre').insertAdjacentHTML('beforeend', (cc.cost_centres || []).map(c => '<option value="' + c.id + '">' + esc(c.label || ((c.code || '') + ' ' + (c.name || ''))) + '</option>').join(''));
            } catch (e) { /* the filter keeps All and No cost centre */ }
            const want = new URLSearchParams(location.search).get('cost_centre_id');
            if (want && [...$('poCostCentre').options].some(o => o.value === want)) $('poCostCentre').value = want;
        }
        // 7.0.0: the tiles moved to the Dashboard (dashboard.php); a tile there opens this list
        // as index.php?tile=..., and this only finds that tile's name for the "Showing:" line.
        async function tiles() {
            if (!tile) return;
            const d = await get({ action: 'dashboard' });
            const cur = d.success ? d.tiles.find(x => x.key === tile) : null;
            tileLabel = cur ? (cur.label || T('tiles.' + cur.key)) : tile;
        }
        // #637: TRAP: two quick changes (From, then To) send two requests, and the first can answer last -
        // its older list then replaced the newer one. Only the newest request may draw the list.
        let loadSeq = 0;
        async function load() {
            const mySeq = ++loadSeq;
            const p = { action: 'list', q: $('poSearch').value, status_id: $('poStatus').value, direction: $('poDirection').value, cost_centre_id: $('poCostCentre').value,
                        date_field: $('poDateField').value, from: $('poFrom').value, to: $('poTo').value };
            if (/^\d+$/.test(p.cost_centre_id)) p.cc_children = 1;   // GH #614: a site includes the cost centres under it
            // 7.1: the address keeps the cost centre, so the list of POs with none can be bookmarked or sent.
            // #637: and the dates (the date field only when it is not the PO date, the default).
            try {
                const u = new URL(location.href);
                const keep = { cost_centre_id: p.cost_centre_id, from: p.from, to: p.to, date_field: p.date_field !== 'po_date' && (p.from || p.to) ? p.date_field : '' };
                Object.keys(keep).forEach(k => { if (keep[k]) u.searchParams.set(k, keep[k]); else u.searchParams.delete(k); });
                history.replaceState(null, '', u.pathname + u.search);
            } catch (e) { /* keep going */ }
            if (tile) p.tile = tile;
            if (party) Object.assign(p, party);
            const showing = [party ? partyName : '', tile ? tileLabel : ''].filter(Boolean).join(' - ');
            $('poShowing').innerHTML = (party || tile) ? '<span>' + esc(T('list.showing', { name: showing || '...' })) + '</span><button type="button" id="poClear">' + esc(T('list.clear')) + '</button>' : '';
            if (party || tile) $('poClear').addEventListener('click', () => { tile = ''; setParty(null); });
            // #637: with From / To on another date, the Date column shows that date.
            const shownField = (p.from || p.to) ? p.date_field : 'po_date';
            const dateHead = { expected: T('field.expected_delivery_date'), delivered: T('field.delivered_date'), created: T('list.date_created') }[shownField] || T('list.col_date');
            const dateOf = (po) => shownField === 'expected' ? po.expected_delivery_date : shownField === 'delivered' ? po.delivered_date : shownField === 'created' ? String(po.created || '').slice(0, 10) : po.po_date;
            const d = await get(p);
            if (mySeq !== loadSeq) return;   // a newer load is on its way
            const box = $('poList');
            if (!d.success) { box.innerHTML = '<div class="po-empty small">' + esc(d.error) + '</div>'; return; }
            if (!d.items.length) {
                const filtered = p.q || p.status_id || p.direction || p.cost_centre_id || p.from || p.to || tile || party;
                box.innerHTML = filtered ? '<div class="po-empty small">' + esc(T('list.none_match')) + '</div>'
                    : '<div class="po-empty"><h3>' + esc(T('list.empty_title')) + '</h3><p>' + esc(T('list.empty_body')) + '</p></div>';
                return;
            }
            box.innerHTML = '<table class="po-table"><thead><tr><th>' + esc(T('list.col_number')) + '</th><th>' + esc(T('list.col_title')) + '</th><th>'
                + esc(T('list.col_party')) + '</th><th>' + esc(dateHead) + '</th><th class="num">' + esc(T('list.col_total')) + '</th><th>'
                + esc(T('list.col_status')) + '</th><th>' + esc(T('list.col_waiting')) + '</th></tr></thead><tbody>'
                + d.items.map(po => '<tr class="po-click" data-id="' + po.id + '"><td><a href="view.php?id=' + po.id + '"><strong>' + esc(po.number) + '</strong></a>'
                    + '<div class="po-dim">' + esc(T('direction.' + po.direction)) + (po.their_reference ? ' &middot; ' + esc(po.their_reference) : '') + '</div></td>'
                    + '<td>' + esc(po.title) + '</td><td>' + (partyOf(po) && po.party ? '<button type="button" class="po-party-link" data-party="' + esc(JSON.stringify(partyOf(po))) + '" data-name="' + esc(po.party) + '" title="' + esc(T('list.party_tip', { name: po.party })) + '">' + esc(po.party) + '</button>' : esc(po.party)) + '</td><td>' + esc(date(dateOf(po))) + '</td>'
                    + '<td class="num">' + esc(money(po.total, po.currency)) + '</td><td>' + statusPill(po) + '</td>'
                    + '<td>' + (po.waiting_days != null ? (po.overdue ? '<span class="po-badge danger">' : '<span class="po-dim">') + esc(po.waiting_days === 1 ? T('list.days_one') : T('list.days', { n: po.waiting_days })) + '</span>' : '') + '</td></tr>').join('')
                + '</tbody></table>';
            box.querySelectorAll('.po-click').forEach(tr => tr.addEventListener('click', (e) => { if (e.target.tagName !== 'A' && !e.target.closest('.po-party-link')) location.href = 'view.php?id=' + tr.dataset.id; }));
            box.querySelectorAll('.po-party-link').forEach(b => b.addEventListener('click', (e) => {
                e.stopPropagation();
                setParty(JSON.parse(b.dataset.party), b.dataset.name);
                window.scrollTo({ top: 0, behavior: 'smooth' });
            }));
        }
        let timer;
        $('poSearch').addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(load, 250); });
        $('poStatus').addEventListener('change', load);
        $('poDirection').addEventListener('change', load);
        $('poCostCentre').addEventListener('change', load);
        // #637: the dates - from the address first, so a bookmarked view opens as it was.
        { const q = new URLSearchParams(location.search);
          if (q.get('from')) $('poFrom').value = q.get('from');
          if (q.get('to')) $('poTo').value = q.get('to');
          if (q.get('date_field') && [...$('poDateField').options].some(o => o.value === q.get('date_field'))) $('poDateField').value = q.get('date_field'); }
        ['poDateField', 'poFrom', 'poTo'].forEach(id => $(id).addEventListener('change', load));
        await tiles();
        if (party) partyPanel();
        load();
    }

    // ------------------------------------------------------------------ one organisation at a glance (7.0.0)
    /**
     * The panel above the list when an organisation's name is clicked: counts, value issued to
     * and received from them this year (and last), value by month for the last 12 months, and
     * their POs by status. The figures come from PurchaseOrdersService::partySummary() - the
     * POs this person can see, rejected ones never counted as value, one currency per block
     * (with a picker when they have more than one). Chart colours: --chart-series-1/2 (theme.css,
     * a colour-blind-safe pair); each status keeps its own colour as a dot beside its name.
     */
    /** "Issued to them" for one organisation, plain "Issued" on the Dashboard (s.kind 'all'). */
    // #637 (discussion): a cost centre on the Dashboard is not a "them" either - plain Issued / Received there too.
    const dirLabel = (s, d) => s.kind === 'all' || s.kind === 'cost_centre' ? T('dashboard.' + d) : T('list.party_' + d);
    function partySummaryHtml(s) {
        const L = (k, p) => T('list.' + k, p);
        let html = '<div class="po-card po-party"><div class="po-card-head"><h2>' + esc(s.kind === 'all' ? T('dashboard.all') : s.name) + '</h2>'
            + (s.link ? '<a href="' + esc(window.PO_ROOT + s.link) + '">' + esc(L('party_people')) + ' &rarr;</a>' : '') + '</div><div class="po-party-body">'
            + '<div class="po-party-stats">'
            + '<div class="po-party-stat"><b>' + s.count + '</b><span>' + esc(L('party_count')) + '</span></div>'
            + '<div class="po-party-stat"><b>' + s.open + '</b><span>' + esc(L('party_open')) + '</span></div>'
            + '<div class="po-party-stat"><b>' + s.waiting + '</b><span>' + esc(L('party_waiting')) + '</span></div>'
            + '<span id="poPartyMoney"></span></div>'
            + (s.money.length > 1 ? '<label class="po-dim">' + esc(L('party_currency')) + ' <select id="poPartyCur">' + s.money.map((m, i) => '<option value="' + i + '">' + esc(m.currency) + '</option>').join('') + '</select></label>' : '')
            + '<div class="po-party-charts"><div><h3>' + esc(L('party_by_month')) + '</h3><div id="poPartyMonths"></div></div>'
            + '<div><h3>' + esc(L('party_by_status')) + '</h3>' + partyStatusHtml(s) + '</div></div>'
            + (s.kind === 'all' ? '<div class="po-party-charts"><div><h3>' + esc(T('dashboard.top')) + '</h3><div id="poPartyTop"></div></div></div>' : '')
            + '<details><summary>' + esc(L('party_figures')) + '</summary><div id="poPartyTable"></div></details>'
            + (s.capped ? '<div class="po-dim">' + esc(T('dashboard.capped', { n: s.count })) + '</div>' : '')
            + '</div></div>';
        return html;
    }
    function partyStatusHtml(s) {
        const max = Math.max(1, ...s.statuses.map(x => x.count));
        return '<div class="po-hbars">' + s.statuses.map(x => '<div class="po-hbar" title="' + esc(T('list.party_status_bar', { status: x.status || '-', n: x.count })) + '">'
            + statusPill({ status: x.status || '-', status_colour: x.colour }) + '<span class="po-hbar-track"><i style="width:' + Math.round(x.count / max * 100) + '%"></i></span><b>' + x.count + '</b></div>').join('') + '</div>';
    }
    function wirePartySummary(box, s) {
        const L = (k, p) => T('list.' + k, p);
        const loc = document.documentElement.lang || 'en';
        const monthName = (ym) => new Date(ym + '-01T00:00:00Z').toLocaleDateString(loc, { month: 'short', timeZone: 'UTC' });
        // #637 (discussion): an empty chart says how old the newest PO is, so "nothing" is not read as "broken".
        const noValue = () => '<div class="po-dim">' + esc(s.latest ? L('party_no_value_since', { date: date(s.latest) }) : L('party_no_value')) + '</div>';
        // #637: the card counts the FINANCIAL year (Settings -> Budgets) and says which dates that is.
        const yearCard = (m, d) => '<div class="po-party-stat" title="' + esc(L('party_fy_tip')) + '"><b>' + esc(money(m[d][0], m.currency)) + '</b><span>'
            + esc(dirLabel(s, d)) + ', ' + esc(L('party_this_fy')) + '</span><small>'
            + esc(s.fy ? L('party_fy_line', { from: date(s.fy.start), to: date(s.fy.end), amount: money(m[d][1], m.currency) }) : L('party_last_year', { amount: money(m[d][1], m.currency), year: s.years[1] }))
            + '</small></div>';
        const draw = (i) => {
            const m = s.money[i];
            if (!m) { $('poPartyMoney').innerHTML = ''; $('poPartyMonths').innerHTML = noValue(); $('poPartyTable').innerHTML = ''; return; }
            // Only the directions this organisation has any value in; a legend only when both are there.
            const series = [['issued', 1], ['received', 2]].filter(([d]) => (m.has && m.has[d]) || m[d][0] || m[d][1] || m.months.some(x => x[d]));
            $('poPartyMoney').outerHTML = '<span id="poPartyMoney" style="display:contents">' + series.map(([d]) => yearCard(m, d)).join('') + '</span>';
            const max = Math.max(0, ...m.months.flatMap(x => series.map(([d]) => x[d])));
            if (!max) { $('poPartyMonths').innerHTML = noValue(); }
            else {
                $('poPartyMonths').innerHTML = (series.length > 1 ? '<div class="po-legend">' + series.map(([d, n]) => '<span><i class="po-sw-' + n + '"></i>' + esc(dirLabel(s, d)) + '</span>').join('') + '</div>' : '')
                    + '<div class="po-bars" role="img" aria-label="' + esc(L('party_by_month')) + '">' + m.months.map(x => '<div class="po-bars-m" tabindex="0" title="'
                        + esc(series.map(([d]) => L('party_bar', { month: monthName(x.month) + ' ' + x.month.slice(0, 4), series: dirLabel(s, d), amount: money(x[d], m.currency) })).join('\n')) + '">'
                        + series.map(([d, n]) => '<i class="po-sw-' + n + '" style="height:' + (x[d] ? Math.max(2, Math.round(x[d] / max * 100)) : 0) + '%"></i>').join('') + '</div>').join('') + '</div>'
                    + '<div class="po-bars-x">' + m.months.map(x => '<span>' + esc(monthName(x.month)) + '</span>').join('') + '</div>';
            }
            if ($('poPartyTop')) {
                const top = m.top || [];
                const tmax = Math.max(1, ...top.map(o => o.issued + o.received));
                $('poPartyTop').innerHTML = !top.length ? '<div class="po-dim">' + esc(L('party_no_value')) + '</div>'
                    : '<div class="po-hbars po-top-orgs">' + top.map(o => {
                        const amount = money(o.issued + o.received, m.currency);
                        return '<div class="po-hbar" title="' + esc(T('dashboard.top_bar', { name: o.name, amount: amount, n: o.count })) + '">'
                            + '<a href="index.php?' + esc(new URLSearchParams(o.party).toString()) + '" title="' + esc(T('dashboard.top_tip', { name: o.name })) + '">' + esc(o.name) + '</a>'
                            + '<span class="po-hbar-track"><i style="width:' + Math.round((o.issued + o.received) / tmax * 100) + '%"></i></span><b>' + esc(amount) + '</b></div>';
                    }).join('') + '</div>';
            }
            $('poPartyTable').innerHTML = '<table class="po-table"><thead><tr><th>' + esc(L('party_month')) + '</th>' + series.map(([d]) => '<th class="num">' + esc(dirLabel(s, d)) + '</th>').join('') + '</tr></thead><tbody>'
                + m.months.map(x => '<tr><td>' + esc(monthName(x.month) + ' ' + x.month.slice(0, 4)) + '</td>' + series.map(([d]) => '<td class="num">' + esc(money(x[d], m.currency)) + '</td>').join('') + '</tr>').join('') + '</tbody></table>';
        };
        draw(0);
        const sel = box.querySelector('#poPartyCur');
        if (sel) sel.addEventListener('change', () => draw(+sel.value));
    }

    // ------------------------------------------------------------------ the Dashboard (7.0.0)
    async function initDashboard() {
        // GH #614: the cost centre filter - the working company's cost centres, after All and No cost centre;
        // the choice is in the address (?cost_centre_id=) so a site's dashboard can be bookmarked or sent.
        const sel = $('poDashCc');
        const look = await get({ action: 'lookups' });
        if (look.success) {
            try {
                const cc = await (await fetch(window.PO_ROOT + 'api/cost-centres/options.php?company_id=' + look.company_id)).json();
                sel.insertAdjacentHTML('beforeend', (cc.cost_centres || []).map(c => '<option value="' + c.id + '">' + esc(c.label || ((c.code || '') + ' ' + (c.name || ''))) + '</option>').join(''));
            } catch (e) { /* the filter keeps All and No cost centre */ }
        }
        const want = new URLSearchParams(location.search).get('cost_centre_id');
        if (want && [...sel.options].some(o => o.value === want)) sel.value = want;
        sel.addEventListener('change', () => {
            try { const u = new URL(location.href); if (sel.value) u.searchParams.set('cost_centre_id', sel.value); else u.searchParams.delete('cost_centre_id'); history.replaceState(null, '', u.pathname + u.search); } catch (e) { /* keep going */ }
            drawDashboard();
        });
        drawDashboard();
        drawByCostCentre();
    }

    async function drawDashboard() {
        const ccId = $('poDashCc').value;
        const ccq = ccId ? { cost_centre_id: ccId } : {};
        const [d, o] = await Promise.all([get(Object.assign({ action: 'dashboard' }, ccq)), get(Object.assign({ action: 'overview' }, ccq))]);
        // The tiles: each one opens the list filtered to it (the list reads ?tile=, and ?cost_centre_id=).
        if (d.success) {
            const ccPart = ccId ? '&cost_centre_id=' + encodeURIComponent(ccId) : '';
            $('poTiles').innerHTML = d.tiles.map(x => {
                const label = x.label || T('tiles.' + x.key);
                const cls = (x.key === 'overdue' || x.key === 'mine') && x.count ? ' warn' : (x.key === 'approved' ? ' good' : '');
                const title = x.key === 'overdue' ? T('tiles.overdue_hint', { n: d.overdue_days }) : T('dashboard.tile_tip');
                return '<a class="po-tile' + cls + '" href="index.php?tile=' + encodeURIComponent(x.key) + ccPart + '" title="' + esc(title) + '">'
                     + '<span class="po-tile-n">' + x.count + '</span><span class="po-tile-l">' + esc(label) + '</span></a>';
            }).join('');
        }
        const box = $('poParty');
        if (!o.success) { box.innerHTML = '<div class="po-card"><div class="po-empty small">' + esc(o.error || '') + '</div></div>'; return; }
        box.innerHTML = partySummaryHtml(o.summary);
        wirePartySummary(box, o.summary);
    }

    // GH #614: By cost centre - every cost centre's POs: how many, open, waiting for approval, approved,
    // completed and their value per currency. A name narrows the whole Dashboard to it; a number opens the list.
    async function drawByCostCentre() {
        const d = await get({ action: 'by_cost_centre' });
        const box = $('poByCc');
        if (!d.success || !d.rows.length) { box.innerHTML = ''; return; }
        const n = (v, ccq, extra) => v ? '<a href="index.php?' + ccq + (extra || '') + '">' + v + '</a>' : '<span class="po-dim">0</span>';
        const vals = (list) => list && list.length ? list.map(v => esc(money(v.total, v.currency))).join('<br>') : '<span class="po-dim">-</span>';
        // #637 (discussion): a Total row - counts added up, money per currency (never added across currencies).
        const tot = { count: 0, open: 0, waiting: 0, approved: 0, completed: 0, value: {}, value_year: {} };
        d.rows.forEach(r => {
            ['count', 'open', 'waiting', 'approved', 'completed'].forEach(k => { tot[k] += r[k]; });
            ['value', 'value_year'].forEach(k => (r[k] || []).forEach(v => { tot[k][v.currency] = Math.round(((tot[k][v.currency] || 0) + v.total) * 100) / 100; }));
        });
        const asList = (o) => Object.keys(o).map(c => ({ currency: c, total: o[c] }));
        const fyTip = d.fy ? ' title="' + esc(T('dashboard.cc_value_fy_tip', { from: date(d.fy.start), to: date(d.fy.end) })) + '"' : '';
        box.innerHTML = '<div class="po-card"><div class="po-card-head"><h2>' + esc(T('dashboard.by_cc')) + '</h2><span class="po-dim">' + esc(T('dashboard.by_cc_hint')) + '</span></div>'
            + '<div class="po-table-wrap"><table class="po-table"><thead><tr><th>' + esc(T('field.cost_centre')) + '</th><th class="num">' + esc(T('dashboard.cc_count')) + '</th>'
            + '<th class="num">' + esc(T('tiles.open')) + '</th><th class="num">' + esc(T('dashboard.cc_waiting')) + '</th><th class="num">' + esc(T('tiles.approved')) + '</th>'
            + '<th class="num">' + esc(T('tiles.closed')) + '</th><th class="num">' + esc(T('dashboard.cc_value_all')) + '</th><th class="num"' + fyTip + '>' + esc(T('dashboard.cc_value_fy')) + '</th></tr></thead><tbody>'
            + d.rows.map(r => {
                const key = r.cost_centre_id === null ? 'none' : String(r.cost_centre_id);
                const ccq = 'cost_centre_id=' + encodeURIComponent(key);
                return '<tr><td><a href="dashboard.php?' + ccq + '" class="po-cc-pick" data-cc="' + esc(key) + '">' + esc(r.name || T('list.no_cost_centre')) + '</a></td>'
                    + '<td class="num">' + n(r.count, ccq) + '</td><td class="num">' + n(r.open, ccq, '&tile=open') + '</td><td class="num">' + (r.waiting || '<span class="po-dim">0</span>') + '</td>'
                    + '<td class="num">' + n(r.approved, ccq, '&tile=approved') + '</td><td class="num">' + n(r.completed, ccq, '&tile=closed') + '</td>'
                    + '<td class="num">' + vals(r.value) + '</td><td class="num">' + vals(r.value_year) + '</td></tr>';
            }).join('') + '</tbody>'
            + (d.rows.length > 1 ? '<tfoot><tr class="po-total-row"><th>' + esc(T('dashboard.cc_total')) + '</th><td class="num">' + tot.count + '</td><td class="num">' + tot.open + '</td><td class="num">' + tot.waiting
                + '</td><td class="num">' + tot.approved + '</td><td class="num">' + tot.completed + '</td><td class="num">' + vals(asList(tot.value)) + '</td><td class="num">' + vals(asList(tot.value_year)) + '</td></tr></tfoot>' : '')
            + '</table></div>' + (d.capped ? '<div class="po-empty small">' + esc(T('dashboard.by_cc_capped')) + '</div>' : '') + '</div>';
        // A name narrows the Dashboard in place (the link still works opened in a new tab).
        box.querySelectorAll('.po-cc-pick').forEach(a => a.addEventListener('click', (e) => {
            const sel = $('poDashCc');
            if (![...sel.options].some(o => o.value === a.dataset.cc)) return;   // not offered (inactive): follow the link
            e.preventDefault();
            sel.value = a.dataset.cc;
            sel.dispatchEvent(new Event('change'));
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }));
    }

    // 7.0.0 stage 3: the browser's copy of PurchaseOrderTax::split() - a PREVIEW only; the
    // server works the amounts out again on save and stores its own (purchase_order_tax.php).
    const r2 = (v) => Math.round((Number(v) + Number.EPSILON) * 100) / 100;
    function taxSplit(amount, percent, gross) {
        amount = r2(amount || 0);
        if (percent == null || Number(percent) === 0) return { net: amount, tax: 0, gross: amount };
        if (gross) { const net = r2(amount / (1 + percent / 100)); return { net: net, tax: r2(amount - net), gross: amount }; }
        const tax = r2(amount * percent / 100);
        return { net: amount, tax: tax, gross: r2(amount + tax) };
    }
    const pctText = (n) => String(Number(n)).replace(/\.0+$/, '') + '%';

    // ------------------------------------------------------------------ one PO
    async function initView() {
        const box = $('poView');
        const d = await get({ action: 'get', id: window.PO_ID });
        if (!d.success) { box.innerHTML = '<div class="po-card"><div class="po-empty"><h3>' + esc(T('view.not_found')) + '</h3></div></div>'; return; }
        const po = d.po;
        const fact = (k, v) => v ? '<div><dt>' + esc(T(k)) + '</dt><dd>' + v + '</dd></div>' : '';
        let html = '<div class="po-card po-hero"><div class="po-hero-top"><div><div class="po-number">' + esc(po.number) + ' &middot; ' + esc(T('direction.' + po.direction)) + '</div>'
            + '<h1>' + esc(po.title) + '</h1><div>' + statusPill(po)
            + (po.overdue ? ' <span class="po-badge danger">' + esc(T('view.overdue')) + '</span>' : '')
            + (po.waiting_days != null ? ' <span class="po-dim">' + esc(po.waiting_days === 1 ? T('view.waiting_one') : T('view.waiting', { n: po.waiting_days })) + '</span>' : '') + '</div></div>'
            + '<div class="po-actions">'
            // 7.0.0 stage 4: Ask AI on the PO (purchase-orders-assistant.js)
            + (d.ask_ai && window.PoAssistant ? '<button type="button" class="btn btn-secondary" id="poAskAi">' + esc(T('assistant.button')) + '</button>' : '')
            // 7.0.0 stage 3: an issued PO as a PDF, and sent to its supplier
            + (po.direction === 'issued' && d.send ? '<button type="button" class="btn btn-secondary" id="poPdf">' + esc(T('send.pdf')) + '</button>' : '')
            + (po.direction === 'issued' && d.send && d.can_register && !d.send.blocked ? '<button type="button" class="btn btn-primary" id="poSupplierSend">' + esc(T('send.button')) + '</button>' : '')
            // GH #614: Complete - once the purchasing is finished (approved onwards), to the company's Completed status
            + (d.can_register && d.complete_status ? '<button type="button" class="btn btn-secondary" id="poComplete" title="' + esc(T('view.complete_tip', { status: d.complete_status.name })) + '">' + esc(T('view.complete')) + '</button>' : '')
            + (d.can_register ? '<a class="btn btn-secondary" href="edit.php?id=' + po.id + '">' + esc(T('view.edit')) + '</a>' : '')
            + (d.can_delete ? '<button type="button" class="btn btn-secondary" id="poDelete">' + esc(T('view.delete')) + '</button>' : '') + '</div></div>'
            + '<dl class="po-facts">'
            + fact('field.party_type', esc(po.party) + (po.party_type === 'other' && d.can_register && d.parties_ready
                ? ' <button type="button" class="btn btn-secondary po-inline-btn" id="poOwnToSupplier" title="' + esc(T('parties.to_supplier_hint')) + '">' + esc(T('parties.to_supplier')) + '</button>' : ''))
            + fact('field.supplier_customer_number', esc(po.supplier_customer_number))   // #601: read from the supplier
            + fact('field.their_reference', esc(po.their_reference))
            + fact('field.po_date', esc(date(po.po_date)))
            + (po.total_tax != null
                ? fact('field.net', esc(money(po.total_net, po.currency)))
                  + fact('field.tax', esc(money(po.total_tax, po.currency)) + (po.tax_percent != null ? ' <span class="po-dim">' + esc((po.tax_rate ? po.tax_rate + ' ' : '') + pctText(po.tax_percent)) + '</span>' : ''))
                  + fact('field.gross', '<strong>' + esc(money(po.total, po.currency)) + '</strong>')
                : fact('field.total', esc(money(po.total, po.currency))))
            // 7.0.0 stage 3 (#533): what it finally cost, against the PO, and when it arrived
            + (po.actual_cost != null ? fact('field.actual_cost', esc(money(po.actual_cost, po.currency))
                + (po.total != null && Math.abs(po.total - po.actual_cost) >= 0.005 ? ' <span class="' + (po.actual_cost > po.total ? 'po-bd-over' : 'po-dim') + '">'
                  + esc(T(po.actual_cost > po.total ? 'view.overspend' : 'view.saving', { amount: money(Math.abs(po.total - po.actual_cost), po.currency) })) + '</span>' : '')) : '')
            + fact('field.delivered_date', esc(date(po.delivered_date)))
            + fact('field.cost_centre', esc(po.cost_centre))
            // GH #614: whom it is billed to - the cost centre's billing details (or its parent's)
            + fact('field.bill_to', po.bill_to ? [po.bill_to.name, po.bill_to.address].filter(Boolean).map(v => esc(v).replace(/\n/g, '<br>')).join('<br>') : '')
            // 7.0.0 stage 3: the budget, and what it has left once this PO counts
            + fact('field.budget', po.budget_id ? '<a href="budgets.php?id=' + po.budget_id + '">' + esc(po.budget) + '</a>'
                + (po.budget_check ? ' <span class="' + (po.budget_check.over ? 'po-bd-over' : 'po-dim') + '">' + esc(T('view.budget_after', { left: money(po.budget_check.remaining_after, po.currency) })) + '</span>' : '') : '')
            + fact('field.category', esc(po.category))
            + fact('field.requested_by', esc(po.requested_by))
            + fact('field.expected_delivery_date', esc(date(po.expected_delivery_date)))
            + fact('field.contract', po.contract ? '<a href="' + window.PO_ROOT + 'contracts/view.php?id=' + po.contract_id + '">' + esc(po.contract) + '</a>' : '')
            + fact('field.registered_by', esc(po.registered_by) + ' <span class="po-dim">' + esc(when(po.created)) + '</span>')
            + '</dl>' + (po.notes ? '<div class="po-notes">' + esc(po.notes) + '</div>' : '')
            + (d.send && d.send.sent ? '<div class="po-dim po-sent-line">' + esc(T('send.last_sent', { to: d.send.sent.to, when: when(d.send.sent.when) })) + '</div>' : '')
            + (po.budget_check && po.budget_check.over ? '<div class="po-hint warn">' + esc(T(po.budget_check.mode === 'block' ? 'view.over_block' : 'view.over_warn',
                { budget: po.budget, by: money(-po.budget_check.remaining_after, po.currency) })) + '</div>' : '') + '</div>';

        html += approvalCard(d.approval, po);

        if (po.lines.length) {
            const lt = po.lines.some(l => l.tax_percent != null);   // 7.0.0 stage 3: a Tax column when any line has tax
            // 7.0.0 stage 3: an issued PO's lines into assets and stock, and what has arrived.
            const make = po.direction === 'issued' && d.can_register && d.lines_make;
            const recv = po.direction === 'issued' && d.received_qty;
            const got = po.lines.reduce((a, l) => a + (l.received_qty || 0), 0), of = po.lines.reduce((a, l) => a + l.quantity, 0);
            html += '<div class="po-card" id="poLinesCard"><div class="po-card-head"><h2>' + esc(T('view.lines')) + '</h2>'
                + (recv && got > 0 && got + 0.001 < of ? '<span class="po-badge">' + esc(T('lines.part', { got: got, of: of })) + '</span>' : '')
                + (recv && d.can_register ? '<button type="button" class="btn btn-secondary" id="poReceive">' + esc(T('lines.receive')) + '</button>' : '') + '</div><table class="po-table"><thead><tr><th>' + esc(T('field.line_description'))
                + '</th><th class="num">' + esc(T('field.line_quantity')) + '</th><th class="num">' + esc(T(lt ? (po.prices_include_tax ? 'field.price_gross' : 'field.price_net') : 'field.line_price')) + '</th>'
                + (lt ? '<th class="num">' + esc(T('field.tax')) + '</th>' : '') + '<th class="num">' + esc(T('field.line_total')) + '</th>'
                + (recv ? '<th class="num">' + esc(T('lines.received')) + '</th>' : '') + (make ? '<th></th>' : '') + '</tr></thead><tbody>'
                + po.lines.map(l => '<tr><td>' + esc(l.description)
                    + (l.assets_made ? '<div class="po-dim">' + esc(l.assets_made === 1 ? T('lines.made_one') : T('lines.made', { n: l.assets_made })) + '</div>' : '')
                    + (l.stock_booked ? '<div class="po-dim">' + esc(T('lines.booked', { n: l.stock_booked })) + '</div>' : '')
                    + '</td><td class="num">' + esc(l.quantity) + '</td><td class="num">' + esc(money(l.unit_price, po.currency))
                    + '</td>' + (lt ? '<td class="num">' + (l.tax_percent != null ? esc(money(l.line_tax, po.currency)) + ' <span class="po-dim">' + esc(pctText(l.tax_percent)) + '</span>' : '') + '</td>' : '')
                    + '<td class="num">' + esc(money(l.line_total, po.currency)) + '</td>'
                    + (recv ? '<td class="num">' + esc((l.received_qty || 0) + ' / ' + l.quantity) + '</td>' : '')
                    + (make ? '<td class="num po-line-btns"><button type="button" class="btn btn-secondary" data-line-assets="' + l.id + '">' + esc(T('lines.assets')) + '</button>'
                        + '<button type="button" class="btn btn-secondary" data-line-stock="' + l.id + '">' + esc(T('lines.stock')) + '</button></td>' : '')
                    + '</tr>').join('') + '</tbody></table></div>';
        }

        const hasOriginal = po.documents.some(x => x.original);
        // #603 part 1: the supplier's contacts and the other organisations, above the documents.
        html += '<div class="po-cols"><div>' + (d.parties_ready ? contactsCardHtml(d, po) + '<div id="poPartiesBox"></div>' : '')
            + '<div class="po-card"><div class="po-card-head"><h2>' + esc(T('view.documents')) + '</h2></div>'
            // Discussion #603: the name opens the document in the shared viewer (FilesViewer in a
            // floating window - PDF, Word, Excel, pictures, text) instead of downloading it.
            + (po.documents.length ? '<table class="po-table"><tbody>' + po.documents.map(x => '<tr><td><a href="' + API + '?action=download&id=' + po.id + '&item=' + x.id + '" data-po-doc="' + x.id + '" data-po-doc-name="' + esc(x.name) + '">' + esc(x.name) + '</a>'
                + (x.original ? ' <span class="po-badge accent">' + esc(T('view.original')) + '</span>' : '')
                + '<div class="po-dim">' + esc(T('view.uploaded')) + ' ' + esc(when(x.uploaded)) + (x.uploaded_by ? ' &middot; ' + esc(x.uploaded_by) : '')
                + (x.versions > 1 ? ' &middot; ' + esc(T('view.versions', { n: x.versions })) : '') + '</div></td>'
                + '<td class="num"><a href="' + API + '?action=download&id=' + po.id + '&item=' + x.id + '">' + esc(T('view.download')) + '</a></td></tr>').join('') + '</tbody></table>'
              : '<div class="po-empty small">' + esc(T('view.no_documents')) + '</div>')
            + (hasOriginal ? '<div class="po-hint">' + esc(T('view.original_hint')) + '</div>' : '')
            + (d.can_register ? '<form class="po-inline" id="poUpload"><input type="file" name="file" required>'
                + (!hasOriginal ? '<label><input type="checkbox" name="original" value="1" checked> ' + esc(T('view.mark_original')) + '</label>' : '')
                + '<button class="btn btn-primary" type="submit">' + esc(T('view.upload')) + '</button></form>' : '')
            + '</div>';

        // Link opens a search dialog, like the ticket's Link to... pickers (linkSearchDialog).
        html += '<div class="po-card"><div class="po-card-head"><h2>' + esc(T('view.links')) + '</h2>'
            + (d.can_register ? '<button type="button" class="btn btn-secondary" id="poLinkOpen">' + esc(T('view.link')) + '</button>' : '') + '</div><div id="poLinks"></div>'
            + '</div></div>';

        html += '<div><div class="po-card"><div class="po-card-head"><h2>' + esc(T('view.history')) + '</h2></div><ul class="po-hist" id="poHistory"></ul></div></div></div>';
        box.innerHTML = html;

        const drawLinks = (links) => {
            $('poLinks').innerHTML = links.length ? '<table class="po-table"><tbody>' + links.map(l => '<tr><td><span class="po-dim">' + esc(T('link_types.' + l.type)) + '</span><br>'
                + (l.url ? '<a href="' + window.PO_ROOT + esc(l.url) + '">' + esc(l.label) + '</a>' : esc(l.label)) + '</td>'
                + (d.can_register ? '<td class="num"><button type="button" class="btn btn-secondary" data-unlink="' + l.id + '" aria-label="' + esc(T('view.unlink')) + '">&times;</button></td>' : '') + '</tr>').join('') + '</tbody></table>'
              : '<div class="po-empty small">' + esc(T('view.no_links')) + '</div>';
            $('poLinks').querySelectorAll('[data-unlink]').forEach(b => b.addEventListener('click', async () => {
                const r = await post({ action: 'unlink', id: po.id, link_id: b.dataset.unlink });
                if (r.success) { drawLinks(r.links); history(); } else toast(r.error, 'error');
            }));
        };
        drawLinks(po.links);

        async function history() {
            const h = await get({ action: 'history', id: po.id });
            if (!h.success) return;
            const special = ['registered', 'number', 'original', 'document_added', 'link_added', 'link_removed', 'lines', 'approval', 'approval_record', 'approval_pdf', 'sent_to_supplier', 'assets_made', 'stock_booked', 'received',
                             'main_contact', 'org_added', 'org_removed', 'org_changed', 'added_to_suppliers'];   // #603
            $('poHistory').innerHTML = h.history.length ? h.history.map(x => {
                const field = special.includes(x.field) ? T('history.' + x.field) : T('history.changed', { field: T('field.' + x.field.replace(/_id$/, '').replace('customer_tenant', 'company').replace('customer_user', 'person')) });
                const val = x.old != null && x.new != null ? T('history.from_to', { old: x.old, new: x.new }) : (x.new != null ? x.new : (x.old || ''));
                return '<li><strong>' + esc(field) + '</strong>' + (val ? ': ' + esc(val) : '') + '<span class="po-dim">' + esc(when(x.when)) + (x.by ? ' &middot; ' + esc(x.by) : '') + '</span></li>';
            }).join('') : '<li class="po-dim">' + esc(T('view.no_history')) + '</li>';
        }
        history();

        if ($('poUpload')) $('poUpload').addEventListener('submit', async (e) => {
            e.preventDefault();
            const fd = new FormData(e.target);
            fd.append('action', 'upload');
            fd.append('id', po.id);
            const r = await (await fetch(API, { method: 'POST', body: fd })).json();
            if (r.success) initView(); else toast(r.error, 'error');
        });
        if ($('poLinkOpen')) $('poLinkOpen').addEventListener('click', () => linkSearchDialog(po, drawLinks, history));
        // Discussion #603: a document opens in the shared viewer, in a window you can drag and
        // resize (FilesViewer.openUrl) - the same viewer tickets and Documents panels use. A type
        // it cannot show, or no viewer on the page, falls back to the download link.
        document.querySelectorAll('[data-po-doc]').forEach(a => a.addEventListener('click', (e) => {
            if (!window.FilesViewer || e.ctrlKey || e.metaKey || e.shiftKey) return;
            const dl = API + '?action=download&id=' + po.id + '&item=' + a.dataset.poDoc;
            const w = window.FilesViewer.openUrl({ name: a.dataset.poDocName, src: dl + '&inline=1', downloadUrl: dl, key: 'po-doc-' + a.dataset.poDoc });
            if (w) e.preventDefault();
        }));
        wireApproval(d.approval, po);
        if (d.parties_ready) wireOrgCards(d, po, history);   // #603 part 1
        if (d.send) wireSend(d);   // 7.0.0 stage 3
        if ($('poAskAi')) { window.PoAssistant.bind({ poId: po.id }); $('poAskAi').addEventListener('click', () => window.PoAssistant.open()); }   // 7.0.0 stage 4
        wireLines(d);              // 7.0.0 stage 3: lines into assets and stock, what arrived
        if ($('poComplete')) $('poComplete').addEventListener('click', async () => {   // GH #614
            const ok = await window.showConfirm({ title: T('view.complete_title', { number: po.number }), message: T('view.complete_confirm', { status: d.complete_status.name }), okLabel: T('view.complete') });
            if (!ok) return;
            const r = await post({ action: 'complete', id: po.id });
            if (!r.success) { toast(r.error, 'error'); return; }
            toast(T('view.completed', { status: d.complete_status.name }));
            location.reload();
        });
        if ($('poDelete')) $('poDelete').addEventListener('click', async () => {
            const okd = await window.showConfirm({ title: T('view.delete_title', { number: po.number }), message: T('view.delete_body'), okLabel: T('view.delete'), okClass: 'danger' });
            if (!okd) return;
            const r = await post({ action: 'delete', id: po.id });
            if (r.success) location.href = './'; else toast(r.error, 'error');
        });
    }

    // ------------------------------------------------------------------ approval (7.0.0 stage 2)
    /**
     * The Approval card: send it, where it stands step by step, who it waits on, and the
     * sign-offs. Every action goes to api/purchase-orders/po.php; the service decides who may.
     */
    function approvalCard(ap, po) {
        if (!ap || !ap.ready) return '';
        const A = (k, p) => T('approval.' + k, p);
        const a = ap.approval;
        let h = '<div class="po-card po-approval" id="poApproval"><div class="po-card-head"><h2>' + esc(A('title')) + '</h2>';
        if (a) h += '<span class="po-badge ' + (a.status === 'approved' ? 'good' : (a.status === 'rejected' ? 'danger' : (a.status === 'returned' ? 'warn' : 'accent'))) + '">' + esc(A('status_' + a.status)) + '</span>';
        h += '</div>';
        const open = a && (a.status === 'pending' || a.status === 'returned');
        if (!open && ap.can_send) {
            h += a ? '' : '<p class="po-dim">' + esc(A('not_sent')) + '</p>';
            if (!ap.chains.length) h += '<p class="po-hint">' + esc(A('no_chains')) + '</p>';
            else h += '<div class="po-inline">' + (ap.chains.length > 1 ? '<label>' + esc(A('chain_label')) + ' <select id="poChain"><option value="">' + esc(A('chain_auto')) + '</option>'
                    + ap.chains.map(c => '<option value="' + c.id + '">' + esc(c.name) + '</option>').join('') + '</select></label>' : '')
                    + '<button type="button" class="btn btn-primary" id="poSend">' + esc(A('send')) + '</button></div>';
        } else if (!a) {
            h += '<p class="po-dim">' + esc(A('not_sent')) + '</p>';
        }
        if (a) {
            h += '<div class="po-dim">' + esc(A('chain', { name: a.chain || '' })) + '</div><ol class="po-steps">'
                + a.steps.map(st => '<li class="po-step ' + esc(st.state) + '"><span class="po-step-dot" aria-hidden="true"></span><div><strong>'
                    + esc(st.name || A('step', { n: st.no })) + '</strong> <span class="po-dim">' + esc(A('who_' + st.who)) + '</span>'
                    + '<div class="po-dim">' + esc(A('state_' + st.state)) + (st.skip_detail ? ' - ' + esc(st.skip_detail) : '') + '</div></div></li>').join('')
                + '</ol>';
            if (ap.changed && ap.changed.length) {
                h += '<div class="po-hint warn">' + esc(A('changed_since')) + ' ' + ap.changed.map(c => esc(c[0] + ': ' + (c[1] || '-') + ' -> ' + (c[2] || '-'))).join('; ') + '</div>';
            }
            if (ap.record) {
                // slice 6: the signed record (written by the server) and its PDF.
                h += '<div class="po-record"><strong>' + esc(A(a.status === 'rejected' ? 'record_rejected' : 'record')) + '</strong> '
                    + '<a href="' + API + '?action=download&id=' + po.id + '&item=' + ap.record.item_id + '">' + esc(A('record_page')) + '</a>'
                    + (ap.record.pdf_item_id ? ' &middot; <a href="' + API + '?action=download&id=' + po.id + '&item=' + ap.record.pdf_item_id + '">' + esc(A('record_pdf_copy')) + '</a>' : '')
                    + ' &middot; <button type="button" class="btn btn-secondary" id="poRecordPdf">' + esc(A('record_pdf')) + '</button>'
                    + '<div class="po-dim">' + esc(A('fingerprint')) + ' <code>' + esc(ap.record.sha256) + '</code></div></div>';
            }
            if (a.status === 'pending') {
                if (a.mode === 'team') h += '<div>' + esc(A('votes', { n: a.approvals, need: a.approvals_required })) + '</div>';
                if (a.waiting_on_names.length) h += '<div>' + esc(A('waiting_on', { names: a.waiting_on_names.join(', ') })) + '</div>';
                if (a.stuck) h += '<div class="po-hint warn">' + esc(A('stuck')) + '</div>';
            }
            const btns = [];
            if (ap.can_decide) btns.push(['approved', 'btn-primary', A('approve')], ['returned', 'btn-secondary', A('return')], ['rejected', 'btn-secondary', A('reject')]);
            let row = btns.map(b => '<button type="button" class="btn ' + b[1] + '" data-decide="' + b[0] + '">' + esc(b[2]) + '</button>').join('');
            if (ap.can_resubmit) row += '<button type="button" class="btn btn-primary" id="poResubmit">' + esc(A('resubmit')) + '</button>';
            if (ap.can_remind) row += '<button type="button" class="btn btn-secondary" id="poRemind">' + esc(A('remind')) + '</button>';
            if (ap.can_withdraw) row += '<button type="button" class="btn btn-secondary" id="poWithdraw">' + esc(A('withdraw')) + '</button>';
            if (ap.can_override) row += '<button type="button" class="btn btn-secondary" id="poOverride">' + esc(A('override')) + '</button>';
            if (ap.can_reopen) row += '<button type="button" class="btn btn-secondary" id="poReopen">' + esc(A('reopen')) + '</button>';
            if (row) h += '<div class="po-inline po-approval-actions">' + row + '</div>';
            h += '<h3>' + esc(A('signoffs')) + '</h3>' + (a.signoffs.length
                ? '<table class="po-table"><thead><tr><th>' + esc(A('col_when')) + '</th><th>' + esc(A('col_step')) + '</th><th>' + esc(A('col_who')) + '</th><th>'
                    + esc(A('col_decision')) + '</th><th>' + esc(A('col_signed')) + '</th></tr></thead><tbody>'
                    + a.signoffs.map(x => '<tr><td>' + esc(when(x.decided_datetime)) + '</td><td>' + esc(x.step_name || A('step', { n: x.step_no })) + '</td><td>'
                        + esc(x.analyst_name || x.user_name || '') + (Number(x.is_override) ? ' <span class="po-badge">' + esc(A('override_mark')) + '</span>' : '') + '</td><td>'
                        + esc(A('decision_' + x.decision)) + (x.comment ? '<div class="po-dim">' + esc(x.comment) + '</div>' : '') + '</td><td>'
                        + esc(x.typed_name) + (x.ip_address ? '<div class="po-dim">' + esc(x.ip_address) + '</div>' : '') + '</td></tr>').join('') + '</tbody></table>'
                : '<div class="po-empty small">' + esc(A('no_signoffs')) + '</div>');
        }
        return h + '</div>';
    }

    function wireApproval(ap, po) {
        if (!ap || !ap.ready) return;
        const A = (k, p) => T('approval.' + k, p);
        const done = (r, msg) => { if (r.success) { toast(msg); initView(); } else toast(r.error, 'error'); };
        // A sign-off: the typed name in a box of its own, the note in the dialog's text box.
        const signBox = '<label class="po-field">' + esc(A('typed_name')) + '<input id="poSignName" maxlength="150" autocomplete="name"></label>';
        if ($('poSend')) $('poSend').addEventListener('click', async () => {
            const okd = await window.showConfirm({ title: A('send_title', { number: po.number }), message: A('send_body'), okLabel: A('send') });
            if (!okd) return;
            done(await post({ action: 'send_approval', id: po.id, chain_id: $('poChain') ? $('poChain').value : '' }), A('sent'));
        });
        document.querySelectorAll('#poApproval [data-decide]').forEach(b => b.addEventListener('click', () => {
            const decision = b.dataset.decide;
            window.showConfirm({
                title: A('decide_title_' + decision, { number: po.number }), message: A('decide_body'), detailHtml: signBox,
                textarea: { label: decision === 'approved' ? A('note') : A('note_required') },
                okLabel: b.textContent, okClass: decision === 'approved' ? 'primary' : 'danger',
                onConfirm: async (res) => {
                    const name = ($('poSignName') || {}).value || '';
                    const r = await post({ action: 'decide_approval', id: po.id, decision: decision, typed_name: name, comment: res.text || '' });
                    done(r, A('done_' + (r.result || decision)));
                },
            });
        }));
        if ($('poResubmit')) $('poResubmit').addEventListener('click', () => window.showConfirm({
            title: A('resubmit_title', { number: po.number }), message: A('resubmit_body'), textarea: { label: A('note') }, okLabel: A('resubmit'),
            onConfirm: async (res) => done(await post({ action: 'resubmit_approval', id: po.id, note: res.text || '' }), A('sent')),
        }));
        if ($('poReopen')) $('poReopen').addEventListener('click', () => window.showConfirm({
            title: A('reopen_title', { number: po.number }), message: A('reopen_body'), textarea: { label: A('reason') }, okLabel: A('reopen'), okClass: 'danger',
            onConfirm: async (res) => done(await post({ action: 'reopen_approval', id: po.id, reason: res.text || '' }), A('reopened')),
        }));
        if ($('poRecordPdf')) $('poRecordPdf').addEventListener('click', async () => {
            try { const doc = await recordPdf(ap.record); await doc.save(recordFileName(ap.record) + '.pdf'); }
            catch (e) { toast(A('pdf_failed'), 'error'); }
        });
        // The folder gets a PDF copy without anyone lifting a finger: the first person with
        // Register to open the PO after it finished makes it, quietly (slice 6, agreed with Ed).
        if (ap.can_save_pdf && ap.record) (async () => {
            try {
                const doc = await recordPdf(ap.record);
                const buf = new Uint8Array(await doc.output('arraybuffer'));
                let bin = '';
                for (let i = 0; i < buf.length; i += 0x8000) bin += String.fromCharCode.apply(null, buf.subarray(i, i + 0x8000));
                await post({ action: 'save_approval_pdf', id: po.id, pdf_base64: btoa(bin) });
            } catch (e) { console.warn('signed approval PDF copy not saved', e); }
        })();
        if ($('poRemind')) $('poRemind').addEventListener('click', async () => {
            const r = await post({ action: 'remind_approval', id: po.id });
            done(r, A('reminded', { n: r.told || 0 }));
        });
        if ($('poWithdraw')) $('poWithdraw').addEventListener('click', () => window.showConfirm({
            title: A('withdraw_title', { number: po.number }), message: A('withdraw_body'), textarea: { label: A('reason') }, okLabel: A('withdraw'), okClass: 'danger',
            onConfirm: async (res) => done(await post({ action: 'withdraw_approval', id: po.id, reason: res.text || '' }), A('status_withdrawn')),
        }));
        if ($('poOverride')) $('poOverride').addEventListener('click', () => window.showConfirm({
            title: A('override_title', { number: po.number }), message: A('override_body'),
            detailHtml: '<div class="po-seg"><label><input type="radio" name="poOvr" value="approved" checked> ' + esc(A('override_approve')) + '</label><label><input type="radio" name="poOvr" value="rejected"> ' + esc(A('override_reject')) + '</label></div>' + signBox,
            textarea: { label: A('reason') }, okLabel: A('override'), okClass: 'danger',
            onConfirm: async (res) => {
                const pick = document.querySelector('input[name=poOvr]:checked');
                const r = await post({ action: 'override_approval', id: po.id, decision: pick ? pick.value : 'approved', typed_name: ($('poSignName') || {}).value || '', reason: res.text || '' });
                done(r, A('done_' + (r.result || 'approved')));
            },
        }));
    }

    // ------------------------------------------------------------------ the signed record's PDF (slice 6)
    const recordFileName = (rec) => (rec.data.outcome === 'rejected' ? 'Rejected - ' : 'Signed approval - ') + rec.data.number;
    /**
     * The PDF of the signed record, drawn from the record's OWN data (never from the live
     * PO), with the one PDF writer so every language prints. It carries the record's
     * fingerprint; the server-written page stays the authoritative copy.
     */
    async function recordPdf(rec) {
        const d = rec.data;
        const allText = JSON.stringify(d);
        const doc = await window.FitsmPdf.create({ unit: 'mm', format: 'a4', orientation: 'portrait' }, allText);
        const A = (k, p) => T('approval.' + k, p);
        doc.setProperties({ title: recordFileName(rec), subject: d.number, author: 'FreeITSM' });
        try { doc.pk.info.CreationDate = new Date(String(d.finished_utc).replace(' ', 'T') + 'Z'); } catch (e) { /* the date is a nicety */ }
        doc.setFont('helvetica', 'bold'); doc.setFontSize(16);
        doc.text(doc.splitTextToSize((d.outcome === 'rejected' ? A('pdf_rejected') : A('pdf_approved')) + ': ' + d.number, 180), 15, 20);
        doc.setFont('helvetica', 'normal'); doc.setFontSize(11);
        doc.text(doc.splitTextToSize(String(d.title || ''), 180), 15, 28);
        const fact = (k, v) => v === null || v === undefined || v === '' ? null : [k, String(v)];
        const facts = [fact(T('field.direction'), T('direction.' + d.direction)), fact(T('field.party_type'), d.party), fact(T('field.their_reference'), d.their_reference),
            fact(T('field.po_date'), d.po_date), fact(T('field.total'), d.total !== null ? money(d.total, d.currency) : ''), fact(T('field.category'), d.category),
            fact(T('field.cost_centre'), d.cost_centre), fact(T('field.requested_by'), d.requested_by), fact(T('field.registered_by'), d.registered_by),
            fact(A('chain_label'), d.chain), fact(A('pdf_sent_utc'), d.started_utc), fact(A('pdf_finished_utc'), d.finished_utc)].filter(Boolean);
        doc.autoTable({ startY: 36, body: facts, theme: 'plain', styles: { fontSize: 10 }, columnStyles: { 0: { fontStyle: 'bold', cellWidth: 55 } } });
        doc.autoTable({ startY: doc.lastAutoTable.finalY + 6, head: [[A('col_step'), T('field.status')]],
            body: d.steps.map(s => [A('step', { n: s.no }) + (s.name ? ': ' + s.name : ''), A('state_' + s.state) + (s.skip_detail ? ' - ' + s.skip_detail : '')]), styles: { fontSize: 9 } });
        doc.autoTable({ startY: doc.lastAutoTable.finalY + 6,
            head: [[A('col_when') + ' (UTC)', A('col_step'), A('col_decision'), A('col_who'), A('col_signed'), 'IP', A('note')]],
            body: d.signoffs.map(x => [x.when_utc, A('step', { n: x.step_no }) + (x.step ? ': ' + x.step : ''), A('decision_' + x.decision) + (x.override ? ' (' + A('override_mark') + ')' : ''),
                x.who || '', x.typed_name || '', x.ip || '', x.comment || '']), styles: { fontSize: 8 } });
        const n = doc.getNumberOfPages();
        for (let i = 1; i <= n; i++) {
            doc.setPage(i); doc.setFontSize(7); doc.setTextColor(110);
            doc.text(doc.splitTextToSize(A('pdf_footer', { sha: rec.sha256, when: d.written_utc }), 180), 15, 284);
        }
        return doc;
    }

    // ------------------------------------------------------------------ to the supplier (7.0.0 stage 3)
    /** Loads an image URL for the PDF; null when it cannot be had - a missing logo never stops a PO. */
    function loadImage(url) {
        return new Promise((resolve) => {
            if (!url) { resolve(null); return; }
            const img = new Image();
            img.onload = () => {
                try {
                    const c = document.createElement('canvas');
                    c.width = img.naturalWidth; c.height = img.naturalHeight;
                    c.getContext('2d').drawImage(img, 0, 0);
                    resolve({ data: c.toDataURL('image/png'), w: img.naturalWidth, h: img.naturalHeight });
                } catch (e) { resolve(null); }
            };
            img.onerror = () => resolve(null);
            img.src = url;
        });
    }

    /**
     * The issued PO as the supplier sees it - drawn from the PO's own data with the same PDF
     * writer as the signed record. The server files and emails exactly these bytes.
     */
    async function supplierPdf(po, send) {
        const S = (k, p) => T('send.' + k, p);
        const doc = await window.FitsmPdf.create({ unit: 'mm', format: 'a4', orientation: 'portrait' }, JSON.stringify([po, send]));
        doc.setProperties({ title: S('pdf_title') + ' ' + po.number, subject: po.number, author: send.org || 'FreeITSM' });
        let y = 15;
        const logo = await loadImage(send.logo);
        if (logo) { const h = 16, w = Math.min(60, h * logo.w / logo.h); doc.addImage(logo.data, 'PNG', 15, y, w, h); }
        doc.setFont('helvetica', 'bold'); doc.setFontSize(20);
        doc.text(S('pdf_title'), 195, y + 7, { align: 'right' });
        doc.setFontSize(12); doc.text(po.number, 195, y + 14, { align: 'right' });
        y += 26;
        doc.setFontSize(10); doc.setFont('helvetica', 'bold'); doc.text(S('pdf_from'), 15, y); doc.text(S('pdf_to'), 105, y);
        doc.setFont('helvetica', 'normal');
        doc.text(doc.splitTextToSize((send.org || '') + (send.tax_id ? '\n' + S('pdf_tax_id', { id: send.tax_id }) : ''), 85), 15, y + 5);
        const sup = send.supplier || { name: po.party, address: [] };
        // #603: the PO's main contact, under the supplier's address
        const supLines = [sup.name].concat(sup.address || []).concat(send.attention ? [S('pdf_attention', { name: send.attention })] : []);
        doc.text(doc.splitTextToSize(supLines.join('\n'), 85), 105, y + 5);
        const fromLines = doc.splitTextToSize((send.org || '') + (send.tax_id ? '\n' + S('pdf_tax_id', { id: send.tax_id }) : ''), 85).length;
        y += 10 + 5 * Math.max(1, supLines.length - 1, fromLines - 1);
        // GH #614: Bill to - the cost centre's billing details (or its parent's), so the supplier
        // invoices the right site. Nothing is printed when the cost centre has none.
        const bill = po.bill_to ? [po.bill_to.name].concat(String(po.bill_to.address || '').split('\n')).filter(v => v && v.trim()) : [];
        if (bill.length) {
            doc.setFont('helvetica', 'bold'); doc.text(S('pdf_bill_to'), 15, y);
            doc.setFont('helvetica', 'normal');
            const billText = doc.splitTextToSize(bill.join('\n'), 85);
            doc.text(billText, 15, y + 5);
            y += 9 + 5 * billText.length;
        }
        // #601: our customer number with this supplier, so they can match the order to our account.
        const facts = [[S('pdf_number'), po.number], [S('pdf_date'), date(po.po_date)], [S('pdf_customer_number'), po.supplier_customer_number || ''], [S('pdf_their_ref'), po.their_reference || ''],
                       [S('pdf_delivery'), date(po.expected_delivery_date)]].filter(f => f[1]);
        doc.autoTable({ startY: y, body: facts, theme: 'plain', styles: { fontSize: 10, cellPadding: 1 }, columnStyles: { 0: { fontStyle: 'bold', cellWidth: 40 } } });
        y = doc.lastAutoTable.finalY + 6;
        doc.setFont('helvetica', 'bold'); doc.setFontSize(12);
        doc.text(doc.splitTextToSize(po.title || '', 180), 15, y); y += 6;
        const cur = po.currency, m = (v) => money(v, cur);
        const taxed = po.total_tax != null;
        const rows = po.lines.length
            ? po.lines.map(l => [l.description, String(l.quantity), m(l.unit_price)].concat(taxed ? [l.tax_percent != null ? pctText(l.tax_percent) : '-'] : []).concat([m(l.line_total)]))
            : [[po.title, '1', m(taxed && !po.prices_include_tax ? po.total_net : po.total)].concat(taxed ? [po.tax_percent != null ? pctText(po.tax_percent) : '-'] : []).concat([m(taxed && !po.prices_include_tax ? po.total_net : po.total)])];
        doc.autoTable({ startY: y, head: [[S('pdf_item'), S('pdf_qty'), S('pdf_price')].concat(taxed ? [S('pdf_tax')] : []).concat([S('pdf_amount')])], body: rows,
            styles: { fontSize: 9 }, columnStyles: { 1: { halign: 'right' }, 2: { halign: 'right' }, 3: { halign: 'right' }, 4: { halign: 'right' } } });
        y = doc.lastAutoTable.finalY + 4;
        const totals = (taxed ? [[S('pdf_net'), m(po.total_net)], [S('pdf_tax'), m(po.total_tax)]] : []).concat([[S('pdf_total'), m(po.total)]]);
        doc.autoTable({ startY: y, body: totals, theme: 'plain', margin: { left: 120 }, styles: { fontSize: 10, halign: 'right', cellPadding: 1 }, columnStyles: { 0: { fontStyle: 'bold' } },
            didParseCell: (c) => { if (c.row.index === totals.length - 1) c.cell.styles.fontStyle = 'bold'; } });
        y = doc.lastAutoTable.finalY + 8;
        if (send.terms) {
            doc.setFont('helvetica', 'bold'); doc.setFontSize(10); doc.text(S('pdf_terms'), 15, y); y += 5;
            doc.setFont('helvetica', 'normal'); doc.setFontSize(9);
            const lines = doc.splitTextToSize(send.terms, 180);
            lines.forEach(line => { if (y > 280) { doc.addPage(); y = 15; } doc.text(line, 15, y); y += 4.2; });
        }
        const n = doc.getNumberOfPages();
        for (let i = 1; i <= n; i++) { doc.setPage(i); doc.setFontSize(8); doc.setTextColor(110); doc.text(S('pdf_footer', { number: po.number }), 105, 290, { align: 'center' }); }
        return doc;
    }

    function wireSend(d) {
        const po = d.po, send = d.send;
        const fileName = T('send.pdf_title') + ' ' + po.number + '.pdf';
        if ($('poPdf')) $('poPdf').addEventListener('click', async () => { (await supplierPdf(po, send)).save(fileName); });
        // TRAP: not 'poSend' - that is the approval card's Send for approval button (7.0.0 stage 2).
        if (!$('poSupplierSend')) return;
        $('poSupplierSend').addEventListener('click', () => {
            if (!send.mailbox) { toast(T('send.no_mailbox'), 'error'); return; }
            const S = (k, p) => T('send.' + k, p);
            const box = document.createElement('div');
            box.className = 'modal active';
            box.setAttribute('aria-hidden', 'false');
            box.innerHTML = '<div class="modal-content po-set-modal"><div class="modal-header">' + esc(S('title', { number: po.number })) + '</div><div class="modal-body">'
                + '<div class="form-group"><label for="poSendTo">' + esc(S('to')) + '</label><input type="text" id="poSendTo" list="poSendToList" value="' + esc(send.to.length ? send.to[0].email : '') + '">'
                + '<datalist id="poSendToList">' + send.to.map(c => '<option value="' + esc(c.email) + '">' + esc(c.name) + '</option>').join('') + '</datalist><p class="po-set-hint">' + esc(S('to_hint')) + '</p></div>'
                // #603: copy the other organisations' contacts - ticked per send, none by default
                + ((send.copy || []).length ? '<div class="form-group"><label>' + esc(S('copy')) + '</label><div class="po-send-copy">' + send.copy.map((c, i) => '<label class="po-set-check"><input type="checkbox" data-copy="' + i + '"> '
                    + esc(c.org + (c.role ? ' (' + c.role + ')' : '') + ' - ' + (c.name ? c.name + ', ' : '') + c.email) + '</label>').join('') + '</div></div>' : '')
                + '<div class="form-group"><div class="po-send-msg-h"><label for="poSendMsg">' + esc(S('message')) + '</label>'
                // 7.0.0 stage 4: the assistant drafts the message, from what the supplier will see anyway
                + (d.ask_ai ? '<button type="button" class="btn btn-secondary po-send-draft" id="poSendDraft" title="' + esc(S('draft_hint')) + '">' + esc(S('draft')) + '</button>' : '')
                + '</div><textarea id="poSendMsg" rows="6"></textarea></div>'
                + '<p class="po-set-hint">' + esc(S('from', { mailbox: send.mailbox })) + '</p></div>'
                + '<div class="modal-footer"><button type="button" class="btn btn-secondary" data-x="1">' + esc(window.t('common.cancel')) + '</button><button type="button" class="btn btn-primary" id="poSendGo">' + esc(S('button')) + '</button></div></div>';
            document.body.appendChild(box);
            const close = () => box.remove();
            box.addEventListener('click', (e) => { if (e.target === box || e.target.closest('[data-x]')) close(); });
            $('poSendTo').focus();
            if ($('poSendDraft')) $('poSendDraft').addEventListener('click', async () => {
                const b = $('poSendDraft');
                b.disabled = true; b.textContent = S('drafting');
                try {
                    const r = await (await fetch(window.PO_ROOT + 'api/purchase-orders/assistant.php', { method: 'POST', headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ action: 'draft_email', po_id: po.id, to: $('poSendTo').value }) })).json();
                    if (!r.success) toast(r.error, 'error');
                    else if (r.ai_error) toast(r.ai_error === 'not_configured' ? T('assistant.not_configured') : T('assistant.unreachable', { detail: r.detail || '' }), 'error');
                    else { $('poSendMsg').value = r.text; $('poSendMsg').focus(); }
                } catch (e) { console.error('PO draft email:', e); toast(String(e), 'error'); }
                b.disabled = false; b.textContent = S('draft');
            });
            $('poSendGo').addEventListener('click', async () => {
                $('poSendGo').disabled = true;
                try {
                    const buf = new Uint8Array(await (await supplierPdf(po, send)).output('arraybuffer'));
                    let bin = '';
                    for (let i = 0; i < buf.length; i += 0x8000) bin += String.fromCharCode.apply(null, buf.subarray(i, i + 0x8000));
                    const to = [$('poSendTo').value].concat(Array.from(box.querySelectorAll('[data-copy]:checked')).map(x => send.copy[Number(x.dataset.copy)].email)).filter(Boolean).join(';');
                    const r = await post({ action: 'send_to_supplier', id: po.id, to: to, message: $('poSendMsg').value, pdf_base64: btoa(bin) });
                    if (!r.success) { toast(r.error, 'error'); $('poSendGo').disabled = false; return; }
                    toast(S('sent', { to: r.to.join(', ') }));
                    close();
                    location.reload();
                } catch (e) { toast(String(e), 'error'); $('poSendGo').disabled = false; }
            });
        });
    }

    // ------------------------------------------------------------------ organisations and contacts (#603 part 1)
    /**
     * The Contacts card: the PO's supplier's contacts (Contracts -> Suppliers -> Contacts), each
     * with their roles, an email link and a phone link, and the PO's MAIN CONTACT - the one Send
     * fills in and the PDF names. Only for a supplier from the directory (a one-off has none).
     */
    const P = (k, p) => T('parties.' + k, p);
    function contactsCardHtml(d, po) {
        if (po.party_type !== 'supplier' || !po.supplier_id) return '';
        const page = d.can_contracts ? '<a href="' + window.PO_ROOT + 'contracts/suppliers/view/?id=' + po.supplier_id + '">' + esc(P('supplier_page')) + ' &rarr;</a>' : '';
        const rows = (po.contacts || []).map(c => {
            const main = c.id === po.main_contact_id;
            const phone = c.direct_dial || c.mobile || c.switchboard;
            return '<tr><td><strong>' + esc(c.name) + '</strong>' + (main ? ' <span class="po-badge accent">' + esc(P('main')) + '</span>' : '')
                + (c.job_title ? '<div class="po-dim">' + esc(c.job_title) + '</div>' : '')
                + (c.roles.length ? '<div>' + c.roles.map(r => '<span class="po-role-pill">' + esc(r.name) + '</span>').join('') + '</div>' : '') + '</td>'
                + '<td>' + (c.email ? '<a href="mailto:' + esc(c.email) + '">' + esc(c.email) + '</a>' : '') + (phone ? '<div><a href="tel:' + esc(phone.replace(/[^\d+]/g, '')) + '">' + esc(phone) + '</a></div>' : '') + '</td>'
                + (d.can_register ? '<td class="num">' + (main ? '<button type="button" class="btn btn-secondary" data-main-contact="0">' + esc(P('main_clear')) + '</button>'
                    : '<button type="button" class="btn btn-secondary" data-main-contact="' + c.id + '">' + esc(P('main_make')) + '</button>') + '</td>' : '') + '</tr>';
        }).join('');
        return '<div class="po-card" id="poContactsCard"><div class="po-card-head"><h2>' + esc(P('contacts')) + '</h2>' + page + '</div>'
            + (rows ? '<table class="po-table"><tbody>' + rows + '</tbody></table>' : '<div class="po-empty small">' + esc(P('no_contacts')) + '</div>') + '</div>';
    }

    /**
     * The Other organisations card: who else is involved (a reseller, the manufacturer, an
     * installer), each with a role and a contact. They carry no money - only the supplier is
     * paid on a PO (discussion #603, answer 1a). Hidden when the setting is off and none are on it.
     */
    function partiesHtml(d, po, parties) {
        if (!d.other_orgs && !parties.length) return '';
        const add = d.can_register && d.other_orgs ? '<button type="button" class="btn btn-secondary" id="poPartyAdd">' + esc(P('add')) + '</button>' : '';
        const rows = parties.map(p => {
            const who = p.name ? (p.supplier_id && d.can_contracts ? '<a href="' + window.PO_ROOT + 'contracts/suppliers/view/?id=' + p.supplier_id + '">' + esc(p.name) + '</a>' : esc(p.name)) : '<span class="po-dim">' + esc(P('removed')) + '</span>';
            const c = p.contact;
            return '<tr><td><span class="po-dim">' + esc(p.role || P('no_role')) + '</span><br><strong>' + who + '</strong>'
                + (p.one_off ? ' <span class="po-badge">' + esc(P('one_off')) + '</span>' : '') + '</td>'
                + '<td>' + (c ? esc(c.name) + (c.email ? '<div><a href="mailto:' + esc(c.email) + '">' + esc(c.email) + '</a></div>' : '')
                    + (c.phone ? '<div><a href="tel:' + esc(c.phone.replace(/[^\d+]/g, '')) + '">' + esc(c.phone) + '</a></div>' : '') : '') + '</td>'
                + (d.can_register ? '<td class="num po-line-btns">' + (p.one_off ? '<button type="button" class="btn btn-secondary" data-party-supplier="' + p.id + '" title="' + esc(P('to_supplier_hint')) + '">' + esc(P('to_supplier')) + '</button>' : '')
                    + '<button type="button" class="btn btn-secondary" data-party-edit="' + p.id + '">' + esc(window.t('common.edit')) + '</button>'
                    + '<button type="button" class="btn btn-secondary" data-party-remove="' + p.id + '" aria-label="' + esc(P('remove')) + '">&times;</button></td>' : '') + '</tr>';
        }).join('');
        return '<div class="po-card" id="poPartiesCard"><div class="po-card-head"><h2>' + esc(P('title')) + '</h2>' + add + '</div>'
            + (rows ? '<table class="po-table"><tbody>' + rows + '</tbody></table>' : '<div class="po-empty small">' + esc(P('none')) + '</div>') + '</div>';
    }

    function wireOrgCards(d, po, history) {
        let parties = po.parties || [];
        const draw = () => {
            $('poPartiesBox').innerHTML = partiesHtml(d, po, parties);
            if ($('poPartyAdd')) $('poPartyAdd').addEventListener('click', () => partyDialog(d, po, null, done));
        };
        const done = (list) => { parties = list; draw(); history(); };
        draw();
        $('poPartiesBox').addEventListener('click', async (e) => {
            const ed = e.target.closest('[data-party-edit]'), rm = e.target.closest('[data-party-remove]'), sup = e.target.closest('[data-party-supplier]');
            if (ed) partyDialog(d, po, parties.find(p => p.id === Number(ed.dataset.partyEdit)), done);
            if (rm) {
                const p = parties.find(x => x.id === Number(rm.dataset.partyRemove));
                if (!p || !(await window.showConfirm({ title: P('remove'), message: P('remove_confirm', { name: p.name || P('removed') }), okLabel: P('remove'), okClass: 'danger' }))) return;
                const r = await post({ action: 'party_remove', id: po.id, party_id: p.id });
                if (r.success) done(r.parties); else toast(r.error, 'error');
            }
            if (sup) {
                const r = await post({ action: 'party_to_supplier', id: po.id, party_id: Number(sup.dataset.partySupplier) });
                if (!r.success) { toast(r.error, 'error'); return; }
                toast(P(r.existing ? 'to_supplier_existing' : 'to_supplier_done'));
                done(r.parties);
            }
        });
        // The main contact, and the PO's own one-off organisation into the directory: both
        // change what the page shows above, so the page is drawn again.
        document.querySelectorAll('[data-main-contact]').forEach(b => b.addEventListener('click', async () => {
            const r = await post({ action: 'main_contact', id: po.id, contact_id: Number(b.dataset.mainContact) || 0 });
            if (r.success) initView(); else toast(r.error, 'error');
        }));
        if ($('poOwnToSupplier')) $('poOwnToSupplier').addEventListener('click', async () => {
            const okd = await window.showConfirm({ title: P('to_supplier'), message: P('to_supplier_confirm', { name: po.party }), okLabel: P('to_supplier') });
            if (!okd) return;
            const r = await post({ action: 'own_to_supplier', id: po.id });
            if (!r.success) { toast(r.error, 'error'); return; }
            toast(P(r.existing ? 'to_supplier_existing' : 'to_supplier_done'));
            initView();
        });
    }

    /** Add or change an organisation: its role, a supplier from the directory or a one-off, and a contact. */
    function partyDialog(d, po, p, done) {
        const roles = (d.org_roles || []).slice();
        if (p && p.role_id && !roles.some(r => r.id === p.role_id)) roles.push({ id: p.role_id, name: p.role || '?' });   // a retired role stays on its row
        const oneOff = p ? !p.supplier_id && !!p.name : false;
        const box = document.createElement('div');
        box.className = 'modal active';
        box.setAttribute('aria-hidden', 'false');
        box.innerHTML = '<div class="modal-content po-set-modal"><div class="modal-header">' + esc(p ? P('edit_title') : P('add_title')) + '</div><div class="modal-body">'
            + '<div class="form-group"><label for="poPtRole">' + esc(P('role')) + '</label><select id="poPtRole">' + (roles.length ? '' : '<option value=""></option>')
                + roles.map(r => '<option value="' + r.id + '"' + (p && p.role_id === r.id ? ' selected' : '') + '>' + esc(r.name) + '</option>').join('') + '</select></div>'
            + '<div class="form-group po-pt-kind"><label class="po-set-check"><input type="radio" name="poPtKind" value="supplier"' + (oneOff ? '' : ' checked') + '> ' + esc(P('kind_supplier')) + '</label>'
                + '<label class="po-set-check"><input type="radio" name="poPtKind" value="other"' + (oneOff ? ' checked' : '') + '> ' + esc(P('kind_other')) + '</label></div>'
            + '<div id="poPtSup"><div class="form-group po-pick"><label for="poPtSupQ">' + esc(P('supplier')) + '</label><input type="text" id="poPtSupQ" autocomplete="off" placeholder="' + esc(P('supplier_ph')) + '" value="' + esc(p && p.supplier_id ? p.name : '') + '">'
                + '<input type="hidden" id="poPtSupId" value="' + esc(p && p.supplier_id ? p.supplier_id : '') + '"><div class="po-pick-list" id="poPtSupList" hidden></div></div>'
                + '<div class="form-group"><label for="poPtContact">' + esc(P('contact')) + '</label><select id="poPtContact"><option value="">' + esc(P('contact_none')) + '</option></select></div></div>'
            + '<div id="poPtOther"><div class="form-group"><label for="poPtName">' + esc(P('name')) + '</label><input type="text" id="poPtName" maxlength="255" autocomplete="off" value="' + esc(oneOff ? p.name : '') + '"></div>'
                + '<div class="form-group"><label for="poPtCName">' + esc(P('contact_name')) + '</label><input type="text" id="poPtCName" maxlength="150" autocomplete="off" value="' + esc(oneOff ? p.contact_name : '') + '"></div>'
                + '<div class="form-group"><label for="poPtCEmail">' + esc(P('contact_email')) + '</label><input id="poPtCEmail" type="email" maxlength="255" autocomplete="off" value="' + esc(oneOff ? p.contact_email : '') + '"></div>'
                + '<div class="form-group"><label for="poPtCPhone">' + esc(P('contact_phone')) + '</label><input type="text" id="poPtCPhone" maxlength="50" autocomplete="off" value="' + esc(oneOff ? p.contact_phone : '') + '"></div></div>'
            + '<p class="po-set-hint">' + esc(P('no_money')) + '</p></div>'
            + '<div class="modal-footer"><button type="button" class="btn btn-secondary" data-x="1">' + esc(window.t('common.cancel')) + '</button><button type="button" class="btn btn-primary" id="poPtSave">' + esc(window.t('common.save')) + '</button></div></div>';
        document.body.appendChild(box);
        const close = () => box.remove();
        box.addEventListener('click', (e) => { if (e.target === box || e.target.closest('[data-x]')) close(); });
        const kind = () => box.querySelector('[name=poPtKind]:checked').value;
        const showKind = () => { $('poPtSup').hidden = kind() !== 'supplier'; $('poPtOther').hidden = kind() !== 'other'; };
        box.querySelectorAll('[name=poPtKind]').forEach(r => r.addEventListener('change', showKind));
        showKind();
        // A supplier's contacts, once one is chosen.
        const contacts = async (sid, keep) => {
            $('poPtContact').innerHTML = '<option value="">' + esc(P('contact_none')) + '</option>';
            if (!sid) return;
            const r = await get({ action: 'supplier_contacts', supplier_id: sid });
            (r.success ? r.items : []).forEach(c => $('poPtContact').insertAdjacentHTML('beforeend', '<option value="' + c.id + '"' + (c.id === keep ? ' selected' : '') + '>'
                + esc(c.name + (c.roles.length ? ' - ' + c.roles.map(x => x.name).join(', ') : '')) + '</option>'));
        };
        if (p && p.supplier_id) contacts(p.supplier_id, p.contact_id);
        // The supplier search - the same list and look as the PO form's pickers.
        let t2, seq = 0;
        const q = $('poPtSupQ'), list = $('poPtSupList');
        q.addEventListener('blur', () => setTimeout(() => { list.hidden = true; }, 150));
        q.addEventListener('input', () => {
            $('poPtSupId').value = '';
            contacts(null);
            clearTimeout(t2);
            t2 = setTimeout(async () => {
                const mine = ++seq;
                const r = await get({ action: 'suppliers', q: q.value.trim() });
                if (mine !== seq || document.activeElement !== q) return;
                const items = (r.success ? r.items : []).filter(s => s.id !== po.supplier_id);   // never its own supplier
                list.innerHTML = items.map(i => '<button type="button" data-id="' + i.id + '" data-name="' + esc(i.name) + '"><span>' + esc(i.name) + '</span>' + (i.sub ? '<small>' + esc(i.sub) + '</small>' : '') + '</button>').join('');
                list.hidden = !list.innerHTML;
                placeList(q, list);
                list.querySelectorAll('button').forEach(b => b.addEventListener('mousedown', (e) => {
                    e.preventDefault();
                    $('poPtSupId').value = b.dataset.id; q.value = b.dataset.name; list.hidden = true;
                    contacts(Number(b.dataset.id));
                }));
            }, 200);
        });
        $('poPtSave').addEventListener('click', async () => {
            const body = { action: 'party_save', id: po.id, party_id: p ? p.id : 0, role_id: $('poPtRole').value };
            if (kind() === 'supplier') Object.assign(body, { supplier_id: $('poPtSupId').value, contact_id: $('poPtContact').value });
            else Object.assign(body, { name: $('poPtName').value, contact_name: $('poPtCName').value, contact_email: $('poPtCEmail').value, contact_phone: $('poPtCPhone').value });
            const r = await post(body);
            if (!r.success) { toast(r.error, 'error'); return; }
            close();
            toast(T('form.saved'));
            done(r.parties);
        });
    }

    // ------------------------------------------------------------------ linking: the search (7.0.0)
    /**
     * Link on the Linked records card: a dialog, like the ticket's Link to... pickers - choose
     * what kind of record, type to search (the latest ones show before you type), and click one
     * (or the arrow keys and Enter) to link it. It links by the record's id, so a pick is never
     * re-read as something else; the service (linkSearch) offers only records this person could
     * see and link, minus those already on the PO. Typing an exact number and pressing Link
     * still works, as before.
     */
    function linkSearchDialog(po, drawLinks, history) {
        const box = dialogBox(T('view.link_title', { number: po.number }),
            '<div class="form-group"><label for="poLinkType">' + esc(T('view.link_type')) + '</label><select id="poLinkType">'
            + ['ticket', 'change', 'project', 'asset', 'software_licence'].map(k => '<option value="' + k + '">' + esc(T('link_types.' + k)) + '</option>').join('') + '</select></div>'
            + '<div class="form-group"><label for="poLinkQ">' + esc(T('view.link_search_label')) + '</label><input type="text" id="poLinkQ" placeholder="' + esc(T('view.link_search')) + '" autocomplete="off"></div>'
            + '<div class="po-link-results" id="poLinkList" role="listbox" aria-label="' + esc(T('view.link_search_label')) + '"></div>', T('view.link'));
        box.querySelector('.modal-content').classList.add('po-link-modal');
        const type = box.querySelector('#poLinkType'), q = box.querySelector('#poLinkQ'), list = box.querySelector('#poLinkList'), ok = box.querySelector('[data-ok]');
        let timer = null, seq = 0, items = [], at = -1;
        const link = async (body) => {
            ok.disabled = true;
            const r = await post(Object.assign({ action: 'link', id: po.id, type: type.value }, body));
            ok.disabled = false;
            if (r.success) { box.remove(); drawLinks(r.links); history(); toast(T('view.linked')); } else toast(r.error, 'error');
        };
        const draw = () => {
            list.innerHTML = items.length
                ? items.map((it, i) => '<button type="button" role="option" data-i="' + i + '"' + (i === at ? ' class="active" aria-selected="true"' : '') + '><span>' + esc(it.label) + '</span>'
                    + (it.sub ? '<small>' + esc(it.sub) + '</small>' : '') + '</button>').join('')
                : '<div class="po-pick-none">' + esc(T('view.link_none')) + '</div>';
            list.querySelectorAll('[data-i]').forEach(b => b.addEventListener('click', () => link({ entity_id: items[+b.dataset.i].id })));
            const act = list.querySelector('.active');
            if (act) act.scrollIntoView({ block: 'nearest' });
        };
        const search = () => {
            clearTimeout(timer);
            timer = setTimeout(async () => {
                const mine = ++seq;
                const r = await get({ action: 'link_search', id: po.id, type: type.value, q: q.value.trim() });
                if (mine !== seq) return;   // an older answer arriving late
                items = r.success ? r.items : []; at = -1;
                draw();
            }, 200);
        };
        q.addEventListener('input', search);
        q.addEventListener('keydown', (e) => {
            if ((e.key === 'ArrowDown' || e.key === 'ArrowUp') && items.length) { e.preventDefault(); at = (at + (e.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length; draw(); }
            else if (e.key === 'Enter') { e.preventDefault(); if (at >= 0) link({ entity_id: items[at].id }); else if (q.value.trim()) link({ ref: q.value.trim() }); }
            else if (e.key === 'Escape') box.remove();
        });
        type.addEventListener('change', () => { q.value = ''; q.focus(); search(); });
        // Link with a typed exact number (no pick) - the old way, still there.
        ok.addEventListener('click', () => { if (at >= 0) link({ entity_id: items[at].id }); else if (q.value.trim()) link({ ref: q.value.trim() }); else q.focus(); });
        q.focus();
        search();
    }

    // ------------------------------------------------------------------ lines into assets and stock (7.0.0 stage 3)
    /** A small dialog in the house look; returns its root. Buttons with data-x close it. */
    /**
     * Opens a search box's results list downwards, or - when there is not room for it below the
     * box but there is more room above (the box is near the bottom of the screen) - upwards,
     * sitting right on top of the box. Call it each time the list is shown (it is measured).
     */
    function placeList(input, list) {
        list.classList.remove('up');
        list.style.bottom = '';
        if (list.hidden) return;
        const box = input.getBoundingClientRect();
        const need = Math.min(list.scrollHeight, 240) + 8;   // .po-pick-list's max-height, and a little air
        const below = window.innerHeight - box.bottom, above = box.top;
        if (below >= need || above <= below) return;
        const host = (list.offsetParent || list.parentElement).getBoundingClientRect();
        list.classList.add('up');
        list.style.bottom = Math.round(host.bottom - box.top + 4) + 'px';
    }

    function dialogBox(title, bodyHtml, okLabel) {
        const box = document.createElement('div');
        box.className = 'modal active';
        box.setAttribute('aria-hidden', 'false');
        box.innerHTML = '<div class="modal-content po-set-modal"><div class="modal-header">' + esc(title) + '</div><div class="modal-body">' + bodyHtml + '</div>'
            + '<div class="modal-footer"><button type="button" class="btn btn-secondary" data-x="1">' + esc(window.t('common.cancel')) + '</button><button type="button" class="btn btn-primary" data-ok="1">' + esc(okLabel) + '</button></div></div>';
        document.body.appendChild(box);
        box.addEventListener('click', (e) => { if (e.target === box || e.target.closest('[data-x]')) box.remove(); });
        return box;
    }

    function wireLines(d) {
        const po = d.po;
        const lineOf = (id) => po.lines.find(l => l.id === Number(id));
        const card = $('poLinesCard');
        if (!card) return;
        card.addEventListener('click', async (e) => {
            const a = e.target.closest('[data-line-assets]'), s = e.target.closest('[data-line-stock]');
            if (a) assetsDialog(lineOf(a.dataset.lineAssets));
            if (s) stockDialog(lineOf(s.dataset.lineStock));
        });
        if ($('poReceive')) $('poReceive').addEventListener('click', () => {
            const box = dialogBox(T('lines.receive_title'), '<table class="po-table"><thead><tr><th>' + esc(T('field.line_description')) + '</th><th class="num">' + esc(T('field.line_quantity')) + '</th><th class="num">' + esc(T('lines.received')) + '</th></tr></thead><tbody>'
                + po.lines.map(l => '<tr><td>' + esc(l.description) + '</td><td class="num">' + esc(l.quantity) + '</td><td class="num"><input type="number" min="0" max="' + esc(l.quantity) + '" step="1" data-recv="' + l.id + '" value="' + esc(l.received_qty == null ? '' : l.received_qty) + '" aria-label="' + esc(T('lines.received')) + '"></td></tr>').join('')
                + '</tbody></table><label class="po-set-check"><input type="checkbox" id="poMarkDel" checked> ' + esc(T('lines.mark_delivered')) + '</label>', T('lines.receive'));
            box.querySelector('[data-ok]').addEventListener('click', async () => {
                const received = {};
                box.querySelectorAll('[data-recv]').forEach(i => { received[i.dataset.recv] = i.value; });
                const r = await post({ action: 'receive_lines', id: po.id, received: received, mark_delivered: box.querySelector('#poMarkDel').checked ? 1 : 0 });
                if (!r.success) { toast(r.error, 'error'); return; }
                toast(T('lines.received_toast'));
                location.reload();
            });
        });

        async function assetsDialog(l) {
            const ch = await get({ action: 'asset_choices', id: po.id });
            if (!ch.success) { toast(ch.error, 'error'); return; }
            const left = Math.max(1, Math.round(l.quantity) - (l.assets_made || 0));
            const opts = (list) => '<option value="">' + esc(T('lines.none')) + '</option>' + list.map(x => '<option value="' + x.id + '">' + esc(x.name) + '</option>').join('');
            const box = dialogBox(T('lines.assets_title', { line: l.description }), '<p class="po-set-hint">' + esc(T('lines.assets_intro')) + '</p>'
                + '<div class="po-bd-grid"><div class="form-group"><label>' + esc(T('lines.how_many')) + '</label><input type="number" min="1" max="200" id="poAstN" value="' + left + '"></div>'
                + '<div class="form-group"><label>' + esc(T('lines.type')) + '</label><select id="poAstType">' + opts(ch.types) + '</select></div>'
                + '<div class="form-group"><label>' + esc(T('lines.status')) + '</label><select id="poAstStatus">' + opts(ch.statuses) + '</select></div></div>'
                + '<table class="po-table"><thead><tr><th>' + esc(T('lines.hostname')) + '</th><th>' + esc(T('lines.serial')) + '</th></tr></thead><tbody id="poAstRows"></tbody></table>', T('lines.make'));
            const draw = () => {
                const n = Math.max(1, Math.min(200, Number(box.querySelector('#poAstN').value) || 1));
                const rows = box.querySelector('#poAstRows');
                const kept = Array.from(rows.querySelectorAll('tr')).map(tr => [tr.querySelector('[data-h]').value, tr.querySelector('[data-s]').value]);
                rows.innerHTML = Array.from({ length: n }, (_, i) => '<tr><td><input data-h value="' + esc(kept[i] ? kept[i][0] : po.number + '-' + l.line_no + '-' + ((l.assets_made || 0) + i + 1)) + '" maxlength="50" aria-label="' + esc(T('lines.hostname')) + '"></td>'
                    + '<td><input data-s value="' + esc(kept[i] ? kept[i][1] : '') + '" maxlength="50" aria-label="' + esc(T('lines.serial')) + '"></td></tr>').join('');
            };
            box.querySelector('#poAstN').addEventListener('input', draw);
            draw();
            box.querySelector('[data-ok]').addEventListener('click', async (ev) => {
                ev.target.disabled = true;
                const units = Array.from(box.querySelectorAll('#poAstRows tr')).map(tr => ({ hostname: tr.querySelector('[data-h]').value, serial: tr.querySelector('[data-s]').value }));
                const r = await post({ action: 'assets_from_line', id: po.id, line_id: l.id, units: units, asset_type_id: box.querySelector('#poAstType').value, asset_status_id: box.querySelector('#poAstStatus').value });
                if (!r.success) { toast(r.error, 'error'); ev.target.disabled = false; return; }
                toast(T('lines.made_toast', { n: r.assets.length }));
                location.reload();
            });
        }

        function stockDialog(l) {
            const left = Math.max(1, Math.round(l.quantity - (l.stock_booked || 0)));
            const box = dialogBox(T('lines.stock_title', { line: l.description }), '<p class="po-set-hint">' + esc(T('lines.stock_intro')) + '</p>'
                + '<div class="form-group po-pick"><label>' + esc(T('lines.item')) + '</label><input id="poStkQ" placeholder="' + esc(T('lines.item_search')) + '" autocomplete="off" value="' + esc(l.description) + '"><input type="hidden" id="poStkId"><div class="po-pick-list" id="poStkList" hidden></div></div>'
                + '<div class="form-group"><label>' + esc(T('lines.quantity')) + '</label><input type="number" min="1" step="1" id="poStkN" value="' + left + '"></div>', T('lines.book'));
            let t2;
            const find = async () => {
                const r = await get({ action: 'consumable_items', id: po.id, q: box.querySelector('#poStkQ').value.trim() });
                const items = r.success ? r.items : [];
                const list = box.querySelector('#poStkList');
                list.innerHTML = items.map(i => '<button type="button" data-id="' + i.id + '" data-name="' + esc(i.name) + '">' + esc(i.name + (i.part_number ? ' (' + i.part_number + ')' : '')) + '</button>').join('');
                list.hidden = !items.length;
                placeList(box.querySelector('#poStkQ'), list);
                list.querySelectorAll('button').forEach(b => b.addEventListener('mousedown', (e) => { e.preventDefault(); box.querySelector('#poStkId').value = b.dataset.id; box.querySelector('#poStkQ').value = b.dataset.name; list.hidden = true; }));
            };
            box.querySelector('#poStkQ').addEventListener('input', () => { box.querySelector('#poStkId').value = ''; clearTimeout(t2); t2 = setTimeout(find, 200); });
            // Closes when you click away or press Escape (picked on mousedown, so a pick is not lost to the blur).
            box.querySelector('#poStkQ').addEventListener('blur', () => setTimeout(() => { box.querySelector('#poStkList').hidden = true; }, 150));
            box.querySelector('#poStkQ').addEventListener('keydown', (e) => { if (e.key === 'Escape') { e.stopPropagation(); box.querySelector('#poStkList').hidden = true; } });
            find();
            box.querySelector('[data-ok]').addEventListener('click', async (ev) => {
                ev.target.disabled = true;
                const r = await post({ action: 'stock_from_line', id: po.id, line_id: l.id, item_id: box.querySelector('#poStkId').value, quantity: box.querySelector('#poStkN').value });
                if (!r.success) { toast(r.error, 'error'); ev.target.disabled = false; return; }
                toast(T('lines.booked_toast'));
                location.reload();
            });
        }
    }

    // ------------------------------------------------------------------ Fill from a document (7.0.0 stage 4)
    /**
     * The text of a PDF, read IN THE BROWSER with the app's own pdf.js - FreeITSM never opens
     * PDFs on the server (includes/search/extract.php). Lines are kept where pdf.js marks them.
     */
    async function pdfText(file) {
        // TRAP: import() resolves a relative path against THIS SCRIPT's URL (assets/js/), not the
        // page's - '../assets/...' became assets/assets/... and every PDF "could not be read".
        // Made absolute from the page first.
        const V = new URL(window.PO_ROOT + 'assets/js/vendor/pdfjs/', location.href).href;
        const lib = await import(V + 'pdf.min.js?v=6.5.438');
        lib.GlobalWorkerOptions.workerSrc = V + 'pdf.worker.min.js?v=6.5.438';
        const pdf = await lib.getDocument({ data: new Uint8Array(await file.arrayBuffer()), isEvalSupported: false }).promise;
        let out = '';
        for (let i = 1; i <= Math.min(pdf.numPages, 10); i++) {
            const c = await (await pdf.getPage(i)).getTextContent();
            c.items.forEach(it => { out += (it.str || '') + (it.hasEOL ? '\n' : ' '); });
            out += '\n';
        }
        return out.replace(/[ \t]+\n/g, '\n').trim();
    }

    function fillFromDocument(o) {
        const A = (k, p) => T('assist.' + k, p);
        const box = dialogBox(A('fill_title'), '<p class="po-set-hint">' + esc(A('fill_intro')) + '</p>'
            + '<div class="form-group"><label for="poFillFile">' + esc(A('file')) + '</label><input type="file" id="poFillFile" accept=".pdf,.txt,.csv,application/pdf,text/plain"></div>'
            + '<div class="form-group"><label for="poFillText">' + esc(A('or_paste')) + '</label><textarea id="poFillText" rows="6"></textarea></div>'
            + '<div id="poFillOut"></div>', A('read'));
        const ok = box.querySelector('[data-ok]');
        let proposal = null;
        ok.addEventListener('click', async () => {
            if (proposal) { applyProposal(o, proposal, box); box.remove(); toast(A('applied')); return; }
            ok.disabled = true;
            const outEl = box.querySelector('#poFillOut');
            outEl.innerHTML = '<p class="po-dim">' + esc(A('reading')) + '</p>';
            try {
                let text = box.querySelector('#poFillText').value.trim();
                const f = box.querySelector('#poFillFile').files[0];
                if (f) text = /\.pdf$/i.test(f.name) || f.type === 'application/pdf' ? await pdfText(f) : await f.text();
                if (!text) { outEl.innerHTML = '<div class="po-hint warn">' + esc(A('nothing')) + '</div>'; ok.disabled = false; return; }
                const r = await (await fetch(window.PO_ROOT + 'api/purchase-orders/assistant.php', { method: 'POST', headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ action: 'fill', text: text, currency: o.val('currency'), company_id: o.po.tenant_id || '' }) })).json();
                if (!r.success) { outEl.innerHTML = '<div class="po-hint warn">' + esc(r.error) + '</div>'; ok.disabled = false; return; }
                proposal = r.proposal;
                outEl.innerHTML = proposalHtml(proposal, o);
                ok.textContent = A('apply');
            } catch (e) {
                console.error('PO fill from a document:', e);
                outEl.innerHTML = '<div class="po-hint warn">' + esc(A('pdf_failed')) + '</div>';
            }
            ok.disabled = false;
        });
    }

    const FILL_LABEL = { supplier: 'field.supplier', their_reference: 'field.their_reference', po_date: 'field.po_date', expected_delivery_date: 'field.expected_delivery_date',
                         title: 'field.title', currency: 'field.currency', tax_rate: 'field.tax_rate', total: 'field.total' };
    function proposalHtml(p, o) {
        const A = (k, pp) => T('assist.' + k, pp);
        const rows = Object.keys(FILL_LABEL).filter(k => p.fields[k]).map(k => {
            const f = p.fields[k];
            let shown = f.label || f.value;
            if (k === 'total') shown = money(o.incl ? (f.gross != null ? f.gross : f.value) : (f.net != null ? f.net : f.value), (p.fields.currency || {}).value || o.val('currency'));
            if (k === 'po_date' || k === 'expected_delivery_date') shown = date(f.value);
            const usable = !(k === 'tax_rate' && !f.value);
            return '<tr><td><input type="checkbox" data-fill="' + k + '"' + (usable ? ' checked' : ' disabled') + ' aria-label="' + esc(T(FILL_LABEL[k])) + '"></td><td>' + esc(T(FILL_LABEL[k])) + '</td><td><strong>' + esc(shown) + '</strong>'
                + (f.note ? ' <span class="po-dim">' + esc(f.note) + '</span>' : '') + '</td></tr>';
        });
        if (p.lines.length) rows.push('<tr><td><input type="checkbox" data-fill="lines"' + (o.look.settings.lines_enabled ? ' checked' : ' disabled') + ' aria-label="' + esc(T('field.lines')) + '"></td><td>' + esc(T('field.lines')) + '</td><td>'
            + p.lines.map(l => esc(l.quantity + ' x ' + l.description + ' @ ' + money(l.unit_price, (p.fields.currency || {}).value || o.val('currency')))).join('<br>')
            + (o.look.settings.lines_enabled ? '' : '<div class="po-dim">' + esc(A('lines_off')) + '</div>') + '</td></tr>');
        return (p.warnings || []).map(w => '<div class="po-hint warn">' + esc(w) + '</div>').join('')
            + (p.truncated ? '<div class="po-hint warn">' + esc(A('truncated')) + '</div>' : '')
            + (rows.length ? '<p class="po-set-hint">' + esc(A('tick')) + '</p><table class="po-table po-fill-table"><tbody>' + rows.join('') + '</tbody></table>'
                           : '<div class="po-hint warn">' + esc(A('none_found')) + '</div>');
    }

    /** Puts the ticked parts of a proposal into the form - nothing is saved until Save. */
    function applyProposal(o, p, box) {
        const on = (k) => { const c = box.querySelector('[data-fill="' + k + '"]'); return c && c.checked; };
        const set = (name, v) => { const el = o.form.querySelector('[name="' + name + '"]'); if (el && !el.disabled && v != null) { el.value = v; el.dispatchEvent(new Event('input', { bubbles: true })); el.dispatchEvent(new Event('change', { bubbles: true })); } };
        if (on('supplier')) {
            const r = o.form.querySelector('[name=party_type][value=supplier]');
            if (r && !r.checked) { r.checked = true; o.drawParty(); }
            const q = $('poSupQ'), h = o.form.querySelector('[name=supplier_id]');
            if (q) q.value = p.fields.supplier.label;
            if (h) h.value = p.fields.supplier.value || '';
            const d = o.form.querySelector('[name=direction][value=issued]');
            if (d && !d.checked && !d.disabled) { d.checked = true; d.dispatchEvent(new Event('change', { bubbles: true })); }
        }
        ['their_reference', 'po_date', 'expected_delivery_date', 'title'].forEach(k => { if (on(k)) set(k, p.fields[k].value); });
        if (on('currency')) {
            const s = o.form.querySelector('[name=currency]');
            if (s && !Array.from(s.options).some(x => x.value === p.fields.currency.value)) s.insertAdjacentHTML('beforeend', '<option>' + esc(p.fields.currency.value) + '</option>');
            set('currency', p.fields.currency.value);
        }
        if (on('tax_rate')) set('tax_rate_id', p.fields.tax_rate.value);
        if (on('total') && !o.look.settings.lines_enabled) {
            const f = p.fields.total;
            set('total', o.incl ? (f.gross != null ? f.gross : f.value) : (f.net != null ? f.net : f.value));
        }
        if (on('lines') && $('poLines')) {
            $('poLines').innerHTML = '';
            p.lines.forEach(l => {
                $('poAddLine').click();
                const tr = $('poLines').lastElementChild;
                tr.querySelector('[data-k=description]').value = l.description;
                tr.querySelector('[data-k=quantity]').value = l.quantity;
                const pr = tr.querySelector('[data-k=unit_price]');
                pr.value = l.unit_price;
                const rs = tr.querySelector('[data-k=tax_rate_id]');
                if (rs && p.fields.tax_rate && p.fields.tax_rate.value) rs.value = p.fields.tax_rate.value;
                pr.dispatchEvent(new Event('input', { bubbles: true }));
                if (rs) rs.dispatchEvent(new Event('change', { bubbles: true }));
            });
        }
    }

    // ------------------------------------------------------------------ register / edit
    async function initEdit() {
        const look = await get({ action: 'lookups' });
        if (!look.success) { $('poForm').textContent = look.error; return; }
        let po = { direction: 'received', party_type: 'supplier', currency: look.settings.default_currency, lines: [], status_id: null, numbering_values: {} };
        let editApproval = null;
        if (window.PO_ID) {
            const d = await get({ action: 'get', id: window.PO_ID });
            if (!d.success) { $('poForm').textContent = d.error; return; }
            po = d.po;
            editApproval = d.approval;
        }
        $('poFormTitle').textContent = window.PO_ID ? T('form.edit_title', { number: po.number }) : T('form.register_title');
        const lines = look.settings.lines_enabled;
        // 7.0.0 stage 3: tax - nothing shows until a rate exists (or this PO already has tax).
        // Several companies: only the rates this PO's company uses (a rate with no companies is everyone's).
        const poCompany = Number(po.tenant_id || look.company_id || 0);
        const taxRates = (look.tax_rates || []).filter(x => !(x.companies || []).length || x.companies.includes(poCompany) || x.id === po.tax_rate_id);
        // #603: the statuses this PO's company uses - the shared ones it has not hidden, and its
        // own. The status it already has always stays (PurchaseOrdersService::statusesFor()).
        const poStatuses = (look.statuses || []).filter(s => s.id === po.status_id
            || (s.tenant_id == null ? !(s.hidden_in || []).includes(poCompany) : s.tenant_id === poCompany));
        if (po.tax_rate_id && !taxRates.some(x => x.id === po.tax_rate_id)) taxRates.push({ id: po.tax_rate_id, name: po.tax_rate || '?', percent: po.tax_percent });   // a retired rate stays on its PO
        (po.lines || []).forEach(l => { if (l.tax_rate_id && !taxRates.some(x => x.id === l.tax_rate_id)) taxRates.push({ id: l.tax_rate_id, name: pctText(l.tax_percent), percent: l.tax_percent }); });
        const taxOn = taxRates.length > 0;
        const incl = po.prices_include_tax != null ? !!po.prices_include_tax : look.settings.amounts_entered === 'gross';
        const defRate = (taxRates.find(x => x.is_default) || {}).id || '';
        // A new PO (or one already taxed) starts at the default rate; an old untaxed one at No tax.
        const startRate = (!window.PO_ID || po.total_tax != null) ? defRate : '';
        const rateSel = (attr, cur) => '<select ' + attr + '><option value="">' + esc(T('field.no_tax')) + '</option>' + taxRates.map(x => '<option value="' + x.id + '"' + (String(x.id) === String(cur == null ? '' : cur) ? ' selected' : '') + '>' + esc(x.name + ' (' + pctText(x.percent) + ')') + '</option>').join('') + '</select>';
        const rateOf = (id) => { const x = taxRates.find(y => String(y.id) === String(id)); return x ? Number(x.percent) : null; };
        const entered = (taxOn && po.total != null && !incl && po.total_net != null) ? po.total_net : po.total;
        const seg = (name, opts, cur) => '<div class="po-seg">' + opts.map(o => '<label><input type="radio" name="' + name + '" value="' + o[0] + '"' + (o[0] === cur ? ' checked' : '') + '> ' + esc(o[1]) + '</label>').join('') + '</div>';
        const numLists = look.numbering_lists.filter(l => look.numbering_format_lists.includes(l.id));
        $('poForm').innerHTML = (look.assistant && look.assistant.fill ? '<div class="po-assist-bar"><button type="button" class="btn btn-secondary" id="poFill">' + esc(T('assist.fill')) + '</button><span class="po-dim">' + esc(T('assist.fill_hint')) + '</span></div>' : '')
            + '<div class="po-grid">'
            + '<label class="po-field po-span2">' + esc(T('field.direction')) + seg('direction', [['received', T('direction.received')], ['issued', T('direction.issued')]], po.direction) + '</label>'
            + '<label class="po-field po-span2">' + esc(T('field.party_type')) + seg('party_type', [['supplier', T('party.supplier')], ['customer', T('party.customer')], ['other', T('party.other')]], po.party_type) + '</label>'
            + '<div class="po-full" id="poPartyBox"></div>'
            + '<label class="po-field po-full">' + esc(T('field.title')) + '<input name="title" maxlength="255" required value="' + esc(po.title) + '"></label>'
            + '<label class="po-field">' + esc(T('field.their_reference')) + '<input name="their_reference" maxlength="100" value="' + esc(po.their_reference) + '"></label>'
            + '<label class="po-field">' + esc(T('field.po_date')) + '<input type="date" name="po_date" value="' + esc(po.po_date) + '"></label>'
            + (look.stage2 ? '<label class="po-field">' + esc(T('field.expected_delivery_date')) + '<input type="date" name="expected_delivery_date" value="' + esc(po.expected_delivery_date) + '"></label>' : '')
            + '<label class="po-field">' + esc(T('field.currency')) + '<select name="currency">' + curOptions(po.currency, look.currencies) + '</select></label>'
            + '<label class="po-field">' + esc(T(taxOn && !lines ? (incl ? 'field.amount_gross' : 'field.amount_net') : 'field.total')) + '<input type="number" step="0.01" min="0" name="total" value="' + esc(lines ? po.total : entered) + '"' + (lines ? ' readonly title="' + esc(T('field.total_from_lines')) + '"' : '') + '></label>'
            + (taxOn && !lines ? '<label class="po-field">' + esc(T('field.tax_rate')) + rateSel('name="tax_rate_id"', window.PO_ID ? (po.tax_rate_id || (po.total_tax != null ? '' : startRate)) : startRate) + '</label>' : '')
            + (taxOn ? '<div class="po-field po-full po-dim" id="poTaxSum"></div>' : '')
            + '<label class="po-field">' + esc(T('field.status')) + '<select name="status_id">' + poStatuses.map(s => '<option value="' + s.id + '"' + (s.id === po.status_id || (!po.status_id && s.is_default) ? ' selected' : '') + '>' + esc(s.name) + '</option>').join('') + '</select></label>'
            + '<label class="po-field">' + esc(T('field.cost_centre')) + '<select name="cost_centre_id"><option value="">' + esc(T('field.none')) + '</option></select></label>'
            + (look.budgets_ready ? '<div class="po-field" id="poBudgetBox"><label class="po-field">' + esc(T('field.budget')) + '<select name="budget_id"><option value="">' + esc(T('field.none')) + '</option></select></label><div class="po-dim">' + esc(T('field.budget_hint')) + '</div></div>' : '')
            + (look.actual_ready ? '<div class="po-field" id="poActualBox"><label class="po-field">' + esc(T(taxOn ? (incl ? 'field.actual_gross' : 'field.actual_net') : 'field.actual_cost'))
                + '<input type="number" step="0.01" min="0" name="actual_cost" value="' + esc(taxOn && !incl && po.actual_net != null ? po.actual_net : po.actual_cost) + '"></label><div class="po-dim">' + esc(T('field.actual_hint')) + '</div></div>' : '')
            + (look.stage2 ? '<label class="po-field">' + esc(T('field.category')) + '<select name="category_id"><option value="">' + esc(T('field.none')) + '</option>'
                + (look.categories || []).map(c => '<option value="' + c.id + '"' + (c.id === po.category_id ? ' selected' : '') + '>' + esc(c.name) + '</option>').join('') + '</select></label>'
                + '<div class="po-field po-pick po-span2"><label class="po-field">' + esc(T('field.requested_by')) + '<input id="poReqQ" placeholder="' + esc(T('field.requested_by_search')) + '" value="' + esc(po.requested_by) + '" autocomplete="off"></label>'
                + '<input type="hidden" name="requested_by_user_id" value="' + esc(po.requested_by_user_id) + '"><div class="po-pick-list" id="poReqList" hidden></div><div class="po-dim">' + esc(T('field.requested_by_hint')) + '</div></div>' : '')
            + '<div class="po-field po-span2 po-pick"><label class="po-field">' + esc(T('field.contract')) + '<input id="poContractQ" placeholder="' + esc(T('field.contract_search')) + '" value="' + esc(po.contract) + '" autocomplete="off"></label><input type="hidden" name="contract_id" value="' + esc(po.contract_id) + '"><div class="po-pick-list" id="poContractList" hidden></div></div>'
            + numLists.map(l => '<label class="po-field">' + esc(l.name) + '<select name="num_' + l.id + '"><option value=""></option>' + l.values.map(v => '<option value="' + v.id + '"' + (po.numbering_values[l.id] === v.id ? ' selected' : '') + '>' + esc(v.code + (v.label ? ' - ' + v.label : '')) + '</option>').join('') + '</select></label>').join('')
            + (lines ? '<div class="po-full"><div class="po-field">' + esc(T('field.lines')) + '</div><table class="po-table po-lines"><thead><tr><th>' + esc(T('field.line_description')) + '</th><th class="num">' + esc(T('field.line_quantity')) + '</th><th class="num">' + esc(T(taxOn ? (incl ? 'field.price_gross' : 'field.price_net') : 'field.line_price')) + '</th>' + (taxOn ? '<th>' + esc(T('field.tax_rate')) + '</th>' : '') + '<th></th></tr></thead><tbody id="poLines"></tbody></table><button type="button" class="btn btn-secondary" id="poAddLine">' + esc(T('field.add_line')) + '</button></div>' : '')
            + '<label class="po-field po-full">' + esc(T('field.notes')) + '<textarea name="notes">' + esc(po.notes) + '</textarea></label>'
            + '</div>' + (!window.PO_ID ? '<p class="po-dim">' + esc(T('form.number_note')) + '</p>' : '')
            + '<div class="po-form-actions"><button type="button" class="btn btn-primary" id="poSave">' + esc(T('form.save')) + '</button><a class="btn btn-secondary" href="' + (window.PO_ID ? 'view.php?id=' + window.PO_ID : './') + '">' + esc(T('form.cancel')) + '</a></div>';
        const form = $('poForm');
        const val = (n) => { const el = form.querySelector('[name="' + n + '"]'); return el ? el.value : ''; };

        // Cost centres of the PO's company (the shared picker endpoint).
        const companyId = po.tenant_id || (look.companies[0] || {}).id;
        if (companyId) {
            const cc = await (await fetch(window.PO_ROOT + 'api/cost-centres/options.php?company_id=' + companyId + (po.cost_centre_id ? '&keep=' + po.cost_centre_id : ''))).json();
            const items = cc.cost_centres || cc.items || cc.options || [];
            form.querySelector('[name=cost_centre_id]').insertAdjacentHTML('beforeend', items.map(c => '<option value="' + c.id + '"' + (c.id === po.cost_centre_id ? ' selected' : '') + '>' + esc(c.label || ((c.code || '') + ' ' + (c.name || ''))) + '</option>').join(''));
        }

        // A search box that fills a hidden id (suppliers, people, contracts). A result can carry
        // a second line (`sub` - a person's email, and company) so two people with one name can be
        // told apart. The list closes when you click away (blur) or press Escape.
        // TRAP: results are picked on mousedown, not click - a click would come after the blur
        // that closes the list, and the pick would be lost.
        function picker(input, list, hidden, action, extra, onAdd) {
            let t2, seq = 0;
            const close = () => { list.hidden = true; };
            input.addEventListener('blur', () => setTimeout(close, 150));
            input.addEventListener('keydown', (e) => { if (e.key === 'Escape') close(); });
            input.addEventListener('input', () => {
                hidden.value = '';
                clearTimeout(t2);
                t2 = setTimeout(async () => {
                    const q = input.value.trim();
                    const mine = ++seq;
                    const r = await get(Object.assign({ action: action, q: q }, extra ? extra() : {}));
                    if (mine !== seq || document.activeElement !== input) return;   // a late answer, or they have moved on
                    const items = r.success ? r.items : [];
                    list.innerHTML = items.map(i => '<button type="button" data-id="' + i.id + '" data-name="' + esc(i.name) + '"><span>' + esc(i.name) + '</span>'
                            + (i.sub ? '<small>' + esc(i.sub) + '</small>' : '') + '</button>').join('')
                        + (onAdd && q && !items.some(i => i.name.toLowerCase() === q.toLowerCase()) ? '<button type="button" class="po-pick-add" data-add="1">' + esc(T('field.add_supplier', { name: q })) + '</button>' : '');
                    list.hidden = !list.innerHTML;
                    placeList(input, list);   // upwards near the bottom of the screen
                    list.querySelectorAll('button').forEach(b => b.addEventListener('mousedown', async (e) => {
                        e.preventDefault();
                        if (b.dataset.add) {
                            const a = await onAdd(q);
                            if (a) { hidden.value = a.id; input.value = a.name; }
                        } else { hidden.value = b.dataset.id; input.value = b.dataset.name; }
                        close();
                    }));
                }, 200);
            });
        }
        picker($('poContractQ'), $('poContractList'), form.querySelector('[name=contract_id]'), 'contracts');
        if ($('poReqQ')) picker($('poReqQ'), $('poReqList'), form.querySelector('[name=requested_by_user_id]'), 'requesters');

        function drawParty() {
            const type = form.querySelector('[name=party_type]:checked').value;
            const box = $('poPartyBox');
            if (type === 'supplier') {
                box.innerHTML = '<div class="po-pick"><label class="po-field">' + esc(T('field.supplier')) + '<input id="poSupQ" placeholder="' + esc(T('field.supplier_search')) + '" value="' + esc(po.party_type === 'supplier' ? po.party : '') + '" autocomplete="off"></label><input type="hidden" name="supplier_id" value="' + esc(po.supplier_id) + '"><div class="po-pick-list" id="poSupList" hidden></div></div>';
                picker($('poSupQ'), $('poSupList'), form.querySelector('[name=supplier_id]'), 'suppliers', null, async (name) => {
                    const r = await post({ action: 'add_supplier', name: name });
                    if (!r.success) { toast(r.error, 'error'); return null; }
                    return r;
                });
            } else if (type === 'customer') {
                box.innerHTML = '<div class="po-grid"><label class="po-field">' + esc(T('field.company')) + '<select name="customer_tenant_id"><option value=""></option>' + look.companies.map(c => '<option value="' + c.id + '"' + (c.id === po.customer_tenant_id ? ' selected' : '') + '>' + esc(c.name) + '</option>').join('') + '</select></label>'
                    + '<div class="po-pick"><label class="po-field">' + esc(T('field.person')) + '<input id="poPerQ" placeholder="' + esc(T('field.person_search')) + '" autocomplete="off"></label><input type="hidden" name="customer_user_id" value="' + esc(po.customer_user_id) + '"><div class="po-pick-list" id="poPerList" hidden></div></div></div>';
                picker($('poPerQ'), $('poPerList'), form.querySelector('[name=customer_user_id]'), 'people', () => ({ tenant_id: val('customer_tenant_id') }));
            } else {
                box.innerHTML = '<label class="po-field">' + esc(T('field.party_name')) + '<input name="party_name" maxlength="255" value="' + esc(po.party_name) + '"></label>'
                    + '<div class="po-party-match" id="poPartyMatch" hidden></div>';
                partyMatch();
            }
        }
        /**
         * A one-off organisation whose name is already one of your suppliers: say so under the box
         * and offer to use the supplier instead (its spend, approval conditions and contacts then
         * work). Never blocks - a one-off stays a one-off if that is what is wanted. Matching is
         * PurchaseOrdersService::matchSupplier(): exact, or without "Ltd", "Limited" and the like.
         */
        function partyMatch() {
            const input = form.querySelector('[name=party_name]'), hint = $('poPartyMatch');
            if (!input || !hint) return;
            let t3, seq = 0;
            const check = async () => {
                const name = input.value.trim(), mine = ++seq;
                if (name.length < 3) { hint.hidden = true; return; }
                const r = await get({ action: 'supplier_match', q: name });
                if (mine !== seq || !$('poPartyMatch')) return;
                const m = r.success ? r.match : null;
                if (!m) { hint.hidden = true; return; }
                hint.innerHTML = esc(T('field.party_match', { name: m.name })) + ' <button type="button" class="btn btn-secondary" id="poPartyUse">' + esc(T('field.party_match_use')) + '</button>';
                hint.hidden = false;
                $('poPartyUse').addEventListener('click', () => {
                    form.querySelector('[name=party_type][value=supplier]').checked = true;
                    po.party_type = 'supplier'; po.party = m.name; po.supplier_id = m.id;
                    drawParty();
                });
            };
            input.addEventListener('input', () => { clearTimeout(t3); t3 = setTimeout(check, 350); });
            check();
        }
        form.querySelectorAll('[name=party_type]').forEach(r => r.addEventListener('change', drawParty));
        drawParty();

        // 7.0.0 stage 4: Fill from a document - the browser reads the PDF (pdf.js), the AI
        // proposes, the person ticks; nothing is saved until Save.
        if ($('poFill')) $('poFill').addEventListener('click', () => fillFromDocument({ form: form, val: val, drawParty: drawParty, look: look, po: po, incl: (typeof incl !== 'undefined' ? incl : false) }));

        // 7.0.0 stage 3 (#533): the actual cost - issued POs only.
        if ($('poActualBox')) {
            const showActual = () => { $('poActualBox').hidden = (form.querySelector('[name=direction]:checked') || {}).value !== 'issued'; };
            form.querySelectorAll('[name=direction]').forEach(r => r.addEventListener('change', showActual));
            showActual();
        }
        // 7.0.0 stage 3 (#533): the budget - issued POs only; the open budgets of this company
        // and currency for the budget year of the PO date. A new PO picks its cost centre's
        // budget when that cost centre has exactly one (the server does the same for REST).
        if (look.budgets_ready) {
            const sel = form.querySelector('[name=budget_id]');
            let opts = [], chosenByHand = !!window.PO_ID;
            const budgetLabel = (b) => b.label + ' - ' + T('field.budget_left', { left: money(b.remaining, b.currency) });
            const loadBudgets = async () => {
                const issued = (form.querySelector('[name=direction]:checked') || {}).value === 'issued';
                $('poBudgetBox').hidden = !issued;
                if (!issued) return;
                const keep = sel.value || po.budget_id || '';
                const r = await (await fetch(window.PO_ROOT + 'api/purchase-orders/budgets.php?' + new URLSearchParams({ action: 'options', tenant_id: po.tenant_id || '', currency: val('currency'), date: val('po_date'), keep: keep }))).json();
                opts = r.success ? r.items.filter(b => b.currency === val('currency')) : [];
                sel.innerHTML = '<option value="">' + esc(T('field.none')) + '</option>' + opts.map(b => '<option value="' + b.id + '">' + esc(budgetLabel(b)) + '</option>').join('');
                sel.value = opts.some(b => String(b.id) === String(keep)) ? String(keep) : '';
                if (!chosenByHand && !sel.value) pickForCostCentre();
            };
            const pickForCostCentre = () => {
                const cc = Number(val('cost_centre_id')) || 0;
                const mine = opts.filter(b => b.cost_centre_id === cc && b.is_active);
                if (cc && mine.length === 1) sel.value = String(mine[0].id);
            };
            sel.addEventListener('change', () => { chosenByHand = true; });
            form.querySelector('[name=cost_centre_id]').addEventListener('change', () => { if (!chosenByHand) pickForCostCentre(); });
            ['currency', 'po_date'].forEach(n => form.querySelector('[name="' + n + '"]').addEventListener('change', loadBudgets));
            form.querySelectorAll('[name=direction]').forEach(r => r.addEventListener('change', loadBudgets));
            loadBudgets();
        }

        // 7.0.0 stage 2: while it waits on an approver, what the approval was decided on is
        // locked (the service refuses it too - this only says so up front).
        if (window.PO_ID && editApproval && editApproval.approval && editApproval.approval.status === 'pending') {
            ['total', 'tax_rate_id', 'currency', 'category_id', 'cost_centre_id', 'status_id', 'supplier_id', 'customer_tenant_id', 'party_name', 'direction', 'party_type'].forEach(n => {
                form.querySelectorAll('[name="' + n + '"]').forEach(el => { el.disabled = true; el.title = T('field.locked_in_approval'); });
            });
            ['poSupQ', 'poReqQ', 'poPerQ'].forEach(i => { if ($(i)) { $(i).disabled = true; $(i).title = T('field.locked_in_approval'); } });
            form.insertAdjacentHTML('afterbegin', '<div class="po-hint warn">' + esc(T('field.locked_in_approval')) + '</div>');
        }

        if (lines) {
            const addLine = (l) => {
                $('poLines').insertAdjacentHTML('beforeend', '<tr data-line-id="' + esc(l.id || '') + '"><td><input data-k="description" value="' + esc(l.description) + '"></td><td class="num"><input type="number" step="0.01" min="0" data-k="quantity" value="' + esc(l.quantity == null ? 1 : l.quantity) + '"></td><td class="num"><input type="number" step="0.01" min="0" data-k="unit_price" value="' + esc(l.unit_price) + '"></td>'
                    + (taxOn ? '<td>' + rateSel('data-k="tax_rate_id" aria-label="' + esc(T('field.tax_rate')) + '"', l.description !== undefined ? l.tax_rate_id : startRate) + '</td>' : '')
                    + '<td class="num"><button type="button" class="btn btn-secondary" data-rm="1">&times;</button></td></tr>');
                const tr = $('poLines').lastElementChild;
                tr.querySelector('[data-rm]').addEventListener('click', () => { tr.remove(); sum(); });
                tr.querySelectorAll('input, select').forEach(i => { i.addEventListener('input', sum); i.addEventListener('change', sum); });
            };
            const sum = () => {
                const t = { net: 0, tax: 0, gross: 0 };
                $('poLines').querySelectorAll('tr').forEach(tr => {
                    const amt = r2((parseFloat(tr.querySelector('[data-k=quantity]').value) || 0) * (parseFloat(tr.querySelector('[data-k=unit_price]').value) || 0));
                    const sel = tr.querySelector('[data-k=tax_rate_id]');
                    const s = taxSplit(amt, sel ? rateOf(sel.value) : null, incl);
                    t.net += s.net; t.tax += s.tax; t.gross += s.gross;
                });
                form.querySelector('[name=total]').value = r2(t.gross).toFixed(2);
                if ($('poTaxSum')) $('poTaxSum').textContent = T('field.tax_summary', { net: money(r2(t.net), val('currency')), tax: money(r2(t.tax), val('currency')), gross: money(r2(t.gross), val('currency')) });
            };
            (po.lines.length ? po.lines : [{}]).forEach(addLine);
            $('poAddLine').addEventListener('click', () => addLine({}));
            sum();
        } else if (taxOn) {
            // 7.0.0 stage 3: the total and one rate - show what it comes to.
            const sumOne = () => {
                const raw = val('total');
                if (raw === '') { $('poTaxSum').textContent = ''; return; }
                const s = taxSplit(parseFloat(raw) || 0, rateOf(val('tax_rate_id')), incl);
                $('poTaxSum').textContent = T('field.tax_summary', { net: money(s.net, val('currency')), tax: money(s.tax, val('currency')), gross: money(s.gross, val('currency')) });
            };
            ['total', 'tax_rate_id', 'currency'].forEach(n => { const el = form.querySelector('[name="' + n + '"]'); if (el) { el.addEventListener('input', sumOne); el.addEventListener('change', sumOne); } });
            sumOne();
        }

        $('poSave').addEventListener('click', async () => {
            const data = { action: 'save', id: window.PO_ID || 0 };
            ['title', 'their_reference', 'po_date', 'currency', 'total', 'tax_rate_id', 'status_id', 'cost_centre_id', 'contract_id', 'notes', 'supplier_id', 'customer_tenant_id', 'customer_user_id', 'party_name', 'category_id', 'requested_by_user_id', 'expected_delivery_date'].forEach(n => {
                const el = form.querySelector('[name="' + n + '"]');
                if (el && !el.disabled) data[n] = el.value;   // a locked field is left out: the server keeps it
            });
            const act = form.querySelector('[name=actual_cost]');
            if (act && !$('poActualBox').hidden) data.actual_cost = act.value;   // 7.0.0 stage 3
            const bsel = form.querySelector('[name=budget_id]');
            if (bsel && !bsel.disabled) data.budget_id = $('poBudgetBox').hidden ? '' : bsel.value;   // 7.0.0 stage 3: received = no budget
            const dir = form.querySelector('[name=direction]:checked'), pt = form.querySelector('[name=party_type]:checked');
            if (dir && !dir.disabled) data.direction = dir.value;
            if (pt && !pt.disabled) data.party_type = pt.value;
            if (lines) data.lines = Array.from($('poLines').querySelectorAll('tr')).map(tr => {
                const sel = tr.querySelector('[data-k=tax_rate_id]');
                // 7.0.0 stage 3: the line's id, so what was made from it stays attached
                return { id: tr.dataset.lineId || null, description: tr.querySelector('[data-k=description]').value, quantity: tr.querySelector('[data-k=quantity]').value, unit_price: tr.querySelector('[data-k=unit_price]').value, tax_rate_id: sel ? sel.value : null };
            });
            if (numLists.length) { data.numbering = {}; numLists.forEach(l => { data.numbering[l.id] = val('num_' + l.id) || null; }); }
            const r = await post(data);
            if (r.success) { toast(T('form.saved')); location.href = 'view.php?id=' + r.id; }
            else toast(T('form.failed', { error: r.error }), 'error');
        });
    }

    document.addEventListener('DOMContentLoaded', () => {
        if (window.PO_PAGE === 'list') initList();
        else if (window.PO_PAGE === 'dashboard') initDashboard();
        else if (window.PO_PAGE === 'view') initView();
        else if (window.PO_PAGE === 'edit') initEdit();
    });
})();
