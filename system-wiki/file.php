<?php
/**
 * System Wiki - File Detail Page
 */
session_start();
require_once '../config.php';
require_once '../includes/functions.php';
require_once '../includes/i18n.php';
require_once '../includes/timezone.php';
require_once '../includes/theme.php';
I18n::initFromSession();
Tz::init();

requireModuleAccess('wiki');

$current_page = 'browse';
$path_prefix = '../';

$translationNamespaces = ['common', 'system-wiki'];
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('wiki', t('system-wiki.file.page_title'))); ?></title>
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <link rel="stylesheet" href="../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=99">
    <style>
        body { --accent: var(--wiki-accent, #c62828); }

        .wiki-detail {
            height: calc(100vh - 48px);
            overflow-y: auto;
            background: #f5f7fa;
        }
        .detail-content {
            max-width: 1100px;
            margin: 0 auto;
            padding: var(--space-6, 24px) var(--space-5, 20px);
        }
        .breadcrumb {
            font-size: var(--font-size-md, 13px);
            color: var(--text-dim, #888);
            margin-bottom: var(--space-4, 16px);
        }
        .breadcrumb a { color: var(--wiki-accent, #c62828); text-decoration: none; }
        .breadcrumb a:hover { text-decoration: underline; }
        .breadcrumb span { margin: 0 6px; color: #ccc; }

        .file-header {
            background: var(--surface, #fff);
            border-radius: var(--radius-lg, 8px);
            padding: var(--space-6, 24px);
            margin-bottom: var(--space-5, 20px);
            box-shadow: 0 1px 4px var(--shadow, rgba(0,0,0,0.06));
        }
        .file-title {
            font-size: var(--font-size-4xl, 24px);
            font-weight: 600;
            color: var(--text, #333);
            display: flex;
            align-items: center;
            gap: 10px;
            margin-bottom: var(--space-2, 8px);
        }
        .file-path {
            font-size: var(--font-size-md, 13px);
            color: var(--text-dim, #888);
            margin-bottom: var(--space-3, 12px);
            font-family: monospace;
        }
        .file-meta {
            display: flex;
            gap: var(--space-5, 20px);
            flex-wrap: wrap;
        }
        .meta-item {
            font-size: var(--font-size-md, 13px);
            color: var(--text-muted, #666);
        }
        .meta-item strong { color: var(--text, #333); }
        .file-description {
            margin-top: var(--space-3, 12px);
            padding-top: var(--space-3, 12px);
            border-top: 1px solid var(--border-soft, #eee);
            font-size: var(--font-size-lg, 14px);
            color: var(--text-muted, #555);
            line-height: 1.5;
        }

        .section {
            background: var(--surface, #fff);
            border-radius: var(--radius-lg, 8px);
            margin-bottom: var(--space-4, 16px);
            box-shadow: 0 1px 4px var(--shadow, rgba(0,0,0,0.06));
        }
        .section-header {
            padding: 14px var(--space-5, 20px);
            font-size: var(--font-size-lg, 14px);
            font-weight: 600;
            color: var(--text, #333);
            border-bottom: 1px solid var(--border-soft, #eee);
            display: flex;
            align-items: center;
            gap: var(--space-2, 8px);
            cursor: pointer;
            user-select: none;
        }
        .section-header:hover { background: var(--surface-2, #fafafa); }
        .section-count {
            background: var(--surface-hover, #f0f0f0);
            padding: 1px var(--space-2, 8px);
            border-radius: var(--radius-xl, 10px);
            font-size: var(--font-size-xs, 11px);
            font-weight: 500;
            color: var(--text-dim, #888);
        }
        .section-body { padding: 0; }
        .section-body.collapsed { display: none; }

        .detail-table {
            width: 100%;
            border-collapse: collapse;
            font-size: var(--font-size-md, 13px);
        }
        .detail-table th {
            text-align: left;
            padding: var(--space-2, 8px) var(--space-4, 16px);
            background: #f9f9f9;
            color: var(--text-muted, #666);
            font-weight: 600;
            font-size: var(--font-size-xs, 11px);
            text-transform: uppercase;
            letter-spacing: 0.3px;
        }
        .detail-table td {
            padding: 7px var(--space-4, 16px);
            border-bottom: 1px solid #f5f5f5;
        }
        .detail-table tr:last-child td { border-bottom: none; }
        .detail-table a { color: var(--wiki-accent, #c62828); text-decoration: none; }
        .detail-table a:hover { text-decoration: underline; }

        .type-badge {
            display: inline-block;
            padding: 1px 6px;
            border-radius: 3px;
            font-size: var(--font-size-xs, 11px);
            font-weight: 600;
        }
        .type-badge.php { background: #e8eaf6; color: #3f51b5; }
        .type-badge.js { background: #fff8e1; color: #f57f17; }
        .dep-badge {
            display: inline-block;
            padding: 1px 6px;
            border-radius: 3px;
            font-size: var(--font-size-xs, 11px);
            font-weight: 600;
        }
        .dep-badge.require_once, .dep-badge.require { background: #e8f5e9; color: #2e7d32; }
        .dep-badge.include_once, .dep-badge.include { background: #e3f2fd; color: #1565c0; }
        .dep-badge.fetch { background: #fff3e0; color: #e65100; }
        .dep-badge.href { background: #f3e5f5; color: #7b1fa2; }
        .dep-badge.redirect { background: #fce4ec; color: #c62828; }
        .dep-badge.form_action { background: #e0f7fa; color: #00838f; }
        .ref-badge {
            display: inline-block;
            padding: 1px 6px;
            border-radius: 3px;
            font-size: var(--font-size-xs, 11px);
            font-weight: 600;
        }
        .ref-badge.SELECT { background: #e3f2fd; color: #1565c0; }
        .ref-badge.INSERT { background: #e8f5e9; color: #2e7d32; }
        .ref-badge.UPDATE { background: #fff3e0; color: #e65100; }
        .ref-badge.DELETE { background: #fce4ec; color: #c62828; }
        .ref-badge.JOIN { background: #f3e5f5; color: #7b1fa2; }
        .ref-badge.CREATE { background: #e0f2f1; color: #00695c; }
        .access-badge {
            display: inline-block;
            padding: 1px 6px;
            border-radius: 3px;
            font-size: var(--font-size-xs, 11px);
            font-weight: 600;
        }
        .access-badge.read { background: #e3f2fd; color: #1565c0; }
        .access-badge.write { background: #fff3e0; color: #e65100; }

        .line-ref { color: var(--text-faint, #aaa); font-family: monospace; font-size: var(--font-size-sm, 12px); }
        .empty-section { padding: var(--space-4, 16px) var(--space-5, 20px); color: var(--text-faint, #aaa); font-size: var(--font-size-md, 13px); font-style: italic; }

        /* ---- Dark mode: colours whose light values don't match a token exactly ---- */
        [data-theme-mode="dark"] .wiki-detail { background: var(--app-bg, #f5f7fa); }
        [data-theme-mode="dark"] .breadcrumb span { color: var(--text-faint, #ccc); }
        [data-theme-mode="dark"] .detail-table th { background: var(--surface-3, #f9f9f9); }
        [data-theme-mode="dark"] .detail-table td { border-bottom-color: var(--border-soft, #f5f5f5); }
    </style>
    <!-- Mobile layer LAST, after this page's own <style> block, or a rule at
         equal specificity loses on document order (Techniques §9).
         WARNING: includes/header.php emits a <style> INSIDE the BODY, which is
         later still (§24) - the hover-rail rules there need !important. -->
    <link rel="stylesheet" href="../assets/css/mobile.css?v=217">
</head>
<body data-mobile-module="wiki" data-mobile-page="wiki-file">
    <?php include 'includes/header.php'; ?>

    <div class="wiki-detail">
        <div class="detail-content" id="content">
            <div style="text-align:center;padding:60px;color:var(--text-faint,#aaa);"><?php echo htmlspecialchars(t('system-wiki.file.loading')); ?></div>
        </div>
    </div>

    <script>
        const API_BASE = '../api/wiki/';
        const fileId = new URLSearchParams(window.location.search).get('id');

        document.addEventListener('DOMContentLoaded', loadFileDetail);

        async function loadFileDetail() {
            if (!fileId) {
                document.getElementById('content').innerHTML = '<div style="text-align:center;padding:60px;color:var(--text-dim,#888);">' + esc(window.t('system-wiki.file.no_id')) + '</div>';
                return;
            }

            try {
                const res = await fetch(API_BASE + 'get_file_detail.php?id=' + fileId);
                const data = await res.json();

                if (!data.success) {
                    document.getElementById('content').innerHTML = '<div style="text-align:center;padding:60px;color:var(--wiki-accent,#c62828);">' + esc(window.t('system-wiki.file.error_prefix')) + esc(data.error) + '</div>';
                    return;
                }

                renderFileDetail(data);
            } catch (e) {
                console.error(e);
            }
        }

        function renderFileDetail(data) {
            const f = data.file;
            const container = document.getElementById('content');

            // Breadcrumb
            const parts = f.folder_path ? f.folder_path.split('/') : [];
            let breadcrumb = `<a href="./">${esc(window.t('system-wiki.file.wiki'))}</a>`;
            let cumPath = '';
            for (const p of parts) {
                cumPath += (cumPath ? '/' : '') + p;
                breadcrumb += ` <span>/</span> <a href="./?folder=${encodeURIComponent(cumPath)}">${esc(p)}</a>`;
            }
            breadcrumb += ` <span>/</span> ${esc(f.file_name)}`;

            // File size formatting
            const sizeKb = (f.file_size_bytes / 1024).toFixed(1);

            // Last modified
            const modified = f.last_modified ? fmtDate(f.last_modified) : window.t('system-wiki.file.unknown');

            let html = `
                <div class="breadcrumb">${breadcrumb}</div>
                <div class="file-header">
                    <div class="file-title">
                        <span class="type-badge ${f.file_type.toLowerCase()}">${f.file_type}</span>
                        ${esc(f.file_name)}
                    </div>
                    <div class="file-path">${esc(f.file_path)}</div>
                    <div class="file-meta">
                        <div class="meta-item"><strong>${parseInt(f.line_count).toLocaleString()}</strong> ${esc(window.t('system-wiki.file.lines'))}</div>
                        <div class="meta-item"><strong>${sizeKb}</strong> ${esc(window.t('system-wiki.file.kb'))}</div>
                        <div class="meta-item">${esc(window.t('system-wiki.file.modified'))} <strong>${esc(modified)}</strong></div>
                    </div>
                    ${f.description ? `<div class="file-description">${esc(f.description)}</div>` : ''}
                </div>
            `;

            // Functions section
            html += renderSection(window.t('system-wiki.file.sec_functions'), data.functions, fn => `
                <tr>
                    <td><a href="function.php?id=${fn.id}">${esc(fn.function_name)}</a></td>
                    <td class="line-ref">L${fn.line_number}</td>
                    <td><code>${esc(fn.parameters || '')}</code></td>
                    <td>${fn.visibility ? esc(fn.visibility) : ''} ${fn.is_static == 1 ? esc(window.t('system-wiki.file.static')) : ''}</td>
                    <td style="max-width:300px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">${esc(fn.description || '')}</td>
                </tr>
            `, `<th>${esc(window.t('system-wiki.file.col_name'))}</th><th>${esc(window.t('system-wiki.file.col_line'))}</th><th>${esc(window.t('system-wiki.file.col_parameters'))}</th><th>${esc(window.t('system-wiki.file.col_scope'))}</th><th>${esc(window.t('system-wiki.file.col_description'))}</th>`);

            // Classes section
            if (data.classes.length > 0) {
                html += renderSection(window.t('system-wiki.file.sec_classes'), data.classes, cls => `
                    <tr>
                        <td><strong>${esc(cls.class_name)}</strong></td>
                        <td class="line-ref">L${cls.line_number}</td>
                        <td>${cls.extends_class ? esc(window.t('system-wiki.file.extends')) + ' ' + esc(cls.extends_class) : ''}</td>
                        <td>${esc(cls.description || '')}</td>
                    </tr>
                `, `<th>${esc(window.t('system-wiki.file.col_name'))}</th><th>${esc(window.t('system-wiki.file.col_line'))}</th><th>${esc(window.t('system-wiki.file.col_extends'))}</th><th>${esc(window.t('system-wiki.file.col_description'))}</th>`);
            }

            // Dependencies section
            html += renderSection(window.t('system-wiki.file.sec_dependencies'), data.dependencies, dep => `
                <tr>
                    <td><span class="dep-badge ${dep.dependency_type}">${dep.dependency_type}</span></td>
                    <td>${dep.resolved_file_id
                        ? `<a href="file.php?id=${dep.resolved_file_id}">${esc(dep.resolved_name)}</a>`
                        : `<span style="color:var(--text-faint,#aaa)">${esc(dep.target_path)}</span>`}</td>
                    <td class="line-ref">L${dep.line_number || ''}</td>
                </tr>
            `, `<th>${esc(window.t('system-wiki.file.col_type'))}</th><th>${esc(window.t('system-wiki.file.col_target'))}</th><th>${esc(window.t('system-wiki.file.col_line'))}</th>`);

            // Dependents section
            html += renderSection(window.t('system-wiki.file.sec_dependents'), data.dependents, dep => `
                <tr>
                    <td><span class="dep-badge ${dep.dependency_type}">${dep.dependency_type}</span></td>
                    <td><a href="file.php?id=${dep.source_file_id}">${esc(dep.source_file_path)}</a></td>
                    <td class="line-ref">L${dep.line_number || ''}</td>
                </tr>
            `, `<th>${esc(window.t('system-wiki.file.col_type'))}</th><th>${esc(window.t('system-wiki.file.col_source_file'))}</th><th>${esc(window.t('system-wiki.file.col_line'))}</th>`);

            // DB References section
            html += renderSection(window.t('system-wiki.file.sec_db_tables'), data.db_references, ref => `
                <tr>
                    <td><span class="ref-badge ${ref.reference_type}">${ref.reference_type}</span></td>
                    <td><a href="table.php?name=${encodeURIComponent(ref.table_name)}">${esc(ref.table_name)}</a></td>
                    <td class="line-ref">L${ref.line_number || ''}</td>
                </tr>
            `, `<th>${esc(window.t('system-wiki.file.col_operation'))}</th><th>${esc(window.t('system-wiki.file.col_table'))}</th><th>${esc(window.t('system-wiki.file.col_line'))}</th>`);

            // Session Variables section
            html += renderSection(window.t('system-wiki.file.sec_session_vars'), data.session_vars, sv => `
                <tr>
                    <td><span class="access-badge ${sv.access_type}">${sv.access_type}</span></td>
                    <td><code>$_SESSION['${esc(sv.variable_name)}']</code></td>
                    <td class="line-ref">L${sv.line_number || ''}</td>
                </tr>
            `, `<th>${esc(window.t('system-wiki.file.col_access'))}</th><th>${esc(window.t('system-wiki.file.col_variable'))}</th><th>${esc(window.t('system-wiki.file.col_line'))}</th>`);

            container.innerHTML = html;
        }

        function renderSection(title, items, rowFn, headerHtml) {
            const count = items.length;
            return `
                <div class="section">
                    <div class="section-header" onclick="this.nextElementSibling.classList.toggle('collapsed')">
                        ${title} <span class="section-count">${count}</span>
                    </div>
                    <div class="section-body${count === 0 ? ' collapsed' : ''}">
                        ${count === 0
                            ? '<div class="empty-section">' + esc(window.t('system-wiki.file.none_found')) + '</div>'
                            : `<table class="detail-table"><thead><tr>${headerHtml}</tr></thead><tbody>${items.map(rowFn).join('')}</tbody></table>`
                        }
                    </div>
                </div>
            `;
        }

        function esc(text) {
            if (!text) return '';
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }
    </script>
    <script src="../assets/js/mobile.js?v=101"></script>
</body>
</html>
