<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Selecting inside the whole tree keeps its position; the sidebar reveals hidden folders at the top.
 * Runs the shipped navigation, loaders and renderers with real CSS in Chrome.
 * Only API responses are held back, so the browser lays out the loading state.
 * No database, settings or real article data are used.
 */
require __DIR__ . '/support/ticket-workspace-browser.php';

$root = dirname(__DIR__);
$source = file_get_contents($root . '/assets/js/knowledge.js');
if ($source === false) throw new RuntimeException('Cannot read the Knowledge script.');
$code = '';
foreach (['selectFolder', 'loadArticles', 'loadFolders', 'renderArticleList', 'renderTreeLayout',
          'renderFolderTree', 'folderChildren', 'folderTotal', 'renderFolderPicker', 'renderBreadcrumb',
          'folderPath', 'syncArticleUrl', 'showView', 'escapeHtml', 'jsAttr',
          'kbTreeExpandTo', 'kbRedrawTree', 'kbSaveTreeCollapsed', 'kbHighlightSidebarFolder'] as $name) {
    if (!preg_match('/^(?:async )?function ' . preg_quote($name, '/') . '\([^\n]*\).*?^\}/ms', $source, $match)) {
        throw new RuntimeException('Cannot find Knowledge function: ' . $name);
    }
    $code .= $match[0] . "\n";
}

$html = '<!doctype html><html><head><meta charset="utf-8"><style>'
    . file_get_contents($root . '/assets/css/knowledge.css')
    . '</style></head><body><div class="knowledge-container">'
    . '<aside class="knowledge-sidebar"><input id="articleSearch"><div id="kbFolderTree"></div></aside>'
    . '<main class="knowledge-main"><div id="articleListView" style="display:block">'
    . '<nav id="kbBreadcrumb" class="kb-breadcrumb"></nav><div id="articleCount"></div><div id="articleList"></div></div>'
    . '<div id="articleDetailView" style="display:none"></div><div id="articleEditorView" style="display:none"></div>'
    . '</main></div><pre id="result">RUNNING</pre><script>' . <<<'JS'
window.t = key => key;
const API_BASE = '/zz-api/';
let activeFolder = '1', kbLayout = 'tree', kbArticlesLoaded = true, kbFoldersSettled = true;
let kbCanManagePerms = false, kbRootArticleCount = 1, isRecycleBinView = false;
let currentArticle = null, articleEditor = null, kbListNeedsReload = false, activeTagFilters = [], kbQueryActive = false, kbSearchTerms = [], kbStartActive = false;   // GH #477, #480
const kbEditorIsFullScreen = () => false, kbSelectBox = () => '', kbRenderSelection = () => {};
const kbTreeCollapsed = new Set();   // GH #464: every folder open, as the tree starts
const fixtureFolders = Array.from({length: 80}, (_, i) => ({
    id: i + 1, parent_id: null, name: 'ZZ Folder ' + (i + 1), article_count: 1, inherits: 1
}));
const fixtureArticles = fixtureFolders.map(f => ({id: f.id, folder_id: f.id, title: 'ZZ Article ' + f.id, inherit_permissions: 1}));
fixtureArticles.push({id: 81, folder_id: null, title: 'ZZ Root article', inherit_permissions: 1});
let kbFolders = fixtureFolders, articles = fixtureArticles;
const pending = [], requests = [];
window.fetch = url => new Promise(resolve => { requests.push(url); pending.push({url, resolve}); });
const frames = () => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
async function finishRequests() {
    for (const request of pending.splice(0)) {
        const data = request.url.includes('folders.php')
            ? {success: true, folders: fixtureFolders, root_count: 1, can_manage: false}
            : {success: true, articles: fixtureArticles};
        request.resolve({json: async () => data});
    }
    await frames();
}
JS
    . $code . <<<'JS'
