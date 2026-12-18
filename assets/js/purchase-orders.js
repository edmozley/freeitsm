/**
 * Purchase orders (6.10.0, discussion #559) - the list and dashboard, one PO, and the
 * register / edit form. window.PO_PAGE says which; everything goes through
 * api/purchase-orders/po.php (window.PO_API). CSRF is added by csrf.js.
 *
 * TRAP: every value from the server is escaped with esc(), which escapes quotes too -
 * never build an attribute from an unescaped value.
 */
(function () {
    'use strict';
    const API = window.PO_API;
    const T = (k, p) => window.t('purchase-orders.' + k, p);
    const esc = (v) => String(v == null ? '' : v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    const $ = (id) => document.getElementById(id);
    const money = (n, cur) => {
        if (n == null) return '';
        try { return new Intl.NumberFormat(undefined, { style: 'currency', currency: cur || 'GBP' }).format(n); }
        catch (e) { return (cur || '') + ' ' + Number(n).toFixed(2); }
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

    function statusPill(po) {
        if (!po.status) return '';
        return '<span class="po-status"><i style="background:' + esc(po.status_colour || 'var(--text-dim)') + '"></i>' + esc(po.status) + '</span>';
    }

    // ------------------------------------------------------------------ list
    async function initList() {
        let tile = new URLSearchParams(location.search).get('tile') || '';
        let tileLabel = '';
        const look = await get({ action: 'lookups' });
        if (look.success) {
            $('poStatus').insertAdjacentHTML('beforeend', look.statuses.map(s => '<option value="' + s.id + '">' + esc(s.name) + '</option>').join(''));
            if (look.can_register) $('poRegister').hidden = false;
        }
        async function tiles() {
            const d = await get({ action: 'dashboard' });
            if (!d.success) return;
            $('poTiles').innerHTML = d.tiles.map(x => {
                const label = x.label || T('tiles.' + x.key);
                const cls = x.key === 'overdue' && x.count ? ' warn' : (x.key === 'approved' ? ' good' : '');
                const title = x.key === 'overdue' ? ' title="' + esc(T('tiles.overdue_hint', { n: d.overdue_days })) + '"' : '';
                return '<button type="button" class="po-tile' + cls + (tile === x.key ? ' active' : '') + '" data-tile="' + esc(x.key) + '" data-label="' + esc(label) + '"' + title + '>'
                     + '<span class="po-tile-n">' + x.count + '</span><span class="po-tile-l">' + esc(label) + '</span></button>';
            }).join('');
            $('poTiles').querySelectorAll('.po-tile').forEach(b => b.addEventListener('click', () => {
                tile = tile === b.dataset.tile ? '' : b.dataset.tile;
                tileLabel = b.dataset.label;
                $('poTiles').querySelectorAll('.po-tile').forEach(x => x.classList.toggle('active', x.dataset.tile === tile));
                load();
            }));
            const cur = d.tiles.find(x => x.key === tile);
            if (cur) tileLabel = cur.label || T('tiles.' + cur.key);
        }
        async function load() {
            const p = { action: 'list', q: $('poSearch').value, status_id: $('poStatus').value, direction: $('poDirection').value };
            if (tile) p.tile = tile;
            $('poShowing').innerHTML = tile ? esc(T('list.showing', { name: tileLabel })) + '<button type="button" id="poClear">' + esc(T('list.clear')) + '</button>' : '';
            if (tile) $('poClear').addEventListener('click', () => { tile = ''; $('poTiles').querySelectorAll('.po-tile').forEach(x => x.classList.remove('active')); load(); });
            const d = await get(p);
            const box = $('poList');
            if (!d.success) { box.innerHTML = '<div class="po-empty small">' + esc(d.error) + '</div>'; return; }
            if (!d.items.length) {
                const filtered = p.q || p.status_id || p.direction || tile;
                box.innerHTML = filtered ? '<div class="po-empty small">' + esc(T('list.none_match')) + '</div>'
                    : '<div class="po-empty"><h3>' + esc(T('list.empty_title')) + '</h3><p>' + esc(T('list.empty_body')) + '</p></div>';
                return;
            }
            box.innerHTML = '<table class="po-table"><thead><tr><th>' + esc(T('list.col_number')) + '</th><th>' + esc(T('list.col_title')) + '</th><th>'
                + esc(T('list.col_party')) + '</th><th>' + esc(T('list.col_date')) + '</th><th class="num">' + esc(T('list.col_total')) + '</th><th>'
                + esc(T('list.col_status')) + '</th><th>' + esc(T('list.col_waiting')) + '</th></tr></thead><tbody>'
                + d.items.map(po => '<tr class="po-click" data-id="' + po.id + '"><td><a href="view.php?id=' + po.id + '"><strong>' + esc(po.number) + '</strong></a>'
                    + '<div class="po-dim">' + esc(T('direction.' + po.direction)) + (po.their_reference ? ' &middot; ' + esc(po.their_reference) : '') + '</div></td>'
                    + '<td>' + esc(po.title) + '</td><td>' + esc(po.party) + '</td><td>' + esc(date(po.po_date)) + '</td>'
                    + '<td class="num">' + esc(money(po.total, po.currency)) + '</td><td>' + statusPill(po) + '</td>'
                    + '<td>' + (po.waiting_days != null ? (po.overdue ? '<span class="po-badge danger">' : '<span class="po-dim">') + esc(po.waiting_days === 1 ? T('list.days_one') : T('list.days', { n: po.waiting_days })) + '</span>' : '') + '</td></tr>').join('')
                + '</tbody></table>';
            box.querySelectorAll('.po-click').forEach(tr => tr.addEventListener('click', (e) => { if (e.target.tagName !== 'A') location.href = 'view.php?id=' + tr.dataset.id; }));
        }
        let timer;
        $('poSearch').addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(load, 250); });
        $('poStatus').addEventListener('change', load);
        $('poDirection').addEventListener('change', load);
        await tiles();
        load();
    }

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
            + '<div class="po-actions">' + (d.can_register ? '<a class="btn btn-secondary" href="edit.php?id=' + po.id + '">' + esc(T('view.edit')) + '</a>' : '')
            + (d.can_delete ? '<button type="button" class="btn btn-secondary" id="poDelete">' + esc(T('view.delete')) + '</button>' : '') + '</div></div>'
            + '<dl class="po-facts">'
            + fact('field.party_type', esc(po.party))
            + fact('field.their_reference', esc(po.their_reference))
            + fact('field.po_date', esc(date(po.po_date)))
            + fact('field.total', esc(money(po.total, po.currency)))
            + fact('field.cost_centre', esc(po.cost_centre))
            + fact('field.contract', po.contract ? '<a href="' + window.PO_ROOT + 'contracts/view.php?id=' + po.contract_id + '">' + esc(po.contract) + '</a>' : '')
            + fact('field.registered_by', esc(po.registered_by) + ' <span class="po-dim">' + esc(when(po.created)) + '</span>')
            + '</dl>' + (po.notes ? '<div class="po-notes">' + esc(po.notes) + '</div>' : '') + '</div>';

        if (po.lines.length) {
            html += '<div class="po-card"><div class="po-card-head"><h2>' + esc(T('view.lines')) + '</h2></div><table class="po-table"><thead><tr><th>' + esc(T('field.line_description'))
                + '</th><th class="num">' + esc(T('field.line_quantity')) + '</th><th class="num">' + esc(T('field.line_price')) + '</th><th class="num">' + esc(T('field.line_total')) + '</th></tr></thead><tbody>'
                + po.lines.map(l => '<tr><td>' + esc(l.description) + '</td><td class="num">' + esc(l.quantity) + '</td><td class="num">' + esc(money(l.unit_price, po.currency))
                    + '</td><td class="num">' + esc(money(l.line_total, po.currency)) + '</td></tr>').join('') + '</tbody></table></div>';
        }

        const hasOriginal = po.documents.some(x => x.original);
        html += '<div class="po-cols"><div><div class="po-card"><div class="po-card-head"><h2>' + esc(T('view.documents')) + '</h2></div>'
            + (po.documents.length ? '<table class="po-table"><tbody>' + po.documents.map(x => '<tr><td><a href="' + API + '?action=download&id=' + po.id + '&item=' + x.id + '">' + esc(x.name) + '</a>'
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

        html += '<div class="po-card"><div class="po-card-head"><h2>' + esc(T('view.links')) + '</h2></div><div id="poLinks"></div>'
            + (d.can_register ? '<form class="po-inline" id="poLinkForm"><select name="type" aria-label="' + esc(T('view.link_type')) + '">'
                + ['ticket', 'change', 'project', 'asset', 'software_licence'].map(k => '<option value="' + k + '">' + esc(T('link_types.' + k)) + '</option>').join('')
                + '</select><input name="ref" placeholder="' + esc(T('view.link_ref')) + '" required><button class="btn btn-secondary" type="submit">' + esc(T('view.link')) + '</button></form>' : '')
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
            const special = ['registered', 'number', 'original', 'document_added', 'link_added', 'link_removed', 'lines'];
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
        if ($('poLinkForm')) $('poLinkForm').addEventListener('submit', async (e) => {
            e.preventDefault();
            const f = e.target;
            const r = await post({ action: 'link', id: po.id, type: f.type.value, ref: f.ref.value });
            if (r.success) { f.ref.value = ''; drawLinks(r.links); history(); } else toast(r.error, 'error');
        });
        if ($('poDelete')) $('poDelete').addEventListener('click', async () => {
            const okd = await window.showConfirm({ title: T('view.delete_title', { number: po.number }), message: T('view.delete_body'), okLabel: T('view.delete'), okClass: 'danger' });
            if (!okd) return;
            const r = await post({ action: 'delete', id: po.id });
            if (r.success) location.href = './'; else toast(r.error, 'error');
        });
    }

    // ------------------------------------------------------------------ register / edit
    async function initEdit() {
        const look = await get({ action: 'lookups' });
        if (!look.success) { $('poForm').textContent = look.error; return; }
        let po = { direction: 'received', party_type: 'supplier', currency: look.settings.default_currency, lines: [], status_id: null, numbering_values: {} };
        if (window.PO_ID) {
            const d = await get({ action: 'get', id: window.PO_ID });
            if (!d.success) { $('poForm').textContent = d.error; return; }
            po = d.po;
        }
        $('poFormTitle').textContent = window.PO_ID ? T('form.edit_title', { number: po.number }) : T('form.register_title');
        const lines = look.settings.lines_enabled;
        const seg = (name, opts, cur) => '<div class="po-seg">' + opts.map(o => '<label><input type="radio" name="' + name + '" value="' + o[0] + '"' + (o[0] === cur ? ' checked' : '') + '> ' + esc(o[1]) + '</label>').join('') + '</div>';
        const numLists = look.numbering_lists.filter(l => look.numbering_format_lists.includes(l.id));
        $('poForm').innerHTML = '<div class="po-grid">'
            + '<label class="po-field">' + esc(T('field.direction')) + seg('direction', [['received', T('direction.received')], ['issued', T('direction.issued')]], po.direction) + '</label>'
            + '<label class="po-field">' + esc(T('field.party_type')) + seg('party_type', [['supplier', T('party.supplier')], ['customer', T('party.customer')], ['other', T('party.other')]], po.party_type) + '</label>'
            + '<div class="po-full" id="poPartyBox"></div>'
            + '<label class="po-field po-full">' + esc(T('field.title')) + '<input name="title" maxlength="255" required value="' + esc(po.title) + '"></label>'
            + '<label class="po-field">' + esc(T('field.their_reference')) + '<input name="their_reference" maxlength="100" value="' + esc(po.their_reference) + '"></label>'
            + '<label class="po-field">' + esc(T('field.po_date')) + '<input type="date" name="po_date" value="' + esc(po.po_date) + '"></label>'
            + '<label class="po-field">' + esc(T('field.currency')) + '<select name="currency">' + curList(look.currencies).concat(po.currency && !curList(look.currencies).includes(po.currency) ? [po.currency] : []).map(c => '<option' + (c === po.currency ? ' selected' : '') + '>' + esc(c) + '</option>').join('') + '</select></label>'
            + '<label class="po-field">' + esc(T('field.total')) + '<input type="number" step="0.01" min="0" name="total" value="' + esc(po.total) + '"' + (lines ? ' readonly title="' + esc(T('field.total_from_lines')) + '"' : '') + '></label>'
            + '<label class="po-field">' + esc(T('field.status')) + '<select name="status_id">' + look.statuses.map(s => '<option value="' + s.id + '"' + (s.id === po.status_id || (!po.status_id && s.is_default) ? ' selected' : '') + '>' + esc(s.name) + '</option>').join('') + '</select></label>'
            + '<label class="po-field">' + esc(T('field.cost_centre')) + '<select name="cost_centre_id"><option value="">' + esc(T('field.none')) + '</option></select></label>'
            + '<div class="po-field po-full po-pick"><label class="po-field">' + esc(T('field.contract')) + '<input id="poContractQ" placeholder="' + esc(T('field.contract_search')) + '" value="' + esc(po.contract) + '" autocomplete="off"></label><input type="hidden" name="contract_id" value="' + esc(po.contract_id) + '"><div class="po-pick-list" id="poContractList" hidden></div></div>'
            + numLists.map(l => '<label class="po-field">' + esc(l.name) + '<select name="num_' + l.id + '"><option value=""></option>' + l.values.map(v => '<option value="' + v.id + '"' + (po.numbering_values[l.id] === v.id ? ' selected' : '') + '>' + esc(v.code + (v.label ? ' - ' + v.label : '')) + '</option>').join('') + '</select></label>').join('')
            + (lines ? '<div class="po-full"><div class="po-field">' + esc(T('field.lines')) + '</div><table class="po-table po-lines"><thead><tr><th>' + esc(T('field.line_description')) + '</th><th class="num">' + esc(T('field.line_quantity')) + '</th><th class="num">' + esc(T('field.line_price')) + '</th><th></th></tr></thead><tbody id="poLines"></tbody></table><button type="button" class="btn btn-secondary" id="poAddLine">' + esc(T('field.add_line')) + '</button></div>' : '')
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

        // A search box that fills a hidden id (suppliers, people, contracts).
        function picker(input, list, hidden, action, extra, onAdd) {
            let t2;
            input.addEventListener('input', () => {
                hidden.value = '';
                clearTimeout(t2);
                t2 = setTimeout(async () => {
                    const q = input.value.trim();
                    const r = await get(Object.assign({ action: action, q: q }, extra ? extra() : {}));
                    const items = r.success ? r.items : [];
                    list.innerHTML = items.map(i => '<button type="button" data-id="' + i.id + '" data-name="' + esc(i.name) + '">' + esc(i.name) + '</button>').join('')
                        + (onAdd && q && !items.some(i => i.name.toLowerCase() === q.toLowerCase()) ? '<button type="button" class="po-pick-add" data-add="1">' + esc(T('field.add_supplier', { name: q })) + '</button>' : '');
                    list.hidden = !list.innerHTML;
                    list.querySelectorAll('button').forEach(b => b.addEventListener('click', async () => {
                        if (b.dataset.add) {
                            const a = await onAdd(q);
                            if (a) { hidden.value = a.id; input.value = a.name; }
                        } else { hidden.value = b.dataset.id; input.value = b.dataset.name; }
                        list.hidden = true;
                    }));
                }, 200);
            });
        }
        picker($('poContractQ'), $('poContractList'), form.querySelector('[name=contract_id]'), 'contracts');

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
                box.innerHTML = '<label class="po-field">' + esc(T('field.party_name')) + '<input name="party_name" maxlength="255" value="' + esc(po.party_name) + '"></label>';
            }
        }
        form.querySelectorAll('[name=party_type]').forEach(r => r.addEventListener('change', drawParty));
        drawParty();

        if (lines) {
            const addLine = (l) => {
                $('poLines').insertAdjacentHTML('beforeend', '<tr><td><input data-k="description" value="' + esc(l.description) + '"></td><td class="num"><input type="number" step="0.01" min="0" data-k="quantity" value="' + esc(l.quantity == null ? 1 : l.quantity) + '"></td><td class="num"><input type="number" step="0.01" min="0" data-k="unit_price" value="' + esc(l.unit_price) + '"></td><td class="num"><button type="button" class="btn btn-secondary" data-rm="1">&times;</button></td></tr>');
                const tr = $('poLines').lastElementChild;
                tr.querySelector('[data-rm]').addEventListener('click', () => { tr.remove(); sum(); });
                tr.querySelectorAll('input').forEach(i => i.addEventListener('input', sum));
            };
            const sum = () => {
                let s = 0;
                $('poLines').querySelectorAll('tr').forEach(tr => { s += (parseFloat(tr.querySelector('[data-k=quantity]').value) || 0) * (parseFloat(tr.querySelector('[data-k=unit_price]').value) || 0); });
                form.querySelector('[name=total]').value = s.toFixed(2);
            };
            (po.lines.length ? po.lines : [{}]).forEach(addLine);
            $('poAddLine').addEventListener('click', () => addLine({}));
        }

        $('poSave').addEventListener('click', async () => {
            const data = { action: 'save', id: window.PO_ID || 0 };
            ['title', 'their_reference', 'po_date', 'currency', 'total', 'status_id', 'cost_centre_id', 'contract_id', 'notes', 'supplier_id', 'customer_tenant_id', 'customer_user_id', 'party_name'].forEach(n => {
                const el = form.querySelector('[name="' + n + '"]');
                if (el) data[n] = el.value;
            });
            data.direction = form.querySelector('[name=direction]:checked').value;
            data.party_type = form.querySelector('[name=party_type]:checked').value;
            if (lines) data.lines = Array.from($('poLines').querySelectorAll('tr')).map(tr => ({ description: tr.querySelector('[data-k=description]').value, quantity: tr.querySelector('[data-k=quantity]').value, unit_price: tr.querySelector('[data-k=unit_price]').value }));
            if (numLists.length) { data.numbering = {}; numLists.forEach(l => { data.numbering[l.id] = val('num_' + l.id) || null; }); }
            const r = await post(data);
            if (r.success) { toast(T('form.saved')); location.href = 'view.php?id=' + r.id; }
            else toast(T('form.failed', { error: r.error }), 'error');
        });
    }

    document.addEventListener('DOMContentLoaded', () => {
        if (window.PO_PAGE === 'list') initList();
        else if (window.PO_PAGE === 'view') initView();
        else if (window.PO_PAGE === 'edit') initEdit();
    });
})();
