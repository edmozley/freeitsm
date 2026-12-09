/**
 * Projects -> Settings -> Numbering (6.4.0).
 *
 * Draws the format as a row of parts (fixed text, a list, the year, the counter),
 * each movable and removable, with buttons to add more - the format is built,
 * never typed as a template. Below it, the lists and their values, edited in two
 * small dialogs. Everything is read from and saved to api/projects/numbering.php,
 * which checks Cap::PROJECTS_NUMBERING and validates the format
 * (projectNumberingValidate() in includes/projects/numbering.php).
 *
 * The example under the format is worked out here as parts change, the same way
 * projectNumberBuild() does on the server: the first value of each list, this
 * year and 1. Saving replaces it with the server's own.
 *
 * @wiki Project-Numbering-Developer-Guide
 */
(function () {
    'use strict';
    const P = window.Prj;
    if (!P || !document.getElementById('numbering-tab')) return;
    const T = P.T, esc = P.esc;
    const $ = id => document.getElementById(id);
    const SEP_WORD = { '-': 'sep_hyphen', '/': 'sep_slash', '.': 'sep_dot', '': 'sep_none' };
    let st = null;      // the screen from the server
    let parts = [];     // the format being edited

    /** A list by id, or undefined. */
    const listById = id => (st.lists || []).find(l => l.id === Number(id));

    /** Loads the screen from the server and draws it. */
    async function load() {
        let r;
        try { r = await P.api('numbering.php'); } catch (e) { P.toast(e.message, 'error'); return; }
        apply(r);
    }

    /** Takes a server reply (load or save) and redraws everything from it. */
    function apply(r) {
        st = r;
        $('pnNotReady').hidden = r.ready !== false;
        $('pnBody').hidden = r.ready === false;
        if (r.ready === false) return;
        parts = (r.parts || []).map(p => Object.assign({}, p));
        $('pnEnabled').value = r.enabled ? '1' : '0';
        $('pnSeparator').innerHTML = (r.separators || []).map(s => '<option value="' + esc(s) + '">' + esc(T('numbering.' + SEP_WORD[s])) + '</option>').join('');
        $('pnSeparator').value = r.separator;
        $('pnReset').value = r.reset;
        $('pnYear').value = r.year;
        $('pnIssued').textContent = r.issued === 1 ? T('numbering.issued_one') : T('numbering.issued', { count: r.issued || 0 });
        const writable = !!r.can_write;
        document.querySelectorAll('#numbering-tab input, #numbering-tab select, #numbering-tab button').forEach(el => { el.disabled = !writable; });
        drawParts();
        drawLists();
        drawBacklog();
    }

    /** "Number existing projects": only while numbering is on and some projects have no number. */
    function drawBacklog() {
        const b = st.backlog;
        $('pnBacklog').hidden = !b || !b.unnumbered;
        if ($('pnBacklog').hidden) return;
        $('pnBacklogCounts').textContent = T('numbering.existing_counts', { unnumbered: b.unnumbered, eligible: b.eligible });
        $('pnNumberExisting').disabled = !st.can_write || !b.eligible;
        const base = window.PRJ_BASE || '../../';
        $('pnBacklogWaiting').innerHTML = b.waiting ? '<p>' + esc(T('numbering.existing_waiting', { count: b.waiting })) + '</p><ul class="prj-pn-waiting">'
            + b.waiting_list.map(w => '<li><a href="' + esc(base + 'projects/view.php?id=' + w.id) + '">' + esc(w.code + ' ' + w.name) + '</a> <span class="prj-muted">'
                + esc(T('numbering.existing_needs', { what: w.missing.map(m => m === 'start_date' ? T('numbering.existing_start') : m).join(', ') })) + '</span></li>').join('')
            + (b.waiting_hidden ? '<li class="prj-muted">' + esc(T('numbering.existing_hidden', { count: b.waiting_hidden })) + '</li>' : '')
            + '</ul>' : '';
    }

    /** The format's parts as chips, with the list dropdown, the scope ticks and the example. */
    function drawParts() {
        // Keep the scope ticks as the person left them across a redraw.
        const ticks = [...document.querySelectorAll('[data-pn-scope]')];
        if (ticks.length) st.scope = ticks.every(c => c.checked) ? 'all' : ticks.filter(c => c.checked).map(c => Number(c.dataset.pnScope));
        const box = $('pnParts');
        box.innerHTML = parts.map((p, i) => {
            let inner;
            if (p.t === 'text') inner = '<input type="text" class="prj-pn-text" data-pn-i="' + i + '" maxlength="20" value="' + esc(p.v || '') + '" placeholder="' + esc(T('numbering.text_ph')) + '" aria-label="' + esc(T('numbering.part_text')) + '">';
            else if (p.t === 'list') inner = '<span class="prj-pn-name">' + esc((listById(p.id) || {}).name || '?') + '</span>';
            else if (p.t === 'year') inner = '<span class="prj-pn-name">' + esc(T('numbering.part_year')) + '</span>';
            else inner = '<span class="prj-pn-name">' + esc(T('numbering.part_seq')) + '</span> <input type="number" min="1" max="8" class="prj-pn-digits" data-pn-i="' + i + '" value="' + esc(p.digits || 4) + '" aria-label="' + esc(T('numbering.digits')) + '"> <span class="prj-muted">' + esc(T('numbering.digits')) + '</span>';
            // TRAP: the chip's kind class is prj-pn-kind-*, never prj-pn-<kind> - "prj-pn-text" is the text
            // box's own class, and a chip wearing it took the box's 90px width and the box spilled out.
            return '<span class="prj-pn-part prj-pn-kind-' + esc(p.t) + '">'
                + '<button type="button" class="prj-pn-move" data-pn-move="' + i + ':-1" title="' + esc(T('numbering.move_left')) + '" aria-label="' + esc(T('numbering.move_left')) + '"' + (i === 0 ? ' disabled' : '') + '>&lsaquo;</button>'
                + inner
                + '<button type="button" class="prj-pn-move" data-pn-move="' + i + ':1" title="' + esc(T('numbering.move_right')) + '" aria-label="' + esc(T('numbering.move_right')) + '"' + (i === parts.length - 1 ? ' disabled' : '') + '>&rsaquo;</button>'
                + '<button type="button" class="prj-pn-x" data-pn-del="' + i + '" title="' + esc(T('numbering.remove_part')) + '" aria-label="' + esc(T('numbering.remove_part')) + '">&times;</button>'
                + '</span>';
        }).join('');
        // A list can be in the number once: offer only those not in it yet.
        const used = parts.filter(p => p.t === 'list').map(p => p.id);
        $('pnAddList').innerHTML = '<option value="">' + esc(T('numbering.add_list')) + '</option>'
            + (st.lists || []).filter(l => !used.includes(l.id)).map(l => '<option value="' + l.id + '">' + esc(l.name) + '</option>').join('');
        // Scope: one tick per list in the format; 'all' ticks every one.
        const inFormat = parts.filter(p => p.t === 'list');
        const scope = st.scope === 'all' ? null : (st.scope || []);
        $('pnScope').innerHTML = inFormat.length
            ? inFormat.map(p => '<label class="prj-check"><input type="checkbox" data-pn-scope="' + p.id + '"' + (scope === null || scope.includes(p.id) ? ' checked' : '') + '> ' + esc((listById(p.id) || {}).name || '?') + '</label>').join('')
            : '<span class="prj-muted">' + esc(T('numbering.scope_none')) + '</span>';
        drawExample();
    }

    /** The example number, worked out as projectNumberBuild() does on the server. */
    function drawExample() {
        if (!parts.length) { $('pnExample').textContent = T('numbering.example_none'); return; }
        const sep = $('pnSeparator').value;
        const yr = String(new Date().getFullYear());
        $('pnExample').textContent = parts.map(p => {
            if (p.t === 'text') return p.v || '';
            if (p.t === 'list') { const l = listById(p.id); const v = l && l.values.find(x => x.is_active); return v ? v.code : '?'; }
            if (p.t === 'year') return yr;
            return '1'.padStart(Math.max(1, Math.min(8, Number(p.digits) || 4)), '0');
        }).join(sep);
    }

    /** The lists and their values. */
    function drawLists() {
        const lists = st.lists || [];
        $('pnLists').innerHTML = lists.length ? lists.map(l =>
            '<div class="prj-panel prj-pn-listbox">'
            + '<div class="prj-set-head"><h3>' + esc(l.name) + '</h3><div>'
            + '<button type="button" class="prj-icon-btn" data-pn-list-edit="' + l.id + '" title="' + esc(P.TC('edit')) + '" aria-label="' + esc(P.TC('edit')) + '"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4z"/></svg></button>'
            + ' <button type="button" class="btn btn-secondary prj-btn" data-pn-value-add="' + l.id + '">' + esc(T('numbering.value_add')) + '</button></div></div>'
            + (l.values.length ? '<ul class="prj-role-list">' + l.values.map(v =>
                '<li class="prj-role' + (v.is_active ? '' : ' inactive') + '"><div class="prj-role-text"><strong><code>' + esc(v.code) + '</code></strong>' + (v.label ? '<span>' + esc(v.label) + '</span>' : '') + '</div>'
                + (v.in_use ? '<span class="prj-role-use">' + esc(T('numbering.value_in_use', { count: v.in_use })) + '</span>' : '')
                + (v.is_active ? '' : '<span class="prj-role-use">' + esc(T('numbering.value_off')) + '</span>')
                + '<button type="button" class="prj-icon-btn" data-pn-value-edit="' + v.id + '" data-pn-list="' + l.id + '" title="' + esc(P.TC('edit')) + '" aria-label="' + esc(P.TC('edit')) + '"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4z"/></svg></button></li>').join('') + '</ul>'
              : '<p class="prj-muted">' + esc(T('numbering.list_empty')) + '</p>')
            + '</div>').join('')
            : '<p class="prj-muted">' + esc(T('numbering.lists_none')) + '</p>';
        if (!st.can_write) document.querySelectorAll('#pnLists button').forEach(b => { b.disabled = true; });
    }

    /** Sends an action; redraws from the reply. Errors go to errBox when given, else a toast. */
    async function call(body, errBox) {
        if (errBox) errBox.hidden = true;
        try {
            const r = await P.api('numbering.php', body);
            apply(r);
            return true;
        } catch (e) {
            if (errBox) { errBox.textContent = e.message; errBox.hidden = false; } else P.toast(e.message, 'error');
            return false;
        }
    }

    /** Saves the format and its settings. */
    async function save() {
        const ticks = [...document.querySelectorAll('[data-pn-scope]')];
        const body = {
            action: 'save',
            enabled: $('pnEnabled').value === '1',
            parts: parts,
            separator: $('pnSeparator').value,
            scope: ticks.map(c => c.checked ? Number(c.dataset.pnScope) : null).filter(x => x !== null),
            reset: $('pnReset').value,
            year: $('pnYear').value,
        };
        if (await call(body, $('pnError'))) P.toast(T('numbering.saved'));
    }

    function openList(l) {
        $('plmTitle').textContent = l ? T('numbering.list_edit') : T('numbering.list_new');
        $('plmId').value = l ? l.id : '';
        $('plmName').value = l ? l.name : '';
        $('plmDelete').hidden = !l;
        $('plmError').hidden = true;
        P.openModal('prjPnListModal');
        setTimeout(() => $('plmName').focus(), 60);
    }

    function openValue(listId, v) {
        $('pvmTitle').textContent = v ? T('numbering.value_edit') : T('numbering.value_new');
        $('pvmId').value = v ? v.id : '';
        $('pvmList').value = listId;
        $('pvmCode').value = v ? v.code : '';
        $('pvmLabel').value = v ? (v.label || '') : '';
        $('pvmActive').checked = v ? !!v.is_active : true;
        $('pvmDelete').hidden = !v;
        $('pvmError').hidden = true;
        P.openModal('prjPnValueModal');
        setTimeout(() => $('pvmCode').focus(), 60);
    }

    function wire() {
        document.querySelectorAll('[data-pn-add]').forEach(b => b.addEventListener('click', () => {
            const t = b.dataset.pnAdd;
            parts.push(t === 'text' ? { t: 'text', v: '' } : t === 'seq' ? { t: 'seq', digits: 4 } : { t: t });
            drawParts();
            if (t === 'text') { const ins = document.querySelectorAll('input.prj-pn-text'); if (ins.length) ins[ins.length - 1].focus(); }
        }));
        $('pnAddList').addEventListener('change', () => {
            const id = Number($('pnAddList').value);
            if (id) { parts.push({ t: 'list', id: id }); drawParts(); }
        });
        $('pnParts').addEventListener('click', e => {
            const del = e.target.closest('[data-pn-del]');
            if (del) { parts.splice(Number(del.dataset.pnDel), 1); drawParts(); return; }
            const mv = e.target.closest('[data-pn-move]');
            if (mv) {
                const [i, d] = mv.dataset.pnMove.split(':').map(Number);
                const j = i + d;
                if (j < 0 || j >= parts.length) return;
                [parts[i], parts[j]] = [parts[j], parts[i]];
                drawParts();
            }
        });
        $('pnParts').addEventListener('input', e => {
            const i = e.target.dataset.pnI;
            if (i === undefined) return;
            if (e.target.classList.contains('prj-pn-text')) parts[i].v = e.target.value;
            else parts[i].digits = Number(e.target.value) || 4;
            drawExample();
        });
        $('pnSeparator').addEventListener('change', drawExample);
        $('pnSave').addEventListener('click', save);
        $('pnNumberExisting').addEventListener('click', async () => {
            const n = (st.backlog || {}).eligible || 0;
            if (!n) { P.toast(T('numbering.existing_nothing'), 'error'); return; }
            if (!confirm(T('numbering.existing_confirm', { count: n }))) return;
            $('pnNumberExisting').disabled = true;
            try {
                const r = await P.api('numbering.php', { action: 'number_existing' });
                apply(r);
                P.toast(T('numbering.existing_done', { count: r.numbered || 0 }));
            } catch (e) { P.toast(e.message, 'error'); drawBacklog(); }
        });
        $('pnListAdd').addEventListener('click', () => openList(null));
        $('pnLists').addEventListener('click', e => {
            const le = e.target.closest('[data-pn-list-edit]');
            if (le) { openList(listById(le.dataset.pnListEdit)); return; }
            const va = e.target.closest('[data-pn-value-add]');
            if (va) { openValue(va.dataset.pnValueAdd, null); return; }
            const ve = e.target.closest('[data-pn-value-edit]');
            if (ve) { const l = listById(ve.dataset.pnList); openValue(l.id, l.values.find(v => v.id === Number(ve.dataset.pnValueEdit))); }
        });
        $('plmSave').addEventListener('click', async () => {
            if (await call({ action: 'list_save', id: $('plmId').value || null, name: $('plmName').value.trim() }, $('plmError'))) P.closeModal('prjPnListModal');
        });
        $('plmName').addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); $('plmSave').click(); } });
        $('plmDelete').addEventListener('click', async () => {
            const l = listById($('plmId').value);
            if (!l || !confirm(T('numbering.delete_list_confirm', { name: l.name }))) return;
            if (await call({ action: 'list_delete', id: l.id }, $('plmError'))) P.closeModal('prjPnListModal');
        });
        $('pvmSave').addEventListener('click', async () => {
            const body = { action: 'value_save', id: $('pvmId').value || null, list_id: Number($('pvmList').value),
                           code: $('pvmCode').value.trim(), label: $('pvmLabel').value.trim(), is_active: $('pvmActive').checked };
            if (await call(body, $('pvmError'))) P.closeModal('prjPnValueModal');
        });
        $('pvmDelete').addEventListener('click', async () => {
            if (!confirm(T('numbering.delete_value_confirm', { code: $('pvmCode').value }))) return;
            if (await call({ action: 'value_delete', id: Number($('pvmId').value) }, $('pvmError'))) P.closeModal('prjPnValueModal');
        });
    }

    wire();
    load();
})();
