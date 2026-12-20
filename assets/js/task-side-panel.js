/**
 * Work on a task without leaving the page (GH #556) - one shared side panel.
 *
 *   TaskSidePanel.open(taskId, { onChanged, onClosed })
 *   TaskSidePanel.attach(containerEl, { onChanged, onClosed })
 *
 * Opens the REAL Tasks editor - tasks/embedded.php?host=tasks, the same frame the
 * Tasks views' "full task" panel (GH #219) and a ticket's Work tab use - in a panel
 * on the right of whatever page you are on: a Starters & leavers case, a project,
 * a change, a ticket. Subtasks, the checklist, evidence, comments, status and
 * Complete are all the task's own, saved through the Tasks endpoints with the Tasks
 * permissions (read only for somebody who cannot edit). Nothing here writes.
 *
 * attach() makes every ordinary link to a task inside the container
 * (tasks/?task=N or tasks/index.php?task=N) open in the panel instead of leaving the
 * page; Ctrl/Cmd/Shift/middle-click still open a new tab, and "Open in Tasks" is in
 * the panel's header - agreed with the requester: always in place, with the link.
 *
 * onChanged(taskId) runs (debounced) each time the editor saves, so the page can
 * re-read its own progress - "3/7" moves without a reload. onClosed(taskId, changed)
 * runs when the panel closes. Full screen on a phone (assets/css/task-side-panel.css).
 *
 * TRAP: closing ASKS THE FRAME FIRST (freeitsm:task-embed:leave, answered by
 * assets/js/task-embed-bridge.js) - it flushes a pending save, waits for writes in
 * flight and asks to Discard anything unsaved - so Escape, the overlay or Close
 * never throw work away. No answer in 15 seconds (a frame that never loaded) counts
 * as yes, so a broken frame cannot trap the panel open.
 *
 * TRAP: every message is checked to come from OUR frame on OUR origin.
 *
 * @wiki Task-Work-In-Place-Developer-Guide
 */
