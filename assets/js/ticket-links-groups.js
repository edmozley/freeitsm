/**
 * The ticket workspace's Links tab, grouped by kind of record (GH #650, from @Dr4inder).
 *
 * WHAT: an optional view of the Links tab - a section per kind of record (tasks,
 * changes, problems, tickets, configuration items, equipment ...), each with a count,
 * a row per record with what matters for that kind, a Link button, and Unlink in a
 * row menu that asks first and says the record itself is kept. Open work sorts first.
 * Many configuration items are sub-grouped by class.
 *
 * WHO CHOOSES: each analyst, with the Grouped / Badges switch on the tab (saved as the
 * user preference ticket_workspace_links). Badges - the strip, as before - is the
 * default, and the classic reading pane always keeps its strip.
 *
 * HOW: it does not fetch anything and no loader knows it exists. The strip is still
 * drawn (only its badges are hidden), every loader still fills it, and a
 * MutationObserver redraws the groups whenever a badge changes - after a load, a link
 * or an unlink - without closing the groups the analyst opened or closed.
 *
 * TRAP: a row's link is a COPY of the badge's own <a>, so it keeps the badge's href,
 * target and onclick (a task opens in the Work tab; Ctrl/middle-click opens a new tab)
 * and its preview badge. Never rebuild those links here - they would drift from the
 * strip's. Unlink presses the badge's own cross, so the server call is the one the
 * strip has always made.
 *
 * TRAP: rich details come from inbox.js's own arrays (tasksForTicket, cmdbObjectsForTicket),
 * matched to the badges by POSITION - each renderer draws one badge per row, in order.
 * They are top-level `let`, so they are read by name with a typeof guard, never from window.
 *
 * OPEN HERE (GH #651): a plain click on a change, a problem or a configuration item opens a
 * read-only panel beside the list - the record preview's facts plus the longer sections
 * (api/system/record_preview.php?detail=1, the same gate as the preview badge) - with an
 * explicit Open link for the full record. Ctrl/Shift/middle-click still follow the link.
 *
 * @wiki Ticket-Workspace-Links-Grouped-Developer-Guide
 */
