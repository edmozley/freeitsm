<?php
/**
 * Software - Widget Library
 * Full-page management screen for software dashboard widgets: search, create, edit, duplicate, delete
 */
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/i18n.php';
require_once '../../includes/theme.php';
require_once '../../includes/timezone.php';
I18n::initFromSession();
Tz::init();

requireModuleAccess('software');

$current_page = 'dashboard';
$path_prefix = '../../';
$translationNamespaces = ['common', 'software'];
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('software', t('software.nav.dashboard'), t('software.library.page_title'))); ?></title>
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../../assets/js/tz.js?v=5"></script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=99">
    <style>
        /* Module accent (indigo). */
        body { --accent: var(--sw-accent, #5c6bc0); --accent-hover: var(--sw-accent-hover, #3f51b5); }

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
            color: var(--sw-accent, #5c6bc0);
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
            background: var(--surface, #fff);
            color: var(--text, #333);
        }

        .search-input:focus {
            outline: none;
            border-color: var(--sw-accent, #5c6bc0);
            box-shadow: 0 0 0 2px rgba(92,107,192,0.1);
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

        .btn:hover { background: var(--surface-hover, #f5f5f5); border-color: var(--border, #ccc); }

        .btn-primary { background: var(--sw-accent, #5c6bc0); color: #fff; border-color: var(--sw-accent, #5c6bc0); }
        .btn-primary:hover { background: var(--sw-accent-hover, #4a5ab5); }

        .btn-sm { padding: 5px 10px; font-size: var(--font-size-sm, 12px); }

        .btn-danger { color: var(--danger-text, #d13438); border-color: var(--danger-text, #d13438); }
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
            background: var(--surface-2, #f8f9fa);
            border-bottom: 1px solid var(--border, #e0e0e0);
        }

        .widget-table td {
            padding: var(--space-3, 12px) var(--space-4, 16px);
            font-size: var(--font-size-md, 13px);
            color: var(--text, #333);
            border-bottom: 1px solid var(--border-soft, #f0f0f0);
            vertical-align: middle;
        }

        .widget-table tr:last-child td {
            border-bottom: none;
        }

        .widget-table tr:hover td {
            background: var(--surface-2, #f8f9fa);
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
            background: var(--surface-2, #f8f9fa);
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
            background: var(--surface, #fff);
            color: var(--text, #333);
        }

        .edit-form input:focus,
        .edit-form select:focus,
        .edit-form textarea:focus {
            outline: none;
            border-color: var(--sw-accent, #5c6bc0);
            box-shadow: 0 0 0 2px rgba(92,107,192,0.1);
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
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=222">
</head>
<body>
    <?php require_once '../includes/header.php'; ?>

    <div class="dashboard-page">

    <div class="library-toolbar">
        <div class="library-toolbar-left">
            <a href="./">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 18 9 12 15 6"></polyline></svg>
                <?php echo htmlspecialchars(t('software.library.back')); ?>
            </a>
            <h2><?php echo htmlspecialchars(t('software.library.heading')); ?></h2>
        </div>
        <div class="library-toolbar-right">
            <input type="text" class="search-input" id="searchInput" placeholder="<?php echo htmlspecialchars(t('software.library.search')); ?>" oninput="filterWidgets()">
            <button class="btn btn-primary" onclick="showNewForm()">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
                <?php echo htmlspecialchars(t('software.library.new')); ?>
            </button>
        </div>
    </div>

    <div class="library-container">
        <!-- Edit/New panel -->
        <div class="edit-panel" id="editPanel">
            <h3 id="editPanelTitle"><?php echo htmlspecialchars(t('software.library.new_widget')); ?></h3>
            <input type="hidden" id="editId">
            <div class="edit-form">
                <div class="form-group">
                    <label><?php echo htmlspecialchars(t('software.library.field_title')); ?></label>
                    <input type="text" id="editTitle" maxlength="100" placeholder="<?php echo htmlspecialchars(t('software.library.title_placeholder')); ?>">
                </div>
                <div class="form-group">
                    <label><?php echo htmlspecialchars(t('software.library.field_chart_type')); ?></label>
                    <select id="editChartType">
                        <option value="bar"><?php echo htmlspecialchars(t('software.dashboard.chart_bar')); ?></option>
                        <option value="doughnut"><?php echo htmlspecialchars(t('software.dashboard.chart_doughnut')); ?></option>
                        <option value="pie"><?php echo htmlspecialchars(t('software.dashboard.chart_pie')); ?></option>
                    </select>
                </div>
                <div class="form-group full-width">
                    <label><?php echo htmlspecialchars(t('software.library.field_description')); ?></label>
                    <textarea id="editDescription" maxlength="255" placeholder="<?php echo htmlspecialchars(t('software.library.description_placeholder')); ?>"></textarea>
                </div>
                <div class="form-group">
                    <label><?php echo htmlspecialchars(t('software.library.field_type')); ?></label>
                    <select id="editAggProperty" onchange="onAggChange()">
                        <option value="version_distribution"><?php echo htmlspecialchars(t('software.dashboard.agg_version')); ?></option>
                        <option value="top_installed"><?php echo htmlspecialchars(t('software.dashboard.agg_top')); ?></option>
                        <option value="publisher_distribution"><?php echo htmlspecialchars(t('software.dashboard.agg_publisher')); ?></option>
                    </select>
                </div>
                <div class="form-group" id="appIdGroup">
                    <label><?php echo htmlspecialchars(t('software.library.field_application')); ?></label>
                    <select id="editAppId">
                        <option value=""><?php echo htmlspecialchars(t('software.library.select')); ?></option>
                    </select>
                </div>
                <div class="form-group checkbox-group" id="excludeGroup" style="display:none;">
                    <input type="checkbox" id="editExcludeComponents" checked>
                    <label for="editExcludeComponents"><?php echo htmlspecialchars(t('software.library.exclude_components')); ?></label>
                </div>
            </div>
            <div class="edit-panel-actions">
                <button class="btn btn-primary" onclick="saveWidget()"><?php echo htmlspecialchars(t('common.save')); ?></button>
                <button class="btn" onclick="closeEditPanel()"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
            </div>
        </div>

        <!-- Widget table -->
        <table class="widget-table" id="widgetTable">
            <thead>
                <tr>
                    <th><?php echo htmlspecialchars(t('software.library.col_widget')); ?></th>
                    <th><?php echo htmlspecialchars(t('software.library.col_chart')); ?></th>
                    <th><?php echo htmlspecialchars(t('software.library.col_type')); ?></th>
                    <th><?php echo htmlspecialchars(t('software.library.col_application')); ?></th>
                    <th><?php echo htmlspecialchars(t('software.library.col_actions')); ?></th>
                </tr>
            </thead>
            <tbody id="widgetTableBody"></tbody>
        </table>
        <div class="no-results" id="noResults" style="display:none;"><?php echo htmlspecialchars(t('software.library.no_results')); ?></div>
    </div>

    </div><!-- /.dashboard-page -->

    <script>
        const API_BASE = '../../api/software/';
        let allWidgets = [];
        let allApps = [];
        let dashboardWidgetIds = new Set();
        let descriptionManuallyEdited = false;

        const AGG_LABELS = {
            version_distribution: window.t('software.dashboard.agg_version'),
            top_installed: window.t('software.dashboard.agg_top'),
            publisher_distribution: window.t('software.dashboard.agg_publisher')
        };

        async function init() {
            const [libRes, dashRes, appsRes] = await Promise.all([
                fetch(API_BASE + 'get_software_widget_library.php').then(r => r.json()).catch(() => ({ success: false })),
                fetch(API_BASE + 'get_software_dashboard.php').then(r => r.json()).catch(() => ({ success: false })),
                fetch(API_BASE + 'get_apps.php').then(r => r.json()).catch(() => ({ success: false }))
            ]);

            if (libRes.success) allWidgets = libRes.widgets;
            if (dashRes.success) {
                dashboardWidgetIds = new Set((dashRes.widgets || []).map(w => parseInt(w.widget_id)));
            }
            if (appsRes.success) {
                allApps = (appsRes.apps || []).filter(a => !parseInt(a.system_component));
            }

            populateAppDropdown();
            renderTable();
        }

        function populateAppDropdown() {
            const sel = document.getElementById('editAppId');
            sel.innerHTML = '<option value="">' + window.t('software.library.select') + '</option>';
            allApps.forEach(a => {
                const opt = document.createElement('option');
                opt.value = a.id;
                opt.textContent = a.display_name + (a.publisher ? ' (' + a.publisher + ')' : '');
                sel.appendChild(opt);
            });
        }

        function renderTable() {
            const tbody = document.getElementById('widgetTableBody');
            const search = document.getElementById('searchInput').value.toLowerCase();
            const filtered = allWidgets.filter(w =>
                w.title.toLowerCase().includes(search) ||
                (w.description || '').toLowerCase().includes(search) ||
                (w.app_name || '').toLowerCase().includes(search)
            );

            document.getElementById('noResults').style.display = filtered.length === 0 ? 'block' : 'none';
            document.getElementById('widgetTable').style.display = filtered.length === 0 ? 'none' : 'table';

            tbody.innerHTML = filtered.map(w => {
                const onDash = dashboardWidgetIds.has(parseInt(w.id));
                const aggLabel = AGG_LABELS[w.aggregate_property] || w.aggregate_property;
                const appName = w.app_name || '--';
                return `<tr>
                    <td>
                        <div class="widget-title">${escapeHtml(w.title)}</div>
                        <div class="widget-desc">${escapeHtml(w.description || '')}</div>
                    </td>
                    <td><span class="type-badge">${escapeHtml(w.chart_type)}</span></td>
                    <td>${escapeHtml(aggLabel)}</td>
                    <td>${escapeHtml(appName)}</td>
                    <td class="actions-cell">
                        <button class="btn btn-sm btn-primary" onclick="addToDashboard(${w.id})" ${onDash ? 'disabled title="' + window.t('software.library.already_on_dashboard') + '"' : ''}>
                            ${onDash ? window.t('software.library.added') : window.t('software.library.add')}
                        </button>
                        <button class="btn btn-sm" onclick="editWidget(${w.id})" title="${window.t('software.library.edit_aria')}">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>
                        </button>
                        <button class="btn btn-sm" onclick="duplicateWidget(${w.id})" title="${window.t('software.library.duplicate_aria')}">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"></rect><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path></svg>
                        </button>
                        <button class="btn btn-sm btn-danger" onclick="deleteWidget(${w.id}, ${jsArg(w.title)})" title="${window.t('software.library.delete_aria')}">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>
                        </button>
                    </td>
                </tr>`;
            }).join('');
        }

        function filterWidgets() {
            renderTable();
        }

        function onAggChange() {
            const val = document.getElementById('editAggProperty').value;
            document.getElementById('appIdGroup').style.display = val === 'version_distribution' ? '' : 'none';
            document.getElementById('excludeGroup').style.display = val !== 'version_distribution' ? '' : 'none';
            autoFillDescription();
        }

        function autoFillDescription() {
            if (descriptionManuallyEdited) return;
            const agg = document.getElementById('editAggProperty').value;
            const appSel = document.getElementById('editAppId');
            const appName = appSel.selectedOptions[0]?.textContent || '';
            let desc = '';

            if (agg === 'version_distribution' && appName && appName !== window.t('software.library.select')) {
                desc = window.t('software.library.auto_desc_version', { name: appName.split(' (')[0] });
            } else if (agg === 'top_installed') {
                desc = window.t('software.library.auto_desc_top');
            } else if (agg === 'publisher_distribution') {
                desc = window.t('software.library.auto_desc_publisher');
            }

            document.getElementById('editDescription').value = desc;
        }

        // Edit panel
        function showNewForm() {
            document.getElementById('editPanelTitle').textContent = window.t('software.library.new_widget');
            document.getElementById('editId').value = '';
            document.getElementById('editTitle').value = '';
            document.getElementById('editDescription').value = '';
            document.getElementById('editChartType').value = 'bar';
            document.getElementById('editAggProperty').value = 'version_distribution';
            document.getElementById('editAppId').value = '';
            document.getElementById('editExcludeComponents').checked = true;
            descriptionManuallyEdited = false;
            onAggChange();
            document.getElementById('editPanel').classList.add('active');
            document.getElementById('editTitle').focus();
        }

        function editWidget(id) {
            const w = allWidgets.find(w => parseInt(w.id) === id);
            if (!w) return;

            document.getElementById('editPanelTitle').textContent = window.t('software.library.edit_widget');
            document.getElementById('editId').value = w.id;
            document.getElementById('editTitle').value = w.title;
            document.getElementById('editDescription').value = w.description || '';
            document.getElementById('editChartType').value = w.chart_type;
            document.getElementById('editAggProperty').value = w.aggregate_property;
            document.getElementById('editAppId').value = w.app_id || '';
            document.getElementById('editExcludeComponents').checked = parseInt(w.exclude_system_components) === 1;
            descriptionManuallyEdited = true; // Don't overwrite existing descriptions
            onAggChange();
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
            const aggregate_property = document.getElementById('editAggProperty').value;
            const app_id = aggregate_property === 'version_distribution' ? (document.getElementById('editAppId').value || null) : null;
            const exclude_system_components = document.getElementById('editExcludeComponents').checked ? 1 : 0;

            if (!title) {
                showToast(window.t('software.library.title_required'), 'error');
                return;
            }

            if (aggregate_property === 'version_distribution' && !app_id) {
                showToast(window.t('software.library.app_required'), 'error');
                return;
            }

            try {
                const res = await fetch(API_BASE + 'save_software_dashboard_widget.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ id, title, description, chart_type, aggregate_property, app_id, exclude_system_components })
                });
                const data = await res.json();

                if (!data.success) {
                    showToast(data.error || window.t('software.library.save_failed'), 'error');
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
                showToast(id ? window.t('software.library.widget_updated') : window.t('software.library.widget_created'), 'success');
            } catch (err) {
                showToast(window.t('software.library.save_widget_failed'), 'error');
            }
        }

        async function duplicateWidget(id) {
            const w = allWidgets.find(w => parseInt(w.id) === id);
            if (!w) return;

            try {
                const res = await fetch(API_BASE + 'save_software_dashboard_widget.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        title: w.title + window.t('software.library.copy_suffix'),
                        description: w.description || '',
                        chart_type: w.chart_type,
                        aggregate_property: w.aggregate_property,
                        app_id: w.app_id || null,
                        exclude_system_components: parseInt(w.exclude_system_components)
                    })
                });
                const data = await res.json();

                if (!data.success) {
                    showToast(data.error || window.t('software.library.duplicate_failed'), 'error');
                    return;
                }

                allWidgets.push(data.widget);
                renderTable();
                showToast(window.t('software.library.widget_duplicated'), 'success');
            } catch (err) {
                showToast(window.t('software.library.duplicate_widget_failed'), 'error');
            }
        }

        async function deleteWidget(id, title) {
            if (!(await showConfirm({ title: window.t('software.library.delete_confirm_title'), message: window.t('software.library.delete_confirm', { title: title }), okLabel: window.t('software.library.delete_ok'), okClass: 'danger' }))) return;

            try {
                const res = await fetch(API_BASE + 'delete_software_dashboard_widget.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ id })
                });
                const data = await res.json();

                if (!data.success) {
                    showToast(data.error || window.t('software.library.delete_failed'), 'error');
                    return;
                }

                allWidgets = allWidgets.filter(w => parseInt(w.id) !== id);
                dashboardWidgetIds.delete(id);
                renderTable();
                showToast(window.t('software.library.widget_deleted'), 'success');
            } catch (err) {
                showToast(window.t('software.library.delete_widget_failed'), 'error');
            }
        }

        async function addToDashboard(widgetId) {
            try {
                const res = await fetch(API_BASE + 'add_software_dashboard_widget.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ widget_id: widgetId })
                });
                const data = await res.json();

                if (!data.success) {
                    showToast(data.error || window.t('software.library.add_failed'), 'error');
                    return;
                }

                dashboardWidgetIds.add(widgetId);
                renderTable();
                showToast(window.t('software.library.added_to_dashboard'), 'success');
            } catch (err) {
                showToast(window.t('software.library.add_dashboard_failed'), 'error');
            }
        }

        function escapeHtml(str) {
            const div = document.createElement('div');
            div.textContent = str;
            return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }

        // Track manual description edits
        document.getElementById('editDescription').addEventListener('input', function() {
            descriptionManuallyEdited = true;
        });

        document.getElementById('editAppId').addEventListener('change', autoFillDescription);

        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') closeEditPanel();
        });

        init();
    </script>
    <script src="../../assets/js/mobile.js?v=106"></script>
</body>
</html>
