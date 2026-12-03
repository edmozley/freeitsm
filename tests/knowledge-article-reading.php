<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * GH #478 and #481: what a reader sees about an article. Two halves:
 *
 *   1. The review state the server works out (includes/knowledge/review_state.php), against
 *      the database's own date - read-only, from a derived table, nothing written.
 *   2. The shipped article-view and card helpers in Chrome with real CSS: the breadcrumb,
 *      owner / review / audience on the meta line, the table of contents (three headings
 *      or more, beside the text when wide, folded above it when narrow, off by preference),
 *      the sidebar highlight, and on cards the folder path, the badges and the owner.
 *
 * Run from the test install: FREEITSM_TEST_DATABASE names its database.
 */
require __DIR__ . '/support/ticket-workspace-browser.php';

$root = dirname(__DIR__);
require_once $root . '/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/knowledge/review_state.php';
$conn = connectToDatabase();
if (!$expected = getenv('FREEITSM_TEST_DATABASE')) { echo "Set FREEITSM_TEST_DATABASE.\n"; exit(1); }
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "Wrong database.\n"; exit(1); }

$serverFail = 0;
$state = function (?string $offsetDays) use ($conn) {
    $date = $offsetDays === null ? 'NULL' : 'DATE_ADD(DATE(UTC_TIMESTAMP()), INTERVAL ' . (int)$offsetDays . ' DAY)';
    return $conn->query('SELECT ' . knowledgeReviewStateSql('a') . " FROM (SELECT $date AS next_review_date) a")->fetchColumn();
};
foreach ([['-1', 'overdue', 'yesterday is overdue'], ['0', 'soon', 'today is due, not yet overdue'],
          ['30', 'soon', '30 days ahead is due soon, as the Review page counts it'], ['31', null, '31 days ahead is not flagged'],
          [null, null, 'no review date is not flagged']] as [$offset, $want, $label]) {
    $got = $state($offset);
    $got = $got === false ? null : $got;
    $ok = $got === $want;
    echo ($ok ? '  PASS ' : '  FAIL ') . 'review state: ' . $label . ($ok ? '' : '  ' . json_encode($got)) . "\n";
    if (!$ok) $serverFail++;
}

$source = file_get_contents($root . '/assets/js/knowledge.js');
$code = '';
foreach (['kbArticleBreadcrumb', 'kbArticleStewardMeta', 'kbHighlightSidebarFolder', 'kbBuildToc', 'kbFolderLabel',
          'kbListIsMixed', 'kbStateBadges', 'kbCardPerson', 'folderPath', 'escapeHtml'] as $name) {
    if (!preg_match('/^(?:async )?function ' . preg_quote($name, '/') . '\([^\n]*\).*?^\}/ms', $source, $match)) {
        throw new RuntimeException('Cannot find Knowledge function: ' . $name);
    }
    $code .= $match[0] . "\n";
}

$body = '<p>Intro</p><h2>ZZ One</h2><p>' . str_repeat('Text. ', 400) . '</p><h3>ZZ One point one</h3><p>' . str_repeat('More. ', 400)
      . '</p><h2>ZZ Two</h2><p>' . str_repeat('End. ', 400) . '</p>';
$html = '<!doctype html><html><head><meta charset="utf-8"><style>'
    . file_get_contents($root . '/assets/css/theme.css') . file_get_contents($root . '/assets/css/knowledge.css')
    . '</style></head><body>'
    . '<div id="kbFolderTree"><div class="kb-folder active" data-folder=""></div><div class="kb-folder" data-folder="1"></div><div class="kb-folder" data-folder="2"></div></div>'
    . '<div id="wide" style="width:1100px"><div class="article-content"><div class="article-content-header"><h1>ZZ</h1></div>'
    . '<div class="kb-toc-host"><div class="kb-article-grid"><div class="article-content-body">' . $body . '</div></div></div></div></div>'
    . '<div id="narrow" style="width:520px"><div class="article-content"><div class="article-content-header"><h1>ZZ</h1></div>'
    . '<div class="kb-toc-host"><div class="kb-article-grid"><div class="article-content-body">' . $body . '</div></div></div></div></div>'
    . '<div id="short"><div class="kb-toc-host"><div class="kb-article-grid"><div class="article-content-body"><h2>A</h2><h2>B</h2></div></div></div></div>'
    . '<div id="off"><div class="kb-toc-host"><div class="kb-article-grid"><div class="article-content-body">' . $body . '</div></div></div></div>'
    . '<pre id="result">RUNNING</pre><script>' . <<<'JS'