window.TicketLinksGroups = (function () {
    'use strict';

    // In print order: open work first, then the records it touches, then where it came from.
    // holder: the strip's holder id; body: badges drawn straight into the strip (from the ticket);
    // link: linkAddChoose() kind; source/reload: the loader's error source and its function.
    const GROUPS = [
        {key: 'tasks', holder: 'stripTaskPills', link: 'task'},
        {key: 'changes', body: 'change', link: 'change'},
        {key: 'problems', body: 'problem', link: 'problem'},
        {key: 'tickets', body: 'ticket', link: 'ticket'},
        {key: 'cis', holder: 'stripCmdbPills', link: 'cmdb', source: 'cmdb', reload: 'loadCmdbObjects'},
        {key: 'assets', holder: 'stripAssetPills', link: 'equipment', source: 'assets', reload: 'loadTicketAssets'},
        {key: 'consumables', holder: 'stripConsumablePills', link: 'consumables'},
        {key: 'domains', holder: 'stripDomainPills', link: 'domain', source: 'domains', reload: 'loadTicketDomains'},
        {key: 'articles', holder: 'stripArticlePills', link: 'article'},
        {key: 'projects', holder: 'stripProjectPills', link: 'project', source: 'projects', reload: 'loadTicketProjects'},
        {key: 'purchase_orders', holder: 'stripPurchaseOrderPills'},
        {key: 'shipments', holder: 'stripShipmentPills'},
        {key: 'trackers', body: 'tracker', link: 'tracker'},
        {key: 'other', body: 'other'},
    ];
    const CI_SUBGROUP_AT = 6;   // more configuration items than this: sub-grouped by class

    let panel = null, ticketId = 0, email = null, observer = null, pending = false;
    // GH #651: the record open in the side panel ({type, id} or null), and a token so an answer
    // for an earlier choice - or another ticket - is never shown.
    let selected = null, token = 0;
    const PANEL_TYPES = {changes: 'change', problems: 'problem', cis: 'cmdb_object'};
    const collapsed = new Map();   // ticket id -> Set of group keys the analyst closed (kept across redraws)

    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
    const T = (key, args) => (typeof t === 'function' ? t('tickets.workspace.links_view.' + key, args) : key);
    const when = v => (v && window.fmtDateTime ? window.fmtDateTime(v) : (v || ''));
    const view = () => ((window.TICKET_WORKSPACE || {}).links_view === 'grouped' ? 'grouped' : 'badges');
    const shut = () => { if (!collapsed.has(ticketId)) collapsed.set(ticketId, new Set()); return collapsed.get(ticketId); };
    const arr = name => {
        try {
            // Top-level `let` in inbox.js: reachable by name from another classic script, never on window.
            switch (name) {
                case 'tasks': return typeof tasksForTicket !== 'undefined' ? (tasksForTicket || []) : [];
                case 'cis': return typeof cmdbObjectsForTicket !== 'undefined' ? (cmdbObjectsForTicket || []) : [];
            }
        } catch (e) { /* not loaded on this page */ }
        return [];
    };

    /**
     * Called by displayEmail() after every render. Only the workspace gets a view switch;
     * the classic reading pane keeps its strip and nothing here runs.
     *
     * @param {HTMLElement} pane  the reading pane
     * @param {object} ticket  the ticket on screen (currentEmail)
     * @param {boolean} workspace  whether it is drawn as a workspace
     */
    function mount(pane, ticket, workspace) {
        observer?.disconnect();
        observer = null;
        panel = workspace ? pane.querySelector('#tw-panel-links') : null;
        if (!panel) return;
        email = ticket;
        ticketId = Number(ticket.ticket_id);
        const bar = document.createElement('div');
        bar.className = 'tlg-bar';
        bar.innerHTML = `<span class="tlg-bar-label" id="tlgViewLabel">${esc(T('label'))}</span>
            <div class="tlg-seg" role="group" aria-labelledby="tlgViewLabel">
                <button type="button" data-view="grouped">${esc(T('grouped'))}</button>
                <button type="button" data-view="badges">${esc(T('badges'))}</button>
            </div>
            <button type="button" class="tlg-all" hidden></button>`;
        panel.prepend(bar);
        const body = document.createElement('div');
        body.className = 'tlg-body';
        const groups = document.createElement('div');
        groups.className = 'tlg';
        groups.id = 'tlgGroups';
        const side = document.createElement('aside');
        side.className = 'tlg-panel';
        side.id = 'tlgPanel';
        side.hidden = true;
        side.setAttribute('aria-labelledby', 'tlgPanelHeading');
        body.append(groups, side);
        panel.append(body);
        selected = null;
        token++;
        bar.querySelectorAll('[data-view]').forEach(b => b.addEventListener('click', () => choose(b.dataset.view)));
        bar.querySelector('.tlg-all').addEventListener('click', toggleAll);
        groups.addEventListener('click', onOpenHere, true);   // capture: before the copied link's own onclick
        groups.addEventListener('click', onClick);
        groups.addEventListener('keydown', e => { if (e.key === 'Escape') closeMenus(true); });
        side.addEventListener('click', e => { if (e.target.closest('[data-close]')) closePanel(true); });
        body.addEventListener('keydown', e => {
            if (e.key === 'Escape' && selected && !panel.querySelector('.tlg-menu[open]')) { e.preventDefault(); closePanel(true); }
        });
        const strip = panel.querySelector('.links-strip');
        if (strip) {
            observer = new MutationObserver(schedule);
            observer.observe(strip, {childList: true, subtree: true});
        }
        apply();
    }

    /** Switches the view on screen at once, then saves it as the analyst's own preference. */
    async function choose(v) {
        const cfg = window.TICKET_WORKSPACE || (window.TICKET_WORKSPACE = {});
        if (cfg.links_view === v || (v === 'badges' && view() === 'badges')) return;
        const before = cfg.links_view;
        cfg.links_view = v;
        apply();
        try {
            const res = await fetch('../api/system/set_user_preference.php', {
                method: 'POST', headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({key: 'ticket_workspace_links', value: v})
            });
            const data = await res.json();
            if (!res.ok || !data.success) throw new Error('save');
        } catch (e) {
            cfg.links_view = before;
            apply();
            if (typeof showToast === 'function') showToast(T('save_failed'), 'error');
        }
    }

    function apply() {
        if (!panel) return;
        const grouped = view() === 'grouped';
        panel.classList.toggle('tlg-on', grouped);
        panel.querySelectorAll('.tlg-seg [data-view]').forEach(b => b.setAttribute('aria-pressed', String(b.dataset.view === view())));
        const all = panel.querySelector('.tlg-all');
        if (all) all.hidden = !grouped;
        const host = panel.querySelector('.tlg-body');
        if (host) host.hidden = !grouped;
        if (!grouped) closePanel(false);
        if (grouped) render();
    }

    /** Many badges arrive in one burst (each loader on its own): one redraw for the lot. */
    function schedule() {
        if (pending || view() !== 'grouped') return;
        pending = true;
        requestAnimationFrame(() => { pending = false; render(); });
    }

    // =====================================================================
    // Reading the strip
    // =====================================================================

    /** The badges drawn straight into the strip (not in a holder), sorted by what they are. */
    function bodyBadges() {
        const out = {change: [], problem: [], ticket: [], tracker: [], other: []};
        const pills = panel.querySelector('.links-strip-pills');
        if (!pills) return out;
        [...pills.children].filter(el => el.classList.contains('pm-ticket-badge')).forEach(el => {
            const href = el.getAttribute('href') || '', click = el.getAttribute('onclick') || '';
            const kind = href.includes('problem-management') ? 'problem'
                : href.includes('change-management') ? 'change'
                : click.includes('loadTicketById') ? 'ticket'
                : el.classList.contains('tracker-badge') ? 'tracker' : 'other';
            out[kind].push(el);
        });
        return out;
    }

    /** The badges in one holder of the strip. */
    function holderBadges(id) {
        const host = panel.querySelector('#' + id);
        return host ? [...host.children].filter(el => el.classList.contains('pm-ticket-badge')) : [];
    }

    /** One row: the badge's own link (copied), what it is, and its details. */
    function row(badge, o) {
        const link = badge.cloneNode(true);
        link.querySelectorAll('.pm-ticket-unlink').forEach(x => x.remove());
        link.classList.remove('pm-ticket-badge', 'task-badge', 'task-done', 'tracker-badge');
        link.classList.add('tlg-link');
        link.removeAttribute('title');
        link.removeAttribute('id');
        const textEl = link.querySelector('.pill-text');
        if (textEl && o.title != null) {
            textEl.innerHTML = (o.ref ? `<span class="tlg-ref">${esc(o.ref)}</span> ` : '') + esc(o.title);
        }
        const cross = badge.querySelector('.pm-ticket-unlink');
        return {link, meta: (o.meta || []).filter(Boolean), done: !!o.done, sub: o.sub || '', cross, rp: Number(o.rp) || 0,
                name: o.name || (textEl ? textEl.textContent.trim() : badge.textContent.trim()),
                undo: !!(cross && (cross.getAttribute('onclick') || '').includes('undoTicketConsumable'))};
    }

    /** The rows of one group, from the badges and, where there is one, the record's own data. */
    function rowsFor(g, body) {
        if (g.key === 'tasks') {
            const data = arr('tasks');
            return holderBadges(g.holder).map((b, i) => {
                const tk = data[i] || {};
                return row(b, {ref: tk.id ? '#' + tk.id : '', title: tk.title, name: tk.title, done: !!Number(tk.status_is_closed),
                    meta: [tk.status, tk.analyst_name,
                           Number(tk.subtasks_total) > 0 ? T('subtasks', {done: tk.subtasks_done, total: tk.subtasks_total}) : '',
                           tk.due_date && !Number(tk.status_is_closed) ? T('due', {when: window.fmtDate ? window.fmtDate(tk.due_date) : tk.due_date}) : '']});
            });
        }
        if (g.key === 'changes') {
            const data = (typeof ticketModuleOn !== 'function' || ticketModuleOn('changes')) ? (email.changes || []) : [];
            return body.change.map((b, i) => {
                const c = data[i] || {};
                const risk = c.risk_level ? (c.risk_score != null ? T('risk_score', {level: c.risk_level, score: c.risk_score}) : T('risk', {level: c.risk_level})) : '';
                return row(b, {rp: c.id, ref: c.id ? 'CHG-' + String(c.id).padStart(4, '0') : '', title: c.title, name: c.title, done: !!Number(c.status_is_closed),
                    meta: [c.status, c.type_name, c.priority, risk, c.assigned_name, c.work_start_datetime ? T('planned', {when: when(c.work_start_datetime)}) : '']});
            });
        }
        if (g.key === 'problems') {
            const data = (typeof ticketModuleOn !== 'function' || ticketModuleOn('problems')) ? (email.problems || []) : [];
            return body.problem.map((b, i) => {
                const p = data[i] || {};
                return row(b, {rp: p.id, ref: p.problem_number || (p.id ? '#' + p.id : ''), title: p.title, name: p.title, done: !!Number(p.status_is_closed),
                    // A status already called Known Error needs no second flag saying so.
                    meta: [p.status, Number(p.is_known_error) && !/known.?error/i.test(p.status || '') ? T('known_error') : '', p.priority, p.assigned_name]});
            });
        }
        if (g.key === 'tickets') {
            // The same order buildLinksSection() draws them in, with the relation kept visible.
            const L = email.linked_tickets || {}, items = [];
            if (L.parent) items.push([L.parent, 'rel_parent']);
            (L.children || []).forEach(x => items.push([x, 'rel_child']));
            if (L.duplicate_of) items.push([L.duplicate_of, 'rel_duplicate_of']);
            (L.duplicates || []).forEach(x => items.push([x, 'rel_duplicate']));
            (L.related || []).forEach(x => items.push([x, 'rel_related']));
            return body.ticket.map((b, i) => {
                const [it, rel] = items[i] || [{}, ''];
                return row(b, {ref: it.ticket_number || (it.ticket_id ? '#' + it.ticket_id : ''), title: it.subject || '', name: it.ticket_number || it.subject,
                    meta: [rel ? T(rel) : '', it.status]});
            });
        }
        if (g.key === 'cis') {
            const data = arr('cis');
            return holderBadges(g.holder).map((b, i) => {
                const ci = data[i] || {};
                // The class, and where it sits. Sub-grouped, the heading already names the class.
                const where = ci.parent_name ? ci.parent_name + (ci.parent_class_name ? ' (' + ci.parent_class_name + ')' : '') : '';
                return row(b, {rp: ci.object_id, title: null, name: ci.name, sub: ci.class_name || '',
                    meta: data.length > CI_SUBGROUP_AT ? [where] : [ci.class_name, where]});
            });
        }
        if (g.body) return body[g.body].map(b => row(b, {title: null, meta: [b.getAttribute('title') || '']}));
        return holderBadges(g.holder).map(b => row(b, {title: null, meta: [b.getAttribute('title') || '']}));
    }

    // =====================================================================
    // Drawing
    // =====================================================================

    /** May this ticket link another of this kind? Only if the Link to… menu offers it (module on, allowed). */
    function canLink(kind) {
        return !!kind && !!document.querySelector(`#linkAddMenu button[onclick="linkAddChoose('${kind}')"]`);
    }

    function failed(g) {
        return !!(g.source && panel.querySelector(`:scope > .tw-state[data-source="${g.source}"][data-state="error"]`));
    }

    function render() {
        const host = panel && panel.querySelector('#tlgGroups');
        if (!host) return;
        const openMenu = host.querySelector('.tlg-menu[open]')?.dataset.row;
        slotRows = {};
        const body = bodyBadges();
        const closed = shut();
        let any = false, html = '';
        GROUPS.forEach(g => {
            const rows = rowsFor(g, body);
            const err = failed(g);
            if (!rows.length && !err) return;   // empty groups are hidden; Link to… still offers them
            any = true;
            rows.sort((a, b) => Number(a.done) - Number(b.done));   // open work first, otherwise as linked
            const isShut = closed.has(g.key);
            const kind = T('kinds.' + g.key);
            html += `<section class="tlg-group" data-group="${g.key}">
                <div class="tlg-head">
                    <button type="button" class="tlg-toggle" data-toggle="${g.key}" aria-expanded="${!isShut}" aria-controls="tlg-rows-${g.key}">
                        <span class="tlg-caret" aria-hidden="true">${isShut ? '&#9656;' : '&#9662;'}</span>
                        <span class="tlg-name">${esc(T('groups.' + g.key))}</span>
                        <span class="tlg-count">${rows.length}</span>
                    </button>
                    ${canLink(g.link) ? `<button type="button" class="tlg-add" data-link="${g.link}" title="${esc(T('link_title', {kind}))}">+ ${esc(T('link'))}</button>` : ''}
                </div>
                <div class="tlg-rows" id="tlg-rows-${g.key}"${isShut ? ' hidden' : ''}>
                    ${err ? `<div class="tlg-error" role="alert">${esc(T('unavailable'))} <button type="button" data-retry="${g.reload}">${esc(T('retry'))}</button></div>` : ''}
                    ${rowsHtml(g, rows)}
                </div>
            </section>`;
        });
        host.innerHTML = any ? html : `<p class="tlg-empty">${esc(T('empty'))}</p>`;
        // The copied links go in as nodes, so their own handlers and preview badges come with them.
        host.querySelectorAll('[data-slot]').forEach(slot => {
            const r = slotRows[slot.dataset.slot];
            if (r) slot.replaceWith(r.link);
        });
        if (openMenu) host.querySelector(`.tlg-menu[data-row="${openMenu}"]`)?.setAttribute('open', '');
        host.querySelector('.tlg-row.is-selected')?.scrollIntoView({block: 'nearest'});
        const all = panel.querySelector('.tlg-all');
        if (all) all.textContent = T(closed.size && closed.size >= host.querySelectorAll('.tlg-group').length ? 'expand_all' : 'collapse_all');
    }

    let slotRows = {};
    function rowsHtml(g, rows) {
        const sub = g.key === 'cis' && rows.length > CI_SUBGROUP_AT;
        if (g.key === 'cis' && sub) rows.sort((a, b) => a.sub.localeCompare(b.sub));
        let html = '', last = null;
        rows.forEach((r, i) => {
            const id = g.key + '-' + i;
            slotRows[id] = r;
            if (sub && r.sub !== last) { html += `<div class="tlg-subhead">${esc(r.sub || '-')}</div>`; last = r.sub; }
            const actionLabel = T(r.undo ? 'undo' : 'unlink');
            const rpType = r.rp ? PANEL_TYPES[g.key] : '';
            const isSel = rpType && selected && selected.type === rpType && selected.id === r.rp;
            html += `<div class="tlg-row${r.done ? ' is-done' : ''}${isSel ? ' is-selected' : ''}"${rpType ? ` data-tlg-type="${rpType}" data-tlg-id="${r.rp}"` : ''}${isSel ? ' aria-current="true"' : ''}>
                <div class="tlg-main"><span data-slot="${id}"></span>
                    ${r.meta.length ? `<div class="tlg-meta">${r.meta.map(esc).join(' · ')}</div>` : ''}
                    ${r.done ? `<span class="tlg-done">${esc(T('done'))}</span>` : ''}</div>
                ${r.cross ? `<details class="tlg-menu" data-row="${id}">
                    <summary aria-label="${esc(T('actions', {name: r.name}))}">&#8943;</summary>
                    <div class="tlg-menu-pop"><button type="button" data-unlink="${id}" data-group="${g.key}">${esc(actionLabel)}</button></div>
                </details>` : ''}
            </div>`;
        });
        return html;
    }

    function closeMenus(focus) {
        panel?.querySelectorAll('.tlg-menu[open]').forEach(m => {
            m.removeAttribute('open');
            if (focus) m.querySelector('summary')?.focus();
        });
    }

    async function onClick(e) {
        const toggle = e.target.closest('[data-toggle]');
        if (toggle) {
            const key = toggle.dataset.toggle, set = shut();
            if (set.has(key)) set.delete(key); else set.add(key);
            render();
            panel.querySelector(`[data-toggle="${key}"]`)?.focus();
            return;
        }
        const add = e.target.closest('[data-link]');
        if (add) { if (typeof linkAddChoose === 'function') linkAddChoose(add.dataset.link); return; }
        const retry = e.target.closest('[data-retry]');
        if (retry) { const fn = window[retry.dataset.retry]; if (typeof fn === 'function') fn(ticketId); return; }
        const un = e.target.closest('[data-unlink]');
        if (un) {
            const r = slotRows[un.dataset.unlink];
            closeMenus(false);
            if (!r || !r.cross) return;
            // Undoing a consumable asks for a reason in its own dialog: press its cross and let it ask.
            if (r.undo) { pressCross(r.cross); return; }
            const kind = T('kinds.' + un.dataset.group);
            const opts = {title: T('unlink_title', {name: r.name}), message: T('unlink_confirm', {name: r.name, kind}), okLabel: T('unlink'), okClass: 'danger'};
            const ok = typeof window.showConfirm === 'function' ? await window.showConfirm(opts) : window.confirm(opts.message);
            if (ok) pressCross(r.cross, true);
            return;
        }
        // A click outside an open menu closes it.
        if (!e.target.closest('.tlg-menu')) closeMenus(false);
    }

    /**
     * The badge's own cross: the same request the strip has always made.
     *
     * TRAP: most crosses ask first themselves (removeCmdbObject() and others call showConfirm()
     * before their first await); problems, changes and linked tickets do not. The grouped view
     * asks ONE clear question for all of them, so after a yes the handler's own question is
     * answered for it - showConfirm() is swapped for a "yes" only for the length of the click,
     * which runs that call synchronously, and put back at once. Never for a consumable's undo,
     * whose dialog asks for a reason.
     */
    function pressCross(cross, answered) {
        if (!cross || !cross.isConnected) return;
        const real = window.showConfirm;
        if (answered && typeof real === 'function') {
            window.showConfirm = o => { if (o && typeof o.onConfirm === 'function') o.onConfirm({}); return Promise.resolve(true); };
        }
        try { cross.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true})); }
        finally { window.showConfirm = real; }
    }

    // =====================================================================
    // Open here (GH #651)
    // =====================================================================

    /** A plain click on a change, problem or CI opens the panel; any modified click is left to the link. */
    function onOpenHere(e) {
        const link = e.target.closest('.tlg-link');
        const rowEl = link && link.closest('.tlg-row[data-tlg-type]');
        if (!rowEl || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
        if (e.target.closest('.rp-badge, .record-preview-badge')) return;   // the preview badge keeps its own card
        e.preventDefault();
        e.stopPropagation();
        openPanel(rowEl.dataset.tlgType, Number(rowEl.dataset.tlgId), link.getAttribute('href') || '');
    }

    async function openPanel(type, id, href) {
        const side = panel && panel.querySelector('#tlgPanel');
        if (!side || !type || !id) return;
        selected = {type, id, href};
        const mine = ++token, forTicket = ticketId;
        panel.querySelector('.tlg-body')?.classList.add('has-panel');
        side.hidden = false;
        side.innerHTML = `<div class="tlg-panel-head"><h3 id="tlgPanelHeading">${esc(T('panel_loading'))}</h3>
            <button type="button" class="tlg-panel-close" data-close>${esc(T('close'))}</button></div>`;
        render();
        let p = null;
        try {
            const res = await fetch('../api/system/record_preview.php?type=' + encodeURIComponent(type) + '&id=' + encodeURIComponent(id) + '&detail=1');
            const data = await res.json();
            if (data && data.success) p = data.preview;
        } catch (err) { /* shown as unavailable below */ }
        // TRAP: only the latest choice, on the ticket still on screen, may draw (GH #651).
        if (mine !== token || forTicket !== ticketId || !panel || !panel.isConnected) return;
        side.innerHTML = panelHtml(type, p, href);
        side.querySelector('[data-close]')?.focus();
    }

    function panelHtml(type, p, href) {
        const close = `<button type="button" class="tlg-panel-close" data-close>${esc(T('close'))}</button>`;
        if (!p) {
            return `<div class="tlg-panel-head"><h3 id="tlgPanelHeading">${esc(T('panel_title'))}</h3>${close}</div>
                <p class="tlg-panel-empty">${esc(T('panel_unavailable'))}</p>`;
        }
        const fields = (p.fields || []).map(f => `<div class="tlg-kv"><dt>${esc(f.label)}</dt><dd>${esc(f.value)}</dd></div>`).join('');
        const sections = (p.sections || []).map(s => `<section class="tlg-panel-sec"><h4>${esc(s.title)}</h4>
            ${(s.items || []).length ? `<dl>${s.items.map(i => i.label
                ? `<div class="tlg-kv"><dt>${esc(i.label)}</dt><dd>${esc(i.text)}</dd></div>`
                : `<div class="tlg-kv tlg-kv-text"><dd>${esc(i.text)}</dd></div>`).join('')}</dl>` : ''}
            ${s.note ? `<p class="tlg-panel-note">${esc(s.note)}</p>` : ''}</section>`).join('');
        // The full record: the preview's own address, or the badge's.
        const url = p.url ? (/^(?:[a-z][a-z0-9+.-]*:|\/)/i.test(p.url) ? p.url : '../' + p.url) : href;
        return `<div class="tlg-panel-head"><h3 id="tlgPanelHeading">${esc(p.heading || '')}</h3>${close}</div>
            ${fields ? `<dl class="tlg-panel-fields">${fields}</dl>` : ''}${sections}
            ${url ? `<a class="tlg-panel-open" href="${esc(url)}" target="_blank" rel="noopener">${esc(T('open_' + type))}</a>` : ''}`;
    }

    /** Close the panel; with focus, back to the row that opened it. */
    function closePanel(focus) {
        const side = panel && panel.querySelector('#tlgPanel');
        const was = selected;
        selected = null;
        token++;
        if (side) { side.hidden = true; side.innerHTML = ''; }
        panel?.querySelector('.tlg-body')?.classList.remove('has-panel');
        if (was && panel) {
            render();
            if (focus) panel.querySelector(`.tlg-row[data-tlg-type="${was.type}"][data-tlg-id="${was.id}"] .tlg-link`)?.focus();
        }
    }

    function toggleAll() {
        const set = shut();
        const keys = [...panel.querySelectorAll('.tlg-group')].map(s => s.dataset.group);
        if (set.size >= keys.length) set.clear(); else keys.forEach(k => set.add(k));
        render();
    }

    /**
     * GH #654: the same side panel, for the Work tab's "Everything to do" view - one copy of
     * the fetch and the markup, so the two can never drift. Resolves to the panel's HTML.
     */
    async function previewHtml(type, id, href) {
        let p = null;
        try {
            const res = await fetch('../api/system/record_preview.php?type=' + encodeURIComponent(type) + '&id=' + encodeURIComponent(id) + '&detail=1');
            const data = await res.json();
            if (data && data.success) p = data.preview;
        } catch (err) { /* shown as unavailable */ }
        return panelHtml(type, p, href);
    }

    return {mount, render, view, previewHtml};
})();
