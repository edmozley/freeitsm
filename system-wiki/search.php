<?php
/**
 * System Wiki - Search Results Page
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

$current_page = 'search';
$path_prefix = '../';

$translationNamespaces = ['common', 'system-wiki'];
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('wiki', t('system-wiki.search.page_title'))); ?></title>
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <link rel="stylesheet" href="../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=99">
    <style>
        body { --accent: var(--wiki-accent, #c62828); }

        .wiki-search {
            height: calc(100vh - 48px);
            overflow-y: auto;
            background: #f5f7fa;
        }
        .search-content {
            max-width: 1000px;
            margin: 0 auto;
            padding: var(--space-6, 24px) var(--space-5, 20px);
        }
        .search-bar {
            display: flex;
            gap: var(--space-2, 8px);
            margin-bottom: var(--space-6, 24px);
        }
        .search-bar input {
            flex: 1;
            padding: 10px var(--space-4, 16px);
            border: 2px solid var(--border, #ddd);
            border-radius: var(--radius-md, 6px);
            font-size: var(--font-size-xl, 16px);
            background: var(--surface, #fff);
            color: var(--text, #333);
        }
        .search-bar input:focus { outline: none; border-color: var(--wiki-accent, #c62828); }
        .search-bar button {
            padding: 10px var(--space-6, 24px);
            background: var(--wiki-accent, #c62828);
            color: var(--wiki-on-accent, #fff);
            border: none;
            border-radius: var(--radius-md, 6px);
            cursor: pointer;
            font-size: var(--font-size-xl, 16px);
            font-weight: 500;
        }
        .search-bar button:hover { background: var(--wiki-accent-hover, #b71c1c); }

        .tabs {
            display: flex;
            gap: 0;
            border-bottom: 2px solid var(--border-soft, #eee);
            margin-bottom: var(--space-4, 16px);
        }
        .tab {
            padding: 10px var(--space-5, 20px);
            font-size: var(--font-size-lg, 14px);
            font-weight: 500;
            color: var(--text-dim, #888);
            cursor: pointer;
            border-bottom: 2px solid transparent;
            margin-bottom: -2px;
            transition: all 0.15s;
        }
        .tab:hover { color: var(--text-muted, #555); }
        .tab.active { color: var(--wiki-accent, #c62828); border-bottom-color: var(--wiki-accent, #c62828); }
        .tab-count {
            background: var(--surface-hover, #f0f0f0);
            padding: 1px 7px;
            border-radius: var(--radius-xl, 10px);
            font-size: var(--font-size-xs, 11px);
            margin-left: 6px;
            color: var(--text-dim, #888);
        }

        .result-item {
            background: var(--surface, #fff);
            border-radius: var(--radius-md, 6px);
            padding: 14px 18px;
            margin-bottom: var(--space-2, 8px);
            box-shadow: 0 1px 3px var(--shadow, rgba(0,0,0,0.04));
        }
        .result-item a {
            color: var(--wiki-accent, #c62828);
            text-decoration: none;
            font-weight: 500;
            font-size: var(--font-size-lg, 14px);
        }
        .result-item a:hover { text-decoration: underline; }
        .result-meta {
            font-size: var(--font-size-sm, 12px);
            color: var(--text-dim, #888);
            margin-top: var(--space-1, 4px);
        }
        .result-desc {
            font-size: var(--font-size-md, 13px);
            color: var(--text-muted, #666);
            margin-top: var(--space-1, 4px);
        }
        .type-badge {
            display: inline-block;
            padding: 1px 6px;
            border-radius: 3px;
            font-size: var(--font-size-xs, 11px);
            font-weight: 600;
        }
        /* type-badge colours are DATA (language-coded), left hardcoded */
        .type-badge.php { background: #e8eaf6; color: #3f51b5; }
        .type-badge.js { background: #fff8e1; color: #f57f17; }
        .no-results { text-align: center; padding: 40px; color: var(--text-faint, #aaa); font-size: var(--font-size-lg, 14px); }
        .tab-panel { display: none; }
        .tab-panel.active { display: block; }

        /* Dark-mode overrides for pale washes that would glow */
        [data-theme-mode="dark"] .wiki-search { background: var(--app-bg, #f5f7fa); }
    </style>
    <!-- Mobile layer LAST, after this page's own <style> block, or a rule at
         equal specificity loses on document order (Techniques §9).
         WARNING: includes/header.php emits a <style> INSIDE the BODY, which is
         later still (§24) - the hover-rail rules there need !important. -->
    <link rel="stylesheet" href="../assets/css/mobile.css?v=217">
</head>
<body data-mobile-module="wiki" data-mobile-page="wiki-search">
    <?php include 'includes/header.php'; ?>

    <div class="wiki-search">
        <div class="search-content">
            <div class="search-bar">
                <input type="text" id="searchInput" placeholder="<?php echo htmlspecialchars(t('system-wiki.search.search_placeholder')); ?>" autofocus>
                <button onclick="doSearch()"><?php echo htmlspecialchars(t('system-wiki.search.search_btn')); ?></button>
            </div>

            <div class="tabs" id="tabs" style="display:none;">
                <div class="tab active" onclick="switchTab('files', this)"><?php echo htmlspecialchars(t('system-wiki.search.tab_files')); ?> <span class="tab-count" id="filesCount">0</span></div>
                <div class="tab" onclick="switchTab('functions', this)"><?php echo htmlspecialchars(t('system-wiki.search.tab_functions')); ?> <span class="tab-count" id="functionsCount">0</span></div>
                <div class="tab" onclick="switchTab('tables', this)"><?php echo htmlspecialchars(t('system-wiki.search.tab_tables')); ?> <span class="tab-count" id="tablesCount">0</span></div>
            </div>

            <div class="tab-panel active" id="filesPanel"></div>
            <div class="tab-panel" id="functionsPanel"></div>
            <div class="tab-panel" id="tablesPanel"></div>
        </div>
    </div>

    <script>
        const API_BASE = '../api/wiki/';
        const input = document.getElementById('searchInput');

        // Pre-fill from URL
        const urlQ = new URLSearchParams(window.location.search).get('q');
        if (urlQ) {
            input.value = urlQ;
            doSearch();
        }

        input.addEventListener('keydown', e => { if (e.key === 'Enter') doSearch(); });

        async function doSearch() {
            const q = input.value.trim();
            if (q.length < 2) return;

            // Update URL
            history.replaceState(null, '', 'search.php?q=' + encodeURIComponent(q));

            try {
                const res = await fetch(API_BASE + 'search.php?q=' + encodeURIComponent(q));
                const data = await res.json();

                if (!data.success) return;

                const r = data.results;
                document.getElementById('tabs').style.display = 'flex';

                document.getElementById('filesCount').textContent = r.files.length;
                document.getElementById('functionsCount').textContent = r.functions.length;
                document.getElementById('tablesCount').textContent = r.tables.length;

                // Render files
                document.getElementById('filesPanel').innerHTML = r.files.length === 0
                    ? '<div class="no-results">' + esc(window.t('system-wiki.search.no_files')) + '</div>'
                    : r.files.map(f => `
                        <div class="result-item">
                            <span class="type-badge ${f.file_type.toLowerCase()}">${f.file_type}</span>
                            <a href="file.php?id=${f.id}">${esc(f.file_path)}</a>
                            <div class="result-meta">${f.line_count} ${esc(window.t('system-wiki.search.lines'))} &middot; ${esc(f.folder_path || window.t('system-wiki.search.root'))}</div>
                            ${f.description ? `<div class="result-desc">${esc(f.description)}</div>` : ''}
                        </div>
                    `).join('');

                // Render functions
                document.getElementById('functionsPanel').innerHTML = r.functions.length === 0
                    ? '<div class="no-results">' + esc(window.t('system-wiki.search.no_functions')) + '</div>'
                    : r.functions.map(fn => `
                        <div class="result-item">
                            <a href="function.php?id=${fn.id}">${esc(fn.function_name)}()</a>
                            <div class="result-meta">${esc(window.t('system-wiki.search.in'))} <a href="file.php?id=${fn.file_id}" style="color:var(--text-dim,#888);">${esc(fn.file_path)}</a> &middot; ${esc(window.t('system-wiki.search.line'))} ${fn.line_number}</div>
                            ${fn.description ? `<div class="result-desc">${esc(fn.description)}</div>` : ''}
                        </div>
                    `).join('');

                // Render tables
                document.getElementById('tablesPanel').innerHTML = r.tables.length === 0
                    ? '<div class="no-results">' + esc(window.t('system-wiki.search.no_tables')) + '</div>'
                    : r.tables.map(t => `
                        <div class="result-item">
                            <a href="table.php?name=${encodeURIComponent(t.table_name)}">${esc(t.table_name)}</a>
                            <div class="result-meta">${esc(window.t('system-wiki.search.refs_across_files', { refs: t.reference_count, files: t.file_count }))}</div>
                        </div>
                    `).join('');

                // Auto-switch to first tab with results
                if (r.files.length > 0) switchTab('files');
                else if (r.functions.length > 0) switchTab('functions');
                else if (r.tables.length > 0) switchTab('tables');

            } catch (e) { console.error(e); }
        }

        function switchTab(name, el) {
            document.querySelectorAll('.tab').forEach(t => t.classList.remove('active'));
            document.querySelectorAll('.tab-panel').forEach(p => p.classList.remove('active'));

            if (el) el.classList.add('active');
            else document.querySelector(`.tab:nth-child(${name === 'files' ? 1 : name === 'functions' ? 2 : 3})`).classList.add('active');

            document.getElementById(name + 'Panel').classList.add('active');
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
