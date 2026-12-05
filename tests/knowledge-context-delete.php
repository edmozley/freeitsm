<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Exercise the shipped row handlers and delete flow in a real browser, including
 * quoted titles, cancellation and a different previously opened article. Only
 * the API responses are fixtures; no database, workflows or settings are touched.
 * Run: php tests/knowledge-context-delete.php (PHP and Chrome/Edge only).
 */
require __DIR__ . '/support/ticket-workspace-browser.php';

$source = file_get_contents(dirname(__DIR__) . '/assets/js/knowledge.js');
$code = '';
foreach (['renderArticleList', 'renderDetailsLayout', 'renderTreeLayout', 'renderFolderRows', 'folderChildren', 'folderTotal',
          'kbContextMenu', 'closeContextMenu', 'kbRowIsShortcut', 'kbSelectBox',
          'kbRenderSelection', 'renderBulkBar', 'kbRenderBulkFolders', 'escapeHtml', 'jsAttr'] as $name) {
    if (!preg_match('/^function ' . preg_quote($name, '/') . '\([^\n]*\).*?^\}/ms', $source, $match)) {
        throw new RuntimeException('Cannot find Knowledge function: ' . $name);
    }
    $code .= $match[0] . "\n";
}
preg_match_all('/^async function delete(?:Current)?Article\([^\n]*\).*?^\}/ms', $source, $deletes);
$code .= implode("\n", $deletes[0]);

$html = '<!doctype html><html><head><meta charset="utf-8"></head><body>'
    . '<input id="articleSearch" value="ZZ quoted"><div id="articleCount"></div>'
    . '<div id="articleList"></div><div id="kbBulkBar"><span id="kbBulkCount"></span></div>'
    . '<pre id="result">RUNNING</pre><script>' . <<<'JS'
window.t = (key, values) => key + (values ? JSON.stringify(values) : '');
const API_BASE = '../api/knowledge/';
let activeFolder = '7', kbLayout = 'list', kbArticlesLoaded = true, kbCanManagePerms = false;
let kbDetailsSort = {col: 'title', dir: 1}, activeTagFilters = [3], kbQueryActive = false, kbSearchTerms = [], kbStartActive = false;   // GH #477, #480
const kbFolders = [{id: 7, parent_id: null, name: 'ZZ Folder', article_count: 2, inherits: 1}];
const original = [
    {id: 11, folder_id: 7, title: 'ZZ "quoted" <article> & owner\'s guide', tags: [], inherit_permissions: 1},
    {id: 12, folder_id: 7, title: 'ZZ Keep selected', tags: [], inherit_permissions: 1}
];
let articles, currentArticle, kbAnchorId, kbFocusId;
const kbSelected = new Set();
const formatDate = () => '', renderCardTags = () => '', kbFolderLabel = () => '', kbListIsMixed = () => false, kbStateBadges = () => '', kbCardPerson = () => '', kbTreeCollapsed = new Set();
const renderBreadcrumb = () => {};
let requests, refreshes, toasts, views, opened, confirmOptions, confirmAnswer, responseMode, shortcutAction;
const showConfirm = async options => { confirmOptions = options; return await confirmAnswer; };
const showToast = (message, kind) => toasts.push({message, kind});
const showView = view => views.push(view);
const viewArticle = () => { opened++; };
const loadTags = () => refreshes.push('tags');
const loadFolders = () => refreshes.push('folders');
const loadArticles = (search, tags) => {
    refreshes.push({search, tags: [...(tags || [])], folder: activeFolder});
    articles = articles.filter(a => a.id !== JSON.parse(requests[0].options.body).id);
    renderArticleList();
};
const folderAction = payload => { shortcutAction = payload; };
// Fixture responses record the actual request without reaching a live write endpoint.
window.fetch = async (url, options) => {
    requests.push({url, options});
    if (responseMode === 'network') throw new Error('ZZ network failure');
    return {json: async () => responseMode === 'denied'
        ? {success: false, error: 'ZZ access denied'} : {success: true}};
};
JS
    . $code . <<<'JS'
