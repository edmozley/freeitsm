<?php
/**
 * Workflows — landing / list page.
 *
 * Mirrors the tickets-settings chrome (shared inbox.css primitives: container,
 * tab-content card, section-header, add-btn, plain table, table-action-btn,
 * status-badge) so the two pages feel like one product.
 */
session_start();
require_once '../config.php';
require_once '../includes/functions.php';
require_once '../includes/i18n.php';
require_once '../includes/theme.php';
require_once '../includes/timezone.php';
I18n::initFromSession();
Tz::init();

requireModuleAccess('workflow');

$current_page = 'workflow';
$path_prefix = '../';

$translationNamespaces = ['common', 'workflow'];
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('workflow')); ?></title>
    <link rel="stylesheet" href="../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../assets/css/workflow.css?v=15">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <style>
        /* Full width (Ed, 2026-11-20). margin:0 + width:100% as well as max-width:none - the body is a flex
           column, where inbox.css's auto side margins would shrink the list to fit its content. */
        .container { height: calc(100vh - 48px); overflow-y: auto; max-width: none; width: 100%; margin: 0; box-sizing: border-box; padding: var(--space-6, 24px) var(--space-8, 32px) 40px; }
        /* Discussion #304: Run order */
        /* Read-only view of the order (one workflow, or not all of them yours); otherwise ReorderList draws it. */
        .wf-order-list { list-style: none; margin: 0; padding: 0; counter-reset: wforder; }
        .wf-order-row { display: flex; align-items: center; gap: 10px; padding: 9px var(--space-3, 12px); margin-bottom: 6px; border: 1px solid var(--border, #ddd); border-radius: var(--radius-md, 6px); background: var(--surface, #fff); counter-increment: wforder; }
        .wf-order-row::before { content: counter(wforder) "."; min-width: 22px; color: var(--text-muted, #666); font-size: var(--font-size-sm, 12px); }
        .wf-order-name { flex: 1; min-width: 0; font-weight: 600; color: var(--text, #333); }
        #wfOrderList .rl-list { max-width: none; }
        #wfOrderList .rl-label .status-badge, #wfOrderList .rl-label .wf-stop-pill { margin-left: 6px; }
        .wf-order-note { margin-top: 10px; color: var(--text-muted, #666); font-size: var(--font-size-sm, 12px); }
        .wf-stop-pill { display: inline-block; padding: 1px var(--space-2, 8px); border-radius: var(--radius-xl, 10px); font-size: var(--font-size-xs, 11px); font-weight: 600; background: var(--surface-2, #f1f3f5); color: var(--text-muted, #666); border: 1px solid var(--border, #ddd); white-space: nowrap; }
    </style>
    <!-- Mobile layer LAST, after this page's own stylesheet AND its inline
         <style> block, or a rule at equal specificity loses on document order
         (Techniques §9). -->
    <link rel="stylesheet" href="../assets/css/mobile.css?v=217">
</head>
<body data-mobile-module="workflow" data-mobile-page="wf-list">
    <?php include 'includes/header.php'; ?>
    <?php /* The action row (#185) is what was the list's section header: New from
             template, then New. */
          require_once __DIR__ . '/../includes/action_row.php';
          renderActionRow(t('workflow.list.page_title'), [
              ['label' => t('workflow.order.btn'), 'onclick' => 'WF.openOrder()'],   // discussion #304
              ['label' => t('workflow.templates.btn'), 'onclick' => 'WF.openTemplates()'],
              actionRowNew('editor.php', t('workflow.list.new_tip'), true),
          ], ['accent' => 'wf']); ?>

    <div class="container">
        <div class="tab-content active">
            <p style="margin-bottom: var(--space-5, 20px); color: var(--text-muted, #666);"><?php echo htmlspecialchars(t('workflow.list.intro')); ?></p>

            <table>
                <thead>
                    <tr>
                        <th><?php echo htmlspecialchars(t('workflow.list.col_name')); ?></th>
                        <th><?php echo htmlspecialchars(t('workflow.list.col_trigger')); ?></th>
                        <th><?php echo htmlspecialchars(t('workflow.list.col_runs')); ?></th>
                        <th><?php echo htmlspecialchars(t('workflow.list.col_last_run')); ?></th>
                        <th><?php echo htmlspecialchars(t('workflow.list.col_status')); ?></th>
                        <th><?php echo htmlspecialchars(t('workflow.list.col_row_actions')); ?></th>
                    </tr>
                </thead>
                <tbody id="wfRows">
                    <tr><td colspan="6" style="text-align: center;"><?php echo htmlspecialchars(t('common.loading')); ?></td></tr>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Discussion #304: the order the workflows on one trigger run in. -->
    <div class="modal" id="wfOrderModal">
        <div class="modal-content" style="max-width: 640px; width: 92%;">
            <div class="modal-header"><?php echo htmlspecialchars(t('workflow.order.title')); ?></div>
            <div class="modal-body">
                <p style="margin: 0 0 14px; color: var(--text-muted, #666);"><?php echo htmlspecialchars(t('workflow.order.intro')); ?></p>
                <label for="wfOrderTrigger"><?php echo htmlspecialchars(t('workflow.order.trigger')); ?></label>
                <select id="wfOrderTrigger" class="form-input" onchange="WF.showOrder()"></select>
                <div id="wfOrderList" style="margin-top: 14px;"></div>
                <div class="wf-order-note" id="wfOrderNote" hidden></div>
            </div>
            <div class="modal-footer">
                <button class="btn btn-secondary" onclick="WF.closeOrder()"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
                <button class="btn btn-primary" id="wfOrderSave" onclick="WF.saveOrder()"><?php echo htmlspecialchars(t('common.save')); ?></button>
            </div>
        </div>
    </div>

    <!-- Starter templates gallery — clone a ready-made workflow. -->
    <div class="modal" id="wfTplModal">
        <div class="modal-content" style="max-width: 900px; width: 92%;">
            <div class="modal-header"><?php echo htmlspecialchars(t('workflow.templates.title')); ?></div>
            <div class="modal-body">
                <p style="margin: 0 0 var(--space-4, 16px); color: var(--text-muted, #666);"><?php echo htmlspecialchars(t('workflow.templates.intro')); ?></p>

                <!-- Filters. The gallery is past the point where scanning it is
                     pleasant, so let people narrow by module or just type. -->
                <div class="wf-tpl-filters">
                    <div>
                        <label for="wfTplCat"><?php echo htmlspecialchars(t('workflow.templates.filter_cat')); ?></label>
                        <select id="wfTplCat" class="form-input" onchange="WF.filterTemplates()">
                            <option value=""><?php echo htmlspecialchars(t('workflow.templates.all_cats')); ?></option>
                        </select>
                    </div>
                    <div style="flex: 1 1 220px;">
                        <label for="wfTplSearch"><?php echo htmlspecialchars(t('workflow.templates.f_search')); ?></label>
                        <input type="text" id="wfTplSearch" class="form-input" oninput="WF.filterTemplates()" placeholder="<?php echo htmlspecialchars(t('workflow.templates.search_ph')); ?>">
                    </div>
                    <div class="wf-tpl-count" id="wfTplCount"></div>
                </div>

                <div id="wfTplList" style="display: grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap: var(--space-3, 12px);">
                    <div style="color: var(--text-faint, #999);"><?php echo htmlspecialchars(t('common.loading')); ?></div>
                </div>
            </div>
            <div class="modal-footer">
                <button class="btn btn-secondary" onclick="WF.closeTemplates()"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
            </div>
        </div>
    </div>

    <script>
    (() => {
        const API = '../api/workflow/';

        function esc(s) {
            const d = document.createElement('div');
            d.textContent = s == null ? '' : String(s);
            return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }

        function fmtDate(s) {
            if (!s) return '<span style="color:var(--text-faint, #999);">' + esc(window.t('workflow.list.never_run')) + '</span>';
            // last_run_datetime is a server-stamped UTC instant → show in the analyst's zone.
            try { return esc(window.fmtDateTime(s)); }
            catch (e) { return esc(s); }
        }

        function statusPill(active) {
            return active
                ? '<span class="status-badge status-active">' + esc(window.t('workflow.list.active')) + '</span>'
                : '<span class="status-badge status-inactive">' + esc(window.t('workflow.list.inactive')) + '</span>';
        }

        const ICON_EDIT   = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>';
        const ICON_DELETE = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>';

        async function load() {
            const tb = document.getElementById('wfRows');
            try {
                const r = await fetch(API + 'list.php', { credentials: 'same-origin' });
                const d = await r.json();
                if (!d.success) {
                    tb.innerHTML = '<tr><td colspan="6" style="text-align: center; color: var(--danger-text, #c33);">' + esc(d.error || window.t('workflow.list.load_failed')) + '</td></tr>';
                    return;
                }
                if (!d.workflows || !d.workflows.length) {
                    tb.innerHTML = '<tr><td colspan="6" style="text-align: center; color: var(--text-faint, #999);">' + esc(window.t('workflow.list.no_workflows')) + '</td></tr>';
                    return;
                }
                allWorkflows = d.workflows;   // discussion #304: the Run order dialog works from this
                // GH #209. Which company each runs for, once there are companies.
                const companyLine = w => !d.multi_company ? ''
                    : '<br><span style="color:var(--text-dim, #777); font-size: var(--font-size-sm, 12px);">'
                      + esc(w.company ? w.company.name : window.t('workflow.list.all_companies')) + '</span>';
                tb.innerHTML = d.workflows.map(w => `
                    <tr>
                        <td><strong><a href="editor.php?id=${w.id}" style="color: var(--text, #333); text-decoration: none;">${esc(w.name)}</a></strong>${+w.stop_after ? ' <span class="wf-stop-pill">' + esc(window.t('workflow.order.stops')) + '</span>' : ''}${w.description ? '<br><span style="color:var(--text-dim, #777); font-size: var(--font-size-sm, 12px);">' + esc(w.description) + '</span>' : ''}${companyLine(w)}</td>
                        <td><code style="font-size:var(--font-size-sm, 12px);">${esc(w.trigger_event)}</code></td>
                        <td style="color:var(--text-muted, #666);">${esc(window.t(+w.run_count === 1 ? 'workflow.list.run_count' : 'workflow.list.run_count_plural', { n: +w.run_count }))}</td>
                        <td>${fmtDate(w.last_run_datetime)}</td>
                        <td>${statusPill(+w.is_active)}</td>
                        <td>
                            <a class="table-action-btn" href="editor.php?id=${w.id}" title="${esc(window.t('common.edit'))}">${ICON_EDIT}</a>
                            ${w.can_edit === false ? '' : `<button class="table-action-btn delete" onclick="WF.del(${w.id})" title="${esc(window.t('common.delete'))}">${ICON_DELETE}</button>`}
                        </td>
                    </tr>
                `).join('');
            } catch (e) {
                tb.innerHTML = '<tr><td colspan="6" style="text-align: center; color: var(--danger-text, #c33);">' + esc(e.message || 'Network error') + '</td></tr>';
            }
        }

        // ---- Run order (discussion #304) ----------------------------------
        // One trigger at a time: its workflows, top to bottom, dragged into order; Save sends
        // the whole list (api/workflow/save_order.php numbers them 10, 20, 30...).
        let allWorkflows = [];
        function orderSort(a, b) {
            // as the engine runs them: placed ones by their number, then the unplaced (0) oldest first
            const pa = +a.run_order || 0, pb = +b.run_order || 0;
            if ((pa === 0) !== (pb === 0)) return pa === 0 ? 1 : -1;
            return pa - pb || a.id - b.id;
        }
        function openOrder() {
            const counts = {};
            allWorkflows.forEach(w => { counts[w.trigger_event] = (counts[w.trigger_event] || 0) + 1; });
            const triggers = Object.keys(counts).sort((a, b) => (counts[b] > 1) - (counts[a] > 1) || a.localeCompare(b));
            const sel = document.getElementById('wfOrderTrigger');
            sel.innerHTML = triggers.map(t => `<option value="${esc(t)}">${esc(t)} (${counts[t]})</option>`).join('');
            document.getElementById('wfOrderModal').classList.add('active');
            showOrder();
        }
        function closeOrder() { document.getElementById('wfOrderModal').classList.remove('active'); }
        function showOrder() {
            const trig = document.getElementById('wfOrderTrigger').value;
            const list = allWorkflows.filter(w => w.trigger_event === trig).sort(orderSort);
            const box = document.getElementById('wfOrderList');
            const note = document.getElementById('wfOrderNote');
            const canAll = list.every(w => w.can_edit !== false);
            const badges = w => (+w.is_active ? '' : `<span class="status-badge status-inactive">${esc(window.t('workflow.order.inactive'))}</span>`)
                              + (+w.stop_after ? `<span class="wf-stop-pill">${esc(window.t('workflow.order.stops'))}</span>` : '');
            if (canAll && list.length > 1) {
                // The shared control: drag by the grip, the up/down buttons (phones), Alt+arrows (keyboard).
                orderList = ReorderList.mount(box, {
                    label: window.t('workflow.order.title'),
                    items: list.map(w => ({ key: String(w.id), label: w.name, html: `<strong>${esc(w.name)}</strong>${badges(w)}` })),
                });
            } else {
                orderList = null;
                box.innerHTML = '<ol class="wf-order-list">' + list.map(w => `
                    <li class="wf-order-row"><span class="wf-order-name">${esc(w.name)}</span>${badges(w)}</li>`).join('') + '</ol>';
            }
            const msg = list.length < 2 ? window.t('workflow.order.one_only') : (!canAll ? window.t('workflow.order.not_all_yours') : '');
            note.hidden = !msg;
            note.textContent = msg;
            document.getElementById('wfOrderSave').disabled = list.length < 2 || !canAll;
        }
        let orderList = null;   // the ReorderList while the dialog shows an editable order
        async function saveOrder() {
            if (!orderList) return;
            const trig = document.getElementById('wfOrderTrigger').value;
            const ids = orderList.getOrder().map(Number);
            try {
                const r = await fetch(API + 'save_order.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
                                                                body: JSON.stringify({ trigger_event: trig, ids }) });
                const d = await r.json();
                if (!d.success) throw new Error(d.error || '');
                ids.forEach((id, i) => { const w = allWorkflows.find(x => +x.id === id); if (w) w.run_order = (i + 1) * 10; });
                window.showToast(window.t('workflow.order.saved'), 'success');
                closeOrder();
            } catch (e) {
                window.showToast(e.message || window.t('workflow.order.save_failed'), 'error');
            }
        }

        async function del(id) {
            if (!(await showConfirm({ title: 'Confirm', message: window.t('workflow.toast.delete_confirm'), okLabel: 'OK', okClass: 'primary' }))) return;
            try {
                const r = await fetch(API + 'delete.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ id })
                });
                const d = await r.json();
                if (d.success) { window.showToast(window.t('workflow.toast.deleted'), 'success'); load(); }
                else window.showToast(d.error || 'Delete failed', 'error');
            } catch (e) { window.showToast('Delete failed', 'error'); }
        }

        // ---- Starter templates ------------------------------------------

        let templatesLoaded = false;

        // inbox.css keeps .modal permanently display:flex and reveals it with
        // the .active class (opacity + visibility) — setting display here would
        // do nothing.
        function openTemplates() {
            document.getElementById('wfTplModal').classList.add('active');
            if (!templatesLoaded) loadTemplates();
        }

        function closeTemplates() {
            document.getElementById('wfTplModal').classList.remove('active');
        }

        // The whole catalogue, held once. Filtering is client-side: it's a few
        // dozen recipes, so a round-trip per keystroke would buy nothing.
        let allTemplates = [];

        async function loadTemplates() {
            const host = document.getElementById('wfTplList');
            try {
                const r = await fetch(API + 'templates.php', { credentials: 'same-origin' });
                const d = await r.json();
                if (!d.success) {
                    host.innerHTML = '<div style="color: var(--danger-text, #c33);">' + esc(d.error || window.t('workflow.list.load_failed')) + '</div>';
                    return;
                }
                templatesLoaded = true;
                allTemplates = d.templates || [];

                // Categories come from the registry, not a hardcoded list — a new
                // recipe in a new category appears in the dropdown on its own.
                const sel  = document.getElementById('wfTplCat');
                const cats = [...new Set(allTemplates.map(t => t.category))].sort((a, b) => a.localeCompare(b));
                sel.insertAdjacentHTML('beforeend', cats.map(c => `<option value="${esc(c)}">${esc(c)}</option>`).join(''));

                renderTemplates(allTemplates);
            } catch (e) {
                host.innerHTML = '<div style="color: var(--danger-text, #c33);">' + esc(e.message || 'Network error') + '</div>';
            }
        }

        // Search covers everything a person might reach for: the name, the
        // description, the category, the trigger and the action labels — so
        // "expiry", "slack" and "warranty" all find something.
        function templateHaystack(t) {
            return [t.name, t.description, t.category, t.trigger_label, t.trigger_event, (t.steps || []).join(' ')]
                .join(' ').toLowerCase();
        }

        function filterTemplates() {
            const cat = document.getElementById('wfTplCat').value;
            const q   = document.getElementById('wfTplSearch').value.trim().toLowerCase();
            renderTemplates(allTemplates.filter(t =>
                (!cat || t.category === cat) && (!q || templateHaystack(t).includes(q))
            ));
        }

        function renderTemplates(list) {
            const host  = document.getElementById('wfTplList');
            const count = document.getElementById('wfTplCount');
            count.textContent = window.t('workflow.templates.showing', { n: list.length, total: allTemplates.length });

            if (!list.length) {
                host.innerHTML = '<div style="grid-column: 1 / -1; color: var(--text-faint, #999);">'
                    + esc(window.t('workflow.templates.no_match')) + '</div>';
                return;
            }
            host.innerHTML = list.map(t => `
                <div class="wf-tpl-card">
                    <div class="wf-tpl-cat">${esc(t.category)}</div>
                    <div class="wf-tpl-name">${esc(t.name)}</div>
                    <div class="wf-tpl-desc">${esc(t.description)}</div>
                    <div class="wf-tpl-meta">
                        <div><strong>${esc(window.t('workflow.templates.when'))}</strong> ${esc(t.trigger_label)}</div>
                        <div><strong>${esc(window.t('workflow.templates.then'))}</strong> ${t.steps.map(esc).join(', ')}</div>
                    </div>
                    <button class="btn btn-primary" style="width: 100%; margin-top: 10px;" onclick="WF.useTemplate(${jsArg(t.key)}, this)">${esc(window.t('workflow.templates.use'))}</button>
                </div>
            `).join('');
        }

        async function useTemplate(key, btn) {
            btn.disabled = true;
            try {
                const r = await fetch(API + 'create_from_template.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ key })
                });
                const d = await r.json();
                if (!d.success) {
                    window.showToast(d.error || 'Could not create from template', 'error');
                    btn.disabled = false;
                    return;
                }
                // Hand the "you still need to fill these in" list to the editor.
                // It's a one-hop message, not state worth a database column.
                if (d.unresolved && d.unresolved.length) {
                    try { sessionStorage.setItem('wfUnresolved:' + d.id, JSON.stringify(d.unresolved)); } catch (e) {}
                }
                window.location.href = 'editor.php?id=' + d.id + '&from_template=1';
            } catch (e) {
                window.showToast('Could not create from template', 'error');
                btn.disabled = false;
            }
        }

        document.addEventListener('DOMContentLoaded', load);
        window.WF = { del, openTemplates, closeTemplates, useTemplate, filterTemplates, openOrder, closeOrder, showOrder, saveOrder };
    })();
    </script>
    <script src="../assets/js/reorder-list.js?v=1"></script>
    <script src="../assets/js/mobile.js?v=101"></script>
</body>
</html>
