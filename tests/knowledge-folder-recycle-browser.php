<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/** Restore refreshes the folder tree without painting live articles over the recycle bin. */
require __DIR__ . '/support/ticket-workspace-browser.php';
$source = file_get_contents(dirname(__DIR__) . '/assets/js/knowledge.js');
$code = '';
foreach (['restoreArticle', 'folderAction', 'loadFolders'] as $name) {
    if (!preg_match('/^async function ' . $name . '\([^\n]*\).*?^\}/ms', $source, $match)) throw new RuntimeException($name);
    $code .= $match[0] . "\n";
}
$html = '<!doctype html><meta charset="utf-8"><div id="kbFolderTree"></div>'
    . '<input id="articleSearch" value="ZZ search"><div id="articleList">ZZ recycle bin</div><pre id="result">RUNNING</pre><script>'
    . <<<'JS'
window.t = key => key;
const API_BASE = '../api/knowledge/';
let kbFolders = [{id: 7, parent_id: 3}], kbFoldersSettled = true, kbRootArticleCount = 0;
let currentArticle = null, kbCanManagePerms = false, activeFolder = '7', activeTagFilters = [4], isRecycleBinView = false;
const articles = [], requests = [], refreshes = [], notifications = [];
let responseMode = 'success';
const showToast = (key, kind) => notifications.push(kind);
const renderArticleList = () => { document.getElementById('articleList').textContent = 'ZZ live articles'; };
const renderFolderTree = () => { document.getElementById('kbFolderTree').textContent = kbFolders.map(f => f.id).join(','); };
const renderFolderPicker = () => {};
const loadTags = () => refreshes.push('tags');
const loadArticles = (search, tags) => refreshes.push({folder: activeFolder, search, tags});
const syncArticleUrl = () => refreshes.push({urlFolder: activeFolder});
const loadRecycleBin = async () => {
    refreshes.push('bin');
    if (document.getElementById('articleList').textContent !== 'ZZ recycle bin') throw new Error('Live articles replaced the bin');
};
// All requests remain in the fixture; the real mutation and loader functions run below.
window.fetch = async (url, options) => {
    requests.push({url, options});
    return {json: async () => options
        ? {success: responseMode === 'success', error: 'ZZ rejected'}
        : {success: true, folders: [{id: 3, parent_id: null}], root_count: 0}};
};
JS
    . $code . <<<'JS'
const checks = [], check = (label, pass) => checks.push({label, pass: !!pass});
(async () => {
    try {
        await folderAction({action: 'delete', id: 7}, 'deleted');
        check('deleting the selected folder selects its parent and updates the URL',
            activeFolder === '3' && refreshes.some(r => r.urlFolder === '3'));
        check('parent articles reload with existing search and tags',
            refreshes.some(r => r.folder === '3' && r.search === 'ZZ search' && r.tags[0] === 4));
        kbFolders = [{id: 3, parent_id: null}];
        await folderAction({action: 'delete', id: 3}, 'deleted');
        check('deleting a selected top-level folder returns to the root', activeFolder === '');
        activeFolder = '9';
        responseMode = 'denied';
        const before = refreshes.length;
        await folderAction({action: 'delete', id: 9}, 'deleted');
        check('a refused deletion leaves folder selection and results intact', activeFolder === '9' && refreshes.length === before);
        responseMode = 'success';
        isRecycleBinView = true;
        document.getElementById('articleList').textContent = 'ZZ recycle bin';
        await restoreArticle(11);
        check('restore refreshes the visible folder tree', document.getElementById('kbFolderTree').textContent === '3');
        check('restore refreshes tags and bin without rendering live articles', refreshes.includes('tags') && refreshes.includes('bin') && document.getElementById('articleList').textContent === 'ZZ recycle bin');
        check('restore still posts the original article ID', requests.some(r => r.url === API_BASE + 'knowledge_archive.php' && JSON.parse(r.options.body).id === 11));
    } catch (e) { check(e.message, false); }
    document.getElementById('result').textContent = JSON.stringify(checks);
})();
</script>
JS;
exit(ticketWorkspaceBrowser(['index.html' => $html]));
