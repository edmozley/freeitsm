<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/** A closed Knowledge dialog gives the focus back to what opened it (the batch PR review's "Left as it is").
 * The browser runs the shipped Esc handler and focus code against dialogs built like knowledge/index.php's;
 * no database or Node.js is needed. On the old code the focus stays in the closed dialog, so the first
 * three checks and the Esc check fail.
 */
require __DIR__.'/support/ticket-workspace-browser.php';

$source = str_replace("\r\n", "\n", (string)file_get_contents(dirname(__DIR__).'/assets/js/knowledge.js'));
if ($source === '') throw new RuntimeException('Cannot read Knowledge script.');
function knowledgeDialogBlock(string $source, string $start, string $end): string
{
    $from = strpos($source, $start);
    $to = $from === false ? false : strpos($source, $end, $from);
    // On the old code the focus block is missing: run the page without it, so the checks show what fails.
    return ($from === false || $to === false) ? '' : substr($source, $from, $to - $from) . $end;
}
$escape = knowledgeDialogBlock($source, '// GH #476: Esc closes', '}, true);');
if ($escape === '') throw new RuntimeException('Knowledge Esc handler not found.');
$focus = knowledgeDialogBlock($source, '// When a Knowledge dialog closes', "attributeFilter: ['class'] }));");

$dialog = fn(string $id, string $inside) => '<div class="modal" id="'.$id.'"><div class="modal-content"><div class="modal-body">'
    . '<input id="'.$id.'Input">'.$inside.'</div><div class="modal-footer">'
    . '<button class="btn btn-secondary" onclick="document.getElementById(\''.$id.'\').classList.remove(\'active\')">Close</button>'
    . '</div></div></div>';
$html = '<!doctype html><html><body>'
    . '<button id="openA" onclick="document.getElementById(\'dialogA\').classList.add(\'active\')">Open A</button>'
    . '<input id="elsewhere">'
    . $dialog('dialogA', '<button id="openB" onclick="document.getElementById(\'dialogB\').classList.add(\'active\')">Open B</button>')
    . $dialog('dialogB', '')
    . '<pre id="result">RUNNING</pre><script>' . $escape . "\n" . $focus . '</script>' . <<<'HTML'
<script>
const checks=[], check=(label,pass,detail)=>checks.push({label,pass:!!pass,detail});
const tick=()=>new Promise(r=>setTimeout(r,0));
const $=id=>document.getElementById(id);
const close=id=>$(id).classList.remove('active');
const focusedId=()=>document.activeElement&&(document.activeElement.id||document.activeElement.tagName);
(async()=>{
try {
    $('openA').focus(); $('openA').click(); await tick();
    $('dialogAInput').focus(); close('dialogA'); await tick();
    check('closing a dialog gives the focus back to its opener',focusedId()==='openA',focusedId());

    $('openA').focus(); $('openA').click(); await tick();
    $('openB').focus(); $('openB').click(); await tick();
    $('dialogBInput').focus(); close('dialogB'); await tick();
    check('a dialog opened from another returns into that one',focusedId()==='openB',focusedId());
    close('dialogA'); await tick();
    check('closing the outer dialog then returns to the page',focusedId()==='openA',focusedId());

    $('openA').focus(); $('openA').click(); await tick();
    $('elsewhere').focus(); close('dialogA'); await tick();
    check('a close that moved the focus on purpose keeps it there',focusedId()==='elsewhere',focusedId());

    const gone=document.createElement('button'); gone.id='gone'; document.body.prepend(gone);
    gone.focus(); $('dialogA').classList.add('active'); await tick();
    $('dialogAInput').focus(); gone.remove(); close('dialogA'); await tick();
    check('an opener that has gone is not focused',focusedId()!=='gone',focusedId());

    $('openA').focus(); $('openA').click(); await tick();
    $('dialogAInput').focus();
    $('dialogAInput').dispatchEvent(new KeyboardEvent('keydown',{key:'Escape',bubbles:true,cancelable:true})); await tick();
    check('Esc closes the dialog and the focus returns to its opener',!$('dialogA').classList.contains('active')&&focusedId()==='openA',focusedId());
} catch (error) {
    check('Knowledge dialog focus code executes: '+error.message,false);
}
$('result').textContent=JSON.stringify(checks);
})();
</script></body></html>
HTML;
exit(ticketWorkspaceBrowser(['index.html'=>$html]));
