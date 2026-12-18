/**
 * Purchase orders -> Settings (6.10.0, discussion #559): General, Numbering (the shared
 * NumberingEngine's parts builder) and Statuses. Every save goes through
 * api/purchase-orders/settings.php, which checks the tab's permission and every value.
 */
(function () {
    'use strict';
    const API = window.PO_SETTINGS_API;
    const T = (k, p) => window.t('purchase-orders.' + k, p);
    const esc = (v) => String(v == null ? '' : v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    const $ = (id) => document.getElementById(id);
    const toast = (m, type) => window.showToast ? window.showToast(m, type || 'success') : null;
    const get = async (view) => (await fetch(API + '?view=' + view)).json();
    const post = async (data) => (await fetch(API, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(data) })).json();
    let tab = (new URLSearchParams(location.search).get('tab')) || window.PO_TABS[0];
    if (!window.PO_TABS.includes(tab)) tab = window.PO_TABS[0];

    function drawTabs() {
        $('poTabs').innerHTML = window.PO_TABS.map(k => '<button type="button" data-tab="' + k + '"' + (k === tab ? ' class="active"' : '') + '>' + esc(T('settings.tab_' + k)) + '</button>').join('');
        $('poTabs').querySelectorAll('button').forEach(b => b.addEventListener('click', () => { tab = b.dataset.tab; history.replaceState(null, '', '?tab=' + tab); drawTabs(); load(); }));
    }

    async function load() {
        if (tab === 'general') return general();
        if (tab === 'numbering') return numbering();
        if (tab === 'statuses') return statuses();
    }

    async function general() {
        const d = await get('general');
        if (!d.success) { $('poTab').textContent = d.error; return; }
        const s = d.settings;
        $('poTab').innerHTML = '<div class="po-setting"><h3>' + esc(T('settings.lines_enabled')) + '</h3><p>' + esc(T('settings.lines_hint')) + '</p><label><input type="checkbox" id="gLines"' + (s.lines_enabled ? ' checked' : '') + '> ' + esc(T('settings.lines_enabled')) + '</label></div>'
            + '<div class="po-setting"><h3>' + esc(T('settings.default_currency')) + '</h3><select id="gCur" class="po-top-select"><option value="">' + esc(T('settings.install_currency')) + '</option>' + Object.keys(d.currencies || {}).map(c => '<option' + (c === s.default_currency ? ' selected' : '') + '>' + esc(c) + '</option>').join('') + '</select></div>'
            + '<div class="po-setting"><h3>' + esc(T('settings.dir_codes')) + '</h3><p>' + esc(T('settings.dir_codes_hint')) + '</p><div class="po-inline" style="padding:0;border:0"><label>' + esc(T('direction.received')) + ' <input id="gRcv" maxlength="8" size="8" value="' + esc(s.dir_code_received) + '"></label><label>' + esc(T('direction.issued')) + ' <input id="gIss" maxlength="8" size="8" value="' + esc(s.dir_code_issued) + '"></label></div></div>'
            + '<div class="po-setting"><h3>' + esc(T('settings.overdue_days')) + '</h3><p>' + esc(T('settings.overdue_hint')) + '</p><div class="po-inline" style="padding:0;border:0"><input type="number" id="gDays" min="1" max="90" value="' + esc(s.overdue_days) + '"> ' + esc(T('settings.working_days')) + '</div></div>'
            + '<div class="po-form-actions"><button type="button" class="btn btn-primary" id="gSave">' + esc(window.t('purchase-orders.form.save')) + '</button></div>';
        $('gSave').addEventListener('click', async () => {
            const r = await post({ action: 'save_general', lines_enabled: $('gLines').checked ? 1 : 0, default_currency: $('gCur').value, dir_code_received: $('gRcv').value, dir_code_issued: $('gIss').value, overdue_days: $('gDays').value });
            if (r.success) toast(T('settings.saved')); else toast(r.error, 'error');
        });
    }

    async function numbering(data) {
        const d = data || await get('numbering');
        if (!d.success && !data) { $('poTab').textContent = d.error; return; }
        let parts = JSON.parse(JSON.stringify(d.config.parts));
        const lists = d.lists;
        const label = (p) => {
            if (p.t === 'text') return T('settings.part_text');
            if (p.t === 'year') return T('settings.part_year');
            if (p.t === 'seq') return T('settings.part_seq');
            if (p.t === 'dir') return T('settings.part_dir');
            const l = lists.find(x => x.id === p.id);
            return T('settings.part_list', { name: l ? l.name : '?' });
        };
        const drawParts = () => {
            $('nParts').innerHTML = parts.map((p, i) => '<span class="po-part">' + esc(label(p))
                + (p.t === 'text' ? ' <input data-i="' + i + '" data-k="v" maxlength="20" value="' + esc(p.v) + '">' : '')
                + (p.t === 'seq' ? ' <select data-i="' + i + '" data-k="digits">' + [1, 2, 3, 4, 5, 6, 7, 8].map(n => '<option value="' + n + '"' + (n === p.digits ? ' selected' : '') + '>' + esc(T('settings.digits', { n: n })) + '</option>').join('') + '</select>' : '')
                + (i > 0 ? '<button type="button" data-left="' + i + '" aria-label="&larr;">&larr;</button>' : '')
                + '<button type="button" data-rm="' + i + '" aria-label="' + esc(T('settings.remove')) + '">&times;</button></span>').join('');
            $('nParts').querySelectorAll('[data-k]').forEach(el => el.addEventListener('input', () => { const p = parts[+el.dataset.i]; p[el.dataset.k] = el.dataset.k === 'digits' ? +el.value : el.value; }));
            $('nParts').querySelectorAll('[data-rm]').forEach(b => b.addEventListener('click', () => { parts.splice(+b.dataset.rm, 1); drawParts(); }));
            $('nParts').querySelectorAll('[data-left]').forEach(b => b.addEventListener('click', () => { const i = +b.dataset.left; [parts[i - 1], parts[i]] = [parts[i], parts[i - 1]]; drawParts(); }));
        };
        $('poTab').innerHTML = '<p class="po-dim">' + esc(T('settings.numbering_intro')) + '</p>'
            + '<div class="po-setting"><h3>' + esc(T('settings.parts')) + '</h3><div class="po-parts" id="nParts"></div>'
            + '<select id="nAdd"><option value="">' + esc(T('settings.add_part')) + '</option><option value="text">' + esc(T('settings.part_text')) + '</option><option value="dir">' + esc(T('settings.part_dir')) + '</option><option value="year">' + esc(T('settings.part_year')) + '</option><option value="seq">' + esc(T('settings.part_seq')) + '</option>'
            + lists.map(l => '<option value="list:' + l.id + '">' + esc(T('settings.part_list', { name: l.name })) + '</option>').join('') + '</select></div>'
            + '<div class="po-setting po-inline" style="padding:var(--space-3, 12px) 0;border-top:0"><label>' + esc(T('settings.separator')) + ' <select id="nSep">' + d.separators.map(s => '<option value="' + esc(s) + '"' + (s === d.config.separator ? ' selected' : '') + '>' + esc(T('settings.sep_' + ({ '-': 'hyphen', '/': 'slash', '.': 'dot', '': 'none' })[s])) + '</option>').join('') + '</select></label>'
            + '<label>' + esc(T('settings.reset')) + ' <select id="nReset"><option value="yearly"' + (d.config.reset === 'yearly' ? ' selected' : '') + '>' + esc(T('settings.reset_yearly')) + '</option><option value="never"' + (d.config.reset === 'never' ? ' selected' : '') + '>' + esc(T('settings.reset_never')) + '</option></select></label></div>'
            + '<div class="po-example">' + esc(T('settings.example', { example: d.example })) + '</div>'
            + '<div class="po-form-actions"><button type="button" class="btn btn-primary" id="nSave">' + esc(window.t('purchase-orders.form.save')) + '</button></div>'
            + '<div class="po-setting"><h3>' + esc(T('settings.lists')) + '</h3><p>' + esc(T('settings.lists_hint')) + '</p>'
            + lists.map(l => '<div class="po-setting"><strong>' + esc(l.name) + '</strong> <button type="button" class="btn btn-secondary" data-dellist="' + l.id + '">' + esc(T('settings.remove')) + '</button><div class="po-parts">'
                + l.values.filter(v => v.is_active).map(v => '<span class="po-part">' + esc(v.code) + (v.label ? ' - ' + esc(v.label) : '') + '<button type="button" data-delval="' + v.id + '" aria-label="' + esc(T('settings.remove')) + '">&times;</button></span>').join('')
                + '</div><div class="po-inline" style="padding:0;border:0"><input placeholder="' + esc(T('settings.value_code')) + '" data-code="' + l.id + '" maxlength="20" size="8"><input placeholder="' + esc(T('settings.value_label')) + '" data-label="' + l.id + '" maxlength="100"><button type="button" class="btn btn-secondary" data-addval="' + l.id + '">' + esc(T('settings.add_value')) + '</button></div></div>').join('')
            + '<div class="po-inline" style="padding:var(--space-2, 8px) 0 0;border:0"><input id="nListName" placeholder="' + esc(T('settings.list_name')) + '" maxlength="60"><button type="button" class="btn btn-secondary" id="nAddList">' + esc(T('settings.add_list')) + '</button></div></div>';
        drawParts();
        $('nAdd').addEventListener('change', (e) => {
            const v = e.target.value;
            if (!v) return;
            if (v === 'text') parts.push({ t: 'text', v: 'PO' });
            else if (v === 'seq') parts.push({ t: 'seq', digits: 4 });
            else if (v.startsWith('list:')) parts.push({ t: 'list', id: +v.slice(5) });
            else parts.push({ t: v });
            e.target.value = '';
            drawParts();
        });
        const after = (r) => { if (r.success) { toast(T('settings.saved')); numbering(r); } else toast(r.error, 'error'); };
        $('nSave').addEventListener('click', async () => after(await post({ action: 'save_numbering', parts: parts, separator: $('nSep').value, reset: $('nReset').value })));
        $('nAddList').addEventListener('click', async () => after(await post({ action: 'add_list', name: $('nListName').value })));
        $('poTab').querySelectorAll('[data-addval]').forEach(b => b.addEventListener('click', async () => {
            const id = b.dataset.addval;
            after(await post({ action: 'add_value', list_id: id, code: $('poTab').querySelector('[data-code="' + id + '"]').value, label: $('poTab').querySelector('[data-label="' + id + '"]').value }));
        }));
        $('poTab').querySelectorAll('[data-delval]').forEach(b => b.addEventListener('click', async () => after(await post({ action: 'delete_value', value_id: b.dataset.delval }))));
        $('poTab').querySelectorAll('[data-dellist]').forEach(b => b.addEventListener('click', async () => after(await post({ action: 'delete_list', list_id: b.dataset.dellist }))));
    }

    async function statuses(data) {
        const d = data || await get('statuses');
        if (!d.success) { $('poTab').textContent = d.error; return; }
        const stages = ['new', 'documents', 'approval', 'returned', 'rejected', 'approved', 'archived'];
        const row = (s) => '<tr data-id="' + (s.id || '') + '"><td><input data-k="name" maxlength="60" value="' + esc(s.name) + '"></td>'
            + '<td><select data-k="stage">' + stages.map(g => '<option value="' + g + '"' + (g === s.stage ? ' selected' : '') + '>' + esc(T('stages.' + g)) + '</option>').join('') + '</select></td>'
            + '<td><input type="color" data-k="colour" value="' + esc(s.colour || '#64748b') + '"></td>'
            + '<td><input type="radio" name="sDefault" data-k="is_default"' + (s.is_default ? ' checked' : '') + ' aria-label="' + esc(T('settings.status_default')) + '"></td>'
            + '<td><input type="checkbox" data-k="is_active"' + (s.is_active !== false ? ' checked' : '') + ' aria-label="' + esc(T('settings.status_active')) + '"></td>'
            + '<td class="num">' + (s.id ? '<span class="po-dim">' + esc(T('settings.in_use', { n: s.in_use || 0 })) + '</span> ' : '')
            + '<button type="button" class="btn btn-secondary" data-save="1">' + esc(window.t('purchase-orders.form.save')) + '</button>'
            + (s.id && !s.in_use ? ' <button type="button" class="btn btn-secondary" data-del="1" aria-label="' + esc(T('settings.remove')) + '">&times;</button>' : '') + '</td></tr>';
        $('poTab').innerHTML = '<table class="po-table"><thead><tr><th>' + esc(T('settings.status_name')) + '</th><th>' + esc(T('settings.status_stage')) + '</th><th>' + esc(T('settings.status_colour'))
            + '</th><th>' + esc(T('settings.status_default')) + '</th><th>' + esc(T('settings.status_active')) + '</th><th></th></tr></thead><tbody id="sRows">' + d.statuses.map(row).join('') + '</tbody></table>'
            + '<div class="po-form-actions"><button type="button" class="btn btn-secondary" id="sAdd">' + esc(T('settings.add_status')) + '</button></div>';
        const bind = (tr) => {
            tr.querySelector('[data-save]').addEventListener('click', async () => {
                const v = (k) => tr.querySelector('[data-k="' + k + '"]');
                const r = await post({ action: 'save_status', id: tr.dataset.id || 0, name: v('name').value, stage: v('stage').value, colour: v('colour').value, is_default: v('is_default').checked ? 1 : 0, is_active: v('is_active').checked ? 1 : 0, display_order: Array.from($('sRows').children).indexOf(tr) * 10 + 10 });
                if (r.success) { toast(T('settings.saved')); statuses(r); } else toast(r.error, 'error');
            });
            const del = tr.querySelector('[data-del]');
            if (del) del.addEventListener('click', async () => { const r = await post({ action: 'delete_status', id: tr.dataset.id }); if (r.success) statuses(r); else toast(r.error, 'error'); });
        };
        $('sRows').querySelectorAll('tr').forEach(bind);
        $('sAdd').addEventListener('click', () => { $('sRows').insertAdjacentHTML('beforeend', row({ name: '', stage: 'new', is_active: true })); bind($('sRows').lastElementChild); });
    }

    document.addEventListener('DOMContentLoaded', () => { drawTabs(); load(); });
})();
