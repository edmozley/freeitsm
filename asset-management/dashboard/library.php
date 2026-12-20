<?php
/**
 * Asset Management - Widget Library
 * Full-page management screen for dashboard widgets: search, create, edit, duplicate, delete
 */
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/i18n.php';
require_once '../../includes/theme.php';
require_once '../../includes/timezone.php';
I18n::initFromSession();
Tz::init();
requireModuleAccess('assets');

$current_page = 'dashboard';
$path_prefix = '../../';
$translationNamespaces = ['common', 'asset-management'];
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('assets', t('asset-management.nav.dashboard'), t('asset-management.library.title'))); ?></title>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=32">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=98">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../../assets/js/tz.js?v=5"></script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <style>
        .dashboard-page {
            height: calc(100vh - 48px);
            overflow-y: auto;
        }

        .library-toolbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: var(--space-4, 16px) var(--space-6, 24px);
            background: var(--surface, #fff);
            border-bottom: 1px solid var(--border, #e0e0e0);
            gap: var(--space-3, 12px);
        }

        .library-toolbar-left {
            display: flex;
            align-items: center;
            gap: var(--space-4, 16px);
        }

        .library-toolbar-left a {
            color: var(--text-muted, #555);
            text-decoration: none;
            font-size: var(--font-size-md, 13px);
            display: inline-flex;
            align-items: center;
            gap: var(--space-1, 4px);
        }

        .library-toolbar-left a:hover {
            color: var(--accent, #0078d4);
        }

        .library-toolbar-left a svg {
            width: 16px;
            height: 16px;
        }

        .library-toolbar h2 {
            margin: 0;
            font-size: var(--font-size-2xl, 18px);
            color: var(--text, #333);
        }

        .library-toolbar-right {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .search-input {
            padding: var(--space-2, 8px) var(--space-3, 12px);
            border: 1px solid var(--border, #ddd);
            border-radius: var(--radius-md, 6px);
            font-size: var(--font-size-md, 13px);
            width: 240px;
        }

        .search-input:focus {
            outline: none;
            border-color: var(--accent, #0078d4);
            box-shadow: 0 0 0 2px rgba(0,120,212,0.1);
        }

        .btn {
            padding: var(--space-2, 8px) var(--space-4, 16px);
            border: 1px solid var(--border, #ddd);
            border-radius: var(--radius-md, 6px);
            background: var(--surface, #fff);
            color: var(--text, #333);
            font-size: var(--font-size-md, 13px);
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            transition: all 0.15s;
        }

        .btn:hover { background: var(--app-bg, #f5f5f5); border-color: var(--border, #ccc); }

        .btn-primary { background: var(--accent, #0078d4); color: var(--on-accent, #fff); border-color: var(--accent, #0078d4); }
        .btn-primary:hover { background: var(--accent-hover, #106ebe); }

        .btn-sm { padding: 5px 10px; font-size: var(--font-size-sm, 12px); }

        .btn-danger { color: var(--danger-text, #d13438); border-color: var(--danger-accent, #d13438); }
        .btn-danger:hover { background: var(--danger-bg, #fdf3f3); }

        .btn:disabled { opacity: 0.4; cursor: not-allowed; }

        .btn svg { width: 14px; height: 14px; }

        /* Widget table */
        .library-container {
            padding: var(--space-6, 24px);
        }

        .widget-table {
            width: 100%;
            border-collapse: collapse;
            background: var(--surface, #fff);
            border: 1px solid var(--border, #e0e0e0);
            border-radius: var(--radius-lg, 8px);
            overflow: hidden;
        }

        .widget-table th {
            text-align: left;
            padding: var(--space-3, 12px) var(--space-4, 16px);
            font-size: var(--font-size-sm, 12px);
            font-weight: 600;
            color: var(--text-muted, #666);
            text-transform: uppercase;
            letter-spacing: 0.5px;
            background: var(--surface-3, #f8f9fa);
            border-bottom: 1px solid var(--border, #e0e0e0);
        }

        .widget-table td {
            padding: var(--space-3, 12px) var(--space-4, 16px);
            font-size: var(--font-size-md, 13px);
            color: var(--text, #333);
            border-bottom: 1px solid var(--surface-hover, #f0f0f0);
            vertical-align: middle;
        }

        .widget-table tr:last-child td {
            border-bottom: none;
        }

        .widget-table tr:hover td {
            background: var(--surface-3, #f8f9fa);
        }

        .widget-table .widget-title {
            font-weight: 600;
        }

        .widget-table .widget-desc {
            color: var(--text-dim, #888);
            font-size: var(--font-size-sm, 12px);
            margin-top: 2px;
        }

        .type-badge {
            display: inline-block;
            padding: 2px 10px;
            border-radius: var(--radius-xl, 10px);
            font-size: var(--font-size-xs, 11px);
            font-weight: 500;
            background: var(--surface-hover, #f0f0f0);
            color: var(--text-muted, #555);
        }

        .actions-cell {
            white-space: nowrap;
        }

        .actions-cell .btn {
            margin-right: var(--space-1, 4px);
        }

        /* Edit form panel */
        .edit-panel {
            display: none;
            background: var(--surface-3, #f8f9fa);
            border: 1px solid var(--border, #e0e0e0);
            border-radius: var(--radius-lg, 8px);
            padding: var(--space-5, 20px) var(--space-6, 24px);
            margin-bottom: var(--space-5, 20px);
        }

        .edit-panel.active {
            display: block;
        }

        .edit-panel h3 {
            margin: 0 0 var(--space-4, 16px) 0;
            font-size: var(--font-size-xl, 16px);
            color: var(--text, #333);
        }

        .edit-form {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 14px;
        }

        .edit-form .form-group {
            display: flex;
            flex-direction: column;
            gap: var(--space-1, 4px);
        }

        .edit-form .form-group.full-width {
            grid-column: 1 / -1;
        }

        .edit-form label {
            font-size: var(--font-size-sm, 12px);
            font-weight: 600;
            color: var(--text-muted, #555);
        }

        .edit-form input,
        .edit-form select,
        .edit-form textarea {
            padding: var(--space-2, 8px) 10px;
            border: 1px solid var(--border, #ddd);
            border-radius: var(--radius-sm, 4px);
            font-size: var(--font-size-md, 13px);
            font-family: inherit;
        }

        .edit-form input:focus,
        .edit-form select:focus,
        .edit-form textarea:focus {
            outline: none;
            border-color: var(--accent, #0078d4);
            box-shadow: 0 0 0 2px rgba(0,120,212,0.1);
        }

        .edit-form textarea {
            resize: vertical;
            min-height: 60px;
        }

        .edit-form .checkbox-group {
            flex-direction: row;
            align-items: center;
            gap: var(--space-2, 8px);
            padding-top: var(--space-5, 20px);
        }

        .edit-form .checkbox-group input[type="checkbox"] {
            width: 16px;
            height: 16px;
        }

        .edit-panel-actions {
            display: flex;
            gap: var(--space-2, 8px);
            margin-top: var(--space-4, 16px);
            padding-top: var(--space-4, 16px);
            border-top: 1px solid var(--border, #e0e0e0);
        }

        .no-results {
            text-align: center;
            padding: 40px;
            color: var(--text-dim, #888);
            font-size: var(--font-size-lg, 14px);
        }

        @media (max-width: 900px) {
            .edit-form {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>
<body>
    <?php require_once '../includes/header.php'; ?>

    <div class="dashboard-page">

    <div class="library-toolbar">
        <div class="library-toolbar-left">
            <a href="./">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 18 9 12 15 6"></polyline></svg>
                <?php echo htmlspecialchars(t('asset-management.nav.dashboard')); ?>
            </a>
            <h2><?php echo htmlspecialchars(t('asset-management.library.heading')); ?></h2>
        </div>
        <div class="library-toolbar-right">
            <input type="text" class="search-input" id="searchInput" placeholder="<?php echo htmlspecialchars(t('asset-management.library.search_placeholder')); ?>" oninput="filterWidgets()">
            <button class="btn btn-primary" onclick="showNewForm()">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
                <?php echo htmlspecialchars(t('asset-management.library.new')); ?>
            </button>
        </div>
    </div>

    <div class="library-container">
        <!-- Edit/New panel -->
        <div class="edit-panel" id="editPanel">
            <h3 id="editPanelTitle"><?php echo htmlspecialchars(t('asset-management.library.new_widget')); ?></h3>
            <input type="hidden" id="editId">
            <div class="edit-form">
                <div class="form-group">
                    <label><?php echo htmlspecialchars(t('asset-management.library.field_title')); ?></label>
                    <input type="text" id="editTitle" maxlength="100" placeholder="<?php echo htmlspecialchars(t('asset-management.library.title_placeholder')); ?>">
                </div>
                <div class="form-group">
                    <label><?php echo htmlspecialchars(t('asset-management.library.field_chart_type')); ?></label>
                    <select id="editChartType">
                        <option value="bar"><?php echo htmlspecialchars(t('asset-management.library.chart_bar')); ?></option>
                        <option value="doughnut"><?php echo htmlspecialchars(t('asset-management.library.chart_doughnut')); ?></option>
                        <option value="pie"><?php echo htmlspecialchars(t('asset-management.library.chart_pie')); ?></option>
                    </select>
                </div>
                <div class="form-group full-width">
                    <label><?php echo htmlspecialchars(t('asset-management.library.field_description')); ?></label>
                    <textarea id="editDescription" maxlength="255" placeholder="<?php echo htmlspecialchars(t('asset-management.library.description_placeholder')); ?>"></textarea>
                </div>
                <div class="form-group">
                    <label><?php echo htmlspecialchars(t('asset-management.library.field_property')); ?></label>
                    <select id="editProperty">
                        <option value="operating_system"><?php echo htmlspecialchars(t('asset-management.property.operating_system')); ?></option>
                        <option value="manufacturer"><?php echo htmlspecialchars(t('asset-management.property.manufacturer')); ?></option>
                        <option value="model"><?php echo htmlspecialchars(t('asset-management.property.model')); ?></option>
                        <option value="asset_type_id"><?php echo htmlspecialchars(t('asset-management.property.asset_type')); ?></option>
                        <option value="asset_status_id"><?php echo htmlspecialchars(t('asset-management.property.asset_status')); ?></option>
                        <option value="feature_release"><?php echo htmlspecialchars(t('asset-management.property.feature_release')); ?></option>
                        <option value="domain"><?php echo htmlspecialchars(t('asset-management.property.domain')); ?></option>
                        <option value="cpu_name"><?php echo htmlspecialchars(t('asset-management.property.cpu')); ?></option>
                        <option value="memory"><?php echo htmlspecialchars(t('asset-management.property.memory')); ?></option>
                        <option value="gpu_name"><?php echo htmlspecialchars(t('asset-management.property.gpu')); ?></option>
                        <option value="tpm_version"><?php echo htmlspecialchars(t('asset-management.property.tpm_version')); ?></option>
                        <option value="bitlocker_status"><?php echo htmlspecialchars(t('asset-management.property.bitlocker_status')); ?></option>
                        <option value="bios_version"><?php echo htmlspecialchars(t('asset-management.property.bios_version')); ?></option>
                    </select>
                </div>
                <div class="form-group checkbox-group">
                    <input type="checkbox" id="editFilterable" checked>
                    <label for="editFilterable"><?php echo htmlspecialchars(t('asset-management.library.allow_status_filtering')); ?></label>
                </div>
            </div>
            <div class="edit-panel-actions">
                <button class="btn btn-primary" onclick="saveWidget()"><?php echo htmlspecialchars(t('asset-management.common.save')); ?></button>
                <button class="btn" onclick="closeEditPanel()"><?php echo htmlspecialchars(t('asset-management.common.cancel')); ?></button>
            </div>
        </div>

        <!-- Widget table -->
        <table class="widget-table" id="widgetTable">
            <thead>
                <tr>
                    <th><?php echo htmlspecialchars(t('asset-management.library.col_widget')); ?></th>
                    <th><?php echo htmlspecialchars(t('asset-management.library.col_chart')); ?></th>
                    <th><?php echo htmlspecialchars(t('asset-management.library.col_property')); ?></th>
                    <th><?php echo htmlspecialchars(t('asset-management.library.col_filterable')); ?></th>
                    <th><?php echo htmlspecialchars(t('asset-management.common.actions')); ?></th>
                </tr>
            </thead>
            <tbody id="widgetTableBody"></tbody>
        </table>
        <div class="no-results" id="noResults" style="display:none;"><?php echo htmlspecialchars(t('asset-management.library.no_results')); ?></div>
    </div>

    </div><!-- /.dashboard-page -->

    <script>
        const API_BASE = '../../api/assets/';
        let allWidgets = [];
        let dashboardWidgetIds = new Set();

        const PROPERTY_LABELS = {
            operating_system: window.t('asset-management.property.operating_system'),
            manufacturer: window.t('asset-management.property.manufacturer'),
            model: window.t('asset-management.property.model'),
            asset_type_id: window.t('asset-management.property.asset_type'),
            asset_status_id: window.t('asset-management.property.asset_status'),
            feature_release: window.t('asset-management.property.feature_release'),
            domain: window.t('asset-management.property.domain'),
            cpu_name: window.t('asset-management.property.cpu'),
            memory: window.t('asset-management.property.memory'),
            gpu_name: window.t('asset-management.property.gpu'),
            tpm_version: window.t('asset-management.property.tpm_version'),
            bitlocker_status: window.t('asset-management.property.bitlocker_status'),
            bios_version: window.t('asset-management.property.bios_version')
        };

        async function init() {
            const [libRes, dashRes] = await Promise.all([
                fetch(API_BASE + 'get_widget_library.php').then(r => r.json()).catch(() => ({ success: false })),
                fetch(API_BASE + 'get_dashboard.php').then(r => r.json()).catch(() => ({ success: false }))
            ]);

            if (libRes.success) allWidgets = libRes.widgets;
            if (dashRes.success) {
                dashboardWidgetIds = new Set((dashRes.widgets || []).map(w => parseInt(w.widget_id)));
            }

            renderTable();
        }

        function renderTable() {
            const tbody = document.getElementById('widgetTableBody');
            const search = document.getElementById('searchInput').value.toLowerCase();
            const filtered = allWidgets.filter(w =>
                w.title.toLowerCase().includes(search) ||
                (w.description || '').toLowerCase().includes(search)
            );

            document.getElementById('noResults').style.display = filtered.length === 0 ? 'block' : 'none';
            document.getElementById('widgetTable').style.display = filtered.length === 0 ? 'none' : 'table';

            tbody.innerHTML = filtered.map(w => {
                const onDash = dashboardWidgetIds.has(parseInt(w.id));
                const propLabel = PROPERTY_LABELS[w.aggregate_property] || w.aggregate_property;
                return `<tr>
                    <td>
                        <div class="widget-title">${escapeHtml(w.title)}</div>
                        <div class="widget-desc">${escapeHtml(w.description || '')}</div>
                    </td>
                    <td><span class="type-badge">${escapeHtml(w.chart_type)}</span></td>
                    <td>${escapeHtml(propLabel)}</td>
                    <td>${parseInt(w.is_status_filterable) ? window.t('asset-management.common.yes') : window.t('asset-management.common.no')}</td>
                    <td class="actions-cell">
                        <button class="btn btn-sm btn-primary" onclick="addToDashboard(${w.id})" ${onDash ? `disabled title="${window.t('asset-management.library.already_on_dashboard')}"` : ''}>
                            ${onDash ? window.t('asset-management.library.added') : window.t('asset-management.common.add')}
                        </button>
                        <button class="btn btn-sm" onclick="editWidget(${w.id})" title="${window.t('asset-management.common.edit')}">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>
                        </button>
                        <button class="btn btn-sm" onclick="duplicateWidget(${w.id})" title="${window.t('asset-management.library.duplicate')}">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"></rect><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path></svg>
                        </button>
                        <button class="btn btn-sm btn-danger" onclick="deleteWidget(${w.id}, ${jsArg(w.title)})" title="${window.t('asset-management.common.delete')}">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>
                        </button>
                    </td>
                </tr>`;
            }).join('');
        }

        function filterWidgets() {
            renderTable();
        }

        // Edit panel
        function showNewForm() {
            document.getElementById('editPanelTitle').textContent = window.t('asset-management.library.new_widget');
            document.getElementById('editId').value = '';
            document.getElementById('editTitle').value = '';
            document.getElementById('editDescription').value = '';
            document.getElementById('editChartType').value = 'bar';
            document.getElementById('editProperty').value = 'operating_system';
            document.getElementById('editFilterable').checked = true;
            document.getElementById('editPanel').classList.add('active');
            document.getElementById('editTitle').focus();
        }

        function editWidget(id) {
            const w = allWidgets.find(w => parseInt(w.id) === id);
            if (!w) return;

            document.getElementById('editPanelTitle').textContent = window.t('asset-management.library.edit_widget');
            document.getElementById('editId').value = w.id;
            document.getElementById('editTitle').value = w.title;
            document.getElementById('editDescription').value = w.description || '';
            document.getElementById('editChartType').value = w.chart_type;
            document.getElementById('editProperty').value = w.aggregate_property;
            document.getElementById('editFilterable').checked = parseInt(w.is_status_filterable) === 1;
            document.getElementById('editPanel').classList.add('active');
            document.getElementById('editTitle').focus();
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }

        function closeEditPanel() {
            document.getElementById('editPanel').classList.remove('active');
        }

        async function saveWidget() {
            const id = document.getElementById('editId').value || null;
            const title = document.getElementById('editTitle').value.trim();
            const description = document.getElementById('editDescription').value.trim();
            const chart_type = document.getElementById('editChartType').value;
            const aggregate_property = document.getElementById('editProperty').value;
            const is_status_filterable = document.getElementById('editFilterable').checked ? 1 : 0;

            if (!title) {
                showToast(window.t('asset-management.library.title_required'), 'error');
                return;
            }

            try {
                const res = await fetch(API_BASE + 'save_dashboard_widget.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ id, title, description, chart_type, aggregate_property, is_status_filterable })
                });
                const data = await res.json();

                if (!data.success) {
                    showToast(data.error || window.t('asset-management.toast.save_failed'), 'error');
                    return;
                }

                if (id) {
                    const idx = allWidgets.findIndex(w => parseInt(w.id) === parseInt(id));
                    if (idx >= 0) allWidgets[idx] = data.widget;
                } else {
                    allWidgets.push(data.widget);
                }

                closeEditPanel();
                renderTable();
                showToast(id ? window.t('asset-management.library.widget_updated') : window.t('asset-management.library.widget_created'), 'success');
            } catch (err) {
                showToast(window.t('asset-management.library.save_widget_failed'), 'error');
            }
        }

        async function duplicateWidget(id) {
            const w = allWidgets.find(w => parseInt(w.id) === id);
            if (!w) return;

            try {
                const res = await fetch(API_BASE + 'save_dashboard_widget.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        title: window.t('asset-management.library.copy_name', { name: w.title }),
                        description: w.description || '',
                        chart_type: w.chart_type,
                        aggregate_property: w.aggregate_property,
                        is_status_filterable: parseInt(w.is_status_filterable)
                    })
                });
                const data = await res.json();

                if (!data.success) {
                    showToast(data.error || window.t('asset-management.library.duplicate_failed'), 'error');
                    return;
                }

                allWidgets.push(data.widget);
                renderTable();
                showToast(window.t('asset-management.library.widget_duplicated'), 'success');
            } catch (err) {
                showToast(window.t('asset-management.library.duplicate_widget_failed'), 'error');
            }
        }

        async function deleteWidget(id, title) {
            if (!(await showConfirm({ title: window.t('asset-management.common.delete'), message: window.t('asset-management.library.delete_confirm', { name: title }), okLabel: window.t('asset-management.common.delete'), okClass: 'danger' }))) return;

            try {
                const res = await fetch(API_BASE + 'delete_dashboard_widget.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ id })
                });
                const data = await res.json();

                if (!data.success) {
                    showToast(data.error || window.t('asset-management.toast.delete_failed'), 'error');
                    return;
                }

                allWidgets = allWidgets.filter(w => parseInt(w.id) !== id);
                dashboardWidgetIds.delete(id);
                renderTable();
                showToast(window.t('asset-management.library.widget_deleted'), 'success');
            } catch (err) {
                showToast(window.t('asset-management.library.delete_widget_failed'), 'error');
            }
        }

        async function addToDashboard(widgetId) {
            try {
                const res = await fetch(API_BASE + 'add_dashboard_widget.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ widget_id: widgetId })
                });
                const data = await res.json();

                if (!data.success) {
                    showToast(data.error || window.t('asset-management.library.add_failed'), 'error');
                    return;
                }

                dashboardWidgetIds.add(widgetId);
                renderTable();
                showToast(window.t('asset-management.library.added_to_dashboard'), 'success');
            } catch (err) {
                showToast(window.t('asset-management.library.add_to_dashboard_failed'), 'error');
            }
        }

        function escapeHtml(str) {
            const div = document.createElement('div');
            div.textContent = str;
            return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }

        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') closeEditPanel();
        });

        init();
    </script>
</body>
</html>
