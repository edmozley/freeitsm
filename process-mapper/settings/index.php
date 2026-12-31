<?php
/**
 * Process Mapper — Settings
 *
 * Manages the `process_step_types` palette (name + shape + colour). The
 * editor pulls this same list at page-load time so the toolbar, the detail-
 * panel Type dropdown and the right-click "Create new" submenu all reflect
 * whatever the user has configured here. Built-in types are protected from
 * deletion; deactivating a type hides it from the toolbar/context menu but
 * keeps it in the detail-panel dropdown (marked with a `*`) so existing
 * steps with that stored type are still selectable.
 *
 * Visually aligned with the tickets settings page — same shared inbox.css
 * primitives (.tab-content card, .section-header, .add-btn, .table-action-btn,
 * .status-badge, .modal) so the two settings pages feel like one product.
 */
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/i18n.php';
require_once '../../includes/theme.php';
require_once '../../includes/timezone.php';
I18n::initFromSession();
Tz::init();

require_once '../../includes/settings_manifest.php';
requireModuleAccess('process-mapper');

// RBAC Layer 2: only the tabs this analyst may see are rendered.
$settingsManifest = settingsManifestFor('process-mapper');
$visibleTabs      = settingsVisibleTabs(connectToDatabase(), (int) $_SESSION['analyst_id'], $settingsManifest);
$activeTabId      = settingsFirstTabId($visibleTabs);

$current_page = 'settings';
$path_prefix  = '../../';

