/**
 * Purchase orders -> Settings (7.0.0, discussion #559): General, Numbering, Statuses,
 * and (stage 2) Approvals - the chain editor - and Categories; (stage 3) Tax rates and Budgets.
 *
 * The panels are drawn on the server (purchase-orders/settings/index.php) in the house
 * layout; this fills them and saves them. Each panel loads only if it is on the page - a
 * tab someone lacks the permission for is never emitted. Every save goes through
 * api/purchase-orders/settings.php, which checks the tab's permission and every value.
 *
 * Numbering mirrors assets/js/projects-numbering.js (the same NumberingEngine, the same
 * chips, lists and dialogs), plus the Direction part, which only purchase orders have.
 *
 * @wiki Purchase-Orders-Developer-Guide
 */
(function () {
    'use strict';
    const API = window.PO_SETTINGS_API;
    const T = (k, p) => window.t('purchase-orders.settings.' + k, p);
    const TC = (k) => window.t('common.' + k);
    const esc = (v) => String(v == null ? '' : v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    const $ = (id) => document.getElementById(id);
    const toast = (m, type) => { if (typeof window.showToast === 'function') window.showToast(m, type || 'success'); };
    const get = async (view) => (await fetch(API + '?view=' + view)).json();
    const post = async (data) => (await fetch(API, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(data) })).json();
    const ICON_EDIT = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>';
    const ICON_BIN = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6"/><path d="M14 11v6"/><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/></svg>';
    const ICON_UP = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="18 15 12 9 6 15"/></svg>';
    const ICON_DOWN = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>';

    /** The switcher renderSettingsTabBar()'s buttons call. One page mode (settings-view.js) steps around it. */
    window.switchTab = function (tab) {
        document.querySelectorAll('.tabs .tab').forEach(b => b.classList.toggle('active', b.dataset.tab === tab));
        document.querySelectorAll('.tab-content').forEach(c => c.classList.toggle('active', c.id === tab + '-tab'));
        history.replaceState(null, '', '?tab=' + tab);
    };

    // ---- dialogs (the shared .modal, opened with .active) ----
    const openModal = (id) => { $(id).classList.add('active'); $(id).setAttribute('aria-hidden', 'false'); const f = $(id).querySelector('input:not([type=hidden]), select'); if (f) setTimeout(() => f.focus(), 50); };
    const closeModal = (id) => { $(id).classList.remove('active'); $(id).setAttribute('aria-hidden', 'true'); };
    document.addEventListener('click', (e) => {
        const c = e.target.closest('[data-po-close]');
        if (c) closeModal(c.dataset.poClose);
        else if (e.target.classList && e.target.classList.contains('modal')) closeModal(e.target.id);
    });
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape') document.querySelectorAll('.modal.active').forEach(m => closeModal(m.id)); });

    // ================================================================ General
    async function general() {
        const d = await get('general');
        if (!d.success) { toast(d.error, 'error'); return; }
        const s = d.settings;
        $('gLines').checked = !!s.lines_enabled;
        $('gCal').checked = !!s.calendar_deliveries;   // 7.0.0
        $('gRecv').checked = !!s.received_qty;         // 7.0.0 stage 3
        $('gFinished').value = s.finished_at || 'delivered';   // #603
        // Every current currency (favourites first) after "the install's currency" - assets/js/money.js.
        $('gCur').insertAdjacentHTML('beforeend', window.Money && window.Money.optionsHtml ? window.Money.optionsHtml(s.default_currency || '')
            : (Array.isArray(d.currencies) ? d.currencies : Object.keys(d.currencies || {})).map(c => '<option value="' + esc(c) + '">' + esc(c) + '</option>').join(''));
        $('gCur').value = s.default_currency || '';
        $('gRcv').value = s.dir_code_received;
        $('gIss').value = s.dir_code_issued;
        $('gDays').value = s.overdue_days;
        // 7.0.0 stage 3: sending an issued PO to its supplier
        $('gSendMb').insertAdjacentHTML('beforeend', (d.mailboxes || []).map(m => '<option value="' + m.id + '">' + esc(m.name) + '</option>').join(''));
        $('gSendMb').value = String(s.send_mailbox_id || 0);
        $('gSendLogo').checked = !!s.send_logo;
        $('gSendTerms').value = s.send_terms || '';
        // Several companies: each one's own mailbox and terms; blank = the ones above.
        if (d.multi && (d.companies || []).length) {
            $('gCompanies').hidden = false;
            $('gCompaniesBody').innerHTML = d.companies.map(c => '<tr data-tenant="' + c.tenant_id + '"><td>' + esc(c.name) + '</td>'
                + '<td><select data-k="mb" aria-label="' + esc(T('send_mailbox')) + '"><option value="">' + esc(T('send_same')) + '</option>'
                + (d.mailboxes || []).map(m => '<option value="' + m.id + '"' + (c.send_mailbox_id === Number(m.id) ? ' selected' : '') + '>' + esc(m.name) + '</option>').join('') + '</select></td>'
                + '<td><textarea data-k="terms" rows="2" maxlength="4000" placeholder="' + esc(T('send_same')) + '" aria-label="' + esc(T('send_terms')) + '">' + esc(c.send_terms) + '</textarea></td></tr>').join('');
        }
        // #603: Dashboard tiles. tileHidden: whose choice -> the tiles switched off, or null for a
        // company that follows the install's choice (0). Only the choices touched are sent.
        $('gOtherOrgs').checked = s.other_orgs !== false;
        const tileHidden = { 0: (s.dashboard_hidden || []).slice() };
        const touched = new Set();
        let tileFor = 0;
        if (d.multi && (d.companies || []).length) {
            d.companies.forEach(c => { tileHidden[c.tenant_id] = c.dashboard_hidden == null ? null : c.dashboard_hidden.slice(); });
            $('gTilesForRow').hidden = false;
            $('gTilesFor').innerHTML = '<option value="0">' + esc(T('dashboard_tiles_every')) + '</option>'
                + d.companies.map(c => '<option value="' + c.tenant_id + '">' + esc(c.name) + '</option>').join('');
            $('gTilesFor').addEventListener('change', () => { tileFor = Number($('gTilesFor').value) || 0; drawTiles(); });
        }
        const tileName = (k) => k === 'approval' ? T('dashboard_tile_approval') : window.t('purchase-orders.tiles.' + k);
        function drawTiles() {
            const follow = tileFor !== 0 && tileHidden[tileFor] == null;
            $('gTilesFollowRow').hidden = tileFor === 0;
            $('gTilesFollow').checked = follow;
            const off = follow ? tileHidden[0] : tileHidden[tileFor];
            $('gTiles').innerHTML = (d.tiles || []).map(k => '<label class="po-set-check"><input type="checkbox" data-tile="' + esc(k) + '"'
                + (off.includes(k) ? '' : ' checked') + (follow ? ' disabled' : '') + '> ' + esc(tileName(k)) + '</label>').join('');
        }
        $('gTiles').addEventListener('change', (e) => {
            const k = e.target.dataset.tile;
            if (!k) return;
            const off = tileHidden[tileFor].filter(x => x !== k);
            if (!e.target.checked) off.push(k);
            tileHidden[tileFor] = off;
            touched.add(tileFor);
        });
        $('gTilesFollow').addEventListener('change', () => {
            tileHidden[tileFor] = $('gTilesFollow').checked ? null : tileHidden[0].slice();
            touched.add(tileFor);
            drawTiles();
        });
        drawTiles();
        $('gSave').addEventListener('click', async () => {
            const r = await post({ action: 'save_general', dashboard_hidden: tileHidden[0], other_orgs: $('gOtherOrgs').checked ? 1 : 0,
                company_tiles: Array.from(touched).filter(t => t !== 0).map(t => ({ tenant_id: t, hidden: tileHidden[t] })), lines_enabled: $('gLines').checked ? 1 : 0, calendar_deliveries: $('gCal').checked ? 1 : 0, default_currency: $('gCur').value,
                dir_code_received: $('gRcv').value, dir_code_issued: $('gIss').value, overdue_days: $('gDays').value,
                send_mailbox_id: $('gSendMb').value, received_qty: $('gRecv').checked ? 1 : 0, finished_at: $('gFinished').value,
                companies: $('gCompanies').hidden ? undefined : Array.from($('gCompaniesBody').querySelectorAll('tr')).map(tr => ({ tenant_id: Number(tr.dataset.tenant), send_mailbox_id: tr.querySelector('[data-k=mb]').value, send_terms: tr.querySelector('[data-k=terms]').value })), send_logo: $('gSendLogo').checked ? 1 : 0, send_terms: $('gSendTerms').value });
            if (r.success) toast(T('saved')); else toast(r.error, 'error');
        });
    }

    // ================================================================ Numbering
    // ONE editor, two numberings (7.0.0 stage 3): purchase order numbers (Numbering tab,
    // ids pn*) and budget ids (Budgets tab, ids bn*, which=budget on every action - the
    // server picks the budgets' NumberingEngine profile, tables and permission). The list
    // and value dialogs are shared: whichever editor opened one is the one that saves.
    // TRAP: query an editor's own chips and ticks through its root panel, never the whole
    // page - with both tabs on One page there are two sets of [data-pn-*] elements.
    const SEP_WORD = { '-': 'sep_hyphen', '/': 'sep_slash', '.': 'sep_dot', '': 'sep_none' };
    let activeNum = null;   // the editor whose list/value dialog is open

    function numberingEditor(o) {
        const id = (k) => $(o.p + k);
        const root = $(o.root);
        let st = null;      // the screen from the server
        let parts = [];     // the format being edited
        const listById = (lid) => (st.lists || []).find(l => l.id === Number(lid));
        const ed = {};

        root.querySelectorAll('[data-pn-add]').forEach(b => b.addEventListener('click', () => {
            const k = b.dataset.pnAdd;
            if (k === 'text') parts.push({ t: 'text', v: '' });
            else if (k === 'seq') parts.push({ t: 'seq', digits: 4 });
            else parts.push({ t: k });
            drawParts();
        }));
        id('AddList').addEventListener('change', (e) => { if (!e.target.value) return; parts.push({ t: 'list', id: Number(e.target.value) }); drawParts(); });
        id('Separator').addEventListener('change', drawExample);
        id('Parts').addEventListener('input', (e) => {
            const i = e.target.dataset.pnI;
            if (i === undefined) return;
            const p = parts[Number(i)];
            if (p.t === 'text') p.v = e.target.value; else p.digits = Number(e.target.value) || 4;
            drawExample();
        });
        id('Parts').addEventListener('click', (e) => {
            const mv = e.target.closest('[data-pn-move]'), del = e.target.closest('[data-pn-del]');
            if (mv) { const [i, dir] = mv.dataset.pnMove.split(':').map(Number); const j = i + dir; [parts[i], parts[j]] = [parts[j], parts[i]]; drawParts(); }
            if (del) { parts.splice(Number(del.dataset.pnDel), 1); drawParts(); }
        });
        id('Save').addEventListener('click', async () => {
            const ticks = [...root.querySelectorAll('[data-pn-scope]')];
            const r = await post({ action: 'save_numbering', which: o.which, parts: parts, separator: id('Separator').value, reset: id('Reset').value, year: id('Year').value,
                scope: ticks.length ? ticks.filter(c => c.checked).map(c => Number(c.dataset.pnScope)) : null });
            if (r.success) { toast(T('saved')); ed.apply(r); } else toast(r.error, 'error');
        });
        id('ListAdd').addEventListener('click', () => { activeNum = ed; listDialog(null); });
        id('Lists').addEventListener('click', (e) => {
            const le = e.target.closest('[data-pn-list-edit]'), va = e.target.closest('[data-pn-value-add]'), ve = e.target.closest('[data-pn-value-edit]');
            activeNum = ed;
            if (le) listDialog(listById(le.dataset.pnListEdit));
            if (va) valueDialog(Number(va.dataset.pnValueAdd), null);
            if (ve) { const l = listById(ve.dataset.pnList); valueDialog(l.id, l.values.find(v => v.id === Number(ve.dataset.pnValueEdit))); }
        });

        /** Sends a list/value action for this numbering; closes the dialog and redraws on success. */
        ed.call = async (body, modal) => {
            const r = await post(Object.assign({ which: o.which }, body));
            if (!r.success) { toast(r.error, 'error'); return; }
            if (modal) closeModal(modal);
            ed.apply(r, true);
        };
        ed.listById = listById;

        /** Takes a server reply and redraws from it. keepFormat: a list/value change keeps the unsaved format. */
        ed.apply = (r, keepFormat) => {
            const ticks = [...root.querySelectorAll('[data-pn-scope]')];
            const keptScope = ticks.length ? (ticks.every(c => c.checked) ? 'all' : ticks.filter(c => c.checked).map(c => Number(c.dataset.pnScope))) : null;
            st = r;
            if (!keepFormat || !parts.length) {
                parts = (r.config.parts || []).map(p => Object.assign({}, p));
                id('Separator').innerHTML = (r.separators || []).map(s => '<option value="' + esc(s) + '">' + esc(T(SEP_WORD[s])) + '</option>').join('');
                id('Separator').value = r.config.separator;
                id('Reset').value = r.config.reset;
                id('Year').value = r.config.year;
            } else if (keptScope !== null) {
                st.config.scope = keptScope;
            }
            id('Issued').textContent = r.issued === 1 ? T(o.which === 'budget' ? 'bn_issued_one' : 'issued_one') : T(o.which === 'budget' ? 'bn_issued' : 'issued', { count: r.issued || 0 });
            drawParts();
            drawLists();
        };

        /** The format's parts as chips, the list dropdown, the scope ticks and the example. */
        function drawParts() {
            const ticks = [...root.querySelectorAll('[data-pn-scope]')];
            if (ticks.length) st.config.scope = ticks.every(c => c.checked) ? 'all' : ticks.filter(c => c.checked).map(c => Number(c.dataset.pnScope));
            id('Parts').innerHTML = parts.map((p, i) => {
                let inner;
                if (p.t === 'text') inner = '<input type="text" class="po-pn-text" data-pn-i="' + i + '" maxlength="20" value="' + esc(p.v || '') + '" placeholder="' + esc(T('text_ph')) + '" aria-label="' + esc(T('part_text')) + '">';
                else if (p.t === 'list') inner = '<span class="po-pn-name">' + esc((listById(p.id) || {}).name || '?') + '</span>';
                else if (p.t === 'year') inner = '<span class="po-pn-name">' + esc(T('part_year')) + '</span>';
                else if (p.t === 'dir') inner = '<span class="po-pn-name">' + esc(T('part_dir')) + '</span>';
                else inner = '<span class="po-pn-name">' + esc(T('part_seq')) + '</span> <input type="number" min="1" max="8" class="po-pn-digits" data-pn-i="' + i + '" value="' + esc(p.digits || 4) + '" aria-label="' + esc(T('digits')) + '"> <span class="po-pn-muted">' + esc(T('digits')) + '</span>';
                // TRAP: the chip's kind class is po-pn-kind-*, never po-pn-<kind> - "po-pn-text" is the
                // text box's own class (the same trap Projects' chips hit, projects-numbering.js).
                return '<span class="po-pn-part po-pn-kind-' + esc(p.t) + '">'
                    + '<button type="button" class="po-pn-move" data-pn-move="' + i + ':-1" title="' + esc(T('move_left')) + '" aria-label="' + esc(T('move_left')) + '"' + (i === 0 ? ' disabled' : '') + '>&lsaquo;</button>'
                    + inner
                    + '<button type="button" class="po-pn-move" data-pn-move="' + i + ':1" title="' + esc(T('move_right')) + '" aria-label="' + esc(T('move_right')) + '"' + (i === parts.length - 1 ? ' disabled' : '') + '>&rsaquo;</button>'
                    + '<button type="button" class="po-pn-x" data-pn-del="' + i + '" title="' + esc(T('remove_part')) + '" aria-label="' + esc(T('remove_part')) + '">&times;</button>'
                    + '</span>';
            }).join('');
            // The direction, the year and the counter go in once; a list once each.
            root.querySelectorAll('[data-pn-add]').forEach(b => { b.disabled = b.dataset.pnAdd !== 'text' && parts.some(p => p.t === b.dataset.pnAdd); });
            const used = parts.filter(p => p.t === 'list').map(p => p.id);
            id('AddList').innerHTML = '<option value="">' + esc(T('add_list')) + '</option>'
                + (st.lists || []).filter(l => !used.includes(l.id)).map(l => '<option value="' + l.id + '">' + esc(l.name) + '</option>').join('');
            const inFormat = parts.filter(p => p.t === 'list');
            const scope = st.config.scope === 'all' ? null : (st.config.scope || []);
            id('Scope').innerHTML = inFormat.length
                ? inFormat.map(p => '<label class="po-set-check"><input type="checkbox" data-pn-scope="' + p.id + '"' + (scope === null || scope.includes(p.id) ? ' checked' : '') + '> ' + esc((listById(p.id) || {}).name || '?') + '</label>').join('')
                : '<span class="po-pn-muted">' + esc(T('scope_none')) + '</span>';
            drawExample();
        }

        /** The example number, worked out as NumberingEngine::build() does: the first value of each list, this year, 1. */
        function drawExample() {
            if (!parts.length) { id('Example').textContent = T('example_none'); return; }
            const sep = id('Separator').value;
            const rcv = (st.settings && st.settings.dir_code_received) || 'RCV';
            id('Example').textContent = parts.map(p => {
                if (p.t === 'text') return p.v || '';
                if (p.t === 'dir') return rcv;
                if (p.t === 'list') { const l = listById(p.id); const v = l && l.values.find(x => x.is_active); return v ? v.code : '?'; }
                if (p.t === 'year') return String(new Date().getFullYear());
                return '1'.padStart(Math.max(1, Math.min(8, Number(p.digits) || 4)), '0');
            }).join(sep);
        }

        /** The lists and their values, each list a box with a pencil and Add value. */
        function drawLists() {
            const lists = st.lists || [];
            id('Lists').innerHTML = lists.length ? lists.map(l =>
                '<div class="po-pn-listbox"><div class="po-pn-listhead"><h4>' + esc(l.name) + '</h4><div class="po-pn-listbtns">'
                + '<button type="button" class="table-action-btn" data-pn-list-edit="' + l.id + '" title="' + esc(T('list_edit')) + '" aria-label="' + esc(T('list_edit')) + '">' + ICON_EDIT + '</button>'
                + '<button type="button" class="btn btn-secondary" data-pn-value-add="' + l.id + '">' + esc(T('value_add')) + '</button></div></div>'
                + (l.values.length ? '<ul class="po-pn-values">' + l.values.map(v =>
                    '<li' + (v.is_active ? '' : ' class="off"') + '><code>' + esc(v.code) + '</code>' + (v.label ? '<span>' + esc(v.label) + '</span>' : '')
                    + (v.in_use ? '<span class="po-pn-pill">' + esc(T('value_in_use', { count: v.in_use })) + '</span>' : '')
                    + (v.is_active ? '' : '<span class="po-pn-pill">' + esc(T('value_off')) + '</span>')
                    + '<button type="button" class="table-action-btn" data-pn-value-edit="' + v.id + '" data-pn-list="' + l.id + '" title="' + esc(T('value_edit')) + '" aria-label="' + esc(T('value_edit')) + '">' + ICON_EDIT + '</button></li>').join('') + '</ul>'
                  : '<p class="po-pn-muted">' + esc(T('list_empty')) + '</p>')
                + '</div>').join('')
                : '<p class="po-pn-muted">' + esc(T('lists_none')) + '</p>';
        }
        return ed;
    }

    // The shared list and value dialogs - saved through whichever editor opened them.
    let numDialogsWired = false;
    function wireNumberingDialogs() {
        if (numDialogsWired) return;
        numDialogsWired = true;
        $('lmSave').addEventListener('click', () => activeNum.call({ action: 'list_save', id: Number($('lmId').value) || 0, name: $('lmName').value }, 'poListModal'));
        $('lmDelete').addEventListener('click', () => {
            const l = activeNum.listById($('lmId').value);
            if (l && confirm(T('delete_list_confirm', { name: l.name }))) activeNum.call({ action: 'list_delete', id: l.id }, 'poListModal');
        });
        $('vmSave').addEventListener('click', () => activeNum.call({ action: 'value_save', id: Number($('vmId').value) || 0, list_id: Number($('vmList').value),
            code: $('vmCode').value, label: $('vmLabel').value, is_active: $('vmActive').checked ? 1 : 0 }, 'poValueModal'));
        $('vmDelete').addEventListener('click', () => {
            if (confirm(T('delete_value_confirm', { code: $('vmCode').value }))) activeNum.call({ action: 'value_delete', id: Number($('vmId').value) }, 'poValueModal');
        });
    }

    async function numbering() {
        const d = await get('numbering');
        if (!d.success) { toast(d.error, 'error'); return; }
        wireNumberingDialogs();
        numberingEditor({ p: 'pn', root: 'numbering-tab', which: 'po' }).apply(d);
    }

    function listDialog(l) {
        $('lmTitle').textContent = l ? T('list_edit') : T('list_new');
        $('lmId').value = l ? l.id : '';
        $('lmName').value = l ? l.name : '';
        $('lmDelete').hidden = !l;
        openModal('poListModal');
    }

    function valueDialog(listId, v) {
        $('vmTitle').textContent = v ? T('value_edit') : T('value_new');
        $('vmId').value = v ? v.id : '';
        $('vmList').value = listId;
        $('vmCode').value = v ? v.code : '';
        $('vmLabel').value = v ? (v.label || '') : '';
        $('vmActive').checked = v ? !!v.is_active : true;
        $('vmDelete').hidden = !v || v.in_use > 0;
        openModal('poValueModal');
    }

    // ================================================================ Budgets (7.0.0 stage 3, #533)
    async function budgetSettings() {
        const d = await get('budgets');
        if (!d.success) { toast(d.error, 'error'); return; }
        $('bdNotReady').hidden = !!d.ready;
        const s = d.settings;
        $('bdMonth').value = s.budget_year_month;
        $('bdDay').value = s.budget_year_day;
        $('bdOver').value = s.budget_over;
        $('bdCommit').value = s.budget_commit;
        $('bdCounts').value = s.budget_counts;
        $('bdSave').addEventListener('click', async () => {
            const r = await post({ action: 'save_budget_settings', budget_year_month: $('bdMonth').value, budget_year_day: $('bdDay').value,
                budget_over: $('bdOver').value, budget_commit: $('bdCommit').value, budget_counts: $('bdCounts').value });
            if (r.success) toast(T('saved')); else toast(r.error, 'error');
        });
        if (d.ready) {
            wireNumberingDialogs();
            numberingEditor({ p: 'bn', root: 'budgets-tab', which: 'budget' }).apply(d.numbering);
        }
    }

    // ================================================================ Statuses
    // Discussion #603 (answer 2a): with several companies, a Company picker above the table.
    // "Every company" is the shared list, edited as before. A company shows the shared
    // statuses with Hide / Show, and its own, which Add makes. Nothing a company does changes
    // the shared list: a shared status is only edited, moved or deleted from "Every company".
    let allStatuses = [];        // every status, from the server
    let statusRows = [];         // the rows on screen, in order
    let stages = [];
    let stCompany = 0;           // 0 = the shared list
    let stCompanies = [];

    async function statuses() {
        const d = await get('statuses');
        if (!d.success) { toast(d.error, 'error'); return; }
        stages = d.stages || [];
        $('smStage').innerHTML = stages.map(g => '<option value="' + esc(g) + '">' + esc(window.t('purchase-orders.stages.' + g)) + '</option>').join('');
        stCompanies = d.companies || [];
        if (d.multi && stCompanies.length) {
            $('stCompanyRow').hidden = false;
            $('stCompany').innerHTML = '<option value="0">' + esc(T('status_company_shared')) + '</option>'
                + stCompanies.map(c => '<option value="' + c.id + '">' + esc(c.name) + '</option>').join('');
            $('stCompany').addEventListener('change', () => { stCompany = Number($('stCompany').value) || 0; drawStatuses(); });
        }
        drawStatuses(d.statuses);
        $('stAdd').addEventListener('click', () => statusDialog(null));
        $('stBody').addEventListener('click', async (e) => {
            const ed = e.target.closest('[data-st-edit]'), del = e.target.closest('[data-st-del]'), mv = e.target.closest('[data-st-move]'), hide = e.target.closest('[data-st-hide]');
            if (ed) statusDialog(statusRows.find(s => s.id === Number(ed.dataset.stEdit)));
            if (del) {
                const s = statusRows.find(x => x.id === Number(del.dataset.stDel));
                if (!s || !confirm(T('status_delete_confirm', { name: s.name }))) return;
                const r = await post({ action: 'delete_status', id: s.id });
                if (r.success) drawStatuses(r.statuses); else toast(r.error, 'error');
            }
            if (mv) moveStatus(Number(mv.dataset.stMove), Number(mv.dataset.dir));
            if (hide) {
                const hidden = hide.dataset.hidden === '1';
                const r = await post({ action: 'hide_status', id: Number(hide.dataset.stHide), tenant_id: stCompany, hidden: hidden ? 1 : 0 });
                if (!r.success) { toast(r.error, 'error'); return; }
                const c = stCompanies.find(x => x.id === stCompany);
                toast(T(hidden ? 'status_hidden_done' : 'status_shown_done', { company: c ? c.name : '' }));
                drawStatuses(r.statuses);
            }
        });
        $('smSave').addEventListener('click', async () => {
            const id = Number($('smId').value) || 0;
            const cur = statusRows.find(s => s.id === id);
            const r = await post({ action: 'save_status', id: id, name: $('smName').value, stage: $('smStage').value, colour: $('smColour').value,
                is_default: $('smDefault').checked ? 1 : 0, is_active: $('smActive').checked ? 1 : 0, display_order: cur ? cur.display_order : 0,
                tenant_id: id ? 0 : stCompany });   // a new status in a company's view is that company's own
            if (!r.success) { toast(r.error, 'error'); return; }
            closeModal('poStatusModal');
            toast(T('saved'));
            drawStatuses(r.statuses);
        });
    }

    /**
     * Moves a status past its neighbour by swapping their two order values - never by
     * renumbering from positions on screen, which would reorder rows the screen is not showing
     * (other companies' own statuses). Equal values (old data) are split first.
     */
    async function moveStatus(id, dir) {
        const i = statusRows.findIndex(s => s.id === id), j = i + dir;
        if (i < 0 || j < 0 || j >= statusRows.length) return;
        const a = statusRows[i], b = statusRows[j];
        let oa = b.display_order, ob = a.display_order;
        if (oa === ob) { oa = b.display_order + dir; ob = a.display_order; }
        const save = (s, order) => post({ action: 'save_status', id: s.id, name: s.name, stage: s.stage, colour: s.colour || '', is_default: 0, is_active: s.is_active ? 1 : 0, display_order: order });
        await save(a, oa);
        const r = await save(b, ob);
        if (r.success) drawStatuses(r.statuses); else toast(r.error, 'error');
    }

    function drawStatuses(list) {
        if (list) allStatuses = list;
        const co = stCompany;
        // The shared list, or one company's: the shared ones (hidden or not) and its own.
        statusRows = allStatuses.filter(s => co ? (s.tenant_id === null || s.tenant_id === co) : s.tenant_id === null || !stCompanies.length);
        $('stCompanyHint').textContent = co ? T('status_company_hint_one') : T('status_company_hint');
        $('stBody').innerHTML = statusRows.map((s, i) => {
            const shared = s.tenant_id === null;
            const hidden = co && shared && (s.hidden_in || []).includes(co);
            // In a company's view only its own statuses move, edit and delete; a shared one hides.
            const mine = !co || !shared;
            const mv = (d, off) => '<button type="button" class="table-action-btn" data-st-move="' + s.id + '" data-dir="' + d + '" title="' + esc(T(d < 0 ? 'move_up' : 'move_down')) + '" aria-label="' + esc(T(d < 0 ? 'move_up' : 'move_down')) + '"' + (off ? ' disabled' : '') + '>' + (d < 0 ? ICON_UP : ICON_DOWN) + '</button>';
            return '<tr' + (hidden ? ' class="po-set-dim"' : '') + '>'
                + '<td><span class="po-set-dot" style="background:' + esc(/^#[0-9a-fA-F]{6}$/.test(s.colour || '') ? s.colour : 'var(--text-dim)') + '"></span><strong>' + esc(s.name) + '</strong>'
                + (s.is_default ? ' <span class="po-pn-pill">' + esc(T('status_default')) + '</span>' : '')
                + (co ? ' <span class="po-pn-pill">' + esc(T(shared ? 'status_shared' : 'status_own')) + '</span>' : '') + '</td>'
                + '<td>' + esc(window.t('purchase-orders.stages.' + s.stage)) + '</td>'
                + '<td class="po-set-nowrap">' + (mine ? mv(-1, i === 0) + mv(1, i === statusRows.length - 1) : '') + '</td>'
                + '<td>' + esc(s.in_use) + '</td>'
                + '<td><span class="po-set-state' + (s.is_active && !hidden ? ' on' : '') + '">' + esc(hidden ? T('status_hidden') : (s.is_active ? T('status_on') : T('status_off'))) + '</span></td>'
                + '<td class="po-set-nowrap">'
                + (mine ? '<button type="button" class="table-action-btn" data-st-edit="' + s.id + '" title="' + esc(T('status_edit')) + '" aria-label="' + esc(T('status_edit')) + '">' + ICON_EDIT + '</button>'
                    + (s.in_use ? '' : '<button type="button" class="table-action-btn delete" data-st-del="' + s.id + '" title="' + esc(TC('delete')) + '" aria-label="' + esc(TC('delete')) + '">' + ICON_BIN + '</button>')
                  : '<button type="button" class="btn btn-secondary po-set-small" data-st-hide="' + s.id + '" data-hidden="' + (hidden ? '0' : '1') + '">' + esc(T(hidden ? 'status_show' : 'status_hide')) + '</button>')
                + '</td></tr>';
        }).join('');
    }

    function statusDialog(s) {
        $('smTitle').textContent = s ? T('status_edit') : T('status_new');
        $('smId').value = s ? s.id : '';
        $('smName').value = s ? s.name : '';
        $('smStage').value = s ? s.stage : (stages[0] || 'new');
        $('smColour').value = s && /^#[0-9a-fA-F]{6}$/.test(s.colour || '') ? s.colour : '#64748b';
        $('smDefault').checked = !!(s && s.is_default);
        // Only a shared status can be the default - a company's own one would leave the others without.
        $('smDefaultRow').hidden = s ? s.tenant_id !== null : stCompany !== 0;
        $('smActive').checked = s ? !!s.is_active : true;
        openModal('poStatusModal');
    }

    // ------------------------------------------------------------------ Approvals (7.0.0 stage 2)
    // Chains of steps, tried in order; the first whose "Use this chain when" fits a PO is used.
    // Everything is a dropdown, tick or number - never a typed code. Saved through
    // api/purchase-orders/settings.php, which runs approvalSaveChain() (it checks every step).
    let ap = null;               // the approvals view from the server
    let chainRows = [];
    let editing = null;          // the chain in the dialog: {id, name, is_active, applies_when, steps}
    const FIELD_KEY = { 'Total': 'total', 'Category': 'category', 'Cost centre': 'cost_centre', 'Direction': 'direction', 'Supplier': 'supplier', 'Company': 'company' };
    const fieldLabel = (f) => T('field_' + (FIELD_KEY[f] || 'total'));
    const opsFor = (f) => f === 'Total' ? ['greater_than', 'less_than', 'equals', 'is_empty']
        : (f === 'Category' || f === 'Direction' || f === 'Company') ? ['equals', 'not_equals', 'is_empty'] : ['equals', 'not_equals', 'contains', 'is_empty'];

    async function approvals() {
        ap = await get('approvals');
        if (!ap.success) { toast(ap.error, 'error'); return; }
        $('apNotReady').hidden = ap.ready;
        $('apRestart').value = ap.settings.approval_restart ? '1' : '0';
        $('apPortalDocs').checked = !!ap.settings.portal_documents;
        $('apAfter').value = ap.settings.after_approval === 'warn' ? 'warn' : 'lock';
        $('apRecReject').checked = !!ap.settings.record_on_reject;
        drawChains(ap.chains);
        $('apSaveSettings').addEventListener('click', async () => {
            const r = await post({ action: 'save_approval_settings', approval_restart: $('apRestart').value === '1' ? 1 : 0,
                                   portal_documents: $('apPortalDocs').checked ? 1 : 0,
                                   after_approval: $('apAfter').value, record_on_reject: $('apRecReject').checked ? 1 : 0 });
            if (r.success) toast(T('saved')); else toast(r.error, 'error');
        });
        $('apAdd').addEventListener('click', () => chainDialog(null));
        $('apBody').addEventListener('click', async (e) => {
            const ed = e.target.closest('[data-ch-edit]'), del = e.target.closest('[data-ch-del]'), mv = e.target.closest('[data-ch-move]');
            if (ed) chainDialog(chainRows.find(c => c.id === Number(ed.dataset.chEdit)));
            if (del) {
                const c = chainRows.find(x => x.id === Number(del.dataset.chDel));
                if (!c || !window.confirm(T('chain_delete_confirm', { name: c.name }))) return;
                const r = await post({ action: 'chain_delete', id: c.id });
                if (r.success) drawChains(r.chains); else toast(r.error, 'error');
            }
            if (mv) {
                const r = await post({ action: 'chain_move', id: Number(mv.dataset.chMove), dir: Number(mv.dataset.dir) });
                if (r.success) drawChains(r.chains); else toast(r.error, 'error');
            }
        });
        $('cmAddStep').addEventListener('click', () => { collect(); editing.steps.push({ who: 'person', exclude_requester: 1 }); drawChainDialog(); });
        $('cmSave').addEventListener('click', async () => {
            collect();
            const r = await post(Object.assign({ action: 'chain_save' }, editing));
            if (!r.success) { toast(r.error, 'error'); return; }
            closeModal('poChainModal');
            toast(T('saved'));
            drawChains(r.chains);
        });
        const body = $('poChainModal');
        // A structural change (who decides, a field, add/remove/move) redraws; typing does not.
        body.addEventListener('change', (e) => { if (e.target.matches('[data-redraw]')) { collect(); drawChainDialog(); } });
        body.addEventListener('click', (e) => {
            const b = e.target.closest('[data-act]');
            if (!b) return;
            collect();
            const i = Number(b.dataset.i), ref = b.dataset.ref;
            const whenOf = (r) => r === 'chain' ? editing.applies_when : editing.steps[Number(r)].when;
            const setWhen = (r, w) => { if (r === 'chain') editing.applies_when = w; else editing.steps[Number(r)].when = w; };
            if (b.dataset.act === 'cond-add') { const w = whenOf(ref) || { match: 'all', rules: [] }; w.rules.push({ question: 'Total', op: 'greater_than', value: '', currency: (ap.currencies || ['GBP'])[0] }); setWhen(ref, w); }
            if (b.dataset.act === 'cond-del') { const w = whenOf(ref); w.rules.splice(i, 1); setWhen(ref, w.rules.length ? w : null); }
            if (b.dataset.act === 'step-del') editing.steps.splice(i, 1);
            if (b.dataset.act === 'step-up' && i > 0) [editing.steps[i - 1], editing.steps[i]] = [editing.steps[i], editing.steps[i - 1]];
            if (b.dataset.act === 'step-down' && i < editing.steps.length - 1) [editing.steps[i + 1], editing.steps[i]] = [editing.steps[i], editing.steps[i + 1]];
            drawChainDialog();
        });
    }

    function whenText(w) {
        if (!w || !w.rules || !w.rules.length) return T('every_po');
        return w.rules.map(r => fieldLabel(r.question) + ' ' + T('op_' + r.op) + (r.op.indexOf('empty') > -1 ? '' : ' ' + (r.question === 'Direction' ? window.t('purchase-orders.direction.' + r.value) : r.value) + (r.currency ? ' ' + r.currency : '')))
            .join(w.match === 'any' ? ' / ' : ' + ');
    }

    function drawChains(list) {
        chainRows = list || [];
        $('apBody').innerHTML = chainRows.length ? chainRows.map((c, i) => '<tr>'
            + '<td><strong>' + esc(c.name) + '</strong></td>'
            + '<td>' + esc(whenText(c.applies_when)) + '</td>'
            + '<td>' + c.steps.map((st, k) => esc(st.name || T('step_n', { n: k + 1 }))).join(' &rarr; ') + '</td>'
            + '<td class="po-set-nowrap">'
            + '<button type="button" class="table-action-btn" data-ch-move="' + c.id + '" data-dir="-1" title="' + esc(T('move_up')) + '" aria-label="' + esc(T('move_up')) + '"' + (i === 0 ? ' disabled' : '') + '>' + ICON_UP + '</button>'
            + '<button type="button" class="table-action-btn" data-ch-move="' + c.id + '" data-dir="1" title="' + esc(T('move_down')) + '" aria-label="' + esc(T('move_down')) + '"' + (i === chainRows.length - 1 ? ' disabled' : '') + '>' + ICON_DOWN + '</button></td>'
            + '<td><span class="po-set-state' + (c.is_active ? ' on' : '') + '">' + esc(c.is_active ? T('status_on') : T('status_off')) + '</span></td>'
            + '<td class="po-set-nowrap">'
            + '<button type="button" class="table-action-btn" data-ch-edit="' + c.id + '" title="' + esc(T('chain_edit')) + '" aria-label="' + esc(T('chain_edit')) + '">' + ICON_EDIT + '</button>'
            + '<button type="button" class="table-action-btn delete" data-ch-del="' + c.id + '" title="' + esc(TC('delete')) + '" aria-label="' + esc(TC('delete')) + '">' + ICON_BIN + '</button></td></tr>').join('')
            : '<tr><td colspan="6" class="po-dim">' + esc(T('chains_none')) + '</td></tr>';
    }

    function chainDialog(c) {
        editing = c ? JSON.parse(JSON.stringify({ id: c.id, name: c.name, is_active: c.is_active ? 1 : 0, applies_when: c.applies_when, steps: c.steps }))
                    : { id: 0, name: '', is_active: 1, applies_when: null, steps: [{ who: 'person', exclude_requester: 1 }] };
        $('cmTitle').textContent = c ? T('chain_edit') : T('chain_new');
        $('cmId').value = editing.id || '';
        $('cmName').value = editing.name;
        $('cmActive').checked = !!editing.is_active;
        drawChainDialog();
        openModal('poChainModal');
    }

    const opt = (v, label, cur) => '<option value="' + esc(v) + '"' + (String(v) === String(cur == null ? '' : cur) ? ' selected' : '') + '>' + esc(label) + '</option>';

    /** "Only when" / "Use this chain when": all-or-any, then rows of field, comparison, value. */
    function condHtml(ref, w) {
        const rules = (w && w.rules) || [];
        let h = '<div class="po-cond" data-cond="' + ref + '">';
        if (rules.length > 1) h += '<select data-k="match">' + opt('all', T('match_all'), w.match) + opt('any', T('match_any'), w.match) + '</select>';
        h += rules.map((r, i) => {
            let val;
            if (r.op.indexOf('empty') > -1) val = '';
            else if (r.question === 'Category') val = '<select data-k="value">' + (ap.categories || []).map(c => opt(c.name, c.name, r.value)).join('') + '</select>';
            else if (r.question === 'Company') val = '<select data-k="value">' + (ap.companies || []).map(c => opt(c.name, c.name, r.value)).join('') + '</select>';   // 7.0.0 stage 3
            else if (r.question === 'Direction') val = '<select data-k="value">' + opt('received', window.t('purchase-orders.direction.received'), r.value) + opt('issued', window.t('purchase-orders.direction.issued'), r.value) + '</select>';
            else val = '<input data-k="value" ' + (r.question === 'Total' ? 'type="number" step="0.01" min="0"' : 'type="text" maxlength="255"') + ' value="' + esc(r.value) + '">';
            const cur = r.question === 'Total' && r.op !== 'is_empty'
                ? '<select data-k="currency" aria-label="' + esc(T('currency')) + '">' + (window.Money && window.Money.optionsHtml ? window.Money.optionsHtml(r.currency)
                    : (ap.currencies || []).concat(r.currency && !(ap.currencies || []).includes(r.currency) ? [r.currency] : []).map(x => opt(x, x, r.currency)).join('')) + '</select>' : '';
            return '<div class="po-cond-row" data-rule="' + i + '"><select data-k="question" data-redraw="1">' + ap.fields.map(f => opt(f, fieldLabel(f), r.question)).join('') + '</select>'
                + '<select data-k="op" data-redraw="1">' + opsFor(r.question).map(o => opt(o, T('op_' + o), r.op)).join('') + '</select>' + val + cur
                + '<button type="button" class="table-action-btn delete" data-act="cond-del" data-ref="' + ref + '" data-i="' + i + '" title="' + esc(T('remove')) + '" aria-label="' + esc(T('remove')) + '">' + ICON_BIN + '</button></div>';
        }).join('');
        return h + '<button type="button" class="btn btn-secondary" data-act="cond-add" data-ref="' + ref + '">' + esc(T('add_condition')) + '</button></div>';
    }

    function personTeam(prefix, p, withCounts) {
        p = p || {};
        if (p.who === 'team') {
            return '<label>' + esc(T('team')) + ' <select data-k="' + prefix + 'team_id">' + opt('', '', '') + ap.teams.map(t => opt(t.id, t.name, p.team_id)).join('') + '</select></label>'
                + (withCounts ? '<label>' + esc(T('approvals_needed')) + ' <input type="number" min="1" max="20" data-k="' + prefix + 'approvals_required" value="' + esc(p.approvals_required || 1) + '"></label>'
                    + '<label>' + esc(T('rejections_needed')) + ' <input type="number" min="1" max="20" data-k="' + prefix + 'rejections_required" value="' + esc(p.rejections_required || 1) + '"></label>' : '');
        }
        return '<label>' + esc(T('approver')) + ' <select data-k="' + prefix + 'approver_id">' + opt('', '', '') + ap.analysts.map(a => opt(a.id, a.name, p.approver_id)).join('') + '</select></label>';
    }

    function drawChainDialog() {
        $('cmWhen').innerHTML = condHtml('chain', editing.applies_when);
        const n = editing.steps.length;
        $('cmSteps').innerHTML = editing.steps.map((st, i) => {
            const fb = st.fallback || null;
            return '<div class="po-step-edit" data-step="' + i + '"><div class="po-step-edit-head"><strong>' + esc(T('step_n', { n: i + 1 })) + '</strong><span>'
                + '<button type="button" class="table-action-btn" data-act="step-up" data-i="' + i + '" aria-label="' + esc(T('move_up')) + '"' + (i === 0 ? ' disabled' : '') + '>' + ICON_UP + '</button>'
                + '<button type="button" class="table-action-btn" data-act="step-down" data-i="' + i + '" aria-label="' + esc(T('move_down')) + '"' + (i === n - 1 ? ' disabled' : '') + '>' + ICON_DOWN + '</button>'
                + (n > 1 ? '<button type="button" class="table-action-btn delete" data-act="step-del" data-i="' + i + '" aria-label="' + esc(T('remove')) + '">' + ICON_BIN + '</button>' : '') + '</span></div>'
                + '<div class="po-step-edit-grid">'
                + '<label>' + esc(T('step_name')) + ' <input type="text" data-k="name" maxlength="100" placeholder="' + esc(T('step_name_ph')) + '" value="' + esc(st.name) + '"></label>'
                + '<label>' + esc(T('step_who')) + ' <select data-k="who" data-redraw="1">' + ['person', 'team', 'manager', 'cc_owner'].map(w => opt(w, window.t('purchase-orders.approval.who_' + w), st.who)).join('') + '</select></label>'
                + (st.who === 'person' || st.who === 'team' ? personTeam('', st, true) : '')
                + (st.who === 'person' ? '<label class="po-set-check"><input type="checkbox" data-k="may_self"' + (st.exclude_requester === 0 ? ' checked' : '') + '> ' + esc(T('may_self')) + '</label>' : '')
                + '<label>' + esc(T('step_status')) + ' <select data-k="status_id">' + opt('', T('step_status_none'), st.status_id) + ap.statuses.map(x => opt(x.id, x.name, st.status_id)).join('') + '</select></label>'
                + '</div>'
                + '<div class="po-step-edit-sub"><span class="po-dim">' + esc(T('step_when')) + '</span>' + condHtml(String(i), st.when) + '</div>'
                + '<div class="po-step-edit-sub"><label>' + esc(T('fallback')) + ' <select data-k="fb_who" data-redraw="1">' + opt('', T('fallback_none'), fb ? fb.who : '')
                    + opt('person', T('fallback_person'), fb ? fb.who : '') + opt('team', T('fallback_team'), fb ? fb.who : '') + '</select></label>'
                    + (fb ? personTeam('fb_', fb, true) : '') + '</div>'
                + '</div>';
        }).join('');
    }

    /** Read the dialog back into `editing`. */
    function collect() {
        editing.name = $('cmName').value;
        editing.is_active = $('cmActive').checked ? 1 : 0;
        const readCond = (box) => {
            if (!box) return null;
            const rules = Array.from(box.querySelectorAll('.po-cond-row')).map(row => {
                const g = (k) => { const el = row.querySelector('[data-k="' + k + '"]'); return el ? el.value : ''; };
                const r = { question: g('question'), op: g('op'), value: g('value') };
                if (!opsFor(r.question).includes(r.op)) r.op = opsFor(r.question)[0];
                if (r.question === 'Total' && g('currency')) r.currency = g('currency');
                return r;
            });
            const m = box.querySelector('[data-k="match"]');
            return rules.length ? { match: m ? m.value : 'all', rules: rules } : null;
        };
        editing.applies_when = readCond(document.querySelector('#cmWhen .po-cond'));
        editing.steps = Array.from(document.querySelectorAll('#cmSteps .po-step-edit')).map((box, i) => {
            const old = editing.steps[i] || {};
            const g = (k) => { const el = box.querySelector('.po-step-edit-grid [data-k="' + k + '"], .po-step-edit-sub > label [data-k="' + k + '"], .po-step-edit-sub > label > [data-k="' + k + '"]'); return el ? el.value : undefined; };
            const st = { name: g('name') || '', who: g('who') || 'person' };
            if (st.who !== old.who) { /* a new kind of step starts clean */ }
            if (st.who === 'person') {
                st.approver_id = Number(g('approver_id')) || null;
                const ms = box.querySelector('[data-k="may_self"]');
                st.exclude_requester = ms && ms.checked ? 0 : 1;
            }
            if (st.who === 'team') {
                st.team_id = Number(g('team_id')) || null;
                st.approvals_required = Number(g('approvals_required')) || 1;
                st.rejections_required = Number(g('rejections_required')) || 1;
            }
            st.status_id = Number(g('status_id')) || null;
            st.when = readCond(box.querySelector('.po-step-edit-sub .po-cond'));
            const fbWho = box.querySelector('[data-k="fb_who"]').value;
            if (fbWho) {
                const fq = (k) => { const el = box.querySelector('[data-k="fb_' + k + '"]'); return el ? el.value : ''; };
                st.fallback = fbWho === 'team'
                    ? { who: 'team', team_id: Number(fq('team_id')) || null, approvals_required: Number(fq('approvals_required')) || 1, rejections_required: Number(fq('rejections_required')) || 1 }
                    : { who: 'person', approver_id: Number(fq('approver_id')) || null };
            } else st.fallback = null;
            return st;
        });
    }

    // ------------------------------------------------------------------ simple lists
    // Categories (7.0.0 stage 2) and Organisation roles (#603) are the same kind of list - a
    // name, an order, In use, and delete while nothing uses it - drawn by ONE function. o:
    //   view / key  the GET view and its list in the answer;  action  'category' -> category_save...
    //   p           the ids' prefix: <p>Add, <p>Body;  m  the dialog's: <m>Title, <m>Id, <m>Name, <m>Active, <m>Save
    //   modal       the dialog;  words  {edit, add, none, del} - settings.* keys
    async function simpleList(o) {
        let rows = [];
        const d = await get(o.view);
        if (!d.success) { toast(d.error, 'error'); return; }
        const draw = (list) => {
            rows = list || [];
            $(o.p + 'Body').innerHTML = rows.length ? rows.map((c, i) => '<tr><td><strong>' + esc(c.name) + '</strong></td>'
                + '<td class="po-set-nowrap">'
                + '<button type="button" class="table-action-btn" data-sl-move="' + c.id + '" data-dir="-1" title="' + esc(T('move_up')) + '" aria-label="' + esc(T('move_up')) + '"' + (i === 0 ? ' disabled' : '') + '>' + ICON_UP + '</button>'
                + '<button type="button" class="table-action-btn" data-sl-move="' + c.id + '" data-dir="1" title="' + esc(T('move_down')) + '" aria-label="' + esc(T('move_down')) + '"' + (i === rows.length - 1 ? ' disabled' : '') + '>' + ICON_DOWN + '</button></td>'
                + '<td>' + esc(c.in_use) + '</td>'
                + '<td><span class="po-set-state' + (c.is_active ? ' on' : '') + '">' + esc(c.is_active ? T('status_on') : T('status_off')) + '</span></td>'
                + '<td class="po-set-nowrap"><button type="button" class="table-action-btn" data-sl-edit="' + c.id + '" title="' + esc(T(o.words.edit)) + '" aria-label="' + esc(T(o.words.edit)) + '">' + ICON_EDIT + '</button>'
                + (c.in_use ? '' : '<button type="button" class="table-action-btn delete" data-sl-del="' + c.id + '" title="' + esc(TC('delete')) + '" aria-label="' + esc(TC('delete')) + '">' + ICON_BIN + '</button>') + '</td></tr>').join('')
                : '<tr><td colspan="5" class="po-dim">' + esc(T(o.words.none)) + '</td></tr>';
        };
        const dialog = (c) => {
            $(o.m + 'Title').textContent = c ? T(o.words.edit) : T(o.words.add);
            $(o.m + 'Id').value = c ? c.id : '';
            $(o.m + 'Name').value = c ? c.name : '';
            $(o.m + 'Active').checked = c ? !!c.is_active : true;
            openModal(o.modal);
        };
        draw(d[o.key]);
        $(o.p + 'Add').addEventListener('click', () => dialog(null));
        $(o.p + 'Body').addEventListener('click', async (e) => {
            const ed = e.target.closest('[data-sl-edit]'), del = e.target.closest('[data-sl-del]'), mv = e.target.closest('[data-sl-move]');
            if (ed) dialog(rows.find(c => c.id === Number(ed.dataset.slEdit)));
            if (del) {
                const c = rows.find(x => x.id === Number(del.dataset.slDel));
                if (!c || !window.confirm(T(o.words.del, { name: c.name }))) return;
                const r = await post({ action: o.action + '_delete', id: c.id });
                if (r.success) draw(r[o.key]); else toast(r.error, 'error');
            }
            if (mv) {
                const r = await post({ action: o.action + '_move', id: Number(mv.dataset.slMove), dir: Number(mv.dataset.dir) });
                if (r.success) draw(r[o.key]); else toast(r.error, 'error');
            }
        });
        $(o.m + 'Save').addEventListener('click', async () => {
            const r = await post({ action: o.action + '_save', id: Number($(o.m + 'Id').value) || 0, name: $(o.m + 'Name').value, is_active: $(o.m + 'Active').checked ? 1 : 0 });
            if (!r.success) { toast(r.error, 'error'); return; }
            closeModal(o.modal);
            toast(T('saved'));
            draw(r[o.key]);
        });
    }
    const categories = () => simpleList({ view: 'categories', key: 'categories', action: 'category', p: 'ca', m: 'km', modal: 'poCategoryModal',
        words: { edit: 'category_edit', add: 'category_new', none: 'categories_none', del: 'category_delete_confirm' } });
    const orgRoles = () => simpleList({ view: 'org_roles', key: 'roles', action: 'org_role', p: 'or', m: 'om', modal: 'poOrgRoleModal',
        words: { edit: 'org_role_edit', add: 'org_role_new', none: 'org_roles_none', del: 'org_role_delete_confirm' } });

    // ------------------------------------------------------------------ Tax rates (7.0.0 stage 3)
    let taxRows = [];
    const pct = (n) => String(Number(n)).replace(/\.0+$/, '') + '%';
    async function taxRates() {
        const d = await get('tax');
        if (!d.success) { toast(d.error, 'error'); return; }
        $('txNotReady').hidden = !!d.ready;
        taxCompanies = d.multi ? (d.companies || []) : [];
        $('txEntered').value = d.amounts_entered;
        drawTax(d.rates);
        $('txSaveSettings').addEventListener('click', async () => {
            const r = await post({ action: 'save_tax_settings', amounts_entered: $('txEntered').value });
            if (r.success) toast(T('saved')); else toast(r.error, 'error');
        });
        $('txAdd').addEventListener('click', () => taxDialog(null));
        $('txBody').addEventListener('click', async (e) => {
            const ed = e.target.closest('[data-tx-edit]'), del = e.target.closest('[data-tx-del]'), mv = e.target.closest('[data-tx-move]');
            if (ed) taxDialog(taxRows.find(x => x.id === Number(ed.dataset.txEdit)));
            if (del) {
                const x = taxRows.find(y => y.id === Number(del.dataset.txDel));
                if (!x || !window.confirm(T('tax_delete_confirm', { name: x.name }))) return;
                const r = await post({ action: 'tax_delete', id: x.id });
                if (r.success) drawTax(r.rates); else toast(r.error, 'error');
            }
            if (mv) {
                const r = await post({ action: 'tax_move', id: Number(mv.dataset.txMove), dir: Number(mv.dataset.dir) });
                if (r.success) drawTax(r.rates); else toast(r.error, 'error');
            }
        });
        $('xmSave').addEventListener('click', async () => {
            const r = await post({ action: 'tax_save', id: Number($('xmId').value) || 0, name: $('xmName').value, percent: $('xmPercent').value,
                                   is_default: $('xmDefault').checked ? 1 : 0, is_active: $('xmActive').checked ? 1 : 0,
                                   companies: taxCompanies.length ? Array.from($('xmCompanies').querySelectorAll('input:checked')).map(i => Number(i.value)) : undefined });
            if (!r.success) { toast(r.error, 'error'); return; }
            closeModal('poTaxModal');
            toast(T('saved'));
            drawTax(r.rates);
        });
    }
    function drawTax(list) {
        taxRows = list || [];
        $('txBody').innerHTML = taxRows.length ? taxRows.map((x, i) => '<tr><td><strong>' + esc(x.name) + '</strong>'
            + (x.is_default ? ' <span class="po-set-state on">' + esc(T('tax_default')) + '</span>' : '')
            + (taxCompanies.length && x.companies.length ? '<div class="po-dim">' + esc(companyNames(x.companies)) + '</div>' : '') + '</td>'
            + '<td class="num">' + esc(pct(x.percent)) + '</td>'
            + '<td class="po-set-nowrap">'
            + '<button type="button" class="table-action-btn" data-tx-move="' + x.id + '" data-dir="-1" title="' + esc(T('move_up')) + '" aria-label="' + esc(T('move_up')) + '"' + (i === 0 ? ' disabled' : '') + '>' + ICON_UP + '</button>'
            + '<button type="button" class="table-action-btn" data-tx-move="' + x.id + '" data-dir="1" title="' + esc(T('move_down')) + '" aria-label="' + esc(T('move_down')) + '"' + (i === taxRows.length - 1 ? ' disabled' : '') + '>' + ICON_DOWN + '</button></td>'
            + '<td>' + esc(x.in_use) + '</td>'
            + '<td><span class="po-set-state' + (x.is_active ? ' on' : '') + '">' + esc(x.is_active ? T('status_on') : T('status_off')) + '</span></td>'
            + '<td class="po-set-nowrap"><button type="button" class="table-action-btn" data-tx-edit="' + x.id + '" title="' + esc(T('tax_edit')) + '" aria-label="' + esc(T('tax_edit')) + '">' + ICON_EDIT + '</button>'
            + (x.in_use ? '' : '<button type="button" class="table-action-btn delete" data-tx-del="' + x.id + '" title="' + esc(TC('delete')) + '" aria-label="' + esc(TC('delete')) + '">' + ICON_BIN + '</button>') + '</td></tr>').join('')
            : '<tr><td colspan="6" class="po-dim">' + esc(T('tax_none')) + '</td></tr>';
    }
    let taxCompanies = [];   // several companies: the ones a rate can be kept to
    const companyNames = (ids) => ids.map(id => (taxCompanies.find(c => Number(c.id) === id) || {}).name).filter(Boolean).join(', ');
    function taxDialog(x) {
        $('xmCompaniesBox').hidden = !taxCompanies.length;
        $('xmCompanies').innerHTML = taxCompanies.map(c => '<label class="po-set-check"><input type="checkbox" value="' + c.id + '"' + (x && x.companies.includes(Number(c.id)) ? ' checked' : '') + '> ' + esc(c.name) + '</label>').join('');
        $('xmTitle').textContent = x ? T('tax_edit') : T('tax_new');
        $('xmId').value = x ? x.id : '';
        $('xmName').value = x ? x.name : '';
        $('xmPercent').value = x ? x.percent : '';
        $('xmDefault').checked = x ? !!x.is_default : !taxRows.length;   // the first rate is the default
        $('xmActive').checked = x ? !!x.is_active : true;
        openModal('poTaxModal');
    }

    // ------------------------------------------------------------------ AI (7.0.0 stage 4)
    // The provider panel saves itself (ai-settings.js -> api/system/ai/*); this is the assistant's own two settings.
    async function aiSettings() {
        const d = await get('ai');
        if (!d.success) { toast(d.error, 'error'); return; }
        $('aiDocs').checked = !!d.settings.ai_documents;
        $('aiMemory').value = d.settings.assistant_memory;
        $('aiSave').addEventListener('click', async () => {
            const r = await post({ action: 'save_ai_settings', ai_documents: $('aiDocs').checked ? 1 : 0, assistant_memory: $('aiMemory').value });
            if (r.success) toast(T('saved')); else toast(r.error, 'error');
        });
    }

    document.addEventListener('DOMContentLoaded', () => {
        if ($('ai-tab')) aiSettings();            // 7.0.0 stage 4
        if ($('tax-tab')) taxRates();             // 7.0.0 stage 3
        if ($('budgets-tab')) budgetSettings();  // 7.0.0 stage 3
        if ($('general-tab')) general();
        if ($('numbering-tab')) numbering();
        if ($('statuses-tab')) statuses();
        if ($('approvals-tab')) approvals();     // 7.0.0 stage 2
        if ($('categories-tab')) categories();
        if ($('org-roles-tab')) orgRoles();   // #603
    });
})();
