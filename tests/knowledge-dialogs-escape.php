<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/** GH #476: Esc closes the topmost Knowledge dialog through its own Close or Cancel button.
 * The browser runs the shipped Esc handler against dialogs built like knowledge/index.php's;
 * no database or Node.js is needed. On the old code no dialog closes, so the first four checks fail.
 */
require __DIR__.'/support/ticket-workspace-browser.php';

$source = file_get_contents(dirname(__DIR__).'/assets/js/knowledge.js');
if ($source === false) throw new RuntimeException('Cannot read Knowledge script.');
$start = strpos($source, '// GH #476: Esc closes');
$end = $start === false ? false : strpos($source, '}, true);', $start);
// On the old code there is no handler: run the page without one, so the checks show what fails.
$handler = ($start === false || $end === false) ? '' : substr($source, $start, $end - $start) . '}, true);';

$dialog = fn(string $id, string $close) => '<div class="modal" id="'.$id.'"><div class="modal-content"><div class="modal-body"><input id="'.$id.'Input"></div>'
    . '<div class="modal-footer"><button class="btn btn-secondary" onclick="'.$close.'">Close</button><button class="btn btn-primary">OK</button></div></div></div>';
$html = '<!doctype html><html><body>'
    . $dialog('kbAuditModal', "closed.push('audit');document.getElementById('kbAuditModal').classList.remove('active')")
    . $dialog('kbPermModal', "closed.push('perm');document.getElementById('kbPermModal').classList.remove('active')")
    . '<pre id="result">RUNNING</pre><script>let closed=[], cleared=0;'
    // The list's own Esc, as kbSelectionKeydown(): clears a selection when nothing else took the key.
    . 'document.addEventListener("keydown",e=>{ if(e.key==="Escape"&&!e.defaultPrevented) cleared++; });'
    . $handler . '</script>' . <<<'HTML'
<script>
const checks=[], check=(label,pass,detail)=>checks.push({label,pass:!!pass,detail});
const esc=target=>(target||document.body).dispatchEvent(new KeyboardEvent('keydown',{key:'Escape',bubbles:true,cancelable:true}));
const open=id=>document.getElementById(id).classList.add('active');
const isOpen=id=>document.getElementById(id).classList.contains('active');
try {
    open('kbAuditModal');
    esc();
    check('Esc closes an open dialog',!isOpen('kbAuditModal'),closed.join(','));
    check('it closes through the dialog\'s own Close button',closed.join(',')==='audit',closed.join(','));

    closed=[]; open('kbAuditModal'); open('kbPermModal');
    esc(document.getElementById('kbPermModalInput'));
    check('Esc closes only the topmost of two dialogs',!isOpen('kbPermModal')&&isOpen('kbAuditModal'),closed.join(','));
    check('the list behind does not also take the Esc',cleared===0,cleared);
    esc();

    closed=[]; cleared=0;
    const tox=document.createElement('div'); tox.className='tox-dialog'; document.body.appendChild(tox);
    open('kbAuditModal'); esc();
    check('with a TinyMCE dialog open, Esc is left to it',isOpen('kbAuditModal')&&closed.length===0,closed.join(','));
    tox.remove(); esc();

    // A showConfirm() question over a dialog: confirm.js cancels it on Esc with its own document listener.
    closed=[]; cleared=0;
    const confirm=document.createElement('div'); confirm.className='fitsm-confirm-overlay active'; document.body.appendChild(confirm);
    open('kbPermModal'); esc();
    check('with a confirmation on top, Esc is left to it and the dialog stays',isOpen('kbPermModal')&&closed.length===0&&cleared===1,closed.join(',')+' / '+cleared);
    confirm.remove(); esc();

    cleared=0; esc();
    check('with no dialog open, Esc still reaches the list',cleared===1,cleared);
} catch (error) {
    check('Knowledge Esc handler executes: '+error.message,false);
}
document.getElementById('result').textContent=JSON.stringify(checks);
</script></body></html>
HTML;
exit(ticketWorkspaceBrowser(['index.html'=>$html]));
