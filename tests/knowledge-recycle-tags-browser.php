<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/** Render the shipped recycle bin and styles with synthetic API responses. No database writes. */
require __DIR__ . '/support/ticket-workspace-browser.php';
$root = dirname(__DIR__);
$source = file_get_contents($root . '/assets/js/knowledge.js');
$code = '';
foreach (['loadRecycleBin', 'escapeHtml'] as $name) {
    if (!preg_match('/^(?:async )?function ' . $name . '\([^\n]*\).*?^\}/ms', $source, $match)) {
        throw new RuntimeException('Cannot find ' . $name);
    }
    $code .= $match[0] . "\n";
}
$html = <<<'HTML'
<!doctype html><html><head><meta charset="utf-8"><base href="/fixture/knowledge/">
<link rel="stylesheet" href="../assets/theme.css"><link rel="stylesheet" href="../assets/knowledge.css">
<style>body { margin: 0; padding: 16px; } #articleList { max-width: 760px; } #result { white-space: pre-wrap; }</style>
</head><body><div id="articleCount"></div><div id="articleList"></div><pre id="result">RUNNING</pre>
<script src="../assets/i18n.js"></script><script>
const API_BASE = '../api/knowledge/';
const formatDate = () => '2026-01-01';
window.t = (key, values) => key + (values ? JSON.stringify(values) : '');
const checks = [], check = (label, pass) => checks.push({label, pass: !!pass});
HTML;
$html .= $code . <<<'JS'
(async () => {
    try {
        await loadRecycleBin();
        const cards = [...document.querySelectorAll('.recycle-bin-card')];
        const names = cards[0] ? [...cards[0].querySelectorAll('.article-tag')].map(t => t.textContent) : [];
        check('all tags appear beside their archived article, including punctuation and Unicode',
            JSON.stringify(names) === JSON.stringify(['ZZ <img src=x onerror=alert(1)> & "quoted"', 'ZZ Grüße, alpha', 'ZZ Third', 'ZZ Fourth']));
        check('tag text cannot create HTML elements or handlers', !document.querySelector('#articleList img, #articleList script'));
        check('an untagged article still appears without tag badges', cards.length === 2 && cards[1].querySelectorAll('.article-tag').length === 0);
        check('tags follow the title and precede the archive metadata', cards[0] && cards[0].textContent.indexOf('ZZ Fourth') > cards[0].textContent.indexOf('ZZ Tagged')
            && cards[0].textContent.indexOf('ZZ Fourth') < cards[0].textContent.indexOf('knowledge.recycle.archived_by'));
        check('view, restore and permanent-delete controls remain available', cards.length === 2 && cards.every(c => c.querySelectorAll('.recycle-bin-actions button').length === 3));
        document.getElementById('articleList').style.width = '320px';
        await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
        const bounds = document.getElementById('articleList').getBoundingClientRect();
        const pills = [...document.querySelectorAll('.article-tag')];
        check('long tags fit a narrow recycle-bin card without horizontal overflow', pills.length === 4 && pills.every(p => {
            const r = p.getBoundingClientRect();
            return r.width > 0 && r.left >= bounds.left && r.right <= bounds.right && p.scrollWidth <= p.clientWidth + 1;
        }));
        check('tags wrap onto multiple lines when space is limited', pills.length === 4 && pills[3].getBoundingClientRect().top > pills[0].getBoundingClientRect().top);
    } catch (e) { check(e.message, false); }
    document.getElementById('result').textContent = JSON.stringify(checks);
})();
</script></body></html>
JS;
$article = ['id' => 11, 'title' => 'ZZ Tagged', 'author_name' => 'ZZ Author', 'archived_by_name' => 'ZZ Archiver',
    'created_datetime' => '2026-01-01 10:00:00', 'modified_datetime' => '2026-01-01 10:00:00',
    'archived_datetime' => '2026-01-01 10:00:00', 'view_count' => 0];
$tagged = $article + ['tags' => [
    ['id' => 1, 'name' => 'ZZ <img src=x onerror=alert(1)> & "quoted"'],
    ['id' => 2, 'name' => 'ZZ Grüße, alpha'], ['id' => 3, 'name' => 'ZZ Third'], ['id' => 4, 'name' => 'ZZ Fourth'],
]];
$untagged = array_merge($article, ['id' => 12, 'title' => 'ZZ Untagged', 'tags' => []]);
exit(ticketWorkspaceBrowser([
    'index.html' => $html,
    'fixture/assets/theme.css' => file_get_contents($root . '/assets/css/theme.css'),
    'fixture/assets/knowledge.css' => file_get_contents($root . '/assets/css/knowledge.css'),
    'fixture/assets/i18n.js' => file_get_contents($root . '/assets/js/i18n.js'),
    'fixture/api/knowledge/knowledge_archive.php' => '<?php header("Content-Type: application/json"); ?>'
        . json_encode(['success' => true, 'articles' => [$tagged, $untagged], 'retention_days' => 0]),
]));