$translationNamespaces = ['common', 'process-mapper'];
$shapes = include '../includes/shapes.php';
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active('process-mapper')); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode('process-mapper')); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('process-mapper', t('process-mapper.nav.settings'))); ?></title>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../../assets/css/process-mapper.css?v=11">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../../assets/js/tz.js?v=5"></script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <style>
        /* Module accent for the shared .toggle-switch / tabs / buttons (defined
           in inbox.css) — pinned to this module's indigo brand. */
        body {
            --accent:       var(--pmap-accent);
            --accent-hover: var(--pmap-accent-hover);
            --accent-soft:  var(--pmap-accent-soft);
            --on-accent:    var(--pmap-on-accent);
        }

        /* Identical to tickets/settings/index.php — settings pages scroll the
           page rather than the body, and fill the full width (no 1200px cap). */

        /* Override the shared .container 1200px cap so settings fills the
         * full width, matching tickets-settings and the other modules (#268-#270). */
        .container { height: calc(100vh - 48px); overflow-y: auto; max-width: none; }

        /* Settings page uses the shared .table-action-btn for row buttons.
           No tickets-only `.tab-content .action-btn` override needed here —
           we use the unscoped `.table-action-btn` class from inbox.css which
           gives the same look. */

        /* Modal content override for settings modals — matches tickets. */
        .modal-content {
            padding: var(--space-5, 20px);
            max-width: 500px;
        }
        .modal-header {
            font-size: var(--font-size-3xl, 20px);
            font-weight: 600;
            margin-bottom: var(--space-5, 20px);
            color: var(--text, #333);
            padding: 0;
            border-bottom: none;
        }

        /* Shape picker grid — module-specific, no shared equivalent. */
        .pms-shape-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: var(--space-2, 8px);
        }
        .pms-shape-opt {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 6px;
            padding: 10px var(--space-1, 4px) 7px;
            background: var(--surface-2, #fafafa);
            border: 2px solid var(--border-soft, #eee);
            border-radius: var(--radius-lg, 8px);
            cursor: pointer;
        }
        .pms-shape-opt:hover { border-color: #c7d2fe; }
        .pms-shape-opt.selected {
            border-color: var(--accent, #0078d4);
            background: var(--accent-soft, #eaf4fc);
        }
        .pms-shape-name {
            font-size: var(--font-size-xs, 11px);
            color: var(--text-muted, #666);
            text-align: center;
        }
        .pms-shape-opt.selected .pms-shape-name { color: var(--accent-hover, #005a9e); font-weight: 600; }

        /* Built-in marker pill — sits next to the row name. */
        .pms-builtin {
            display: inline-block;
            font-size: var(--font-size-xs, 11px);
            text-transform: uppercase;
            letter-spacing: 0.5px;
            background: var(--accent-soft, #eef2ff);
            color: var(--accent-hover, #4338ca);
            padding: 2px 6px;
            border-radius: var(--radius-sm, 4px);
            margin-left: 6px;
            vertical-align: 1px;
        }

        /* Per-row reorder buttons sit alongside the order number. */
        .pms-order-cell {
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .pms-order-num {
            min-width: 18px;
            color: var(--text-muted, #555);
        }

        /* Dark: the pale-indigo shape hover border would glow on the dark card. */
        [data-theme-mode="dark"] .pms-shape-opt:hover { border-color: #3a3f6b; }
    </style>
    <!-- Mobile layer: linked AFTER this page's own CSS so its @media rules win on ties. -->
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=217">
</head>
<body data-mobile-module="process-mapper" data-mobile-page="settings">
    <?php include '../includes/header.php'; ?>

    <div class="container">
        <!-- Tabs strip — matches tickets/settings -->
        <?php
        /* 🔴 The third argument is not optional here. The tab bar renders
           `onclick="<fn>('id')"`, which is resolved against the GLOBAL scope —
           and this page keeps switchTab() inside the PMS IIFE, so the default
           `switchTab` was a ReferenceError and the Left panel tab did nothing
           at ANY width. Every other settings screen declares switchTab as a
           plain global, which is why this is the only one affected. */
        renderSettingsTabBar($visibleTabs, $activeTabId, 'PMS.switchTab');
        ?>

        <!-- Step types tab (existing content) -->
        <?php if (settingsTabVisible($visibleTabs, 'step-types')): ?>
        <div class="tab-content<?php echo $activeTabId === 'step-types' ? ' active' : ''; ?>" id="step-types-tab" data-capability="<?php echo capKey(Cap::PROCESS_MAPPER_STEP_TYPES); ?>">
            <div class="section-header">
                <h2><?php echo htmlspecialchars(t('process-mapper.settings.title')); ?></h2>
                <button class="add-btn" onclick="PMS.openAdd()"><?php echo htmlspecialchars(t('common.add')); ?></button>
            </div>
            <p style="margin-bottom: var(--space-5, 20px); color: var(--text-muted, #666);"><?php echo htmlspecialchars(t('process-mapper.settings.intro')); ?></p>

            <table>
                <thead>
                    <tr>
                        <th><?php echo htmlspecialchars(t('process-mapper.settings.col_shape')); ?></th>
                        <th><?php echo htmlspecialchars(t('process-mapper.settings.col_name')); ?></th>
                        <th><?php echo htmlspecialchars(t('process-mapper.settings.col_colour')); ?></th>
                        <th><?php echo htmlspecialchars(t('process-mapper.settings.col_order')); ?></th>
                        <th><?php echo htmlspecialchars(t('process-mapper.settings.col_active')); ?></th>
                        <th><?php echo htmlspecialchars(t('process-mapper.settings.col_actions')); ?></th>
                    </tr>
                </thead>
                <tbody id="pmsRows">
                    <tr><td colspan="6" style="text-align: center;"><?php echo htmlspecialchars(t('common.loading')); ?></td></tr>
                </tbody>
            </table>
        </div>

        <!-- Left panel tab — per-analyst preference -->
        <?php endif; ?>

        <!-- Left panel — per-analyst display preference; no capability. -->
        <div class="tab-content<?php echo $activeTabId === 'left-panel' ? ' active' : ''; ?>" id="left-panel-tab" data-capability="none">
            <div class="section-header">
                <h2><?php echo htmlspecialchars(t('process-mapper.left_panel.title')); ?></h2>
            </div>
            <p style="margin-bottom: var(--space-5, 20px); color: var(--text-muted, #666);"><?php echo htmlspecialchars(t('process-mapper.left_panel.intro')); ?></p>

            <form id="pmsLeftPanelForm" autocomplete="off" onsubmit="event.preventDefault();">
                <div class="form-group">
                    <label style="display: block; margin-bottom: 10px; font-weight: 500; color: var(--text, #333);"><?php echo htmlspecialchars(t('process-mapper.left_panel.mode_label')); ?></label>
                    <label style="display: block; padding: 10px 14px; border: 1px solid var(--border, #ddd); border-radius: var(--radius-md, 6px); margin-bottom: var(--space-2, 8px); cursor: pointer;">
                        <input type="radio" name="pmsSidebarMode" value="always" onchange="PMS.saveSidebarMode(this.value)">
                        <strong><?php echo htmlspecialchars(t('process-mapper.left_panel.mode_always')); ?></strong>
                        <span style="display: block; font-size: var(--font-size-sm, 12px); color: var(--text-faint, #777); margin-top: var(--space-1, 4px); margin-left: 22px;">
                            <?php echo htmlspecialchars(t('process-mapper.left_panel.mode_always_hint')); ?>
                        </span>
                    </label>
                    <label style="display: block; padding: 10px 14px; border: 1px solid var(--border, #ddd); border-radius: var(--radius-md, 6px); cursor: pointer;">
                        <input type="radio" name="pmsSidebarMode" value="hover" onchange="PMS.saveSidebarMode(this.value)">
                        <strong><?php echo htmlspecialchars(t('process-mapper.left_panel.mode_hover')); ?></strong>
                        <span style="display: block; font-size: var(--font-size-sm, 12px); color: var(--text-faint, #777); margin-top: var(--space-1, 4px); margin-left: 22px;">
                            <?php echo htmlspecialchars(t('process-mapper.left_panel.mode_hover_hint')); ?>
                        </span>
                    </label>
                </div>
            </form>
        </div>
    </div>

    <!-- Add / Edit modal — same structure as tickets/settings editModal -->
    <div class="modal" id="pmsModal">
        <div class="modal-content">
            <div class="modal-header" id="pmsModalTitle"></div>
            <form id="pmsForm" autocomplete="off" onsubmit="event.preventDefault(); PMS.save();">
                <div class="form-group">
                    <label for="pmsName"><?php echo htmlspecialchars(t('process-mapper.settings.field_name')); ?></label>
                    <input type="text" id="pmsName" maxlength="100" autocomplete="off" placeholder="<?php echo htmlspecialchars(t('process-mapper.settings.name_placeholder')); ?>" required>
                </div>
                <div class="form-group">
                    <label><?php echo htmlspecialchars(t('process-mapper.settings.field_shape')); ?></label>
                    <div class="pms-shape-grid" id="pmsShapeGrid">
                        <?php foreach ($shapes as $key => $dim): ?>
                        <button type="button" class="pms-shape-opt" data-shape-key="<?php echo htmlspecialchars($key); ?>" onclick="PMS.pickShape(<?php echo htmlspecialchars(json_encode($key), ENT_QUOTES); ?>)">
                            <span class="pm-shape-preview" data-shape="<?php echo htmlspecialchars($key); ?>"></span>
                            <span class="pms-shape-name"><?php echo htmlspecialchars(t('process-mapper.shapes.' . $key)); ?></span>
                        </button>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="form-group">
                    <label for="pmsColor"><?php echo htmlspecialchars(t('process-mapper.settings.field_colour')); ?></label>
                    <input type="color" id="pmsColor" value="var(--accent, #0078d4)" autocomplete="off" style="width: 60px; height: 32px; padding: 2px;">
                </div>
                <div class="form-group">
                    <label class="toggle-label">
                        <span class="toggle-switch">
                            <input type="checkbox" id="pmsActive" checked autocomplete="off">
                            <span class="toggle-slider"></span>
                        </span>
                        <?php echo htmlspecialchars(t('process-mapper.settings.field_active')); ?>
                    </label>
                </div>
                <div class="modal-actions">
                    <button type="button" class="btn btn-secondary" onclick="PMS.closeModal()"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
                    <button type="submit" class="btn btn-primary"><?php echo htmlspecialchars(t('common.save')); ?></button>
                </div>
            </form>
        </div>
    </div>

    <!-- Cloud shape clip-path (objectBoundingBox so it scales with the element) -->
    <svg width="0" height="0" style="position:absolute" aria-hidden="true">
        <defs>
            <clipPath id="pmShapeCloud" clipPathUnits="objectBoundingBox">
                <ellipse cx="0.30" cy="0.62" rx="0.27" ry="0.33"/>
                <ellipse cx="0.50" cy="0.42" rx="0.30" ry="0.40"/>
                <ellipse cx="0.70" cy="0.60" rx="0.28" ry="0.34"/>
                <ellipse cx="0.50" cy="0.73" rx="0.40" ry="0.26"/>
            </clipPath>
        </defs>
    </svg>

    <script>
    const PMS = (() => {
        const API = '../../api/process-mapper/';
        const SHAPE_KEYS = <?php echo json_encode(array_keys($shapes)); ?>;
        let types = [];
        let editingId = null;
        let pickedShape = 'rounded';

        function esc(s) {
            const d = document.createElement('div');
            d.textContent = s == null ? '' : String(s);
            return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }

        // Use the shared toast notification system (assets/js/toast.js) so
        // notifications look and behave the same as every other settings page.
        const toast = (msg, type = 'success') => window.showToast(msg, type);

        async function loadTypes() {
            try {
                const r = await fetch(API + 'get_step_types.php', { credentials: 'same-origin' });
                const d = await r.json();
                if (d.success) { types = d.types || []; render(); }
                else toast(d.error || 'Failed to load', 'error');
            } catch (e) { toast('Failed to load', 'error'); }
        }

        // Inline SVGs match tickets/settings table action buttons — same pencil
        // and trash icons so the two pages feel like the same product.
        const ICON_EDIT   = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>';
        const ICON_DELETE = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>';
        const ICON_UP     = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="18 15 12 9 6 15"></polyline></svg>';
        const ICON_DOWN   = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>';

        function render() {
            const tb = document.getElementById('pmsRows');
            if (!types.length) {
                tb.innerHTML = '<tr><td colspan="6" style="text-align: center;">' + esc(window.t('process-mapper.settings.none')) + '</td></tr>';
                return;
            }
            tb.innerHTML = types.map((row, i) => {
                const builtin = row.is_builtin ? ' <span class="pms-builtin">' + esc(window.t('process-mapper.settings.builtin')) + '</span>' : '';
                const activeCell = row.is_active
                    ? '<span class="status-badge status-active">' + esc(window.t('common.yes')) + '</span>'
                    : '<span class="status-badge status-inactive">' + esc(window.t('common.no')) + '</span>';
                const upDisabled   = i === 0 ? 'disabled' : '';
                const downDisabled = i === types.length - 1 ? 'disabled' : '';
                const deleteDisabled = row.is_builtin ? 'disabled' : '';
                const swatch = `<span style="display:inline-block; width:20px; height:20px; border-radius:var(--radius-sm, 4px); background:${esc(row.color)}; vertical-align:middle; border:1px solid var(--border, #ddd); margin-right:6px;"></span><code style="font-size:var(--font-size-sm, 12px);">${esc(row.color)}</code>`;
                return `<tr>
                    <td><span class="pm-shape-preview" data-shape="${esc(row.shape)}" style="background:${esc(row.color)}"></span></td>
                    <td><strong>${esc(row.name)}</strong>${builtin}</td>
                    <td>${swatch}</td>
                    <td>
                        <span class="pms-order-cell">
                            <button class="table-action-btn" ${upDisabled} onclick="PMS.move(${row.id},-1)" title="Up">${ICON_UP}</button>
                            <button class="table-action-btn" ${downDisabled} onclick="PMS.move(${row.id},1)" title="Down">${ICON_DOWN}</button>
                            <span class="pms-order-num">${row.display_order}</span>
                        </span>
                    </td>
                    <td>${activeCell}</td>
                    <td>
                        <button class="table-action-btn" onclick="PMS.openEdit(${row.id})" title="${esc(window.t('common.edit'))}">${ICON_EDIT}</button>
                        <button class="table-action-btn delete" ${deleteDisabled} onclick="PMS.del(${row.id})" title="${esc(window.t('common.delete'))}">${ICON_DELETE}</button>
                    </td>
                </tr>`;
            }).join('');
        }

        function pickShape(key) {
            pickedShape = key;
            document.querySelectorAll('.pms-shape-opt').forEach(b => {
                b.classList.toggle('selected', b.dataset.shapeKey === key);
            });
        }

        function showModal()  { document.getElementById('pmsModal').classList.add('active'); }
        function closeModal() { document.getElementById('pmsModal').classList.remove('active'); }

        function openAdd() {
            editingId = null;
            document.getElementById('pmsModalTitle').textContent = window.t('process-mapper.settings.add_title');
            document.getElementById('pmsName').value = '';
            document.getElementById('pmsColor').value = 'var(--accent, #0078d4)';
            document.getElementById('pmsActive').checked = true;
            pickShape('rounded');
            showModal();
            document.getElementById('pmsName').focus();
        }

        function openEdit(id) {
            const row = types.find(x => x.id === id);
            if (!row) return;
            editingId = id;
            document.getElementById('pmsModalTitle').textContent = window.t('process-mapper.settings.edit_title');
            document.getElementById('pmsName').value = row.name || '';
            document.getElementById('pmsColor').value = /^#[0-9a-fA-F]{6}$/.test(row.color) ? row.color : 'var(--accent, #0078d4)';
            document.getElementById('pmsActive').checked = !!row.is_active;
            pickShape(SHAPE_KEYS.includes(row.shape) ? row.shape : 'rounded');
            showModal();
            document.getElementById('pmsName').focus();
        }

        async function save() {
            const name = document.getElementById('pmsName').value.trim();
            if (!name) { toast(window.t('process-mapper.settings.name_required'), 'error'); return; }
            const payload = {
                id: editingId,
                name: name,
                shape: pickedShape,
                color: document.getElementById('pmsColor').value,
                is_active: document.getElementById('pmsActive').checked ? 1 : 0
            };
            try {
                const r = await fetch(API + 'save_step_type.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload)
                });
                const d = await r.json();
                if (d.success) { closeModal(); toast(window.t('process-mapper.settings.saved')); loadTypes(); }
                else toast(d.error || 'Save failed', 'error');
            } catch (e) { toast('Save failed', 'error'); }
        }

        async function del(id) {
            if (!(await showConfirm({ title: 'Delete', message: window.t('process-mapper.settings.delete_confirm'), okLabel: 'Delete', okClass: 'danger' }))) return;
            try {
                const r = await fetch(API + 'delete_step_type.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ id: id })
                });
                const d = await r.json();
                if (d.success) { toast(window.t('process-mapper.settings.deleted')); loadTypes(); }
                else toast(d.error || 'Delete failed', 'error');
            } catch (e) { toast('Delete failed', 'error'); }
        }

        async function move(id, dir) {
            const i = types.findIndex(row => row.id === id);
            const j = i + dir;
            if (i < 0 || j < 0 || j >= types.length) return;
            [types[i], types[j]] = [types[j], types[i]];
            render();
            try {
                await fetch(API + 'reorder_step_types.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ order: types.map(row => row.id) })
                });
            } catch (e) { toast('Reorder failed', 'error'); }
        }

        document.addEventListener('keydown', e => {
            if (e.key === 'Escape') closeModal();
        });
        // Backdrop click on the modal overlay closes it (matches the modal layer behaviour).
        document.getElementById('pmsModal').addEventListener('click', e => {
            if (e.target.id === 'pmsModal') closeModal();
        });

        // --- Tabs ---
        function switchTab(name) {
            document.querySelectorAll('.tab').forEach(b => b.classList.toggle('active', b.dataset.tab === name));
            document.querySelectorAll('.tab-content').forEach(c => c.classList.toggle('active', c.id === name + '-tab'));
            // Lazy-load the Left panel preference the first time the tab opens.
            if (name === 'left-panel') loadSidebarMode();
        }

        // --- Left panel preference ---
        const SIDEBAR_MODE_KEY = 'process_mapper_sidebar_mode';
        let sidebarModeLoaded = false;
        async function loadSidebarMode() {
            if (sidebarModeLoaded) return;
            sidebarModeLoaded = true;
            try {
                const r = await fetch('../../api/system/get_user_preference.php?key=' + encodeURIComponent(SIDEBAR_MODE_KEY), { credentials: 'same-origin' });
                const d = await r.json();
                // Default to 'always' if the user hasn't set a preference yet.
                const mode = (d.success && (d.value === 'always' || d.value === 'hover')) ? d.value : 'always';
                document.querySelectorAll('input[name="pmsSidebarMode"]').forEach(i => { i.checked = (i.value === mode); });
            } catch (e) {
                // Fall back to defaulting the first radio if the preference call fails.
                const first = document.querySelector('input[name="pmsSidebarMode"][value="always"]');
                if (first) first.checked = true;
            }
        }

        async function saveSidebarMode(value) {
            if (value !== 'always' && value !== 'hover') return;
            try {
                const r = await fetch('../../api/system/set_user_preference.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ key: SIDEBAR_MODE_KEY, value: value })
                });
                const d = await r.json();
                if (d.success) toast(window.t('process-mapper.left_panel.saved'));
                else toast(d.error || 'Save failed', 'error');
            } catch (e) { toast('Save failed', 'error'); }
        }

        document.addEventListener('DOMContentLoaded', loadTypes);

        return { openAdd, openEdit, pickShape, save, del, move, closeModal,
                 switchTab, saveSidebarMode };
    })();
    </script>
    <script src="../../assets/js/mobile.js?v=101"></script>
</body>
</html>
