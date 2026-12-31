/**
 * The ticket workspace's Work tab, "Everything to do" (GH #654, from @Dr4inder).
 *
 * WHAT: an optional view of the Work tab for whoever picks the ticket up - open tasks,
 * the checklist steps still to do (answerable here), the open problems and changes with
 * what matters about them, the forms still needing input, and everything finished
 * collapsed under Completed work. Conversation stays the default tab.
 *
 * WHO CHOOSES: each analyst, with the Classic / Everything to do switch on the tab (the
 * user preference ticket_workspace_work). Classic - today's Work tab - is the default.
 *
 * HOW: it fetches nothing of its own. The Work tab's loaders still fill their blocks
 * (checklists/ticket_view.js, ticket-forms.js, inbox.js's tasks); in this view those
 * blocks are hidden and drawn again here from the SAME data, and a MutationObserver
 * redraws whenever a loader changes them - after a tick, a form saved, a task changed.
 *
 * TRAP: a checklist step is drawn with the checklist panel's own checklistStepRowHtml(),
 * so ticking it here runs the very handler the classic tab runs (handleStepCheckboxChange,
 * with its data-capture and pass/fail dialogs). Never write a second step renderer.
 *
 * TRAP: tasksForTicket and ticketChecklistsData are top-level `let` in other classic
 * scripts - reachable by name, never on window - so they are read with a typeof guard.
 *
 * TRAP: only RECORDED relationships are shown - a problem's fix comes from change_relations
 * (email.problems[].linked_changes, get_email_detail.php). Nothing is inferred.
 *
 * @wiki Ticket-Workspace-Work-Tab-Developer-Guide
 */