const checks = [];
const check = (label, pass) => checks.push({label, pass: !!pass});
const settle = () => new Promise(resolve => setTimeout(resolve, 0));
function reset(layout = 'list') {
    closeContextMenu();
    kbLayout = layout;
    activeFolder = '7';
    articles = original.map(a => ({...a}));
    currentArticle = {id: 99};
    kbSelected.clear();
    kbSelected.add(11);
    kbSelected.add(12);
    kbAnchorId = kbFocusId = 11;
    requests = []; refreshes = []; toasts = []; views = []; opened = 0;
    confirmOptions = null; confirmAnswer = true; responseMode = 'success'; shortcutAction = null;
    renderArticleList();
}
function openMenu(id = 11) {
    const row = document.querySelector('#articleList [data-article="' + id + '"]');
    row.dispatchEvent(new MouseEvent('contextmenu', {bubbles: true, cancelable: true, clientX: 30, clientY: 30}));
    return [...document.querySelectorAll('#kbContextMenu .kb-context-item')];
}
function clickDelete() {
    const item = openMenu().find(el => el.textContent === 'knowledge.confirm.delete_ok');
    if (!item) throw new Error('Delete missing from the rendered article context menu');
    item.click();
}
(async () => {
    try {
        for (const layout of ['list', 'cards', 'details', 'tree']) {
            reset(layout);
            clickDelete();
            await settle();
            check(layout + ': confirms recycle-bin deletion',
                confirmOptions?.message === 'knowledge.confirm.delete_message' && confirmOptions.okClass === 'danger');
            check(layout + ': deletes only the clicked article without opening it',
                requests.length === 1 && requests[0].url === API_BASE + 'knowledge_delete.php'
                && requests[0].options.method === 'POST' && requests[0].options.body === '{"id":11}' && opened === 0);
            check(layout + ': refreshes folders, tags and the filtered list',
                refreshes.includes('tags') && refreshes.includes('folders')
                && refreshes.some(r => r.search === 'ZZ quoted' && JSON.stringify(r.tags) === '[3]' && r.folder === '7'));
            check(layout + ': removes deleted row and selection, keeps the other tick',
                !document.querySelector('[data-article="11"]')
                && document.querySelector('[data-article="12"] input').checked
                && !kbSelected.has(11) && kbSelected.has(12) && kbAnchorId === null && kbFocusId === null);
        }
        reset();
        confirmAnswer = false;
        clickDelete();
        await settle();
        check('Cancel writes nothing and keeps the list and selection',
            requests.length === 0 && refreshes.length === 0 && views.length === 0 && kbSelected.has(11));

        for (const mode of ['denied', 'network']) {
            reset();
            responseMode = mode;
            clickDelete();
            await settle();
            check(mode + ': reports failure and keeps the article and selection',
                requests.length === 1 && refreshes.length === 0 && views.length === 0
                && kbSelected.has(11) && document.querySelector('[data-article="11"]')
                && toasts.length === 1 && toasts[0].kind === 'error');
        }
        reset();
        let answer;
        confirmAnswer = new Promise(resolve => { answer = resolve; });
        clickDelete();
        currentArticle = {id: 100};
        answer(true);
        await settle();
        check('Pending confirmation keeps the right-clicked target', requests[0]?.options.body === '{"id":11}');

        reset();
        currentArticle = {id: 11};
        confirmAnswer = new Promise(resolve => { answer = resolve; });
        const deletion = deleteCurrentArticle();
        currentArticle = {id: 100};
        answer(true);
        await deletion;
        check('Detail action shares confirmation and captures its original target',
            requests[0]?.options.body === '{"id":11}' && views.includes('list') && confirmOptions.okClass === 'danger');

        reset();
        articles[0].folder_id = 8;
        renderArticleList();
        let menu = openMenu();
        const remove = menu.find(el => el.textContent === 'knowledge.folders.shortcut_remove');
        check('A shortcut offers removal, not deletion of its original',
            !!remove && !menu.some(el => el.textContent === 'knowledge.confirm.delete_ok'));
        remove.click();
        check('Shortcut removal keeps its existing endpoint and target',
            shortcutAction?.action === 'remove_shortcut' && shortcutAction.article_id === 11
            && shortcutAction.folder_id === '7' && requests.length === 0);

        reset('tree');
        activeFolder = '8';
        renderArticleList();
        menu = openMenu();
        check('Tree originals can be deleted even when another sidebar folder is selected',
            menu.some(el => el.textContent === 'knowledge.confirm.delete_ok')
            && !menu.some(el => el.textContent === 'knowledge.folders.shortcut_remove'));
    } catch (error) {
        check(error.message, false);
    }
    document.getElementById('result').textContent = JSON.stringify(checks);
})();
</script></body></html>
JS;

exit(ticketWorkspaceBrowser(['index.html' => $html]));
