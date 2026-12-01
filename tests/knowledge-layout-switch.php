<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/** GH #473: leaving the Knowledge Tree for List or Cards reloads the articles, and Details shows a
 * folder's count beside its name rather than under Tags.
 * The browser runs the shipped layout functions with loadArticles() stubbed; no database or Node.js is needed.
 * On the old code List and Cards keep the Tree's every-article set and the count sits in the Tags column.
 */
require __DIR__.'/support/ticket-workspace-browser.php';

$source = file_get_contents(dirname(__DIR__).'/assets/js/knowledge.js');
// TRAP: the checkout may have Windows line endings (core.autocrlf); the markers below use \n.
$source = str_replace("\r\n", "\n", (string)$source);
if ($source === false) throw new RuntimeException('Cannot read Knowledge script.');
function knowledgeLayoutFunction(string $source, string $start, string $end): string
{
    $from = strpos($source, $start);
    $to = $from === false ? false : strpos($source, $end, $from);
    if ($from === false || $to === false) throw new RuntimeException('Knowledge function not found: '.$start);
    return substr($source, $from, $to - $from);
}
// applyLayout(), setLayout(), the Details sort and renderDetailsLayout(), in that order in the file.
$layout = knowledgeLayoutFunction($source, 'function applyLayout(save) {', "\n/**\n * The whole shape at once");
// Once Details counts a folder with its subfolders (GH #472), it calls folderTotal(): take it along.
if (strpos($source, 'function folderTotal(folder) {') !== false) {
    $layout .= knowledgeLayoutFunction($source, 'function folderChildren(parent) {', "\n}\n") . "\n}\n"
        . knowledgeLayoutFunction($source, 'function folderTotal(folder) {', "\n}\n") . "\n}\n";
}

$html = '<!doctype html><html><body><input id="articleSearch" value="">'
    . '<button class="kb-layout-btn" data-layout="tree"></button><button class="kb-layout-btn" data-layout="list"></button>'
    . '<div id="details"></div><pre id="result">RUNNING</pre><script>'
    . 'const KB_LAYOUT_KEY="kb_layout"; let kbLayout="tree", activeFolder="", activeTagFilters=[], articles=[], loads=0, drawn=null;'
    . 'let kbFolders=[{id:1,parent_id:null,name:"Folder A",inherits:1,article_count:3}];'
    // What the server answers: the tree asks for every article, the other layouts for the top level only.
    . 'const EVERY=[{id:1,title:"In A"},{id:2,title:"Also in A"},{id:3,title:"Third in A"},{id:4,title:"Unfiled"}], TOP=[{id:4,title:"Unfiled"}];'
    . 'function loadArticles(){ loads++; articles = kbLayout==="tree" ? EVERY.slice() : TOP.slice(); return Promise.resolve(); }'
    . 'function renderArticleList(){ drawn = articles.map(a=>a.id).join(","); }'
    . 'window.fetch=()=>Promise.resolve({}); window.t=(k,p)=>k; const renderBreadcrumb=()=>{}, escapeHtml=s=>String(s), jsAttr=s=>JSON.stringify(String(s)),'
    . ' kbSelectBox=()=>"<span></span>", kbRowIsShortcut=()=>false, kbStateBadges=()=>"", formatDate=d=>String(d||"");'
    . $layout . '</script>' . <<<'HTML'
<script>
const checks=[], check=(label,pass,detail)=>checks.push({label,pass:!!pass,detail});
const settle=()=>new Promise(r=>setTimeout(r,0));
(async()=>{
try {
    // The tree has every article loaded, as after opening Knowledge in the Tree layout.
    await loadArticles(); renderArticleList();
    check('the tree starts with every article',drawn==='1,2,3,4',drawn);

    let before=loads; setLayout('list'); await settle();
    check('Tree to List reloads the articles',loads===before+1,loads-before);
    check('List then shows the top level, not the tree\'s set',drawn==='4',drawn);

    setLayout('tree'); await settle();
    before=loads; setLayout('cards'); await settle();
    check('Tree to Cards reloads and shows the top level',loads===before+1&&drawn==='4',(loads-before)+' / '+drawn);

    before=loads; setLayout('list'); await settle();
    check('Cards to List does not reload',loads===before,loads-before);

    activeFolder=''; articles=TOP.slice();
    document.getElementById('details').innerHTML=renderDetailsLayout();
    const row=document.querySelector('#details .kb-details-folder');
    check('Details keeps the Tags column empty for a folder',row&&row.querySelector('.kb-details-tags').textContent.trim()==='',row&&row.querySelector('.kb-details-tags').textContent);
    check('Details shows the folder\'s count beside its name',row&&/Folder A\s+3 knowledge\.folders\.items/.test(row.querySelector('.kb-details-name').textContent),row&&row.querySelector('.kb-details-name').textContent);
} catch (error) {
    check('Knowledge layout functions execute: '+error.message,false);
}
document.getElementById('result').textContent=JSON.stringify(checks);
})();
</script></body></html>
HTML;
exit(ticketWorkspaceBrowser(['index.html'=>$html]));
