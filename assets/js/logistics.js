/**
 * Logistics (#554) - the Dashboard: tiles + Quick Track (LG_PAGE 'dashboard'), the shipments
 * list (LG_PAGE 'list', ?tile= from a Dashboard tile) and one shipment (LG_PAGE 'view': create,
 * change, move through its states, its assets and history).
 *
 * Everything is checked again in includes/services/logistics.php - nothing here is a rule or
 * a permission; LG_SHIP only hides buttons the API would refuse anyway.
 *
 * @wiki Logistics-Developer-Guide
 */
(function () {
    'use strict';
    const API = window.LG_API;
    const T = (k, p) => window.t('logistics.' + k, p);
    const $ = id => document.getElementById(id);
    const esc = s => { const d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;'); };
    const day = s => s ? (typeof formatDate === 'function' ? formatDate(s) : String(s).slice(0, 10)) : '';
    const when = s => s ? (typeof formatDateTime === 'function' ? formatDateTime(s) : String(s).slice(0, 16)) : '';
    const get = qs => fetch(API + '?' + qs, { credentials: 'same-origin' }).then(r => r.json());
    const post = b => fetch(API, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(b) }).then(r => r.json());
    const toast = (m, k) => { if (typeof window.showToast === 'function') window.showToast(m, k || 'success'); };
    // A state as a pill in its own colour - the colour is the state's, set in Settings (validated #rrggbb).
    const pill = s => `<span class="lg-pill" style="${s.state_colour ? '--lg-pill:' + esc(s.state_colour) : ''}">${esc(s.state_name || T('meaning.' + (s.meaning || 'draft')))}</span>`;
    const endText = e => !e || !e.type ? '-' : (e.label || T('end.' + e.type));
    // A tracking link opens the courier's own public page - never anything else (the service checks http(s)).
    const trackLink = s => s.tracking_url ? `<a href="${esc(s.tracking_url)}" target="_blank" rel="noopener noreferrer">${esc(s.tracking_ref)}</a>` : esc(s.tracking_ref || '');
    let meta = { purposes: [], states: [], services: [], locations: [] };
    // Remove an asset from a shipment: the house table action (an x, red on hover), as on settings pages.
    const ICON_REMOVE = '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>';

    // ============================================================= the Dashboard
    // Each tile is a link to the list filtered the same way (the service builds count and filter
    // from one condition, so the number on the tile is the number of rows the list shows).
    const WARN_TILES = ['exception', 'overdue'];
    async function dashboard() {
        const d = await get('action=dashboard');
        if (!d.success) { $('lgTiles').innerHTML = `<div class="lg-empty">${esc(d.error)}</div>`; return; }
        $('lgTiles').innerHTML = d.tiles.map(x => `<a class="lg-tile${WARN_TILES.includes(x.key) && x.count ? ' warn' : ''}" href="index.php?tile=${encodeURIComponent(x.key)}" title="${esc(T('dashboard.tile_hint.' + x.key))}">
                <span class="lg-tile-n">${x.count}</span><span class="lg-tile-l">${esc(T('dashboard.tile.' + x.key))}</span></a>`).join('');
    }

    // ============================================================= the list
    // A Dashboard tile arrives as ?tile=key: the list shows that tile's shipments and says so,
    // with Show all to drop it. Open only is unticked meanwhile (Closed in the last 30 days
    // would otherwise always be empty).
    let tile = new URLSearchParams(location.search).get('tile') || '';
    function drawShowing() {
        const el = $('lgShowing');
        el.hidden = !tile;
        if (!tile) { el.innerHTML = ''; return; }
        el.innerHTML = `${esc(T('dashboard.showing', { tile: T('dashboard.tile.' + tile) }))} <button type="button" id="lgShowAll">${esc(T('dashboard.clear'))}</button>`;
        $('lgShowAll').addEventListener('click', () => {
            tile = '';
            history.replaceState(null, '', location.pathname);
            $('lgOpen').checked = true;
            drawShowing();
            list();
        });
    }
    async function list() {
        const qs = new URLSearchParams({ action: 'list', q: $('lgSearch').value.trim(), state: $('lgState').value,
                                         direction: $('lgDirection').value, open: $('lgOpen').checked ? '1' : '', tile: tile });
        const d = await get(qs.toString());
        if (!d.success) { $('lgList').innerHTML = `<div class="lg-empty">${esc(d.error)}</div>`; return; }
        $('lgCount').textContent = T('list.count', { n: d.shipments.length });
        if (!d.shipments.length) {
            $('lgList').innerHTML = `<div class="lg-empty">${esc(T($('lgSearch').value || $('lgState').value || $('lgDirection').value || tile ? 'list.none_match' : 'list.none'))}</div>`;
            return;
        }
        $('lgList').innerHTML = `<table class="lg-table"><thead><tr><th>${esc(T('list.col_ref'))}</th><th>${esc(T('list.col_direction'))}</th>
                <th>${esc(T('list.col_from_to'))}</th><th>${esc(T('list.col_courier'))}</th><th>${esc(T('list.col_tracking'))}</th>
                <th>${esc(T('list.col_state'))}</th><th class="n">${esc(T('list.col_assets'))}</th><th>${esc(T('list.col_dispatched'))}</th></tr></thead><tbody>`
            + d.shipments.map(s => `<tr>
                <td><a class="lg-name" href="view.php?id=${s.id}">${esc(s.reference)}</a>${s.title ? `<span class="lg-sub">${esc(s.title)}</span>` : ''}</td>
                <td>${esc(T('direction.' + s.direction))}${s.purpose_name ? `<span class="lg-sub">${esc(s.purpose_name)}</span>` : ''}</td>
                <td>${esc(endText(s.from))} &rarr; ${esc(endText(s.to))}</td>
                <td>${esc([s.supplier_name, s.service_name].filter(Boolean).join(' - '))}</td>
                <td>${trackLink(s)}</td>
                <td>${pill(s)}</td>
                <td class="n">${s.asset_count}</td>
                <td>${esc(day(s.dispatched_date))}</td></tr>`).join('') + '</tbody></table>';
    }

    async function quick(e) {
        e.preventDefault();
        const ref = $('lgQuickRef').value.trim();
        if (!ref) { $('lgQuickOut').innerHTML = ''; return; }
        const d = await get('action=quick&ref=' + encodeURIComponent(ref));
        if (!d.success) { $('lgQuickOut').innerHTML = `<p class="lg-error">${esc(d.error)}</p>`; return; }
        $('lgQuickOut').innerHTML = (d.shipments.length
                ? `<p><strong>${esc(T('quick.found'))}</strong></p><ul class="lg-quick-list">` + d.shipments.map(s => `<li><a class="lg-name" href="view.php?id=${s.id}">${esc(s.reference)}</a> ${pill(s)} ${s.tracking_url ? `<a href="${esc(s.tracking_url)}" target="_blank" rel="noopener noreferrer">${esc(T('list.track'))}</a>` : ''}</li>`).join('') + '</ul>'
                : `<p class="lg-dim">${esc(T('quick.none_found'))}</p>`)
            + (d.links.length
                ? `<p><strong>${esc(T('quick.links'))}</strong></p><ul class="lg-quick-list">` + d.links.map(l => `<li><a href="${esc(l.url)}" target="_blank" rel="noopener noreferrer">${esc(l.label)}</a></li>`).join('') + '</ul>'
                : `<p class="lg-dim">${esc(T('quick.no_links'))}</p>`);
    }

    // ============================================================= one shipment
    let ship = null;   // the shipment as loaded (null while creating)

    function fillSelects() {
        $('lgService').innerHTML = `<option value="">${esc(T('form.service_none'))}</option>` + meta.services.map(s => `<option value="${s.id}">${esc(s.label)}</option>`).join('');
        ['from', 'to'].forEach(side => {
            $('lg_' + side + '_location').innerHTML = `<option value=""></option>` + meta.locations.map(l => `<option value="${l.id}">${esc(l.path)}</option>`).join('');
        });
    }
    function direction() { const r = document.querySelector('#lgDirs input:checked'); return r ? r.value : ''; }
    function drawPurposes(sel) {
        const dir = direction();
        $('lgPurpose').innerHTML = `<option value="">${esc(T('form.purpose_none'))}</option>`
            + meta.purposes.filter(p => p.direction === dir).map(p => `<option value="${p.id}"${p.id === sel ? ' selected' : ''}>${esc(p.name)}</option>`).join('');
        $('lgRule').textContent = T(dir === 'transfer' ? 'form.transfer_rule' : 'form.receipt_rule');
    }
    function showEnd(side) {
        const type = $('lg_' + side + '_type').value;
        document.querySelectorAll(`.lg-end[data-side="${side}"] [data-for]`).forEach(el => { el.hidden = el.dataset.for !== type; });
    }
    // A transfer is Location to Location (the service refuses anything else) - so pre-choose it.
    function onDirection() {
        drawPurposes(null);
        if (direction() === 'transfer') ['from', 'to'].forEach(side => { $('lg_' + side + '_type').value = 'location'; showEnd(side); });
    }

    // Person search for From / To: the people the analyst may see.
    function personPicker(side) {
        const q = $('lg_' + side + '_person_q'), hid = $('lg_' + side + '_person'), box = $('lg_' + side + '_person_list');
        let timer;
        q.addEventListener('input', () => {
            hid.value = '';
            clearTimeout(timer);
            timer = setTimeout(async () => {
                const v = q.value.trim();
                if (v.length < 2) { box.hidden = true; return; }
                const d = await get('action=people&q=' + encodeURIComponent(v));
                const rows = d.success ? d.people : [];
                box.innerHTML = rows.map(p => `<button type="button" data-id="${p.id}" data-name="${esc(p.name)}">${esc(p.name)}<span>${esc(p.email || '')}</span></button>`).join('');
                box.hidden = !rows.length;
            }, 200);
        });
        box.addEventListener('mousedown', e => {   // mousedown: before the input's blur closes the list
            const b = e.target.closest('[data-id]');
            if (!b) return;
            e.preventDefault();
            hid.value = b.dataset.id; q.value = b.dataset.name; box.hidden = true;
        });
        q.addEventListener('blur', () => setTimeout(() => { box.hidden = true; }, 150));
    }

    function fillForm(s) {
        document.querySelectorAll('#lgDirs input').forEach(r => { r.checked = r.value === s.direction; });
        drawPurposes(s.purpose_id);
        $('lgMode').value = s.mode || '';
        $('lgTitleIn').value = s.title || '';
        ['from', 'to'].forEach(side => {
            const e = s[side] || {};
            $('lg_' + side + '_type').value = e.type || '';
            $('lg_' + side + '_location').value = e.type === 'location' && e.id ? String(e.id) : '';
            $('lg_' + side + '_person').value = e.type === 'person' && e.id ? String(e.id) : '';
            $('lg_' + side + '_person_q').value = e.type === 'person' ? (e.label || '') : '';
            $('lg_' + side + '_address').value = e.type === 'address' ? (e.label || '') : '';
            showEnd(side);
        });
        $('lgService').value = s.service_id ? String(s.service_id) : '';
        $('lgRef').value = s.tracking_ref || '';
        ['dispatched_date', 'expected_date', 'delivered_date', 'received_date'].forEach(k => { $('lg_' + k).value = s[k] || ''; });
        $('lgNotes').value = s.notes || '';
        const closed = ['closed', 'cancelled'].includes(s.meaning);
        $('lgForm').querySelectorAll('input, select, textarea, button[type=submit]').forEach(el => { el.disabled = closed || !window.LG_SHIP; });
        $('lgFormActions').hidden = closed || !window.LG_SHIP;
    }

    function formValues() {
        const v = { id: ship ? ship.id : 0, direction: direction(), purpose_id: $('lgPurpose').value, mode: $('lgMode').value, title: $('lgTitleIn').value,
                    service_id: $('lgService').value, tracking_ref: $('lgRef').value, notes: $('lgNotes').value };
        ['from', 'to'].forEach(side => {
            v[side + '_type'] = $('lg_' + side + '_type').value;
            v[side + '_location_id'] = $('lg_' + side + '_location').value;
            v[side + '_user_id'] = $('lg_' + side + '_person').value;
            v[side + '_address'] = $('lg_' + side + '_address').value;
        });
        ['dispatched_date', 'expected_date', 'delivered_date', 'received_date'].forEach(k => { v[k] = $('lg_' + k).value; });
        return v;
    }

    async function save(e) {
        e.preventDefault();
        $('lgError').hidden = true;
        const d = await post({ action: 'save', shipment: formValues() });
        if (!d.success) { $('lgError').textContent = d.error; $('lgError').hidden = false; return; }
        toast(T('form.saved'));
        if (!ship) { location.href = 'view.php?id=' + d.id; return; }
        load(ship.id);
    }

    function stateCard(s) {
        const open = !['closed', 'cancelled'].includes(s.meaning);
        const choices = meta.states.filter(x => x.id !== s.state_id);
        return `<h2>${esc(T('view.state'))}</h2><div class="lg-state-top">${pill(s)}
            ${s.tracking_url ? `<a class="btn btn-secondary" href="${esc(s.tracking_url)}" target="_blank" rel="noopener noreferrer">${esc(T('view.track'))}</a>` : ''}</div>
            ${open && window.LG_SHIP ? `<div class="lg-bar"><select id="lgMove" aria-label="${esc(T('view.move_to'))}">${choices.map(x => `<option value="${x.id}">${esc(x.name)}</option>`).join('')}</select>
                <button type="button" class="btn btn-primary" id="lgMoveBtn">${esc(T('view.move'))}</button></div>` : ''}
            ${s.needs_ack && !s.acknowledged_datetime ? `<p class="lg-dim">${esc(T('view.needs_ack'))}</p>` : ''}
            ${s.acknowledged_datetime ? `<p class="lg-dim">${esc(T('view.acknowledged', { when: when(s.acknowledged_datetime) }))}</p>`
              : (open && window.LG_SHIP && s.to && s.to.type === 'person' ? `<p><button type="button" class="btn btn-secondary" id="lgAck" title="${esc(T('view.acknowledge_hint'))}">${esc(T('view.acknowledge'))}</button></p>` : '')}
            <p class="lg-dim">${esc(T('view.created_by', { who: s.created_by || '' }))} · ${esc(when(s.created_datetime))}</p>`;
    }

    function assetsCard(s) {
        const can = s.may_edit_assets && window.LG_SHIP;
        return `<h2>${esc(T('view.assets'))}</h2>
            ${s.assets.length ? `<table class="lg-table"><thead><tr><th>${esc(T('view.col_asset'))}</th><th>${esc(T('view.col_location'))}</th><th>${esc(T('view.col_status'))}</th>${can ? '<th></th>' : ''}</tr></thead><tbody>`
                + s.assets.map(a => `<tr><td><a class="lg-name" href="../asset-management/?asset_id=${a.id}">${esc(a.name)}</a><span class="lg-sub">${esc([a.asset_tag, a.model].filter(Boolean).join(' - '))}</span></td>
                    <td>${esc(a.location || '')}</td><td>${esc(a.status || '')}</td>
                    ${can ? `<td class="n"><button type="button" class="table-action-btn delete" data-remove="${a.id}" title="${esc(T('view.asset_remove'))}" aria-label="${esc(T('view.asset_remove'))}">${ICON_REMOVE}</button></td>` : ''}</tr>`).join('') + '</tbody></table>'
              : `<p class="lg-dim">${esc(T('view.assets_none'))}</p>`}
            ${can ? `<div class="lg-pick"><input type="text" id="lgAssetQ" placeholder="${esc(T('view.asset_search'))}" aria-label="${esc(T('view.asset_add'))}">
                <div class="lg-pick-list" id="lgAssetList" hidden></div></div>` : ''}
            <p class="lg-dim">${esc(T('view.assets_locked'))}</p>`;
    }

    function historyCard(s) {
        return `<h2>${esc(T('view.history'))}</h2>` + (s.history.length
            ? '<ul class="lg-history">' + s.history.map(h => `<li><strong>${esc(T('history.' + h.field_name) !== 'logistics.history.' + h.field_name ? T('history.' + h.field_name) : h.field_name)}</strong>
                ${h.old_value != null ? esc(h.old_value) + ' &rarr; ' : ''}${esc(h.new_value ?? '')}
                <span class="lg-dim">${esc(h.analyst_name || '')} · ${esc(when(h.created_datetime))}</span></li>`).join('') + '</ul>'
            : `<p class="lg-dim">${esc(T('view.history_none'))}</p>`);
    }

    // Linked records (the design's "Linked to"): a ticket, a purchase order, a starter or leaver.
    // The types offered are the ones whose module this analyst can open (meta.link_types); every
    // rule is the service's (LogisticsService::addLink / linkLabel).
    function linksCard(s) {
        const types = meta.link_types || [];
        const can = window.LG_SHIP && types.length;
        const list = (s.links || []).length
            ? '<ul class="lg-links">' + s.links.map(l => `<li><span class="lg-link-type">${esc(T('view.link_' + l.type))}</span>
                ${l.url ? `<a class="lg-name" href="../${esc(l.url)}">${esc(l.label)}</a>` : esc(l.label)}
                ${window.FreeITSMPreview ? window.FreeITSMPreview.badge(l.type, l.entity_id) : ''}
                ${window.LG_SHIP ? `<button type="button" class="table-action-btn delete" data-unlink="${l.id}" title="${esc(T('view.link_remove'))}" aria-label="${esc(T('view.link_remove'))}">${ICON_REMOVE}</button>` : ''}</li>`).join('') + '</ul>'
            : `<p class="lg-dim">${esc(T('view.links_none'))}</p>`;
        const add = can ? `<div class="lg-link-add">
                <select id="lgLinkType" aria-label="${esc(T('view.link_type'))}">${types.map(t => `<option value="${t}">${esc(T('view.link_' + t))}</option>`).join('')}</select>
                <div class="lg-pick"><input type="text" id="lgLinkQ" autocomplete="off" placeholder="${esc(T('view.link_search'))}" aria-label="${esc(T('view.link_search'))}">
                <div class="lg-pick-list" id="lgLinkList" hidden></div></div></div>` : '';
        return `<h2>${esc(T('view.links'))}</h2>${list}${add}<p class="lg-dim">${esc(T('view.links_hint'))}</p>`;
    }

    function wireLinks() {
        const card = $('lgLinksCard');
        card.querySelectorAll('[data-unlink]').forEach(b => b.onclick = async () => {
            const d = await post({ action: 'remove_link', id: ship.id, link_id: b.dataset.unlink });
            if (!d.success) { toast(d.error, 'error'); return; }
            load(ship.id);
        });
        const q = $('lgLinkQ'), box = $('lgLinkList'), type = $('lgLinkType');
        if (!q) return;
        let timer;
        const search = () => {
            clearTimeout(timer);
            timer = setTimeout(async () => {
                const d = await get('action=link_search&id=' + ship.id + '&type=' + encodeURIComponent(type.value) + '&q=' + encodeURIComponent(q.value.trim()));
                const rows = d.success ? d.items : [];
                box.innerHTML = rows.map(r => `<button type="button" data-id="${r.id}">${esc(r.label)}<span>${esc(r.sub || '')}</span></button>`).join('');
                box.hidden = !rows.length;
            }, 200);
        };
        q.addEventListener('input', search);
        q.addEventListener('focus', search);   // the latest ones, before anything is typed
        type.addEventListener('change', () => { q.value = ''; box.hidden = true; });
        q.addEventListener('blur', () => setTimeout(() => { box.hidden = true; }, 150));
        box.addEventListener('mousedown', async e => {   // mousedown: before the input's blur closes the list
            const b = e.target.closest('[data-id]');
            if (!b) return;
            e.preventDefault();
            const d = await post({ action: 'add_link', id: ship.id, type: type.value, entity_id: b.dataset.id });
            if (!d.success) { toast(d.error, 'error'); return; }
            toast(T('view.link_added'));
            load(ship.id);
        });
    }

    async function load(id) {
        const d = await get('action=get&id=' + id);
        if (!d.success) { $('lgError').textContent = d.error; $('lgError').hidden = false; return; }
        ship = d.shipment;
        $('lgTitle').innerHTML = esc(ship.reference) + ' ' + pill(ship);
        fillForm(ship);
        $('lgStateCard').innerHTML = stateCard(ship);
        $('lgAssetsCard').innerHTML = assetsCard(ship);
        $('lgLinksCard').innerHTML = linksCard(ship);
        $('lgHistoryCard').innerHTML = historyCard(ship);
        $('lgSide').hidden = false;
        wireSide();
        wireLinks();
    }

    function wireSide() {
        const mv = $('lgMoveBtn');
        if (mv) mv.onclick = async () => {
            const d = await post({ action: 'state', id: ship.id, state_id: $('lgMove').value });
            if (!d.success) { toast(d.error, 'error'); return; }
            toast(T('view.state_moved', { state: d.shipment.state_name }));
            load(ship.id);
        };
        const ack = $('lgAck');
        if (ack) ack.onclick = async () => {
            const d = await post({ action: 'acknowledge', id: ship.id });
            if (!d.success) { toast(d.error, 'error'); return; }
            load(ship.id);
        };
        $('lgAssetsCard').querySelectorAll('[data-remove]').forEach(b => b.onclick = async () => {
            const d = await post({ action: 'remove_asset', id: ship.id, asset_id: b.dataset.remove });
            if (!d.success) { toast(d.error, 'error'); return; }
            load(ship.id);
        });
        const q = $('lgAssetQ'), box = $('lgAssetList');
        if (!q) return;
        let timer;
        q.addEventListener('input', () => {
            clearTimeout(timer);
            timer = setTimeout(async () => {
                const v = q.value.trim();
                if (v.length < 2) { box.hidden = true; return; }
                const d = await get('action=assets&id=' + ship.id + '&q=' + encodeURIComponent(v));
                const rows = d.success ? d.assets : [];
                box.innerHTML = rows.map(a => a.busy
                    ? `<div class="lg-busy">${esc(a.name)}<span>${esc(a.busy)}</span></div>`
                    : `<button type="button" data-id="${a.id}">${esc(a.name)}<span>${esc(a.sub)}</span></button>`).join('');
                box.hidden = !rows.length;
            }, 200);
        });
        box.addEventListener('mousedown', async e => {
            const b = e.target.closest('[data-id]');
            if (!b) return;
            e.preventDefault();
            const d = await post({ action: 'add_assets', id: ship.id, asset_ids: [b.dataset.id] });
            if (!d.success) { toast(d.error, 'error'); return; }
            load(ship.id);
        });
    }

    // ============================================================= start
    (async function start() {
        const m = await get('action=meta');
        if (m.success) meta = m;
        if (window.LG_PAGE === 'dashboard') {
            $('lgQuickForm').addEventListener('submit', quick);
            dashboard();
            return;
        }
        if (window.LG_PAGE === 'list') {
            $('lgState').innerHTML = `<option value="">${esc(T('list.all_states'))}</option>` + meta.states.map(s => `<option value="${s.id}">${esc(s.name)}</option>`).join('');
            let timer;
            $('lgSearch').addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(list, 250); });
            ['lgState', 'lgDirection', 'lgOpen'].forEach(id => $(id).addEventListener('change', list));
            if (tile) $('lgOpen').checked = false;
            drawShowing();
            list();
            return;
        }
        fillSelects();
        document.querySelectorAll('#lgDirs input').forEach(r => r.addEventListener('change', onDirection));
        ['from', 'to'].forEach(side => { $('lg_' + side + '_type').addEventListener('change', () => showEnd(side)); personPicker(side); });
        $('lgForm').addEventListener('submit', save);
        if (window.LG_ID) { load(window.LG_ID); return; }
        // A new shipment: Out, starting from the default courier service.
        document.querySelector('#lgDirs input[value="out"]').checked = true;
        drawPurposes(null);
        const def = meta.services.find(s => s.is_default);
        if (def) $('lgService').value = String(def.id);
        if (!window.LG_SHIP) $('lgFormActions').hidden = true;
    })();
})();
