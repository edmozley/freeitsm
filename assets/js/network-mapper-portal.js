/**
 * Network Mapper - the Portal dialog in the editor (discussion #503, stage 3 of the wiki page
 * Network-Mapper-Viewing-Design).
 *
 * A map's "portal views": each says who it is for (everyone signed in to the portal, or chosen
 * companies and/or People groups), which layers it shows (background layers always), and which
 * CMDB details show on hover - per class, and which kinds of linked item are listed.
 *
 * Every rule is the server's (includes/services/network_portal.php): this file only edits the
 * view and sends it to api/network-mapper/portal_views.php. Shown only to someone who can
 * change the map (not Read only) - the server refuses anyone else anyway.
 */
(function () {
    'use strict';

    const API = '../api/network-mapper/portal_views.php';
    let opts = null;       // the last GET: views, companies, groups, pages, layers, classes, enabled
    let editing = null;    // the view in the form, or null for the list

    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const T = (k, p) => (typeof t === 'function' ? t('network-mapper.portal.' + k, p) : k);
    const diagramId = () => parseInt(new URLSearchParams(location.search).get('id') || '0', 10);
    const el = id => document.getElementById(id);
    const toast = (m, kind) => { if (window.showToast) showToast(m, kind || 'info'); };

    async function open() {
        if (window.NM_READ_ONLY) return;
        el('portalModal').classList.add('active');
        editing = null;
        el('pvBody').innerHTML = '<div class="nm-pv-empty">' + esc(T('loading')) + '</div>';
        el('pvActions').innerHTML = '';
        await load();
    }

    function close() { el('portalModal').classList.remove('active'); editing = null; }

    async function load() {
        try {
            const r = await fetch(API + '?diagram_id=' + diagramId(), { credentials: 'same-origin' });
            const d = await r.json();
            if (!d.success) throw new Error(d.error || 'failed');
            opts = d;
            editing ? renderForm() : renderList();
        } catch (e) {
            el('pvBody').innerHTML = '<div class="nm-pv-empty">' + esc(e.message) + '</div>';
            el('pvActions').innerHTML = '<button class="nm-btn secondary" type="button" data-pv="close">' + esc(t('common.close')) + '</button>';
        }
    }

    /** Who a view is for, in a few words. */
    function forText(v) {
        if (v.is_everyone) return T('for_everyone');
        const parts = [];
        if (v.companies.length) parts.push(T('for_companies', { count: v.companies.length }));
        if (v.groups.length) parts.push(T('for_groups', { count: v.groups.length }));
        return parts.join(' + ');
    }

    function renderList() {
        const off = opts.enabled ? '' : '<div class="nm-pv-note">' + esc(T('switched_off')) + '</div>';
        const rows = opts.views.length
            ? opts.views.map(v => '<div class="nm-pv-row">'
                + '<div class="nm-pv-row-main"><div class="nm-pv-row-name">' + esc(v.name) + '</div>'
                + '<div class="nm-pv-row-meta">' + esc(forText(v)) + ' &middot; ' + esc(T('layers_count', { count: v.layers.length })) + '</div></div>'
                + '<button type="button" class="nm-btn secondary" data-pv="edit" data-id="' + v.id + '">' + esc(T('edit')) + '</button>'
                + '<button type="button" class="nm-btn secondary danger" data-pv="delete" data-id="' + v.id + '">' + esc(t('common.delete')) + '</button>'
                + '</div>').join('')
            : '<div class="nm-pv-empty">' + esc(T('none')) + '</div>';
        el('pvBody').innerHTML = off + '<p class="nm-pv-intro">' + esc(T('intro')) + '</p>' + rows;
        el('pvActions').innerHTML = '<button class="nm-btn secondary" type="button" data-pv="close">' + esc(t('common.close')) + '</button>'
            + '<button class="nm-btn" type="button" data-pv="add">' + esc(T('add')) + '</button>';
    }

    function blankView() {
        // PR #634: a company-limited analyst cannot aim at everyone, so their new view starts on "Chosen people".
        return { id: 0, name: '', is_everyone: opts.can_everyone !== false, companies: [], groups: [], layers: [], hover: { props: {}, linked: [] } };
    }

    function renderForm() {
        const v = editing;
        const tick = (name, value, on, label, extra) => '<label class="nm-pv-check"><input type="checkbox" name="' + name + '" value="' + esc(value) + '"'
            + (on ? ' checked' : '') + (extra || '') + '> <span>' + esc(label) + '</span></label>';

        // Who it is for. PR #634: the server refuses "everyone" from a company-limited analyst
        // (saveView()), so for them that choice is shown switched off and their companies are listed.
        const canAll = opts.can_everyone !== false;
        const all = canAll && v.is_everyone;
        let who = '<div class="nm-pv-radios">'
            + '<label class="nm-pv-check"><input type="radio" name="pvFor" value="all"' + (all ? ' checked' : '') + (canAll ? '' : ' disabled') + '> <span>' + esc(T('for_everyone')) + '</span></label>'
            + '<label class="nm-pv-check"><input type="radio" name="pvFor" value="some"' + (all ? '' : ' checked') + '> <span>' + esc(T('for_chosen')) + '</span></label></div>'
            + (canAll ? '' : '<div class="nm-pv-hint">' + esc(T('limited_hint')) + '</div>')
            + '<div class="nm-pv-chosen" id="pvChosen"' + (all ? ' hidden' : '') + '>';
        if (opts.multi_company && opts.companies.length) {
            who += '<div class="nm-pv-sub">' + esc(T('companies')) + '</div><div class="nm-pv-list">'
                + opts.companies.map(c => tick('pvCompany', c.id, v.companies.includes(c.id), c.name)).join('') + '</div>';
        }
        who += '<div class="nm-pv-sub">' + esc(T('groups')) + '</div>'
            + (opts.groups.length ? '<div class="nm-pv-list">' + opts.groups.map(g => tick('pvGroup', g.id, v.groups.includes(g.id), g.name)).join('') + '</div>'
                : '<div class="nm-pv-hint">' + esc(T('no_groups')) + '</div>')
            + '<div class="nm-pv-hint">' + esc(T('chosen_hint')) + '</div></div>';

        // Layers, by page.
        const pageName = pk => { const p = opts.pages.find(x => x.page_key === pk); return p ? p.name : ''; };
        const pagesUsed = [...new Set(opts.layers.map(l => l.page_key))];
        const layersHtml = pagesUsed.map(pk => (pagesUsed.length > 1 ? '<div class="nm-pv-sub">' + esc(pageName(pk)) + '</div>' : '')
            + '<div class="nm-pv-list">' + opts.layers.filter(l => l.page_key === pk).map(l => l.is_background
                ? tick('pvLayerBg', '', true, l.name + ' - ' + T('background_always'), ' disabled')
                : tick('pvLayer', l.page_key + ':' + l.layer_key, v.layers.includes(l.page_key + ':' + l.layer_key), l.name)).join('') + '</div>').join('');

        // Details on hover, per class.
        const props = v.hover.props || {};
        const hoverHtml = opts.classes.length ? opts.classes.map(c => '<div class="nm-pv-class">'
            + '<div class="nm-pv-sub">' + esc(c.name) + (c.linked_only ? ' <span class="nm-pv-hint">' + esc(T('linked_only')) + '</span>' : '') + '</div>'
            + '<div class="nm-pv-list">' + (c.properties.length
                ? c.properties.map(p => tick('pvProp', c.id + '|' + p.key, (props[c.id] || props[String(c.id)] || []).includes(p.key), p.label)).join('')
                : '<div class="nm-pv-hint">' + esc(T('no_properties')) + '</div>') + '</div>'
            + tick('pvLinked', c.id, v.hover.linked.includes(c.id), T('list_linked'))
            + '</div>').join('')
            : '<div class="nm-pv-hint">' + esc(T('no_classes')) + '</div>';

        el('pvBody').innerHTML = '<div class="nm-pv-field"><label class="nm-pv-label" for="pvName">' + esc(T('name')) + '</label>'
            + '<input type="text" id="pvName" maxlength="100" autocomplete="off" value="' + esc(v.name) + '" placeholder="' + esc(T('name_placeholder')) + '"></div>'
            + '<div class="nm-pv-field"><div class="nm-pv-label">' + esc(T('for')) + '</div>' + who + '</div>'
            + '<div class="nm-pv-field"><div class="nm-pv-label">' + esc(T('layers')) + '</div><div class="nm-pv-hint">' + esc(T('layers_hint')) + '</div>' + layersHtml + '</div>'
            + '<div class="nm-pv-field"><div class="nm-pv-label">' + esc(T('hover')) + '</div><div class="nm-pv-hint">' + esc(T('hover_hint')) + '</div>' + hoverHtml + '</div>';
        el('pvActions').innerHTML = '<button class="nm-btn secondary" type="button" data-pv="back">' + esc(t('common.cancel')) + '</button>'
            + '<button class="nm-btn" type="button" data-pv="save">' + esc(t('common.save')) + '</button>';
        el('pvBody').querySelectorAll('input[name=pvFor]').forEach(r => r.addEventListener('change', () => {
            el('pvChosen').hidden = el('pvBody').querySelector('input[name=pvFor]:checked').value === 'all';
        }));
    }

    function readForm() {
        const all = name => Array.from(el('pvBody').querySelectorAll('input[name=' + name + ']:checked')).map(b => b.value);
        const props = {};
        all('pvProp').forEach(v => { const i = v.indexOf('|'); const c = v.slice(0, i); (props[c] = props[c] || []).push(v.slice(i + 1)); });
        return {
            id: editing.id || 0,
            name: el('pvName').value.trim(),
            is_everyone: el('pvBody').querySelector('input[name=pvFor]:checked').value === 'all',
            companies: all('pvCompany').map(Number),
            groups: all('pvGroup').map(Number),
            layers: all('pvLayer'),
            hover: { props: props, linked: all('pvLinked').map(Number) },
        };
    }

    async function post(body) {
        const r = await fetch(API, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
        const d = await r.json();
        if (!d.success) throw new Error(d.error || 'failed');
        return d;
    }

    async function save() {
        const view = readForm();
        if (!view.name) { toast(T('name_needed'), 'error'); el('pvName').focus(); return; }
        try {
            await post({ action: 'save', diagram_id: diagramId(), view: view });
            toast(T('saved'), 'success');
            editing = null;
            await load();
        } catch (e) { toast(e.message, 'error'); }
    }

    async function remove(id) {
        const v = opts.views.find(x => x.id === id);
        if (!v) return;
        const ok = typeof window.showConfirm === 'function'
            ? await window.showConfirm({ title: T('delete_title'), message: T('delete_confirm', { name: v.name }), okLabel: t('common.delete'), okClass: 'danger' })
            : confirm(T('delete_confirm', { name: v.name }));
        if (!ok) return;
        try {
            await post({ action: 'delete', id: id });
            await load();
        } catch (e) { toast(e.message, 'error'); }
    }

    document.addEventListener('click', e => {
        const b = e.target.closest('[data-pv]');
        if (b && el('portalModal') && el('portalModal').contains(b)) {
            const a = b.dataset.pv;
            if (a === 'close') close();
            else if (a === 'add') { editing = blankView(); renderForm(); el('pvName').focus(); }
            else if (a === 'edit') { editing = JSON.parse(JSON.stringify(opts.views.find(v => v.id === +b.dataset.id))); renderForm(); }
            else if (a === 'delete') remove(+b.dataset.id);
            else if (a === 'back') { editing = null; renderList(); }
            else if (a === 'save') save();
            return;
        }
        if (e.target.id === 'portalModal') close();   // click outside the dialog
    });
    document.addEventListener('keydown', e => { if (e.key === 'Escape' && el('portalModal') && el('portalModal').classList.contains('active')) close(); });

    window.NMPortal = { open: open, close: close };
})();