const checks = [], check = (label, pass, detail) => checks.push({label, pass: !!pass, detail});
(async () => {
    try {
        renderFolderTree(kbRootArticleCount);
        renderArticleList();
        const main = document.querySelector('.knowledge-main');
        const sidebar = document.querySelector('.knowledge-sidebar');
        for (const [label, selector, id, reveal, scroll] of [
            ['main tree', '#articleList [data-folder="60"]', '60', false, 1200],
            ['sidebar below', '#kbFolderTree [data-folder="60"] .kb-folder-name', '60', true, 1200],
            ['sidebar above', '#kbFolderTree [data-folder="35"] .kb-folder-name', '35', true, 3000]
        ]) {
            main.scrollTop = scroll;
            sidebar.scrollTop = 800;
            const target = document.querySelector(selector);
            target.scrollIntoView({block: 'center'});
            await frames();
            const before = main.scrollTop, sidebarBefore = sidebar.scrollTop;
            check(label + ': fixture is scrollable', before > 500 && sidebarBefore > 300);
            const folderVisible = () => {
                const folder = document.querySelector('#articleList [data-folder="' + id + '"]');
                if (!folder) return false;
                const row = folder.getBoundingClientRect(), pane = main.getBoundingClientRect();
                return row.top >= pane.top && row.bottom <= pane.bottom;
            };
            if (reveal) check('sidebar target starts outside the main viewport', !folderVisible());
            target.click();
            await frames();
            check(label + ': selection ' + (reveal ? 'reveals the folder' : 'keeps scroll') + ' while requests are pending',
                reveal ? folderVisible() : Math.abs(main.scrollTop - before) <= 1, {before, after: main.scrollTop});
            await finishRequests();
            check(label + ': selection ' + (reveal ? 'reveals the folder' : 'keeps scroll') + ' after responses',
                reveal ? folderVisible() : Math.abs(main.scrollTop - before) <= 1, {before, after: main.scrollTop});
            check(label + ': sidebar stays at its position', Math.abs(sidebar.scrollTop - sidebarBefore) <= 1);
            check(label + ': both folder highlights and URL follow selection',
                document.querySelector('#articleList .kb-tree-folder.active').dataset.folder === id
                && document.querySelector('#kbFolderTree .kb-folder.active').dataset.folder === id
                && new URL(location.href).searchParams.get('folder') === id);
            check(label + ': breadcrumb and all articles remain',
                document.getElementById('kbBreadcrumb').textContent.includes('ZZ Folder ' + id)
                && document.querySelectorAll('#articleList [data-article]').length === fixtureArticles.length);
            if (reveal) {
                const row = document.querySelector('#articleList [data-folder="' + id + '"]');
                const offset = row.getBoundingClientRect().top - main.getBoundingClientRect().top;
                check(label + ': hidden folder is aligned to the top', Math.abs(offset) <= 1, offset);
                row.scrollIntoView({block: 'center'});
                await frames();
                const visiblePosition = main.scrollTop;
                target.click();
                await frames();
                check(label + ': already visible folder does not move the pane', Math.abs(main.scrollTop - visiblePosition) <= 1);
            }
        }
        check('root article count is retained', document.querySelector('#kbFolderTree [data-folder=""] .kb-folder-count').textContent === '81');
        const reload = loadArticles('ZZ', [7]);
        const query = new URL(requests[requests.length - 1], location.href).searchParams;
        check('search and tags still fetch across the whole tree', query.get('search') === 'ZZ' && query.get('tags') === '7' && !query.has('folder'));
        // TRAP: loadArticles() can ask for more once its first answer arrives (folders, counts), so answer
        // rounds until it settles - a single round left `await reload` waiting for ever and the run hung.
        let reloaded = false;
        reload.then(() => { reloaded = true; }, () => { reloaded = true; });
        for (let round = 0; round < 20 && !reloaded; round++) await finishRequests();
        check('the search reload settles', reloaded);
        for (const reason of ['not loaded', 'recycle bin rows']) {
            kbArticlesLoaded = reason !== 'not loaded';
            kbListNeedsReload = reason === 'recycle bin rows';
            const before = requests.length;
            selectFolder('70');
            check(reason + ': folder selection still fetches articles', requests.slice(before).some(url => url.includes('knowledge_articles.php')));
            await finishRequests();
        }
    } catch (error) {
        check('Knowledge tree executes: ' + error.message, false);
    }
    document.getElementById('result').textContent = JSON.stringify(checks);
})();
</script></body></html>
JS;

exit(ticketWorkspaceBrowser(['index.html' => $html]));
