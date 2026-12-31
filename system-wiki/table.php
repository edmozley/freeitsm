<?php
/**
 * System Wiki - Single Table Reference Page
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

$current_page = 'tables';
$path_prefix = '../';

$translationNamespaces = ['common', 'system-wiki'];
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('wiki', t('system-wiki.table.page_title'))); ?></title>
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
        .breadcrumb span { margin: 0 6px; color: var(--text-faint, #ccc); }

        .table-header {
            background: var(--surface, #fff);
            border-radius: var(--radius-lg, 8px);
            padding: var(--space-6, 24px);
            margin-bottom: var(--space-5, 20px);
            box-shadow: 0 1px 4px var(--shadow, rgba(0,0,0,0.06));
        }
        .table-name {
            font-size: var(--font-size-4xl, 24px);
            font-weight: 600;
            font-family: monospace;
            color: var(--text, #333);
            margin-bottom: var(--space-2, 8px);
        }
        .table-meta { font-size: var(--font-size-md, 13px); color: var(--text-dim, #888); }

        .ref-group {
            background: var(--surface, #fff);
            border-radius: var(--radius-lg, 8px);
            margin-bottom: var(--space-3, 12px);
            box-shadow: 0 1px 4px var(--shadow, rgba(0,0,0,0.06));
            overflow: hidden;
        }
        .ref-group-header {
            padding: var(--space-3, 12px) 18px;
            font-size: var(--font-size-md, 13px);
            font-weight: 600;
            color: var(--text, #333);
            border-bottom: 1px solid var(--border-soft, #eee);
            display: flex;
            align-items: center;
            gap: var(--space-2, 8px);
        }
        .ref-badge {
            display: inline-block;
            padding: 2px var(--space-2, 8px);
            border-radius: 3px;
            font-size: var(--font-size-xs, 11px);
            font-weight: 600;
        }
        /* ref-badge colours are DATA (SQL-operation coded), left hardcoded */
        .ref-badge.SELECT { background: #e3f2fd; color: #1565c0; }
        .ref-badge.INSERT { background: #e8f5e9; color: #2e7d32; }
        .ref-badge.UPDATE { background: #fff3e0; color: #e65100; }
        .ref-badge.DELETE { background: #fce4ec; color: #c62828; }
        .ref-badge.JOIN { background: #f3e5f5; color: #7b1fa2; }
        .ref-badge.CREATE { background: #e0f2f1; color: #00695c; }

        .ref-table {
            width: 100%;
            border-collapse: collapse;
            font-size: var(--font-size-md, 13px);
        }
        .ref-table td {
            padding: 6px 18px;
            color: var(--text, #333);
            border-bottom: 1px solid var(--border-soft, #f5f5f5);
        }
        .ref-table tr:last-child td { border-bottom: none; }
        .ref-table a { color: var(--wiki-accent, #c62828); text-decoration: none; }
        .ref-table a:hover { text-decoration: underline; }
        .line-ref { color: var(--text-faint, #aaa); font-family: monospace; font-size: var(--font-size-sm, 12px); }
        .no-data { text-align: center; padding: 40px; color: var(--text-faint, #aaa); font-size: var(--font-size-lg, 14px); }

        /* Dark-mode overrides for pale washes that would glow */
        [data-theme-mode="dark"] .wiki-detail { background: var(--app-bg, #f5f7fa); }
    </style>
    <!-- Mobile layer LAST, after this page's own <style> block, or a rule at
         equal specificity loses on document order (Techniques §9).
         WARNING: includes/header.php emits a <style> INSIDE the BODY, which is
         later still (§24) - the hover-rail rules there need !important. -->
    <link rel="stylesheet" href="../assets/css/mobile.css?v=219">
</head>
<body data-mobile-module="wiki" data-mobile-page="wiki-table">
    <?php include 'includes/header.php'; ?>

    <div class="wiki-detail">
        <div class="detail-content" id="content">
            <div style="text-align:center;padding:60px;color:var(--text-faint,#aaa);"><?php echo htmlspecialchars(t('system-wiki.table.loading')); ?></div>
        </div>
    </div>

    <script>
        const API_BASE = '../api/wiki/';
        const tableName = new URLSearchParams(window.location.search).get('name');

        document.addEventListener('DOMContentLoaded', loadTableRefs);

        async function loadTableRefs() {
            if (!tableName) {
                document.getElementById('content').innerHTML = '<div class="no-data">' + esc(window.t('system-wiki.table.no_name')) + '</div>';
                return;
            }

            try {
                const res = await fetch(API_BASE + 'get_table_references.php?table=' + encodeURIComponent(tableName));
                const data = await res.json();

                if (!data.success) {
                    document.getElementById('content').innerHTML = '<div class="no-data">' + esc(window.t('system-wiki.table.error_prefix')) + esc(data.error) + '</div>';
                    return;
                }

                const container = document.getElementById('content');
                const refs = data.references;

                // Group by reference type
                const groups = {};
                for (const r of refs) {
                    if (!groups[r.reference_type]) groups[r.reference_type] = [];
                    groups[r.reference_type].push(r);
                }

                const uniqueFiles = new Set(refs.map(r => r.file_id)).size;

                let html = `
                    <div class="breadcrumb">
                        <a href="./">${esc(window.t('system-wiki.table.wiki'))}</a> <span>/</span>
                        <a href="tables.php">${esc(window.t('system-wiki.table.tables'))}</a> <span>/</span>
                        ${esc(tableName)}
                    </div>
                    <div class="table-header">
                        <div class="table-name">${esc(tableName)}</div>
                        <div class="table-meta">${esc(window.t('system-wiki.table.refs_across_files', { refs: refs.length, files: uniqueFiles }))}</div>
                    </div>
                `;

                const typeOrder = ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'JOIN', 'CREATE'];
                for (const type of typeOrder) {
                    if (!groups[type]) continue;
                    html += `
                        <div class="ref-group">
                            <div class="ref-group-header">
                                <span class="ref-badge ${type}">${type}</span>
                                ${groups[type].length} ${esc(window.t('system-wiki.table.references'))}
                            </div>
                            <table class="ref-table">
                                ${groups[type].map(r => `
                                    <tr>
                                        <td><a href="file.php?id=${r.file_id}">${esc(r.file_path)}</a></td>
                                        <td class="line-ref" style="width:60px;">L${r.line_number || ''}</td>
                                    </tr>
                                `).join('')}
                            </table>
                        </div>
                    `;
                }

                if (refs.length === 0) {
                    html += '<div class="no-data">' + esc(window.t('system-wiki.table.no_references')) + '</div>';
                }

                container.innerHTML = html;
            } catch (e) { console.error(e); }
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
