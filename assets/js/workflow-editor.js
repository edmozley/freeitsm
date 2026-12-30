/**
 * Workflow Editor — visual canvas builder.
 *
 * Stage 2 of the Workflows module: replaces the form-based editor with a
 * Process Mapper-style dot-grid canvas where each node represents a single
 * piece of the rule. Layout is the UI, but the engine's data shape is
 * unchanged — at save time we sort condition + action nodes by y position
 * and write them in order.
 *
 * Node kinds:
 *   - trigger    (singleton, pinned at top by default)
 *   - condition  (zero or more, drawn as diamonds)
 *   - action     (one or more, drawn as rounded rectangles)
 *
 * Connectors are auto-routed at render time based on the y-sorted order
 * trigger -> condition[0..n-1] -> action[0..m-1]. They aren't stored.
 *
 * The trigger event itself lives on the workflow row (trigger_event column);
 * the trigger node just visualises it. Each condition / action node stores
 * its x, y on its JSON object — the engine ignores the extra keys.
 */
const WFE = (() => {
    // ---- Grid / sizing ----
    const GRID = 20;
    /** Rounds a canvas coordinate to the nearest grid line (GRID pixels). */
    const snap = v => Math.round(v / GRID) * GRID;
    const SIZE = {
        trigger:   { w: 200, h: 70  },
        condition: { w: 160, h: 160 },
        action:    { w: 200, h: 80  },
    };
    const TRIGGER_POS = { x: 220, y: 60 };
    const COL_X        = 220;   // x at which auto-layout stacks nodes
    const ROW_GAP      = 60;    // gap between stacked nodes

    // ---- State ----
    let canvas, svg, detail;
    let workflow = { id: 0, name: '', description: '', isActive: true, stopAfter: false };   // stopAfter: discussion #304
    let triggerEvent = '';
    let nodes = [];               // [{ id, kind, x, y, el, ... }]
    let selectedNodeId = null;
    let nextLocalId = -1;         // negative ids for local-only nodes
    let dragging = null;          // { id, offsetX, offsetY, startX, startY, moved }
    let dirty = false;
    let dirtyTimer = null;

    // =========================================================
    //  Init
    // =========================================================
    function init() {
        canvas = document.getElementById('wfCanvas');
        svg    = document.getElementById('wfConnectors');
        detail = document.getElementById('wfDetail');

        bindCanvasEvents();
        bindWorkflowDetailEvents();

        // The merge-code modal's own controls (bound once — the modal markup
        // is static; only its contents change per field).
        document.getElementById('wfVarSearch').addEventListener('input', e => renderVarList(e.target.value));
        document.getElementById('wfVarText').addEventListener('input', refreshVarModal);

        if (window.WF_ID) {
            loadWorkflow(window.WF_ID);
        } else {
            // Brand new workflow — seed a trigger + one log_message action
            // a sensible distance below.
            workflow = { id: 0, name: '', description: '', isActive: true, stopAfter: false };
            triggerEvent = Object.keys(window.WF_TRIGGERS)[0];
            nodes = [];
            addTriggerNode();
            const startY = TRIGGER_POS.y + SIZE.trigger.h + ROW_GAP;
            addActionNode(COL_X, startY, 'log_message', { message: '' });
            renderAll();
            selectWorkflow();
            setStatus('unsaved');
            setRunButtonsEnabled(false);
        }
    }

    /**
     * Test fire and Dry run both need a saved workflow (the engine loads it
     * from the database by id), so they enable and disable together.
     */
    function setRunButtonsEnabled(on) {
        ['testFireBtn', 'dryRunBtn'].forEach(id => {
            const b = document.getElementById(id);
            if (b) b.disabled = !on;
        });
    }

    /**
     * A workflow just cloned from a starter template may carry args the
     * template couldn't fill in for this install — a priority we don't have,
     * a webhook URL only the user knows. The list is handed over in
     * sessionStorage by the gallery; show it once, then clear it.
     */
    function showTemplateGaps(id) {
        const host = document.getElementById('wfNeedsConfig');
        if (!host) return;
        let items = [];
        try {
            const raw = sessionStorage.getItem('wfUnresolved:' + id);
            if (!raw) return;
            items = JSON.parse(raw) || [];
            sessionStorage.removeItem('wfUnresolved:' + id);
        } catch (e) { return; }
        if (!items.length) return;

        /** Escapes text for safe use in HTML. */
        const escHtml = s => {
            const d = document.createElement('div');
            d.textContent = s == null ? '' : String(s);
            return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        };
        host.innerHTML =
            '<strong>' + escHtml(window.t('workflow.templates.needs_config')) + '</strong><ul>' +
            items.map(i => '<li><strong>' + escHtml(i.where) + '</strong> — ' + escHtml(i.reason) + '</li>').join('') +
            '</ul>';
        host.style.display = 'block';
    }

    /**
     * GH #209. Put the workflow's company in the Runs for picker. A shared
     * workflow opened by someone who cannot see every company has no "All
     * companies" option to select, so one is added for it - read-only, as
     * setReadOnly() makes the whole editor.
     *
     * @param {?{id:number, name:string}} company  null = shared
     */
    function showCompany(company) {
        const sel = document.getElementById('wfCompany');
        if (!sel) return;
        const v = company ? String(company.id) : '';
        if (![...sel.options].some(o => o.value === v)) {
            const o = document.createElement('option');
            o.value = v;
            o.textContent = company ? company.name : window.t('workflow.editor.company_shared');
            sel.appendChild(o);
        }
        sel.value = v;
    }

    /**
     * GH #209. A shared workflow runs for every company, so someone who cannot
     * see them all may look but not change, test or fire it. The server refuses
     * anyway; this says so before they try.
     */
    function setReadOnly() {
        const note = document.getElementById('wfReadOnly');
        if (note) { note.textContent = window.t('workflow.editor.read_only_shared'); note.style.display = 'block'; }
        ['wfSaveBtn', 'testFireBtn', 'dryRunBtn', 'wfCompany'].forEach(id => {
            const el = document.getElementById(id);
            if (el) el.disabled = true;
        });
    }

    /**
     * Loads a saved workflow from get.php and rebuilds the canvas - trigger, conditions and actions at their stored positions (or stacked when they have none) - plus the detail panel and the run history.
     */
    async function loadWorkflow(id) {
        try {
            const r = await fetch(window.WF_API + 'get.php?id=' + id, { credentials: 'same-origin' });
            const d = await r.json();
            if (!d.success) { window.showToast(d.error || 'Load failed', 'error'); return; }
            const w = d.workflow;
            workflow.id          = +w.id;
            workflow.name        = w.name || '';
            workflow.description = w.description || '';
            workflow.isActive    = !!parseInt(w.is_active, 10);
            workflow.stopAfter   = !!parseInt(w.stop_after || 0, 10);
            triggerEvent         = w.trigger_event;
            nodes = [];

            // Trigger node (singleton, position fixed unless overridden below).
            addTriggerNode();

            // Conditions — restore x/y if present, else auto-layout below.
            const condArr = Array.isArray(w.conditions) ? w.conditions : [];
            let nextY = TRIGGER_POS.y + SIZE.trigger.h + ROW_GAP;
            condArr.forEach((c, i) => {
                const hasPos = (typeof c.x === 'number' && typeof c.y === 'number');
                const x = hasPos ? c.x : COL_X;
                const y = hasPos ? c.y : nextY;
                addConditionNode(x, y, c.field || '', c.op || 'equals', c.value ?? '');
                if (!hasPos) nextY = y + SIZE.condition.h + ROW_GAP;
            });
            // Track the lowest y to stack actions below the conditions.
            const lowestConditionY = nodes
                .filter(n => n.kind === 'condition')
                .reduce((m, n) => Math.max(m, n.y + SIZE.condition.h), TRIGGER_POS.y + SIZE.trigger.h);

            // Actions — same pattern.
            const actArr = Array.isArray(w.actions) ? w.actions : [];
            nextY = lowestConditionY + ROW_GAP;
            actArr.forEach((a, i) => {
                const hasPos = (typeof a.x === 'number' && typeof a.y === 'number');
                const x = hasPos ? a.x : COL_X;
                const y = hasPos ? a.y : nextY;
                if (BRANCH_TYPES.includes(a.type)) {   // GH #364
                    const b = branchFromStored(a, null);
                    b.x = snap(x); b.y = snap(y);
                    nodes.push(b);
                    if (!hasPos) nextY = y + 260 + ROW_GAP;
                } else {
                    addActionNode(x, y, a.type || 'log_message', a.args || {});
                    if (!hasPos) nextY = y + SIZE.action.h + ROW_GAP;
                }
            });

            // Hydrate the workflow detail panel.
            document.getElementById('wfName').value = workflow.name;
            document.getElementById('wfDescription').value = workflow.description;
            document.getElementById('wfActive').checked = workflow.isActive;
            document.getElementById('wfStopAfter').checked = workflow.stopAfter;
            showCompany(w.company);

            renderAll();
            selectWorkflow();
            renderExecutions(d.executions || []);
            setRunButtonsEnabled(true);
            if (w.can_edit === false) setReadOnly();
            setStatus('saved');
            showTemplateGaps(workflow.id);
        } catch (e) {
            window.showToast(window.t('workflow.interface_labels.load_failed'), 'error');
        }
    }

    // =========================================================
    //  Node model
    // =========================================================
    function addTriggerNode() {
        nodes.push({
            id: nextLocalId--,
            kind: 'trigger',
            x: TRIGGER_POS.x,
            y: TRIGGER_POS.y,
            el: null,
        });
    }
    /** Adds a condition node at a grid-snapped position and returns it (not rendered until renderAll). */
    function addConditionNode(x, y, field, op, value) {
        const n = {
            id: nextLocalId--,
            kind: 'condition',
            x: snap(x), y: snap(y),
            field, op, value,
            el: null,
        };
        nodes.push(n);
        return n;
    }
    /** Adds an action node at a grid-snapped position and returns it (not rendered until renderAll). */
    function addActionNode(x, y, type, args) {
        const n = {
            id: nextLocalId--,
            kind: 'action',
            x: snap(x), y: snap(y),
            type, args: args || {},
            el: null,
        };
        nodes.push(n);
        return n;
    }

    // Public — toolbar buttons.
    function addCondition() {
        const fields = window.WF_FIELDS_BY_TRIG[triggerEvent] || [];
        const lastY = lowestNodeY('condition', 'trigger');
        const n = addConditionNode(COL_X, lastY + ROW_GAP, fields[0] || '', 'equals', '');
        renderAll();
        selectNode(n.id);
    }
    /**
     * An arg's starting value. trigger_defaults (GH #274) win when the workflow's trigger
     * starts with one of their prefixes - a ticket action on a task trigger starts as
     * {{task.ticket_id}}; then new_default, for a NEWLY added action only (GH #268); then default.
     *
     * @param {object} s  the arg's spec
     * @param {boolean} isNew  a new action (or one whose type just changed)
     */
    function argDefault(s, isNew) {
        if (!s || typeof s !== 'object') return undefined;
        if (s.trigger_defaults && triggerEvent) {
            for (const pre of Object.keys(s.trigger_defaults)) if (triggerEvent.startsWith(pre)) return s.trigger_defaults[pre];
        }
        if (isNew && s.new_default != null) return s.new_default;
        return s.default != null ? s.default : undefined;
    }

    /**
     * Toolbar: adds an action below the stack, of the first action type, seeded with that type's default args, and selects it.
     */
    function addAction() {
        const firstType = Object.keys(window.WF_ACTION_DEFS)[0];
        // Seed args from the action's spec — picks up `default` values
        // like `{{ticket.id}}` for ticket_id, so the user doesn't have
        // to type the variable themselves.
        const def = window.WF_ACTION_DEFS[firstType] || {};
        const defaults = {};
        Object.keys(def.args || {}).forEach(k => {
            // new_default: for a NEWLY added action only (GH #268) - never seeded into
            // a saved one, whose missing value keeps meaning what it always meant.
            const v = argDefault(def.args[k], true);
            if (v !== undefined) defaults[k] = v;
        });
        const lastY = lowestNodeY('action', 'branch', 'condition', 'trigger');   // GH #364: below any branch too
        const n = addActionNode(COL_X, lastY + ROW_GAP, firstType, defaults);
        renderAll();
        selectNode(n.id);
    }

    // Helper — find the lowest y of any node in the listed kinds (used to
    // place a new node below the existing stack).
    function lowestNodeY(...kinds) {
        let lowest = TRIGGER_POS.y;
        nodes.forEach(n => {
            if (!kinds.includes(n.kind)) return;
            const sz = sizeOf(n);
            const bottom = n.y + sz.h;
            if (bottom > lowest) lowest = bottom;
        });
        return lowest;
    }

    /** Removes the selected condition or action node (the trigger cannot be deleted) and marks the workflow unsaved. */
    function deleteSelected() {
        if (selectedNodeId == null) return;
        const n = findNode(selectedNodeId);
        if (!n) return;
        if (n.parent) { deleteNested(n); return; }   // GH #364: inside a branch
        if (n.kind === 'trigger') return;   // can't delete the trigger
        nodes = nodes.filter(x => x.id !== selectedNodeId);
        selectedNodeId = null;
        renderAll();
        selectWorkflow();
        markDirty();
    }

    // =========================================================
    //  Rendering — nodes + connectors
    // =========================================================
    function renderAll() {
        // Wipe everything except the connectors SVG.
        Array.from(canvas.querySelectorAll('.wf-node')).forEach(el => el.remove());
        nodes.forEach(n => {
            n.el = createNodeEl(n);
            canvas.appendChild(n.el);
        });
        clearBranches();
        renderConnectors();
        updateSelectionVisuals();
        updateCanvasSize();
    }

    /**
     * GH #364: a branch box grows as paths and actions are added, so anything that now sits
     * under it - in its columns - is moved down below it, in order. Only ever downwards and
     * only what overlaps, so a layout somebody arranged is otherwise left as it is.
     */
    function clearBranches() {
        const sorted = nodes.filter(n => n.kind !== 'trigger').slice().sort((a, b) => a.y - b.y);
        sorted.forEach(b => {
            if (b.kind !== 'branch') return;
            const bz = sizeOf(b);
            let floor = b.y + bz.h + ROW_GAP;
            sorted.forEach(n => {
                if (n === b || n.y < b.y) return;
                const nz = sizeOf(n);
                const overlapsX = n.x < b.x + bz.w && n.x + nz.w > b.x;
                if (overlapsX && n.y < floor) {
                    n.y = snap(floor);
                    if (n.el) n.el.style.top = n.y + 'px';
                    floor = n.y + nz.h + ROW_GAP;
                }
            });
        });
    }

    /** Builds the positioned DOM element for one node and wires its mousedown for drag and select. */
    function createNodeEl(n) {
        const el = document.createElement('div');
        el.className = 'wf-node wf-node-' + n.kind;
        el.dataset.nodeId = n.id;
        el.style.left = n.x + 'px';
        el.style.top  = n.y + 'px';
        if (n.kind === 'branch') return createBranchEl(el, n);   // GH #364: sized by its content
        const sz = SIZE[n.kind];
        el.style.width  = sz.w + 'px';
        el.style.height = sz.h + 'px';
        el.innerHTML = renderNodeContent(n);
        el.addEventListener('mousedown', e => onNodeMouseDown(e, n));
        return el;
    }

    /**
     * Returns the inner HTML of a node - the trigger's event, a condition's field, operator and value (lookup ids shown as labels), or an action's label with a one-line summary of its args.
     */
    function renderNodeContent(n) {
        /** Escapes text for safe use in HTML. */
        const escHtml = s => {
            const d = document.createElement('div');
            d.textContent = s == null ? '' : String(s);
            return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        };
        if (n.kind === 'trigger') {
            const label = window.WF_TRIGGERS[triggerEvent] || triggerEvent || 'Pick a trigger';
            return `
                <div class="wf-node-kind">${wfEsc(window.t('workflow.interface_labels.trigger'))}</div>
                <div class="wf-node-title">${escHtml(label)}</div>
            `;
        }
        if (n.kind === 'condition') {
            // Diamonds need extra inner padding so the label fits inside the
            // visible polygon — the .wf-node-condition CSS handles the clip.
            const op = window.WF_OPS[n.op] || n.op;
            const fieldShort = (n.field || '?').split('.').pop();
            // Pretty-print the value: array → joined labels; lookup → resolve
            // id to label; otherwise use the raw value as-is. Keeps the node
            // glanceable rather than showing opaque ids.
            const lookup = window.WF_LOOKUP_VALUES[n.field] || null;
            /** Turns a lookup id into its label for the condition preview, or returns the id when there is no lookup. */
            const labelFor = id => {
                if (!lookup) return String(id);
                const row = lookup.find(v => String(v.id) === String(id));
                return row ? row.label : String(id);
            };
            const arrValue = Array.isArray(n.value) ? n.value : (n.value == null || n.value === '' ? [] : [n.value]);
            let valueStr;
            if (n.op === 'is_empty' || n.op === 'is_not_empty') {
                valueStr = '';
            } else if (n.op === 'in' || n.op === 'not_in') {
                valueStr = arrValue.length ? arrValue.map(labelFor).join(', ') : '(no values)';
            } else {
                valueStr = labelFor(n.value);
            }
            return `
                <div class="wf-node-kind">${wfEsc(window.t('workflow.interface_labels.condition'))}</div>
                <div class="wf-node-title">${escHtml(fieldShort)} <em style="color:#888; font-style: normal; font-weight: 400;">${escHtml(op)}</em></div>
                <div class="wf-node-sub">${escHtml(valueStr)}</div>
            `;
        }
        if (n.kind === 'action') {
            const def = window.WF_ACTION_DEFS[n.type];
            const label = def ? def.label : n.type;
            // Show a one-line summary of the configured args so the action's
            // intent is visible on the canvas without selecting it. Picks
            // the most salient arg for each action type — message / status /
            // priority / analyst / subject — falling back to the first
            // non-empty arg's value otherwise.
            const args = n.args || {};
            /** Turns an action arg's id into its label from WF_ACTION_LOOKUPS, or returns the id. */
            const lookupLabel = (lookupKey, idVal) => {
                const list = (window.WF_ACTION_LOOKUPS && window.WF_ACTION_LOOKUPS[lookupKey]) || [];
                const hit = list.find(v => String(v.id) === String(idVal));
                return hit ? hit.label : String(idVal);
            };
            let snippet = '';
            switch (n.type) {
                case 'log_message':         snippet = String(args.message || ''); break;
                case 'set_ticket_status':   if (args.status_id)   snippet = '→ ' + lookupLabel('ticket_status',   args.status_id);   break;
                case 'set_ticket_priority': if (args.priority_id) snippet = '→ ' + lookupLabel('ticket_priority', args.priority_id); break;
                case 'set_ticket_origin':   if (args.origin_id) snippet = '→ ' + lookupLabel('ticket_origin', args.origin_id); break;
                case 'assign_ticket':       if (args.analyst_id)  snippet = '→ ' + lookupLabel('analyst',         args.analyst_id);  break;
                case 'add_ticket_note':     snippet = String(args.note || ''); break;
                case 'send_email':          snippet = String(args.subject || ''); break;
                case 'create_task':         snippet = String(args.title || ''); break;
                case 'create_ticket':       snippet = String(args.subject || ''); break;
                case 'attach_checklist': {
                    const tpls = Array.isArray(args.template_ids) ? args.template_ids : (typeof args.template_ids === 'string' && args.template_ids !== '' ? args.template_ids.split(',') : []);
                    snippet = '+ Attach ' + tpls.length + ' checklist(s)';
                    break;
                }
                default: {
                    // The chosen lookup (a team, a status, a person) says most about the
                    // action, so it goes first, as its label. Otherwise the first value that
                    // is not a bare merge code: "Assign ticket to team" showed {{ticket.id}}
                    // (its pre-filled Ticket ID) instead of the team.
                    const defArgs = (def && def.args) || {};
                    const lk = Object.keys(args).find(k => defArgs[k] && defArgs[k].type === 'lookup' && defArgs[k].lookup && args[k] != null && args[k] !== '');
                    if (lk) { snippet = '→ ' + lookupLabel(defArgs[lk].lookup, args[lk]); break; }
                    const first = Object.values(args).find(v => v != null && v !== '' && !/^\s*\{\{[^}]+\}\}\s*$/.test(String(v)));
                    if (first != null) snippet = String(first);
                }
            }
            if (snippet.length > 60) snippet = snippet.slice(0, 60) + '…';
            return `
                <div class="wf-node-kind">${wfEsc(window.t('workflow.interface_labels.action'))}</div>
                <div class="wf-node-title">${escHtml(label)}</div>
                ${snippet ? '<div class="wf-node-sub">' + escHtml(snippet) + '</div>' : ''}
            `;
        }
        return '';
    }

    // Connectors run trigger -> conditions (in y order) -> actions (in y order).
    // No branching in v1 — purely linear visual of execution flow.
    function renderConnectors() {
        Array.from(svg.querySelectorAll('.wf-conn')).forEach(el => el.remove());
        const trigger = nodes.find(n => n.kind === 'trigger');
        const conditions = nodes.filter(n => n.kind === 'condition').slice().sort((a, b) => a.y - b.y);
        const actions    = nodes.filter(n => n.kind === 'action' || n.kind === 'branch').slice().sort((a, b) => a.y - b.y);
        const chain = [trigger, ...conditions, ...actions].filter(Boolean);
        for (let i = 0; i + 1 < chain.length; i++) {
            drawConnector(chain[i], chain[i + 1]);
        }
        // Make sure arrowhead def is present.
        ensureArrowheadDef();
    }

    /** Adds the SVG arrowhead marker used by the connectors, once. */
    function ensureArrowheadDef() {
        if (svg.querySelector('#wfArrow')) return;
        const defs = document.createElementNS('http://www.w3.org/2000/svg', 'defs');
        defs.innerHTML = '<marker id="wfArrow" markerWidth="10" markerHeight="7" refX="10" refY="3.5" orient="auto"><polygon points="0 0, 10 3.5, 0 7" fill="#999"/></marker>';
        svg.appendChild(defs);
    }

    /** Draws a straight arrow between two nodes, leaving from the edge of each box that faces the other. */
    function drawConnector(a, b) {
        // Pick the closest edge between the two boxes — same routing as
        // Process Mapper's calcConnectorPoints. Defaults to short straight
        // segments which look clean on a vertical layout.
        const az = sizeOf(a), bz = sizeOf(b);
        const acx = a.x + az.w / 2, acy = a.y + az.h / 2;
        const bcx = b.x + bz.w / 2, bcy = b.y + bz.h / 2;
        const dx = bcx - acx, dy = bcy - acy;
        let x1, y1, x2, y2;
        if (Math.abs(dx) > Math.abs(dy)) {
            // horizontal dominant
            if (dx > 0) { x1 = a.x + az.w; y1 = acy; x2 = b.x;          y2 = bcy; }
            else        { x1 = a.x;        y1 = acy; x2 = b.x + bz.w;   y2 = bcy; }
        } else {
            // vertical dominant
            if (dy > 0) { x1 = acx;        y1 = a.y + az.h; x2 = bcx;        y2 = b.y; }
            else        { x1 = acx;        y1 = a.y;        x2 = bcx;        y2 = b.y + bz.h; }
        }
        const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
        path.setAttribute('class', 'wf-conn');
        path.setAttribute('d', `M${x1},${y1} L${x2},${y2}`);
        path.setAttribute('stroke', '#999');
        path.setAttribute('stroke-width', '2');
        path.setAttribute('fill', 'none');
        path.setAttribute('marker-end', 'url(#wfArrow)');
        svg.appendChild(path);
    }

    // Resize the canvas's intrinsic dimensions so all nodes fit and the SVG
    // overlay stretches over the whole content area.
    function updateCanvasSize() {
        let maxRight = 800, maxBottom = 600;
        nodes.forEach(n => {
            const sz = sizeOf(n);
            if (n.x + sz.w + 80 > maxRight)  maxRight  = n.x + sz.w + 80;
            if (n.y + sz.h + 80 > maxBottom) maxBottom = n.y + sz.h + 80;
        });
        // The SVG layer matches the canvas content area.
        svg.setAttribute('width', String(maxRight));
        svg.setAttribute('height', String(maxBottom));
    }

    /** Toggles the 'selected' outline so only the selected node has it. */
    function updateSelectionVisuals() {
        Array.from(canvas.querySelectorAll('.wf-node')).forEach(el => {
            const isSel = (+el.dataset.nodeId === selectedNodeId);
            el.classList.toggle('selected', isSel);
        });
        // GH #364: an item inside a branch (a path, an action, a nested branch) outlines itself.
        Array.from(canvas.querySelectorAll('[data-sel]')).forEach(el => el.classList.toggle('selected', +el.dataset.sel === selectedNodeId));
    }

    // =========================================================
    //  Interaction — drag, select, keys
    // =========================================================
    function bindCanvasEvents() {
        canvas.addEventListener('mousedown', onCanvasMouseDown);
        document.addEventListener('mousemove', onDocMouseMove);
        document.addEventListener('mouseup', onDocMouseUp);
        canvas.addEventListener('keydown', e => {
            if (e.key === 'Delete' || e.key === 'Backspace') {
                if (e.target.tagName === 'INPUT' || e.target.tagName === 'TEXTAREA') return;
                if (selectedNodeId != null) { e.preventDefault(); deleteSelected(); }
            }
        });
    }

    /** A click on bare canvas deselects and shows the workflow's own detail panel. */
    function onCanvasMouseDown(e) {
        // Click on bare canvas = deselect → show workflow detail.
        if (e.target === canvas || e.target === svg) {
            selectWorkflow();
        }
    }

    /** Starts dragging a node; the detail panel opens on mouseup only if the node was not moved. */
    function onNodeMouseDown(e, n) {
        if (e.button !== 0) return;
        e.stopPropagation();
        e.preventDefault();
        canvas.focus({ preventScroll: true });
        // Start drag-with-deferred-select: panel opens only on mouseup-no-drag
        // (same pattern Process Mapper landed in #335).
        const rect = canvas.getBoundingClientRect();
        dragging = {
            id: n.id,
            offsetX: e.clientX - (n.x + rect.left - canvas.scrollLeft),
            offsetY: e.clientY - (n.y + rect.top  - canvas.scrollTop),
            startX: n.x,
            startY: n.y,
            moved: false,
        };
        // If the user clicks a different node, switch selection immediately
        // (so the selected outline tracks the cursor even before mouseup).
        if (selectedNodeId !== n.id) selectNode(n.id, /*deferDetail*/ true);
    }

    /**
     * Moves the dragged node to the grid-snapped cursor position and redraws the connectors; the trigger node stays pinned.
     */
    function onDocMouseMove(e) {
        if (!dragging) return;
        const n = nodes.find(x => x.id === dragging.id);
        if (!n) return;
        if (n.kind === 'trigger') {
            // Trigger is pinned for v1 — don't move it. Future stages may
            // allow free placement.
            return;
        }
        const rect = canvas.getBoundingClientRect();
        const nx = e.clientX - rect.left + canvas.scrollLeft - dragging.offsetX;
        const ny = e.clientY - rect.top  + canvas.scrollTop  - dragging.offsetY;
        const sx = Math.max(0, snap(nx));
        const sy = Math.max(0, snap(ny));
        if (sx !== n.x || sy !== n.y) {
            n.x = sx; n.y = sy;
            n.el.style.left = sx + 'px';
            n.el.style.top  = sy + 'px';
            dragging.moved = true;
            renderConnectors();
            updateCanvasSize();
        }
    }

    /** Ends a drag - a moved node marks the workflow unsaved, a click without movement opens that node's detail panel. */
    function onDocMouseUp(e) {
        if (!dragging) return;
        if (dragging.moved) markDirty();
        else selectNode(dragging.id);   // click-without-drag opens the panel
        dragging = null;
    }

    // =========================================================
    //  Selection + detail panel
    // =========================================================
    function selectNode(id, deferDetail) {
        selectedNodeId = id;
        updateSelectionVisuals();
        if (!deferDetail) {
            const n = findNode(id);   // GH #364: also inside a branch
            if (!n) return;
            if (n.kind === 'trigger')   showDetailForTrigger();
            if (n.kind === 'condition') showDetailForCondition(n);
            if (n.kind === 'action')    showDetailForAction(n);
            if (n.kind === 'branch')    showDetailForBranch(n);   // GH #364
            if (n.kind === 'lane')      showDetailForLane(n);
        }
    }

    /** Clears the node selection and shows the workflow's name, description and active switch in the detail panel. */
    function selectWorkflow() {
        selectedNodeId = null;
        updateSelectionVisuals();
        showBody('Workflow', 'wfBodyWorkflow');
    }

    /** Sets the detail panel title and shows only the named body section. */
    function showBody(title, id) {
        document.getElementById('wfDetailTitle').textContent = title;
        ['wfBodyWorkflow', 'wfBodyTrigger', 'wfBodyCondition', 'wfBodyAction', 'wfBodyBranch'].forEach(b => {
            document.getElementById(b).style.display = (b === id) ? '' : 'none';
        });
    }

    /** Shows the trigger detail with the current trigger event selected. */
    function showDetailForTrigger() {
        showBody('Trigger', 'wfBodyTrigger');
        document.getElementById('wfTrigger').value = triggerEvent;
    }

    /**
     * Shows the condition detail - the fields this trigger offers (keeping a stored field from another trigger as "custom"), the operators and the value control.
     */
    function showDetailForCondition(n) {
        showBody('Condition', 'wfBodyCondition');
        // Field dropdown is repopulated whenever the trigger event changes,
        // so the available options match the current trigger's payload shape.
        const fields = window.WF_FIELDS_BY_TRIG[triggerEvent] || [];
        const fieldSel = document.getElementById('wfCondField');
        fieldSel.innerHTML = fields.map(f =>
            `<option value="${escAttr(f)}" ${f === n.field ? 'selected' : ''}>${escAttr(f)}</option>`
        ).join('');
        if (n.field && fields.indexOf(n.field) < 0) {
            // Field stored from a previous trigger choice — show it as a
            // custom option so the user can change it deliberately rather
            // than having it silently swapped out.
            const opt = document.createElement('option');
            opt.value = n.field; opt.selected = true;
            opt.textContent = n.field + ' (custom)';
            fieldSel.appendChild(opt);
        }
        rebuildOperatorDropdown(n);
        renderConditionValueInput(n);
    }

    /**
     * The operator dropdown's contents depend on whether the field is a
     * normalised lookup (priority_id, status_id, etc.) or free-text.
     *
     * For lookup fields the value control is always a multi-select
     * checkbox list, so the user-visible operator collapses down to:
     *     is / is not / is empty / is not empty
     * We always store `in` / `not_in` under the hood (they handle a
     * one-element array the same as `equals` did), upgrading any legacy
     * `equals` / `not_equals` ops the first time the user opens the
     * condition. The engine's existing `in` case treats a 1-item list
     * identically to `equals`, so behaviour is preserved.
     *
     * For free-text fields the full operator catalogue is shown.
     */
    function rebuildOperatorDropdown(n) {
        const opSel = document.getElementById('wfCondOp');
        const type  = window.WF_FIELD_TYPES[n.field] || 'text';
        const isLookup = (type === 'lookup');

        // Silent upgrade from the older single-value ops to the
        // multi-select-friendly ones when the field is a lookup. Keeps the
        // UI consistent without forcing a one-off migration of stored data
        // (workflows re-save with the upgraded op next time the user saves).
        if (isLookup) {
            if (n.op === 'equals')     n.op = 'in';
            if (n.op === 'not_equals') n.op = 'not_in';
        }

        let options;
        if (isLookup) {
            // Friendly labels for the lookup-field case. `in` reads as
            // "is" because tick-one-box also "is" — the multi-select is
            // a generalisation of strict equality.
            options = [
                ['in',           'is'],
                ['not_in',       'is not'],
                ['is_empty',     'is empty'],
                ['is_not_empty', 'is not empty'],
            ];
        } else {
            // text: contains/not_contains, no gt/lt.
            // numeric: gt/lt, no contains/not_contains.
            const allowed = type === 'numeric'
                ? ['equals', 'not_equals', 'in', 'not_in', 'gt', 'lt', 'is_empty', 'is_not_empty']
                : ['equals', 'not_equals', 'in', 'not_in', 'contains', 'not_contains', 'is_empty', 'is_not_empty'];
            options = allowed.map(k => [k, window.WF_OPS[k] || k]);
        }

        // If the currently-saved op isn't valid for this field type
        // (e.g. loading an old workflow that had subject gt "foo"), fall
        // back to a sane default for the type so the dropdown isn't blank.
        const validSlugs = new Set(options.map(o => o[0]));
        if (!validSlugs.has(n.op)) {
            n.op = isLookup ? 'in' : 'equals';
        }

        opSel.innerHTML = options.map(([k, label]) =>
            `<option value="${escAttr(k)}" ${k === n.op ? 'selected' : ''}>${escAttr(label)}</option>`
        ).join('');
    }

    /**
     * The value control adapts to (a) whether the chosen field has a lookup
     * (i.e. a normalised id like `ticket.priority_id`) and (b) the operator.
     *
     *   Lookup field + (in / not_in)        → checkbox list (single tick =
     *                                          equals semantics; many ticked
     *                                          = OR). This is the default.
     *   Lookup field + is_empty/is_not_empty → no control
     *   Free text + single-value op         → text input
     *   Free text + in / not_in             → comma-separated text input
     *   Free text + is_empty/is_not_empty   → no control
     *
     * The operator dropdown is filtered upstream in `rebuildOperatorDropdown`
     * so lookup fields don't even offer `equals` / `contains` / `gt` etc. —
     * the user just sees "is", "is not", and the empties.
     */
    function renderConditionValueInput(n) {
        const host = document.getElementById('wfCondValueHost');
        const lookup = window.WF_LOOKUP_VALUES[n.field] || null;
        const op = n.op;

        if (op === 'is_empty' || op === 'is_not_empty') {
            host.innerHTML = '<div style="font-size:var(--font-size-sm, 12px); color:var(--text-dim, #888); padding: 6px 0;"><em>No value needed — this operator just checks presence.</em></div>';
            return;
        }

        // Lookup field → multi-select checkboxes regardless of op direction.
        // Operator dropdown is restricted to in/not_in/is_empty/is_not_empty
        // for lookup fields, so we're guaranteed a list-shaped value here.
        if (lookup) {
            const selected = Array.isArray(n.value) ? n.value.map(String)
                           : (typeof n.value === 'string' && n.value !== '')
                             ? n.value.split(',').map(s => s.trim())
                             : (n.value != null && n.value !== '' ? [String(n.value)] : []);
            host.innerHTML =
                '<div style="border:1px solid var(--border, #ddd); border-radius:var(--radius-sm, 4px); padding:var(--space-2, 8px) 10px; max-height:200px; overflow-y:auto; background:var(--surface-2, #fafafa);">' +
                lookup.map(v => {
                    const isOn = selected.includes(String(v.id));
                    return `<label style="display:flex; align-items:center; gap:var(--space-2, 8px); padding:var(--space-1, 4px) 0; cursor:pointer; font-size: var(--font-size-md, 13px); color: var(--text, #333);">
                        <input type="checkbox" value="${escAttr(v.id)}" ${isOn ? 'checked' : ''} onchange="WFE.onConditionMultiToggle()">
                        ${escAttr(v.label)} <span style="color:var(--text-faint, #999); font-size:var(--font-size-xs, 11px);">(id ${escAttr(v.id)})</span>
                    </label>`;
                }).join('') +
                '</div>' +
                '<small style="display:block; color:var(--text-dim, #888); margin-top:var(--space-1, 4px);">Tick one for an exact match, or several for an "any of" match.</small>' +
                (['ticket.category_id', 'old_category_id', 'new_category_id'].includes(n.field) ? categoryMatchTip() : '');
            return;
        }

        // Free-text field, in / not_in → comma-separated.
        if (op === 'in' || op === 'not_in') {
            const arr = Array.isArray(n.value) ? n.value
                       : (typeof n.value === 'string' && n.value !== '') ? n.value.split(',').map(s => s.trim())
                       : [];
            host.innerHTML =
                '<input type="text" id="wfCondValue" autocomplete="off" oninput="WFE.updateConditionFromDetail()" value="' + escAttr(arr.join(', ')) + '" placeholder="comma-separated values">' +
                '<small style="display:block; color:var(--text-dim, #888); margin-top:var(--space-1, 4px);">Comma-separate the values.</small>';
            return;
        }

        // Free-text field, single-value op.
        const valStr = Array.isArray(n.value) ? n.value.join(', ') : String(n.value ?? '');
        host.innerHTML =
            '<input type="text" id="wfCondValue" autocomplete="off" oninput="WFE.updateConditionFromDetail()" value="' + escAttr(valStr) + '">';
    }

    /**
     * GH #298. Says whether ticking a category also matches its subcategories, and links
     * to the setting that decides it (Tickets -> Settings -> Categories).
     */
    function categoryMatchTip() {
        const t = k => window.t('workflow.editor.' + k);
        return '<div style="margin-top:var(--space-2, 8px); padding:7px 10px; border-radius:5px; font-size:var(--font-size-sm, 12px); line-height:1.5; background:var(--info-bg, #eef6ff); color:var(--text, #333);">' +
            escAttr(t(window.WF_CATEGORY_TREE ? 'category_tip_tree' : 'category_tip_exact')) + ' ' +
            '<a href="../tickets/settings/#categories" target="_blank" rel="noopener">' + escAttr(t('category_tip_link')) + '</a></div>';
    }

    // When a multi-select checkbox toggles, gather every checked value and
    // store as an array on the condition node. Re-render the canvas node so
    // its preview reflects the new list.
    function onConditionMultiToggle() {
        const n = findNode(selectedNodeId);
        if (!n || n.kind !== 'condition') return;
        const checks = document.querySelectorAll('#wfCondValueHost input[type="checkbox"]:checked');
        n.value = Array.from(checks).map(c => c.value);
        refreshNode(n);
        markDirty();
    }

    /** Shows the action detail - its type, description and the per-arg form. */
    function showDetailForAction(n) {
        showBody('Action', 'wfBodyAction');
        const typeSel = document.getElementById('wfActType');
        typeSel.value = n.type;
        const def = window.WF_ACTION_DEFS[n.type];
        document.getElementById('wfActDesc').textContent = def ? def.description : '';
        renderActionArgsForm(n, def);
    }

    /**
     * Render the per-action form into #wfActArgsHost based on the action's
     * args spec in WF_ACTION_DEFS. Replaces the old single JSON textarea —
     * users now get a labelled control per arg (text input / textarea /
     * number / checkbox / lookup dropdown). Free-text args that support
     * variables show a small `{{ticket.id}}` hint underneath.
     */
    function renderActionArgsForm(n, def) {
        const host = document.getElementById('wfActArgsHost');
        if (!host) return;
        host.innerHTML = '';
        if (!def || !def.args) return;
        const argsSpec = def.args;
        n.args = n.args || {};
        Object.keys(argsSpec).forEach(argName => {
            const spec = argsSpec[argName] || {};
            // Allow the legacy short-form `'message' => 'string'` spec to
            // still work — treat unknown spec shapes as a plain text input.
            const norm = (typeof spec === 'object' && spec) ? spec : { type: 'text', label: argName };
            // GH #420: an arg that only makes sense inside a form's "what happens next"
            // (it lists that form's own questions). A workflow has no form to read, so
            // it is not offered here - {{submission.lookups.<question>.email}} does that job.
            if (norm.forms_only) return;
            const fg = document.createElement('div');
            fg.className = 'form-group';
            fg.dataset.argFg = argName;
            // Optional conditional visibility: show this field only when another
            // arg has one of the listed values, e.g. show_when: {preset:['slack']}.
            if (norm.show_when) fg._showWhen = norm.show_when;
            const labelEl = document.createElement('label');
            labelEl.textContent = (norm.label || argName) + (norm.required ? ' *' : '');
            labelEl.setAttribute('for', 'wfActArg_' + argName);
            fg.appendChild(labelEl);

            const shownDefault = argDefault(norm, false);
            const currentVal = (argName in n.args) ? n.args[argName] : (shownDefault !== undefined ? shownDefault : '');

            let ctrl;
            if (norm.type === 'textarea') {
                ctrl = document.createElement('textarea');
                ctrl.rows = 4;
                ctrl.value = currentVal == null ? '' : String(currentVal);
            } else if (norm.type === 'numeric') {
                ctrl = document.createElement('input');
                ctrl.type = 'number';
                ctrl.value = currentVal == null ? '' : String(currentVal);
            } else if (norm.type === 'bool') {
                ctrl = document.createElement('input');
                ctrl.type = 'checkbox';
                ctrl.checked = !!currentVal;
            } else if (norm.type === 'lookup') {
                ctrl = document.createElement('select');
                const blank = document.createElement('option');
                blank.value = ''; blank.textContent = norm.required ? '— select —' : '(none)';
                ctrl.appendChild(blank);
                const values = (window.WF_ACTION_LOOKUPS && window.WF_ACTION_LOOKUPS[norm.lookup]) || [];
                values.forEach(v => {
                    const opt = document.createElement('option');
                    opt.value = String(v.id);
                    opt.textContent = v.label;
                    if (String(currentVal) === String(v.id)) opt.selected = true;
                    ctrl.appendChild(opt);
                });
            } else if (norm.type === 'checklist_multiselect') {
                ctrl = document.createElement('div');
                ctrl.className = 'wf-checklist-multiselect-wrap';

                const values = (window.WF_ACTION_LOOKUPS && window.WF_ACTION_LOOKUPS[norm.lookup]) || [];
                let selectedIds = Array.isArray(currentVal) 
                    ? currentVal.map(String) 
                    : (typeof currentVal === 'string' && currentVal !== '') 
                        ? currentVal.split(',').map(s => s.trim()) 
                        : [];

                const searchBox = document.createElement('input');
                searchBox.type = 'text';
                searchBox.className = 'form-input';
                searchBox.placeholder = 'Search checklists...';
                searchBox.style.marginBottom = '6px';
                searchBox.style.fontSize = '12px';
                searchBox.style.padding = '5px 8px';

                const listHost = document.createElement('div');
                listHost.style.cssText = 'border: 1px solid var(--border, #ddd); border-radius: var(--radius-sm, 4px); padding: 6px var(--space-2, 8px); max-height: 160px; overflow-y: auto; background: var(--surface-2, #fafafa); display: flex; flex-direction: column; gap: var(--space-1, 4px);';

                /**
                 * Lists the checklist templates matching the search (scored by scoreChecklistTemplate when loaded), best match then ticked then A-Z; ticking updates the node's template_ids.
                 */
                function renderList(query = '') {
                    listHost.innerHTML = '';
                    const q = (query || '').trim();

                    const scored = [];
                    values.forEach(v => {
                        if (typeof scoreChecklistTemplate === 'function') {
                            const res = scoreChecklistTemplate(v, q);
                            if (res.matched) {
                                scored.push({ item: v, score: res.score });
                            }
                        } else {
                            const haystack = `${v.label || ''} ${v.category || ''} ${v.keywords || ''}`.toLowerCase();
                            if (!q || haystack.includes(q.toLowerCase())) {
                                scored.push({ item: v, score: 0 });
                            }
                        }
                    });

                    if (scored.length === 0) {
                        listHost.innerHTML = '<div style="font-size:var(--font-size-sm, 12px); color:var(--text-dim, #888); padding:var(--space-1, 4px);">No matching checklists</div>';
                        return;
                    }

                    // Sort by relevance score desc, then selected first, then alphabetical
                    scored.sort((a, b) => {
                        if (b.score !== a.score) return b.score - a.score;
                        const aSel = selectedIds.includes(String(a.item.id)) ? 1 : 0;
                        const bSel = selectedIds.includes(String(b.item.id)) ? 1 : 0;
                        if (aSel !== bSel) return bSel - aSel;
                        return (a.item.label || '').localeCompare(b.item.label || '');
                    });

                    scored.forEach(({ item: v }) => {
                        const isChecked = selectedIds.includes(String(v.id));
                        const lbl = document.createElement('label');
                        lbl.style.cssText = 'display:flex; align-items:center; gap:var(--space-2, 8px); font-size:var(--font-size-md, 13px); cursor:pointer; padding:3px 0; color:var(--text, #333);';
                        const catBadge = v.category ? `<small style="font-size:var(--font-size-xs, 11px); color:#0d9488; background:rgba(13,148,136,0.1); padding:1px 5px; border-radius:3px; margin-left:var(--space-1, 4px); font-weight:600;">${escAttr(v.category)}</small>` : '';
                        lbl.innerHTML = `<input type="checkbox" value="${escAttr(v.id)}" ${isChecked ? 'checked' : ''} style="cursor:pointer;"> <span>${escAttr(v.label)}${catBadge}</span>`;
                        
                        lbl.querySelector('input').addEventListener('change', (e) => {
                            const idStr = String(v.id);
                            if (e.target.checked) {
                                if (!selectedIds.includes(idStr)) selectedIds.push(idStr);
                            } else {
                                selectedIds = selectedIds.filter(x => x !== idStr);
                            }
                            n.args[argName] = selectedIds;
                            refreshNode(n);
                            markDirty();
                        });
                        listHost.appendChild(lbl);
                    });
                }

                searchBox.addEventListener('input', () => renderList(searchBox.value));
                renderList();

                ctrl.appendChild(searchBox);
                ctrl.appendChild(listHost);
            } else if (norm.type === 'select') {
                // Fixed-option dropdown; options are [{value, label}] (or plain
                // strings) supplied inline in the action's arg spec.
                ctrl = document.createElement('select');
                (norm.options || []).forEach(o => {
                    const val = (o && typeof o === 'object') ? o.value : o;
                    const lab = (o && typeof o === 'object') ? (o.label || o.value) : o;
                    const opt = document.createElement('option');
                    opt.value = String(val);
                    opt.textContent = lab;
                    if (String(currentVal) === String(val)) opt.selected = true;
                    ctrl.appendChild(opt);
                });
            } else {
                ctrl = document.createElement('input');
                ctrl.type = 'text';
                ctrl.value = currentVal == null ? '' : String(currentVal);
            }
            ctrl.id = 'wfActArg_' + argName;
            ctrl.dataset.argName = argName;
            // Dropdowns/checkboxes fire 'change'; free-text fires 'input' for live updates.
            const evt = (norm.type === 'bool' || norm.type === 'lookup' || norm.type === 'select') ? 'change' : 'input';
            if (norm.type !== 'checklist_multiselect') {
                ctrl.addEventListener(evt, () => {
                    updateActionArgFromControl(argName, norm.type, ctrl);
                });
            }
            fg.appendChild(ctrl);

            if (norm.supports_vars) {
                // The old hint hardcoded {{ticket.*}} examples whatever the
                // trigger was — actively misleading on, say, knowledge.published.
                // Now: a button into the big editor (with a searchable list of
                // the codes THIS trigger can resolve) plus a live warning for
                // any code that would silently render empty.
                const bar = document.createElement('div');
                bar.className = 'wf-arg-varbar';

                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'wf-arg-varbtn';
                btn.innerHTML = '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 3 21 3 21 9"/><polyline points="9 21 3 21 3 15"/><line x1="21" y1="3" x2="14" y2="10"/><line x1="3" y1="21" x2="10" y2="14"/></svg><span>'
                              + wfEsc(window.t('workflow.vars.open')) + '</span>';
                btn.addEventListener('click', () => openVarModal(argName, norm, ctrl));
                bar.appendChild(btn);

                const warn = document.createElement('small');
                warn.className = 'wf-arg-varwarn';
                bar.appendChild(warn);
                fg.appendChild(bar);

                /** Updates the unknown merge-code warning under this field. */
                const refreshWarn = () => renderVarWarning(warn, ctrl.value);
                ctrl.addEventListener('input', refreshWarn);
                refreshWarn();
            }
            host.appendChild(fg);

            // Seed n.args with the rendered default so it round-trips
            // through save without the user having to touch every field.
            if (!(argName in n.args) && shownDefault !== undefined) n.args[argName] = shownDefault;
        });
        applyArgVisibility(host, n);

        if (n.type === 'send_webhook') applyFormatHints(host, n);

        // The send_webhook action gets a "Send test" button: fire the current
        // config at the URL now and show the endpoint's real response, before
        // saving. Detected by its args, so any future URL-posting action with a
        // `url` arg + a `preset` selector inherits it for free.
        if (host.querySelector('[data-arg-name="url"]') && n.type === 'send_webhook') {
            appendWebhookTest(host, n);
        }
    }

    /**
     * Two things the message-format registry gives us, shown where they're needed
     * rather than in a help page you'd have to know to read:
     *
     *  1. The platform's markdown quirk, under the Message box. Discord treats
     *     *bold* as ITALIC; Slack doesn't. That difference has cost real time.
     *  2. A warning when the webhook URL doesn't match the chosen format's
     *     url_pattern — pasting a Discord URL with the format left on Slack is a
     *     400 from the endpoint, and the app can simply notice instead.
     */
    function applyFormatHints(host, n) {
        const fmts = window.WF_FORMATS || {};
        const key  = String((n.args && n.args.preset) || '');
        const fmt  = fmts[key];

        // ---- markdown hint under the Message field ----
        const msgFg = host.querySelector('[data-arg-name="message"]')?.closest('[data-arg-fg]');
        if (msgFg) {
            msgFg.querySelector('.wf-fmt-hint')?.remove();
            if (fmt && fmt.markdown_hint) {
                const el = document.createElement('small');
                el.className = 'wf-fmt-hint';
                el.textContent = fmt.markdown_hint;
                msgFg.appendChild(el);
            }
        }

        // ---- URL vs format mismatch ----
        const urlCtrl = host.querySelector('[data-arg-name="url"]');
        const urlFg   = urlCtrl?.closest('[data-arg-fg]');
        if (!urlCtrl || !urlFg) return;

        /**
         * Warns under the webhook URL when it does not match the chosen format's url_pattern, naming the platform it does look like when one matches.
         */
        const check = () => {
            urlFg.querySelector('.wf-fmt-mismatch')?.remove();
            const url = String(urlCtrl.value || '');
            if (!url || !fmt || !fmt.url_pattern) return;

            let looksRight = false;
            try { looksRight = new RegExp(fmt.url_pattern, 'i').test(url); }
            catch (e) { return; }   // a bad pattern must never break the editor
            if (looksRight) return;

            // Does it look like a DIFFERENT known platform? Then we can name it.
            let suggestion = null;
            for (const [k, f] of Object.entries(fmts)) {
                if (k === key || !f.url_pattern) continue;
                try { if (new RegExp(f.url_pattern, 'i').test(url)) { suggestion = f.label; break; } }
                catch (e) { /* skip */ }
            }

            const el = document.createElement('small');
            el.className = 'wf-fmt-mismatch';
            el.textContent = suggestion
                ? window.t('workflow.formats.mismatch_known')
                      .replace('%u', suggestion).replace('%f', fmt.label)
                : window.t('workflow.formats.mismatch').replace('%f', fmt.label);
            urlFg.appendChild(el);
        };

        urlCtrl.addEventListener('input', check);
        check();
    }

    /**
     * Append the "Send test" control + result panel for the webhook action.
     * Sends n.args (the live config) to webhook_test.php, which renders the
     * templates against a sample payload and delivers synchronously.
     */
    function appendWebhookTest(host, n) {
        const wrap = document.createElement('div');
        wrap.className = 'form-group';
        wrap.style.cssText = 'border-top: 1px solid var(--border-soft, #eceff1); margin-top: 14px; padding-top: 14px;';
        wrap.innerHTML =
            '<button type="button" class="add-btn" id="wfWebhookTestBtn" style="margin:0;">Send test</button>'
            + '<small style="display:block; color:var(--text-muted, #6b7280); margin-top:6px; font-size:var(--font-size-sm, 12px);">Sends this webhook now, with sample ticket data, and shows what the endpoint returns. Nothing is saved.</small>'
            + '<div id="wfWebhookTestResult" style="margin-top:var(--space-3, 12px);"></div>';
        host.appendChild(wrap);

        const btn = wrap.querySelector('#wfWebhookTestBtn');
        const out = wrap.querySelector('#wfWebhookTestResult');
        btn.addEventListener('click', () => runWebhookTest(n, btn, out));
    }

    /**
     * Sends the action's current webhook config to webhook_test.php with sample data and shows what the endpoint returned; nothing is saved.
     */
    async function runWebhookTest(n, btn, out) {
        const a = n.args || {};
        if (!a.url) { out.innerHTML = webhookTestError('Enter a URL first.'); return; }
        btn.disabled = true;
        const original = btn.textContent;
        btn.textContent = 'Sending…';
        out.innerHTML = '<em style="color:var(--text-muted, #6b7280); font-size:var(--font-size-md, 13px);">Sending…</em>';
        try {
            const r = await fetch(window.WF_API + 'webhook_test.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    url: a.url || '', preset: a.preset || 'custom',
                    message: a.message || '', body: a.body || '', secret: a.secret || '',
                    trigger_event: (typeof triggerEvent !== 'undefined') ? (triggerEvent || '') : '',
                    // GH #209: sample a ticket from the workflow's own company.
                    company_id: (document.getElementById('wfCompany') || {}).value || ''
                })
            });
            const d = await r.json();
            if (!d.success) { out.innerHTML = webhookTestError(d.error || 'Test failed', d.stage === 'build' ? 'Could not build the request' : null); return; }
            out.innerHTML = renderWebhookTestResult(d);
        } catch (e) {
            out.innerHTML = webhookTestError('Could not reach the test endpoint.');
        } finally {
            btn.disabled = false;
            btn.textContent = original;
        }
    }

    // Local HTML escaper (escHtml elsewhere is function-scoped, not shared).
    function wfEsc(s) { const d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;'); }

    // =========================================================
    //  Merge codes ({{variables}})
    //
    //  The engine resolves an unknown path to an EMPTY STRING — it doesn't
    //  error. So a knowledge.published workflow whose message says
    //  {{ticket.subject}} posts a silent blank. Everything here exists to
    //  make that impossible to do by accident: the picker only offers codes
    //  the CURRENT trigger can resolve, and anything hand-typed that can't be
    //  resolved is called out under the field.
    // =========================================================

    const VAR_RE = /\{\{\s*([^}]+?)\s*\}\}/g;

    /** Returns the merge codes ({path, label}) the current trigger can resolve. */
    function currentVars() {
        return (window.WF_VARS_BY_TRIG && window.WF_VARS_BY_TRIG[triggerEvent]) || [];
    }

    /** Open-ended prefixes, e.g. submission.fields.<the form author's label>. */
    function currentVarPrefixes() {
        return (window.WF_VAR_PREFIXES && window.WF_VAR_PREFIXES[triggerEvent]) || [];
    }

    /** Returns the human label for a merge-code path, or null when the trigger does not know it. */
    function varLabel(path) {
        const hit = currentVars().find(v => v.path === path);
        return hit ? hit.label : null;
    }

    /** True when the current trigger can resolve a merge-code path, exactly or under one of its open-ended prefixes. */
    function isKnownVar(path) {
        if (currentVars().some(v => v.path === path)) return true;
        return currentVarPrefixes().some(p => path.startsWith(p) && path.length > p.length);
    }

    /** Every {{code}} in the text that this trigger cannot resolve. */
    function unknownVarsIn(text) {
        const out = [];
        String(text || '').replace(VAR_RE, (_, p) => {
            // Discussion #305: {{path | lower | first}} - only the path is checked, the text functions are not codes.
            const path = p.split('|')[0].trim();
            if (!isKnownVar(path) && !out.includes(path)) out.push(path);
            return '';
        });
        return out;
    }

    /** Shows (or hides) the warning listing the {{codes}} in the text that the current trigger cannot resolve. */
    function renderVarWarning(el, text) {
        const bad = unknownVarsIn(text);
        if (!bad.length) { el.style.display = 'none'; el.textContent = ''; return; }
        el.style.display = '';
        el.innerHTML = wfEsc(
            window.t('workflow.vars.unknown')
                .replace('%s', bad.map(b => '{{' + b + '}}').join(', '))
                .replace('%t', window.WF_TRIGGERS[triggerEvent] || triggerEvent)
        );
    }

    // ---- The big editor modal --------------------------------------------

    let varTarget = null;   // { argName, spec, ctrl }

    /** Opens the large merge-code editor for one action arg, with the codes this trigger offers and a live preview. */
    function openVarModal(argName, spec, ctrl) {
        varTarget = { argName, spec, ctrl };
        document.getElementById('wfVarTitle').textContent = spec.label || argName;
        const ta = document.getElementById('wfVarText');
        ta.value = ctrl.value || '';
        // A single-line arg (a subject, a URL) still gets the roomy surface,
        // just not a tall one.
        ta.rows = (spec.type === 'textarea') ? 12 : 3;

        document.getElementById('wfVarSearch').value = '';
        renderVarList('');
        refreshVarModal();

        document.getElementById('wfVarModal').classList.add('active');
        setTimeout(() => ta.focus(), 80);
    }

    /** Closes the merge-code editor without applying it. */
    function closeVarModal() {
        document.getElementById('wfVarModal').classList.remove('active');
        varTarget = null;
    }

    /**
     * Copies the merge-code editor's text back into the arg's control (newlines collapsed for a single-line arg) and closes it.
     */
    function applyVarModal() {
        if (!varTarget) return;
        let val = document.getElementById('wfVarText').value;
        // A single-line control can't hold newlines — collapse rather than
        // silently truncating at the first one.
        if (varTarget.spec.type !== 'textarea') val = val.replace(/\s*\n+\s*/g, ' ').trim();
        varTarget.ctrl.value = val;
        updateActionArgFromControl(varTarget.argName, varTarget.spec.type, varTarget.ctrl);
        varTarget.ctrl.dispatchEvent(new Event('input'));   // refresh the inline warning
        closeVarModal();
    }

    /** Lists the current trigger's merge codes matching the search, each button inserting its code at the cursor. */
    function renderVarList(query) {
        const host = document.getElementById('wfVarList');
        const q = String(query || '').toLowerCase().trim();
        const vars = currentVars().filter(v =>
            !q || v.path.toLowerCase().includes(q) || v.label.toLowerCase().includes(q)
        );
        if (!vars.length) {
            host.innerHTML = '<div class="wf-var-empty">' + wfEsc(window.t('workflow.vars.no_match')) + '</div>';
            return;
        }
        host.innerHTML = vars.map(v => `
            <button type="button" class="wf-var-item" data-path="${wfEsc(v.path)}">
                <span class="wf-var-item-label">${wfEsc(v.label)}</span>
                <code class="wf-var-item-code">{{${wfEsc(v.path)}}}</code>
                ${v.note ? '<span class="wf-var-item-note">' + wfEsc(v.note) + '</span>' : ''}
            </button>
        `).join('');
        host.querySelectorAll('.wf-var-item').forEach(b => {
            b.addEventListener('click', () => insertVar(b.dataset.path));
        });
    }

    /** Insert {{path}} at the cursor (replacing any selection). */
    function insertVar(path) {
        const ta = document.getElementById('wfVarText');
        const code = '{{' + path + '}}';
        const start = ta.selectionStart ?? ta.value.length;
        const end   = ta.selectionEnd   ?? ta.value.length;
        ta.value = ta.value.slice(0, start) + code + ta.value.slice(end);
        const caret = start + code.length;
        ta.focus();
        ta.setSelectionRange(caret, caret);
        refreshVarModal();
    }

    /**
     * Live feedback inside the modal: the unknown-code warning, plus a preview
     * that swaps each code for its human label. We deliberately do NOT invent
     * sample data — showing a fake ticket subject would be a lie about what
     * the message will say. Showing the shape is honest and still useful.
     */
    function refreshVarModal() {
        const text = document.getElementById('wfVarText').value;
        renderVarWarning(document.getElementById('wfVarWarn'), text);

        const preview = document.getElementById('wfVarPreview');
        if (!text.trim()) {
            preview.innerHTML = '<em class="wf-var-empty">' + wfEsc(window.t('workflow.vars.preview_empty')) + '</em>';
            return;
        }
        let html = '';
        let last = 0;
        String(text).replace(VAR_RE, (match, p, offset) => {
            html += wfEsc(text.slice(last, offset));
            const path = p.trim();
            const label = varLabel(path);
            html += isKnownVar(path)
                ? '<span class="wf-var-chip">' + wfEsc(label || path) + '</span>'
                : '<span class="wf-var-chip bad">' + wfEsc(path) + '</span>';
            last = offset + match.length;
            return match;
        });
        html += wfEsc(text.slice(last));
        preview.innerHTML = html.replace(/\n/g, '<br>');
    }

    /** Returns the red error box HTML for a failed webhook test. */
    function webhookTestError(msg, heading) {
        const esc = wfEsc;
        return '<div style="border-left:3px solid var(--danger-accent, #c0392b); background:var(--danger-bg, #fdf0f0); padding:10px var(--space-3, 12px); border-radius:var(--radius-sm, 4px); font-size:var(--font-size-md, 13px); color:var(--danger-text, #8a2020);">'
            + (heading ? '<strong>' + esc(heading) + '</strong><br>' : '') + esc(msg) + '</div>';
    }

    /**
     * The plain-English explanation of a transport failure, plus a link to the
     * fix where one exists. Shared shape with the delivery log in
     * System → Webhooks (both get it from webhookDiagnoseError() server-side).
     */
    function renderDiagnosis(dg) {
        const esc = wfEsc;
        let h = '<div class="wf-diagnosis">';
        h += '<strong>' + esc(dg.title) + '</strong>';
        h += '<div class="wf-diagnosis-body">' + esc(dg.summary) + '</div>';
        if (dg.help) {
            h += '<a class="wf-diagnosis-link" href="' + esc(dg.help) + '" target="_blank" rel="noopener">'
               + esc(window.t('workflow.diagnosis.fix_link')) + ' &rarr;</a>';
        }
        return h + '</div>';
    }

    /**
     * Returns the HTML for a webhook test result - delivered or not, HTTP status and timing, any diagnosis, and the request and response bodies.
     */
    function renderWebhookTestResult(d) {
        const esc = wfEsc;
        const ok = d.delivered;
        const resp = d.response || {};
        const req = d.request || {};
        const barColor = ok ? '#1e7e34' : '#b26a00';
        const pill = ok
            ? '<span style="background:var(--success-bg, #e6f4ea); color:var(--success-text, #1e7e34); padding:2px 9px; border-radius:var(--radius-xl, 10px); font-size:var(--font-size-xs, 11px); font-weight:600;">Delivered</span>'
            : '<span style="background:var(--warning-bg, #fdf0e2); color:var(--warning-text, #b26a00); padding:2px 9px; border-radius:var(--radius-xl, 10px); font-size:var(--font-size-xs, 11px); font-weight:600;">Not delivered</span>';
        const statusLine = resp.error
            ? 'Transport error: ' + esc(resp.error)
            : 'HTTP ' + esc(resp.status) + ' · ' + esc(resp.ms) + ' ms' + (req.signed ? ' · signed' : '');
        let html = '<div style="border-left:3px solid ' + barColor + '; background:var(--wf-test-surface, #f8fafb); padding:10px var(--space-3, 12px); border-radius:var(--radius-sm, 4px);">';
        html += '<div style="display:flex; align-items:center; gap:10px; margin-bottom:var(--space-2, 8px);">' + pill
            + '<span style="font-size:var(--font-size-sm, 12px); color:var(--text-muted, #55606a);">' + statusLine + '</span></div>';
        // A raw cURL error tells you what broke, not what to do. Where the server
        // recognised the cause, show the plain-English version and a link to the fix.
        if (d.diagnosis) html += renderDiagnosis(d.diagnosis);
        html += '<div style="font-size:var(--font-size-xs, 11px); color:var(--text-dim, #78909c); text-transform:uppercase; letter-spacing:.4px; margin:var(--space-2, 8px) 0 3px;">Sent (sample data)</div>';
        html += '<pre style="background:#263238; color:#eceff1; border-radius:5px; padding:10px; font-size:var(--font-size-xs, 11px); overflow:auto; max-height:160px; white-space:pre-wrap; word-break:break-word; margin:0;">' + esc(req.body || '') + '</pre>';
        if (resp.body) {
            html += '<div style="font-size:var(--font-size-xs, 11px); color:var(--text-dim, #78909c); text-transform:uppercase; letter-spacing:.4px; margin:10px 0 3px;">Response</div>';
            html += '<pre style="background:#263238; color:#eceff1; border-radius:5px; padding:10px; font-size:var(--font-size-xs, 11px); overflow:auto; max-height:160px; white-space:pre-wrap; word-break:break-word; margin:0;">' + esc(resp.body) + '</pre>';
        }
        html += '</div>';
        return html;
    }

    /**
     * Show/hide fields whose `show_when` condition (another arg's current value)
     * isn't met — e.g. the webhook Message field only for the chat presets, the
     * raw JSON body only for Custom.
     */
    function applyArgVisibility(host, n) {
        if (!host) return;
        host.querySelectorAll('[data-arg-fg]').forEach(fg => {
            const sw = fg._showWhen;
            if (!sw) return;
            let show = true;
            Object.keys(sw).forEach(key => {
                const cur = (n && n.args && key in n.args) ? String(n.args[key]) : '';
                if (!(sw[key] || []).map(String).includes(cur)) show = false;
            });
            fg.style.display = show ? '' : 'none';
        });
    }

    /**
     * Writes one arg control's value into the selected action node (an empty text value removes the arg), then refreshes the node, conditional fields and webhook hints.
     */
    function updateActionArgFromControl(argName, type, ctrl) {
        const n = findNode(selectedNodeId);
        if (!n || n.kind !== 'action') return;
        let val;
        if (type === 'bool') val = ctrl.checked;
        else val = ctrl.value;
        n.args = n.args || {};
        if (val === '' && type !== 'bool') delete n.args[argName];
        else n.args[argName] = val;
        refreshNode(n);
        // Re-apply conditional visibility (e.g. changing the webhook preset
        // swaps the Message / Raw JSON body fields).
        const argsHost = document.getElementById('wfActArgsHost');
        applyArgVisibility(argsHost, n);
        // …and the format-dependent hints: switching Slack → Discord changes both
        // the markdown advice and whether the pasted URL still looks right.
        if (n.type === 'send_webhook') applyFormatHints(argsHost, n);
        markDirty();
    }

    /** Wires the workflow name, description and active switch so edits update the workflow and mark it unsaved. */
    function bindWorkflowDetailEvents() {
        ['wfName', 'wfDescription'].forEach(id => {
            document.getElementById(id).addEventListener('input', () => {
                workflow.name        = document.getElementById('wfName').value;
                workflow.description = document.getElementById('wfDescription').value;
                markDirty();
            });
        });
        document.getElementById('wfActive').addEventListener('change', () => {
            workflow.isActive = document.getElementById('wfActive').checked;
            markDirty();
        });
        document.getElementById('wfStopAfter').addEventListener('change', () => {
            workflow.stopAfter = document.getElementById('wfStopAfter').checked;
            markDirty();
        });
        // GH #209. A new workflow starts in the default the page worked out.
        const company = document.getElementById('wfCompany');
        if (company) {
            if (!window.WF_ID) company.value = company.dataset.default || '';
            company.addEventListener('change', markDirty);
        }
    }

    // Detail-panel handlers exposed via WFE.* for inline onchange / oninput.
    function updateTriggerFromDetail() {
        triggerEvent = document.getElementById('wfTrigger').value;
        // GH #274: an arg still holding a starting value follows the new trigger -
        // {{ticket.id}} becomes {{task.ticket_id}} on a task trigger, and back. A value
        // somebody typed is left alone.
        nodes.forEach(n => {
            if (n.kind !== 'action' || !n.args) return;
            const def = (window.WF_ACTION_DEFS || {})[n.type] || {};
            Object.keys(def.args || {}).forEach(k => {
                const s = def.args[k];
                if (!s || typeof s !== 'object' || !s.trigger_defaults) return;
                const starts = [s.default].concat(Object.values(s.trigger_defaults));
                if (starts.includes(n.args[k])) n.args[k] = argDefault(s, false);
            });
        });
        if (selectedNodeId) { const sel = findNode(selectedNodeId); if (sel && sel.kind === 'action') showDetailForAction(sel); }
        // Re-render: the trigger node label updates, and any condition node's
        // field-dropdown options will need to refresh next time it's selected.
        renderAll();   // GH #364: branches redraw whole (their field names depend on the trigger)
        markDirty();
    }
    /**
     * Applies the condition detail panel to the selected node - a new field rebuilds the operators, and a new field or operator reshapes the value to suit.
     */
    function updateConditionFromDetail() {
        const n = findNode(selectedNodeId);
        if (!n || n.kind !== 'condition') return;
        const newField = document.getElementById('wfCondField').value;
        const newOp    = document.getElementById('wfCondOp').value;
        const fieldChanged = (newField !== n.field);
        const opChanged    = (newOp !== n.op);
        n.field = newField;
        n.op    = newOp;

        // Field change can flip the field between lookup ↔ free-text, which
        // changes the available operators. Rebuild the op dropdown so the
        // user sees the right set.
        if (fieldChanged) {
            rebuildOperatorDropdown(n);
            // rebuildOperatorDropdown may have upgraded n.op (equals → in,
            // not_equals → not_in) when moving to a lookup field. Pull the
            // possibly-changed value out of the select for downstream use.
            n.op = document.getElementById('wfCondOp').value;
        }

        if (fieldChanged || opChanged) {
            // Pick the right default value shape for the (possibly new) op.
            if (n.op === 'in' || n.op === 'not_in') n.value = Array.isArray(n.value) ? n.value : (n.value != null && n.value !== '' ? [String(n.value)] : []);
            else if (n.op === 'is_empty' || n.op === 'is_not_empty') n.value = '';
            else n.value = Array.isArray(n.value) ? (n.value[0] ?? '') : (n.value ?? '');
            renderConditionValueInput(n);
        } else {
            const ctrl = document.getElementById('wfCondValue');
            if (ctrl) n.value = ctrl.value;
        }
        refreshNode(n);
        markDirty();
    }
    /** Changes the selected action's type, replacing its args with the new type's defaults and redrawing the form. */
    function updateActionTypeFromDetail() {
        const n = findNode(selectedNodeId);
        if (!n || n.kind !== 'action') return;
        n.type = document.getElementById('wfActType').value;
        // Reset args and seed defaults from the new action's spec so the
        // user sees the right per-arg controls (and pre-filled `{{ticket.id}}`
        // / similar defaults) rather than the previous action's keys.
        const def = window.WF_ACTION_DEFS[n.type] || {};
        const next = {};
        Object.keys(def.args || {}).forEach(k => {
            // Changing the action's type makes it a new action: new_default applies (GH #268).
            const v = argDefault(def.args[k], true);
            if (v !== undefined) next[k] = v;
        });
        n.args = next;
        showDetailForAction(n);
        refreshNode(n);
        markDirty();
    }

    // =========================================================
    //  Dirty flag + status pip
    // =========================================================
    function markDirty() {
        dirty = true;
        setStatus('unsaved');
    }
    /** Shows the save status pip - idle, unsaved, saving or saved. */
    function setStatus(state) {
        const el = document.getElementById('wfStatus');
        if (!el) return;
        const states = {
            idle:    { html: '', cls: '' },
            unsaved: { html: 'Unsaved changes', cls: 'wf-status-unsaved' },
            saving:  { html: '<span class="wf-status-dot"></span> Saving…', cls: 'wf-status-saving' },
            saved:   { html: '<span class="wf-status-tick">✓</span> Saved', cls: 'wf-status-saved' },
        };
        const s = states[state] || states.idle;
        el.className = 'wf-status ' + s.cls;
        el.innerHTML = s.html;
    }

    // =========================================================
    //  Save / Test fire
    // =========================================================
    async function save() {
        if (!workflow.name.trim()) {
            window.showToast(window.t('workflow.toast.name_required'), 'error');
            return;
        }
        // No "actions required" block — let the user save in-progress drafts.
        // We warn after a successful save if there are 0 actions, so they
        // know the workflow won't do anything useful yet.
        const actionNodes = nodes.filter(n => n.kind === 'action' || n.kind === 'branch');   // GH #364: a branch is a step too
        setStatus('saving');

        // Sort by y so execution order matches visual order on the canvas.
        const conditions = nodes.filter(n => n.kind === 'condition')
            .slice().sort((a, b) => a.y - b.y)
            .map(n => ({ field: n.field, op: n.op, value: n.value, x: n.x, y: n.y }));
        const actions = actionNodes
            .slice().sort((a, b) => a.y - b.y)
            .map(n => n.kind === 'branch' ? Object.assign(branchToStored(n), { x: n.x, y: n.y }) : ({ type: n.type, args: n.args || {}, x: n.x, y: n.y }));

        const payload = {
            id: workflow.id || null,
            name: workflow.name.trim(),
            description: workflow.description.trim(),
            trigger_event: triggerEvent,
            conditions, actions,
            is_active: workflow.isActive ? 1 : 0,
            stop_after: workflow.stopAfter ? 1 : 0,   // discussion #304
        };
        // GH #209. Only on an install with companies; '' = shared.
        const company = document.getElementById('wfCompany');
        if (company) payload.company_id = company.value === '' ? null : +company.value;
        try {
            const r = await fetch(window.WF_API + 'save.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload),
            });
            const d = await r.json();
            if (!d.success) {
                setStatus('unsaved');
                window.showToast(d.error || 'Save failed', 'error');
                return;
            }
            // Saved successfully. If the workflow has no actions yet, tell
            // the user it won't do anything — but don't block the save.
            if (!actionNodes.length) {
                window.showToast(window.t('workflow.toast.saved_no_actions'), 'info');
            } else {
                window.showToast(window.t('workflow.toast.saved'), 'success');
            }
            dirty = false;
            setStatus('saved');
            if (!workflow.id && d.id) {
                workflow.id = d.id;
                window.WF_ID = d.id;
                window.history.replaceState({}, '', 'editor.php?id=' + d.id);
                setRunButtonsEnabled(true);
            }
        } catch (e) {
            setStatus('unsaved');
            window.showToast('Save failed', 'error');
        }
    }

    // Build a synthetic payload from the workflow's own conditions so Test
    // fire actually exercises the action path. For each condition with an
    // equality-ish op we set `payload[field] = value` (or the first item of
    // a list), so the condition trivially passes. Other ops (is_empty /
    // is_not_empty / contains / gt / lt) get a sensible sentinel. The user
    // wants Test fire to mean "do my actions run when conditions pass" —
    // an empty payload would skip every workflow that has any condition.
    function buildTestFirePayload() {
        const payload = {};
        const conditions = nodes.filter(n => n.kind === 'condition');
        /** Sets a dotted path (ticket.priority_id) inside the test payload, creating the objects on the way. */
        const setPath = (path, value) => {
            const parts = String(path).split('.');
            let cur = payload;
            for (let i = 0; i < parts.length - 1; i++) {
                const p = parts[i];
                if (typeof cur[p] !== 'object' || cur[p] === null) cur[p] = {};
                cur = cur[p];
            }
            cur[parts[parts.length - 1]] = value;
        };
        for (const c of conditions) {
            // TRAP: a condition node keeps field / op / value on ITSELF (addConditionNode),
            // not under .data. This read c.data.field until 4.0.1, so the payload was always
            // {} and every workflow with a condition came back "skipped" on Test fire.
            const field = c.field;
            const op = c.op || 'equals';
            const val = c.value === undefined ? null : c.value;
            if (!field) continue;
            switch (op) {
                case 'equals':
                case 'not_equals':
                    setPath(field, op === 'equals' ? val : (val == null ? '__not_match__' : val + '_x'));
                    break;
                case 'in':
                case 'not_in': {
                    let first = null;
                    if (Array.isArray(val)) first = val[0];
                    else if (typeof val === 'string' && val.indexOf(',') !== -1) first = val.split(',')[0].trim();
                    else first = val;
                    setPath(field, op === 'in' ? first : (first == null ? '__not_match__' : first + '_x'));
                    break;
                }
                case 'contains':
                case 'not_contains':
                    setPath(field, op === 'contains' ? ('test ' + (val || '') + ' value') : '__not_match__');
                    break;
                case 'gt': setPath(field, (parseFloat(val) || 0) + 1); break;
                case 'lt': setPath(field, (parseFloat(val) || 0) - 1); break;
                case 'is_empty':     setPath(field, ''); break;
                case 'is_not_empty': setPath(field, 'x'); break;
                default: setPath(field, val);
            }
        }
        return payload;
    }

    /**
     * Dry run — evaluate the conditions for real, but describe the actions
     * instead of executing them. Nothing is written, emailed or queued, so
     * this is safe to point at a live workflow.
     */
    async function dryRun() {
        return testFire(true);
    }

    /**
     * Runs the saved workflow through fire.php with a test payload - for real, or as a dry run that only describes the actions - then reloads the run history.
     */
    async function testFire(isDryRun) {
        if (!workflow.id) { window.showToast('Save the workflow first.', 'error'); return; }
        if (dirty) {
            window.showToast(window.t('workflow.toast.run_unsaved'), 'info');
        }
        window.showToast(window.t(isDryRun ? 'workflow.toast.dry_run_started' : 'workflow.toast.fire_started'), 'info');
        try {
            const r = await fetch(window.WF_API + 'fire.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ id: workflow.id, payload: buildTestFirePayload(), dry_run: !!isDryRun }),
            });
            const d = await r.json();
            if (d.success) {
                const status = d.result.status;
                window.showToast(
                    window.t(isDryRun ? 'workflow.toast.dry_run_done' : 'workflow.toast.fire_done').replace('%s', status),
                    status === 'failed' ? 'error' : 'success'
                );
                const re = await fetch(window.WF_API + 'get.php?id=' + workflow.id, { credentials: 'same-origin' });
                const dd = await re.json();
                if (dd.success) renderExecutions(dd.executions || []);
            } else {
                window.showToast(window.t('workflow.toast.fire_failed').replace('%s', d.error || ''), 'error');
            }
        } catch (e) { window.showToast('Test fire failed', 'error'); }
    }

    /** Lists recent runs with their status pill, start time, any error, and a dry run's would-have-done steps. */
    /** GH #364: "Took branch 2 "XYZ"", "Took Otherwise", "Took case 1", "Took Default" - the words for a branch's path. */
    function branchTakenText(s) {
        const T = (k, p) => window.t('workflow.branch.' + k, p);
        const key = String(s.taken || '');
        const label = s.taken_label ? ' "' + s.taken_label + '"' : '';
        if (key.startsWith('branch:')) return T('took_branch', { n: +key.slice(7) + 1 }) + label;
        if (key.startsWith('case:'))   return T('took_case', { n: +key.slice(5) + 1 }) + label;
        return T(key === 'otherwise' ? 'took_otherwise' : 'took_default');
    }
    function renderExecutions(execs) {
        const host = document.getElementById('execList');
        if (!host) return;
        if (!execs.length) {
            host.innerHTML = '<em>No runs yet. Test-fire the workflow to see one here.</em>';
            return;
        }
        /** Escapes text for safe use in HTML. */
        const escHtml = s => {
            const d = document.createElement('div');
            d.textContent = s == null ? '' : String(s);
            return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        };
        /** Formats a run's UTC start time in the analyst's zone, or returns it unchanged if formatting fails. */
        const fmtDate = s => {
            if (!s) return '';
            // started_datetime is a server-stamped UTC instant → show in the analyst's zone.
            try { return window.fmtDateTime(s); }
            catch (e) { return s; }
        };
        // A dry run's whole value is in its step log — "here is what it WOULD
        // have done" — so unlike a real run we render the steps inline rather
        // than just a status pill.
        const dryStepsHtml = (e) => {
            if (!e.is_dry_run) return '';
            // GH #364: a branch shows the path it would take, its actions indented beneath.
            let count = 0;
            const rowsFor = (list, depth) => list.map(s => {
                if (s.kind === 'branch') {
                    return '<div style="margin-left:' + (depth * 14) + 'px;"><div style="margin-bottom: 6px;"><strong>' + escHtml(branchTakenText(s)) + '</strong></div>'
                         + '<div style="padding-left:var(--space-2, 8px); border-left:3px solid var(--wf-branch, #7c3aed);">' + rowsFor(s.steps || [], 0) + '</div></div>';
                }
                if (s.status !== 'dry_run') return '';
                count++;
                const args = Object.entries(s.would_args || {})
                    .filter(([, v]) => v !== '' && v !== null)
                    .map(([k, v]) => '<div><code>' + escHtml(k) + ':</code> ' + escHtml(v) + '</div>')
                    .join('');
                return '<div style="margin-bottom: 6px;"><strong>' + escHtml(s.would_run || s.type) + '</strong>' + args + '</div>';
            }).join('');
            const rows = rowsFor(e.step_log || [], 0);
            if (!count && !(e.step_log || []).some(s => s.kind === 'branch')) {
                return '<div class="wf-dry-steps"><em>' + escHtml(window.t('workflow.dry_run.no_actions')) + '</em></div>';
            }
            return '<div class="wf-dry-steps"><div style="margin-bottom: 6px;">'
                 + escHtml(window.t('workflow.dry_run.would_have')) + '</div>' + rows + '</div>';
        };

        host.innerHTML = execs.map(e => {
            const pill = e.status === 'success'  ? '<span class="status-badge status-active">' + escHtml(window.t('workflow.status.success')) + '</span>'
                       : e.status === 'failed'   ? '<span class="status-badge status-inactive">' + escHtml(window.t('workflow.status.failed'))  + '</span>'
                       : e.status === 'skipped'  ? '<span class="status-badge"   style="background:#fef3c7;color:#92400e;">' + escHtml(window.t('workflow.status.skipped')) + '</span>'
                       : e.status === 'aborted'  ? '<span class="status-badge"   style="background:#fee2e2;color:#991b1b;">' + escHtml(window.t('workflow.status.aborted')) + '</span>'
                       :                           '<span class="status-badge"   style="background:#e0e7ff;color:#3730a3;">' + escHtml(window.t('workflow.status.running')) + '</span>';
            const dryPill = e.is_dry_run
                ? '<span class="wf-dry-pill">' + escHtml(window.t('workflow.dry_run.pill')) + '</span>'
                : '';
            return `<div style="padding: var(--space-2, 8px) 0; border-bottom: 1px solid var(--border-soft, #f0f0f0);">
                ${pill}${dryPill}
                <div style="font-size: var(--font-size-sm, 12px); color: var(--text-dim, #888); margin-top: var(--space-1, 4px);">${escHtml(fmtDate(e.started_datetime))}</div>
                ${e.error_message ? '<div style="font-size: var(--font-size-sm, 12px); color: var(--danger-text, #c33); margin-top: var(--space-1, 4px);">' + escHtml(e.error_message) + '</div>' : ''}
                ${dryStepsHtml(e)}
            </div>`;
        }).join('');
    }

    // =========================================================
    //  Branching (GH #364)
    //  -----------------------------------------------------------------
    //  A branch is a step in the action list like an action, drawn as one
    //  box holding its paths side by side ("lanes"): If's branches and
    //  Otherwise, or Choose's cases and Default. Each lane holds its own
    //  action cards - and, up to MAX_BRANCH_DEPTH, branches of its own.
    //  Otherwise / Default is ALWAYS there and cannot be removed, so an
    //  unexpected value always has somewhere to go.
    //
    //  Model (editor only; branchToStored() writes the engine's shape):
    //    branch {id, kind:'branch', type, field, compare, lanes[], parent?}
    //    lane   {id, kind:'lane', role: branch|case|otherwise|default, label,
    //            match, values[], conds[], items[], parent: branch}
    //    items in a lane: {kind:'action', type, args, parent: lane} or a branch
    //    conds in a lane: {kind:'condition', field, op, value, parent: lane}
    //  Every item gets a local id; registry maps it back for findNode().
    // =========================================================
    const BRANCH_TYPES = ['branch_if', 'branch_switch'];
    const MAX_BRANCH_DEPTH = 3;
    const registry = new Map();
    /** Translate a branch string. */
    const BT = (k, p) => window.t('workflow.branch.' + k, p);

    /** The selected thing by id: a canvas node, or anything inside a branch. */
    function findNode(id) {
        return nodes.find(x => x.id === id) || registry.get(id) || null;
    }
    /** Redraw an edited item: its own element, or the branch box it sits in. */
    function refreshNode(n) {
        if (n && n.el && n.kind !== 'branch') { n.el.innerHTML = renderNodeContent(n); return; }
        renderAll();
    }
    /** A node's drawn size; a branch box is as big as its content. */
    function sizeOf(n) {
        if (n.kind === 'branch') {
            return { w: (n.el && n.el.offsetWidth) || 360, h: (n.el && n.el.offsetHeight) || 220 };
        }
        return SIZE[n.kind];
    }
    /** How many branches deep an item is (a top-level branch is 0). */
    function depthOf(b) {
        let d = 0, p = b.parent;
        while (p) { if (p.kind === 'branch') d++; p = p.parent; }
        return d;
    }
    /** Give an item an id and remember it. */
    function reg(o) { o.id = nextLocalId--; registry.set(o.id, o); return o; }

    /** Engine shape -> editor model. */
    function branchFromStored(a, parent) {
        const args = a.args || {};
        const b = reg({ kind: 'branch', type: a.type, field: args.field || '', compare: args.compare === 'contains' ? 'contains' : 'equals', lanes: [], parent });
        const lane = (role, src) => {
            const l = reg({ kind: 'lane', role, label: (src && src.label) || '', match: (src && src.match) === 'any' ? 'any' : 'all',
                            values: Array.isArray(src && src.values) ? src.values.map(String) : [], conds: [], items: [], parent: b });
            ((src && src.conditions) || []).forEach(c => l.conds.push(reg({ kind: 'condition', field: c.field || '', op: c.op || 'equals', value: c.value ?? '', parent: l })));
            ((src && src.actions) || []).forEach(x => l.items.push(itemFromStored(x, l)));
            return l;
        };
        if (a.type === 'branch_if') {
            (args.branches || []).forEach(br => b.lanes.push(lane('branch', br)));
            b.lanes.push(lane('otherwise', args.otherwise || {}));
        } else {
            (args.cases || []).forEach(c => b.lanes.push(lane('case', c)));
            b.lanes.push(lane('default', args.default || {}));
        }
        return b;
    }
    /** One stored entry inside a path -> an action item or a nested branch. */
    function itemFromStored(x, lane) {
        if (BRANCH_TYPES.includes(x.type)) return branchFromStored(x, lane);
        return reg({ kind: 'action', type: x.type || 'log_message', args: x.args || {}, parent: lane });
    }
    /** Editor model -> engine shape. */
    function branchToStored(b) {
        const items = l => l.items.map(i => i.kind === 'branch' ? branchToStored(i) : { type: i.type, args: i.args || {} });
        if (b.type === 'branch_if') {
            return { type: 'branch_if', args: {
                branches: b.lanes.filter(l => l.role === 'branch').map(l => ({ label: l.label, match: l.match,
                    conditions: l.conds.map(c => ({ field: c.field, op: c.op, value: c.value })), actions: items(l) })),
                otherwise: { actions: items(b.lanes.find(l => l.role === 'otherwise') || { items: [] }) },
            } };
        }
        return { type: 'branch_switch', args: {
            field: b.field, compare: b.compare,
            cases: b.lanes.filter(l => l.role === 'case').map(l => ({ label: l.label, values: l.values, actions: items(l) })),
            default: { actions: items(b.lanes.find(l => l.role === 'default') || { items: [] }) },
        } };
    }
    /** A new, sensible branch: If with one branch and one empty condition; Choose on the first field with one case. */
    function newBranch(type, parent) {
        const field = (window.WF_FIELDS_BY_TRIG[triggerEvent] || [])[0] || '';
        if (type === 'branch_if') {
            return branchFromStored({ type, args: { branches: [{ label: '', match: 'all', conditions: [{ field, op: 'equals', value: '' }], actions: [] }], otherwise: { actions: [] } } }, parent);
        }
        return branchFromStored({ type, args: { field, compare: 'equals', cases: [{ label: '', values: [], actions: [] }], default: { actions: [] } } }, parent);
    }
    /** A new action of the first type, with that type's defaults (as Add action does). */
    function newActionArgs(type) {
        const def = window.WF_ACTION_DEFS[type] || {};
        const out = {};
        Object.keys(def.args || {}).forEach(k => { const v = argDefault(def.args[k], true); if (v !== undefined) out[k] = v; });
        return out;
    }

    /** Toolbar: Add branch -> If / Otherwise or Choose by value, below the stack. */
    function addBranch(type) {
        const lastY = lowestNodeY('action', 'branch', 'condition', 'trigger');
        const b = newBranch(type === 'branch_switch' ? 'branch_switch' : 'branch_if', null);
        b.x = COL_X; b.y = snap(lastY + ROW_GAP);
        nodes.push(b);
        closeBranchMenu();
        renderAll();
        selectNode(b.id);
        markDirty();
    }
    function toggleBranchMenu(e) {
        if (e) e.stopPropagation();
        const m = document.getElementById('wfBranchMenu');
        if (m) m.hidden = !m.hidden;
    }
    function closeBranchMenu() { const m = document.getElementById('wfBranchMenu'); if (m) m.hidden = true; }
    document.addEventListener('click', e => { if (!e.target.closest || !e.target.closest('.wf-branch-menu-wrap')) closeBranchMenu(); });

    // ---------- drawing ----------
    /** The positioned box for a top-level branch. */
    function createBranchEl(el, n) {
        registryRebuild();
        el.innerHTML = branchHtml(n);
        el.addEventListener('mousedown', e => onBranchMouseDown(e, n));
        return el;
    }
    /** Re-register every item (ids are stable; this only refills the map after a load or AI apply). */
    function registryRebuild() {
        const walk = b => { registry.set(b.id, b); b.lanes.forEach(l => { registry.set(l.id, l); l.conds.forEach(c => registry.set(c.id, c)); l.items.forEach(i => i.kind === 'branch' ? walk(i) : registry.set(i.id, i)); }); };
        nodes.filter(x => x.kind === 'branch').forEach(walk);
    }
    const esc = s => { const d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;'); };
    /** The label of a lookup id, or the id. */
    function lookupLabelFor(field, id) {
        const lookup = window.WF_LOOKUP_VALUES[field] || null;
        if (!lookup) return String(id);
        const row = lookup.find(v => String(v.id) === String(id));
        return row ? row.label : String(id);
    }
    /** One line saying what a path is for. */
    function laneTitle(l) {
        const b = l.parent;
        if (l.role === 'otherwise') return BT('otherwise');
        if (l.role === 'default')   return BT('default');
        const n = b.lanes.filter(x => x.role === l.role).indexOf(l) + 1;
        const head = l.role === 'branch' ? (n === 1 ? BT('if') : BT('else_if')) : BT('case_n', { n });
        return head + (l.label ? ': ' + l.label : '');
    }
    function laneSummary(l) {
        if (l.role === 'otherwise' || l.role === 'default') return BT('when_nothing');
        if (l.role === 'case') {
            if (!l.values.length) return BT('no_values');
            return l.values.map(v => lookupLabelFor(l.parent.field, v)).join(', ');
        }
        const joiner = ' ' + (l.match === 'any' ? BT('or') : BT('and')) + ' ';
        return l.conds.map(c => (c.field || '?').split('.').pop() + ' ' + (window.WF_OPS[c.op] || c.op) + ' '
            + (Array.isArray(c.value) ? c.value.map(v => lookupLabelFor(c.field, v)).join('/') : lookupLabelFor(c.field, c.value ?? ''))).join(joiner) || BT('no_conditions');
    }
    /** An action card's title and one-line summary - the same words as a canvas action box. */
    function chipHtml(i) {
        const tmp = { kind: 'action', type: i.type, args: i.args };
        return '<div class="wf-br-chip" data-sel="' + i.id + '">' + renderNodeContent(tmp) + '</div>';
    }
    function branchHtml(b) {
        const d = depthOf(b);
        const head = b.type === 'branch_if'
            ? '<span class="wf-br-kind">' + esc(BT('if_title')) + '</span>'
            : '<span class="wf-br-kind">' + esc(BT('switch_title')) + '</span> <span class="wf-br-field">' + esc((b.field || '?').split('.').pop()) + ' · ' + esc(b.compare === 'contains' ? BT('compare_contains') : BT('compare_equals')) + '</span>';
        const lanes = b.lanes.map(l => {
            const isDefault = l.role === 'otherwise' || l.role === 'default';
            const items = l.items.map(i => i.kind === 'branch' ? branchHtml(i) : chipHtml(i)).join('') || '<div class="wf-br-empty">' + esc(BT('nothing_here')) + '</div>';
            const addBranchBtns = d + 1 < MAX_BRANCH_DEPTH
                ? '<button type="button" class="wf-br-add-btn" data-add-branch="branch_if" data-lane="' + l.id + '">+ ' + esc(BT('add_if')) + '</button>'
                + '<button type="button" class="wf-br-add-btn" data-add-branch="branch_switch" data-lane="' + l.id + '">+ ' + esc(BT('add_choose')) + '</button>' : '';
            return '<div class="wf-br-lane' + (isDefault ? ' is-default' : '') + '">'
                + '<div class="wf-br-lane-head" data-sel="' + l.id + '"><div class="wf-br-lane-title">' + esc(laneTitle(l)) + '</div><div class="wf-br-lane-sub">' + esc(laneSummary(l)) + '</div></div>'
                + '<div class="wf-br-items">' + items + '</div>'
                + '<div class="wf-br-add"><button type="button" class="wf-br-add-btn" data-add-action="' + l.id + '">+ ' + esc(BT('add_action')) + '</button>' + addBranchBtns + '</div>'
                + '</div>';
        }).join('');
        return '<div class="wf-br' + (d ? ' is-nested' : '') + '"' + (d ? ' data-sel="' + b.id + '"' : '') + '>'
            + '<div class="wf-br-head"' + (d ? '' : ' data-head="1"') + '>' + head + '</div>'
            + '<div class="wf-br-lanes">' + lanes + '</div></div>';
    }

    // ---------- clicks inside a branch box ----------
    function onBranchMouseDown(e, n) {
        const t = e.target;
        const addA = t.closest('[data-add-action]');
        const addB = t.closest('[data-add-branch]');
        if (addA || addB) {
            e.stopPropagation(); e.preventDefault();
            const lane = registry.get(+(addA ? addA.dataset.addAction : addB.dataset.lane));
            if (!lane) return;
            let item;
            if (addA) {
                const type = Object.keys(window.WF_ACTION_DEFS)[0];
                item = reg({ kind: 'action', type, args: newActionArgs(type), parent: lane });
            } else {
                item = newBranch(addB.dataset.addBranch, lane);
            }
            lane.items.push(item);
            renderAll();
            selectNode(item.id);
            markDirty();
            return;
        }
        const sel = t.closest('[data-sel]');
        if (sel && !t.closest('[data-head]')) {
            e.stopPropagation(); e.preventDefault();
            canvas.focus({ preventScroll: true });
            selectNode(+sel.dataset.sel);
            return;
        }
        onNodeMouseDown(e, n);   // the top-level head: drag the whole branch, or select it
    }

    /** Remove an item from inside a branch. A path's last condition, and Otherwise / Default, stay. */
    function deleteNested(n) {
        if (n.kind === 'lane') {
            if (n.role === 'otherwise' || n.role === 'default') { window.showToast(BT('cannot_remove_default'), 'error'); return; }
            const b = n.parent;
            if (b.lanes.filter(l => l.role === n.role).length < 2) { window.showToast(BT(n.role === 'case' ? 'need_one_case' : 'need_one_branch'), 'error'); return; }
            b.lanes = b.lanes.filter(l => l !== n);
            selectedNodeId = b.parent ? b.id : b.id;
        } else if (n.kind === 'condition') {
            if (n.parent.conds.length < 2) { window.showToast(BT('need_one_condition'), 'error'); return; }
            n.parent.conds = n.parent.conds.filter(c => c !== n);
            selectedNodeId = n.parent.id;
        } else {
            n.parent.items = n.parent.items.filter(i => i !== n);
            selectedNodeId = n.parent.id;
        }
        registry.delete(n.id);
        renderAll();
        selectNode(selectedNodeId);
        markDirty();
    }

    // ---------- detail panels ----------
    /** The whole branch: what it does, its field for Choose, and adding a path. */
    function showDetailForBranch(b) {
        showBody(b.type === 'branch_if' ? BT('if_title') : BT('switch_title'), 'wfBodyBranch');
        const host = document.getElementById('wfBranchHost');
        const delBtn = document.querySelector('#wfBodyBranch > .wf-detail-delete');
        if (delBtn) delBtn.style.display = '';
        let h = '<p class="wf-br-help">' + esc(BT(b.type === 'branch_if' ? 'if_help' : 'switch_help')) + '</p>';
        if (b.type === 'branch_switch') {
            const fields = window.WF_FIELDS_BY_TRIG[triggerEvent] || [];
            h += '<div class="form-group"><label for="wfBrField">' + esc(BT('field')) + '</label><select id="wfBrField">'
               + fields.map(f => '<option value="' + esc(f) + '"' + (f === b.field ? ' selected' : '') + '>' + esc(f) + '</option>').join('')
               + (b.field && !fields.includes(b.field) ? '<option value="' + esc(b.field) + '" selected>' + esc(b.field) + ' (custom)</option>' : '') + '</select></div>';
            const lookup = !!window.WF_LOOKUP_VALUES[b.field];
            h += '<div class="form-group"><label for="wfBrCompare">' + esc(BT('compare')) + '</label><select id="wfBrCompare">'
               + '<option value="equals"' + (b.compare === 'equals' ? ' selected' : '') + '>' + esc(BT('compare_equals')) + '</option>'
               + (lookup ? '' : '<option value="contains"' + (b.compare === 'contains' ? ' selected' : '') + '>' + esc(BT('compare_contains')) + '</option>') + '</select>'
               + '<small style="display:block; color:var(--text-dim,#888); margin-top:var(--space-1, 4px);">' + esc(BT('compare_help')) + '</small></div>';
        }
        h += '<button type="button" class="btn btn-secondary" id="wfBrAddPath">+ ' + esc(BT(b.type === 'branch_if' ? 'add_else_if' : 'add_case')) + '</button>';
        h += '<p class="wf-br-help" style="margin-top:14px;">' + esc(BT('default_always')) + '</p>';
        host.innerHTML = h;
        const fieldSel = document.getElementById('wfBrField');
        if (fieldSel) fieldSel.addEventListener('change', () => {
            b.field = fieldSel.value;
            if (window.WF_LOOKUP_VALUES[b.field]) b.compare = 'equals';
            b.lanes.forEach(l => { if (l.role === 'case') l.values = []; });   // a value for the old field means nothing for the new one
            renderAll(); showDetailForBranch(b); markDirty();
        });
        const cmp = document.getElementById('wfBrCompare');
        if (cmp) cmp.addEventListener('change', () => { b.compare = cmp.value; renderAll(); markDirty(); });
        document.getElementById('wfBrAddPath').addEventListener('click', () => {
            const role = b.type === 'branch_if' ? 'branch' : 'case';
            const field = (window.WF_FIELDS_BY_TRIG[triggerEvent] || [])[0] || '';
            const l = reg({ kind: 'lane', role, label: '', match: 'all', values: [], conds: [], items: [], parent: b });
            if (role === 'branch') l.conds.push(reg({ kind: 'condition', field, op: 'equals', value: '', parent: l }));
            b.lanes.splice(b.lanes.length - 1, 0, l);   // before Otherwise / Default, which stays last
            renderAll(); selectNode(l.id); markDirty();
        });
    }
    /** One path: its name, and its conditions (If) or values (Choose). Otherwise / Default just explains itself. */
    function showDetailForLane(l) {
        showBody(laneTitle(l), 'wfBodyBranch');
        const host = document.getElementById('wfBranchHost');
        // Otherwise / Default can never be removed, so it shows no Remove button.
        const delBtn = document.querySelector('#wfBodyBranch > .wf-detail-delete');
        if (delBtn) delBtn.style.display = (l.role === 'otherwise' || l.role === 'default') ? 'none' : '';
        if (l.role === 'otherwise' || l.role === 'default') {
            host.innerHTML = '<p class="wf-br-help">' + esc(BT('default_help')) + '</p>';
            return;
        }
        let h = '<div class="form-group"><label for="wfBrLabel">' + esc(BT('label')) + '</label><input type="text" id="wfBrLabel" autocomplete="off" value="' + esc(l.label) + '" placeholder="' + esc(BT('label_placeholder')) + '"></div>';
        if (l.role === 'branch') {
            h += '<div class="form-group"><label for="wfBrMatch">' + esc(BT('match')) + '</label><select id="wfBrMatch">'
               + '<option value="all"' + (l.match === 'all' ? ' selected' : '') + '>' + esc(BT('match_all')) + '</option>'
               + '<option value="any"' + (l.match === 'any' ? ' selected' : '') + '>' + esc(BT('match_any')) + '</option></select></div>';
            h += '<div class="form-group"><label>' + esc(BT('conditions')) + '</label><div class="wf-br-cond-list">'
               + l.conds.map(c => '<button type="button" class="wf-br-cond" data-cond="' + c.id + '">' + esc((c.field || '?') + ' ' + (window.WF_OPS[c.op] || c.op) + ' '
                   + (Array.isArray(c.value) ? c.value.map(v => lookupLabelFor(c.field, v)).join(', ') : lookupLabelFor(c.field, c.value ?? ''))) + '</button>').join('')
               + '</div><button type="button" class="btn btn-secondary" id="wfBrAddCond" style="margin-top:6px;">+ ' + esc(BT('add_condition')) + '</button></div>';
        } else {
            const b = l.parent;
            const lookup = window.WF_LOOKUP_VALUES[b.field] || null;
            h += '<div class="form-group"><label>' + esc(BT('values')) + '</label>';
            if (lookup) {
                h += '<div class="wf-br-values">' + lookup.map(v => '<label><input type="checkbox" value="' + esc(v.id) + '"' + (l.values.includes(String(v.id)) ? ' checked' : '') + '> ' + esc(v.label) + '</label>').join('') + '</div>';
            } else {
                h += '<textarea id="wfBrValues" rows="4" placeholder="' + esc(BT('values_placeholder')) + '">' + esc(l.values.join('\n')) + '</textarea>'
                   + '<small style="display:block; color:var(--text-dim,#888); margin-top:var(--space-1, 4px);">' + esc(BT(b.compare === 'contains' ? 'values_help_contains' : 'values_help')) + '</small>';
            }
            h += '</div>';
        }
        host.innerHTML = h;
        document.getElementById('wfBrLabel').addEventListener('input', e => { l.label = e.target.value; renderAll(); markDirty(); });
        const match = document.getElementById('wfBrMatch');
        if (match) match.addEventListener('change', () => { l.match = match.value; renderAll(); markDirty(); });
        host.querySelectorAll('[data-cond]').forEach(btn => btn.addEventListener('click', () => selectNode(+btn.dataset.cond)));
        const addCond = document.getElementById('wfBrAddCond');
        if (addCond) addCond.addEventListener('click', () => {
            const field = (window.WF_FIELDS_BY_TRIG[triggerEvent] || [])[0] || '';
            const c = reg({ kind: 'condition', field, op: 'equals', value: '', parent: l });
            l.conds.push(c); renderAll(); selectNode(c.id); markDirty();
        });
        const ta = document.getElementById('wfBrValues');
        if (ta) ta.addEventListener('input', () => { l.values = ta.value.split(/\n|,/).map(s => s.trim()).filter(Boolean); renderAll(); markDirty(); });
        host.querySelectorAll('.wf-br-values input[type=checkbox]').forEach(cb => cb.addEventListener('change', () => {
            l.values = Array.from(host.querySelectorAll('.wf-br-values input:checked')).map(x => x.value); renderAll(); markDirty();
        }));
    }
    // =========================================================
    //  Helpers
    // =========================================================
    function escAttr(s) {
        const d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    // =========================================================
    //  AI co-author (Stage 3)
    //  -----------------------------------------------------------------
    //  The toolbar's AI button opens a modal. The user describes the
    //  workflow they want; we send the prompt + current state to
    //  api/workflow/ai_compose.php which returns a structured proposal.
    //  Apply replaces the canvas with the proposed nodes (preserving
    //  workflow id + active flag so a save round-trip still works).
    // =========================================================
    let aiProposal = null;   // last successful proposal from the API

    /**
     * Opens the AI co-author modal reset to an empty prompt; the "iterate" hint shows only when the canvas already has conditions or actions.
     */
    function openAiModal() {
        const modal = document.getElementById('wfAiModal');
        if (!modal) return;
        // Reset state on each open so a previous proposal doesn't linger.
        aiProposal = null;
        document.getElementById('wfAiResult').style.display = 'none';
        document.getElementById('wfAiGenerateBtn').style.display = '';
        document.getElementById('wfAiApplyBtn').style.display = 'none';
        document.getElementById('wfAiDiscardBtn').style.display = 'none';
        document.getElementById('wfAiPrompt').value = '';
        // Iterate hint surfaces only when there's already content on the canvas.
        const hasContent = nodes.some(n => n.kind === 'condition' || n.kind === 'action' || n.kind === 'branch');
        document.getElementById('wfAiIterateHint').style.display = hasContent ? '' : 'none';
        modal.classList.add('active');
        setTimeout(() => document.getElementById('wfAiPrompt').focus(), 80);
    }
    /** Closes the AI co-author modal. */
    function closeAiModal() {
        const modal = document.getElementById('wfAiModal');
        if (modal) modal.classList.remove('active');
    }

    /** Sends the prompt and the current workflow (without positions) to ai_compose.php and shows the proposal. */
    async function aiGenerate() {
        const prompt = document.getElementById('wfAiPrompt').value.trim();
        if (!prompt) return;
        const btn = document.getElementById('wfAiGenerateBtn');
        btn.disabled = true;
        btn.innerHTML = '<span class="wf-status-dot" style="margin-right:6px;"></span>' + window.t('workflow.ai.thinking');

        // Snapshot the current workflow state so the AI can iterate on it.
        const existing = collectWorkflowForApi(/* dropPositions */ true);

        try {
            const r = await fetch(window.WF_API + 'ai_compose.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ prompt, existing }),
            });
            const d = await r.json();
            if (!d.success) {
                window.showToast(window.t('workflow.toast.ai_failed').replace('%s', d.error || ''), 'error');
                return;
            }
            aiProposal = d;
            renderAiResult(d);
        } catch (e) {
            window.showToast(window.t('workflow.toast.ai_failed').replace('%s', e.message || ''), 'error');
        } finally {
            btn.disabled = false;
            btn.textContent = window.t('workflow.ai.generate');
        }
    }

    // Build a payload that mirrors what save.php expects, with optional
    // `dropPositions` to omit the x/y the canvas tracks — the AI doesn't
    // need to see those.
    function collectWorkflowForApi(dropPositions) {
        const conditions = nodes.filter(n => n.kind === 'condition')
            .slice().sort((a, b) => a.y - b.y)
            .map(n => {
                const o = { field: n.field, op: n.op, value: n.value };
                if (!dropPositions) { o.x = n.x; o.y = n.y; }
                return o;
            });
        const actions = nodes.filter(n => n.kind === 'action' || n.kind === 'branch')
            .slice().sort((a, b) => a.y - b.y)
            .map(n => {
                const o = n.kind === 'branch' ? branchToStored(n) : { type: n.type, args: n.args || {} };
                if (!dropPositions) { o.x = n.x; o.y = n.y; }
                return o;
            });
        return {
            name: workflow.name,
            description: workflow.description,
            trigger_event: triggerEvent,
            conditions, actions,
        };
    }

    /**
     * Shows the AI proposal - explanation, a compact trigger/condition/action preview and any validation warnings - with Apply and Discard.
     */
    function renderAiResult(d) {
        /** Escapes text for safe use in HTML. */
        const escHtml = s => {
            const el = document.createElement('div');
            el.textContent = s == null ? '' : String(s);
            return el.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        };
        document.getElementById('wfAiResult').style.display = '';
        document.getElementById('wfAiGenerateBtn').style.display = 'none';
        document.getElementById('wfAiApplyBtn').style.display = '';
        document.getElementById('wfAiDiscardBtn').style.display = '';

        document.getElementById('wfAiExplanation').textContent = d.explanation || '(no explanation given)';

        // Build a compact preview of the proposed workflow.
        const w = d.workflow || {};
        const trigLabel = window.WF_TRIGGERS[w.trigger_event] || w.trigger_event || '?';
        const parts = [];
        parts.push('<div style="padding: 6px 10px; background: var(--wf-sum-trigger, #fef3c7); color: var(--wf-sum-trigger-text, inherit); border-radius: var(--radius-sm, 4px); margin-bottom: 6px;"><strong>Trigger:</strong> ' + escHtml(trigLabel) + '</div>');
        (w.conditions || []).forEach((c, i) => {
            const op = window.WF_OPS[c.op] || c.op;
            parts.push('<div style="padding: 6px 10px; background: var(--wf-sum-condition, #ffedd5); color: var(--wf-sum-condition-text, inherit); border-radius: var(--radius-sm, 4px); margin-bottom: 6px;"><strong>If</strong> ' + escHtml(c.field) + ' <em style="color:var(--text-dim, #888);">' + escHtml(op) + '</em> ' + escHtml(c.value) + '</div>');
        });
        (w.actions || []).forEach((a, i) => {
            const def = window.WF_ACTION_DEFS[a.type];
            const label = def ? def.label : a.type;
            const args = JSON.stringify(a.args || {});
            parts.push('<div style="padding: 6px 10px; background: var(--wf-sum-action, #dbeafe); color: var(--wf-sum-action-text, inherit); border-radius: var(--radius-sm, 4px); margin-bottom: 6px;"><strong>' + escHtml(label) + '</strong>: <code style="font-size: var(--font-size-sm, 12px);">' + escHtml(args) + '</code></div>');
        });
        if (w.name) {
            parts.unshift('<div style="margin-bottom: var(--space-2, 8px);"><strong>' + escHtml(w.name) + '</strong>' + (w.description ? ' <span style="color:var(--text-dim, #777);">— ' + escHtml(w.description) + '</span>' : '') + '</div>');
        }
        document.getElementById('wfAiPreview').innerHTML = parts.join('');

        // Warnings — only shown when the server validated-down the proposal.
        const wb = document.getElementById('wfAiWarnings');
        const wl = document.getElementById('wfAiWarningsList');
        if (d.warnings && d.warnings.length) {
            wb.style.display = '';
            wl.innerHTML = d.warnings.map(w => '<li>' + escHtml(w) + '</li>').join('');
        } else {
            wb.style.display = 'none';
        }
    }

    /** Throws away the AI proposal and returns the modal to the prompt. */
    function aiDiscard() {
        aiProposal = null;
        // Reset back to the prompt view so the user can try again.
        document.getElementById('wfAiResult').style.display = 'none';
        document.getElementById('wfAiGenerateBtn').style.display = '';
        document.getElementById('wfAiApplyBtn').style.display = 'none';
        document.getElementById('wfAiDiscardBtn').style.display = 'none';
        document.getElementById('wfAiPrompt').focus();
    }

    /**
     * Replaces the canvas with the AI proposal, keeping the workflow's id and active flag, stacks the nodes and marks it unsaved.
     */
    function aiApply() {
        if (!aiProposal) return;
        const w = aiProposal.workflow;
        if (!w) return;

        // Carry over the workflow's id + active flag — the AI owns the rule
        // shape, not the identity / state.
        const keepId       = workflow.id;
        const keepActive   = workflow.isActive;
        const keepStop     = workflow.stopAfter;
        workflow.name        = w.name || workflow.name;
        workflow.description = w.description || workflow.description;
        workflow.id          = keepId;
        workflow.isActive    = keepActive;
        workflow.stopAfter   = keepStop;
        triggerEvent         = w.trigger_event;

        // Replace nodes with the proposal — same auto-layout as a fresh load
        // (trigger pinned, conditions then actions stacked vertically).
        nodes = [];
        addTriggerNode();
        let nextY = TRIGGER_POS.y + SIZE.trigger.h + ROW_GAP;
        (w.conditions || []).forEach(c => {
            addConditionNode(COL_X, nextY, c.field || '', c.op || 'equals', c.value ?? '');
            nextY += SIZE.condition.h + ROW_GAP;
        });
        const lowestCondY = nodes
            .filter(n => n.kind === 'condition')
            .reduce((m, n) => Math.max(m, n.y + SIZE.condition.h), TRIGGER_POS.y + SIZE.trigger.h);
        nextY = lowestCondY + ROW_GAP;
        (w.actions || []).forEach(a => {
            addActionNode(COL_X, nextY, a.type || 'log_message', a.args || {});
            nextY += SIZE.action.h + ROW_GAP;
        });

        // Reflect into the workflow detail panel.
        document.getElementById('wfName').value = workflow.name;
        document.getElementById('wfDescription').value = workflow.description;

        renderAll();
        selectWorkflow();
        markDirty();
        closeAiModal();
        window.showToast(window.t('workflow.toast.ai_applied'), 'success');
    }

    document.addEventListener('DOMContentLoaded', init);

    // Public API used by the editor.php inline handlers and toolbar.
    return {
        addCondition, addAction, deleteSelected,
        addBranch, toggleBranchMenu,   // GH #364
        save, testFire, dryRun,
        closeVarModal, applyVarModal,
        updateTriggerFromDetail,
        updateConditionFromDetail,
        onConditionMultiToggle,
        updateActionTypeFromDetail,
        // AI co-author
        openAiModal, closeAiModal, aiGenerate, aiApply, aiDiscard,
    };
})();

window.WFE = WFE;
