<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/** The Tasks sidebar's toggles (Board/List, Status/Analyst, card order, subtasks on cards) stay inside the
 * 220px sidebar in every language. The browser lays them out with the shipped theme.css, inbox.css and
 * tasks.css and each locale's labels; no database or Node.js is needed.
 * On the old code the calendar's Month/Week/Day rule widened them, so German "Manuell | Fälligkeitsdatum"
 * and "Alle | Offene | Keine" ran out of the panel, and several locales failed with them.
 */
require __DIR__.'/support/ticket-workspace-browser.php';

$root = dirname(__DIR__);
$toggles = [
    'boardViewToggle'     => [['view', 'board'], ['view', 'list']],
    'boardGroupToggle'    => [['board', 'group_status'], ['board', 'group_analyst']],
    'boardSortToggle'     => [['board', 'sort_manual'], ['board', 'sort_due']],
    'boardSubtasksToggle' => [['board', 'subtasks_all'], ['board', 'subtasks_open'], ['board', 'subtasks_none']],
];
$en = include "$root/lang/en/tasks.php";
$labels = [];
foreach (glob("$root/lang/*/tasks.php") as $file) {
    $strings = include $file;
    foreach ($toggles as $id => $keys) {
        foreach ($keys as [$section, $key]) $labels[basename(dirname($file))][$id][] = $strings[$section][$key] ?? $en[$section][$key];
    }
}
if (count($labels) < 2 || !isset($labels['de'])) throw new RuntimeException('Cannot read the Tasks language files.');

$css = '';
foreach (['theme.css', 'inbox.css', 'tasks.css'] as $sheet) {
    $text = file_get_contents("$root/assets/css/$sheet");
    if ($text === false) throw new RuntimeException("Cannot read $sheet.");
    $css .= $text . "\n";
}
// The calendar's toolbar is on the same stylesheet: it must keep its own look.
$html = '<!doctype html><html><head><meta charset="utf-8"><style>' . $css . '</style></head><body>'
    . '<div class="tasks-container"><div class="tasks-sidebar" id="sidebar"></div>'
    . '<div class="cal-toolbar"><div class="view-toggle" id="calToggle"><button class="view-btn active">Month</button>'
    . '<button class="view-btn">Week</button><button class="view-btn">Day</button></div></div></div>'
    . '<pre id="result">RUNNING</pre><script>const LABELS=' . json_encode($labels, JSON_UNESCAPED_UNICODE) . ';</script>'
    . <<<'HTML'
<script>
const checks=[], check=(label,pass,detail)=>checks.push({label,pass:!!pass,detail});
try {
    const sidebar=document.getElementById('sidebar');
    const overflowing=[];
    // 220px is the sidebar's width; 180px its width in windows under 900px (tasks.css @media).
    for (const width of [220, 180]) {
        sidebar.style.width=sidebar.style.minWidth=width+'px';
        for (const [loc, set] of Object.entries(LABELS)) {
            sidebar.innerHTML=Object.entries(set).map(([id, list]) => '<div class="sidebar-section"><div class="view-toggle" id="'+id+'">'
                + list.map((text, i) => '<button class="view-btn'+(i?'':' active')+'"></button>').join('') + '</div></div>').join('');
            Object.entries(set).forEach(([id, list]) => document.querySelectorAll('#'+id+' .view-btn').forEach((b, i) => { b.textContent=list[i]; }));
            for (const t of sidebar.querySelectorAll('.view-toggle')) {
                const box=sidebar.getBoundingClientRect(), right=Math.max(...[...t.children].map(b => b.getBoundingClientRect().right));
                const inner=[...t.children].some(b => b.scrollWidth > b.clientWidth + 1);
                if (t.scrollWidth > t.clientWidth + 1 || right > box.right - 1 || inner) overflowing.push(width+'px '+loc+' '+t.id);
            }
        }
    }
    sidebar.style.width=sidebar.style.minWidth='';
    check('every locale\'s sidebar toggles fit the sidebar, at 220px and 180px', overflowing.length===0, overflowing.join(', '));
    const de=LABELS.de.boardSortToggle.join(' | ');
    check('German card order ('+de+') is among them', !overflowing.some(o => o.endsWith(' de boardSortToggle')), de);

    const cal=getComputedStyle(document.querySelector('#calToggle .view-btn'));
    check('the calendar toggle keeps its own padding and size', cal.paddingLeft==='16px' && cal.fontSize==='13px', cal.padding+' '+cal.fontSize);
    sidebar.innerHTML='<div class="view-toggle" id="probe"><button class="view-btn">A</button></div>';
    const side=getComputedStyle(document.querySelector('#probe .view-btn'));
    check('the sidebar toggles keep the sidebar\'s own padding and size', side.paddingLeft==='10px' && side.fontSize==='12px', side.padding+' '+side.fontSize);
} catch (error) {
    check('Tasks sidebar toggle layout executes: '+error.message,false);
}
document.getElementById('result').textContent=JSON.stringify(checks);
</script></body></html>
HTML;
exit(ticketWorkspaceBrowser(['index.html'=>$html]));
