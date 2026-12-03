/**
 * Process Mapper – flowchart editor
 *
 * Features:
 *   - Dot-grid canvas with snap-to-grid (20px)
 *   - User-definable step types (from process_step_types) — each carries a
 *     name, shape and default colour; managed in Process Mapper → Settings
 *   - Drag to move steps; snap on drop
 *   - Ctrl+click or rubber-band to multi-select; arrow keys to nudge
 *   - Edge handles for drawing connectors; connectors have optional text
 *   - Slide-in detail panel on step click
 *   - Full CRUD via JSON API
 */
const PM = (() => {
    const GRID = 20;
    /** Rounds a coordinate to the nearest 20px grid line. */
    const snap = v => Math.round(v / GRID) * GRID;

    // Type registry helpers. Lookup by slug — the step.type string IS the slug
    // the user configured in Settings. Falls back to 'rounded' geometry / a
    // neutral blue if a step's type slug no longer matches any configured
    // type (e.g. a custom type was deleted while a diagram still referenced it).
    const FALLBACK_SHAPE = 'rounded';
    const FALLBACK_COLOR = '#0078d4';
    /** The configured step type for a slug, or null when no such type exists any more. */
    function getType(slug) {
        return (window.STEP_TYPES_BY_SLUG || {})[slug] || null;
    }
    /** The shape for a step type slug, falling back to rounded when the type has gone. */
    function shapeForSlug(slug) {
        const t = getType(slug);
        return t ? t.shape : FALLBACK_SHAPE;
    }

    // ---- state ----
    let processes = [];
    let currentProcessId = null;
    let steps = [];          // { id, tempId, type, label, description, x, y, width, height, color, el }
    let connectors = [];     // { id, tempId, fromId, toId, label }
    let groups = [];         // { id, tempId, label, color, x, y, width, height, el } — visual underlay only
    let lanes = [];          // { id, tempId, label, color, color2, display_order, height, el, headerEl, _bandTop }
    let selectedStepIds = new Set();
    let selectedConnectorId = null;
    let selectedGroupId = null;
    let selectedLaneId = null;
    let groupDragging = null;  // { id, mode: 'move'|'resize', offsetX, offsetY, startW, startH }
    let laneDragging  = null;  // { id, mode: 'reorder'|'resize', startMouseY, startHeight }
    const LANE_WIDTH = 4000;
    let nextTempId = -1;
    let dirty = false;

    // ---- autosave state ----
    let autosaveOn = false;
    let autosaveTimer = null;
    let saveInFlight = false;
    const AUTOSAVE_DEBOUNCE_MS = 2000;
    const MIN_SAVING_VISIBLE_MS = 400;  // keep "Saving…" on screen long enough to be noticed
    const AUTOSAVE_PREF_KEY = 'process_mapper_autosave';

    // ---- drag state ----
    let dragging = null;        // { stepId, offsetX, offsetY, startPositions }
    let connectDrag = null;     // { fromStepId, side, startX, startY }
    let rubberBand = null;      // { startX, startY, el }
    let connectMode = false;
    let ctxTargetStep = null;   // step the right-click "Create new" menu acts on

    // ---- click-to-connect mode (from the right-click "Connect to…" item) ----
    // While `clickConnectFromId` is set, the next mousedown on a step pairs
    // them up as a connector and exits the mode. Esc or a click on empty
    // canvas cancels. Mutually exclusive with the edge-handle drag flow.
    let clickConnectFromId = null;

    // ---- formatting clipboard (copy formatting / apply formatting) ----
    // `copiedFormat` is null until the user runs "Copy formatting" on a step.
    // After that, the right-click menu reveals "Apply formatting" which
    // applies the stashed colour + gradient to the right-clicked step.
    let copiedFormat = null;    // { color, color2 } | null

    // ---- step clipboard (Cut / Copy / Paste) ----
    // `mode === 'cut'` visually marks the source via .pm-step.is-cut and the
    // source is removed only on paste (and the clipboard cleared); `'copy'`
    // can be pasted repeatedly. Esc unfades a cut step and clears the clipboard.
    let stepClipboard = null;   // { mode: 'cut'|'copy', data, sourceId|null }

    // ---- annotations (sticky notes) ----
    let annotations = [];        // { id, tempId, text, color, color2, x, y, width, height, el }
    let selectedAnnotationId = null;
    let annotationDragging = null;  // { id, mode: 'move'|'resize', startMouseX/Y, startX/Y/W/H }

    // Screen-space coords of the last right-click on a step, captured by
    // onStepContextMenu. Used by Paste to drop the new step near the cursor
    // rather than near the step itself.
    let ctxRightClickPos = { x: 0, y: 0 };

    // ---- DOM refs ----
    let canvas, svg, detailPanel, processList, canvasEmpty;

    // =========================================================
    //  Initialisation
    // =========================================================
    function init() {
        canvas      = document.getElementById('pmCanvas');
        svg         = document.getElementById('connectorsSvg');
        detailPanel = document.getElementById('detailPanel');
        processList = document.getElementById('processList');
        canvasEmpty = document.getElementById('canvasEmpty');
        if (window.HoverPreview) HoverPreview.attach(processList, { item: '.pm-process-open', render: renderProcessPreview });
        bindProcessListKeys();

        addArrowheadDef();
        bindCanvasEvents();
        bindToolbar();
        bindContextMenu();
        // Load the sidebar list, then honour ?id=N in the URL by opening
        // that process — gives bookmarkable / shareable deep-links into a
        // specific diagram. Browser back/forward navigation is wired below.
        loadProcesses().then(openInitialFromUrl);
        loadAutosavePreference();
        loadSidebarModePreference();
        window.addEventListener('popstate', onPopState);
    }

    // Per-analyst left-panel preference. 'always' (default) pins the sidebar
    // open at 260px; 'hover' collapses it to a thin hot-zone that expands on
    // cursor approach (CSS does the actual sliding via .sidebar-hover on the
    // layout container). Set via Process Mapper → Settings → Left panel.
    const SIDEBAR_MODE_KEY = 'process_mapper_sidebar_mode';
    /** Loads the analyst's left-panel preference ('always' or 'hover') and applies it. */
    async function loadSidebarModePreference() {
        try {
            const r = await fetch('../api/system/get_user_preference.php?key=' + encodeURIComponent(SIDEBAR_MODE_KEY), { credentials: 'same-origin' });
            const d = await r.json();
            const mode = (d.success && d.value === 'hover') ? 'hover' : 'always';
            applySidebarMode(mode);
        } catch (e) {
            applySidebarMode('always');
        }
    }
    /** Switches the layout between a pinned sidebar and the hover-to-expand one. */
    function applySidebarMode(mode) {
        const layout = document.querySelector('.pm-layout');
        if (!layout) return;
        layout.classList.toggle('sidebar-hover', mode === 'hover');
    }

    // =========================================================
    //  URL sync — deep-linking + back/forward navigation
    // =========================================================
    //
    // Selecting a process from the sidebar updates the URL to ?id=N so the
    // address bar reflects the current diagram (bookmark- / share-friendly).
    // Browser back / forward navigates between previously-opened processes.

    // Write the URL to match the currently-open process. Uses pushState when
    // the URL actually changes (so each user-driven open is a separate
    // history entry); same-URL calls are a no-op (so popstate handlers don't
    // accidentally double-push).
    function syncUrl(id) {
        const url = new URL(window.location.href);
        if (id == null) url.searchParams.delete('id');
        else            url.searchParams.set('id', String(id));
        const next = url.toString();
        if (next !== window.location.href) {
            history.pushState({ pmId: id }, '', next);
        }
    }

    /** Opens the process named by ?id= in the address bar, if it is in the list, without pushing another history entry. */
    function openInitialFromUrl() {
        const id = parseInt(new URLSearchParams(window.location.search).get('id'), 10);
        if (id && processes.some(p => p.id == id)) {
            // Don't push another history entry — the URL is already what
            // we want; just load the diagram into the canvas.
            openProcess(id, false, /* fromHistory */ true);
        }
    }

    // Back/forward fires popstate with a URL the user navigated to. Reload
    // whichever process that URL points at — and clear the canvas if the
    // URL no longer carries an ?id.
    function onPopState() {
        const id = parseInt(new URLSearchParams(window.location.search).get('id'), 10);
        if (id && id != currentProcessId && processes.some(p => p.id == id)) {
            openProcess(id, false, true);
        } else if (!id && currentProcessId != null) {
            currentProcessId = null;
            clearCanvas();
            canvasEmpty.style.display = '';
            renderProcessList();
            updateTitle();
            closeDetail();
        }
    }

    // =========================================================
    //  Autosave: dirty tracking, debounced save, status line
    // =========================================================

    // Single entry-point for "something changed" — replaces the dozen scattered
    // `dirty = true;` writes so we can hook status updates and the debounce
    // timer in one place.
    function markDirty() {
        dirty = true;
        if (!currentProcessId) return;
        setStatus('unsaved');
        if (autosaveOn) scheduleAutosave();
    }

    /** Restarts the 2-second autosave timer; when it fires mid-drag it waits for the next tick rather than reloading the canvas under the drag. */
    function scheduleAutosave() {
        clearTimeout(autosaveTimer);
        autosaveTimer = setTimeout(() => {
            if (!autosaveOn || !dirty || !currentProcessId || saveInFlight) return;
            // Don't save during an active drag — save() reloads the canvas via
            // openProcess(), which would destroy the in-progress drag element
            // and snap the user's work back to the last-committed state.
            // Reschedule so the next tick re-checks after the drag ends.
            if (dragging || groupDragging || laneDragging || connectDrag || rubberBand) {
                scheduleAutosave();
                return;
            }
            save(true);
        }, AUTOSAVE_DEBOUNCE_MS);
    }

    // Status states: 'idle' | 'unsaved' | 'saving' | 'saved' | 'failed' | 'off'
    function setStatus(state) {
        const el = document.getElementById('pmStatus');
        if (!el) return;
        // i18n keys live in lang/{locale}/process-mapper.php under the 'autosave.*' namespace.
        // common.unsaved_changes is shared with other modules so it lives in common.
        const states = {
            idle:    { html: '', cls: '' },
            unsaved: { html: autosaveOn ? t('process-mapper.autosave.unsaved') : t('common.unsaved_changes'), cls: 'pm-status-unsaved' },
            saving:  { html: '<span class="pm-status-spinner"></span> ' + t('process-mapper.autosave.saving'), cls: 'pm-status-saving' },
            saved:   { html: '<span class="pm-status-tick">✓</span> ' + t('process-mapper.autosave.saved'), cls: 'pm-status-saved' },
            failed:  { html: '<span class="pm-status-warn">⚠</span> ' + t('process-mapper.autosave.failed') + ' <a href="#" id="pmRetrySave">' + t('process-mapper.autosave.retry') + '</a>', cls: 'pm-status-failed' },
            off:     { html: t('process-mapper.autosave.off'), cls: 'pm-status-off' },
        };
        const s = states[state] || states.idle;
        el.className = 'pm-status ' + s.cls;
        el.innerHTML = s.html;
        if (state === 'failed') {
            const retry = document.getElementById('pmRetrySave');
            if (retry) retry.onclick = (e) => { e.preventDefault(); save(autosaveOn); };
        }
    }

    /** Loads the analyst's autosave on/off preference and applies it without saving it back. */
    async function loadAutosavePreference() {
        try {
            const r = await fetch('../api/system/get_user_preference.php?key=' + encodeURIComponent(AUTOSAVE_PREF_KEY), { credentials: 'same-origin' });
            const d = await r.json();
            const on = d.success && d.value === '1';
            applyAutosaveState(on, false);
        } catch (e) {
            applyAutosaveState(false, false);
        }
    }

    /** Sets autosave on or off, ticks the toggle, updates the status line and, when persist is true, saves the preference. */
    function applyAutosaveState(on, persist) {
        autosaveOn = !!on;
        const cb = document.getElementById('pmAutosaveToggle');
        if (cb) cb.checked = autosaveOn;
        // Initial status reflects the toggle plus current dirtiness.
        if (!currentProcessId) {
            setStatus('idle');
        } else if (dirty) {
            setStatus('unsaved');
            if (autosaveOn) scheduleAutosave();
        } else {
            setStatus(autosaveOn ? 'saved' : 'off');
        }
        if (persist) {
            fetch('../api/system/set_user_preference.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ key: AUTOSAVE_PREF_KEY, value: autosaveOn ? '1' : '0' })
            }).catch(() => {});
        }
    }

    /** The autosave toggle's handler - applies and saves the choice, and saves pending edits straight away when turned on. */
    function toggleAutosave(on) {
        clearTimeout(autosaveTimer);
        applyAutosaveState(on, true);
        // If we just turned autosave ON and there are pending edits, fire one.
        if (autosaveOn && dirty && currentProcessId) scheduleAutosave();
    }

    /** Adds the SVG arrowhead markers (normal and selected) used by connector lines. */
    function addArrowheadDef() {
        const defs = document.createElementNS('http://www.w3.org/2000/svg', 'defs');
        defs.innerHTML = `<marker id="arrowhead" markerWidth="10" markerHeight="7" refX="10" refY="3.5" orient="auto">
            <polygon points="0 0, 10 3.5, 0 7" fill="#666"/>
        </marker>
        <marker id="arrowhead-sel" markerWidth="10" markerHeight="7" refX="10" refY="3.5" orient="auto">
            <polygon points="0 0, 10 3.5, 0 7" fill="#0078d4"/>
        </marker>`;
        svg.appendChild(defs);
    }

    // =========================================================
    //  Process list (sidebar)
    // =========================================================
    async function loadProcesses() {
        try {
            const r = await fetch(API_BASE + 'list.php');
            const d = await r.json();
            if (d.success) {
                processes = d.data;
                renderProcessList();
                updateTitle();
            }
        } catch (e) { console.error(e); }
    }

    /** Draws the sidebar's process list, optionally filtered by title, with each row's date and delete button. */
    function renderProcessList(filter = '') {
        const fl = filter.toLowerCase();
        const filtered = fl ? processes.filter(p => p.title.toLowerCase().includes(fl)) : processes;
        if (!filtered.length) {
            processList.innerHTML = '<div class="pm-empty">' + esc(t('process-mapper.sidebar.no_match')) + '</div>';
            return;
        }
        // Opening is a real <button> (#202): Tab reaches it, Enter and Space
        // work, and a screen reader reads its whole text - the FULL title,
        // even where CSS cuts it off on screen. Delete is a sibling, not a
        // child: everything inside a button is presentational, so a Delete
        // nested in one would be invisible to assistive technology.
        // Tab moves row to row (Ed's call - a single Tab stop for the whole
        // list closed the Show on hover sidebar on the next press), and the
        // arrows do too (bindProcessListKeys). The x buttons are out of the
        // Tab order so it is one stop a row, not two, but still clickable and
        // announced; the Delete key on a row does the same job.
        processList.innerHTML = filtered.map(p => {
            const isActive = p.id == currentProcessId;
            const date = p.updated_datetime ? fmtDate(p.updated_datetime) : '';
            return `<div class="pm-process-item${isActive ? ' active' : ''}" data-id="${p.id}">
                <button type="button" class="pm-process-open" data-id="${p.id}" aria-keyshortcuts="Delete"${isActive ? ' aria-current="true"' : ''} onclick="PM.openProcess(${p.id})">
                    <span class="pm-process-name">${esc(p.title)}</span>
                    <span class="pm-process-date">${date}</span>
                </button>
                <button type="button" class="pm-process-delete" tabindex="-1" onclick="PM.deleteProcess(${p.id})" title="${esc(t('common.delete'))}" aria-label="${esc(t('common.delete'))}">&times;</button>
            </div>`;
        }).join('');
    }

    // ---- Keyboard route to the process list (#202) ----
    // "/" from anywhere on the page goes to Search processes - the same key
    // GitHub, Gmail and YouTube use - and so does Alt+Shift+O (Ed's choice),
    // which also works from inside a text box. Tab is no route: how many stops lie
    // before the list depends on the module rail and on where focus was.
    // From the search box Down goes into the list, Up/Down/Home/End move in
    // it, Enter opens, Esc goes back to wherever you were before "/".
    let focusBeforeSlash = null;

    /** True while one of the page's dialogs (new process, export, a confirm) is open. */
    function dialogOpen() {
        if ([...document.querySelectorAll('.pm-modal-overlay')].some(m => m.style.display && m.style.display !== 'none')) return true;
        // TRAP: .active - confirm.js keeps its overlay in the page once shown
        // and only hides it, so its mere presence means nothing.
        return !!document.querySelector('.fitsm-confirm-overlay.active');
    }

    /** True while the analyst is typing somewhere, or a dialog is open - when "/" must stay a plain character. */
    function slashShouldType(e) {
        const el = e.target;
        if (el && (el.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(el.tagName))) return true;
        return dialogOpen();
    }

    /** Focuses Search processes, opening the sidebar in Show on hover mode until focus leaves it. */
    function focusProcessSearch() {
        const sidebar = document.getElementById('pmSidebar');
        const search = document.getElementById('processSearch');
        if (!sidebar || !search) return;
        focusBeforeSlash = document.activeElement && document.activeElement !== document.body ? document.activeElement : null;
        sidebar.classList.add('pm-sidebar-kbd');
        search.focus();
        search.select();
    }

    /** Leaves the list: back to where "/" was pressed, or nowhere. */
    function leaveProcessList() {
        if (window.HoverPreview) HoverPreview.hide();
        const back = focusBeforeSlash;
        focusBeforeSlash = null;
        if (back && back.isConnected) back.focus();
        else document.activeElement && document.activeElement.blur();
    }

    /** Wires "/" and the arrow keys for the sidebar. */
    function bindProcessListKeys() {
        const sidebar = document.getElementById('pmSidebar');
        const search = document.getElementById('processSearch');
        if (!sidebar || !search) return;

        document.addEventListener('keydown', e => {
            // TRAP: e.code, not e.key - on a Mac Option+Shift+O types "Ø", so
            // e.key is never 'O' there.
            const altShiftO = e.altKey && e.shiftKey && !e.ctrlKey && !e.metaKey && e.code === 'KeyO';
            const slash = e.key === '/' && !e.ctrlKey && !e.metaKey && !e.altKey && !slashShouldType(e);
            if (!slash && !(altShiftO && !dialogOpen())) return;
            e.preventDefault();
            focusProcessSearch();
        });

        sidebar.addEventListener('keydown', e => {
            const rows = [...processList.querySelectorAll('.pm-process-open')];
            const at = rows.indexOf(document.activeElement);
            const inSearch = e.target === search;
            if (e.key === 'Escape' && (inSearch || at >= 0)) {
                e.preventDefault();
                leaveProcessList();
                return;
            }
            if (!rows.length || (!inSearch && at < 0)) return;
            if (e.key === 'Delete' && at >= 0) {
                e.preventDefault();
                deleteProcess(parseInt(rows[at].dataset.id, 10));
                return;
            }
            let next = null;
            if (e.key === 'ArrowDown') next = inSearch ? 0 : Math.min(at + 1, rows.length - 1);
            else if (e.key === 'ArrowUp' && !inSearch) next = at - 1;   // above the first row is the search box
            else if (e.key === 'Home' && !inSearch) next = 0;
            else if (e.key === 'End' && !inSearch) next = rows.length - 1;
            else if (e.key === 'Enter' && inSearch) next = 0;           // Enter in search moves to the first match
            if (next === null) return;
            e.preventDefault();
            if (next < 0) { search.focus(); return; }
            rows[next].focus();
            rows[next].scrollIntoView({ block: 'nearest' });
        });

        // The keyboard-opened sidebar closes again once focus leaves it.
        sidebar.addEventListener('focusout', e => {
            if (!sidebar.contains(e.relatedTarget)) sidebar.classList.remove('pm-sidebar-kbd');
        });
    }

    /** The hover preview card for a sidebar row: full name, description, counts, who made it and when (#202). */
    function renderProcessPreview(item) {
        const p = processes.find(x => x.id == item.dataset.id);
        if (!p) return '';
        const facts = [
            [t('process-mapper.preview.steps'), String(p.step_count ?? 0)],
            [t('process-mapper.preview.lanes'), String(p.lane_count ?? 0)],
        ];
        if (p.created_by_name) facts.push([t('process-mapper.preview.created_by'), p.created_by_name]);
        if (p.created_datetime) facts.push([t('process-mapper.preview.created'), fmtDateTime(p.created_datetime)]);
        if (p.updated_datetime) facts.push([t('process-mapper.preview.updated'), fmtDateTime(p.updated_datetime)]);
        return `<div class="hover-preview-title">${esc(p.title)}</div>`
            + (p.description ? `<div class="hover-preview-desc">${esc(p.description)}</div>` : '')
            + `<dl class="hover-preview-facts">${facts.map(([k, v]) => `<dt>${esc(k)}</dt><dd>${esc(v)}</dd>`).join('')}</dl>`;
    }

    /**
     * The action row's title: "Processes" alone, or "Processes - <full name>"
     * while a process is open (#202), so the name the sidebar cuts off is
     * always readable and copyable. Called wherever currentProcessId changes.
     */
    function updateTitle(loadedTitle) {
        const h = document.getElementById('pmTitle');
        if (!h) return;
        const p = currentProcessId != null ? processes.find(x => x.id == currentProcessId) : null;
        const name = currentProcessId != null ? ((p && p.title) || loadedTitle || '') : '';
        h.textContent = t('process-mapper.nav.processes');
        if (name) {
            const span = document.createElement('span');
            span.className = 'pm-title-name';
            span.textContent = name;
            h.appendChild(span);
        }
    }

    /** Filters the sidebar list by the typed text. */
    function filterProcesses(val) {
        renderProcessList(val);
    }

    /**
     * New process. Opens the page's own dialog rather than window.prompt().
     *
     * 🔑 A browser prompt() names the host ("localhost says…"), blocks the whole
     * page, cannot be styled or translated, and looks nothing like the dialog
     * sitting two elements below it in the same file. This uses the .pm-modal
     * shell the export dialog already uses, with the .form-group and .btn
     * classes every settings screen uses for its Add dialog - so it is the
     * pattern the app already had, not a new one.
     */
    function createProcess() {
        const modal = document.getElementById('newProcessModal');
        const input = document.getElementById('newProcessTitle');
        if (!modal || !input) return;
        input.value = '';
        modal.style.display = 'flex';
        // Focus SYNCHRONOUSLY, straight after the display change. Setting
        // style.display takes effect on the element immediately and focus()
        // flushes style itself, so there is nothing to wait for - and a
        // requestAnimationFrame here would make the caret depend on a frame
        // actually being painted, which is not guaranteed in a background tab.
        // (Measured: focus while hidden fails, focus after the sync show works.)
        input.focus();
    }

    /** Closes the new-process dialog. */
    function closeNewProcess() {
        const modal = document.getElementById('newProcessModal');
        if (modal) modal.style.display = 'none';
    }

    /** Creates an empty process with the typed title, refreshes the list and opens it; the button is disabled meanwhile so a double submit cannot create two. */
    async function submitNewProcess() {
        const input = document.getElementById('newProcessTitle');
        const btn = document.getElementById('newProcessSubmit');
        const title = (input ? input.value : '').trim();
        // `required` on the input already stops an empty submit; this is the
        // belt for a whitespace-only name, which the browser counts as filled.
        if (!title) { if (input) input.focus(); return; }

        // Double-submit guard: Enter in the field and a click on Create are two
        // routes into the same handler, and a slow save would otherwise create
        // the process twice.
        if (btn) btn.disabled = true;
        try {
            const r = await fetch(API_BASE + 'save.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ title: title, steps: [], connectors: [] })
            });
            const d = await r.json();
            if (d.success) {
                closeNewProcess();
                await loadProcesses();
                openProcess(d.id);
            } else {
                showToast(d.error || t('process-mapper.new_modal.failed'), 'error');
            }
        } catch (e) {
            showToast(t('process-mapper.new_modal.failed'), 'error');
        } finally {
            if (btn) btn.disabled = false;
        }
    }

    /** Asks, then deletes a process; clears the canvas and the ?id= when it was the open one. */
    async function deleteProcess(id) {
        if (!(await showConfirm({ title: 'Delete', message: 'Delete this process?', okLabel: 'Delete', okClass: 'danger' }))) return;
        try {
            const r = await fetch(API_BASE + 'delete.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ id })
            });
            const d = await r.json();
            if (d.success) {
                if (currentProcessId == id) {
                    currentProcessId = null;
                    clearCanvas();
                    canvasEmpty.style.display = '';
                    syncUrl(null);   // drop ?id from the address bar
                }
                await loadProcesses();
                showToast(t('process-mapper.toast.deleted'), 'success');
            }
        } catch (e) { showToast(t('process-mapper.toast.delete_failed'), 'error'); }
    }

    // =========================================================
    //  Open / load a process
    // =========================================================
    // `preserveDetail` — pass true when calling from save() so the detail panel
    // stays open across the reload that picks up fresh real IDs. Caller is
    // responsible for re-resolving the previous selection against the new data.
    // `fromHistory`   — pass true when called from popstate / initial-from-URL
    // so we don't push the same URL onto the history stack again.
    async function openProcess(id, preserveDetail = false, fromHistory = false) {
        if (dirty && !preserveDetail) {
            const ok = await showConfirm({
                title: 'Unsaved changes',
                message: 'Unsaved changes will be lost. Continue?',
                okLabel: 'Continue',
                okClass: 'primary'
            });
            if (!ok) return;
        }
        try {
            const r = await fetch(API_BASE + 'get.php?id=' + id);
            const d = await r.json();
            if (d.success) {
                currentProcessId = id;
                if (!fromHistory) syncUrl(id);
                steps = (d.data.steps || []).map(s => ({
                    id: s.id,
                    type: s.type,
                    label: s.label,
                    description: s.description || '',
                    url: s.url || '',
                    x: +s.x,
                    y: +s.y,
                    width: +s.width,
                    height: +s.height,
                    color: s.color || '#0078d4',
                    color2: s.color2 || null,
                    lane_id: s.lane_id != null ? +s.lane_id : null,
                    group_id: s.group_id != null ? +s.group_id : null,
                    el: null
                }));
                connectors = (d.data.connectors || []).map(c => ({
                    id: c.id,
                    fromId: +c.from_step_id,
                    toId: +c.to_step_id,
                    label: c.label || ''
                }));
                groups = (d.data.groups || []).map(g => ({
                    id: g.id,
                    label: g.label || '',
                    color: g.color || '#e3f2fd',
                    color2: g.color2 || null,
                    x: +g.x,
                    y: +g.y,
                    width: +g.width,
                    height: +g.height,
                    el: null
                }));
                annotations = (d.data.annotations || []).map(a => ({
                    id: +a.id,
                    text: a.text || '',
                    x: +a.x,
                    y: +a.y,
                    width:  +a.width,
                    height: +a.height,
                    color:  a.color  || '#fff59d',
                    color2: a.color2 || null,
                    el: null
                }));
                lanes = (d.data.lanes || []).map(l => ({
                    id: +l.id,
                    label: l.label || '',
                    color: l.color || '#f5f7fa',
                    color2: l.color2 || null,
                    display_order: +l.display_order,
                    height: +l.height,
                    el: null,
                    headerEl: null,
                    _bandTop: 0
                }));
                dirty = false;
                canvasEmpty.style.display = 'none';
                renderAll();
                renderProcessList();
                updateTitle(d.data.title);
                if (!preserveDetail) closeDetail();
                setStatus(autosaveOn ? 'saved' : 'off');
            }
        } catch (e) { showToast(t('process-mapper.toast.load_failed'), 'error'); }
    }

    // =========================================================
    //  Render
    // =========================================================
    function renderAll() {
        // Remove old elements
        canvas.querySelectorAll('.pm-step').forEach(el => el.remove());
        canvas.querySelectorAll('.pm-group').forEach(el => el.remove());
        canvas.querySelectorAll('.pm-lane').forEach(el => el.remove());
        canvas.querySelectorAll('.pm-annotation').forEach(el => el.remove());
        // Lanes first (they sit furthest back via CSS z-index = -1)
        renderLanes();
        // Groups next so they sit behind steps + connectors
        groups.forEach(g => {
            g.el = createGroupEl(g);
            canvas.appendChild(g.el);
        });
        steps.forEach(s => {
            s.el = createStepEl(s);
            canvas.appendChild(s.el);
        });
        // Annotations sit ABOVE steps (z-index 4 via CSS) so notes never get
        // hidden underneath the step they're attached to.
        annotations.forEach(a => {
            a.el = createAnnotationEl(a);
            canvas.appendChild(a.el);
        });
        renderConnectors();
    }

    /** Builds a step's element - shape, position, colour, label, the four connector edge handles, the link badge when it has a URL, and its mouse handlers. */
    function createStepEl(step) {
        const el = document.createElement('div');
        el.className = 'pm-step';
        // data-shape drives the visual geometry via [data-shape="..."] CSS
        // rules shared with the Settings page previews. data-type is kept as
        // an informational hook (the slug) — no CSS reads it any more.
        el.dataset.type = step.type;
        el.dataset.shape = shapeForSlug(step.type);
        el.dataset.stepId = step.id || step.tempId;
        el.style.left = step.x + 'px';
        el.style.top = step.y + 'px';
        el.style.width = step.width + 'px';
        el.style.height = step.height + 'px';
        el.style.background = fillStyle(step.color, step.color2);
        el.textContent = step.label || '(unnamed)';

        // Edge handles for connectors
        ['top','right','bottom','left'].forEach(side => {
            const h = document.createElement('div');
            h.className = 'pm-edge-handle ' + side;
            h.dataset.side = side;
            h.addEventListener('mousedown', e => startConnectDrag(e, step, side));
            el.appendChild(h);
        });

        // URL badge — visible only when step.url is set. Click opens in a new tab.
        if (step.url) {
            const badge = document.createElement('a');
            badge.className = 'pm-step-url-badge';
            badge.href = step.url;
            badge.target = '_blank';
            badge.rel = 'noopener noreferrer';
            badge.title = step.url;
            badge.innerHTML = '<svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg>';
            // Stop mousedown/click from bubbling to onStepMouseDown so the
            // badge feels like a discrete "open link" button rather than a
            // way to accidentally start a step drag.
            badge.addEventListener('mousedown', e => e.stopPropagation());
            badge.addEventListener('click',     e => e.stopPropagation());
            el.appendChild(badge);
        }

        // Click / drag
        el.addEventListener('mousedown', e => onStepMouseDown(e, step));
        el.addEventListener('dblclick', e => onStepDblClick(e, step));
        el.addEventListener('contextmenu', e => onStepContextMenu(e, step));

        return el;
    }

    /** Redraws every connector as a straight SVG line with a wider invisible hit area and an optional label that can be double-clicked to edit. */
    function renderConnectors() {
        // Clear existing
        svg.querySelectorAll('.pm-connector-group').forEach(g => g.remove());

        connectors.forEach(c => {
            const from = getStep(c.fromId);
            const to = getStep(c.toId);
            if (!from || !to) return;

            const pts = calcConnectorPoints(from, to);
            const g = document.createElementNS('http://www.w3.org/2000/svg', 'g');
            g.classList.add('pm-connector-group');
            g.dataset.connId = c.id || c.tempId;

            const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
            path.setAttribute('d', `M${pts.x1},${pts.y1} L${pts.x2},${pts.y2}`);
            path.classList.add('pm-connector-line');
            if (selectedConnectorId && (selectedConnectorId == c.id || selectedConnectorId == c.tempId)) {
                path.classList.add('selected');
                path.style.markerEnd = 'url(#arrowhead-sel)';
            }
            path.addEventListener('click', e => {
                e.stopPropagation();
                selectConnector(c);
            });
            g.appendChild(path);

            // Hit area (wider invisible path for easier clicking)
            const hit = document.createElementNS('http://www.w3.org/2000/svg', 'path');
            hit.setAttribute('d', `M${pts.x1},${pts.y1} L${pts.x2},${pts.y2}`);
            hit.setAttribute('stroke', 'transparent');
            hit.setAttribute('stroke-width', '14');
            hit.setAttribute('fill', 'none');
            hit.style.pointerEvents = 'stroke';
            hit.style.cursor = 'pointer';
            hit.addEventListener('click', e => {
                e.stopPropagation();
                selectConnector(c);
            });
            g.appendChild(hit);

            // Label
            if (c.label) {
                const mx = (pts.x1 + pts.x2) / 2;
                const my = (pts.y1 + pts.y2) / 2;

                // Background rect
                const bg = document.createElementNS('http://www.w3.org/2000/svg', 'rect');
                bg.classList.add('pm-connector-label-bg');
                const textLen = c.label.length * 7 + 12;
                bg.setAttribute('x', mx - textLen / 2);
                bg.setAttribute('y', my - 10);
                bg.setAttribute('width', textLen);
                bg.setAttribute('height', 20);
                bg.setAttribute('rx', 3);
                g.appendChild(bg);

                const text = document.createElementNS('http://www.w3.org/2000/svg', 'text');
                text.classList.add('pm-connector-label');
                text.setAttribute('x', mx);
                text.setAttribute('y', my + 4);
                text.textContent = c.label;
                text.addEventListener('dblclick', e => {
                    e.stopPropagation();
                    editConnectorLabel(c, mx, my);
                });
                g.appendChild(text);
            }

            svg.appendChild(g);
        });
    }

    /** The start and end points of a connector - the facing edges of the two steps, chosen by whether they sit more apart horizontally or vertically. */
    function calcConnectorPoints(from, to) {
        // Centre of each step
        const fcx = from.x + from.width / 2;
        const fcy = from.y + from.height / 2;
        const tcx = to.x + to.width / 2;
        const tcy = to.y + to.height / 2;

        // Determine best sides
        const dx = tcx - fcx;
        const dy = tcy - fcy;

        let x1, y1, x2, y2;

        if (Math.abs(dx) > Math.abs(dy)) {
            // Horizontal dominant
            if (dx > 0) {
                x1 = from.x + from.width; y1 = fcy;
                x2 = to.x; y2 = tcy;
            } else {
                x1 = from.x; y1 = fcy;
                x2 = to.x + to.width; y2 = tcy;
            }
        } else {
            // Vertical dominant
            if (dy > 0) {
                x1 = fcx; y1 = from.y + from.height;
                x2 = tcx; y2 = to.y;
            } else {
                x1 = fcx; y1 = from.y;
                x2 = tcx; y2 = to.y + to.height;
            }
        }

        return { x1, y1, x2, y2 };
    }

    // =========================================================
    //  Step interaction
    // =========================================================
    function onStepMouseDown(e, step) {
        if (e.target.classList.contains('pm-edge-handle')) return;
        if (e.button !== 0) return;   // right-click is handled by the context menu
        e.stopPropagation();
        e.preventDefault();
        canvas.focus({ preventScroll: true });

        // If click-to-connect is armed, the next mousedown on a step closes
        // the pairing and short-circuits the normal click → select → drag
        // flow so we don't accidentally start moving the target step.
        if (clickConnectFromId != null) {
            completeClickConnect(step);
            return;
        }

        const id = step.id || step.tempId;

        // Ctrl+click toggles selection
        if (e.ctrlKey || e.metaKey) {
            if (selectedStepIds.has(id)) {
                selectedStepIds.delete(id);
            } else {
                selectedStepIds.add(id);
            }
            updateSelectionVisuals();
            showDetailForStep(step);
            return;
        }

        // If not already selected, select only this one
        if (!selectedStepIds.has(id)) {
            selectedStepIds.clear();
            selectedConnectorId = null;
            selectedStepIds.add(id);
            updateSelectionVisuals();
        }

        // The detail panel was previously shown here on mousedown — but that
        // meant any aborted drag attempt (or a real drag) still flashed the
        // panel open. We now defer the show to onDocMouseUp's "click without
        // drag" branch, so the panel only appears when the user actually
        // commits to selecting (mousedown→mouseup without movement).

        // Start drag
        const rect = canvas.getBoundingClientRect();
        const startPositions = {};
        selectedStepIds.forEach(sid => {
            const s = getStep(sid);
            if (s) startPositions[sid] = { x: s.x, y: s.y };
        });

        dragging = {
            stepId: id,
            offsetX: e.clientX - (step.x + rect.left - canvas.scrollLeft),
            offsetY: e.clientY - (step.y + rect.top - canvas.scrollTop),
            startPositions,
            moved: false
        };
    }

    /** Renames a step in place - lays a text box over it; Enter or leaving the box keeps the new label, Escape puts the old one back. */
    function onStepDblClick(e, step) {
        e.stopPropagation();
        // Inline rename
        const el = step.el;
        const input = document.createElement('input');
        input.type = 'text';
        input.className = 'pm-rename-input';
        input.value = step.label;
        input.style.left = el.style.left;
        input.style.top = el.style.top;
        input.style.width = el.offsetWidth + 'px';
        input.style.height = el.offsetHeight + 'px';

        /** Writes the typed label back to the step and the detail panel, removes the text box and marks the diagram changed. */
        const finish = () => {
            step.label = input.value;
            el.childNodes.forEach(n => { if (n.nodeType === 3) n.textContent = step.label || '(unnamed)'; });
            // Update first text node
            el.firstChild.textContent = step.label || '(unnamed)';
            input.remove();
            markDirty();
            renderConnectors();
            if (selectedStepIds.has(step.id || step.tempId)) {
                document.getElementById('detailLabel').value = step.label;
            }
        };

        input.addEventListener('blur', finish);
        input.addEventListener('keydown', e => {
            if (e.key === 'Enter') input.blur();
            if (e.key === 'Escape') { input.value = step.label; input.blur(); }
        });

        canvas.appendChild(input);
        input.focus();
        input.select();
    }

    // =========================================================
    //  Canvas events (drag, rubber-band, keys)
    // =========================================================
    function bindCanvasEvents() {
        canvas.addEventListener('mousedown', onCanvasMouseDown);
        document.addEventListener('mousemove', onDocMouseMove);
        document.addEventListener('mouseup', onDocMouseUp);
        canvas.addEventListener('click', onCanvasClick);
        canvas.addEventListener('keydown', onCanvasKeyDown);
    }

    /** Starts a rubber-band selection on bare canvas or a lane body; cancels click-to-connect instead when it is armed. */
    function onCanvasMouseDown(e) {
        if (e.button !== 0) return;
        // Rubber-band starts on:
        //  - the bare canvas (dot grid)
        //  - the empty-state placeholder
        //  - a lane band (its body — but NOT its header/divider/handles)
        // Anything else (a step, a group body, the lane header / divider, the
        // resize handle …) has its own mousedown semantics and should not
        // trigger selection-by-rectangle here.
        const targ = e.target;
        const onCanvas = targ === canvas || targ.classList.contains('pm-canvas-empty');
        const onLaneBand = targ.classList.contains('pm-lane');
        if (!onCanvas && !onLaneBand) return;
        if (!currentProcessId) return;
        canvas.focus({ preventScroll: true });

        // If click-to-connect is armed, treat a click on empty canvas / lane
        // background as "cancel" — the user has decided not to follow through.
        if (clickConnectFromId != null) {
            cancelClickConnect();
            return;
        }

        // Start rubber-band selection
        const rect = canvas.getBoundingClientRect();
        const sx = e.clientX - rect.left + canvas.scrollLeft;
        const sy = e.clientY - rect.top + canvas.scrollTop;

        const box = document.createElement('div');
        box.className = 'pm-selection-box';
        box.style.left = sx + 'px';
        box.style.top = sy + 'px';
        box.style.width = '0px';
        box.style.height = '0px';
        canvas.appendChild(box);

        rubberBand = { startX: sx, startY: sy, el: box };
    }

    /** Mouse-move for every drag on the canvas - hands annotation, lane and group drags to their own handlers, and moves steps (snapped), draws the connector being dragged or sizes the rubber band. */
    function onDocMouseMove(e) {
        // Dragging an annotation (move or resize)
        if (annotationDragging) {
            onAnnotationDocMouseMove(e);
            return;
        }
        // Dragging a lane (reorder via header / resize via divider)
        if (laneDragging) {
            onLaneDocMouseMove(e);
            return;
        }
        // Dragging or resizing a group
        if (groupDragging) {
            onGroupDocMouseMove(e);
            return;
        }
        // Dragging step(s)
        if (dragging) {
            dragging.moved = true;
            const rect = canvas.getBoundingClientRect();
            const mx = e.clientX - rect.left + canvas.scrollLeft - dragging.offsetX;
            const my = e.clientY - rect.top + canvas.scrollTop - dragging.offsetY;
            const primary = getStep(dragging.stepId);
            if (!primary) return;
            const dx = snap(mx) - dragging.startPositions[dragging.stepId].x;
            const dy = snap(my) - dragging.startPositions[dragging.stepId].y;

            selectedStepIds.forEach(sid => {
                const s = getStep(sid);
                if (!s) return;
                const sp = dragging.startPositions[sid];
                if (!sp) return;
                s.x = Math.max(0, sp.x + dx);
                s.y = Math.max(0, sp.y + dy);
                if (s.el) {
                    s.el.style.left = s.x + 'px';
                    s.el.style.top = s.y + 'px';
                }
            });
            renderConnectors();
            updateDetailPosition();
            return;
        }

        // Drawing connector
        if (connectDrag) {
            const rect = canvas.getBoundingClientRect();
            const mx = e.clientX - rect.left + canvas.scrollLeft;
            const my = e.clientY - rect.top + canvas.scrollTop;
            let tempLine = svg.querySelector('.pm-temp-connector');
            if (!tempLine) {
                tempLine = document.createElementNS('http://www.w3.org/2000/svg', 'line');
                tempLine.classList.add('pm-temp-connector');
                svg.appendChild(tempLine);
            }
            tempLine.setAttribute('x1', connectDrag.startX);
            tempLine.setAttribute('y1', connectDrag.startY);
            tempLine.setAttribute('x2', mx);
            tempLine.setAttribute('y2', my);
            return;
        }

        // Rubber-band
        if (rubberBand) {
            const rect = canvas.getBoundingClientRect();
            const mx = e.clientX - rect.left + canvas.scrollLeft;
            const my = e.clientY - rect.top + canvas.scrollTop;
            const x = Math.min(rubberBand.startX, mx);
            const y = Math.min(rubberBand.startY, my);
            const w = Math.abs(mx - rubberBand.startX);
            const h = Math.abs(my - rubberBand.startY);
            rubberBand.el.style.left = x + 'px';
            rubberBand.el.style.top = y + 'px';
            rubberBand.el.style.width = w + 'px';
            rubberBand.el.style.height = h + 'px';
        }
    }

    /** Finishes whatever drag is in progress - re-assigns lanes and groups after a step move, opens the detail panel for a plain click, adds the dragged connector or selects the steps inside the rubber band. */
    function onDocMouseUp(e) {
        if (annotationDragging) {
            onAnnotationDocMouseUp();
            return;
        }
        if (laneDragging) {
            onLaneDocMouseUp();
            return;
        }
        if (groupDragging) {
            onGroupDocMouseUp();
            return;
        }
        if (dragging) {
            if (dragging.moved) {
                // After a step drag, auto-assign lane_id and group_id for each moved step.
                const movedIds = [...selectedStepIds];
                reassignStepLanes(movedIds);
                reassignStepGroups(movedIds);
                markDirty();
            } else {
                // Click without drag — NOW reveal the detail panel for the
                // clicked step. Deferred from onStepMouseDown so a real drag
                // doesn't flash the panel open mid-grab.
                const step = getStep(dragging.stepId);
                if (step) showDetailForStep(step);
            }
            dragging = null;
            return;
        }

        if (connectDrag) {
            svg.querySelectorAll('.pm-temp-connector').forEach(el => el.remove());
            // Find target step under cursor
            const rect = canvas.getBoundingClientRect();
            const mx = e.clientX - rect.left + canvas.scrollLeft;
            const my = e.clientY - rect.top + canvas.scrollTop;
            const target = findStepAt(mx, my);
            if (target && (target.id || target.tempId) !== connectDrag.fromStepId) {
                addConnector(connectDrag.fromStepId, target.id || target.tempId);
            }
            connectDrag = null;
            return;
        }

        if (rubberBand) {
            // Select steps within the box
            const bx = parseInt(rubberBand.el.style.left);
            const by = parseInt(rubberBand.el.style.top);
            const bw = parseInt(rubberBand.el.style.width);
            const bh = parseInt(rubberBand.el.style.height);
            rubberBand.el.remove();
            rubberBand = null;

            if (bw < 5 && bh < 5) {
                // Tiny box = just a click, deselect
                if (!e.ctrlKey && !e.metaKey) {
                    selectedStepIds.clear();
                    selectedConnectorId = null;
                    updateSelectionVisuals();
                    closeDetail();
                }
                return;
            }

            if (!e.ctrlKey && !e.metaKey) selectedStepIds.clear();

            steps.forEach(s => {
                const scx = s.x + s.width / 2;
                const scy = s.y + s.height / 2;
                if (scx >= bx && scx <= bx + bw && scy >= by && scy <= by + bh) {
                    selectedStepIds.add(s.id || s.tempId);
                }
            });
            updateSelectionVisuals();
        }
    }

    /** A click on bare canvas clears every selection and closes the detail panel. */
    function onCanvasClick(e) {
        if (e.target === canvas || e.target.classList.contains('pm-canvas-empty')) {
            if (!rubberBand) {
                selectedStepIds.clear();
                selectedConnectorId = null;
                selectedGroupId = null;
                selectedLaneId = null;
                selectedAnnotationId = null;
                updateSelectionVisuals();
                closeDetail();
            }
        }
    }

    /** Canvas keys - Delete removes the selection, arrows nudge selected steps one grid square, Ctrl+S saves and Ctrl+A selects every step. */
    function onCanvasKeyDown(e) {
        // Delete key
        if (e.key === 'Delete' || e.key === 'Backspace') {
            if (e.target.tagName === 'INPUT' || e.target.tagName === 'TEXTAREA') return;
            e.preventDefault();
            deleteSelected();
            return;
        }

        // Arrow keys to nudge selected steps
        const arrowKeys = { ArrowUp: [0, -GRID], ArrowDown: [0, GRID], ArrowLeft: [-GRID, 0], ArrowRight: [GRID, 0] };
        if (arrowKeys[e.key] && selectedStepIds.size > 0) {
            e.preventDefault();
            const [dx, dy] = arrowKeys[e.key];
            selectedStepIds.forEach(sid => {
                const s = getStep(sid);
                if (!s) return;
                s.x = Math.max(0, s.x + dx);
                s.y = Math.max(0, s.y + dy);
                if (s.el) {
                    s.el.style.left = s.x + 'px';
                    s.el.style.top = s.y + 'px';
                }
            });
            renderConnectors();
            updateDetailPosition();
            markDirty();
            return;
        }

        // Ctrl+S save
        if ((e.ctrlKey || e.metaKey) && e.key === 's') {
            e.preventDefault();
            save();
            return;
        }

        // Ctrl+A select all
        if ((e.ctrlKey || e.metaKey) && e.key === 'a') {
            e.preventDefault();
            steps.forEach(s => selectedStepIds.add(s.id || s.tempId));
            updateSelectionVisuals();
        }
    }

    // =========================================================
    //  Connector dragging from edge handles
    // =========================================================
    function startConnectDrag(e, step, side) {
        if (e.button !== 0) return;   // only a left-drag draws a connector
        e.stopPropagation();
        e.preventDefault();

        const id = step.id || step.tempId;
        let sx, sy;

        switch (side) {
            case 'top':    sx = step.x + step.width / 2; sy = step.y; break;
            case 'bottom': sx = step.x + step.width / 2; sy = step.y + step.height; break;
            case 'left':   sx = step.x; sy = step.y + step.height / 2; break;
            case 'right':  sx = step.x + step.width; sy = step.y + step.height / 2; break;
        }

        connectDrag = { fromStepId: id, side, startX: sx, startY: sy };
    }

    /** The step whose box contains the given canvas point, if any. */
    function findStepAt(x, y) {
        return steps.find(s =>
            x >= s.x && x <= s.x + s.width &&
            y >= s.y && y <= s.y + s.height
        );
    }

    // =========================================================
    //  Add / remove steps and connectors
    // =========================================================
    function addStep(type) {
        if (!currentProcessId) { showToast(t('process-mapper.toast.no_process_open'), 'error'); return; }

        const tempId = nextTempId--;
        const cx = canvas.scrollLeft + canvas.clientWidth / 2 - 80;
        const cy = canvas.scrollTop + canvas.clientHeight / 2 - 40;
        const dims = stepDims(type);

        const step = {
            tempId,
            type,
            label: '',
            description: '',
            x: snap(cx),
            y: snap(cy),
            width: dims.w,
            height: dims.h,
            color: dims.color,
            color2: null,
            lane_id: null,
            group_id: null,
            el: null
        };
        // If the new step lands inside a lane band, assign that lane immediately.
        const containingLane = laneAtY(step.y + step.height / 2);
        if (containingLane) step.lane_id = laneRef(containingLane);
        // Same for groups — smallest group wins for overlapping rectangles.
        const containingGroup = groupAtPoint(step.x + step.width / 2, step.y + step.height / 2);
        if (containingGroup) step.group_id = groupRef(containingGroup);

        steps.push(step);
        step.el = createStepEl(step);
        canvas.appendChild(step.el);
        canvasEmpty.style.display = 'none';

        selectedStepIds.clear();
        selectedStepIds.add(tempId);
        updateSelectionVisuals();
        showDetailForStep(step);
        markDirty();
    }

    // =========================================================
    //  Right-click context menu — "Create new" connected step
    // =========================================================

    // Box dimensions + default colour for each step type. Data-driven from
    // window.STEP_TYPES_BY_SLUG (configured in Process Mapper → Settings):
    // the type's shape decides the default size via window.SHAPE_SIZES, and
    // the type's colour seeds the new step's colour (the per-step colour
    // picker can still override it). Single source of truth shared by
    // addStep() and createConnectedStep().
    function stepDims(slug) {
        const t = getType(slug);
        const shape = t ? t.shape : FALLBACK_SHAPE;
        const sz = (window.SHAPE_SIZES || {})[shape] || { w: 160, h: 80 };
        return {
            w: sz.w,
            h: sz.h,
            color: t && t.color ? t.color : FALLBACK_COLOR
        };
    }

    /** True when two rectangles overlap. */
    function rectsOverlap(ax, ay, aw, ah, bx, by, bw, bh) {
        return ax < bx + bw && ax + aw > bx && ay < by + bh && ay + ah > by;
    }

    /** Right-click on a step - makes it the only selection, remembers the click position for Paste and opens the context menu. */
    function onStepContextMenu(e, step) {
        e.preventDefault();
        e.stopPropagation();
        // If click-to-connect is armed, a right-click should cancel it rather
        // than open another menu on top — be predictable about exit conditions.
        if (clickConnectFromId != null) cancelClickConnect();
        // Make the right-clicked step the sole selection so it's clear what the
        // new step will branch off.
        selectedStepIds.clear();
        selectedConnectorId = null;
        selectedGroupId = null;
        selectedLaneId = null;
        selectedAnnotationId = null;
        selectedStepIds.add(step.id || step.tempId);
        updateSelectionVisuals();
        ctxTargetStep = step;
        // Stash screen coords so Paste can drop the new step near the cursor.
        ctxRightClickPos = { x: e.clientX, y: e.clientY };
        showContextMenu(e.clientX, e.clientY);
    }

    /** Opens the step context menu at the cursor, showing Apply formatting and Paste only when there is something to apply, enabling the connector items only when the step has connectors, and keeping the menu on screen. */
    function showContextMenu(x, y) {
        const menu = document.getElementById('pmContextMenu');
        if (!menu) return;
        // Reveal "Apply formatting" / "Paste" only when their state allows.
        const apply = document.getElementById('pmCtxApplyFormat');
        if (apply) apply.classList.toggle('pm-ctx-hidden', !copiedFormat);
        const paste = document.getElementById('pmCtxPaste');
        if (paste) paste.classList.toggle('pm-ctx-hidden', !stepClipboard);
        // Enable/disable the connector-related items based on whether the
        // right-clicked step actually has connectors. Reverse-conn also
        // rebuilds its submenu from current connectors so each row shows the
        // direction + the other end's name.
        const step = ctxTargetStep;
        const sid  = step ? (step.id || step.tempId) : null;
        const incidentConns = sid != null
            ? connectors.filter(c => c.fromId == sid || c.toId == sid)
            : [];
        const rc = document.getElementById('pmCtxReverseConn');
        if (rc) rc.classList.toggle('pm-ctx-disabled', incidentConns.length === 0);
        const dac = document.getElementById('pmCtxDeleteAllConn');
        if (dac) dac.classList.toggle('pm-ctx-disabled', incidentConns.length === 0);
        rebuildReverseSubmenu(step, incidentConns);

        menu.style.display = 'block';
        menu.classList.remove('pm-ctx-flip');
        // Clamp the menu inside the viewport.
        const mw = menu.offsetWidth;
        const mh = menu.offsetHeight;
        const px = Math.max(4, Math.min(x, window.innerWidth - mw - 4));
        const py = Math.max(4, Math.min(y, window.innerHeight - mh - 4));
        menu.style.left = px + 'px';
        menu.style.top = py + 'px';
        // If the submenu would spill off the right edge, flip it to open leftward.
        const SUBMENU_W = 200;
        if (px + mw + SUBMENU_W > window.innerWidth) menu.classList.add('pm-ctx-flip');
    }

    // Rebuild the Reverse-connection submenu so each row lists one of the
    // current step's connectors, with an arrow + the other end's label.
    // Picking one flips just that connector's direction.
    function rebuildReverseSubmenu(step, conns) {
        const sub = document.getElementById('pmCtxReverseSubmenu');
        if (!sub) return;
        sub.innerHTML = '';
        if (!step || !conns.length) return;
        const sid = step.id || step.tempId;
        conns.forEach(c => {
            const fromMe = (c.fromId == sid);
            const otherId = fromMe ? c.toId : c.fromId;
            const other = getStep(otherId);
            const otherName = (other && other.label) ? other.label : '(unnamed)';
            const item = document.createElement('div');
            item.className = 'pm-ctx-item';
            item.dataset.reverseConnId = String(c.id != null ? c.id : c.tempId);
            const arrow = fromMe ? '→' : '←';
            item.innerHTML =
                '<span style="color:#888;width:14px;text-align:center;">' + arrow + '</span>' +
                '<span style="overflow:hidden;text-overflow:ellipsis;max-width:160px;">' +
                escapeForAttr(otherName) +
                '</span>';
            item.addEventListener('click', e => {
                e.stopPropagation();
                hideContextMenu();
                reverseConnector(c);
            });
            sub.appendChild(item);
        });
    }

    /** Escapes text for safe use in HTML. */
    function escapeForAttr(s) {
        const d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    /** Closes the step context menu and forgets its target step. */
    function hideContextMenu() {
        const menu = document.getElementById('pmContextMenu');
        if (menu) menu.style.display = 'none';
        ctxTargetStep = null;
    }

    /** Wires the step context menu - Create new, Change to and the flat actions - plus closing it on an outside click, Escape (which also cancels click-to-connect and an uncommitted cut), scroll or window blur. */
    function bindContextMenu() {
        const menu = document.getElementById('pmContextMenu');
        if (!menu) return;

        // "Create new …" — spawn a connected step of the chosen type.
        menu.querySelectorAll('[data-create-type]').forEach(item => {
            item.addEventListener('click', e => {
                e.stopPropagation();
                const type = item.dataset.createType;
                const src = ctxTargetStep;
                hideContextMenu();
                if (src) createConnectedStep(src, type);
            });
        });

        // "Change to …" — swap the right-clicked step's type to the chosen
        // primitive. data-shape comes from the type registry so the visual
        // updates immediately; connectors reroute because the step's box
        // may resize when its shape changes.
        menu.querySelectorAll('[data-change-type]').forEach(item => {
            item.addEventListener('click', e => {
                e.stopPropagation();
                const newType = item.dataset.changeType;
                const target = ctxTargetStep;
                hideContextMenu();
                if (target) changeStepType(target, newType);
            });
        });

        // Flat actions on the main menu (everything that isn't a submenu parent).
        menu.querySelectorAll('[data-action]').forEach(item => {
            item.addEventListener('click', e => {
                if (item.classList.contains('pm-ctx-disabled')) return;
                e.stopPropagation();
                const action = item.dataset.action;
                const target = ctxTargetStep;
                const rcPos  = ctxRightClickPos;   // capture before hideContextMenu clears nothing — kept for safety
                hideContextMenu();
                if (!target) return;
                switch (action) {
                    case 'edit-label':       ctxEditLabel(target); break;
                    case 'add-note':         addAnnotation(target); break;
                    case 'link-url':         promptForUrl(target); break;
                    case 'connect-to':       startClickConnect(target); break;
                    case 'delete-all-conn':  deleteAllConnections(target); break;
                    case 'cut':              cutStep(target); break;
                    case 'copy':             copyStepForPaste(target); break;
                    case 'paste':            pasteStep(rcPos); break;
                    case 'duplicate':        duplicateStep(target); break;
                    case 'copy-format':      copyFormat(target); break;
                    case 'apply-format':     applyFormat(target); break;
                    case 'delete':           ctxDeleteStep(target); break;
                }
            });
        });

        // Dismiss on outside click, Escape, canvas scroll, or window blur.
        document.addEventListener('mousedown', e => {
            if (menu.style.display === 'block' && !menu.contains(e.target)) hideContextMenu();
        });
        document.addEventListener('keydown', e => {
            if (e.key === 'Escape') {
                hideContextMenu();
                if (clickConnectFromId != null) cancelClickConnect();
                // Cut behaves like a held marker — Esc lets the user back out
                // without having to paste-somewhere-and-then-undo.
                if (stepClipboard && stepClipboard.mode === 'cut') {
                    clearStepClipboardVisual();
                    stepClipboard = null;
                }
            }
        });
        canvas.addEventListener('scroll', hideContextMenu);
        window.addEventListener('blur', hideContextMenu);
    }

    // =========================================================
    //  Change type / Copy formatting / Click-to-connect
    // =========================================================

    // Swap a step's type to a new slug. Resizes to the new type's default
    // dimensions so a circle doesn't stay rectangle-shaped, and repaints
    // with the new type's default colour (gradient cleared) so a step
    // identifies visually with its new type. Use the colour picker in the
    // detail panel afterwards if you want a custom colour back.
    function changeStepType(step, newSlug) {
        if (!step || !newSlug) return;
        if (step.type === newSlug) return;
        const dims = stepDims(newSlug);
        step.type = newSlug;
        step.width = dims.w;
        step.height = dims.h;
        step.color = dims.color;
        step.color2 = null;
        // Re-render the element so data-shape, box dimensions and fill update.
        if (step.el) step.el.remove();
        step.el = createStepEl(step);
        canvas.appendChild(step.el);
        if (selectedStepIds.has(step.id || step.tempId)) step.el.classList.add('selected');
        renderConnectors();
        // Keep the detail panel in sync if it's showing this step (type,
        // colour, gradient toggle + second-colour picker all reflect the new state).
        if (detailPanel.dataset.stepId == (step.id || step.tempId)) {
            const sel = document.getElementById('detailType');
            if (sel) sel.value = step.type;
            const c = document.getElementById('detailColor');
            if (c) c.value = step.color;
            const cb = document.getElementById('detailGradient');
            const c2 = document.getElementById('detailColor2');
            if (cb) cb.checked = false;
            if (c2) c2.style.display = 'none';
        }
        markDirty();
        showToast(t('process-mapper.toast.type_changed'), 'success');
    }

    // Copy/Apply formatting: stash colour + gradient from one step, paste
    // them into another via the right-click menu. Position, label, type and
    // size are deliberately not copied — only the "paint job".
    function copyFormat(step) {
        if (!step) return;
        copiedFormat = { color: step.color || '#0078d4', color2: step.color2 || null };
        showToast(t('process-mapper.toast.format_copied'), 'success');
    }

    /** Paints the copied colour and gradient onto a step and updates the detail panel if it shows that step. */
    function applyFormat(step) {
        if (!step || !copiedFormat) return;
        step.color  = copiedFormat.color;
        step.color2 = copiedFormat.color2;
        if (step.el) step.el.style.background = fillStyle(step.color, step.color2);
        // Reflect into the detail panel if it's open for this step.
        if (detailPanel.dataset.stepId == (step.id || step.tempId)) {
            const c = document.getElementById('detailColor');
            if (c) c.value = step.color;
            const cb = document.getElementById('detailGradient');
            const c2 = document.getElementById('detailColor2');
            if (cb && c2) {
                cb.checked = !!step.color2;
                c2.style.display = step.color2 ? '' : 'none';
                if (step.color2) c2.value = step.color2;
            }
        }
        markDirty();
        showToast(t('process-mapper.toast.format_applied'), 'success');
    }

    // Click-to-connect: arm a one-shot waiting state. The next mousedown
    // on a step pairs them up; mousedown on empty canvas or Escape cancels.
    // While armed we add a class to the canvas for cursor + visual cue, and
    // surface a persistent toast prompt so the user knows what's expected.
    function startClickConnect(fromStep) {
        if (!fromStep) return;
        // If there's already a step-drag or rubber-band in progress, bail.
        if (dragging || rubberBand || connectDrag || groupDragging || laneDragging) return;
        clickConnectFromId = fromStep.id || fromStep.tempId;
        canvas.classList.add('pm-connect-mode');
        showToast(t('process-mapper.toast.connect_prompt'), 'info');
    }

    /** Leaves click-to-connect mode and says so. */
    function cancelClickConnect() {
        if (clickConnectFromId == null) return;
        clickConnectFromId = null;
        canvas.classList.remove('pm-connect-mode');
        showToast(t('process-mapper.toast.connect_cancelled'), 'info');
    }

    // Called from onStepMouseDown when click-to-connect is armed: completes
    // (or rejects) the pairing and exits the mode.
    function completeClickConnect(targetStep) {
        if (clickConnectFromId == null) return false;
        const fromId = clickConnectFromId;
        const toId = targetStep.id || targetStep.tempId;
        clickConnectFromId = null;
        canvas.classList.remove('pm-connect-mode');
        if (fromId === toId) {
            showToast(t('process-mapper.toast.connect_self'), 'error');
            return true;
        }
        addConnector(fromId, toId);
        showToast(t('process-mapper.toast.connect_done'), 'success');
        return true;
    }

    // =========================================================
    //  Right-click menu — the new actions
    // =========================================================

    // Edit label: alias for double-click inline rename. Reuses the same flow
    // so there's only one rename code path to maintain.
    function ctxEditLabel(step) {
        // Synthesise a fake event — onStepDblClick only reads stopPropagation.
        onStepDblClick({ stopPropagation: () => {} }, step);
    }

    // Open a prompt() to set/edit/clear the step's URL. Empty input clears it.
    // Light validation: must start with http:// or https:// (or be empty).
    function promptForUrl(step) {
        const current = step.url || '';
        const input = window.prompt(t('process-mapper.context.url_prompt_set'), current);
        if (input === null) return;          // cancelled
        const trimmed = input.trim();
        if (trimmed === '') {
            step.url = '';
            if (step.el) step.el.remove();
            step.el = createStepEl(step);
            canvas.appendChild(step.el);
            if (selectedStepIds.has(step.id || step.tempId)) step.el.classList.add('selected');
            // Reflect in the detail panel if it's open for this step
            if (detailPanel.dataset.stepId == (step.id || step.tempId)) {
                document.getElementById('detailUrl').value = '';
            }
            markDirty();
            showToast(t('process-mapper.toast.url_cleared'), 'success');
            return;
        }
        if (!/^https?:\/\//i.test(trimmed)) {
            showToast(t('process-mapper.toast.url_invalid'), 'error');
            return;
        }
        step.url = trimmed;
        if (step.el) step.el.remove();
        step.el = createStepEl(step);
        canvas.appendChild(step.el);
        if (selectedStepIds.has(step.id || step.tempId)) step.el.classList.add('selected');
        if (detailPanel.dataset.stepId == (step.id || step.tempId)) {
            document.getElementById('detailUrl').value = trimmed;
        }
        markDirty();
        showToast(t('process-mapper.toast.url_set'), 'success');
    }

    // Reverse the direction of a single connector.
    function reverseConnector(c) {
        const tmp = c.fromId;
        c.fromId = c.toId;
        c.toId = tmp;
        renderConnectors();
        markDirty();
        showToast(t('process-mapper.toast.connection_reversed'), 'success');
    }

    // Remove every connector incident to `step`.
    async function deleteAllConnections(step) {
        const sid = step.id || step.tempId;
        const incident = connectors.filter(c => c.fromId == sid || c.toId == sid);
        if (!incident.length) {
            showToast(t('process-mapper.toast.no_connections'), 'info');
            return;
        }
        if (!(await showConfirm({ title: 'Delete connections', message: t('process-mapper.context.delete_all_conn_confirm'), okLabel: 'Delete', okClass: 'danger' }))) return;
        connectors = connectors.filter(c => c.fromId != sid && c.toId != sid);
        // Selected connector may have been one of these — clear if so.
        selectedConnectorId = null;
        renderConnectors();
        markDirty();
        showToast(t('process-mapper.toast.connections_deleted'), 'success');
    }

    // Capture the cloneable shape of a step — everything that ought to be
    // duplicated by Copy / Cut / Duplicate. Position is NOT copied here; the
    // caller picks where the new step goes.
    function cloneStepData(step) {
        return {
            type:        step.type,
            label:       step.label,
            description: step.description || '',
            url:         step.url || '',
            width:       step.width,
            height:      step.height,
            color:       step.color,
            color2:      step.color2 || null,
            lane_id:     null,    // re-derived from drop position
            group_id:    null     // re-derived from drop position
        };
    }

    // Drop a new step at (atX, atY) from a clipboard payload, nudged off-grid
    // until it doesn't overlap any existing step. Returns the new step.
    function placeClonedStep(data, atX, atY) {
        const tempId = nextTempId--;
        let nx = snap(atX);
        let ny = snap(atY);
        // Nudge downward in grid steps to dodge any direct overlap.
        let guard = 0;
        while (guard++ < 200 && steps.some(s =>
            rectsOverlap(nx, ny, data.width, data.height, s.x - 8, s.y - 8, s.width + 16, s.height + 16))) {
            ny = snap(ny + GRID);
        }
        const step = {
            tempId,
            type:        data.type,
            label:       data.label,
            description: data.description,
            url:         data.url,
            x: Math.max(0, nx),
            y: Math.max(0, ny),
            width:       data.width,
            height:      data.height,
            color:       data.color,
            color2:      data.color2 || null,
            lane_id:     null,
            group_id:    null,
            el: null
        };
        const lane = laneAtY(step.y + step.height / 2);
        if (lane) step.lane_id = laneRef(lane);
        const grp = groupAtPoint(step.x + step.width / 2, step.y + step.height / 2);
        if (grp) step.group_id = groupRef(grp);
        steps.push(step);
        step.el = createStepEl(step);
        canvas.appendChild(step.el);
        canvasEmpty.style.display = 'none';
        selectedStepIds.clear();
        selectedStepIds.add(tempId);
        updateSelectionVisuals();
        showDetailForStep(step);
        markDirty();
        return step;
    }

    // Duplicate: place a copy 40px down-right of the original.
    function duplicateStep(step) {
        const data = cloneStepData(step);
        placeClonedStep(data, step.x + 40, step.y + 40);
        showToast(t('process-mapper.toast.step_duplicated'), 'success');
    }

    // Clipboard helpers — clear the previous cut's visual cue before stashing
    // a fresh entry, otherwise a cut-then-copy-elsewhere would leave the
    // original cut step looking faded forever.
    function clearStepClipboardVisual() {
        if (!stepClipboard) return;
        if (stepClipboard.mode === 'cut' && stepClipboard.sourceId != null) {
            const s = getStep(stepClipboard.sourceId);
            if (s && s.el) s.el.classList.remove('is-cut');
        }
    }

    /** Puts a step on the step clipboard as a cut and fades it; the original is removed only when pasted. */
    function cutStep(step) {
        clearStepClipboardVisual();
        stepClipboard = { mode: 'cut', data: cloneStepData(step), sourceId: step.id || step.tempId };
        if (step.el) step.el.classList.add('is-cut');
        showToast(t('process-mapper.toast.step_cut'), 'info');
    }

    /** Puts a copy of a step on the step clipboard, ready to paste any number of times. */
    function copyStepForPaste(step) {
        clearStepClipboardVisual();
        stepClipboard = { mode: 'copy', data: cloneStepData(step), sourceId: null };
        showToast(t('process-mapper.toast.step_copied'), 'info');
    }

    // Drop a copy of the clipboard at the screen-coords stashed when the
    // user right-clicked. If the clipboard was a Cut, also delete the source
    // and clear the clipboard so the cut+paste pair behaves like a move.
    function pasteStep(screenPos) {
        if (!stepClipboard) return;
        const rect = canvas.getBoundingClientRect();
        const x = (screenPos && screenPos.x ? screenPos.x : rect.left + 100) - rect.left + canvas.scrollLeft;
        const y = (screenPos && screenPos.y ? screenPos.y : rect.top  + 100) - rect.top  + canvas.scrollTop;
        placeClonedStep(stepClipboard.data, x, y);
        if (stepClipboard.mode === 'cut' && stepClipboard.sourceId != null) {
            const sid = stepClipboard.sourceId;
            const src = getStep(sid);
            if (src) {
                if (src.el) src.el.remove();
                connectors = connectors.filter(c => c.fromId != sid && c.toId != sid);
                steps = steps.filter(s => s !== src);
            }
            stepClipboard = null;
            renderConnectors();
        }
        showToast(t('process-mapper.toast.step_pasted'), 'success');
    }

    // Delete with confirm — the right-click "Delete…" item.
    async function ctxDeleteStep(step) {
        if (!(await showConfirm({ title: 'Delete step', message: t('process-mapper.context.delete_confirm'), okLabel: 'Delete', okClass: 'danger' }))) return;
        const sid = step.id || step.tempId;
        selectedStepIds.clear();
        selectedStepIds.add(sid);
        deleteSelected();
    }

    // =========================================================
    //  Annotations (sticky notes)
    // =========================================================

    /** The sticky note with this saved or temporary id. */
    function getAnnotation(id) {
        return annotations.find(a => (a.id != null && a.id == id) || a.tempId == id);
    }

    /** A sticky note's saved id, or its temporary id when not yet saved. */
    function annotationRef(a) {
        return a.id != null ? a.id : a.tempId;
    }

    // Drop a new sticky note near `nearStep` (or the canvas centre if no step).
    function addAnnotation(nearStep) {
        if (!currentProcessId) { showToast(t('process-mapper.toast.no_process_open'), 'error'); return; }
        const tempId = nextTempId--;
        const w = 180, h = 100;
        let x, y;
        if (nearStep) {
            // Place a bit above + to the right of the step so it's visible.
            x = snap(nearStep.x + nearStep.width + 24);
            y = snap(nearStep.y - 20);
        } else {
            x = snap(canvas.scrollLeft + canvas.clientWidth / 2 - w / 2);
            y = snap(canvas.scrollTop  + canvas.clientHeight / 2 - h / 2);
        }
        const a = {
            tempId,
            text: '',
            x, y, width: w, height: h,
            color: '#fff59d',
            color2: null,
            el: null
        };
        annotations.push(a);
        a.el = createAnnotationEl(a);
        canvas.appendChild(a.el);
        canvasEmpty.style.display = 'none';
        selectAnnotation(a);
        markDirty();
        showToast(t('process-mapper.toast.note_added'), 'success');
        // Drop focus into the text area so the user can type immediately.
        const ta = document.getElementById('detailAnnText');
        if (ta) { ta.focus(); ta.select(); }
    }

    /** Builds a sticky note's element - body text, resize corner, drag and double-click-to-edit handlers. */
    function createAnnotationEl(a) {
        const el = document.createElement('div');
        el.className = 'pm-annotation';
        el.dataset.annId = annotationRef(a);
        applyAnnotationStyle(el, a);

        const body = document.createElement('div');
        body.className = 'pm-annotation-body';
        body.textContent = a.text || '';
        el.appendChild(body);

        // Resize handle (bottom-right corner)
        const handle = document.createElement('div');
        handle.className = 'pm-annotation-resize';
        el.appendChild(handle);

        el.addEventListener('mousedown', e => onAnnotationMouseDown(e, a));
        el.addEventListener('dblclick', e => {
            e.stopPropagation();
            selectAnnotation(a);
            const ta = document.getElementById('detailAnnText');
            if (ta) { ta.focus(); ta.select(); }
        });
        return el;
    }

    /** Applies a sticky note's position, size, colour and text to its element. */
    function applyAnnotationStyle(el, a) {
        el.style.left   = a.x + 'px';
        el.style.top    = a.y + 'px';
        el.style.width  = a.width + 'px';
        el.style.height = a.height + 'px';
        el.style.background = fillStyle(a.color, a.color2);
        const body = el.querySelector('.pm-annotation-body');
        if (body) body.textContent = a.text || '';
    }

    /** Starts moving or resizing a sticky note (resize from the corner handle) and selects it; cancels click-to-connect instead when it is armed. */
    function onAnnotationMouseDown(e, a) {
        if (e.button !== 0) return;
        if (clickConnectFromId != null) { cancelClickConnect(); e.stopPropagation(); e.preventDefault(); return; }
        const isResize = e.target.classList.contains('pm-annotation-resize');
        e.stopPropagation();
        e.preventDefault();
        selectAnnotation(a);
        annotationDragging = isResize
            ? { id: annotationRef(a), mode: 'resize', startMouseX: e.clientX, startMouseY: e.clientY, startW: a.width, startH: a.height, moved: false }
            : { id: annotationRef(a), mode: 'move',   startMouseX: e.clientX, startMouseY: e.clientY, startX: a.x, startY: a.y, moved: false };
    }

    /** Moves or resizes the dragged sticky note on the grid (at least 80x60) and keeps the detail panel's numbers in step. */
    function onAnnotationDocMouseMove(e) {
        if (!annotationDragging) return;
        const a = getAnnotation(annotationDragging.id);
        if (!a) return;
        const dx = e.clientX - annotationDragging.startMouseX;
        const dy = e.clientY - annotationDragging.startMouseY;
        if (Math.abs(dx) + Math.abs(dy) > 2) annotationDragging.moved = true;
        if (annotationDragging.mode === 'move') {
            a.x = Math.max(0, snap(annotationDragging.startX + dx));
            a.y = Math.max(0, snap(annotationDragging.startY + dy));
        } else {
            a.width  = Math.max(80, snap(annotationDragging.startW + dx));
            a.height = Math.max(60, snap(annotationDragging.startH + dy));
        }
        applyAnnotationStyle(a.el, a);
        if (selectedAnnotationId == annotationDragging.id) {
            document.getElementById('detailAnnX').value = a.x;
            document.getElementById('detailAnnY').value = a.y;
            document.getElementById('detailAnnW').value = a.width;
            document.getElementById('detailAnnH').value = a.height;
        }
    }

    /** Ends a sticky-note drag, marking the diagram changed if it actually moved. */
    function onAnnotationDocMouseUp() {
        if (!annotationDragging) return;
        if (annotationDragging.moved) markDirty();
        annotationDragging = null;
    }

    /** Makes a sticky note the only selection and opens its detail panel. */
    function selectAnnotation(a) {
        selectedStepIds.clear();
        selectedConnectorId = null;
        selectedGroupId = null;
        selectedLaneId = null;
        selectedAnnotationId = annotationRef(a);
        canvas.focus({ preventScroll: true });
        updateSelectionVisuals();
        showDetailForAnnotation(a);
    }

    /** Opens the detail panel's sticky-note section filled from the note. */
    function showDetailForAnnotation(a) {
        detailPanel.classList.add('open');
        document.getElementById('detailBodyStep').style.display = 'none';
        document.getElementById('detailBodyGroup').style.display = 'none';
        document.getElementById('detailBodyLane').style.display = 'none';
        document.getElementById('detailBodyAnnotation').style.display = '';
        document.getElementById('detailTitle').textContent = t('process-mapper.annotation.detail_title');
        document.getElementById('detailAnnText').value = a.text || '';
        document.getElementById('detailAnnColor').value = a.color || '#fff59d';
        document.getElementById('detailAnnX').value = a.x;
        document.getElementById('detailAnnY').value = a.y;
        document.getElementById('detailAnnW').value = a.width;
        document.getElementById('detailAnnH').value = a.height;
        detailPanel.dataset.annId = annotationRef(a);
        detailPanel.dataset.stepId = '';
        detailPanel.dataset.groupId = '';
        detailPanel.dataset.laneId = '';
    }

    /** Copies the detail panel's text, colour, position and size back onto the selected sticky note. */
    function updateAnnotationFromDetail() {
        const id = detailPanel.dataset.annId;
        if (!id) return;
        const a = getAnnotation(id);
        if (!a) return;
        a.text   = document.getElementById('detailAnnText').value;
        a.color  = document.getElementById('detailAnnColor').value;
        a.x      = parseInt(document.getElementById('detailAnnX').value, 10) || 0;
        a.y      = parseInt(document.getElementById('detailAnnY').value, 10) || 0;
        a.width  = Math.max(80, parseInt(document.getElementById('detailAnnW').value, 10) || 180);
        a.height = Math.max(60, parseInt(document.getElementById('detailAnnH').value, 10) || 100);
        if (a.el) applyAnnotationStyle(a.el, a);
        markDirty();
    }

    // Create a new step of `type` placed neatly to the right of `source`,
    // pre-connected source -> new, with the detail panel open and focused on
    // the label box so the user can name it straight away.
    function createConnectedStep(source, type) {
        if (!currentProcessId) return;
        const dims = stepDims(type);
        const GAP = 60;
        const nx = snap(source.x + source.width + GAP);
        let ny = Math.max(0, snap(source.y + source.height / 2 - dims.h / 2));
        // Nudge downward past anything it would overlap so it never lands on
        // top of an existing step.
        let guard = 0;
        while (guard++ < 200 && steps.some(s =>
            rectsOverlap(nx, ny, dims.w, dims.h, s.x - 16, s.y - 16, s.width + 32, s.height + 32))) {
            ny = snap(ny + GRID);
        }

        const tempId = nextTempId--;
        const step = {
            tempId,
            type,
            label: '',
            description: '',
            x: nx,
            y: ny,
            width: dims.w,
            height: dims.h,
            color: dims.color,
            color2: null,
            lane_id: null,
            group_id: null,
            el: null
        };
        // Inherit lane / group from wherever it landed.
        const lane = laneAtY(step.y + step.height / 2);
        if (lane) step.lane_id = laneRef(lane);
        const grp = groupAtPoint(step.x + step.width / 2, step.y + step.height / 2);
        if (grp) step.group_id = groupRef(grp);

        steps.push(step);
        step.el = createStepEl(step);
        canvas.appendChild(step.el);
        canvasEmpty.style.display = 'none';

        // Wire it up to the step it was spawned from.
        addConnector(source.id || source.tempId, tempId);

        // Select it, open the panel, and focus the label so it can be named.
        selectedStepIds.clear();
        selectedConnectorId = null;
        selectedGroupId = null;
        selectedLaneId = null;
        selectedStepIds.add(tempId);
        updateSelectionVisuals();
        showDetailForStep(step);
        scrollStepIntoView(step);
        markDirty();

        const labelInput = document.getElementById('detailLabel');
        if (labelInput) { labelInput.focus(); labelInput.select(); }
    }

    // Scroll the canvas so `step` sits comfortably within the viewport.
    function scrollStepIntoView(step) {
        const pad = 40;
        const viewL = canvas.scrollLeft;
        const viewT = canvas.scrollTop;
        const viewR = viewL + canvas.clientWidth;
        const viewB = viewT + canvas.clientHeight;
        if (step.x + step.width + pad > viewR) {
            canvas.scrollLeft = step.x + step.width + pad - canvas.clientWidth;
        } else if (step.x - pad < viewL) {
            canvas.scrollLeft = Math.max(0, step.x - pad);
        }
        if (step.y + step.height + pad > viewB) {
            canvas.scrollTop = step.y + step.height + pad - canvas.clientHeight;
        } else if (step.y - pad < viewT) {
            canvas.scrollTop = Math.max(0, step.y - pad);
        }
    }

    // =========================================================
    //  Groups (visual underlays)
    // =========================================================

    /** Adds a new 240x160 group in the middle of the visible canvas and selects it. */
    function addGroup() {
        if (!currentProcessId) { showToast(t('process-mapper.toast.no_process_open'), 'error'); return; }
        const tempId = nextTempId--;
        const w = 240, h = 160;
        const x = snap(canvas.scrollLeft + canvas.clientWidth / 2 - w / 2);
        const y = snap(canvas.scrollTop + canvas.clientHeight / 2 - h / 2);
        const group = {
            tempId,
            label: '',
            color: '#e3f2fd',
            x, y, width: w, height: h,
            el: null
        };
        groups.push(group);
        group.el = createGroupEl(group);
        canvas.appendChild(group.el);
        canvasEmpty.style.display = 'none';
        selectGroup(group);
        markDirty();
    }

    /** Builds a group's element - label, resize corner, drag handler, and double-click to rename in the detail panel. */
    function createGroupEl(group) {
        const el = document.createElement('div');
        el.className = 'pm-group';
        el.dataset.groupId = group.id || group.tempId;
        applyGroupStyle(el, group);

        // Label across the top
        const label = document.createElement('div');
        label.className = 'pm-group-label';
        label.textContent = group.label || '';
        el.appendChild(label);

        // Resize handle (bottom-right corner)
        const handle = document.createElement('div');
        handle.className = 'pm-group-resize';
        el.appendChild(handle);

        el.addEventListener('mousedown', e => onGroupMouseDown(e, group));
        el.addEventListener('dblclick', e => {
            // Quick-rename: focus the detail panel label input
            e.stopPropagation();
            selectGroup(group);
            const input = document.getElementById('detailGroupLabel');
            if (input) { input.focus(); input.select(); }
        });
        return el;
    }

    /** Applies a group's position, size, fill and label to its element, with a border a shade darker than the fill. */
    function applyGroupStyle(el, group) {
        el.style.left   = group.x + 'px';
        el.style.top    = group.y + 'px';
        el.style.width  = group.width + 'px';
        el.style.height = group.height + 'px';
        el.style.background = fillStyle(group.color, group.color2);
        // Border darkens the primary fill — keeps the outline visible against
        // both solid and gradient backgrounds without having to recompute per stop.
        el.style.borderColor = shade(group.color, -25);
        const labelEl = el.querySelector('.pm-group-label');
        if (labelEl) labelEl.textContent = group.label || '';
    }

    // Returns the right CSS background string: gradient when color2 is set, otherwise solid.
    function fillStyle(color, color2) {
        if (color2 && color2 !== '') {
            return `linear-gradient(135deg, ${color}, ${color2})`;
        }
        return color;
    }

    // Light/darken a #rrggbb colour by `amt` units per channel (negative = darker).
    function shade(hex, amt) {
        if (!/^#[0-9a-f]{6}$/i.test(hex)) return hex;
        let r = parseInt(hex.slice(1, 3), 16);
        let g = parseInt(hex.slice(3, 5), 16);
        let b = parseInt(hex.slice(5, 7), 16);
        r = Math.max(0, Math.min(255, r + amt));
        g = Math.max(0, Math.min(255, g + amt));
        b = Math.max(0, Math.min(255, b + amt));
        return '#' + [r, g, b].map(v => v.toString(16).padStart(2, '0')).join('');
    }

    /** The group with this saved or temporary id. */
    function getGroup(id) {
        return groups.find(g => g.id == id || g.tempId == id);
    }

    /** A group's saved id, or its temporary id when not yet saved. */
    function groupRef(group) {
        return group.id != null ? group.id : group.tempId;
    }

    // Find the smallest group whose rectangle contains the point (x, y). Smallest
    // wins when groups overlap, on the theory that nested-looking groups should
    // claim contents in favour of the surrounding one.
    function groupAtPoint(x, y) {
        const candidates = groups.filter(g =>
            x >= g.x && x <= g.x + g.width &&
            y >= g.y && y <= g.y + g.height
        );
        if (!candidates.length) return null;
        candidates.sort((a, b) => (a.width * a.height) - (b.width * b.height));
        return candidates[0];
    }

    // Tag every step with the group_id derived from where its centre currently
    // sits. Run at the start of a group drag and after step drags so the
    // step→group membership stays in sync with visual position.
    function autoAssignAllStepGroups() {
        steps.forEach(s => {
            const g = groupAtPoint(s.x + s.width / 2, s.y + s.height / 2);
            const newGroupId = g ? groupRef(g) : null;
            if (s.group_id != newGroupId) s.group_id = newGroupId;
        });
    }

    /** Sets group_id on the given steps from the group their centre now sits in. */
    function reassignStepGroups(stepIds) {
        stepIds.forEach(sid => {
            const s = getStep(sid);
            if (!s) return;
            const g = groupAtPoint(s.x + s.width / 2, s.y + s.height / 2);
            const newGroupId = g ? groupRef(g) : null;
            if (s.group_id != newGroupId) s.group_id = newGroupId;
        });
    }

    /** Makes a group the only selection and opens its detail panel. */
    function selectGroup(g) {
        // Group selection is exclusive — clear step + connector selection.
        selectedStepIds.clear();
        selectedConnectorId = null;
        selectedGroupId = g.id || g.tempId;
        canvas.focus({ preventScroll: true });
        updateSelectionVisuals();
        showDetailForGroup(g);
    }

    /** Starts moving or resizing a group (resize from the corner handle), first tagging every step inside it so a move carries them along. */
    function onGroupMouseDown(e, group) {
        if (e.button !== 0) return;
        // Click-to-connect cares only about steps as targets — clicking
        // anything else (a group body, here) cancels the mode.
        if (clickConnectFromId != null) { cancelClickConnect(); e.stopPropagation(); e.preventDefault(); return; }
        // Resize handle? Start resize. Otherwise move.
        const isResize = e.target.classList.contains('pm-group-resize');
        e.stopPropagation();
        e.preventDefault();
        // Tag every visually-inside-a-group step with this group's id BEFORE we
        // start moving so the move loop can carry them along by their persisted
        // group_id. Catches pre-existing steps that were never officially tagged.
        autoAssignAllStepGroups();
        selectGroup(group);

        groupDragging = isResize
            ? { id: groupRef(group), mode: 'resize', startMouseX: e.clientX, startMouseY: e.clientY, startW: group.width, startH: group.height, moved: false }
            : { id: groupRef(group), mode: 'move',   startMouseX: e.clientX, startMouseY: e.clientY, startX: group.x, startY: group.y,         moved: false };
    }

    /** Moves the dragged group with its steps, or resizes it (at least 80x60), keeping the detail panel's numbers in step. */
    function onGroupDocMouseMove(e) {
        if (!groupDragging) return;
        const g = getGroup(groupDragging.id);
        if (!g) return;
        const dx = e.clientX - groupDragging.startMouseX;
        const dy = e.clientY - groupDragging.startMouseY;
        if (Math.abs(dx) + Math.abs(dy) > 2) groupDragging.moved = true;
        if (groupDragging.mode === 'move') {
            // Capture before/after group position to compute per-frame delta to
            // apply to contained steps (they ride along with the group).
            const oldX = g.x, oldY = g.y;
            g.x = Math.max(0, snap(groupDragging.startX + dx));
            g.y = Math.max(0, snap(groupDragging.startY + dy));
            const actualDx = g.x - oldX;
            const actualDy = g.y - oldY;
            if (actualDx !== 0 || actualDy !== 0) {
                steps.forEach(s => {
                    if (s.group_id != null && s.group_id == groupDragging.id) {
                        s.x = Math.max(0, snap(s.x + actualDx));
                        s.y = Math.max(0, snap(s.y + actualDy));
                        if (s.el) {
                            s.el.style.left = s.x + 'px';
                            s.el.style.top  = s.y + 'px';
                        }
                    }
                });
                renderConnectors();
            }
        } else {
            g.width  = Math.max(80, snap(groupDragging.startW + dx));
            g.height = Math.max(60, snap(groupDragging.startH + dy));
        }
        applyGroupStyle(g.el, g);
        // Reflect into open detail panel so the numeric inputs track the drag.
        if (selectedGroupId == groupDragging.id) {
            document.getElementById('detailGroupX').value = g.x;
            document.getElementById('detailGroupY').value = g.y;
            document.getElementById('detailGroupW').value = g.width;
            document.getElementById('detailGroupH').value = g.height;
        }
    }

    /** Ends a group drag - re-assigns lanes for steps carried by a move, or every step's group after a resize. */
    function onGroupDocMouseUp() {
        if (!groupDragging) return;
        if (groupDragging.moved) {
            // Steps that came along with a moved group may have entered new lane
            // bands; re-evaluate their lane_id from their new positions.
            const carriedStepIds = steps
                .filter(s => s.group_id != null && s.group_id == groupDragging.id)
                .map(s => s.id || s.tempId);
            if (groupDragging.mode === 'move' && carriedStepIds.length) {
                reassignStepLanes(carriedStepIds);
            }
            // Resize can pull steps outside the group's rectangle, so re-evaluate
            // group_id for every step (cheap; idempotent).
            if (groupDragging.mode === 'resize') {
                autoAssignAllStepGroups();
            }
            markDirty();
        }
        groupDragging = null;
    }

    /** Opens the detail panel's group section filled from the group. */
    function showDetailForGroup(g) {
        detailPanel.classList.add('open');
        document.getElementById('detailBodyStep').style.display = 'none';
        document.getElementById('detailBodyGroup').style.display = '';
        document.getElementById('detailTitle').textContent = t('process-mapper.detail.group_title');
        document.getElementById('detailGroupLabel').value = g.label || '';
        document.getElementById('detailGroupColor').value = g.color || '#e3f2fd';
        document.getElementById('detailGroupX').value = g.x;
        document.getElementById('detailGroupY').value = g.y;
        document.getElementById('detailGroupW').value = g.width;
        document.getElementById('detailGroupH').value = g.height;
        const useGrad = !!g.color2;
        const gradCb = document.getElementById('detailGroupGradient');
        const grad2  = document.getElementById('detailGroupColor2');
        gradCb.checked = useGrad;
        grad2.value = g.color2 || shade(g.color || '#e3f2fd', -40);
        grad2.style.display = useGrad ? '' : 'none';
        detailPanel.dataset.groupId = g.id || g.tempId;
        detailPanel.dataset.stepId = '';
    }

    /** Copies the detail panel's label, colours, position and size back onto the selected group. */
    function updateGroupFromDetail() {
        const id = detailPanel.dataset.groupId;
        if (!id) return;
        const g = getGroup(id);
        if (!g) return;
        g.label  = document.getElementById('detailGroupLabel').value;
        g.color  = document.getElementById('detailGroupColor').value;
        g.x      = parseInt(document.getElementById('detailGroupX').value, 10) || 0;
        g.y      = parseInt(document.getElementById('detailGroupY').value, 10) || 0;
        g.width  = Math.max(80, parseInt(document.getElementById('detailGroupW').value, 10) || 240);
        g.height = Math.max(60, parseInt(document.getElementById('detailGroupH').value, 10) || 160);

        const useGrad = document.getElementById('detailGroupGradient').checked;
        const grad2El = document.getElementById('detailGroupColor2');
        grad2El.style.display = useGrad ? '' : 'none';
        g.color2 = useGrad ? grad2El.value : null;

        if (g.el) applyGroupStyle(g.el, g);
        markDirty();
    }

    // =========================================================
    //  Lanes (swimlanes — structured with step ownership)
    // =========================================================

    /** The lane with this saved or temporary id. */
    function getLane(id) {
        return lanes.find(l => (l.id != null && l.id == id) || l.tempId == id);
    }

    /** A lane's saved id, or its temporary id when not yet saved. */
    function laneRef(lane) {
        return lane.id != null ? lane.id : lane.tempId;
    }

    /** The lanes sorted by display order, top to bottom. */
    function lanesOrdered() {
        return [...lanes].sort((a, b) => (a.display_order || 0) - (b.display_order || 0));
    }

    // Cache each lane's bandTop on the lane object after sorting. Run before any
    // hit-test or render pass that needs lane Y coordinates.
    function recomputeLaneBandTops() {
        let top = 0;
        for (const l of lanesOrdered()) {
            l._bandTop = top;
            top += l.height;
        }
    }

    /** The lane whose band contains this canvas y position, if any. */
    function laneAtY(y) {
        recomputeLaneBandTops();
        for (const l of lanes) {
            if (y >= l._bandTop && y < l._bandTop + l.height) return l;
        }
        return null;
    }

    /** Redraws every lane band behind everything else on the canvas, in order. */
    function renderLanes() {
        canvas.querySelectorAll('.pm-lane').forEach(el => el.remove());
        recomputeLaneBandTops();
        for (const l of lanesOrdered()) {
            l.el = createLaneEl(l);
            // Insert at the start of the canvas so lanes sit behind everything
            canvas.insertBefore(l.el, canvas.firstChild);
        }
        updateLaneSelectionVisuals();
    }

    /** Builds a lane band's element with its header (drag to reorder, click to select) and bottom divider (drag to resize). */
    function createLaneEl(lane) {
        const el = document.createElement('div');
        el.className = 'pm-lane';
        el.dataset.laneId = laneRef(lane);
        applyLaneStyle(el, lane);

        const header = document.createElement('div');
        header.className = 'pm-lane-header';
        header.textContent = lane.label || '(unnamed lane)';
        header.title = t('process-mapper.tips.reorder');
        header.addEventListener('mousedown', e => onLaneHeaderMouseDown(e, lane));
        el.appendChild(header);
        lane.headerEl = header;

        const divider = document.createElement('div');
        divider.className = 'pm-lane-divider';
        divider.title = t('process-mapper.tips.resize');
        divider.addEventListener('mousedown', e => onLaneDividerMouseDown(e, lane));
        el.appendChild(divider);

        return el;
    }

    /** Applies a lane's band position, height, fill and header label to its element. */
    function applyLaneStyle(el, lane) {
        el.style.top    = lane._bandTop + 'px';
        el.style.left   = '0px';
        el.style.width  = LANE_WIDTH + 'px';
        el.style.height = lane.height + 'px';
        el.style.background = fillStyle(lane.color || '#f5f7fa', lane.color2);
        const headerEl = el.querySelector('.pm-lane-header');
        if (headerEl) headerEl.textContent = lane.label || '(unnamed lane)';
    }

    /** Highlights the selected lane band. */
    function updateLaneSelectionVisuals() {
        canvas.querySelectorAll('.pm-lane').forEach(el => {
            el.classList.toggle('selected', el.dataset.laneId == selectedLaneId);
        });
    }

    /** Adds a new 180px lane at the bottom of the lane order and selects it. */
    function addLane() {
        if (!currentProcessId) { showToast(t('process-mapper.toast.no_process_open'), 'error'); return; }
        const tempId = nextTempId--;
        // Suggest a max(display_order)+1 so the new lane is placed at the bottom.
        const maxOrder = lanes.reduce((m, l) => Math.max(m, l.display_order || 0), -1);
        const lane = {
            tempId,
            label: 'Lane ' + (lanes.length + 1),
            color: '#f5f7fa',
            color2: null,
            display_order: maxOrder + 1,
            height: 180,
            el: null,
            headerEl: null,
            _bandTop: 0
        };
        lanes.push(lane);
        renderLanes();
        renderConnectors();
        selectLane(lane);
        canvasEmpty.style.display = 'none';
        markDirty();
    }

    /** Makes a lane the only selection and opens its detail panel. */
    function selectLane(lane) {
        // Exclusive single-select: clear step / connector / group selection.
        selectedStepIds.clear();
        selectedConnectorId = null;
        selectedGroupId = null;
        selectedLaneId = laneRef(lane);
        canvas.focus({ preventScroll: true });
        updateSelectionVisuals();
        showDetailForLane(lane);
    }

    /** Opens the detail panel's lane section filled from the lane. */
    function showDetailForLane(lane) {
        detailPanel.classList.add('open');
        document.getElementById('detailBodyStep').style.display = 'none';
        document.getElementById('detailBodyGroup').style.display = 'none';
        document.getElementById('detailBodyLane').style.display = '';
        document.getElementById('detailTitle').textContent = t('process-mapper.detail.lane_title');
        document.getElementById('detailLaneLabel').value = lane.label || '';
        document.getElementById('detailLaneColor').value = lane.color || '#f5f7fa';
        document.getElementById('detailLaneHeight').value = lane.height;
        document.getElementById('detailLaneOrder').value = lane.display_order;
        const useGrad = !!lane.color2;
        const gradCb = document.getElementById('detailLaneGradient');
        const grad2  = document.getElementById('detailLaneColor2');
        gradCb.checked = useGrad;
        grad2.value = lane.color2 || shade(lane.color || '#f5f7fa', -40);
        grad2.style.display = useGrad ? '' : 'none';
        detailPanel.dataset.laneId = laneRef(lane);
        detailPanel.dataset.stepId = '';
        detailPanel.dataset.groupId = '';
    }

    /** Copies the detail panel's label, colours, height and order back onto the selected lane, resizing or reordering it (contents move with it) and redrawing. */
    function updateLaneFromDetail() {
        const id = detailPanel.dataset.laneId;
        if (!id) return;
        const lane = getLane(id);
        if (!lane) return;

        lane.label = document.getElementById('detailLaneLabel').value;
        lane.color = document.getElementById('detailLaneColor').value;
        const newHeight = Math.max(80, parseInt(document.getElementById('detailLaneHeight').value, 10) || 180);
        const newOrder  = parseInt(document.getElementById('detailLaneOrder').value, 10);
        const useGrad = document.getElementById('detailLaneGradient').checked;
        const grad2El = document.getElementById('detailLaneColor2');
        grad2El.style.display = useGrad ? '' : 'none';
        lane.color2 = useGrad ? grad2El.value : null;

        if (newHeight !== lane.height) {
            resizeLaneTo(lane, newHeight);
        }
        if (!isNaN(newOrder) && newOrder !== lane.display_order) {
            reorderLaneTo(lane, newOrder);
        }
        renderLanes();
        renderAllSteps();
        renderConnectors();
        markDirty();
    }

    // Re-render only steps (cheap re-render that preserves selection visuals).
    function renderAllSteps() {
        canvas.querySelectorAll('.pm-step').forEach(el => el.remove());
        steps.forEach(s => {
            s.el = createStepEl(s);
            canvas.appendChild(s.el);
        });
        updateSelectionVisuals();
    }

    // Resize lane to `newHeight`. Everything visually below the lane's bottom
    // edge (steps and groups) shifts by the delta so the bottom half of the
    // canvas physically moves down/up with the divider. Visual position is
    // used as the shift criterion (matching how groups already worked) so
    // untagged or stale-tagged steps come along too. Existing lane_id values
    // are left untouched — the next lane drag's auto-tag pass will reconcile.
    function resizeLaneTo(lane, newHeight) {
        const newClamped = Math.max(80, newHeight);
        const delta = newClamped - lane.height;
        if (delta === 0) return;

        recomputeLaneBandTops();
        const laneBottom = lane._bandTop + lane.height;
        const stepsToShift = steps.filter(s => (s.y + s.height / 2) >= laneBottom);
        const groupsToShift = groups.filter(g => (g.y + g.height / 2) >= laneBottom);

        lane.height = newClamped;
        stepsToShift.forEach(s => {
            s.y = snap(s.y + delta);
        });
        groupsToShift.forEach(g => {
            g.y = snap(g.y + delta);
            if (g.el) applyGroupStyle(g.el, g);
        });
    }

    // Reorder lane to display_order = targetOrder. Steps and groups in every
    // affected lane are shifted so they stay anchored to their lane band.
    // Groups have no stored lane_id — their lane membership is derived on the
    // fly from their vertical centre at snapshot time.
    function reorderLaneTo(lane, targetOrder) {
        if (lanes.length < 2) { lane.display_order = 0; return; }

        // Snapshot each step's offset within its current lane before we move things.
        recomputeLaneBandTops();
        const stepYWithinLane = new Map(); // step.id|tempId -> { laneRef, yWithinLane }
        steps.forEach(s => {
            if (s.lane_id == null) return;
            const l = getLane(s.lane_id);
            if (!l) return;
            stepYWithinLane.set(s.id || s.tempId, { laneRef: s.lane_id, yWithinLane: s.y - l._bandTop });
        });

        // Same snapshot for groups, derived from each group's vertical centre.
        // Groups not currently inside any lane stay where they are (no entry).
        const groupYWithinLane = new Map();
        groups.forEach(g => {
            const lAt = laneAtY(g.y + g.height / 2);
            if (!lAt) return;
            groupYWithinLane.set(g.id || g.tempId, { laneRef: laneRef(lAt), yWithinLane: g.y - lAt._bandTop });
        });

        // Move dragged lane to its new slot.
        const ord = lanesOrdered().filter(l => laneRef(l) != laneRef(lane));
        const clamped = Math.max(0, Math.min(ord.length, targetOrder));
        ord.splice(clamped, 0, lane);
        ord.forEach((l, i) => { l.display_order = i; });

        // Recompute bandTops and reapply each step's + group's offset against
        // its lane's new bandTop.
        recomputeLaneBandTops();
        steps.forEach(s => {
            const meta = stepYWithinLane.get(s.id || s.tempId);
            if (!meta) return;
            const l = getLane(meta.laneRef);
            if (!l) return;
            s.y = snap(l._bandTop + meta.yWithinLane);
        });
        groups.forEach(g => {
            const meta = groupYWithinLane.get(g.id || g.tempId);
            if (!meta) return;
            const l = getLane(meta.laneRef);
            if (!l) return;
            g.y = snap(l._bandTop + meta.yWithinLane);
            if (g.el) applyGroupStyle(g.el, g);
        });
    }

    // Drag-to-reorder via the left-edge header. While dragging the header we
    // visually translate the lane element with the cursor; on mouseup we work
    // out which slot the cursor landed in and call reorderLaneTo().
    function onLaneHeaderMouseDown(e, lane) {
        if (e.button !== 0) return;
        if (clickConnectFromId != null) { cancelClickConnect(); e.stopPropagation(); e.preventDefault(); return; }
        e.stopPropagation();
        e.preventDefault();
        // Tag every visually-inside-a-lane step with its lane_id so the reorder
        // pass moves them too. Catches steps that were created before lanes
        // existed or that have stale/missing lane_id values.
        autoAssignAllStepLanes();
        selectLane(lane);
        laneDragging = {
            id: laneRef(lane),
            mode: 'reorder',
            startMouseY: e.clientY,
            origOrder: lane.display_order,
            moved: false
        };
        if (lane.el) lane.el.classList.add('pm-lane-dragging');
    }

    /** Starts resizing a lane from its bottom divider, first tagging every step with the lane it sits in. */
    function onLaneDividerMouseDown(e, lane) {
        if (e.button !== 0) return;
        if (clickConnectFromId != null) { cancelClickConnect(); e.stopPropagation(); e.preventDefault(); return; }
        e.stopPropagation();
        e.preventDefault();
        autoAssignAllStepLanes();
        selectLane(lane);
        laneDragging = {
            id: laneRef(lane),
            mode: 'resize',
            startMouseY: e.clientY,
            startHeight: lane.height,
            moved: false
        };
    }

    /** Resizes the dragged lane in grid steps, or reorders it by counting the lanes whose midline is above the cursor, redrawing as it goes. */
    function onLaneDocMouseMove(e) {
        if (!laneDragging) return;
        const lane = getLane(laneDragging.id);
        if (!lane) return;
        const dy = e.clientY - laneDragging.startMouseY;
        if (Math.abs(dy) > 2) laneDragging.moved = true;

        if (laneDragging.mode === 'resize') {
            // Snap the divider to the grid so the lane height changes in the
            // same 20px increments as the contents below. Without this, per-pixel
            // mousemoves produce per-pixel deltas that snap() rounds back to 0,
            // and the contents never move while the divider drifts away.
            const targetH = Math.max(80, snap(laneDragging.startHeight + dy));
            if (targetH !== lane.height) {
                resizeLaneTo(lane, targetH);
                renderLanes();
                renderAllSteps();
                renderConnectors();
                // Reflect in detail panel if open for this lane
                if (selectedLaneId == laneDragging.id) {
                    document.getElementById('detailLaneHeight').value = lane.height;
                }
            }
            return;
        }

        // Reorder: count how many non-dragged lanes have their visual midline
        // ABOVE the cursor — that's how many lanes should sit above the dragged
        // lane in the final order. Important: we accumulate `acc` for every lane
        // including the dragged one, because the dragged lane is still occupying
        // its visual slot until we commit the swap.
        const ord = lanesOrdered();
        const rect = canvas.getBoundingClientRect();
        const cursorY = e.clientY - rect.top + canvas.scrollTop;
        let targetOrder = 0;
        let acc = 0;
        for (const l of ord) {
            const mid = acc + l.height / 2;
            if (laneRef(l) != laneDragging.id && cursorY > mid) targetOrder++;
            acc += l.height;
        }
        if (targetOrder !== lane.display_order) {
            reorderLaneTo(lane, targetOrder);
            renderLanes();
            renderAllSteps();
            renderConnectors();
            if (selectedLaneId == laneDragging.id) {
                document.getElementById('detailLaneOrder').value = lane.display_order;
            }
        }
    }

    /** Ends a lane drag, marking the diagram changed if it actually moved. */
    function onLaneDocMouseUp() {
        if (!laneDragging) return;
        if (laneDragging.moved) markDirty();
        const lane = getLane(laneDragging.id);
        if (lane && lane.el) lane.el.classList.remove('pm-lane-dragging');
        laneDragging = null;
    }

    // Called after a step drag completes — auto-assign lane_id based on
    // where each moved step ended up.
    function reassignStepLanes(movedIds) {
        if (!lanes.length) return;
        movedIds.forEach(sid => {
            const s = getStep(sid);
            if (!s) return;
            // Use the step's vertical centre for the hit test so a step
            // straddling a divider settles into whichever lane holds its middle.
            const lane = laneAtY(s.y + (s.height / 2));
            const newLaneId = lane ? laneRef(lane) : null;
            if (s.lane_id != newLaneId) s.lane_id = newLaneId;
        });
    }

    // Scan every step on the canvas and assign lane_id based on where it visually
    // sits. Run at the start of any lane drag so steps that *look* like they belong
    // to a lane (but never got tagged — e.g. steps that pre-existed the lanes, or
    // were dragged in before lanes existed) come along for the ride during reorder
    // and resize. Cheap and idempotent.
    function autoAssignAllStepLanes() {
        if (!lanes.length) return;
        recomputeLaneBandTops();
        steps.forEach(s => {
            const lane = laneAtY(s.y + (s.height / 2));
            const newLaneId = lane ? laneRef(lane) : null;
            if (s.lane_id != newLaneId) s.lane_id = newLaneId;
        });
    }

    /** Removes the selected lane - its steps keep their place but lose the lane, and the contents of the lanes below move up to close the gap. */
    function deleteSelectedLane() {
        if (!selectedLaneId) return;
        const lane = getLane(selectedLaneId);
        if (!lane) return;
        // Steps that belonged to this lane lose their lane assignment but keep their position.
        steps.forEach(s => {
            if (s.lane_id != null && s.lane_id == selectedLaneId) s.lane_id = null;
        });
        // Lanes below shift up by the deleted lane's height — steps and groups
        // in those lanes follow so they stay anchored to their bands.
        recomputeLaneBandTops();
        const ord = lanesOrdered();
        const myIdx = ord.findIndex(l => laneRef(l) == selectedLaneId);
        const idsBelow = new Set(ord.slice(myIdx + 1).map(l => laneRef(l)));
        const shift = -lane.height;
        const groupsToShift = groups.filter(g => {
            const lAt = laneAtY(g.y + g.height / 2);
            return lAt && idsBelow.has(laneRef(lAt));
        });
        steps.forEach(s => {
            if (s.lane_id != null && idsBelow.has(s.lane_id)) {
                s.y = snap(s.y + shift);
            }
        });
        groupsToShift.forEach(g => {
            g.y = snap(g.y + shift);
            if (g.el) applyGroupStyle(g.el, g);
        });
        // Remove the lane and renumber display_order
        lanes = lanes.filter(l => laneRef(l) != selectedLaneId);
        lanesOrdered().forEach((l, i) => { l.display_order = i; });
        selectedLaneId = null;
        closeDetail();
        renderLanes();
        renderAllSteps();
        renderConnectors();
        markDirty();
    }

    /** Adds a connector between two steps unless one already joins them in either direction. */
    function addConnector(fromId, toId) {
        // Check for duplicate
        const exists = connectors.some(c =>
            (c.fromId == fromId && c.toId == toId) ||
            (c.fromId == toId && c.toId == fromId)
        );
        if (exists) return;

        const tempId = nextTempId--;
        connectors.push({ tempId, fromId: +fromId, toId: +toId, label: '' });
        renderConnectors();
        markDirty();
    }

    /** Deletes whatever is selected - a sticky note, lane, group (its steps stay), connector, or the selected steps with their connectors. */
    function deleteSelected() {
        if (selectedAnnotationId != null) {
            const a = getAnnotation(selectedAnnotationId);
            if (a && a.el) a.el.remove();
            annotations = annotations.filter(an => annotationRef(an) != selectedAnnotationId);
            selectedAnnotationId = null;
            closeDetail();
            markDirty();
            return;
        }
        if (selectedLaneId) {
            deleteSelectedLane();
            return;
        }
        if (selectedGroupId) {
            const g = getGroup(selectedGroupId);
            if (g && g.el) g.el.remove();
            // Steps that belonged to this group lose their group assignment but keep their position.
            steps.forEach(s => {
                if (s.group_id != null && s.group_id == selectedGroupId) s.group_id = null;
            });
            groups = groups.filter(gr => groupRef(gr) != selectedGroupId);
            selectedGroupId = null;
            closeDetail();
            markDirty();
            return;
        }
        if (selectedConnectorId) {
            connectors = connectors.filter(c => (c.id || c.tempId) != selectedConnectorId);
            selectedConnectorId = null;
            renderConnectors();
            markDirty();
            return;
        }

        if (selectedStepIds.size === 0) return;

        selectedStepIds.forEach(sid => {
            const s = getStep(sid);
            if (s && s.el) s.el.remove();
            // Remove connectors attached to this step
            connectors = connectors.filter(c => c.fromId != sid && c.toId != sid);
        });
        steps = steps.filter(s => !selectedStepIds.has(s.id || s.tempId));
        selectedStepIds.clear();
        updateSelectionVisuals();
        renderConnectors();
        closeDetail();
        markDirty();
    }

    // =========================================================
    //  Selection
    // =========================================================
    function updateSelectionVisuals() {
        canvas.querySelectorAll('.pm-step').forEach(el => {
            const sid = el.dataset.stepId;
            el.classList.toggle('selected', selectedStepIds.has(+sid) || selectedStepIds.has(parseInt(sid)));
        });
        canvas.querySelectorAll('.pm-group').forEach(el => {
            el.classList.toggle('selected', el.dataset.groupId == selectedGroupId);
        });
        canvas.querySelectorAll('.pm-lane').forEach(el => {
            el.classList.toggle('selected', el.dataset.laneId == selectedLaneId);
        });
        canvas.querySelectorAll('.pm-annotation').forEach(el => {
            el.classList.toggle('selected', el.dataset.annId == selectedAnnotationId);
        });
        renderConnectors();
    }

    /** Makes a connector the only selection and closes the detail panel. */
    function selectConnector(c) {
        selectedStepIds.clear();
        selectedConnectorId = c.id || c.tempId;
        canvas.focus({ preventScroll: true });
        updateSelectionVisuals();
        closeDetail();
    }

    // =========================================================
    //  Detail panel
    // =========================================================
    function showDetailForStep(step) {
        detailPanel.classList.add('open');
        document.getElementById('detailLabel').value = step.label;
        document.getElementById('detailType').value = step.type;
        document.getElementById('detailColor').value = step.color;
        document.getElementById('detailDescription').value = step.description || '';
        document.getElementById('detailUrl').value = step.url || '';
        document.getElementById('detailX').value = step.x;
        document.getElementById('detailY').value = step.y;
        const useGrad = !!step.color2;
        const gradCb = document.getElementById('detailGradient');
        const grad2  = document.getElementById('detailColor2');
        gradCb.checked = useGrad;
        grad2.value = step.color2 || shade(step.color || '#0078d4', -40);
        grad2.style.display = useGrad ? '' : 'none';
        detailPanel.dataset.stepId = step.id || step.tempId;

        // Show connectors related to this step
        const sid = step.id || step.tempId;
        const related = connectors.filter(c => c.fromId == sid || c.toId == sid);
        const container = document.getElementById('detailConnectors');
        if (!related.length) {
            container.innerHTML = '<div style="color: #999; font-size: var(--font-size-sm, 12px);">' + t('process-mapper.detail.no_connectors') + '</div>';
        } else {
            container.innerHTML = related.map(c => {
                const cid = c.id || c.tempId;
                const other = c.fromId == sid ? getStep(c.toId) : getStep(c.fromId);
                const dir = c.fromId == sid ? '&rarr;' : '&larr;';
                const otherName = other ? (other.label || '(unnamed)') : '?';
                return `<div class="pm-detail-connector">
                    <span>${dir} ${esc(otherName)}</span>
                    <input type="text" value="${esc(c.label)}" placeholder="Label..." onchange="PM.updateConnectorLabel(${cid}, this.value)">
                    <button class="pm-conn-delete" onclick="PM.removeConnector(${cid})">&times;</button>
                </div>`;
            }).join('');
        }
    }

    /** Closes the detail panel and resets it to the step section. */
    function closeDetail() {
        detailPanel.classList.remove('open');
        detailPanel.dataset.stepId = '';
        detailPanel.dataset.groupId = '';
        detailPanel.dataset.laneId = '';
        detailPanel.dataset.annId = '';
        document.getElementById('detailBodyStep').style.display = '';
        document.getElementById('detailBodyGroup').style.display = 'none';
        document.getElementById('detailBodyLane').style.display = 'none';
        const annBody = document.getElementById('detailBodyAnnotation');
        if (annBody) annBody.style.display = 'none';
        document.getElementById('detailTitle').textContent = t('process-mapper.detail.step_title');
    }

    /** Copies the detail panel's label, type, colours, description, link and position back onto the selected step and redraws it. */
    function updateStepFromDetail() {
        const sid = detailPanel.dataset.stepId;
        if (!sid) return;
        const step = getStep(+sid);
        if (!step) return;

        step.label = document.getElementById('detailLabel').value;
        step.type = document.getElementById('detailType').value;
        step.color = document.getElementById('detailColor').value;
        step.description = document.getElementById('detailDescription').value;
        step.url = (document.getElementById('detailUrl').value || '').trim();
        step.x = snap(+document.getElementById('detailX').value || 0);
        step.y = snap(+document.getElementById('detailY').value || 0);

        const useGrad = document.getElementById('detailGradient').checked;
        const grad2El = document.getElementById('detailColor2');
        grad2El.style.display = useGrad ? '' : 'none';
        step.color2 = useGrad ? grad2El.value : null;

        // Re-render step element
        if (step.el) step.el.remove();
        step.el = createStepEl(step);
        canvas.appendChild(step.el);
        if (selectedStepIds.has(step.id || step.tempId)) {
            step.el.classList.add('selected');
        }
        renderConnectors();
        markDirty();
    }

    /** Keeps the detail panel's X and Y boxes in step with the selected step while it moves. */
    function updateDetailPosition() {
        const sid = detailPanel.dataset.stepId;
        if (!sid) return;
        const step = getStep(+sid);
        if (!step) return;
        document.getElementById('detailX').value = step.x;
        document.getElementById('detailY').value = step.y;
    }

    /** Sets a connector's label from the detail panel. */
    function updateConnectorLabel(cid, value) {
        const c = connectors.find(c => (c.id || c.tempId) == cid);
        if (c) {
            c.label = value;
            renderConnectors();
            markDirty();
        }
    }

    /** Deletes a connector from the detail panel's list and refreshes the list. */
    function removeConnector(cid) {
        connectors = connectors.filter(c => (c.id || c.tempId) != cid);
        renderConnectors();
        // Refresh detail panel connector list
        const sid = detailPanel.dataset.stepId;
        if (sid) {
            const step = getStep(+sid);
            if (step) showDetailForStep(step);
        }
        markDirty();
    }

    /** Edits a connector's label in place with a small text box at its midpoint; Enter or leaving the box keeps it, Escape cancels. */
    function editConnectorLabel(c, mx, my) {
        const input = document.createElement('input');
        input.type = 'text';
        input.className = 'pm-rename-input';
        input.value = c.label;
        input.style.left = (mx - 60) + 'px';
        input.style.top = (my - 14) + 'px';
        input.style.width = '120px';
        input.style.height = '28px';

        /** Writes the typed label back to the connector, removes the text box and redraws. */
        const finish = () => {
            c.label = input.value;
            input.remove();
            renderConnectors();
            markDirty();
        };

        input.addEventListener('blur', finish);
        input.addEventListener('keydown', e => {
            if (e.key === 'Enter') input.blur();
            if (e.key === 'Escape') { input.value = c.label; input.blur(); }
        });

        canvas.appendChild(input);
        input.focus();
        input.select();
    }

    // =========================================================
    //  Toolbar
    // =========================================================
    function bindToolbar() {
        document.querySelectorAll('.pm-tool-btn[data-type]').forEach(btn => {
            btn.addEventListener('click', () => addStep(btn.dataset.type));
        });

        document.getElementById('connectBtn').addEventListener('click', function() {
            connectMode = !connectMode;
            this.classList.toggle('active', connectMode);
        });
    }

    // =========================================================
    //  Save
    // =========================================================
    // `isAutosave` controls toast suppression and re-scheduling on retry.
    async function save(isAutosave = false) {
        if (!currentProcessId) {
            if (!isAutosave) showToast(t('process-mapper.toast.no_process_open'), 'error');
            return;
        }
        if (saveInFlight) return;
        saveInFlight = true;
        clearTimeout(autosaveTimer);
        setStatus('saving');
        const startedAt = Date.now();

        // Capture the current selection by *stable identity* (position / order)
        // so we can re-find the equivalent entity after openProcess() reloads
        // with fresh real IDs. tempId-based selectedIds become stale after the
        // reload, so this is how the detail panel survives autosave.
        let prevSelection = null;
        if (selectedStepIds.size === 1) {
            const sid = [...selectedStepIds][0];
            const s = getStep(sid);
            if (s) prevSelection = { type: 'step', x: s.x, y: s.y };
        } else if (selectedGroupId) {
            const g = getGroup(selectedGroupId);
            if (g) prevSelection = { type: 'group', x: g.x, y: g.y, width: g.width, height: g.height };
        } else if (selectedLaneId) {
            const l = getLane(selectedLaneId);
            if (l) prevSelection = { type: 'lane', display_order: l.display_order };
        } else if (selectedAnnotationId != null) {
            const a = getAnnotation(selectedAnnotationId);
            if (a) prevSelection = { type: 'annotation', x: a.x, y: a.y, width: a.width, height: a.height };
        }

        const title = processes.find(p => p.id == currentProcessId)?.title || 'Untitled';
        const payload = {
            id: currentProcessId,
            title,
            steps: steps.map(s => ({
                id: s.id || null,
                tempId: s.tempId || null,
                type: s.type,
                label: s.label,
                description: s.description,
                url: s.url || null,
                x: s.x,
                y: s.y,
                width: s.width,
                height: s.height,
                color: s.color,
                color2: s.color2 || null,
                lane_id: s.lane_id != null ? s.lane_id : null,
                group_id: s.group_id != null ? s.group_id : null
            })),
            connectors: connectors.map(c => ({
                id: c.id || null,
                from_step_id: c.fromId,
                to_step_id: c.toId,
                label: c.label
            })),
            groups: groups.map(g => ({
                id: g.id || null,
                tempId: g.tempId || null,
                label: g.label,
                color: g.color,
                color2: g.color2 || null,
                x: g.x,
                y: g.y,
                width: g.width,
                height: g.height
            })),
            lanes: lanes.map(l => ({
                id: l.id || null,
                tempId: l.tempId || null,
                label: l.label,
                color: l.color,
                color2: l.color2 || null,
                display_order: l.display_order,
                height: l.height
            })),
            annotations: annotations.map(a => ({
                id: a.id || null,
                tempId: a.tempId || null,
                text:   a.text || '',
                x:      a.x,
                y:      a.y,
                width:  a.width,
                height: a.height,
                color:  a.color,
                color2: a.color2 || null
            }))
        };

        let ok = false;
        let errMsg = '';
        let newId = null;
        try {
            const r = await fetch(API_BASE + 'save.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            });
            const d = await r.json();
            if (d.success) {
                ok = true;
                newId = d.id;
            } else {
                errMsg = d.error || 'Failed to save';
            }
        } catch (e) {
            errMsg = 'Network error';
        }

        // Keep "Saving…" visible for at least MIN_SAVING_VISIBLE_MS so users
        // can actually see that something happened on fast saves.
        const elapsed = Date.now() - startedAt;
        if (elapsed < MIN_SAVING_VISIBLE_MS) {
            await new Promise(r => setTimeout(r, MIN_SAVING_VISIBLE_MS - elapsed));
        }

        if (ok) {
            dirty = false;
            saveInFlight = false;
            // Reload to get real IDs (temp negative IDs from newly-added steps
            // need replacing with the server's auto-increment values).
            // preserveDetail=true keeps the panel open; we restore the selection
            // below using the identity captured before the save ran.
            await openProcess(newId, true);

            // Restore selection against the reloaded data.
            if (prevSelection) {
                if (prevSelection.type === 'step') {
                    const s = steps.find(st => st.x == prevSelection.x && st.y == prevSelection.y);
                    if (s) {
                        selectedStepIds.clear();
                        selectedStepIds.add(s.id || s.tempId);
                        showDetailForStep(s);
                        updateSelectionVisuals();
                    } else {
                        closeDetail();
                    }
                } else if (prevSelection.type === 'group') {
                    const g = groups.find(gr =>
                        gr.x == prevSelection.x && gr.y == prevSelection.y &&
                        gr.width == prevSelection.width && gr.height == prevSelection.height
                    );
                    if (g) {
                        selectedGroupId = groupRef(g);
                        showDetailForGroup(g);
                        updateSelectionVisuals();
                    } else {
                        closeDetail();
                    }
                } else if (prevSelection.type === 'lane') {
                    const l = lanes.find(la => la.display_order == prevSelection.display_order);
                    if (l) {
                        selectedLaneId = laneRef(l);
                        showDetailForLane(l);
                        updateSelectionVisuals();
                    } else {
                        closeDetail();
                    }
                } else if (prevSelection.type === 'annotation') {
                    const a = annotations.find(an =>
                        an.x == prevSelection.x && an.y == prevSelection.y &&
                        an.width == prevSelection.width && an.height == prevSelection.height
                    );
                    if (a) {
                        selectedAnnotationId = annotationRef(a);
                        showDetailForAnnotation(a);
                        updateSelectionVisuals();
                    } else {
                        closeDetail();
                    }
                }
            }

            // openProcess resets dirty + status, so set the "Saved" status AFTER it.
            setStatus('saved');
            if (!isAutosave) showToast(t('process-mapper.toast.saved'), 'success');
            // If edits arrived during the save, schedule another autosave.
            if (autosaveOn && dirty) scheduleAutosave();
        } else {
            saveInFlight = false;
            setStatus('failed');
            if (!isAutosave) showToast(errMsg, 'error');
        }
    }

    // =========================================================
    //  Helpers
    // =========================================================
    function getStep(id) {
        return steps.find(s => s.id == id || s.tempId == id);
    }

    /** Removes every step, connector, group, lane and sticky note from the canvas and the in-memory diagram, clears all selections and a pending cut, and resets the changed flag. */
    function clearCanvas() {
        canvas.querySelectorAll('.pm-step').forEach(el => el.remove());
        canvas.querySelectorAll('.pm-group').forEach(el => el.remove());
        canvas.querySelectorAll('.pm-lane').forEach(el => el.remove());
        canvas.querySelectorAll('.pm-annotation').forEach(el => el.remove());
        svg.querySelectorAll('.pm-connector-group').forEach(g => g.remove());
        steps = [];
        connectors = [];
        groups = [];
        lanes = [];
        annotations = [];
        selectedStepIds.clear();
        selectedConnectorId = null;
        selectedGroupId = null;
        selectedLaneId = null;
        selectedAnnotationId = null;
        // Drop the clipboard's visual cue if the cut step is on its way out.
        if (stepClipboard && stepClipboard.mode === 'cut') stepClipboard = null;
        dirty = false;
    }

    // =========================================================
    //  Export — Mermaid
    // =========================================================
    // Generates Mermaid flowchart markup from the current process state.
    // Lanes become `subgraph` blocks (LR direction so lanes stack vertically
    // like horizontal swimlanes). Step types map to classic Mermaid shapes
    // for maximum renderer compatibility. Groups are *not* exported — Mermaid
    // only has subgraphs and we're already using those for lanes; nesting
    // would look messy. Hand-placed positions, colours, and gradients don't
    // survive — Mermaid auto-layouts.
    function exportToMermaid() {
        // Escape a label for use inside a Mermaid quoted string.
        const escLabel = (text) => String(text || '')
            .replace(/&/g, '&amp;')
            .replace(/"/g, '&quot;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/\r?\n/g, '<br/>');

        /** A step's Mermaid node id - s plus its saved id, or st plus its temporary id. */
        const nodeId = (step) => 's' + (step.id != null ? step.id : ('t' + Math.abs(step.tempId)));

        // Map each Process Mapper shape to its closest Mermaid v10 flowchart
        // syntax. Mermaid doesn't have a 1:1 for every shape — cloud and
        // document collapse onto nearby classic shapes (circle, parallelogram).
        const nodeDef = (step) => {
            const label = escLabel(step.label || '(unnamed)');
            const id = nodeId(step);
            switch (shapeForSlug(step.type)) {
                case 'rectangle':     return `${id}["${label}"]`;
                case 'rounded':       return `${id}("${label}")`;
                case 'pill':          return `${id}(["${label}"])`;
                case 'circle':        return `${id}(("${label}"))`;
                case 'cylinder':      return `${id}[("${label}")]`;
                case 'subroutine':    return `${id}[["${label}"]]`;
                case 'diamond':       return `${id}{"${label}"}`;
                case 'hexagon':       return `${id}{{"${label}"}}`;
                case 'parallelogram': return `${id}[/"${label}"/]`;
                case 'trapezoid':     return `${id}[/"${label}"\\]`;
                case 'document':      return `${id}[/"${label}"/]`; // parallelogram is closest classic Mermaid shape
                case 'cloud':         return `${id}(("${label}"))`; // circle is closest classic Mermaid shape
                default:              return `${id}["${label}"]`;
            }
        };

        const lines = ['flowchart LR'];

        // Group steps by lane_id (null bucket for unlaned steps).
        const stepsByLane = new Map();
        const unlanedSteps = [];
        steps.forEach(s => {
            if (s.lane_id != null) {
                if (!stepsByLane.has(s.lane_id)) stepsByLane.set(s.lane_id, []);
                stepsByLane.get(s.lane_id).push(s);
            } else {
                unlanedSteps.push(s);
            }
        });

        // Emit one subgraph per lane in display order.
        const sortedLanes = [...lanes].sort((a, b) => (a.display_order || 0) - (b.display_order || 0));
        for (const l of sortedLanes) {
            const ref = laneRef(l);
            const laneSteps = stepsByLane.get(ref) || [];
            lines.push(`    subgraph lane${Math.abs(ref)}["${escLabel(l.label || '(unnamed lane)')}"]`);
            for (const s of laneSteps) {
                lines.push(`        ${nodeDef(s)}`);
            }
            lines.push('    end');
        }

        // Top-level steps (no lane).
        for (const s of unlanedSteps) {
            lines.push(`    ${nodeDef(s)}`);
        }

        // Connectors — Mermaid resolves IDs across subgraph boundaries.
        for (const c of connectors) {
            const from = getStep(c.fromId);
            const to   = getStep(c.toId);
            if (!from || !to) continue;
            const lbl = c.label ? escLabel(c.label) : '';
            if (lbl) {
                lines.push(`    ${nodeId(from)} -->|"${lbl}"| ${nodeId(to)}`);
            } else {
                lines.push(`    ${nodeId(from)} --> ${nodeId(to)}`);
            }
        }

        return lines.join('\n');
    }

    // Open the export modal in its default state: the three-tile format
    // chooser is visible; the Mermaid markup is collapsed until the user
    // picks "Mermaid".
    function openExportModal() {
        if (!currentProcessId) { showToast(t('process-mapper.toast.no_process_open'), 'error'); return; }
        document.getElementById('pmExportMermaid').style.display = 'none';
        document.querySelector('#exportModal .pm-export-options').style.display = '';
        document.getElementById('exportModal').style.display = 'flex';
    }

    /** Closes the export dialog and resets its Copy button. */
    function closeExportModal() {
        document.getElementById('exportModal').style.display = 'none';
        const btn = document.getElementById('exportCopyBtn');
        if (btn) {
            btn.textContent = t('common.copy');
            btn.classList.remove('pm-modal-btn-copied');
        }
    }

    // Reveal the Mermaid markup view inside the modal — generates and
    // pre-selects the text so the user can Ctrl-C straight away.
    function showMermaid() {
        const markup = exportToMermaid();
        document.getElementById('exportText').value = markup;
        document.querySelector('#exportModal .pm-export-options').style.display = 'none';
        document.getElementById('pmExportMermaid').style.display = '';
        setTimeout(() => {
            const ta = document.getElementById('exportText');
            ta.focus();
            ta.select();
        }, 0);
    }

    /** Copies the Mermaid markup to the clipboard, showing "Copied" for two seconds; if the copy is refused it selects the text for Ctrl+C instead. */
    async function copyExport() {
        const text = document.getElementById('exportText').value;
        const btn = document.getElementById('exportCopyBtn');
        try {
            // copyToClipboard(), not navigator.clipboard directly - see clipboard.js.
            if (!(await copyToClipboard(text))) throw new Error('copy refused');
            btn.textContent = t('process-mapper.export_modal.copied');
            btn.classList.add('pm-modal-btn-copied');
            setTimeout(() => {
                btn.textContent = t('common.copy');
                btn.classList.remove('pm-modal-btn-copied');
            }, 2000);
        } catch (e) {
            // Fallback: select the textarea so the user can Ctrl-C.
            document.getElementById('exportText').select();
            showToast(t('process-mapper.toast.copy_failed'), 'error');
        }
    }

    // =========================================================
    //  Export — PNG / PDF (raster via html2canvas)
    // =========================================================
    // Captures the canvas at 2× resolution, packages as either a PNG file
    // or a paper-sized PDF. Same vendor libraries Network Mapper uses
    // (#257) — html2canvas for the raster, the shared PDF writer for the document wrap.

    // Slugify the current process title for the download filename.
    function exportFilename(ext) {
        const proc = processes.find(p => p.id == currentProcessId);
        const title = (proc && proc.title) ? proc.title : 'process';
        const slug = String(title)
            .replace(/[^a-z0-9._-]+/gi, '-')
            .replace(/^-+|-+$/g, '')
            .toLowerCase();
        return (slug || 'process') + '.' + ext;
    }

    // Bounding box of everything worth capturing — steps, groups, and the
    // visible footprint of lanes if any are defined. Padded by 40px so the
    // export doesn't feel cramped at the edges.
    function computeExportRect() {
        const PAD = 40;
        if (!steps.length && !groups.length && !lanes.length) return null;

        let minX = Infinity, minY = Infinity, maxX = 0, maxY = 0;
        steps.forEach(s => {
            if (s.x < minX) minX = s.x;
            if (s.y < minY) minY = s.y;
            if (s.x + s.width  > maxX) maxX = s.x + s.width;
            if (s.y + s.height > maxY) maxY = s.y + s.height;
        });
        groups.forEach(g => {
            if (g.x < minX) minX = g.x;
            if (g.y < minY) minY = g.y;
            if (g.x + g.width  > maxX) maxX = g.x + g.width;
            if (g.y + g.height > maxY) maxY = g.y + g.height;
        });

        // If lanes are present, start at x=0 / y=0 so the lane headers and
        // top of the first lane aren't cropped. Lanes stack top-to-bottom
        // from y=0 to y=sum(heights); cap maxY at that total so trailing
        // empty lane area still appears.
        if (lanes.length) {
            minX = 0;
            minY = 0;
            const totalLaneH = lanes.reduce((s, l) => s + (l.height || 0), 0);
            if (totalLaneH > maxY) maxY = totalLaneH;
        }

        if (!isFinite(minX)) return null;
        const x = Math.max(0, minX - PAD);
        const y = Math.max(0, minY - PAD);
        return { x, y, width: (maxX + PAD) - x, height: (maxY + PAD) - y };
    }

    // Snapshot the canvas via html2canvas. Stashes scroll state + canvas
    // dimensions and restores them afterwards, even if the capture throws.
    //
    // The catch with `.pm-canvas`: it's a scroll container (`overflow: auto`)
    // which means html2canvas treats its viewport box as the rendering
    // bounds — anything reachable only by scrolling sideways is clipped
    // (the bug Ed hit). The fix is to temporarily expand the canvas to the
    // full content size and switch overflow to visible so the export rect
    // sits entirely inside the rendered box. Restore in `finally`.
    async function captureCanvas() {
        if (typeof html2canvas !== 'function') {
            showToast(t('process-mapper.toast.export_lib_missing'), 'error');
            return null;
        }
        const rect = computeExportRect();
        if (!rect) {
            showToast(t('process-mapper.toast.export_empty'), 'error');
            return null;
        }

        const stashed = {
            scrollLeft: canvas.scrollLeft,
            scrollTop:  canvas.scrollTop,
            cssWidth:    canvas.style.width,
            cssHeight:   canvas.style.height,
            cssOverflow: canvas.style.overflow,
            cssFlex:     canvas.style.flex,
            svgWidth:    svg.getAttribute('width'),
            svgHeight:   svg.getAttribute('height'),
        };

        // Expand the canvas so its CSS box covers everything in `rect` plus
        // existing scroll extent — html2canvas's render bounds follow the
        // element's computed box, so it only sees what physically fits there.
        // `.pm-canvas-wrap` has `overflow: hidden`, so the visual oversize is
        // clipped from the user's view during the brief capture window.
        const fullW = Math.max(canvas.scrollWidth,  rect.x + rect.width);
        const fullH = Math.max(canvas.scrollHeight, rect.y + rect.height);
        canvas.classList.add('is-exporting');
        canvas.style.flex     = '0 0 auto';   // break out of the flex:1 in pm-canvas-wrap
        canvas.style.width    = fullW + 'px';
        canvas.style.height   = fullH + 'px';
        canvas.style.overflow = 'visible';
        // Pin the connector SVG to the expanded size so connectors outside
        // the original viewport draw — width:100% via CSS would track but
        // some browsers compute it from the scroll viewport, not the new box.
        svg.setAttribute('width',  String(fullW));
        svg.setAttribute('height', String(fullH));
        canvas.scrollLeft = 0;
        canvas.scrollTop  = 0;

        try {
            const out = await html2canvas(canvas, {
                x: rect.x,
                y: rect.y,
                width:  rect.width,
                height: rect.height,
                scale: 2,                   // 2× for crisp print/PDF output
                backgroundColor: '#ffffff', // explicit white — overrides the dot-grid
                logging: false,
                useCORS: true,
            });
            return { canvas: out, rect };
        } catch (err) {
            showToast(t('process-mapper.toast.export_failed') + ' ' + (err && err.message ? err.message : ''), 'error');
            return null;
        } finally {
            canvas.classList.remove('is-exporting');
            canvas.style.width    = stashed.cssWidth;
            canvas.style.height   = stashed.cssHeight;
            canvas.style.overflow = stashed.cssOverflow;
            canvas.style.flex     = stashed.cssFlex;
            if (stashed.svgWidth  != null) svg.setAttribute('width',  stashed.svgWidth);
            else                            svg.removeAttribute('width');
            if (stashed.svgHeight != null) svg.setAttribute('height', stashed.svgHeight);
            else                            svg.removeAttribute('height');
            canvas.scrollLeft = stashed.scrollLeft;
            canvas.scrollTop  = stashed.scrollTop;
        }
    }

    /** Captures the diagram at 2x and downloads it as a PNG named after the process. */
    async function exportToPng() {
        if (!currentProcessId) { showToast(t('process-mapper.toast.no_process_open'), 'error'); return; }
        closeExportModal();
        const result = await captureCanvas();
        if (!result) return;
        const link = document.createElement('a');
        link.download = exportFilename('png');
        link.href = result.canvas.toDataURL('image/png');
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
        showToast(t('process-mapper.toast.png_exported'), 'success');
    }

    /** Captures the diagram and downloads it as an A4 PDF, landscape or portrait to match its shape, scaled to fit inside a 24pt margin. */
    async function exportToPdf() {
        if (!currentProcessId) { showToast(t('process-mapper.toast.no_process_open'), 'error'); return; }
        // The shared PDF writer (assets/js/pdf-writer.js - GH #254).
        if (!window.FitsmPdf) {
            showToast(t('process-mapper.toast.export_lib_missing'), 'error');
            return;
        }
        closeExportModal();
        const result = await captureCanvas();
        if (!result) return;

        // Pick the PDF page orientation by aspect ratio of the captured rect
        // so the diagram fills the page in its natural reading direction.
        const orientation = (result.rect.width > result.rect.height) ? 'l' : 'p';
        const doc = await FitsmPdf.create({ orientation, unit: 'pt', format: 'a4' });
        const pageW = doc.internal.pageSize.getWidth();
        const pageH = doc.internal.pageSize.getHeight();

        // Fit-to-page with proportional scaling so big diagrams don't get
        // stretched. 24pt margin on each side keeps the content off the edge.
        const MARGIN = 24;
        const availW = pageW - MARGIN * 2;
        const availH = pageH - MARGIN * 2;
        const imgW = result.canvas.width;
        const imgH = result.canvas.height;
        const scale = Math.min(availW / imgW, availH / imgH);
        const drawW = imgW * scale;
        const drawH = imgH * scale;
        const drawX = (pageW - drawW) / 2;
        const drawY = (pageH - drawH) / 2;
        doc.addImage(result.canvas.toDataURL('image/png'), 'PNG', drawX, drawY, drawW, drawH);
        await doc.save(exportFilename('pdf'));
        showToast(t('process-mapper.toast.pdf_exported'), 'success');
    }

    /** Escapes text for safe use in HTML. */
    // TRAP: textContent -> innerHTML escapes < > & but NOT quotes, so on its
    // own it is unsafe inside an attribute - a connector label in value="",
    // the sidebar's aria-label (#202).
    // The two replaces make it safe in an attribute as well as in text.
    function esc(str) {
        const div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    // =========================================================
    //  Boot
    // =========================================================
    document.addEventListener('DOMContentLoaded', init);

    /**
     * Documents attached to the PROCESS (discussion #76).
     *
     * ⚠️ Not the step detail panel. That one belongs to whatever step is
     * selected, and a process's own documents — the signed-off procedure, the
     * policy it implements — belong to the process whether a step is selected or
     * not. So this is its own slide-in, opened from the toolbar.
     */
    function toggleProcessDocs() {
        const panel = document.getElementById('processDocsPanel');
        if (!panel) return;
        if (panel.classList.contains('open')) { panel.classList.remove('open'); return; }
        if (!currentProcessId) return;              // nothing open to attach to
        panel.classList.add('open');
        if (window.FreeITSMDocuments) {
            FreeITSMDocuments.mount(document.getElementById('processDocuments'), {
                parentType: 'process',
                parentId:   currentProcessId,
                apiBase:    '../api/documents/'
            });
        }
    }
    /** Closes the process documents panel. */
    function closeProcessDocs() {
        const panel = document.getElementById('processDocsPanel');
        if (panel) panel.classList.remove('open');
    }

    // Public API
    return {
        createProcess, closeNewProcess, submitNewProcess,
        deleteProcess, openProcess,
        filterProcesses, save, deleteSelected,
        closeDetail, updateStepFromDetail,
        toggleProcessDocs, closeProcessDocs,
        updateConnectorLabel, removeConnector,
        toggleAutosave,
        addGroup, updateGroupFromDetail,
        addLane, updateLaneFromDetail,
        updateAnnotationFromDetail,
        openExportModal, closeExportModal, copyExport,
        showMermaid, exportToPng, exportToPdf
    };
})();
