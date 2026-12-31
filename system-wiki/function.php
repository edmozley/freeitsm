<?php
/**
 * System Wiki - Function Detail Page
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
    <title><?php echo htmlspecialchars(pageTitle('wiki', t('system-wiki.function.page_title'))); ?></title>
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <link rel="stylesheet" href="../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=99">
    <style>
        /* Pin the generic accent to the System Wiki red for this page */
        body { --accent: var(--wiki-accent, #c62828); }

        .wiki-detail {
            height: calc(100vh - 48px);
            overflow-y: auto;
            background: var(--app-bg, #f5f7fa);
        }
        .detail-content {
            max-width: 900px;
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

        .func-header {
            background: var(--surface, #fff);
            border-radius: var(--radius-lg, 8px);
            padding: var(--space-6, 24px);
            margin-bottom: var(--space-5, 20px);
            box-shadow: 0 1px 4px var(--shadow, rgba(0,0,0,0.06));
        }
        .func-name {
            font-size: var(--font-size-4xl, 24px);
            font-weight: 600;
            font-family: monospace;
            color: var(--text, #333);
            margin-bottom: var(--space-3, 12px);
        }
        .func-meta {
            display: flex;
            gap: var(--space-5, 20px);
            flex-wrap: wrap;
            margin-bottom: var(--space-3, 12px);
            font-size: var(--font-size-md, 13px);
            color: var(--text-muted, #666);
        }
        .func-meta a { color: var(--wiki-accent, #c62828); text-decoration: none; }
        .func-meta a:hover { text-decoration: underline; }
        .func-params {
            padding: 10px var(--space-4, 16px);
            background: var(--surface-3, #f5f7fa);
            border-radius: var(--radius-sm, 4px);
            font-family: monospace;
            font-size: var(--font-size-md, 13px);
            color: var(--text-muted, #555);
        }
        .func-desc {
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
        }
        .section-count {
            background: var(--surface-hover, #f0f0f0);
            padding: 1px var(--space-2, 8px);
            border-radius: var(--radius-xl, 10px);
            font-size: var(--font-size-xs, 11px);
            color: var(--text-dim, #888);
        }
        .caller-table {
            width: 100%;
            border-collapse: collapse;
            font-size: var(--font-size-md, 13px);
        }
        .caller-table th {
            text-align: left;
            padding: var(--space-2, 8px) var(--space-4, 16px);
            background: var(--surface-2, #f9f9f9);
            color: var(--text-muted, #666);
            font-weight: 600;
        }
        .caller-table td {
            padding: 7px var(--space-4, 16px);
            border-bottom: 1px solid var(--border-soft, #f5f5f5);
        }
        .caller-table a { color: var(--wiki-accent, #c62828); text-decoration: none; }
        .caller-table a:hover { text-decoration: underline; }
        .line-ref { color: var(--text-faint, #aaa); font-family: monospace; font-size: var(--font-size-sm, 12px); }
        .empty-section { padding: var(--space-5, 20px); color: var(--text-faint, #aaa); font-size: var(--font-size-md, 13px); font-style: italic; }
        /* Visibility / static badge — a type-coded chip (data): same colours in both modes */
        .visibility-badge {
            display: inline-block;
            padding: 1px 6px;
            border-radius: 3px;
            font-size: var(--font-size-xs, 11px);
            font-weight: 600;
            background: #e8eaf6;
            color: #3f51b5;
        }

        /* Dark-mode overrides for the few colours that stay hardcoded */
        [data-theme-mode="dark"] .breadcrumb span { color: #555b66; }
    </style>
    <!-- Mobile layer LAST, after this page's own <style> block, or a rule at
         equal specificity loses on document order (Techniques §9).
         WARNING: includes/header.php emits a <style> INSIDE the BODY, which is
         later still (§24) - the hover-rail rules there need !important. -->
    <link rel="stylesheet" href="../assets/css/mobile.css?v=219">
</head>
<body data-mobile-module="wiki" data-mobile-page="wiki-function">
    <?php include 'includes/header.php'; ?>

    <div class="wiki-detail">
        <div class="detail-content" id="content">
            <div style="text-align:center;padding:60px;color:var(--text-faint,#aaa);"><?php echo htmlspecialchars(t('system-wiki.function.loading')); ?></div>
        </div>
    </div>

    <script>
        const API_BASE = '../api/wiki/';
        const funcId = new URLSearchParams(window.location.search).get('id');

        document.addEventListener('DOMContentLoaded', loadFunctionDetail);

        async function loadFunctionDetail() {
            if (!funcId) {
                document.getElementById('content').innerHTML = '<div style="text-align:center;padding:60px;color:var(--text-dim,#888);">' + esc(window.t('system-wiki.function.no_id')) + '</div>';
                return;
            }

            try {
                const res = await fetch(API_BASE + 'get_function_detail.php?id=' + funcId);
                const data = await res.json();

                if (!data.success) {
                    document.getElementById('content').innerHTML = '<div style="text-align:center;padding:60px;color:var(--wiki-accent,#c62828);">' + esc(window.t('system-wiki.function.error_prefix')) + esc(data.error) + '</div>';
                    return;
                }

                const fn = data.function;
                const container = document.getElementById('content');

                let visHtml = '';
                if (fn.visibility) visHtml += `<span class="visibility-badge">${esc(fn.visibility)}</span> `;
                if (fn.is_static == 1) visHtml += `<span class="visibility-badge">${esc(window.t('system-wiki.function.static'))}</span> `;

                let html = `
                    <div class="breadcrumb">
                        <a href="./">${esc(window.t('system-wiki.function.wiki'))}</a> <span>/</span>
                        <a href="file.php?id=${fn.file_id}">${esc(fn.file_name)}</a> <span>/</span>
                        ${esc(fn.function_name)}()
                    </div>
                    <div class="func-header">
                        <div class="func-name">${visHtml}function ${esc(fn.function_name)}(${esc(fn.parameters || '')})</div>
                        <div class="func-meta">
                            <div>${esc(window.t('system-wiki.function.defined_in'))} <a href="file.php?id=${fn.file_id}">${esc(fn.file_path)}</a></div>
                            <div>${esc(window.t('system-wiki.function.line'))} <strong>${fn.line_number}</strong></div>
                        </div>
                        ${fn.parameters ? `<div class="func-params">${esc(window.t('system-wiki.function.parameters'))} ${esc(fn.parameters)}</div>` : ''}
                        ${fn.description ? `<div class="func-desc">${esc(fn.description)}</div>` : ''}
                    </div>

                    <div class="section">
                        <div class="section-header">${esc(window.t('system-wiki.function.called_by'))} <span class="section-count">${data.callers.length}</span></div>
                        ${data.callers.length === 0
                            ? '<div class="empty-section">' + esc(window.t('system-wiki.function.no_callers')) + '</div>'
                            : `<table class="caller-table">
                                <thead><tr><th>${esc(window.t('system-wiki.function.col_file'))}</th><th>${esc(window.t('system-wiki.function.col_line'))}</th></tr></thead>
                                <tbody>${data.callers.map(c => `
                                    <tr>
                                        <td><a href="file.php?id=${c.file_id}">${esc(c.file_path)}</a></td>
                                        <td class="line-ref">L${c.line_number || ''}</td>
                                    </tr>
                                `).join('')}</tbody>
                            </table>`
                        }
                    </div>
                `;

                container.innerHTML = html;
            } catch (e) {
                console.error(e);
            }
        }

        function esc(text) {
            if (!text) return '';
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }
    </script>
    <script src="../assets/js/mobile.js?v=103"></script>
</body>
</html>
