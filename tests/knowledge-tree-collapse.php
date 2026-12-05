<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * GH #464: folders fold in the Knowledge Tree layout. Runs the shipped tree renderer, the
 * fold helpers and selectFolder() with real CSS in Chrome - one toggle folds one folder and
 * never selects it, Collapse all leaves the top level, Expand all opens everything, a folder
 * chosen inside a folded branch unfolds it, and an article in a folded folder is out of the
 * page so a Shift-range can never sweep it up. No database or real article data.
 */
require __DIR__ . '/support/ticket-workspace-browser.php';

$root = dirname(__DIR__);
$source = file_get_contents($root . '/assets/js/knowledge.js');
if ($source === false) throw new RuntimeException('Cannot read the Knowledge script.');
$code = '';
foreach (['selectFolder', 'renderTreeLayout', 'kbSaveTreeCollapsed', 'kbRedrawTree', 'kbToggleTreeFolder',
          'kbTreeCollapseAll', 'kbTreeExpandAll', 'kbTreeExpandTo', 'kbVisibleArticleIds', 'folderChildren',
          'folderTotal', 'folderPath', 'renderBreadcrumb', 'escapeHtml', 'jsAttr'] as $name) {
    if (!preg_match('/^(?:async )?function ' . preg_quote($name, '/') . '\([^\n]*\).*?^\}/ms', $source, $match)) {
        throw new RuntimeException('Cannot find Knowledge function: ' . $name);
    }
    $code .= $match[0] . "\n";
}
// The folded set itself, as shipped - read from this browser's storage.
$from = strpos($source, 'const KB_TREE_COLLAPSED_KEY');
$to = $from === false ? false : strpos($source, '})());', $from);
if ($from === false || $to === false) throw new RuntimeException('Cannot find the folded-folder set.');
$code .= substr($source, $from, $to + 6 - $from) . "\n";

$html = '<!doctype html><html><head><meta charset="utf-8"><style>'
    . file_get_contents($root . '/assets/css/knowledge.css')
    . '</style></head><body><div class="knowledge-container">'
    . '<aside class="knowledge-sidebar"><input id="articleSearch"><div id="kbFolderTree">'
    . '<div class="kb-folder" data-folder=""></div><div class="kb-folder" data-folder="3"></div></div></aside>'
    . '<main class="knowledge-main"><div id="articleListView" style="display:block">'
    . '<nav id="kbBreadcrumb" class="kb-breadcrumb"></nav><div id="articleList" class="article-list kb-layout-tree"></div></div>'
    . '<div id="articleDetailView" style="display:none"></div></main></div><pre id="result">RUNNING</pre><script>' . <<<'JS'
try { localStorage.removeItem('knowledge_tree_collapsed'); } catch (e) {}
window.t = (key, p) => key + (p && p.name ? ':' + p.name : '');
let activeFolder = '', kbLayout = 'tree', kbArticlesLoaded = true, isRecycleBinView = false, kbListNeedsReload = false;
let activeTagFilters = [], selections = 0, kbStartActive = false, kbQueryActive = false, kbSearchTerms = [];   // GH #477, #480
const kbSelectBox = () => '', kbRenderSelection = () => { selections++; }, syncArticleUrl = () => {};
const showView = () => {}, renderFolderTree = () => {}, loadFolders = () => {}, loadArticles = () => {};
// ZZ A (1) holds ZZ A1 (2), which holds ZZ A1x (3). ZZ B (4) is empty.
let kbFolders = [
    {id: 1, parent_id: null, name: 'ZZ A', article_count: 1, inherits: 1},
    {id: 2, parent_id: 1, name: 'ZZ A1', article_count: 1, inherits: 1},
    {id: 3, parent_id: 2, name: 'ZZ A1x', article_count: 1, inherits: 1},
    {id: 4, parent_id: null, name: 'ZZ B', article_count: 0, inherits: 1},
];
let articles = [
    {id: 11, folder_id: 1, title: 'ZZ in A', inherit_permissions: 1},
    {id: 12, folder_id: 2, title: 'ZZ in A1', inherit_permissions: 1},
    {id: 13, folder_id: 3, title: 'ZZ in A1x', inherit_permissions: 1},
    {id: 14, folder_id: null, title: 'ZZ unfiled', inherit_permissions: 1},
];
JS
    . $code . <<<'JS'