window.t = (key, p) => key + (p ? ':' + Object.values(p).join('|') : '');
const fmtNaiveDate = d => 'D' + d;
const kbFolders = [
    {id: 1, parent_id: null, name: 'ZZ Product'}, {id: 2, parent_id: 1, name: 'ZZ v5'},
    {id: 3, parent_id: 2, name: 'ZZ Client'}, {id: 4, parent_id: 3, name: 'ZZ Install'},
];
let articles = [];
JS
    . $code . <<<'JS'
const checks = [], check = (label, pass, detail) => checks.push({label, pass: !!pass, detail});
try {
    // ---- #478: the breadcrumb ----
    const crumbs = document.createElement('div');
    crumbs.innerHTML = kbArticleBreadcrumb({folder_id: 2});
    const parts = Array.from(crumbs.querySelectorAll('a')).map(a => a.textContent);
    check('the breadcrumb runs from the start to the article\'s folder', parts.join(' > ') === 'knowledge.folders.root > ZZ Product > ZZ v5', parts);
    check('each part opens its folder', crumbs.querySelectorAll('a')[1].getAttribute('onclick').includes("selectFolder('1', true)"));
    crumbs.innerHTML = kbArticleBreadcrumb({folder_id: 99});
    check('a folder this analyst cannot see is not named', crumbs.querySelectorAll('a').length === 1);

    // ---- #478: owner, review, audience ----
    const meta = document.createElement('div');
    meta.innerHTML = kbArticleStewardMeta({owner_name: 'ZZ Owner', next_review_date: '2026-01-01', review_state: 'overdue', audience: 'customer'});
    check('the owner is shown', meta.querySelector('.kb-meta-owner').textContent === 'knowledge.detail.owner:ZZ Owner');
    check('an overdue review is marked as overdue', meta.querySelector('.kb-meta-review.is-overdue').textContent === 'knowledge.detail.review_overdue:D2026-01-01');
    check('the audience is shown', meta.querySelector('.kb-meta-audience').textContent.includes('knowledge.detail.audience_customer'));
    meta.innerHTML = kbArticleStewardMeta({owner_name: null, next_review_date: null, audience: 'internal'});
    check('no owner and no review date: neither is shown, the audience still is', !meta.querySelector('.kb-meta-owner') && !meta.querySelector('.kb-meta-review') && meta.querySelector('.kb-meta-audience'));

    // ---- #478: the sidebar names the article's folder ----
    kbHighlightSidebarFolder(2);
    check('the sidebar highlights the article\'s folder, and only that', document.querySelector('#kbFolderTree .active').dataset.folder === '2' && document.querySelectorAll('#kbFolderTree .active').length === 1);

    // ---- #478: the table of contents ----
    window.KB_SHOW_TOC = true;
    kbBuildToc(document.getElementById('wide'));
    kbBuildToc(document.getElementById('narrow'));
    kbBuildToc(document.getElementById('short'));
    const wide = document.getElementById('wide'), narrow = document.getElementById('narrow');
    const links = Array.from(wide.querySelectorAll('.kb-toc-side a')).map(a => a.textContent);
    check('three headings make a contents list, H2 and H3', links.join('|') === 'ZZ One|ZZ One point one|ZZ Two', links);
    check('an H3 is indented under its H2', wide.querySelector('.kb-toc-side li.kb-toc-h3'));
    const shown = el => getComputedStyle(el).display !== 'none';
    check('wide: the list sits beside the text', shown(wide.querySelector('.kb-toc-side')) && !shown(wide.querySelector('.kb-toc-top')));
    check('wide: ...in its own column', wide.querySelector('.kb-toc-side').getBoundingClientRect().left > wide.querySelector('.article-content-body').getBoundingClientRect().right);
    check('wide: ...and stays in view as the text scrolls', getComputedStyle(wide.querySelector('.kb-toc-side')).position === 'sticky');
    check('narrow: a folded block above the text instead', !shown(narrow.querySelector('.kb-toc-side')) && shown(narrow.querySelector('.kb-toc-top')) && !narrow.querySelector('.kb-toc-top').open);
    check('two headings make no contents list', !document.querySelector('#short .kb-toc-side') && !document.querySelector('#short .kb-toc-top'));
    window.KB_SHOW_TOC = false;
    kbBuildToc(document.getElementById('off'));
    check('switched off in Settings: no contents list', !document.querySelector('#off .kb-toc-side'));

    const target = wide.querySelectorAll('.article-content-body h2')[1];
    wide.querySelectorAll('.kb-toc-side a')[2].click();
    check('a contents entry jumps to its heading and gives it the focus', document.activeElement === target && Math.abs(target.getBoundingClientRect().top) < 400, target.getBoundingClientRect().top);

    // ---- #481: the folder path ----
    articles = [{folder_id: 4}, {folder_id: 1}];
    check('a list from several folders is mixed', kbListIsMixed());
    articles = [{folder_id: 4}, {folder_id: 4}];
    check('a list from one folder is not', !kbListIsMixed());
    const label = document.createElement('div');
    label.innerHTML = kbFolderLabel({folder_id: 4}, true);
    const path = label.querySelector('.kb-card-folder');
    check('a long path loses its middle', path.textContent.trim() === '📁 ZZ Product › … › ZZ Client › ZZ Install', path.textContent);
    check('...and the whole path is in the tooltip', path.title.includes('ZZ Product › ZZ v5 › ZZ Client › ZZ Install'));
    label.innerHTML = kbFolderLabel({folder_id: 2}, true);
    check('a short path is shown whole', label.textContent.trim() === '📁 ZZ Product › ZZ v5');
    check('an unfiled article says so', kbFolderLabel({folder_id: null}, true).includes('knowledge.list.unfiled'));
    check('one folder: no path at all', kbFolderLabel({folder_id: 4}, false) === '');

    // ---- #481: the badges ----
    check('an overdue review gets its badge', kbStateBadges({review_state: 'overdue'}).includes('knowledge.list.badge_review_overdue'));
    check('a review due soon gets its own', kbStateBadges({review_state: 'soon'}).includes('knowledge.list.badge_review_soon'));
    check('customers and public get theirs', kbStateBadges({audience: 'customer'}).includes('badge_customer') && kbStateBadges({audience: 'public'}).includes('badge_public'));
    check('an internal article with nothing due carries no badge', kbStateBadges({audience: 'internal', review_state: null}) === '');

    // ---- #481: who the card names ----
    const a = {author_name: 'ZZ Importer', owner_name: 'ZZ Keeper'}, noOwner = {author_name: 'ZZ Importer', owner_name: null};
    window.KB_LIST_PERSON = 'author';
    check('Author (the default): the author, as before', kbCardPerson(a) === '<span>knowledge.list.by:ZZ Importer</span>');
    window.KB_LIST_PERSON = 'owner';
    check('Owner: the owner', kbCardPerson(a) === '<span>knowledge.list.owner:ZZ Keeper</span>');
    check('Owner, with no owner set: falls back to the author', kbCardPerson(noOwner) === '<span>knowledge.list.by:ZZ Importer</span>');
    window.KB_LIST_PERSON = 'both';
    check('Both: the author and the owner', kbCardPerson(a).includes('by:ZZ Importer') && kbCardPerson(a).includes('owner:ZZ Keeper'));
    check('Both, with the same person: named once', (kbCardPerson({author_name: 'ZZ Same', owner_name: 'ZZ Same'}).match(/ZZ Same/g) || []).length === 1);
} catch (error) {
    check('Knowledge reading helpers execute: ' + error.message, false);
}
document.getElementById('result').textContent = JSON.stringify(checks);
</script></body></html>
JS;

$exit = ticketWorkspaceBrowser(['index.html' => $html]);
exit($exit || $serverFail ? 1 : 0);
