/**
 * System -> Portal home page - the portal designer's screen (stage 2, GH #604).
 *
 * Edits one design as plain data (the shape includes/portal_designer.php uses) and
 * redraws after every change. Widgets are dragged from the tray or between columns,
 * or added from each column's list; a widget is only ever offered for, or dropped
 * into, a column whose width it fits - the server checks it all again on save
 * (portalDesignValidate), so nothing here is the last line of defence.
 *
 * TRAP: a widget appears at most once in a design (the portal finds its containers
 * by id). The tray holds exactly the widgets not yet placed, and a drop MOVES a
 * widget - it never copies one.
 */
(function () {
    'use strict';
    const API = '../../api/system/portal_design.php';
    const T = (k, p) => window.t('system.portal_designer.' + k, p);
    const esc = s => { const d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;'); };
    const $ = id => document.getElementById(id);
    // Column widths as grid tracks, so the canvas shows the proportions the page will.
    const TRACK = { full: '1fr', two_thirds: '2fr', half: '1fr', one_third: '1fr' };
    const LIMITS = [0, 3, 5, 6, 8, 10];

    let meta = null;      // the GET response: layouts, widgets, templates, companies
    let design = null;    // the design being edited
    let tenant = 0;
    let dirty = false;
    let openWidget = null;   // the widget whose options are open

    function toast(msg, kind) { if (typeof showToast === 'function') showToast(msg, kind); }

    function placed() {
        const set = new Set();
        design.sections.forEach(s => s.columns.forEach(c => c.forEach(w => set.add(w.widget))));
        return set;
    }
    function fits(type, width) { return (meta.widgets[type] || { widths: [] }).widths.includes(width); }
    function blankWidget(type) {
        return { widget: type, title: '', options: JSON.parse(JSON.stringify(meta.widgets[type].options || {})) };
    }
    function changed() { dirty = true; render(); }

    // ── loading ─────────────────────────────────────────────────────────
    async function load(t) {
        const r = await fetch(API + '?tenant=' + encodeURIComponent(t), { credentials: 'same-origin' });
        const d = await r.json();
        if (!d.success) { toast(d.error || T('save_failed'), 'error'); return; }
        meta = d;
        tenant = d.tenant;
        design = JSON.parse(JSON.stringify(d.design));
        design.style = normStyle(design.style);
        design.menu = normMenu(design.menu);
        dirty = false;
        openWidget = null;
        fillBar();
        render();
    }

    function fillBar() {
        const company = $('pdzCompany');
        $('pdzCompanyField').hidden = !meta.companies.length;
        company.innerHTML = `<option value="0">${esc(T('company_default'))}</option>`
            + meta.companies.map(c => `<option value="${c.id}">${esc(c.name)}${c.active ? '' : ' (' + esc(T('inactive')) + ')'}</option>`).join('');
        company.value = String(tenant);
        $('pdzLook').innerHTML = meta.looks.map(l => `<option value="${esc(l)}">${esc(T('look_' + l))}</option>`).join('');
        $('pdzTemplate').innerHTML = Object.keys(meta.templates).map(k => `<option value="${esc(k)}">${esc(T('tpl_' + k))}</option>`).join('');
        $('pdzRemove').hidden = !meta.stored;
    }

    function statusLine() {
        let s;
        if (meta.stored) s = tenant ? T('status_own') : T('status_default_own');
        else if (meta.inherits === 'default') s = T('status_inherits_default');
        else s = T('status_inherits_template', { template: T('tpl_' + (meta.design.template || 'classic')) });
        if (!meta.ready) s = T('not_ready');
        $('pdzStatus').innerHTML = esc(s) + (dirty ? ` <strong class="pdz-dirty">${esc(T('unsaved'))}</strong>` : '');
    }

    // ── drawing ─────────────────────────────────────────────────────────
    function render() {
        $('pdzLook').value = design.look;
        statusLine();
        const used = placed();
        $('pdzCanvas').innerHTML = design.sections.map((s, si) => sectionHtml(s, si, used)).join('')
            + `<div class="pdz-add-section">
                   <label><span>${esc(T('add_section'))}</span>
                   <select id="pdzNewLayout">${Object.keys(meta.layouts).map(l => `<option value="${esc(l)}">${esc(T('layout_' + l))}</option>`).join('')}</select></label>
                   <button type="button" class="pdz-btn" data-act="add-section">${esc(T('add'))}</button>
               </div>`;
        const left = Object.keys(meta.widgets).filter(w => !used.has(w));
        $('pdzTray').innerHTML = left.length
            ? left.map(w => `<div class="pdz-chip" draggable="true" data-drag="tray" data-widget="${esc(w)}">${esc(T('w_' + w))}<small>${esc(meta.widgets[w].widths.map(x => T('width_' + x)).join(' · '))}</small></div>`).join('')
            : `<div class="pdz-tray-empty">${esc(T('tray_empty'))}</div>`;
        renderStyle();
        renderMenu();
        renderPreview();
    }

    function sectionHtml(s, si, used) {
        const widths = meta.layouts[s.layout] || ['full'];
        const n = design.sections.length;
        return `<section class="pdz-section" data-s="${si}">
            <div class="pdz-section-head">
                <span class="pdz-section-name">${esc(T('section', { n: si + 1 }))}</span>
                <select data-act="layout" data-s="${si}" aria-label="${esc(T('layout'))}">${Object.keys(meta.layouts).map(l => `<option value="${esc(l)}"${l === s.layout ? ' selected' : ''}>${esc(T('layout_' + l))}</option>`).join('')}</select>
                <span class="pdz-spacer"></span>
                <button type="button" class="pdz-icon" data-act="up" data-s="${si}" title="${esc(T('move_up'))}" aria-label="${esc(T('move_up'))}"${si === 0 ? ' disabled' : ''}>&#8593;</button>
                <button type="button" class="pdz-icon" data-act="down" data-s="${si}" title="${esc(T('move_down'))}" aria-label="${esc(T('move_down'))}"${si === n - 1 ? ' disabled' : ''}>&#8595;</button>
                <button type="button" class="pdz-icon pdz-danger" data-act="delete-section" data-s="${si}" title="${esc(T('delete_section'))}" aria-label="${esc(T('delete_section'))}">&#10005;</button>
            </div>
            <div class="pdz-cols" style="grid-template-columns:${widths.map(w => TRACK[w] || '1fr').join(' ')}">
                ${widths.map((w, ci) => columnHtml(s, si, ci, w, used)).join('')}
            </div>
        </section>`;
    }

    function columnHtml(s, si, ci, width, used) {
        const col = s.columns[ci] || [];
        const addable = Object.keys(meta.widgets).filter(k => !used.has(k) && fits(k, width));
        return `<div class="pdz-col" data-drop="col" data-s="${si}" data-c="${ci}" data-width="${esc(width)}">
            <div class="pdz-col-width">${esc(T('width_' + width))}</div>
            ${col.map((w, wi) => widgetHtml(w, si, ci, wi, col.length)).join('') || `<div class="pdz-col-empty">${esc(T('column_empty'))}</div>`}
            ${addable.length ? `<select class="pdz-add-widget" data-act="add-widget" data-s="${si}" data-c="${ci}" aria-label="${esc(T('add_widget'))}">
                <option value="">${esc(T('add_widget'))}</option>
                ${addable.map(k => `<option value="${esc(k)}">${esc(T('w_' + k))}</option>`).join('')}
            </select>` : ''}
        </div>`;
    }

    function widgetHtml(w, si, ci, wi, count) {
        const key = si + '.' + ci + '.' + wi;
        const isOpen = openWidget === key;
        const title = w.title ? ` <em>"${esc(w.title)}"</em>` : '';
        return `<div class="pdz-widget${isOpen ? ' open' : ''}" draggable="true" data-drag="col" data-s="${si}" data-c="${ci}" data-i="${wi}" data-widget="${esc(w.widget)}">
            <div class="pdz-widget-head">
                <span class="pdz-grip" aria-hidden="true">&#8942;&#8942;</span>
                <span class="pdz-widget-name">${esc(T('w_' + w.widget))}${title}</span>
                <button type="button" class="pdz-icon" data-act="w-up" data-key="${key}" title="${esc(T('move_up'))}" aria-label="${esc(T('move_up'))}"${wi === 0 ? ' disabled' : ''}>&#8593;</button>
                <button type="button" class="pdz-icon" data-act="w-down" data-key="${key}" title="${esc(T('move_down'))}" aria-label="${esc(T('move_down'))}"${wi === count - 1 ? ' disabled' : ''}>&#8595;</button>
                <button type="button" class="pdz-link" data-act="w-edit" data-key="${key}">${esc(isOpen ? T('done') : T('edit'))}</button>
                <button type="button" class="pdz-icon pdz-danger" data-act="w-remove" data-key="${key}" title="${esc(T('remove_widget'))}" aria-label="${esc(T('remove_widget'))}">&#10005;</button>
            </div>
            ${isOpen ? optionsHtml(w, key) : ''}
        </div>`;
    }

    function optionsHtml(w, key) {
        const o = w.options || {};
        let h = `<label class="pdz-opt"><span>${esc(T('opt_heading'))}</span>
            <input type="text" maxlength="60" autocomplete="off" data-opt="title" data-key="${key}" value="${esc(w.title || '')}" placeholder="${esc(T('opt_heading_ph'))}"></label>`;
        if ('limit' in o) {
            h += `<label class="pdz-opt"><span>${esc(T('opt_limit'))}</span><select data-opt="limit" data-key="${key}">
                ${LIMITS.map(n => `<option value="${n}"${Number(o.limit) === n ? ' selected' : ''}>${n === 0 ? esc(T('opt_limit_all')) : n}</option>`).join('')}</select></label>`;
        }
        if ('display' in o) {
            h += `<label class="pdz-opt"><span>${esc(T('opt_display'))}</span><select data-opt="display" data-key="${key}">
                ${['bars', 'tiles'].map(v => `<option value="${v}"${o.display === v ? ' selected' : ''}>${esc(T('display_' + v))}</option>`).join('')}</select></label>`;
            if (o.display === 'tiles' && (meta.statuses || []).length) {
                h += `<div class="pdz-opt"><span>${esc(T('opt_captions'))}</span>`
                   + meta.statuses.map(st => `<label class="pdz-caption"><small>${esc(st.name)}</small><input type="text" maxlength="40" autocomplete="off" data-caption="${st.id}" data-key="${key}" value="${esc((o.captions || {})[st.id] || '')}" placeholder="${esc(tileLine(st))}"></label>`).join('')
                   + `</div>`;
            }
        }
        if ('height' in o) {
            h += `<label class="pdz-opt"><span>${esc(T('opt_height'))}</span><select data-opt="height" data-key="${key}">
                ${meta.heights.map(v => `<option value="${v}"${o.height === v ? ' selected' : ''}>${esc(T('height_' + v))}</option>`).join('')}</select></label>`;
        }
        if ('show_more' in o) {
            h += `<label class="pdz-opt pdz-tick"><input type="checkbox" data-opt="show_more" data-key="${key}"${o.show_more ? ' checked' : ''}> <span>${esc(T('opt_show_more'))}</span></label>`;
        }
        if ('tagline' in o) {   // GH #645: the welcome block's line under the greeting
            h += `<label class="pdz-opt"><span>${esc(T('opt_tagline'))}</span><input type="text" maxlength="160" autocomplete="off" data-opt="tagline" data-key="${key}" value="${esc(o.tagline || '')}" placeholder="${esc(T('opt_tagline_ph'))}"></label>`;
        }
        if ('service_label' in o) {
            h += `<label class="pdz-opt"><span>${esc(T('opt_service_label'))}</span><input type="text" maxlength="60" autocomplete="off" data-opt="service_label" data-key="${key}" value="${esc(o.service_label)}" placeholder="${esc(T('opt_label_ph'))}"></label>`
               + `<label class="pdz-opt"><span>${esc(T('opt_help_label'))}</span><input type="text" maxlength="60" autocomplete="off" data-opt="help_label" data-key="${key}" value="${esc(o.help_label)}" placeholder="${esc(T('opt_label_ph'))}"></label>`
               + `<label class="pdz-opt"><span>${esc(T('opt_primary'))}</span><select data-opt="primary" data-key="${key}">
                    ${['none', 'service', 'help'].map(p => `<option value="${p}"${o.primary === p ? ' selected' : ''}>${esc(T('primary_' + p))}</option>`).join('')}</select></label>`;
        }
        return `<div class="pdz-options">${h}</div>`;
    }

    function widgetAt(key) {
        const [s, c, i] = key.split('.').map(Number);
        return { s, c, i, w: design.sections[s].columns[c][i] };
    }

    // ── changes ─────────────────────────────────────────────────────────
    function setLayout(si, layout) {
        const s = design.sections[si];
        const widths = meta.layouts[layout];
        const all = [].concat(...s.columns);
        const cols = widths.map(() => []);
        // Keep every widget: each goes to the first new column it fits, in order.
        const homeless = [];
        all.forEach(w => {
            const ci = widths.findIndex(width => fits(w.widget, width));
            if (ci >= 0) cols[ci].push(w); else homeless.push(w);
        });
        if (homeless.length) toast(T('back_to_tray', { list: homeless.map(w => T('w_' + w.widget)).join(', ') }), 'info');
        s.layout = layout;
        s.columns = cols;
        openWidget = null;
        changed();
    }

    function moveWidget(from, toS, toC, toI) {
        const width = meta.layouts[design.sections[toS].layout][toC];
        let w;
        if (from.tray) {
            w = blankWidget(from.widget);
        } else {
            w = design.sections[from.s].columns[from.c][from.i];
        }
        if (!fits(w.widget, width)) {
            toast(T('not_fit', { widget: T('w_' + w.widget), width: T('width_' + width) }), 'error');
            return;
        }
        if (!from.tray) {
            design.sections[from.s].columns[from.c].splice(from.i, 1);
            if (from.s === toS && from.c === toC && from.i < toI) toI--;
        }
        const col = design.sections[toS].columns[toC];
        col.splice(Math.max(0, Math.min(toI, col.length)), 0, w);
        openWidget = null;
        changed();
    }

    document.addEventListener('click', function (e) {
        const b = e.target.closest('[data-act]');
        if (!b || b.tagName === 'SELECT') return;
        const act = b.dataset.act;
        const si = Number(b.dataset.s);
        if (act === 'add-section') {
            const layout = $('pdzNewLayout').value;
            design.sections.push({ layout, columns: meta.layouts[layout].map(() => []) });
            changed();
        } else if (act === 'up' || act === 'down') {
            const to = act === 'up' ? si - 1 : si + 1;
            [design.sections[si], design.sections[to]] = [design.sections[to], design.sections[si]];
            openWidget = null;
            changed();
        } else if (act === 'delete-section') {
            const n = [].concat(...design.sections[si].columns).length;
            if (n && !confirm(T('delete_section_confirm', { n }))) return;
            design.sections.splice(si, 1);
            openWidget = null;
            changed();
        } else if (act === 'w-up' || act === 'w-down') {
            const a = widgetAt(b.dataset.key);
            const col = design.sections[a.s].columns[a.c];
            const to = act === 'w-up' ? a.i - 1 : a.i + 1;
            [col[a.i], col[to]] = [col[to], col[a.i]];
            openWidget = null;
            changed();
        } else if (act === 'w-edit') {
            openWidget = openWidget === b.dataset.key ? null : b.dataset.key;
            render();
        } else if (act === 'w-remove') {
            const a = widgetAt(b.dataset.key);
            design.sections[a.s].columns[a.c].splice(a.i, 1);
            openWidget = null;
            changed();
        }
    });

    document.addEventListener('change', function (e) {
        const el = e.target;
        if (el.dataset.act === 'layout') { setLayout(Number(el.dataset.s), el.value); return; }
        if (el.dataset.act === 'add-widget' && el.value) {
            const si = Number(el.dataset.s), ci = Number(el.dataset.c);
            moveWidget({ tray: true, widget: el.value }, si, ci, design.sections[si].columns[ci].length);
            return;
        }
        if (el.dataset.caption) {
            const a = widgetAt(el.dataset.key);
            const caps = Object.assign({}, a.w.options.captions || {});
            const v = el.value.trim();
            if (v) caps[el.dataset.caption] = v; else delete caps[el.dataset.caption];
            a.w.options.captions = caps;
            dirty = true; statusLine(); renderPreview();
            return;
        }
        if (el.dataset.opt) {
            const a = widgetAt(el.dataset.key);
            if (el.dataset.opt === 'title') a.w.title = el.value.trim();
            else if (el.type === 'checkbox') a.w.options[el.dataset.opt] = el.checked;
            else if (el.dataset.opt === 'limit') a.w.options.limit = parseInt(el.value, 10) || 0;
            else a.w.options[el.dataset.opt] = (el.dataset.opt === 'primary' || el.dataset.opt === 'height' || el.dataset.opt === 'display') ? el.value : el.value.trim();
            if (el.dataset.opt === 'height') renderPreview();
            if (el.dataset.opt === 'display') render();
            dirty = true;
            statusLine();
            // The heading shows on the card: redraw it, keeping the options open.
            if (el.dataset.opt === 'title') render();
        }
    });

    // ── drag and drop ───────────────────────────────────────────────────
    // The same handlers serve the Arrange view and the preview's frame (bindDrag),
    // so a block can be dragged from Blocks into either, or around inside either.
    let dragging = null;
    const el = e => (e.target && e.target.nodeType === 1 ? e.target : e.target && e.target.parentElement);
    function onDragStart(e) {
        const src = el(e) && el(e).closest('[data-drag]');
        if (!src) return;
        dragging = src.dataset.drag === 'tray'
            ? { tray: true, widget: src.dataset.widget }
            : { s: Number(src.dataset.s), c: Number(src.dataset.c), i: Number(src.dataset.i), widget: src.dataset.widget };
        e.dataTransfer.effectAllowed = 'move';
        e.dataTransfer.setData('text/plain', src.dataset.widget);
        src.classList.add('dragging');
    }
    function clearMarks() {
        [document, frameDoc()].forEach(d => d && d.querySelectorAll('.dragging, .pdz-over, .pdz-no')
            .forEach(x => x.classList.remove('dragging', 'pdz-over', 'pdz-no')));
    }
    function onDragEnd() { dragging = null; clearMarks(); }
    function onDragOver(e) {
        const col = el(e) && el(e).closest('[data-drop="col"]');
        if (!col || !dragging) return;
        const ok = fits(dragging.widget, col.dataset.width);
        col.classList.toggle('pdz-over', ok);
        col.classList.toggle('pdz-no', !ok);
        if (ok) { e.preventDefault(); e.dataTransfer.dropEffect = 'move'; }
    }
    function onDragLeave(e) {
        const col = el(e) && el(e).closest('[data-drop="col"]');
        if (col && !col.contains(e.relatedTarget)) col.classList.remove('pdz-over', 'pdz-no');
    }
    function onDrop(e) {
        const col = el(e) && el(e).closest('[data-drop="col"]');
        if (!col || !dragging) return;
        e.preventDefault();
        const toS = Number(col.dataset.s), toC = Number(col.dataset.c);
        // Dropped on a block: before it. Anywhere else in the column: at the end.
        const over = el(e).closest('[data-drag="col"]');
        const toI = over ? Number(over.dataset.i) : design.sections[toS].columns[toC].length;
        const from = dragging;
        dragging = null;
        clearMarks();
        moveWidget(from, toS, toC, toI);
    }
    function bindDrag(d) {
        d.addEventListener('dragstart', onDragStart);
        d.addEventListener('dragend', onDragEnd);
        d.addEventListener('dragover', onDragOver);
        d.addEventListener('dragleave', onDragLeave);
        d.addEventListener('drop', onDrop);
    }
    bindDrag(document);

    // ── the preview ─────────────────────────────────────────────────────
    // A picture of the portal home page in the chosen look: the portal's own
    // stylesheet and markup, filled with SAMPLE content - the person designing is
    // not a portal user, and a preview must never show somebody's real tickets.
    const frame = $('pdzFrame');
    let view = 'arrange';
    let previewTheme = null;   // GH #645: 'light' / 'dark' chosen for the preview, null = the page's own
    let frameReady = false;
    function frameDoc() { return frameReady ? frame.contentDocument : null; }
    const tp = k => window.t('self-service.dashboard.' + k);
    const S = k => T('sample_' + k);
    const heading = (w, key) => esc(w.title || tp(key));
    // GH #643: the same rule as the portal's $ssOwnHeading - a heading only when the design gives one.
    const ownHeading = w => (w.title || '').trim() ? `<h2 class="ss-w-heading">${esc(w.title.trim())}</h2>` : '';

    // The line a tile shows when the design gives none - the same rule the portal uses.
    function tileLine(st) { return tp(st.is_default ? 'tile_needs_attention' : (st.pauses_sla ? 'tile_waiting' : 'tile_working')); }

    function mockWidget(w) {
        const o = w.options || {};
        const cards = design.look === 'cards';
        const more = `<a class="section-link dashboard-more">${esc(tp('show_more_tickets'))}</a>`;
        switch (w.widget) {
            case 'welcome':
                return `<div class="welcome-section"><h1>${esc(w.title || tp('welcome').replace('{name}', S('name')))}</h1><p>${esc(o.tagline || tp('welcome_sub'))}</p></div>`;
            case 'actions': {
                const help = o.help_label || tp(cards ? 'cards_get_it_help' : 'action_new_ticket');
                const svc = o.service_label || tp(cards ? 'cards_request_service' : 'action_catalogue');
                const btn = (cls, label, on) => `<a class="portal-action ${cls}${on ? ' is-primary' : ''}"><span class="portal-action-icon">+</span><span class="portal-action-title">${esc(label)}</span></a>`;
                return `${ownHeading(w)}<div class="portal-actions">${btn('portal-action-help', help, o.primary === 'help')}${btn('portal-action-service', svc, o.primary === 'service')}</div>`;
            }
            case 'approvals':
                return `${ownHeading(w)}<a class="ap-waiting pdp-ap"><span>${esc(S('approvals'))}</span><span>&rarr;</span></a>`;
            case 'training':
                return `<div class="portal-section"><div class="section-header"><h2>${(w.title || '').trim() ? `${esc(w.title.trim())} <span class="tr-dash-sub">${esc(S('training'))}</span>` : esc(S('training'))}</h2></div><div class="pdp-pad">${esc(S('training_course'))}</div></div>`;
            case 'counts':
                if (o.display === 'tiles') {
                    const sts = (meta.statuses || []).length ? meta.statuses : [{ id: 0, name: S('status_open'), is_default: 1 }, { id: -1, name: S('status_in_progress') }, { id: -2, name: S('status_on_hold'), pauses_sla: 1 }];
                    const nums = [2, 1, 0, 0, 0, 0];
                    return `${ownHeading(w)}<div class="summary-cards ss-tiles">${sts.map((st, i) => `<div class="ss-tile${st.is_default && nums[i] ? ' is-hot' : ''}"><div class="ss-tile-label">${esc(st.name)}</div><div class="ss-tile-value">${nums[i] || 0}</div><div class="ss-tile-sub">${esc((o.captions || {})[st.id] || tileLine(st))}</div></div>`).join('')}
                        <div class="ss-tile"><div class="ss-tile-label">${esc(tp('tile_all'))}</div><div class="ss-tile-value">5</div><div class="ss-tile-sub">${esc(tp('tile_across_all'))}</div></div></div>`;
                }
                return `${ownHeading(w)}<div class="summary-cards">${[['open', 2, '#2563eb'], ['in_progress', 1, '#9333ea'], ['on_hold', 0, '#d97706']].map(([k, n, c]) =>
                    `<div class="summary-card" style="border-left: 4px solid ${c};"><div class="card-label">${esc(S('status_' + k))}</div><div class="card-value">${n}</div></div>`).join('')}
                    <div class="summary-card card-total"><div class="card-label">${esc(S('total'))}</div><div class="card-value">5</div></div></div>`;
            case 'overview':
                return `<div class="portal-section dashboard-ticket-overview"><div class="section-header"><h2>${heading(w, 'ticket_overview')}</h2></div>
                    <div class="ticket-overview-body"><div class="ticket-overview-layout">
                    <div class="resolution-donut" style="--resolved-pct:40%"><div class="resolution-donut-center"><strong>40%</strong><span>${esc(tp('resolved'))}</span></div></div>
                    <div class="ticket-overview-detail"><div class="ticket-overview-summary">${esc(tp('resolved_of_total').replace('{resolved}', '2').replace('{total}', '5'))}</div>
                    <div class="ticket-overview-statuses">${[['resolved', 2], ['open', 2], ['in_progress', 1]].map(([k, n]) => `<div class="ticket-overview-row"><span>${esc(k === 'resolved' ? tp('resolved') : S('status_' + k))}</span><strong>${n}</strong></div>`).join('')}</div></div></div></div></div>`;
            case 'tickets': {
                const n = o.limit ? Math.min(o.limit, 5) : 5;
                const rows = [1, 2, 3, 4, 5].slice(0, n).map(i => `<tr><td><span class="ticket-number">ABC-${100 + i}</span></td><td><a class="ticket-link">${esc(S('ticket_' + i))}</a></td>
                    <td><span class="status-badge" style="background-color:#2563eb1f;color:#2563eb;border:1px solid #2563eb33">${esc(S(i % 2 ? 'status_open' : 'status_in_progress'))}</span></td>
                    <td><span class="priority-badge">${esc(S('priority'))}</span></td><td><span class="ticket-date">${esc(S('date'))}</span></td></tr>`).join('');
                return `<div class="portal-section${cards ? ' dashboard-recent-tickets' : ''}"><div class="section-header"><h2>${heading(w, 'recent_tickets')}</h2>${o.show_more ? more : ''}</div>
                    <table class="ticket-table${cards ? ' dashboard-ticket-table' : ''}"><thead><tr><th>${esc(tp('col_ticket'))}</th><th>${esc(tp('col_subject'))}</th><th>${esc(tp('col_status'))}</th><th>${esc(tp('col_priority'))}</th><th>${esc(tp('col_updated'))}</th></tr></thead><tbody>${rows}</tbody></table></div>`;
            }
            case 'requests': {
                const n = o.limit ? Math.min(o.limit, 3) : 3;
                const rows = [1, 2, 3].slice(0, n).map(i => `<tr><td>${esc(S('request_' + i))}</td><td><span class="req-pill sent">${esc(S('sent'))}</span></td><td><span class="ticket-date">${esc(S('date'))}</span></td></tr>`).join('');
                return `<div class="portal-section"><div class="section-header"><h2>${heading(w, 'your_requests')}</h2>${o.show_more ? more : ''}</div>
                    <table class="ticket-table req-table"><thead><tr><th>${esc(S('col_request'))}</th><th>${esc(tp('col_status'))}</th><th>${esc(S('col_submitted'))}</th></tr></thead><tbody>${rows}</tbody></table></div>`;
            }
            case 'status':
                return `<div class="portal-section${cards ? ' dashboard-system-status' : ''}"><div class="section-header"><h2>${heading(w, 'system_status')}</h2></div>
                    <div class="all-operational">${esc(tp('all_operational'))}</div><div class="service-list">${[1, 2, 3].map(i => `<div class="service-item"><span class="svc-name">${esc(S('service_' + i))}</span><span class="impact-badge" style="background-color:#16a34a1f;color:#16a34a;border:1px solid #16a34a33">${esc(S('operational'))}</span></div>`).join('')}</div></div>`;
            case 'featured':
                return `<a class="nwh-featured"><div class="nwh-kicker">${esc(S('news_topic'))}</div><div class="nwh-title">${esc(w.title || S('news_1'))}</div><div class="nwh-sum">${esc(S('news_1_sum'))}</div></a>`;
            case 'news': {
                const n = Math.max(1, Math.min(8, +(o.limit || 4)));
                return `<div class="portal-section nwh-latest"><div class="section-header"><h2>${heading(w, 'latest_news')}</h2><a class="section-link">${esc(tp('all_news'))}</a></div>
                    <div class="nwh-list">${[1, 2, 3, 4].slice(0, n).map(i => `<a class="nwh-item"><span class="nwh-thumb"></span><span class="nwh-text"><span class="nwh-item-title">${esc(S('news_' + i))}</span><span class="nwh-date">${esc(S('news_topic'))}</span></span></a>`).join('')}</div></div>`;
            }
            case 'links': {   // discussion #599
                const n = Math.max(1, Math.min(8, +(o.limit || 8)));
                return `<div class="portal-section dashboard-links"><div class="section-header"><h2>${heading(w, 'links')}</h2><a class="section-link">${esc(tp('all_links'))}</a></div>
                    <div class="dl-band">${[1, 2, 3, 4].slice(0, n).map(i => `<a class="dl-band-item"><span class="dl-band-tile"></span><span class="dl-band-name">${esc(S('link_' + i))}</span></a>`).join('')}</div></div>`;
            }
            case 'articles':
                return `<div class="portal-section${cards ? ' dashboard-popular' : ''}"><div class="section-header"><h2>${heading(w, 'popular_articles')}</h2><a class="section-link">${esc(tp('browse_knowledge'))}</a></div>
                    <div class="article-grid">${[1, 2, 3].map(i => `<a class="article-card"><div class="article-card-title">${esc(S('article_' + i))}</div><div class="article-card-preview">${esc(S('article_preview'))}</div></a>`).join('')}</div></div>`;
        }
        return '';
    }

    function previewBody() {
        const navs = ['dashboard', 'tickets', 'help_centre', 'help']
            .filter(k => !design.menu[k].hidden)
            .map((k, i) => `<a class="nav-btn${i === 0 ? ' active' : ''}">${esc(design.menu[k].label || navName(k))}</a>`).join('');
        const sections = design.sections.map((s, si) => {
            const widths = meta.layouts[s.layout] || ['full'];
            return `<div class="pd-section pd-${esc(s.layout)}">` + widths.map((width, ci) => {
                const col = s.columns[ci] || [];
                const inner = col.map((w, wi) => {
                    const h = (w.options || {}).height;
                    const body = h && h !== 'auto' ? `<div class="pd-h pd-h-${esc(h)}">${mockWidget(w)}</div>` : mockWidget(w);
                    const grip = h !== undefined ? `<div class="pdp-resize" data-resize="${si}.${ci}.${wi}" title="${esc(T('resize_hint'))}"></div>` : '';
                    return `<div class="pdp-w" draggable="true" data-drag="col" data-s="${si}" data-c="${ci}" data-i="${wi}" data-widget="${esc(w.widget)}" title="${esc(T('w_' + w.widget))}">${body}${grip}</div>`;
                }).join('');
                return `<div class="pd-col pd-w-${width}" data-drop="col" data-s="${si}" data-c="${ci}" data-width="${width}">${inner || `<div class="pdp-empty">${esc(T('column_empty'))}</div>`}</div>`;
            }).join('') + '</div>';
        }).join('');
        return `<div class="portal-header"><div class="portal-brand"><span>${esc(S('portal_name'))}</span></div><nav class="portal-nav">${navs}</nav></div>
            <div class="portal-layout">${sections}</div>`;
    }

    function renderPreview() {
        if (view !== 'preview' || !frameReady) return;
        const d = frame.contentDocument;
        // GH #645: the preview's own Light / Dark (previewTheme), else the page's. The MODE goes too
        // (GH #643) - the portal's dark rules for patterns, Dusk and more are keyed on data-theme-mode.
        // Only the frame changes: the designer page, and the person's own preference, stay as they are.
        const pageTheme = document.documentElement.getAttribute('data-theme') || 'default';
        const pageMode = document.documentElement.getAttribute('data-theme-mode') || 'light';
        d.documentElement.setAttribute('data-theme', previewTheme ? (previewTheme === 'dark' ? 'dark' : 'default') : pageTheme);
        d.documentElement.setAttribute('data-theme-mode', previewTheme || pageMode);
        d.body.className = (design.look === 'cards' ? 'ss-dashboard-cards ' : '') + styleClasses(design.style).join(' ');
        const a = meta.appearance || {};
        d.body.style.cssText = (a.header_colour ? '--ss-header-bg:' + a.header_colour + ';' : '') + (a.table_header_colour ? '--ss-table-header-bg:' + a.table_header_colour + ';' : '') + styleVars(design.style);
        d.body.innerHTML = previewBody()
            + (design.style.footer !== 'none' ? `<footer class="pds-footer">${esc(design.style.footer_text || S('portal_name'))}</footer>` : '');
    }

    function startFrame() {
        // The portal's own stylesheets, so the preview is the portal's look - not a copy of it.
        // TRAP: keep each ?v= in step with self-service/includes/header.php - this one was left at
        // self-service.css?v=34 while the portal moved on, so the preview could show a stale copy (GH #643).
        frame.srcdoc = `<!DOCTYPE html><html><head><meta charset="utf-8">
            <link rel="stylesheet" href="../../assets/css/theme.css?v=34"><link rel="stylesheet" href="../../assets/css/inbox.css?v=98">
            <link rel="stylesheet" href="../../assets/css/self-service.css?v=36"><link rel="stylesheet" href="../../assets/css/portal-styles.css?v=3"><link rel="stylesheet" href="../../assets/css/portal-designer-preview.css?v=5">
            </head><body></body></html>`;
        frame.addEventListener('load', function () {
            frameReady = true;
            bindDrag(frame.contentDocument);
            bindResize(frame.contentDocument);
            // Double-click a block in the preview: open its options in Arrange.
            frame.contentDocument.addEventListener('dblclick', function (e) {
                const w = e.target.closest && e.target.closest('[data-drag="col"]');
                if (!w) return;
                openWidget = w.dataset.s + '.' + w.dataset.c + '.' + w.dataset.i;
                setView('arrange');
            });
            renderPreview();
        }, { once: true });
    }

    // Drag a block's bottom edge in the preview to make it taller or shorter; it snaps
    // to the nearest height on release (the same sizes as the Height choice).
    const HEIGHT_PX = { small: 240, medium: 360, tall: 520, xtall: 720 };
    function bindResize(d) {
        let res = null;
        d.addEventListener('pointerdown', function (e) {
            const g = e.target.closest && e.target.closest('[data-resize]');
            if (!g) return;
            e.preventDefault(); e.stopPropagation();
            const box = g.parentElement;
            res = { key: g.dataset.resize, box, startY: e.clientY, startH: box.getBoundingClientRect().height };
            box.setAttribute('draggable', 'false');
            try { g.setPointerCapture(e.pointerId); } catch (err) { /* resizing still works without capture */ }
        });
        d.addEventListener('pointermove', function (e) {
            if (!res) return;
            res.box.style.height = Math.max(120, res.startH + e.clientY - res.startY) + 'px';
            res.box.style.overflow = 'hidden';
        });
        d.addEventListener('pointerup', function (e) {
            if (!res) return;
            const px = res.box.getBoundingClientRect().height;
            const near = Object.entries(HEIGHT_PX).reduce((a, b) => Math.abs(b[1] - px) < Math.abs(a[1] - px) ? b : a);
            // Dragged back up to about its own height: Automatic again.
            const choice = px < 180 ? 'auto' : near[0];
            const a = widgetAt(res.key);
            a.w.options.height = choice;
            res = null;
            changed();
        });
    }

    function setView(v) {
        view = v;
        document.querySelectorAll('[data-view]').forEach(b => { b.classList.toggle('active', b.dataset.view === v); b.setAttribute('aria-selected', b.dataset.view === v ? 'true' : 'false'); });
        $('pdzCanvas').hidden = v !== 'arrange';
        $('pdzPreview').hidden = v !== 'preview';
        $('pdzDevices').hidden = v !== 'preview';
        if (v === 'preview' && !frame.srcdoc) startFrame();
        render();
    }
    document.querySelectorAll('[data-view]').forEach(b => b.addEventListener('click', () => setView(b.dataset.view)));
    document.querySelectorAll('[data-device]').forEach(b => b.addEventListener('click', function () {
        document.querySelectorAll('[data-device]').forEach(x => x.classList.toggle('active', x === b));
        $('pdzPreview').classList.toggle('pdz-phone', b.dataset.device === 'phone');
    }));
    // GH #645: preview in Light or Dark whatever the designer's own theme - starts on the page's own.
    document.querySelectorAll('[data-ptheme]').forEach(b => b.addEventListener('click', function () {
        document.querySelectorAll('[data-ptheme]').forEach(x => x.classList.toggle('active', x === b));
        previewTheme = b.dataset.ptheme;
        renderPreview();
    }));
    (function () {
        const mode = document.documentElement.getAttribute('data-theme-mode') === 'dark' ? 'dark' : 'light';
        document.querySelectorAll('[data-ptheme]').forEach(x => x.classList.toggle('active', x.dataset.ptheme === mode));
    })();


    // ── the style (stage 3) ─────────────────────────────────────────────
    // Mirrors includes/portal_designer.php exactly - the same option list (from the
    // server), the same body classes, the same ink for a custom colour - so the
    // preview is what the portal will draw.
    const STYLE_GROUPS = [
        ['group_colour',  ['scheme']],
        ['group_header',  ['header', 'header_size', 'nav']],
        ['group_page',    ['background', 'width', 'spacing']],
        ['group_cards',   ['cards', 'corners', 'shadows']],
        ['group_text',    ['font', 'text', 'headings']],
        ['group_buttons', ['buttons', 'button_fill', 'button_size']],
        ['group_tables',  ['tables', 'badges']],
        ['group_footer',  ['footer']],
    ];
    function normStyle(st) {
        const out = {};
        Object.entries(meta.style_options).forEach(([k, choices]) => { out[k] = choices.includes(st && st[k]) ? st[k] : choices[0]; });
        out.accent = /^#[0-9a-f]{6}$/i.test((st && st.accent) || '') ? st.accent.toLowerCase() : '';
        out.footer_text = (st && typeof st.footer_text === 'string') ? st.footer_text.slice(0, 200) : '';
        return out;
    }
    function styleClasses(st) {
        const cls = [];
        Object.entries(meta.style_options).forEach(([k, choices]) => { if (st[k] !== choices[0]) cls.push('pds-' + k.replace(/_/g, '-') + '-' + st[k]); });
        const i = cls.indexOf('pds-scheme-custom');
        if (i >= 0 && !st.accent) cls.splice(i, 1);
        if (cls.some(c => c.indexOf('pds-scheme-') === 0)) cls.push('pds-schemed');
        return cls;
    }
    function inkFor(hex) {   // portalDesignStyleVars(): white or near-black, whichever contrasts more
        const lin = c => { c /= 255; return c <= 0.03928 ? c / 12.92 : Math.pow((c + 0.055) / 1.055, 2.4); };
        const n = parseInt(hex.slice(1), 16);
        const l = 0.2126 * lin(n >> 16 & 255) + 0.7152 * lin(n >> 8 & 255) + 0.0722 * lin(n & 255);
        return (1.05 / (l + 0.05)) >= ((l + 0.05) / 0.0556) ? '#ffffff' : '#111111';
    }
    function styleVars(st) {
        return st.scheme === 'custom' && st.accent ? '--pds-accent:' + st.accent + ';--pds-ink:' + inkFor(st.accent) + ';' : '';
    }

    function styleHtml() {
        const st = design.style;
        const opt = (k, v) => `<option value="${esc(v)}"${st[k] === v ? ' selected' : ''}>${esc(T('st_' + k + '_' + v))}</option>`;
        const field = k => `<label class="pdz-opt"><span>${esc(T('st_' + k))}</span><select data-style="${esc(k)}">${meta.style_options[k].map(v => opt(k, v)).join('')}</select></label>`;
        const swatches = meta.style_options.scheme.map(v => {
            const colour = v === 'portal' ? 'var(--ss-accent)' : (v === 'custom' ? (st.accent || 'var(--surface-3)') : 'var(--pds-' + v + '-accent)');
            return `<button type="button" class="pdz-swatch${st.scheme === v ? ' on' : ''}" data-scheme="${esc(v)}" title="${esc(T('st_scheme_' + v))}" aria-label="${esc(T('st_scheme_' + v))}" aria-pressed="${st.scheme === v}">
                <span style="background:${esc(colour)}"></span><small>${esc(T('st_scheme_' + v))}</small></button>`;
        }).join('');
        return STYLE_GROUPS.map(([g, keys]) => `<fieldset class="pdz-style-group"><legend>${esc(T(g))}</legend>`
            + (g === 'group_colour'
                ? `<div class="pdz-swatches">${swatches}</div>`
                  + (st.scheme === 'custom' ? `<label class="pdz-opt"><span>${esc(T('st_accent'))}</span><input type="color" data-style="accent" value="${esc(st.accent || '#0369a1')}"></label>` : '')
                : keys.map(field).join('')
                  + (g === 'group_footer' && st.footer !== 'none'
                      ? `<label class="pdz-opt"><span>${esc(T('st_footer_text'))}</span><input type="text" maxlength="200" autocomplete="off" data-style="footer_text" value="${esc(st.footer_text)}" placeholder="${esc(T('st_footer_text_ph'))}"></label>` : ''))
            + '</fieldset>').join('')
            + `<button type="button" class="pdz-btn" data-act="style-reset">${esc(T('st_reset'))}</button>`;
    }
    function renderStyle() { $('pdzStyle').innerHTML = styleHtml(); }

    $('pdzStyle').addEventListener('change', function (e) {
        const k = e.target.dataset.style;
        if (!k) return;
        design.style[k] = k === 'footer_text' ? e.target.value.trim() : e.target.value;
        if (k === 'accent' && design.style.scheme !== 'custom') design.style.scheme = 'custom';
        changed();
    });
    $('pdzStyle').addEventListener('input', function (e) {
        // The colour picker: show the colour live as it is dragged, without a full redraw.
        if (e.target.dataset.style !== 'accent') return;
        design.style.accent = e.target.value;
        dirty = true;
        renderPreview();
    });
    $('pdzStyle').addEventListener('click', function (e) {
        const sw = e.target.closest('[data-scheme]');
        if (sw) { design.style.scheme = sw.dataset.scheme; changed(); return; }
        if (e.target.closest('[data-act="style-reset"]')) { design.style = normStyle({}); changed(); }
    });
    document.querySelectorAll('[data-side]').forEach(b => b.addEventListener('click', function () {
        document.querySelectorAll('[data-side]').forEach(x => { x.classList.toggle('active', x === b); x.setAttribute('aria-selected', x === b ? 'true' : 'false'); });
        $('pdzSideBlocks').hidden = b.dataset.side !== 'blocks';
        $('pdzSideStyle').hidden = b.dataset.side !== 'style';
        $('pdzSideMenu').hidden = b.dataset.side !== 'menu';
        // Styling is seen, not arranged: open the preview with it.
        if ((b.dataset.side === 'style' || b.dataset.side === 'menu') && view !== 'preview') setView('preview');
    }));


    // ── the menu ────────────────────────────────────────────────────────
    // Your own name for each menu item (empty = the usual one, in each person's
    // language) and whether it shows. Names and visibility only: who may open a
    // page is still decided by the portal, so a hidden tab is not a permission.
    const MENU_ONLY_SOME = ['team_tickets', 'approvals', 'news', 'training', 'equipment', 'my_access', 'services_i_own', 'org_chart', 'starters', 'ai', 'maps', 'links'];   // maps: discussion #503; links: discussion #599
    const navName = k => window.t('self-service.nav.' + k);
    function normMenu(m) {
        const out = {};
        meta.menu_items.forEach(k => {
            const it = (m && m[k]) || {};
            out[k] = { label: typeof it.label === 'string' ? it.label.slice(0, 40) : '', hidden: k !== 'dashboard' && !!it.hidden };
        });
        return out;
    }
    function menuHtml() {
        return meta.menu_items.map(k => {
            const it = design.menu[k];
            return `<div class="pdz-menu-item">
                <label class="pdz-opt"><span>${esc(navName(k))}${MENU_ONLY_SOME.includes(k) ? ` <em class="pdz-some">${esc(T('menu_only_some'))}</em>` : ''}</span>
                <input type="text" maxlength="40" autocomplete="off" data-menu="${esc(k)}" value="${esc(it.label)}" placeholder="${esc(navName(k))}"></label>
                ${k === 'dashboard' ? '' : `<label class="pdz-opt pdz-tick"><input type="checkbox" data-menu-show="${esc(k)}"${it.hidden ? '' : ' checked'}> <span>${esc(T('menu_show'))}</span></label>`}
            </div>`;
        }).join('');
    }
    function renderMenu() { $('pdzMenu').innerHTML = menuHtml(); }
    $('pdzMenu').addEventListener('change', function (e) {
        if (e.target.dataset.menu) design.menu[e.target.dataset.menu].label = e.target.value.trim();
        else if (e.target.dataset.menuShow) design.menu[e.target.dataset.menuShow].hidden = !e.target.checked;
        else return;
        dirty = true;
        statusLine();
        renderPreview();
    });

    // ── the bar ─────────────────────────────────────────────────────────
    $('pdzLook').addEventListener('change', function () { design.look = this.value; changed(); });
    $('pdzUseTemplate').addEventListener('click', function () {
        const k = $('pdzTemplate').value;
        if (dirty && !confirm(T('use_confirm'))) return;
        const keep = design.style;
        const keepMenu = design.menu;
        design = JSON.parse(JSON.stringify(meta.templates[k]));
        design.template = k;
        design.style = keep;   // a template is a layout; the style you chose stays
        design.menu = keepMenu;
        openWidget = null;
        changed();
    });
    $('pdzCompany').addEventListener('change', function () {
        if (dirty && !confirm(T('switch_confirm'))) { this.value = String(tenant); return; }
        load(Number(this.value));
    });
    $('pdzSave').addEventListener('click', async function () {
        const btn = this;
        btn.disabled = true;
        $('pdzErrors').hidden = true;
        try {
            const r = await fetch(API, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'save', tenant, design }) });
            const d = await r.json();
            if (!d.success) {
                const list = d.errors || [d.error || T('save_failed')];
                $('pdzErrors').innerHTML = list.map(x => `<div>${esc(x)}</div>`).join('');
                $('pdzErrors').hidden = false;
                toast(T('save_failed'), 'error');
                return;
            }
            toast(T('saved'), 'success');
            await load(tenant);
        } catch (err) {
            toast(T('save_failed'), 'error');
        } finally {
            btn.disabled = false;
        }
    });
    $('pdzRemove').addEventListener('click', async function () {
        if (!confirm(tenant ? T('remove_confirm_company') : T('remove_confirm_default'))) return;
        const r = await fetch(API, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'remove', tenant }) });
        const d = await r.json();
        if (!d.success) { toast(d.error || T('save_failed'), 'error'); return; }
        toast(T('removed'), 'success');
        load(tenant);
    });
    window.addEventListener('beforeunload', function (e) { if (dirty) { e.preventDefault(); e.returnValue = ''; } });

    // Deep link by id: ?tenant=N opens that company's design.
    const q = new URLSearchParams(location.search);
    load(Math.max(0, parseInt(q.get('tenant') || '0', 10) || 0));
})();
