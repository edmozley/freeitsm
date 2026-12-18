/**
 * Purchase orders -> Settings (7.0.0, discussion #559): General, Numbering, Statuses.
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
        $('gCur').insertAdjacentHTML('beforeend', (Array.isArray(d.currencies) ? d.currencies : Object.keys(d.currencies || {})).map(c => '<option value="' + esc(c) + '">' + esc(c) + '</option>').join(''));
        $('gCur').value = s.default_currency || '';
        $('gRcv').value = s.dir_code_received;
        $('gIss').value = s.dir_code_issued;
        $('gDays').value = s.overdue_days;
        $('gSave').addEventListener('click', async () => {
            const r = await post({ action: 'save_general', lines_enabled: $('gLines').checked ? 1 : 0, default_currency: $('gCur').value,
                dir_code_received: $('gRcv').value, dir_code_issued: $('gIss').value, overdue_days: $('gDays').value });
            if (r.success) toast(T('saved')); else toast(r.error, 'error');
        });
    }

    // ================================================================ Numbering
    const SEP_WORD = { '-': 'sep_hyphen', '/': 'sep_slash', '.': 'sep_dot', '': 'sep_none' };
    let st = null;      // the screen from the server
    let parts = [];     // the format being edited
    const listById = (id) => (st.lists || []).find(l => l.id === Number(id));

    async function numbering() {
        const d = await get('numbering');
        if (!d.success) { toast(d.error, 'error'); return; }
        apply(d);
        document.querySelectorAll('[data-pn-add]').forEach(b => b.addEventListener('click', () => {
            const k = b.dataset.pnAdd;
            if (k === 'text') parts.push({ t: 'text', v: '' });
            else if (k === 'seq') parts.push({ t: 'seq', digits: 4 });
            else parts.push({ t: k });
            drawParts();
        }));
        $('pnAddList').addEventListener('change', (e) => { if (!e.target.value) return; parts.push({ t: 'list', id: Number(e.target.value) }); drawParts(); });
        $('pnSeparator').addEventListener('change', drawExample);
        $('pnParts').addEventListener('input', (e) => {
            const i = e.target.dataset.pnI;
            if (i === undefined) return;
            const p = parts[Number(i)];
            if (p.t === 'text') p.v = e.target.value; else p.digits = Number(e.target.value) || 4;
            drawExample();
        });
        $('pnParts').addEventListener('click', (e) => {
            const mv = e.target.closest('[data-pn-move]'), del = e.target.closest('[data-pn-del]');
            if (mv) { const [i, dir] = mv.dataset.pnMove.split(':').map(Number); const j = i + dir; [parts[i], parts[j]] = [parts[j], parts[i]]; drawParts(); }
            if (del) { parts.splice(Number(del.dataset.pnDel), 1); drawParts(); }
        });
        $('pnSave').addEventListener('click', async () => {
            const ticks = [...document.querySelectorAll('[data-pn-scope]')];
            const r = await post({ action: 'save_numbering', parts: parts, separator: $('pnSeparator').value, reset: $('pnReset').value, year: $('pnYear').value,
                scope: ticks.length ? ticks.filter(c => c.checked).map(c => Number(c.dataset.pnScope)) : null });
            if (r.success) { toast(T('saved')); apply(r); } else toast(r.error, 'error');
        });
        // Lists and values: two small dialogs, as in Projects.
        $('pnListAdd').addEventListener('click', () => listDialog(null));
        $('pnLists').addEventListener('click', (e) => {
            const le = e.target.closest('[data-pn-list-edit]'), va = e.target.closest('[data-pn-value-add]'), ve = e.target.closest('[data-pn-value-edit]');
            if (le) listDialog(listById(le.dataset.pnListEdit));
            if (va) valueDialog(Number(va.dataset.pnValueAdd), null);
            if (ve) { const l = listById(ve.dataset.pnList); valueDialog(l.id, l.values.find(v => v.id === Number(ve.dataset.pnValueEdit))); }
        });
        $('lmSave').addEventListener('click', () => call({ action: 'list_save', id: Number($('lmId').value) || 0, name: $('lmName').value }, 'poListModal'));
        $('lmDelete').addEventListener('click', () => {
            const l = listById($('lmId').value);
            if (l && confirm(T('delete_list_confirm', { name: l.name }))) call({ action: 'list_delete', id: l.id }, 'poListModal');
        });
        $('vmSave').addEventListener('click', () => call({ action: 'value_save', id: Number($('vmId').value) || 0, list_id: Number($('vmList').value),
            code: $('vmCode').value, label: $('vmLabel').value, is_active: $('vmActive').checked ? 1 : 0 }, 'poValueModal'));
        $('vmDelete').addEventListener('click', () => {
            if (confirm(T('delete_value_confirm', { code: $('vmCode').value }))) call({ action: 'value_delete', id: Number($('vmId').value) }, 'poValueModal');
        });
    }

    /** Sends a list/value action; closes the dialog and redraws on success. */
    async function call(body, modal) {
        const r = await post(body);
        if (!r.success) { toast(r.error, 'error'); return; }
        if (modal) closeModal(modal);
        apply(r, true);
    }

    /** Takes a server reply and redraws from it. keepFormat: a list/value change keeps the unsaved format. */
    function apply(r, keepFormat) {
        const ticks = [...document.querySelectorAll('[data-pn-scope]')];
        const keptScope = ticks.length ? (ticks.every(c => c.checked) ? 'all' : ticks.filter(c => c.checked).map(c => Number(c.dataset.pnScope))) : null;
        st = r;
        if (!keepFormat || !parts.length) {
            parts = (r.config.parts || []).map(p => Object.assign({}, p));
            $('pnSeparator').innerHTML = (r.separators || []).map(s => '<option value="' + esc(s) + '">' + esc(T(SEP_WORD[s])) + '</option>').join('');
            $('pnSeparator').value = r.config.separator;
            $('pnReset').value = r.config.reset;
            $('pnYear').value = r.config.year;
        } else if (keptScope !== null) {
            st.config.scope = keptScope;
        }
        $('pnIssued').textContent = r.issued === 1 ? T('issued_one') : T('issued', { count: r.issued || 0 });
        drawParts();
        drawLists();
    }

    /** The format's parts as chips, the list dropdown, the scope ticks and the example. */
    function drawParts() {
        const ticks = [...document.querySelectorAll('[data-pn-scope]')];
        if (ticks.length) st.config.scope = ticks.every(c => c.checked) ? 'all' : ticks.filter(c => c.checked).map(c => Number(c.dataset.pnScope));
        $('pnParts').innerHTML = parts.map((p, i) => {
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
        document.querySelectorAll('[data-pn-add]').forEach(b => { b.disabled = b.dataset.pnAdd !== 'text' && parts.some(p => p.t === b.dataset.pnAdd); });
        const used = parts.filter(p => p.t === 'list').map(p => p.id);
        $('pnAddList').innerHTML = '<option value="">' + esc(T('add_list')) + '</option>'
            + (st.lists || []).filter(l => !used.includes(l.id)).map(l => '<option value="' + l.id + '">' + esc(l.name) + '</option>').join('');
        const inFormat = parts.filter(p => p.t === 'list');
        const scope = st.config.scope === 'all' ? null : (st.config.scope || []);
        $('pnScope').innerHTML = inFormat.length
            ? inFormat.map(p => '<label class="po-set-check"><input type="checkbox" data-pn-scope="' + p.id + '"' + (scope === null || scope.includes(p.id) ? ' checked' : '') + '> ' + esc((listById(p.id) || {}).name || '?') + '</label>').join('')
            : '<span class="po-pn-muted">' + esc(T('scope_none')) + '</span>';
        drawExample();
    }

    /** The example number, worked out as NumberingEngine::build() does: the first value of each list, this year, 1. */
    function drawExample() {
        if (!parts.length) { $('pnExample').textContent = T('example_none'); return; }
        const sep = $('pnSeparator').value;
        const rcv = (st.settings && st.settings.dir_code_received) || 'RCV';
        $('pnExample').textContent = parts.map(p => {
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
        $('pnLists').innerHTML = lists.length ? lists.map(l =>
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

    // ================================================================ Statuses
    let statusRows = [];
    let stages = [];

    async function statuses() {
        const d = await get('statuses');
        if (!d.success) { toast(d.error, 'error'); return; }
        stages = d.stages || [];
        $('smStage').innerHTML = stages.map(g => '<option value="' + esc(g) + '">' + esc(window.t('purchase-orders.stages.' + g)) + '</option>').join('');
        drawStatuses(d.statuses);
        $('stAdd').addEventListener('click', () => statusDialog(null));
        $('stBody').addEventListener('click', async (e) => {
            const ed = e.target.closest('[data-st-edit]'), del = e.target.closest('[data-st-del]'), mv = e.target.closest('[data-st-move]');
            if (ed) statusDialog(statusRows.find(s => s.id === Number(ed.dataset.stEdit)));
            if (del) {
                const s = statusRows.find(x => x.id === Number(del.dataset.stDel));
                if (!s || !confirm(T('status_delete_confirm', { name: s.name }))) return;
                const r = await post({ action: 'delete_status', id: s.id });
                if (r.success) drawStatuses(r.statuses); else toast(r.error, 'error');
            }
            if (mv) moveStatus(Number(mv.dataset.stMove), Number(mv.dataset.dir));
        });
        $('smSave').addEventListener('click', async () => {
            const id = Number($('smId').value) || 0;
            const cur = statusRows.find(s => s.id === id);
            const r = await post({ action: 'save_status', id: id, name: $('smName').value, stage: $('smStage').value, colour: $('smColour').value,
                is_default: $('smDefault').checked ? 1 : 0, is_active: $('smActive').checked ? 1 : 0, display_order: cur ? cur.display_order : 0 });
            if (!r.success) { toast(r.error, 'error'); return; }
            closeModal('poStatusModal');
            toast(T('saved'));
            drawStatuses(r.statuses);
        });
    }

    /** Swaps a status with its neighbour: two saves, each with every field it already has. */
    async function moveStatus(id, dir) {
        const i = statusRows.findIndex(s => s.id === id), j = i + dir;
        if (i < 0 || j < 0 || j >= statusRows.length) return;
        const a = statusRows[i], b = statusRows[j];
        // Orders may repeat (old data): give the pair distinct slots from their positions.
        const oa = (j + 1) * 10, ob = (i + 1) * 10;
        const save = (s, order) => post({ action: 'save_status', id: s.id, name: s.name, stage: s.stage, colour: s.colour || '', is_default: 0, is_active: s.is_active ? 1 : 0, display_order: order });
        await save(a, oa);
        const r = await save(b, ob);
        if (r.success) drawStatuses(r.statuses); else toast(r.error, 'error');
    }

    function drawStatuses(list) {
        statusRows = list || [];
        $('stBody').innerHTML = statusRows.map((s, i) => '<tr>'
            + '<td><span class="po-set-dot" style="background:' + esc(/^#[0-9a-fA-F]{6}$/.test(s.colour || '') ? s.colour : 'var(--text-dim)') + '"></span><strong>' + esc(s.name) + '</strong>'
            + (s.is_default ? ' <span class="po-pn-pill">' + esc(T('status_default')) + '</span>' : '') + '</td>'
            + '<td>' + esc(window.t('purchase-orders.stages.' + s.stage)) + '</td>'
            + '<td class="po-set-nowrap">'
            + '<button type="button" class="table-action-btn" data-st-move="' + s.id + '" data-dir="-1" title="' + esc(T('move_up')) + '" aria-label="' + esc(T('move_up')) + '"' + (i === 0 ? ' disabled' : '') + '>' + ICON_UP + '</button>'
            + '<button type="button" class="table-action-btn" data-st-move="' + s.id + '" data-dir="1" title="' + esc(T('move_down')) + '" aria-label="' + esc(T('move_down')) + '"' + (i === statusRows.length - 1 ? ' disabled' : '') + '>' + ICON_DOWN + '</button></td>'
            + '<td>' + esc(s.in_use) + '</td>'
            + '<td><span class="po-set-state' + (s.is_active ? ' on' : '') + '">' + esc(s.is_active ? T('status_on') : T('status_off')) + '</span></td>'
            + '<td class="po-set-nowrap">'
            + '<button type="button" class="table-action-btn" data-st-edit="' + s.id + '" title="' + esc(T('status_edit')) + '" aria-label="' + esc(T('status_edit')) + '">' + ICON_EDIT + '</button>'
            + (s.in_use ? '' : '<button type="button" class="table-action-btn delete" data-st-del="' + s.id + '" title="' + esc(TC('delete')) + '" aria-label="' + esc(TC('delete')) + '">' + ICON_BIN + '</button>')
            + '</td></tr>').join('');
    }

    function statusDialog(s) {
        $('smTitle').textContent = s ? T('status_edit') : T('status_new');
        $('smId').value = s ? s.id : '';
        $('smName').value = s ? s.name : '';
        $('smStage').value = s ? s.stage : (stages[0] || 'new');
        $('smColour').value = s && /^#[0-9a-fA-F]{6}$/.test(s.colour || '') ? s.colour : '#64748b';
        $('smDefault').checked = !!(s && s.is_default);
        $('smActive').checked = s ? !!s.is_active : true;
        openModal('poStatusModal');
    }

    document.addEventListener('DOMContentLoaded', () => {
        if ($('general-tab')) general();
        if ($('numbering-tab')) numbering();
        if ($('statuses-tab')) statuses();
    });
})();
