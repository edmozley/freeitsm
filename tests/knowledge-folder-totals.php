<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/** GH #472: a Knowledge folder's count includes the articles in its subfolders.
 * The browser runs the shipped folder tree and count functions; no database or Node.js is needed.
 * On the old code the parent folders show only their own articles (0 and 3 instead of 5 and 5).
 */
require __DIR__.'/support/ticket-workspace-browser.php';

$source = file_get_contents(dirname(__DIR__).'/assets/js/knowledge.js');
// TRAP: the checkout may have Windows line endings (core.autocrlf); the markers below use \n.
$source = str_replace("\r\n", "\n", (string)$source);
if ($source === false) throw new RuntimeException('Cannot read Knowledge script.');
function knowledgeFolderFunction(string $source, string $start, string $end): string
{
    $from = strpos($source, $start);
    $to = $from === false ? false : strpos($source, $end, $from);
    if ($from === false || $to === false) throw new RuntimeException('Knowledge function not found: '.$start);
    return substr($source, $from, $to - $from);
}
// folderChildren() up to the end of renderFolderTree(), with folderTotal() between them on the new code.
$tree = knowledgeFolderFunction($source, 'function folderChildren(parent) {', "\n    box.innerHTML = html;\n}\n")
    . "\n    box.innerHTML = html;\n}\n";

$html = '<!doctype html><html><body><div id="kbFolderTree"></div><pre id="result">RUNNING</pre><script>'
    . 'let activeFolder="", kbCanManagePerms=false, kbStartActive=false;'
    // A (own 0) > B (own 3) > C (own 2); D (own 1) at the top level. 4 articles in no folder.
    . 'let kbFolders=[{id:1,parent_id:null,name:"A",inherits:1,article_count:0},{id:2,parent_id:1,name:"B",inherits:1,article_count:3},'
    . '{id:3,parent_id:2,name:"C",inherits:1,article_count:2},{id:4,parent_id:null,name:"D",inherits:1,article_count:1}];'
    . 'window.t=k=>k; const escapeHtml=s=>String(s), jsAttr=s=>JSON.stringify(String(s));'
    . $tree . '</script>' . <<<'HTML'
<script>
const checks=[], check=(label,pass,detail)=>checks.push({label,pass:!!pass,detail});
try {
    renderFolderTree(4);
    const count=id=>{ const row=document.querySelector('#kbFolderTree [data-folder="'+id+'"] .kb-folder-count'); return row?row.textContent.trim():'missing'; };
    check('a folder holding only a subfolder counts the articles below it',count(1)==='5',count(1));
    check('a folder counts its own articles and its subfolder\'s',count(2)==='5',count(2));
    check('a folder without subfolders counts its own',count(3)==='2'&&count(4)==='1',count(3)+'/'+count(4));
    check('All articles still counts every article once',count('')==='10',count(''));
} catch (error) {
    check('Knowledge folder tree executes: '+error.message,false);
}
document.getElementById('result').textContent=JSON.stringify(checks);
</script></body></html>
HTML;
exit(ticketWorkspaceBrowser(['index.html'=>$html]));