window.TaskSidePanel = (function () {
    'use strict';

    // The app's base URL, from this script's own address: .../assets/js/task-side-panel.js
    const script = document.currentScript;
    const BASE = script ? script.src.replace(/assets\/js\/task-side-panel\.js.*$/, '') : '/';
    const TASK_LINK = /(?:^|\/)tasks\/(?:index\.php)?\?(?:.*&)?task=(\d+)/;

    const ICON_LAUNCH = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><polyline points="15 3 21 3 21 9"></polyline><line x1="10" y1="14" x2="21" y2="3"></line><path d="M21 14v5a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5"></path></svg>';
    const ICON_CLOSE = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>';

    let taskId = null;
    let opts = {};
    let changed = false;
    let ready = false;
    let readyTimer = null;
    let changeTimer = null;
    let leaveSeq = 0;
    const waiters = {};
    let wired = false;

    const T = (k, p) => (window.t ? window.t('common.task_panel.' + k, p) : k);
    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const tasksUrl = id => BASE + 'tasks/?task=' + encodeURIComponent(id);

    /** The panel and its overlay, added to the page once. */
    function markup() {
        if (document.getElementById('tspPanel')) return;
        document.body.insertAdjacentHTML('beforeend',
            '<div class="tsp-overlay" id="tspOverlay"></div>'
            + '<aside class="tsp-panel" id="tspPanel" role="dialog" aria-modal="true" aria-labelledby="tspTitle" hidden>'
            + '<div class="tsp-head"><h2 id="tspTitle">' + esc(T('title')) + '</h2>'
            + '<a class="tsp-btn" id="tspOpen" href="#" target="_blank" rel="noopener">' + ICON_LAUNCH + '<span>' + esc(T('open_in_tasks')) + '</span></a>'
            + '<button type="button" class="tsp-btn tsp-close" id="tspClose" aria-label="' + esc(T('close')) + '" title="' + esc(T('close')) + '">' + ICON_CLOSE + '</button></div>'
            + '<div class="tsp-body" id="tspBody"></div></aside>');
        document.getElementById('tspOverlay').addEventListener('click', close);
        document.getElementById('tspClose').addEventListener('click', close);
    }

    function wire() {
        if (wired) return;
        wired = true;
        document.addEventListener('keydown', e => { if (e.key === 'Escape' && taskId !== null) close(); });
        window.addEventListener('message', e => {
            const frame = document.getElementById('tspFrame');
            const m = e.data;
            if (!frame || e.source !== frame.contentWindow || e.origin !== location.origin || !m) return;
            if (m.type === 'freeitsm:task-embed:leave-result' && waiters[m.requestId]) {
                waiters[m.requestId](!!m.canLeave);
                delete waiters[m.requestId];
                return;
            }
            if (m.type !== 'freeitsm:task-embed') return;
            if (m.event === 'ready') { ready = true; clearTimeout(readyTimer); }
            if (m.event === 'changed') {
                changed = true;
                clearTimeout(changeTimer);
                const id = taskId;
                changeTimer = setTimeout(() => { if (typeof opts.onChanged === 'function') opts.onChanged(id); }, 400);
            }
            if (m.event === 'closed') finish();   // the editor's own Close has already asked
        });
    }

    /** Opens the panel on a task. Another task already open is asked to close first. */
    async function open(id, o) {
        id = parseInt(id, 10);
        if (!id) return;
        markup();
        wire();
        if (taskId !== null && !(await mayLeave())) return;
        if (taskId !== null) finish(true);
        taskId = id;
        opts = o || {};
        changed = false;
        ready = false;
        document.getElementById('tspOpen').href = tasksUrl(id);
        document.getElementById('tspBody').innerHTML = '<iframe class="tsp-frame" id="tspFrame" title="' + esc(T('title')) + '" src="'
            + esc(BASE + 'tasks/embedded.php?host=tasks&task=' + id) + '"></iframe>';
        const panel = document.getElementById('tspPanel');
        panel.hidden = false;
        requestAnimationFrame(() => { panel.classList.add('open'); document.getElementById('tspOverlay').classList.add('open'); });
        document.documentElement.classList.add('tsp-lock');
        // A frame that never says it is ready (no access to the task, Tasks switched
        // off, an error page): say so, with the way to Tasks, instead of a blank panel.
        clearTimeout(readyTimer);
        readyTimer = setTimeout(() => {
            if (ready || taskId !== id) return;
            document.getElementById('tspBody').insertAdjacentHTML('afterbegin',
                '<p class="tsp-note" role="alert">' + esc(T('not_loaded')) + ' <a href="' + esc(tasksUrl(id)) + '">' + esc(T('open_in_tasks')) + '</a></p>');
        }, 10000);
    }

    /** Ask the editor whether it may close: it saves what is pending and asks about anything unsaved. */
    function mayLeave() {
        const frame = document.getElementById('tspFrame');
        if (!frame || !frame.contentWindow || !ready) return Promise.resolve(true);
        const requestId = 'tsp' + (++leaveSeq);
        return new Promise(resolve => {
            waiters[requestId] = resolve;
            frame.contentWindow.postMessage({ type: 'freeitsm:task-embed:leave', requestId }, location.origin);
            setTimeout(() => { if (waiters[requestId]) { delete waiters[requestId]; resolve(true); } }, 15000);
        });
    }

    /** Close, after asking the editor. */
    async function close() {
        if (taskId === null) return;
        if (!(await mayLeave())) return;
        finish();
    }

    /** Hides the panel and empties the frame; tells the page (unless another task is about to open). */
    function finish(quiet) {
        const panel = document.getElementById('tspPanel');
        if (!panel) return;
        panel.classList.remove('open');
        document.getElementById('tspOverlay').classList.remove('open');
        document.documentElement.classList.remove('tsp-lock');
        panel.hidden = true;
        document.getElementById('tspBody').innerHTML = '';
        clearTimeout(readyTimer); clearTimeout(changeTimer);
        const id = taskId, was = changed, o = opts;
        taskId = null; opts = {}; changed = false;
        if (!quiet && id !== null && typeof o.onClosed === 'function') o.onClosed(id, was);
    }

    /**
     * Every ordinary link to a task inside the container opens in the panel. A
     * modified or middle click is left alone (a new tab is a deliberate choice).
     */
    function attach(container, o) {
        if (!container || container.dataset.tspAttached) return;
        container.dataset.tspAttached = '1';
        container.addEventListener('click', e => {
            if (e.defaultPrevented || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
            const a = e.target.closest('a[href]');
            if (!a || !container.contains(a)) return;
            const m = TASK_LINK.exec(a.getAttribute('href') || '');
            if (!m) return;
            e.preventDefault();
            open(m[1], typeof o === 'function' ? o() : o);
        });
    }

    return { open, close, attach, isOpen: () => taskId !== null };
})();
