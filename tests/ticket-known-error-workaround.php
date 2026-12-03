<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/** A ticket linked to a known error shows the problem's workaround; PHP + Chrome only, no database.
 * The real displayEmail() draws the ticket with three linked problems: a known error with a
 * workaround, a problem that is not a known error, and a known error with no workaround yet.
 * Only the first gets a banner - with the problem's number, title and a link to it, and the
 * workaround as plain text that keeps its line breaks. The banner is drawn in the reading
 * pane and in the workspace, and not at all while Problems is not granted.
 * Control: without buildKnownErrorBanners() in inbox.js the banner checks fail.
 */
require __DIR__ . '/support/ticket-workspace-browser.php';
require __DIR__ . '/support/ticket-workspace-page.php';
$html = ticketWorkspacePage();
$html .= <<<'HTML'
<script>
document.addEventListener=originalAdd;
const checks=[];
const check=(label,pass,detail)=>checks.push({label,pass:!!pass,detail});
const frames=()=>new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(()=>setTimeout(r,50))));
(async()=>{
try {
    for(const name of ['loadAiSummary','loadTicketChecklists','loadCorrespondenceThread','loadNotes',
        'loadTicketAttachments','loadCmdbObjects','loadTicketDomains','loadTicketProjects','loadTicketAssets',
        'loadTicketTasks','loadTimeEntries','loadSlaState','loadTicketCustomFields','startPresence']) window[name]=()=>{};
    departments=[{id:1,name:'ZZ Service desk'}];analysts=[];ticketStatuses=[{id:1,name:'Open'}];
    ticketPriorities=[];ticketTeams=[];ticketClassification={};
    window.translations={tickets:{known_error:{title:'Known error {problem}:',workaround:'Workaround:',open:'Open problem'}}};
    const ticket={id:10,ticket_id:101,ticket_number:'ZZ-101',subject:'ZZ VPN',status:'Open',department_id:1,
        from_address:'requester@example.invalid',from_name:'ZZ Requester',to_recipients:'desk@example.invalid',
        received_datetime:'2026-01-01 09:00:00',body_content:'ZZ body',body_type:'text',linked_tickets:{},changes:[],
        problems:[
            {id:3,problem_number:'PRB-00003',title:'ZZ VPN drops at night',status:'Known Error',is_known_error:1,
             workaround:'Reconnect the VPN client.\nIf that fails, restart it. <b>not bold</b>'},
            {id:4,problem_number:'PRB-00004',title:'ZZ still investigating',status:'Investigating',is_known_error:0,workaround:'A guess, not confirmed'},
            {id:5,problem_number:'PRB-00005',title:'ZZ known, no workaround yet',status:'Known Error',is_known_error:1,workaround:'  '}]};
    const pane=document.getElementById('readingPane');
    const banners=()=>[...pane.querySelectorAll('.merge-banner-known-error')];

    window.TICKET_WORKSPACE={mode:'off',personal:true,ready:true,can_write:true};
    pane.style.width='1100px';
    displayEmail(ticket,[]);await frames();
    const b=banners()[0];
    check('reading pane: one banner, for the known error with a workaround',banners().length===1,banners().length);
    check('it names the problem and its title',!!b&&b.textContent.includes('PRB-00003')&&b.textContent.includes('ZZ VPN drops at night'),b&&b.textContent.trim());
    const w=b&&b.querySelector('.known-error-workaround');
    check('the workaround is there, as text',!!w&&w.textContent.includes('Reconnect the VPN client.')&&w.textContent.includes('<b>not bold</b>')&&!w.querySelector('b:not(strong)'),w&&w.innerHTML);
    check('...and keeps its line breaks',!!w&&getComputedStyle(w).whiteSpace==='pre-wrap',w&&getComputedStyle(w).whiteSpace);
    const a=b&&b.querySelector('a.merge-banner-btn');
    check('it links to the problem',!!a&&/problem-management\/index\.php\?id=3$/.test(a.getAttribute('href')),a&&a.getAttribute('href'));
    check('no banner for a problem that is not a known error, or has no workaround',!pane.textContent.includes('A guess, not confirmed')&&!pane.textContent.includes('PRB-00005:'));
    const thread=document.getElementById('threadContainer');
    check('it comes before the conversation',!!b&&!!thread&&!!(b.compareDocumentPosition(thread)&Node.DOCUMENT_POSITION_FOLLOWING));
    check('it is drawn in the warning colours',!!b&&getComputedStyle(b).backgroundColor!=='rgba(0, 0, 0, 0)',b&&getComputedStyle(b).backgroundColor);

    window.TICKET_WORKSPACE={mode:'all',personal:true,ready:true,can_write:true};
    displayEmail(ticket,[]);await frames();
    check('workspace: the banner is there too',banners().length===1,banners().length);

    window.TICKETS_MODULE_ON={problems:false};
    window.TICKET_WORKSPACE={mode:'off',personal:true,ready:true,can_write:true};
    displayEmail(ticket,[]);await frames();
    check('without Problems: no banner',banners().length===0,banners().length);
    window.TICKETS_MODULE_ON={};
} catch(error) { check('renderer completes without errors',false,String(error)); }
document.getElementById('result').textContent=JSON.stringify(checks);
})();
</script></body></html>
HTML;
exit(ticketWorkspaceBrowser(['index.html' => $html]));
