/**
 * Purchase orders -> Budgets (7.0.0 stage 3, discussion #533; wiki Purchase-Orders-Design
 * "Stage 3").
 *
 * The list (a budget year's budgets with approved, committed, spent and left, and a bar),
 * one budget with its purchase orders (?id=N), and the New / Edit dialog. Every figure is
 * worked out by the server (PurchaseOrderBudgets::figures()) - this only draws them.
 *
 * @wiki Purchase-Orders-Developer-Guide
 */
(function () {
    'use strict';
    const API = window.PO_BUDGETS_API;
    const T = (k, p) => window.t('purchase-orders.budgets.' + k, p);
    const TP = (k, p) => window.t('purchase-orders.' + k, p);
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
    const toast = (m, type) => window.showToast ? window.showToast(m, type || 'success') : null;
    const get = async (params) => (await fetch(API + '?' + new URLSearchParams(params))).json();
    const post = async (data) => (await fetch(API, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(data) })).json();
    const curList = (c) => Array.isArray(c) ? c : Object.keys(c || {});
    const openModal = (id) => { $(id).classList.add('active'); $(id).setAttribute('aria-hidden', 'false'); setTimeout(() => { const f = $(id).querySelector('input:not([type=hidden])'); if (f) f.focus(); }, 50); };
    const closeModal = (id) => { $(id).classList.remove('active'); $(id).setAttribute('aria-hidden', 'true'); };
    document.addEventListener('click', (e) => {
        const c = e.target.closest('[data-po-close]');
        if (c) closeModal(c.dataset.poClose);
        else if (e.target.classList && e.target.classList.contains('modal')) closeModal(e.target.id);
    });
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape') document.querySelectorAll('.modal.active').forEach(m => closeModal(m.id)); });

    let look = null;
    const MONTHS = ['january', 'february', 'march', 'april', 'may', 'june', 'july', 'august', 'september', 'october', 'november', 'december'];

    /** Spent, then committed, as a share of the amount; over budget fills the bar red. */
    function bar(b) {
        const amt = Number(b.amount) || 0;
        const pc = (v) => amt > 0 ? Math.max(0, Math.min(100, v / amt * 100)) : (v > 0 ? 100 : 0);
        const spent = pc(b.spent), committed = Math.min(100 - spent, pc(b.committed));
        return '<div class="po-bd-bar' + (b.over ? ' over' : '') + '" role="img" aria-label="' + esc(T('bar_label', { spent: money(b.spent, b.currency), committed: money(b.committed, b.currency), amount: money(b.amount, b.currency) })) + '">'
            + '<span class="spent" style="width:' + spent.toFixed(1) + '%"></span><span class="committed" style="width:' + committed.toFixed(1) + '%"></span></div>';
    }
    const left = (b) => '<span class="' + (b.over ? 'po-bd-over' : '') + '">' + esc(money(b.remaining, b.currency)) + '</span>';

    // ------------------------------------------------------------------ the list
    async function initList() {
        const d0 = await get({ action: 'list' });
        if (!d0.success) { $('bdList').innerHTML = '<div class="po-empty"><h3>' + esc(d0.error) + '</h3></div>'; return; }
        if (d0.can_manage) $('bdNew').hidden = false;
        const years = d0.years.slice();
        if (!years.includes(look.this_year)) years.unshift(look.this_year);
        years.sort((a, b) => b - a);
        $('bdYear').innerHTML = years.map(y => '<option value="' + y + '"' + (y === look.this_year ? ' selected' : '') + '>' + esc(T('year_n', { year: y })) + '</option>').join('');
        let t;
        const load = async () => {
            const d = await get({ action: 'list', year: $('bdYear').value, q: $('bdSearch').value.trim() });
            if (!d.success) { toast(d.error, 'error'); return; }
            draw(d.items);
        };
        $('bdYear').addEventListener('change', load);
        $('bdSearch').addEventListener('input', () => { clearTimeout(t); t = setTimeout(load, 250); });
        $('bdNew').addEventListener('click', () => dialog(null));
        $('bdList').addEventListener('click', (e) => {
            const tr = e.target.closest('tr[data-id]');
            if (tr && !e.target.closest('a')) location.href = 'budgets.php?id=' + tr.dataset.id;
        });
        load();
    }

    function draw(items) {
        $('bdShowing').textContent = items.length === 1 ? T('showing_one') : T('showing', { n: items.length });
        // Totals per currency - never added across currencies (no exchange rates).
        const tot = {};
        items.forEach(b => { const x = tot[b.currency] = tot[b.currency] || { amount: 0, committed: 0, spent: 0, remaining: 0 }; ['amount', 'committed', 'spent', 'remaining'].forEach(k => { x[k] += Number(b[k]) || 0; }); });
        const tile = (n, l, cls) => '<div class="po-tile' + (cls || '') + '"><span class="po-tile-n">' + esc(n) + '</span><span class="po-tile-l">' + esc(l) + '</span></div>';
        $('bdTotals').innerHTML = Object.keys(tot).length ? '<div class="po-tiles">' + Object.keys(tot).map(c => {
            const x = tot[c];
            return tile(money(x.amount, c), T('total_amount', { currency: c })) + tile(money(x.committed, c), T('committed')) + tile(money(x.spent, c), T('spent'))
                + tile(money(x.remaining, c), T('remaining'), x.remaining < 0 ? ' warn' : ' good');
        }).join('') + '</div>' : '';
        $('bdList').innerHTML = items.length
            ? '<table class="po-table po-bd-table"><thead><tr><th>' + esc(T('budget')) + '</th><th>' + esc(TP('field.cost_centre')) + '</th><th class="num">' + esc(T('amount')) + '</th><th class="num">' + esc(T('committed'))
              + '</th><th class="num">' + esc(T('spent')) + '</th><th class="num">' + esc(T('remaining')) + '</th><th class="po-bd-barcol"></th></tr></thead><tbody>'
              + items.map(b => '<tr data-id="' + b.id + '" class="po-row-link' + (b.is_active ? '' : ' po-bd-closed') + '"><td><a href="budgets.php?id=' + b.id + '"><strong>' + esc(b.code || T('no_id')) + '</strong></a><div>' + esc(b.name)
                  + (b.is_active ? '' : ' <span class="po-badge">' + esc(T('closed')) + '</span>') + '</div></td><td>' + esc(b.cost_centre) + '</td>'
                  + '<td class="num">' + esc(money(b.amount, b.currency)) + '</td><td class="num">' + esc(money(b.committed, b.currency)) + '</td><td class="num">' + esc(money(b.spent, b.currency)) + '</td>'
                  + '<td class="num">' + left(b) + '</td><td>' + bar(b) + '</td></tr>').join('') + '</tbody></table>'
            : '<div class="po-empty"><h3>' + esc(T('none_title')) + '</h3><p>' + esc(T('none_body')) + '</p></div>';
    }

    // ------------------------------------------------------------------ one budget
    async function initView() {
        const d = await get({ action: 'get', id: window.PO_BUDGET_ID });
        if (!d.success) { $('bdView').innerHTML = '<div class="po-card"><div class="po-empty"><h3>' + esc(d.error) + '</h3></div></div>'; return; }
        const b = d.budget;
        const fact = (k, v) => v ? '<div><dt>' + esc(k) + '</dt><dd>' + v + '</dd></div>' : '';
        const how = { committed: T('counts_committed'), spent: T('counts_spent'), pending: T('counts_pending'), not_counted: T('counts_not') };
        $('bdView').innerHTML = '<div class="po-card po-hero"><div class="po-hero-top"><div><div class="po-number">' + esc(b.code || T('no_id')) + ' &middot; ' + esc(T('year_n', { year: b.budget_year })) + '</div>'
            + '<h1>' + esc(b.name) + '</h1>' + (b.is_active ? '' : '<span class="po-badge">' + esc(T('closed')) + '</span>') + '</div>'
            + '<div class="po-actions">' + (d.can_manage ? '<button type="button" class="btn btn-secondary" id="bdEdit">' + esc(TP('view.edit')) + '</button>' : '') + '</div></div>'
            + '<dl class="po-facts">'
            + fact(T('amount'), esc(money(b.amount, b.currency)))
            + fact(T('committed'), esc(money(b.committed, b.currency)))
            + fact(T('spent'), esc(money(b.spent, b.currency)))
            + fact(T('remaining'), '<strong>' + left(b) + '</strong>')
            + fact(T('dates'), esc(date(b.starts_on) + ' - ' + date(b.ends_on)))
            + fact(TP('field.cost_centre'), esc(b.cost_centre))
            + fact(T('owner'), esc(b.owner))
            + '</dl><div class="po-bd-barwrap">' + bar(b) + '</div>' + (b.over ? '<div class="po-hint warn">' + esc(T('over_hint', { by: money(-b.remaining, b.currency) })) + '</div>' : '')
            + (b.notes ? '<div class="po-notes">' + esc(b.notes) + '</div>' : '') + '</div>'
            + '<div class="po-card"><div class="po-card-head"><h2>' + esc(T('pos_title')) + '</h2></div>'
            + (b.purchase_orders.length ? '<table class="po-table"><thead><tr><th>' + esc(TP('field.number')) + '</th><th>' + esc(TP('field.title')) + '</th><th>' + esc(TP('field.status')) + '</th><th class="num">' + esc(T('counts_as_amount'))
                + '</th><th>' + esc(T('counts_as')) + '</th></tr></thead><tbody>' + b.purchase_orders.map(p => '<tr><td><a href="view.php?id=' + p.id + '">' + esc(p.number) + '</a></td><td>' + esc(p.title) + '</td><td>' + esc(p.status) + '</td>'
                + '<td class="num">' + esc(money(p.actual_cost != null && p.counts_as === 'spent' ? p.actual_cost : p.amount, b.currency)) + '</td><td>' + esc(how[p.counts_as] || '') + '</td></tr>').join('') + '</tbody></table>'
              : '<div class="po-empty small">' + esc(T('pos_none')) + '</div>') + '</div>';
        if ($('bdEdit')) $('bdEdit').addEventListener('click', () => dialog(b));
    }

    // ------------------------------------------------------------------ the dialog
    async function dialog(b) {
        $('bmTitle').textContent = b ? T('edit') : T('new');
        $('bmId').value = b ? b.id : '';
        $('bmName').value = b ? b.name : '';
        const y0 = look.this_year;
        const years = [y0 - 1, y0, y0 + 1, y0 + 2];
        if (b && !years.includes(b.budget_year)) years.unshift(b.budget_year);
        $('bmYear').innerHTML = years.map(y => '<option value="' + y + '">' + esc(T('year_n', { year: y })) + '</option>').join('');
        $('bmYear').value = b ? b.budget_year : y0;
        const s = look.settings;
        const yearHint = () => {
            const y = Number($('bmYear').value);
            $('bmYearHint').textContent = (b && y === b.budget_year) ? T('runs', { from: date(b.starts_on), to: date(b.ends_on) }) : T('runs_from_settings', { day: s.budget_year_day, month: window.t('common.calendar.months.' + MONTHS[s.budget_year_month - 1]) });
        };
        $('bmYear').onchange = yearHint;
        yearHint();
        const curs = curList(look.currencies);
        const cur = b ? b.currency : s.default_currency;
        if (!curs.includes(cur)) curs.push(cur);
        // Every current currency (favourites first), as everywhere else - assets/js/money.js.
        $('bmCurrency').innerHTML = window.Money && window.Money.optionsHtml ? window.Money.optionsHtml(cur)
            : curs.map(c => '<option' + (c === cur ? ' selected' : '') + '>' + esc(c) + '</option>').join('');
        $('bmAmount').value = b ? b.amount : '';
        $('bmOwner').innerHTML = '<option value="">' + esc(TP('field.none')) + '</option>' + look.owners.map(o => '<option value="' + o.id + '"' + (b && b.owner_analyst_id === o.id ? ' selected' : '') + '>' + esc(o.name) + '</option>').join('');
        $('bmNotes').value = b ? (b.notes || '') : '';
        $('bmActive').checked = b ? !!b.is_active : true;
        $('bmDelete').hidden = !b || b.purchase_orders.length > 0;
        // The lists the id format uses - a value from each (once given, an id never changes).
        const lists = look.numbering_lists.filter(l => look.numbering_format_lists.includes(l.id));
        $('bmNumbering').innerHTML = (b && b.code) ? '' : lists.map(l => '<div class="form-group"><label for="bmNum' + l.id + '">' + esc(l.name) + '</label><select id="bmNum' + l.id + '" data-list="' + l.id + '"><option value=""></option>'
            + l.values.map(v => '<option value="' + v.id + '"' + (b && b.numbering_values && b.numbering_values[l.id] === v.id ? ' selected' : '') + '>' + esc(v.code + (v.label ? ' - ' + v.label : '')) + '</option>').join('') + '</select></div>').join('');
        // Cost centres of the company (the shared picker endpoint), keeping the one it has.
        const companyId = (b && b.tenant_id) || look.company_id;
        $('bmCostCentre').innerHTML = '<option value="">' + esc(TP('field.none')) + '</option>';
        if (companyId) {
            const cc = await (await fetch(window.PO_ROOT + 'api/cost-centres/options.php?company_id=' + companyId + (b && b.cost_centre_id ? '&keep=' + b.cost_centre_id : ''))).json();
            const items = cc.cost_centres || cc.items || cc.options || [];
            $('bmCostCentre').insertAdjacentHTML('beforeend', items.map(c => '<option value="' + c.id + '"' + (b && c.id === b.cost_centre_id ? ' selected' : '') + '>' + esc(c.label || ((c.code || '') + ' ' + (c.name || ''))) + '</option>').join(''));
        }
        openModal('bdModal');
    }

    function wireDialog() {
        $('bmSave').addEventListener('click', async () => {
            const data = { action: 'save', id: Number($('bmId').value) || 0, name: $('bmName').value, budget_year: $('bmYear').value, currency: $('bmCurrency').value,
                           amount: $('bmAmount').value, cost_centre_id: $('bmCostCentre').value, owner_analyst_id: $('bmOwner').value, notes: $('bmNotes').value, is_active: $('bmActive').checked ? 1 : 0 };
            const sels = $('bmNumbering').querySelectorAll('select[data-list]');
            if (sels.length) { data.numbering = {}; sels.forEach(s => { data.numbering[s.dataset.list] = s.value || null; }); }
            const r = await post(data);
            if (!r.success) { toast(r.error, 'error'); return; }
            closeModal('bdModal');
            toast(T('saved'));
            location.href = 'budgets.php?id=' + r.id;
        });
        $('bmDelete').addEventListener('click', async () => {
            const id = Number($('bmId').value);
            if (!id || !window.confirm(T('delete_confirm', { name: $('bmName').value }))) return;
            const r = await post({ action: 'delete', id: id });
            if (!r.success) { toast(r.error, 'error'); return; }
            location.href = 'budgets.php';
        });
    }

    document.addEventListener('DOMContentLoaded', async () => {
        look = await get({ action: 'lookups' });
        if (!look.success) {
            const box = $('bdList') || $('bdView');
            box.innerHTML = '<div class="po-card"><div class="po-empty"><h3>' + esc(look.error) + '</h3></div></div>';
            return;
        }
        wireDialog();
        if (window.PO_BUDGET_ID) initView(); else initList();
    });
})();
