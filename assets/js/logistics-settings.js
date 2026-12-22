/**
 * Logistics -> Settings (#554): couriers' services, purposes and states, edited in place in
 * their tables, with an Add row at the foot. Saved through api/logistics/settings.php, which
 * checks each tab's permission and validates every value (includes/services/logistics.php).
 *
 * @wiki Logistics-Developer-Guide
 */
(function () {
    'use strict';
    const API = window.LG_SETTINGS_API;
    const T = (k, p) => window.t('logistics.' + k, p);
    const S = k => T('settings.' + k);
    const $ = id => document.getElementById(id);
    const esc = s => { const d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;'); };
    const toast = (m, k) => { if (typeof window.showToast === 'function') window.showToast(m, k || 'success'); };
    let data = null;

    const opts = (list, sel, blank) => (blank !== undefined ? `<option value="">${esc(blank)}</option>` : '')
        + list.map(o => `<option value="${esc(o.id)}"${String(o.id) === String(sel) ? ' selected' : ''}>${esc(o.name)}</option>`).join('');
    const check = (k, on) => `<input type="checkbox" data-f="${k}"${on ? ' checked' : ''}>`;
    const btn = label => `<button type="button" class="btn btn-secondary" data-save>${esc(label)}</button>`;

    function serviceRow(s) {
        s = s || {};
        return `<tr data-id="${s.id || 0}">
            <td><select data-f="supplier_id" aria-label="${esc(S('col_courier'))}">${opts(data.suppliers, s.supplier_id, S('courier_pick'))}</select></td>
            <td><input type="text" data-f="name" maxlength="100" value="${esc(s.name || '')}" aria-label="${esc(S('col_service'))}"></td>
            <td><input type="text" data-f="tracking_url" maxlength="500" value="${esc(s.tracking_url || '')}" placeholder="${esc(S('tracking_ph'))}" aria-label="${esc(S('col_tracking'))}"></td>
            <td>${check('is_default', s.is_default)}</td><td>${check('is_active', s.id ? s.is_active : true)}</td>
            <td>${btn(s.id ? S('save') : S('add'))}</td></tr>`;
    }
    function purposeRow(p) {
        p = p || {};
        const dirs = data.directions.map(d => ({ id: d, name: T('direction.' + d) }));
        return `<tr data-id="${p.id || 0}">
            <td><input type="text" data-f="name" maxlength="100" value="${esc(p.name || '')}" aria-label="${esc(S('col_name'))}"></td>
            <td><select data-f="direction" aria-label="${esc(S('col_direction'))}">${opts(dirs, p.direction || 'out')}</select></td>
            <td>${check('needs_ack', p.needs_ack)}</td><td>${check('is_active', p.id ? p.is_active : true)}</td>
            <td><input type="number" data-f="display_order" value="${p.display_order ?? 0}" class="lg-num" aria-label="${esc(S('col_order'))}"></td>
            <td>${btn(p.id ? S('save') : S('add'))}</td></tr>`;
    }
    function stateRow(s) {
        s = s || {};
        const meanings = data.meanings.map(m => ({ id: m, name: T('meaning.' + m) }));
        return `<tr data-id="${s.id || 0}">
            <td><input type="text" data-f="name" maxlength="60" value="${esc(s.name || '')}" aria-label="${esc(S('col_name'))}">
                ${s.is_default ? `<span class="lg-sub">${esc(S('is_default_state'))}</span>` : ''}</td>
            <td><select data-f="meaning" aria-label="${esc(S('col_meaning'))}">${opts(meanings, s.meaning || 'in_transit')}</select></td>
            <td><select data-f="asset_status_id" aria-label="${esc(S('col_asset_status'))}">${opts(data.asset_statuses, s.asset_status_id, S('leave_status'))}</select></td>
            <td><input type="color" data-f="colour" value="${esc(s.colour || '#64748b')}" aria-label="${esc(S('colour'))}"></td>
            <td>${check('is_active', s.id ? s.is_active : true)}</td>
            <td><input type="number" data-f="display_order" value="${s.display_order ?? 0}" class="lg-num" aria-label="${esc(S('col_order'))}"></td>
            <td>${btn(s.id ? S('save') : S('add'))}<input type="hidden" data-f="is_default" value="${s.is_default ? '1' : ''}"></td></tr>`;
    }

    async function load() {
        data = await fetch(API + '?action=all', { credentials: 'same-origin' }).then(r => r.json());
        if (!data.success) { toast(data.error, 'error'); return; }
        if ($('lsServices')) $('lsServices').innerHTML = data.services.map(serviceRow).join('') + serviceRow(null);
        if ($('lsPurposes')) $('lsPurposes').innerHTML = data.purposes.map(purposeRow).join('') + purposeRow(null);
        if ($('lsStates')) $('lsStates').innerHTML = data.states.map(stateRow).join('') + stateRow(null);
    }

    // One Save per row: the row's fields, sent to the action for its table.
    document.addEventListener('click', async e => {
        const b = e.target.closest('[data-save]');
        if (!b) return;
        const tr = b.closest('tr'), body = tr.closest('tbody').id;
        const action = { lsServices: 'save_service', lsPurposes: 'save_purpose', lsStates: 'save_state' }[body];
        const item = { id: parseInt(tr.dataset.id, 10) || 0 };
        tr.querySelectorAll('[data-f]').forEach(el => { item[el.dataset.f] = el.type === 'checkbox' ? (el.checked ? 1 : 0) : el.value; });
        const d = await fetch(API, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action, item }) }).then(r => r.json());
        if (!d.success) { toast(d.error, 'error'); return; }
        toast(S('saved'));
        load();
    });

    load();
})();
