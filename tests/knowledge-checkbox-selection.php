<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * A cancelled checkbox click rolls back checked after the handler has painted it.
 * Exercise the real checkbox markup and selection handlers in a browser, including
 * label activation, Shift ranges and redrawing a filtered set of article rows.
 * No database or real articles are used.
 */
require __DIR__ . '/support/ticket-workspace-browser.php';

$root = dirname(__DIR__);
$source = file_get_contents($root . '/assets/js/knowledge.js');
if ($source === false) throw new RuntimeException('Cannot read the Knowledge script.');
$code = '';
foreach (['kbSelectBox', 'kbCheckboxClick', 'kbToggleOne', 'kbRenderSelection',
          'kbSelectRangeTo', 'kbVisibleArticleIds', 'clearArticleSelection',
          'renderBulkBar', 'kbRenderBulkFolders', 'escapeHtml'] as $name) {
    if (!preg_match('/^function ' . preg_quote($name, '/') . '\([^\n]*\).*?^\}/ms', $source, $match)) {
        throw new RuntimeException('Cannot find Knowledge function: ' . $name);
    }
    $code .= $match[0] . "\n";
}

$html = '<!doctype html><html><body><div id="articleList"></div>'
    . '<div id="kbBulkBar"><span id="kbBulkCount"></span></div>'
    . '<pre id="result">RUNNING</pre><script>' . <<<'JS'
window.t = (key, args) => args ? String(args.count) : key;
const kbSelected = new Set();
let kbAnchorId = null, kbFocusId = null, opened = 0;
JS
    . $code . <<<'JS'
const checks = [], check = (label, pass, detail) => checks.push({label, pass: !!pass, detail});
const input = id => document.querySelector('[data-article="' + id + '"] input');
const label = id => document.querySelector('[data-article="' + id + '"] label');
function render(ids) {
    document.getElementById('articleList').innerHTML = ids.map(id =>
        '<div data-article="' + id + '" onclick="opened++">' + kbSelectBox(id) + 'ZZ Article ' + id + '</div>'
    ).join('');
    kbRenderSelection();
}
function selectionIs(name, expected) {
    const selected = Array.from(kbSelected).sort((a, b) => a - b);
    const rows = Array.from(document.querySelectorAll('#articleList [data-article]'));
    const bar = document.getElementById('kbBulkBar');
    check(name, JSON.stringify(selected) === JSON.stringify(expected)
        && rows.every(row => row.querySelector('input').checked === expected.includes(Number(row.dataset.article))
            && row.classList.contains('kb-row-selected') === expected.includes(Number(row.dataset.article)))
        && (bar.style.display !== 'none') === (expected.length > 0)
        && (!expected.length || document.getElementById('kbBulkCount').textContent === String(expected.length)),
        {selected, checked: rows.filter(row => row.querySelector('input').checked).map(row => Number(row.dataset.article))});
}
try {
    render([11, 22, 33]);
    input(11).click(); selectionIs('first click shows its tick immediately', [11]);
    input(22).click(); selectionIs('second click shows both ticks', [11, 22]);
    input(11).click(); selectionIs('deselecting clears the clicked tick', [22]);
    input(22).click(); selectionIs('last deselection leaves no phantom tick', []);
    label(11).click(); selectionIs('label selects once without a second input activation', [11]);
    label(11).click(); selectionIs('label deselects once', []);
    input(11).click();
    input(33).dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true, shiftKey: true}));
    selectionIs('Shift-click selects the visible range and its endpoint', [11, 22, 33]);
    render([22, 33]); selectionIs('filtered redraw preserves selected rows', [11, 22, 33]);
    input(22).click(); selectionIs('deselecting in filtered rows keeps ticks in sync', [11, 33]);
    render([11, 22, 33]); selectionIs('returning from a filter restores the same selection', [11, 33]);
    clearArticleSelection(); selectionIs('cancel clears selection and all ticks', []);
    check('selection controls never open an article', opened === 0, opened);
} catch (error) {
    check('Knowledge selection executes: ' + error.message, false);
}
document.getElementById('result').textContent = JSON.stringify(checks);
</script></body></html>
JS;

exit(ticketWorkspaceBrowser(['index.html' => $html]));
