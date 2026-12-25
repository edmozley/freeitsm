/**
 * Major incidents -> Settings (wiki Major-Incidents-Design, stage 1): criteria and roles.
 *
 * The house layout (UI-Style-Guide, "Layout of a settings page"; the pattern of
 * assets/js/logistics-settings.js): each tab is a table of records - name first, order as up and
 * down arrows, row actions as icons - and Add / Edit open the shared dialog (.modal). Saved
 * through api/major-incidents/settings.php, which checks each tab's permission; the service
 * (includes/services/major_incidents.php) validates every value. Nothing is deleted: a record
 * that is no longer wanted is switched off (In use), because major incidents refer to it.
 *
 * TRAP: renderSettingsTabBar()'s buttons call window.switchTab() - without it the first tab
 * shows and the others can never open (Logistics shipped that way, 22 Dec 2026).
 *
 * @wiki Major-Incidents-Developer-Guide
 */
(function () {
    'use strict';
    const API = window.MI_SETTINGS_API;
    const S = (k, p) => window.t('major-incidents.settings.' + k, p);
    const $ = id => document.getElementById(id);
    const esc = v => String(v == null ? '' : v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    const toast = (m, k) => { if (typeof window.showToast === 'function') window.showToast(m, k || 'success'); };
    const ICON_EDIT = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>';
    const ICON_UP = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="18 15 12 9 6 15"/></svg>';
    const ICON_DOWN = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>';
    let data = null;

    /** The switcher renderSettingsTabBar()'s buttons call. */
    window.switchTab = function (tab) {
        document.querySelectorAll('.tabs .tab').forEach(b => b.classList.toggle('active', b.dataset.tab === tab));
        document.querySelectorAll('.tab-content').forEach(c => c.classList.toggle('active', c.id === tab + '-tab'));
        history.replaceState(null, '', '?tab=' + tab);
    };

    // ---- dialogs (the shared .modal, opened with .active) ----
    const openModal = id => { $(id).classList.add('active'); $(id).setAttribute('aria-hidden', 'false'); const f = $(id).querySelector('input:not([type=hidden]), select'); if (f) setTimeout(() => f.focus(), 50); };
    const closeModal = id => { $(id).classList.remove('active'); $(id).setAttribute('aria-hidden', 'true'); };
    document.addEventListener('click', e => {
        const c = e.target.closest('[data-mi-close]');
        if (c) closeModal(c.dataset.miClose);
        else if (e.target.classList && e.target.classList.contains('modal')) closeModal(e.target.id);
    });
    document.addEventListener('keydown', e => { if (e.key === 'Escape') document.querySelectorAll('.modal.active').forEach(m => closeModal(m.id)); });

    const inUse = on => '<span class="mi-set-state' + (on ? ' on' : '') + '">' + esc(on ? S('yes') : S('no')) + '</span>';
    const editBtn = (kind, id, label) => '<button type="button" class="table-action-btn" data-edit="' + kind + '" data-id="' + id + '" title="' + esc(label) + '" aria-label="' + esc(label) + '">' + ICON_EDIT + '</button>';
    const moveBtns = (kind, id, i, n, lockFirst) =>
        '<button type="button" class="table-action-btn" data-move="' + kind + '" data-id="' + id + '" data-dir="-1" title="' + esc(S('move_up')) + '" aria-label="' + esc(S('move_up')) + '"' + (i <= lockFirst ? ' disabled' : '') + '>' + ICON_UP + '</button>'
        + '<button type="button" class="table-action-btn" data-move="' + kind + '" data-id="' + id + '" data-dir="1" title="' + esc(S('move_down')) + '" aria-label="' + esc(S('move_down')) + '"' + (i === n - 1 || i < lockFirst ? ' disabled' : '') + '>' + ICON_DOWN + '</button>';
    const empty = cols => '<tr><td colspan="' + cols + '" class="mi-set-empty">' + esc(S('none')) + '</td></tr>';
    const dim = v => v ? esc(v) : '<span class="mi-set-dim">-</span>';

    // ================================================================ draw
    function draw() {
        // Stage 2: General - what Resolve does with the child tickets, and the status they move to.
        if ($('msChildrenMode') && data.general) {
            $('msChildrenMode').value = data.general.children_on_resolve || 'ask';
            const firstClosed = (data.ticket_statuses || []).find(s => s.is_closed);
            $('msChildrenStatus').innerHTML = '<option value="">' + esc(S('children_status_default', { status: firstClosed ? firstClosed.name : '-' })) + '</option>'
                + (data.ticket_statuses || []).map(s => '<option value="' + s.id + '">' + esc(s.name) + '</option>').join('');
            $('msChildrenStatus').value = data.general.children_status_id ? String(data.general.children_status_id) : '';
            // Stage 3: the update interval and the default stakeholders.
            if ($('msUpdateEvery')) $('msUpdateEvery').value = String(data.general.update_every_minutes === undefined ? 30 : data.general.update_every_minutes);
            if ($('msStakeholders')) $('msStakeholders').value = data.general.stakeholder_emails || '';
            // Stage 4: the review.
            if ($('msReviewMode')) $('msReviewMode').value = data.general.review_mode || 'required';
            if ($('msReviewDays')) $('msReviewDays').value = String(data.general.review_due_days || 5);
        }
        if ($('msQuestions')) {
            const qs = data.questions || [], n = qs.length;
            $('msQuestions').innerHTML = n ? qs.map((q, i) => '<tr>'
                + '<td><strong>' + esc(q.question) + '</strong></td>'
                + '<td class="mi-set-desc">' + dim(q.hint) + '</td>'
                + '<td class="mi-set-nowrap">' + moveBtns('question', q.id, i, n, 0) + '</td>'
                + '<td>' + inUse(q.is_active) + '</td>'
                + '<td class="mi-set-nowrap">' + editBtn('question', q.id, S('edit_question')) + '</td></tr>').join('') : empty(5);
        }
        if ($('msCriteria')) {
            const n = data.criteria.length;
            $('msCriteria').innerHTML = n ? data.criteria.map((c, i) => '<tr>'
                + '<td><strong>' + esc(c.name) + '</strong></td>'
                + '<td class="mi-set-desc">' + dim(c.description) + '</td>'
                + '<td class="mi-set-nowrap">' + moveBtns('criterion', c.id, i, n, 0) + '</td>'
                + '<td>' + inUse(c.is_active) + '</td>'
                + '<td class="mi-set-nowrap">' + editBtn('criterion', c.id, S('edit_criterion')) + '</td></tr>').join('') : empty(5);
        }
        if ($('msRoles')) {
            // The manager role is always first (the service orders by is_manager) and cannot move.
            const n = data.roles.length, managers = data.roles.filter(r => r.is_manager).length;
            $('msRoles').innerHTML = n ? data.roles.map((r, i) => '<tr>'
                + '<td><strong>' + esc(r.name) + '</strong>' + (r.is_manager ? ' <span class="mi-set-pill">' + esc(S('manager_pill')) + '</span>' : '') + '</td>'
                + '<td class="mi-set-desc">' + dim(r.description) + '</td>'
                + '<td>' + esc(r.is_required ? S('yes') : S('no')) + '</td>'
                + '<td>' + esc(r.gets_update_reminders ? S('yes') : S('no')) + '</td>'
                + '<td class="mi-set-nowrap">' + moveBtns('role', r.id, i, n, managers) + '</td>'
                + '<td>' + inUse(r.is_active) + '</td>'
                + '<td class="mi-set-nowrap">' + editBtn('role', r.id, S('edit_role')) + '</td></tr>').join('') : empty(7);
        }
    }

    async function load() {
        const d = await fetch(API + '?action=all', { credentials: 'same-origin' }).then(r => r.json());
        if (!d.success) { toast(d.error, 'error'); return; }
        data = d;
        draw();
    }

    if ($('msSaveGeneral')) $('msSaveGeneral').addEventListener('click', async () => {
        const item = { children_on_resolve: $('msChildrenMode').value, children_status_id: $('msChildrenStatus').value || 0 };
        if ($('msUpdateEvery')) { item.update_every_minutes = parseInt($('msUpdateEvery').value, 10) || 0; item.stakeholder_emails = $('msStakeholders').value; }
        if ($('msReviewMode')) { item.review_mode = $('msReviewMode').value; item.review_due_days = parseInt($('msReviewDays').value, 10) || 0; }
        const ok = await post({ action: 'save_general', item });
        if (ok) { toast(S('saved')); load(); }
    });

    async function post(body) {
        const d = await fetch(API, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) }).then(r => r.json());
        if (!d.success) { toast(d.error, 'error'); return false; }
        return true;
    }

    // ================================================================ dialogs
    const find = (list, id) => list.find(x => x.id === id) || null;
    function criterionDialog(c) {
        $('mscTitle').textContent = c ? S('edit_criterion') : S('new_criterion');
        $('mscId').value = c ? c.id : '';
        $('mscName').value = c ? c.name : '';
        $('mscDesc').value = c ? (c.description || '') : '';
        $('mscActive').checked = c ? !!c.is_active : true;
        openModal('msCriterionModal');
    }
    function roleDialog(r) {
        $('msrTitle').textContent = r ? S('edit_role') : S('new_role');
        $('msrId').value = r ? r.id : '';
        $('msrName').value = r ? r.name : '';
        $('msrDesc').value = r ? (r.description || '') : '';
        const mgr = !!(r && r.is_manager);
        // The manager role is the one every major incident has: always required, always in use.
        $('msrRequired').checked = mgr || !!(r && r.is_required);
        $('msrActive').checked = r ? !!r.is_active : true;
        // Stage 3: the manager is always reminded when an update is due.
        $('msrReminded').checked = mgr || !!(r && r.gets_update_reminders);
        $('msrReminded').disabled = mgr;
        $('msrRequired').disabled = mgr;
        $('msrActive').disabled = mgr;
        $('msrManagerHint').hidden = !mgr;
        openModal('msRoleModal');
    }

    // Stage 4: a review question.
    function questionDialog(q) {
        $('msqTitle').textContent = q ? S('edit_question') : S('new_question');
        $('msqId').value = q ? q.id : '';
        $('msqQuestion').value = q ? q.question : '';
        $('msqHint').value = q ? (q.hint || '') : '';
        $('msqActive').checked = q ? !!q.is_active : true;
        openModal('msQuestionModal');
    }
    if ($('msAddQuestion')) $('msAddQuestion').addEventListener('click', () => questionDialog(null));
    if ($('msqSave')) $('msqSave').addEventListener('click', async () => {
        const ok = await post({ action: 'save_question', item: { id: parseInt($('msqId').value, 10) || 0, question: $('msqQuestion').value,
            hint: $('msqHint').value, is_active: $('msqActive').checked ? 1 : 0 } });
        if (ok) { closeModal('msQuestionModal'); toast(S('saved')); load(); }
    });
    if ($('msAddCriterion')) $('msAddCriterion').addEventListener('click', () => criterionDialog(null));
    if ($('msAddRole')) $('msAddRole').addEventListener('click', () => roleDialog(null));

    if ($('mscSave')) $('mscSave').addEventListener('click', async () => {
        const ok = await post({ action: 'save_criterion', item: { id: parseInt($('mscId').value, 10) || 0, name: $('mscName').value,
            description: $('mscDesc').value, is_active: $('mscActive').checked ? 1 : 0 } });
        if (ok) { closeModal('msCriterionModal'); toast(S('saved')); load(); }
    });
    if ($('msrSave')) $('msrSave').addEventListener('click', async () => {
        const ok = await post({ action: 'save_role', item: { id: parseInt($('msrId').value, 10) || 0, name: $('msrName').value,
            description: $('msrDesc').value, is_required: $('msrRequired').checked ? 1 : 0, is_active: $('msrActive').checked ? 1 : 0,
            gets_update_reminders: $('msrReminded').checked ? 1 : 0 } });
        if (ok) { closeModal('msRoleModal'); toast(S('saved')); load(); }
    });

    // ================================================================ rows: edit, move
    document.addEventListener('click', async e => {
        const ed = e.target.closest('[data-edit]'), mv = e.target.closest('[data-move]');
        if (ed) {
            const id = Number(ed.dataset.id);
            if (ed.dataset.edit === 'criterion') criterionDialog(find(data.criteria, id));
            if (ed.dataset.edit === 'role') roleDialog(find(data.roles, id));
            if (ed.dataset.edit === 'question') questionDialog(find(data.questions || [], id));
        }
        if (mv && !mv.disabled) {
            if (await post({ action: 'move', kind: mv.dataset.move, id: Number(mv.dataset.id), dir: Number(mv.dataset.dir) })) load();
        }
    });

    load();
})();
