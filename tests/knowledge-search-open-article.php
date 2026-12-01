<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/** GH #475: searching while a Knowledge article is open shows the results.
 * The browser runs the shipped search and view functions; no database or Node.js is needed.
 * On the old code the article stays open after a search, so the typing and Enter checks fail.
 */
require __DIR__.'/support/ticket-workspace-browser.php';

$source = file_get_contents(dirname(__DIR__).'/assets/js/knowledge.js');
if ($source === false) throw new RuntimeException('Cannot read Knowledge script.');
function knowledgeSearchFunction(string $source, string $start, string $end): string
{
    $from = strpos($source, $start);
    $to = $from === false ? false : strpos($source, $end, $from);
    if ($from === false || $to === false) throw new RuntimeException('Knowledge function not found: '.$start);
    return substr($source, $from, $to - $from);
}
$functions = knowledgeSearchFunction($source, '// Debounced search', '// View article detail')
    . knowledgeSearchFunction($source, 'function syncArticleUrl(view) {', '// Show/hide views')
    . knowledgeSearchFunction($source, 'function showView(view) {', '// Tag input functions');

$html = '<!doctype html><html><body><div class="knowledge-container">'
    . '<div id="articleListView"><input id="articleSearch"><div id="articleList"></div></div>'
    . '<div id="articleDetailView"></div>'
    . '<div id="articleEditorView"><input id="draft" value="ZZ unsaved draft"></div>'
    . '</div><pre id="result">RUNNING</pre><script>'
    . 'let activeFolder="", currentArticle={id:7}, isRecycleBinView=false, articleEditor=null, activeTagFilters=[], searchTimeout=null, searched=[];'
    . 'const kbEditorIsFullScreen=()=>false, kbHighlightSidebarFolder=()=>{};'
    . 'function loadArticles(q){ searched.push(q); }'
    . $functions . '</script>' . <<<'HTML'
<script>
const checks=[], check=(label,pass,detail)=>checks.push({label,pass:!!pass,detail});
const after=ms=>new Promise(r=>setTimeout(r,ms));
const list=document.getElementById('articleListView'), detail=document.getElementById('articleDetailView'), box=document.getElementById('articleSearch');
const type=async(value,key)=>{ box.value=value; debounceSearch({key:key||value.slice(-1)}); await after(400); };
(async()=>{
try {
    showView('detail');
    await type('printer');
    check('typing a search leaves the open article for the results',list.style.display==='block'&&detail.style.display==='none',list.style.display+'/'+detail.style.display);
    check('the search runs with the typed words',searched[searched.length-1]==='printer',searched.join('|'));

    showView('detail');
    await type('printer','Tab');
    check('a key that does not change the search keeps the article open',detail.style.display==='block',detail.style.display);

    await type('printer','Enter');
    check('Enter shows the results again',list.style.display==='block'&&detail.style.display==='none',list.style.display+'/'+detail.style.display);

    showView('editor');
    await type('toner');
    check('an open editor and its draft stay',document.getElementById('articleEditorView').style.display==='flex'&&document.getElementById('draft').value==='ZZ unsaved draft');
} catch (error) {
    check('Knowledge search executes: '+error.message,false);
}
document.getElementById('result').textContent=JSON.stringify(checks);
})();
</script></body></html>
HTML;
exit(ticketWorkspaceBrowser(['index.html'=>$html]));