const checks = [], check = (label, pass, detail) => checks.push({label, pass: !!pass, detail});
const list = () => document.getElementById('articleList');
const rows = sel => Array.from(list().querySelectorAll(sel)).map(r => r.dataset.folder || r.dataset.article);
const draw = () => { list().innerHTML = renderTreeLayout(); };
try {
    draw();
    check('everything starts open, as the tree always has', rows('.kb-tree-folder').join() === '1,2,3,4' && rows('.kb-tree-article').join() === '13,12,11,14', rows('.kb-tree-folder') + ' / ' + rows('.kb-tree-article'));
    check('Collapse all and Expand all sit above the tree, as buttons', list().querySelectorAll('.kb-tree-tools button[data-tree-tool]').length === 2);
    const toggleA = list().querySelector('[data-tree-toggle="1"]');
    check('a folder with something inside has a toggle, open', toggleA && toggleA.tagName === 'BUTTON' && toggleA.getAttribute('aria-expanded') === 'true');
    check('an empty folder has none, but keeps the gap', !list().querySelector('[data-tree-toggle="4"]') && list().querySelector('[data-folder="4"] .kb-tree-toggle-gap'));
    check('the toggle says what it does to which folder', toggleA.getAttribute('aria-label') === 'knowledge.tree.collapse:ZZ A');

    toggleA.click();
    check('folding a folder hides its subfolders and articles', rows('.kb-tree-folder').join() === '1,4' && rows('.kb-tree-article').join() === '14', rows('.kb-tree-folder') + ' / ' + rows('.kb-tree-article'));
    check('folding never selects the folder', activeFolder === '', activeFolder);
    const again = list().querySelector('[data-tree-toggle="1"]');
    check('the toggle now says folded, and keeps the keyboard focus', again.getAttribute('aria-expanded') === 'false' && document.activeElement === again);
    check('the folded article is out of the page, so no range can select it', !kbVisibleArticleIds().includes(11) && !kbVisibleArticleIds().includes(13), kbVisibleArticleIds());
    check('the fold is remembered in this browser', JSON.parse(localStorage.getItem('knowledge_tree_collapsed')).includes('1'));

    kbTreeExpandAll();
    check('Expand all opens every branch', rows('.kb-tree-folder').join() === '1,2,3,4');
    check('Expand all keeps the focus on itself', document.activeElement && document.activeElement.dataset.treeTool === 'expand');
    kbTreeCollapseAll();
    check('Collapse all leaves the top-level folders and the unfiled articles', rows('.kb-tree-folder').join() === '1,4' && rows('.kb-tree-article').join() === '14', rows('.kb-tree-folder') + ' / ' + rows('.kb-tree-article'));

    // A folder chosen in the sidebar, deep inside a folded branch, is unfolded to and highlighted.
    selectFolder('3', true);
    const deep = list().querySelector('.kb-tree-folder[data-folder="3"]');
    check('choosing a folder inside a folded branch unfolds the folders above it', deep && rows('.kb-tree-folder').join() === '1,2,3,4', rows('.kb-tree-folder'));
    check('...and highlights it', deep && deep.classList.contains('active'));
    check('...the folder itself stays as it was (folded)', list().querySelector('[data-tree-toggle="3"]').getAttribute('aria-expanded') === 'false');

    // A search or tag filter: the tree draws the filtered rows, and the buttons keep them.
    articles = articles.filter(a => a.id === 12);
    kbTreeExpandAll();
    check('Expand all within a search shows only what the search found', rows('.kb-tree-article').join() === '12', rows('.kb-tree-article'));
} catch (error) {
    check('Knowledge tree folding executes: ' + error.message, false);
}
document.getElementById('result').textContent = JSON.stringify(checks);
</script></body></html>
JS;

exit(ticketWorkspaceBrowser(['index.html' => $html]));
