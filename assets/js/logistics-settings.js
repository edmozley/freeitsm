/**
 * Logistics -> Settings (#554): couriers' services, purposes and states.
 *
 * The house layout (UI-Style-Guide, "Layout of a settings page"; the pattern of
 * assets/js/purchase-orders-settings.js): each tab is a table of records - name first, row
 * actions as icons, order as up and down arrows - and Add / Edit open the shared dialog
 * (.modal). Saved through api/logistics/settings.php, which checks each tab's permission and
 * validates every value (includes/services/logistics.php). Nothing is deleted: a record that
 * is no longer wanted is switched off (In use), because shipments refer to it.
 *
 * TRAP: renderSettingsTabBar()'s buttons call window.switchTab() - without it the first tab
 * shows and the others can never open (Ed found Purposes and States "broken" that way).
 *
 * @wiki Logistics-Developer-Guide
 */
(function () {
    'use strict';
    const API = window.LG_SETTINGS_API;
    const T = (k, p) => window.t('logistics.' + k, p);
    const S = (k, p) => T('settings.' + k, p);
    const TC = k => window.t('common.' + k);
    const $ = id => document.getElementById(id);
    const esc = v => String(v == null ? '' : v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    const toast = (m, k) => { if (typeof window.showToast === 'function') window.showToast(m, k || 'success'); };
    const ICON_EDIT = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>';
    const ICON_UP = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="18 15 12 9 6 15"/></svg>';
    const ICON_DOWN = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>';
    let data = null;

    /** The switcher renderSettingsTabBar()'s buttons call. One page mode (settings-view.js) steps around it. */
    window.switchTab = function (tab) {
        document.querySelectorAll('.tabs .tab').forEach(b => b.classList.toggle('active', b.dataset.tab === tab));
        document.querySelectorAll('.tab-content').forEach(c => c.classList.toggle('active', c.id === tab + '-tab'));
        history.replaceState(null, '', '?tab=' + tab);
    };

    // ---- dialogs (the shared .modal, opened with .active) ----
    const openModal = id => { $(id).classList.add('active'); $(id).setAttribute('aria-hidden', 'false'); const f = $(id).querySelector('input:not([type=hidden]), select'); if (f) setTimeout(() => f.focus(), 50); };
    const closeModal = id => { $(id).classList.remove('active'); $(id).setAttribute('aria-hidden', 'true'); };
    document.addEventListener('click', e => {
        const c = e.target.closest('[data-lg-close]');
        if (c) closeModal(c.dataset.lgClose);
        else if (e.target.classList && e.target.classList.contains('modal')) closeModal(e.target.id);
    });
    document.addEventListener('keydown', e => { if (e.key === 'Escape') document.querySelectorAll('.modal.active').forEach(m => closeModal(m.id)); });

    const opts = (list, sel, blank) => (blank !== undefined ? '<option value="">' + esc(blank) + '</option>' : '')
        + list.map(o => '<option value="' + esc(o.id) + '"' + (String(o.id) === String(sel) ? ' selected' : '') + '>' + esc(o.name) + '</option>').join('');
    const inUse = on => '<span class="lg-set-state' + (on ? ' on' : '') + '">' + esc(on ? S('yes') : S('no')) + '</span>';
    const editBtn = (kind, id, label) => '<button type="button" class="table-action-btn" data-edit="' + kind + '" data-id="' + id + '" title="' + esc(label) + '" aria-label="' + esc(label) + '">' + ICON_EDIT + '</button>';
    const moveBtns = (kind, id, i, n) =>
        '<button type="button" class="table-action-btn" data-move="' + kind + '" data-id="' + id + '" data-dir="-1" title="' + esc(S('move_up')) + '" aria-label="' + esc(S('move_up')) + '"' + (i === 0 ? ' disabled' : '') + '>' + ICON_UP + '</button>'
        + '<button type="button" class="table-action-btn" data-move="' + kind + '" data-id="' + id + '" data-dir="1" title="' + esc(S('move_down')) + '" aria-label="' + esc(S('move_down')) + '"' + (i === n - 1 ? ' disabled' : '') + '>' + ICON_DOWN + '</button>';
    const empty = cols => '<tr><td colspan="' + cols + '" class="lg-set-empty">' + esc(S('none')) + '</td></tr>';
    const dot = c => '<span class="lg-set-dot" style="background:' + esc(/^#[0-9a-fA-F]{6}$/.test(c || '') ? c : 'var(--text-dim)') + '"></span>';

    // ================================================================ draw
    function draw() {
        if ($('lsServices')) {
            $('lsServices').innerHTML = data.services.length ? data.services.map(s => '<tr>'
                + '<td>' + esc(s.supplier_name || '-') + '</td>'
                + '<td><strong>' + esc(s.name) + '</strong>' + (s.is_default ? ' <span class="lg-set-pill">' + esc(S('col_default')) + '</span>' : '') + '</td>'
                + '<td class="lg-set-url">' + (s.tracking_url ? esc(s.tracking_url) : '<span class="lg-set-dim">-</span>') + '</td>'
                + '<td>' + inUse(s.is_active) + '</td>'
                + '<td class="lg-set-nowrap">' + editBtn('service', s.id, S('edit_service')) + '</td></tr>').join('') : empty(5);
        }
        if ($('lsPurposes')) {
            const n = data.purposes.length;
            $('lsPurposes').innerHTML = n ? data.purposes.map((p, i) => '<tr>'
                + '<td><strong>' + esc(p.name) + '</strong></td>'
                + '<td>' + esc(T('direction.' + p.direction)) + '</td>'
                + '<td>' + esc(p.needs_ack ? S('yes') : S('no')) + '</td>'
                + '<td class="lg-set-nowrap">' + moveBtns('purpose', p.id, i, n) + '</td>'
                + '<td>' + inUse(p.is_active) + '</td>'
                + '<td class="lg-set-nowrap">' + editBtn('purpose', p.id, S('edit_purpose')) + '</td></tr>').join('') : empty(6);
        }
        if ($('lsStates')) {
            const n = data.states.length;
            $('lsStates').innerHTML = n ? data.states.map((s, i) => '<tr>'
                + '<td>' + dot(s.colour) + '<strong>' + esc(s.name) + '</strong>' + (s.is_default ? ' <span class="lg-set-pill">' + esc(S('is_default_state')) + '</span>' : '') + '</td>'
                + '<td>' + esc(T('meaning.' + s.meaning)) + '</td>'
                + '<td>' + (s.asset_status_name ? esc(s.asset_status_name) : '<span class="lg-set-dim">' + esc(S('leave_status')) + '</span>') + '</td>'
                + '<td class="lg-set-nowrap">' + moveBtns('state', s.id, i, n) + '</td>'
                + '<td>' + inUse(s.is_active) + '</td>'
                + '<td class="lg-set-nowrap">' + editBtn('state', s.id, S('edit_state')) + '</td></tr>').join('') : empty(6);
        }
    }

    async function load() {
        const d = await fetch(API + '?action=all', { credentials: 'same-origin' }).then(r => r.json());
        if (!d.success) { toast(d.error, 'error'); return; }
        data = d;
        draw();
        drawCourierTypes();
    }

    // Which Supplier types are couriers: ticks, saved as soon as one changes.
    function drawCourierTypes() {
        const box = $('lsCourierTypes');
        if (!box) return;
        box.innerHTML = data.supplier_types.length
            ? data.supplier_types.map(t => `<label class="lg-set-check"><input type="checkbox" value="${t.id}"${data.courier_type_ids.includes(t.id) ? ' checked' : ''}> ${esc(t.name)}</label>`).join('')
            : `<span class="lg-set-dim">${esc(S('no_supplier_types'))}</span>`;
    }
    if ($('lsCourierTypes')) $('lsCourierTypes').addEventListener('change', async () => {
        const ids = [...$('lsCourierTypes').querySelectorAll('input:checked')].map(i => parseInt(i.value, 10));
        const d = await fetch(API, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
                                     body: JSON.stringify({ action: 'save_courier_types', ids }) }).then(r => r.json());
        if (!d.success) { toast(d.error, 'error'); return; }
        toast(S('saved'));
        load();
    });

    async function save(action, item) {
        const d = await fetch(API, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action, item }) }).then(r => r.json());
        if (!d.success) { toast(d.error, 'error'); return false; }
        return true;
    }

    // ================================================================ dialogs
    function serviceDialog(s) {
        $('lsvTitle').textContent = s ? S('edit_service') : S('new_service');
        $('lsvId').value = s ? s.id : '';
        $('lsvSupplier').innerHTML = opts(data.suppliers, s ? s.supplier_id : '', S('courier_pick'));
        // Only the couriers when some supplier has a courier type; otherwise every supplier, and say how to narrow it.
        $('lsvSupplierHint').textContent = S(data.suppliers_filtered ? 'courier_hint' : 'courier_hint_all');
        $('lsvName').value = s ? s.name : '';
        $('lsvTracking').value = s ? (s.tracking_url || '') : '';
        $('lsvDefault').checked = !!(s && s.is_default);
        $('lsvActive').checked = s ? !!s.is_active : true;
        openModal('lsServiceModal');
    }
    function purposeDialog(p) {
        $('lspTitle').textContent = p ? S('edit_purpose') : S('new_purpose');
        $('lspId').value = p ? p.id : '';
        $('lspName').value = p ? p.name : '';
        $('lspDirection').innerHTML = opts(data.directions.map(d => ({ id: d, name: T('direction.' + d) })), p ? p.direction : 'out');
        $('lspAck').checked = !!(p && p.needs_ack);
        $('lspActive').checked = p ? !!p.is_active : true;
        openModal('lsPurposeModal');
    }
    function stateDialog(s) {
        $('lssTitle').textContent = s ? S('edit_state') : S('new_state');
        $('lssId').value = s ? s.id : '';
        $('lssName').value = s ? s.name : '';
        $('lssMeaning').innerHTML = opts(data.meanings.map(m => ({ id: m, name: T('meaning.' + m) })), s ? s.meaning : 'in_transit');
        $('lssStatus').innerHTML = opts(data.asset_statuses, s ? s.asset_status_id : '', S('leave_status'));
        $('lssColour').value = s && /^#[0-9a-fA-F]{6}$/.test(s.colour || '') ? s.colour : '#64748b';
        $('lssDefault').checked = !!(s && s.is_default);
        $('lssActive').checked = s ? !!s.is_active : true;
        openModal('lsStateModal');
    }
    const find = (list, id) => list.find(x => x.id === id) || null;
    // A new purpose or state goes at the end of its list.
    const nextOrder = list => list.reduce((m, x) => Math.max(m, x.display_order || 0), 0) + 10;

    if ($('lsAddService')) $('lsAddService').addEventListener('click', () => serviceDialog(null));
    if ($('lsAddPurpose')) $('lsAddPurpose').addEventListener('click', () => purposeDialog(null));
    if ($('lsAddState')) $('lsAddState').addEventListener('click', () => stateDialog(null));

    if ($('lsvSave')) $('lsvSave').addEventListener('click', async () => {
        const id = parseInt($('lsvId').value, 10) || 0, old = id ? find(data.services, id) : null;
        const ok = await save('save_service', { id, supplier_id: $('lsvSupplier').value, name: $('lsvName').value, tracking_url: $('lsvTracking').value,
            is_default: $('lsvDefault').checked ? 1 : 0, is_active: $('lsvActive').checked ? 1 : 0, display_order: old ? old.display_order : 0 });
        if (ok) { closeModal('lsServiceModal'); toast(S('saved')); load(); }
    });
    if ($('lspSave')) $('lspSave').addEventListener('click', async () => {
        const id = parseInt($('lspId').value, 10) || 0, old = id ? find(data.purposes, id) : null;
        const ok = await save('save_purpose', { id, name: $('lspName').value, direction: $('lspDirection').value, needs_ack: $('lspAck').checked ? 1 : 0,
            is_active: $('lspActive').checked ? 1 : 0, display_order: old ? old.display_order : nextOrder(data.purposes) });
        if (ok) { closeModal('lsPurposeModal'); toast(S('saved')); load(); }
    });
    if ($('lssSave')) $('lssSave').addEventListener('click', async () => {
        const id = parseInt($('lssId').value, 10) || 0, old = id ? find(data.states, id) : null;
        const ok = await save('save_state', { id, name: $('lssName').value, meaning: $('lssMeaning').value, asset_status_id: $('lssStatus').value,
            colour: $('lssColour').value, is_default: $('lssDefault').checked ? 1 : 0, is_active: $('lssActive').checked ? 1 : 0,
            display_order: old ? old.display_order : nextOrder(data.states) });
        if (ok) { closeModal('lsStateModal'); toast(S('saved')); load(); }
    });

    // ================================================================ rows: edit, move
    /**
     * Swaps a purpose or state with its neighbour: two saves, each with every field it already
     * has. Orders may repeat in old data, so the pair takes distinct slots from their positions.
     */
    async function move(kind, id, dir) {
        const list = kind === 'purpose' ? data.purposes : data.states;
        const i = list.findIndex(x => x.id === id), j = i + dir;
        if (i < 0 || j < 0 || j >= list.length) return;
        const a = list[i], b = list[j];
        const action = kind === 'purpose' ? 'save_purpose' : 'save_state';
        const body = (x, order) => kind === 'purpose'
            ? { id: x.id, name: x.name, direction: x.direction, needs_ack: x.needs_ack ? 1 : 0, is_active: x.is_active ? 1 : 0, display_order: order }
            : { id: x.id, name: x.name, meaning: x.meaning, asset_status_id: x.asset_status_id || '', colour: x.colour || '', is_default: x.is_default ? 1 : 0, is_active: x.is_active ? 1 : 0, display_order: order };
        if (await save(action, body(a, (j + 1) * 10)) && await save(action, body(b, (i + 1) * 10))) load();
    }

    document.addEventListener('click', e => {
        const ed = e.target.closest('[data-edit]'), mv = e.target.closest('[data-move]');
        if (ed) {
            const id = Number(ed.dataset.id);
            if (ed.dataset.edit === 'service') serviceDialog(find(data.services, id));
            if (ed.dataset.edit === 'purpose') purposeDialog(find(data.purposes, id));
            if (ed.dataset.edit === 'state') stateDialog(find(data.states, id));
        }
        if (mv && !mv.disabled) move(mv.dataset.move, Number(mv.dataset.id), Number(mv.dataset.dir));
    });

    load();
})();