window.TicketWorkTodo = (function () {
    'use strict';

    let panel = null, ticketId = 0, email = null, observer = null, pending = false;
    let selected = null, token = 0;
    const showAll = new Map();      // ticket id -> Set of checklist ids opened with Show all
    const completedOpen = new Map();  // ticket id -> whether Completed work is open

    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
    const T = (key, args) => (typeof t === 'function' ? t('tickets.workspace.work_view.' + key, args) : key);
    const L = (key, args) => (typeof t === 'function' ? t('tickets.workspace.links_view.' + key, args) : key);
    const view = () => ((window.TICKET_WORKSPACE || {}).work_view === 'todo' ? 'todo' : 'classic');
    const yes = v => v == 1 || v === true || v === '1';
    const date = v => (v && window.fmtDate ? window.fmtDate(v) : (v || ''));
    const on = mod => typeof ticketModuleOn !== 'function' || ticketModuleOn(mod);
    const opened = () => { if (!showAll.has(ticketId)) showAll.set(ticketId, new Set()); return showAll.get(ticketId); };
    const tasks = () => { try { return typeof tasksForTicket !== 'undefined' ? (tasksForTicket || []) : []; } catch (e) { return []; } };
    const checklists = () => { try { return typeof ticketChecklistsData !== 'undefined' ? (ticketChecklistsData || []) : []; } catch (e) { return []; } };
    const failed = source => !!(panel && panel.querySelector(`:scope > .tw-state[data-source="${source}"][data-state="error"]`));

    /**
     * Called by displayEmail() after every render, beside TicketLinksGroups.mount().
     * Only the workspace gets the switch; the classic reading pane is never touched.
     */
    function mount(pane, ticket, workspace) {
        observer?.disconnect();
        observer = null;
        panel = workspace ? pane.querySelector('#tw-panel-work') : null;
        if (!panel) return;
        email = ticket;
        ticketId = Number(ticket.ticket_id);
        selected = null;
        token++;
        const bar = document.createElement('div');
        bar.className = 'tlg-bar twd-bar';
        bar.innerHTML = `<span class="tlg-bar-label" id="twdViewLabel">${esc(T('label'))}</span>
            <div class="tlg-seg" role="group" aria-labelledby="twdViewLabel">
                <button type="button" data-view="todo">${esc(T('todo'))}</button>
                <button type="button" data-view="classic">${esc(T('classic'))}</button>
            </div>`;
        panel.prepend(bar);
        const body = document.createElement('div');
        body.className = 'twd-body';
        body.innerHTML = '<div class="twd" id="twdSections"></div><aside class="tlg-panel twd-panel" id="twdPanel" hidden aria-labelledby="twdPanelHeading"></aside>';
        // Before the open-task area, so a task opened in place sits under the list, as in Classic.
        const area = panel.querySelector('#twTaskArea');
        if (area) panel.insertBefore(body, area); else panel.append(body);
        bar.querySelectorAll('[data-view]').forEach(b => b.addEventListener('click', () => choose(b.dataset.view)));
        body.addEventListener('click', onClick);
        body.querySelector('#twdPanel').addEventListener('click', e => { if (e.target.closest('[data-close]')) closePanel(true); });
        body.addEventListener('keydown', e => { if (e.key === 'Escape' && selected) { e.preventDefault(); closePanel(true); } });
        observer = new MutationObserver(muts => {
            // Our own redraws are not news: only the loaders' blocks and their states are.
            if (muts.every(m => m.target.closest && m.target.closest('.twd-body, .twd-bar'))) return;
            schedule();
        });
        observer.observe(panel, {childList: true, subtree: true, attributes: true, attributeFilter: ['hidden', 'data-state']});
        apply();
    }

    /** Switches at once, then saves it as the analyst's own preference; a failed save switches back. */
    async function choose(v) {
        const cfg = window.TICKET_WORKSPACE || (window.TICKET_WORKSPACE = {});
        if (view() === v) return;
        const before = cfg.work_view;
        cfg.work_view = v;
        apply();
        try {
            const res = await fetch('../api/system/set_user_preference.php', {
                method: 'POST', headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({key: 'ticket_workspace_work', value: v})
            });
            const data = await res.json();
            if (!res.ok || !data.success) throw new Error('save');
        } catch (e) {
            cfg.work_view = before;
            apply();
            if (typeof showToast === 'function') showToast(T('save_failed'), 'error');
        }
    }

    function apply() {
        if (!panel) return;
        const todo = view() === 'todo';
        panel.classList.toggle('twd-on', todo);
        panel.querySelectorAll('.twd-bar [data-view]').forEach(b => b.setAttribute('aria-pressed', String(b.dataset.view === view())));
        const body = panel.querySelector('.twd-body');
        if (body) body.hidden = !todo;
        if (!todo) closePanel(false);
        if (todo) render();
    }

    function schedule() {
        if (pending || view() !== 'todo') return;
        pending = true;
        requestAnimationFrame(() => { pending = false; render(); });
    }

    // =====================================================================
    // The sections
    // =====================================================================

    function section(key, title, count, inner, retry) {
        const n = count == null ? '' : ` <span class="tlg-count">${count}</span>`;
        const failedLine = retry ? `<p class="twd-failed">${esc(L('unavailable'))} <button type="button" class="tlg-retry" data-retry="${esc(retry)}">${esc(L('retry'))}</button></p>` : '';
        return `<section class="twd-sec" data-sec="${key}"><h3 class="twd-h">${esc(title)}${n}</h3>${failedLine}${inner}</section>`;
    }

    function render() {
        const host = panel && panel.querySelector('#twdSections');
        if (!host) return;
        const done = [];   // rows for Completed work, gathered as each section is drawn
        let html = '';

        // 0. Service (GH #653) - from the LATEST interruption: one still open takes precedence
        //    over an earlier "restored" (@Dr4inder). Omitted when nothing is recorded.
        const si = email && email.service_interruption;
        const last = si && si.latest;
        if (last && ((last.impact_started || {}).utc || (last.restored || {}).utc)) {
            const dt = v => (v && window.fmtDateTime ? window.fmtDateTime(v) : (v || ''));
            const parts = [];
            if (!(last.restored || {}).utc) {
                parts.push(si.count > 1 ? T('service_down_n', {when: dt(last.impact_started.utc), n: si.count}) : T('service_down', {when: dt(last.impact_started.utc)}));
            } else {
                parts.push(T('service_restored', {when: dt(last.restored.utc)}));
                parts.push((last.technical_done || {}).utc ? T('service_tech_done', {when: dt(last.technical_done.utc)}) : T('service_tech_left'));
            }
            if (si.count > 1 && si.impact_minutes != null && typeof auditMinutes === 'function') parts.push(T('service_total', {time: auditMinutes(si.impact_minutes), n: si.count}));
            const down = !(last.restored || {}).utc;
            html += section('service', T('service'), null,
                `<p class="twd-service${down ? ' is-down' : ''}">${esc(parts.join(' · '))} <button type="button" class="twd-showall" data-time>${esc(T('service_open'))}</button></p>`);
        }

        // 1. Open tasks - a click opens the existing editor in place (its unsaved-change guard included).
        if (on('tasks')) {
            const open = [], closed = [];
            tasks().forEach(tk => (yes(tk.status_is_closed) ? closed : open).push(tk));
            const rows = open.map(tk => row({
                act: `task:${Number(tk.id)}`, href: `../tasks/index.php?task=${Number(tk.id)}`, ref: '#' + tk.id, title: tk.title,
                meta: [tk.status, tk.analyst_name || T('unassigned'),
                       Number(tk.subtasks_total) > 0 ? L('subtasks', {done: tk.subtasks_done, total: tk.subtasks_total}) : '',
                       tk.due_date ? L('due', {when: date(tk.due_date)}) : '']
            })).join('');
            closed.forEach(tk => done.push(row({act: `task:${Number(tk.id)}`, href: `../tasks/index.php?task=${Number(tk.id)}`, ref: '#' + tk.id, title: tk.title, meta: [tk.status], done: true})));
            if (open.length || failed('tasks')) html += section('tasks', T('tasks'), open.length, rows ? `<ul class="twd-list">${rows}</ul>` : '', failed('tasks') ? 'tasks' : '');
        }

        // 2. Checklists - only the mandatory steps still to do, answerable here (the panel's own
        //    step rows); Show all for the rest; a compact line when only optional steps remain.
        const chkFailed = failed('checklists');
        const cards = [];
        checklists().forEach(chk => {
            const items = chk.items || [];
            if (!items.length) return;
            const left = items.filter(it => !yes(it.is_completed));
            const mand = items.filter(it => yes(it.is_mandatory));
            const mandLeft = left.filter(it => yes(it.is_mandatory));
            const optLeft = left.length - mandLeft.length;
            const title = `<div class="twd-chk-head"><span class="twd-chk-title">${esc(chk.title)}</span>`;
            if (!left.length) {
                done.push(`<li class="twd-row is-done"><span class="twd-title">${esc(chk.title)}</span><span class="twd-meta">${esc((items.length === 1 ? T('all_done_one') : T('all_done', {n: items.length})))}</span></li>`);
                return;
            }
            const all = opened().has(Number(chk.id));
            const steps = (all ? items : mandLeft).map(it => (typeof checklistStepRowHtml === 'function' ? checklistStepRowHtml(ticketId, it, false) : `<div>${esc(it.title)}</div>`)).join('');
            const counts = [mandLeft.length ? T('mandatory_left', {n: mandLeft.length, total: mand.length}) : '',
                            optLeft ? (optLeft === 1 ? T('optional_left_one') : T('optional_left', {n: optLeft})) : ''].filter(Boolean).join(' · ');
            const toggle = items.length > mandLeft.length
                ? `<button type="button" class="twd-showall" data-showall="${Number(chk.id)}" aria-expanded="${all}">${esc(all ? T('show_less') : T('show_all'))}</button>` : '';
            cards.push(`<div class="twd-chk">${title}<span class="twd-meta">${esc(counts)}</span>${toggle}</div>${steps}</div>`);
        });
        if (cards.length || chkFailed) html += section('checklists', T('checklists'), null, cards.join(''), chkFailed ? 'checklists' : '');

        // 3. Problems and changes - open ones here, closed ones (with their real outcome) under Completed work.
        const recRows = [];
        if (on('problems')) (email.problems || []).forEach(p => {
            const fixes = (p.linked_changes || []).map(c => `${T('linked_fix')} · CHG-${String(c.id).padStart(4, '0')} ${c.status || ''}`.trim());
            const r = row({
                act: `problem:${Number(p.id)}`, href: `../problem-management/index.php?id=${Number(p.id)}`, ref: p.problem_number || '#' + p.id, title: p.title,
                meta: [p.status, yes(p.is_known_error) && !/known.?error/i.test(p.status || '') ? L('known_error') : '', p.priority, p.assigned_name].concat(fixes),
                done: yes(p.status_is_closed)
            });
            (yes(p.status_is_closed) ? done : recRows).push(r);
        });
        if (on('changes')) (email.changes || []).forEach(c => {
            const risk = c.risk_level ? (c.risk_score != null ? L('risk_score', {level: c.risk_level, score: c.risk_score}) : L('risk', {level: c.risk_level})) : T('not_assessed');
            const r = row({
                act: `change:${Number(c.id)}`, href: `../change-management/index.php?id=${Number(c.id)}`, ref: 'CHG-' + String(c.id).padStart(4, '0'), title: c.title,
                meta: [c.status, c.type_name, yes(c.status_is_closed) ? '' : risk, c.assigned_name], done: yes(c.status_is_closed)
            });
            (yes(c.status_is_closed) ? done : recRows).push(r);
        });
        if (recRows.length) html += section('records', T('records'), recRows.length, `<ul class="twd-list">${recRows.join('')}</ul>`);

        // 4. Forms still needing input - Resume a draft, Fill in one not started; submitted ones are done.
        const forms = typeof window.getTicketFormsList === 'function' ? (window.getTicketFormsList(ticketId) || []) : [];
        const formRows = [];
        forms.forEach(f => {
            if (f.submission_id) {
                done.push(row({act: `review:${Number(f.id)}`, title: f.title, meta: [T('form_submitted')], done: true, button: f.may_read ? T('review') : ''}));
                return;
            }
            const canFill = f.may_fill && f.form_exists;
            formRows.push(row({act: `fill:${Number(f.id)}`, title: f.title, meta: [f.has_draft ? T('form_draft', {name: f.draft_by || '?'}) : T('form_not_started')],
                               button: canFill ? (f.has_draft ? T('resume') : T('fill')) : ''}));
        });
        if (formRows.length) html += section('forms', T('forms'), formRows.length, `<ul class="twd-list">${formRows.join('')}</ul>`);

        if (!html) html = `<p class="twd-nothing">${esc(T('nothing'))}</p>`;

        // 5. Completed work - one collapsed section.
        if (done.length) {
            const isOpen = !!completedOpen.get(ticketId);
            html += `<details class="twd-sec twd-done" data-sec="completed"${isOpen ? ' open' : ''}><summary class="twd-h">${esc(T('completed'))} <span class="tlg-count">${done.length}</span></summary><ul class="twd-list">${done.join('')}</ul></details>`;
        }
        host.innerHTML = html;
        host.querySelector('details.twd-done')?.addEventListener('toggle', e => completedOpen.set(ticketId, e.target.open));
        if (selected) host.querySelector(`[data-act="${selected.type}:${selected.id}"]`)?.closest('.twd-row')?.classList.add('is-selected');
    }

    /** One row: a real link (Ctrl/middle-click opens a new tab), what matters about it, an action button. */
    function row(o) {
        const meta = (o.meta || []).filter(Boolean).map(esc).join(' · ');
        const title = esc(o.title || '');
        const ref = o.ref ? `<span class="twd-ref">${esc(o.ref)}</span> ` : '';
        const link = o.href
            ? `<a class="twd-link" href="${esc(o.href)}" target="_blank" rel="noopener" data-act="${esc(o.act)}">${ref}${title}</a>`
            : `<span class="twd-title">${ref}${title}</span>`;
        const btn = o.button ? `<button type="button" class="btn btn-secondary btn-sm" data-act="${esc(o.act)}">${esc(o.button)}</button>` : '';
        return `<li class="twd-row${o.done ? ' is-done' : ''}">${link}${meta ? `<span class="twd-meta">${meta}</span>` : ''}${btn}</li>`;
    }

    // =====================================================================
    // Acting on a row
    // =====================================================================

    function onClick(e) {
        const retry = e.target.closest('[data-retry]');
        if (retry) {
            if (retry.dataset.retry === 'tasks' && typeof loadTicketTasks === 'function') loadTicketTasks(ticketId);
            if (retry.dataset.retry === 'checklists' && typeof loadTicketChecklists === 'function') loadTicketChecklists(ticketId);
            return;
        }
        if (e.target.closest('[data-time]')) { window.TicketWorkspace?.activate('time', true); return; }   // GH #653
        const all = e.target.closest('[data-showall]');
        if (all) {
            const id = Number(all.dataset.showall), set = opened();
            if (set.has(id)) set.delete(id); else set.add(id);
            render();
            return;
        }
        const el = e.target.closest('[data-act]');
        if (!el || !panel.querySelector('#twdSections').contains(el)) return;
        // A modified click on a link keeps the link's own new-tab behaviour.
        if (el.tagName === 'A' && (e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey)) return;
        const [kind, rawId] = String(el.dataset.act).split(':');
        const id = Number(rawId);
        if (kind === 'task') { e.preventDefault(); if (typeof openTicketTaskInPlace === 'function') openTicketTaskInPlace(ticketId, id); return; }
        if (kind === 'problem' || kind === 'change') { e.preventDefault(); openPanel(kind, id, el.getAttribute('href') || ''); return; }
        // Forms: press the classic card's own buttons, so the fill dialog is the one it has always been.
        if (kind === 'fill') { panel.querySelector(`#twTicketForms [data-fill="${id}"]`)?.click(); return; }
        if (kind === 'review') { if (typeof window.openFormsFromContext === 'function') window.openFormsFromContext(ticketId); }
    }

    /** A change or problem beside the list - the Links tab's own panel (GH #651), not a copy. */
    async function openPanel(type, id, href) {
        const side = panel && panel.querySelector('#twdPanel');
        if (!side || !window.TicketLinksGroups?.previewHtml) { if (href) window.open(href, '_blank', 'noopener'); return; }
        selected = {type, id};
        const mine = ++token, forTicket = ticketId;
        panel.querySelector('.twd-body')?.classList.add('has-panel');
        side.hidden = false;
        side.innerHTML = `<div class="tlg-panel-head"><h3 id="twdPanelHeading">${esc(L('panel_loading'))}</h3>
            <button type="button" class="tlg-panel-close" data-close>${esc(L('close'))}</button></div>`;
        render();
        const html = await window.TicketLinksGroups.previewHtml(type, id, href);
        // Only the latest choice, on the ticket still on screen, may draw.
        if (mine !== token || forTicket !== ticketId || !panel || !panel.isConnected) return;
        side.innerHTML = html;
        // TRAP: the Links tab's panel uses the id tlgPanelHeading and can be open at the same
        // time - this panel's heading gets its own id, or aria-labelledby names the wrong one.
        side.querySelector('#tlgPanelHeading')?.setAttribute('id', 'twdPanelHeading');
        side.querySelector('[data-close]')?.focus();
    }

    function closePanel(focus) {
        const side = panel && panel.querySelector('#twdPanel');
        const was = selected;
        selected = null;
        token++;
        if (side) { side.hidden = true; side.innerHTML = ''; }
        panel?.querySelector('.twd-body')?.classList.remove('has-panel');
        if (was && panel) {
            render();
            if (focus) panel.querySelector(`.twd-link[data-act="${was.type}:${was.id}"]`)?.focus();
        }
    }

    /** Redraw from the ticket data, e.g. after Time and SLA recorded a service time (GH #653). */
    function refresh() { schedule(); }

    return {mount, render, view, refresh};
})();
