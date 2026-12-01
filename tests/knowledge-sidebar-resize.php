<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Exercise the shipped Knowledge splitter and styles with real browser pointer
 * activation. Synthetic content only: no database, accounts or install settings.
 */
require __DIR__ . '/support/ticket-workspace-browser.php';

$root = dirname(__DIR__);
$source = file_get_contents($root . '/assets/js/knowledge.js');
$page = file_get_contents($root . '/knowledge/index.php');
$strings = require $root . '/lang/en/knowledge.php';
// A renamed function or element must fail loudly, not run the browser against an empty page.
if (!preg_match('/^function initSidebarResize\(\).*?^\}/ms', $source, $initializer)) {
    throw new RuntimeException('initSidebarResize() not found in assets/js/knowledge.js');
}
if (!preg_match('/<div id="kbSidebarResize".*?<\/div>/s', $page, $control)) {
    throw new RuntimeException('#kbSidebarResize not found in knowledge/index.php');
}
$markup = preg_replace_callback('/<\?php echo htmlspecialchars\(t\(\'knowledge\.sidebar\.([^\']+)\'\)\); \?>/', function ($m) use ($strings) {
    return htmlspecialchars($strings['sidebar'][$m[1]]);
}, $control[0] ?? '');
$styles = '';
foreach (['theme', 'inbox', 'knowledge', 'mobile'] as $name) {
    $styles .= file_get_contents($root . '/assets/css/' . $name . '.css');
}
$mobileCode = '';
$mobileSource = file_get_contents($root . '/assets/js/mobile.js');
$mobileSource = substr($mobileSource, strpos($mobileSource, 'function initKnowledgeMobile()'));
foreach (['sidebarIntoPlace', 'sidebarBackToPage'] as $name) {
    if (!preg_match('/^        function ' . $name . '\(\).*?^        \}/ms', $mobileSource, $match)) {
        throw new RuntimeException('Cannot find mobile sidebar function: ' . $name);
    }
    $mobileCode .= $match[0] . "\n";
}
$html = '<!doctype html><html data-theme="light"><head><meta name="viewport" content="width=device-width, initial-scale=1">'
    . '<style>' . $styles . '</style></head><body data-mobile-module="knowledge">'
    . '<div class="knowledge-container"><div class="knowledge-sidebar" id="kbSidebar">'
    . '<div class="sidebar-section"><h3>ZZ Search</h3><div class="search-box"><input value="ZZ filter"></div></div>'
    . '<div class="sidebar-section"><h3>ZZ Folders</h3><div class="kb-folder-tree">'
    . str_repeat('<div class="kb-folder"><span class="kb-folder-name">ZZ Long folder name with nested documentation</span><span class="kb-folder-count">3</span></div>', 80)
    . '</div></div></div>' . $markup . '<div class="knowledge-main"><h2>ZZ Knowledge</h2>'
    . '<input id="selectedArticle" type="checkbox" checked><p>ZZ Article remains selected while resizing.</p>'
    . str_repeat('<p>ZZ Article content</p>', 80) . '</div></div><script>'
    . ($initializer[0] ?? '') . "\n" . $mobileCode . <<<'JS'

const container = document.querySelector('.knowledge-container');
const bar = document.createElement('div');
bar.className = 'mobile-subbar';
bar.style.display = 'none';
document.body.prepend(bar);
const sheet = document.createElement('div');
sheet.className = 'mobile-sheet mobile-sheet-kbopts';
sheet.style.display = 'none';
sheet.innerHTML = '<div class="ms-body"></div>';
document.body.appendChild(sheet);

const storageScenario = new URLSearchParams(location.search).get('storage');
if (storageScenario === 'invalid') localStorage.setItem('knowledge_sidebar_width', 'not-a-number');
if (storageScenario === 'blocked') Object.defineProperty(window, 'localStorage', {get() { throw new Error('ZZ storage blocked'); }});
if (typeof initSidebarResize === 'function') initSidebarResize();
</script></body></html>
JS;

exit(ticketWorkspaceBrowser(['index.html' => $html], ['verify' => function ($ws) {
    $checks = [];
    $check = function ($label, $pass, $detail = null) use (&$checks) {
        $checks[] = ['label' => $label, 'pass' => (bool)$pass, 'detail' => $detail];
    };
    $eval = function ($expression) use ($ws) {
        return json_decode(cdpEvaluate($ws, 'JSON.stringify(' . $expression . ')', 10), true);
    };
    $command = function ($method, $params) use ($ws) {
        return cdpEvaluate($ws, '', 10, ['method' => $method, 'params' => $params]);
    };
    $state = function () use ($eval) {
        return $eval('(() => { const s = document.getElementById("kbSidebarResize"), p = document.querySelector(".knowledge-sidebar"), c = document.querySelector(".knowledge-container"); return {width:p.getBoundingClientRect().width, main:document.querySelector(".knowledge-main").getBoundingClientRect().width, total:c.clientWidth, min:Number(s?.getAttribute("aria-valuemin")), max:Number(s?.getAttribute("aria-valuemax")), now:Number(s?.getAttribute("aria-valuenow")), visible:!!s && getComputedStyle(s).display !== "none", dragging:c.classList.contains("kb-sidebar-resizing"), stored:localStorage.getItem("knowledge_sidebar_width")}; })()');
    };
    $exists = $eval('!!document.getElementById("kbSidebarResize")');
    $check('Knowledge exposes a focusable vertical separator', $exists && $eval('(() => { const s = document.getElementById("kbSidebarResize"); return s.tabIndex === 0 && s.getAttribute("role") === "separator" && s.getAttribute("aria-orientation") === "vertical" && !!s.getAttribute("aria-label"); })()'));
    if (!$exists) return $checks;
    $initial = $state();
    $check('default width stays 280px', $initial['width'] === 280, $initial);
    $drag = function ($delta, $release = true) use ($eval, $ws) {
        $point = $eval('(() => { const r = document.getElementById("kbSidebarResize").getBoundingClientRect(); return {x:r.x+r.width/2,y:r.y+100}; })()');
        $events = [
            ['type' => 'mouseMoved', 'x' => $point['x'], 'y' => $point['y']],
            ['type' => 'mousePressed', 'x' => $point['x'], 'y' => $point['y'], 'button' => 'left', 'clickCount' => 1],
            ['type' => 'mouseMoved', 'x' => $point['x'] + $delta, 'y' => $point['y'], 'button' => 'left', 'buttons' => 1],
        ];
        if ($release) $events[] = ['type' => 'mouseReleased', 'x' => $point['x'] + $delta, 'y' => $point['y'], 'button' => 'left', 'clickCount' => 1];
        // Pointer identity belongs to the DevTools connection; keep the entire gesture on one socket.
        cdpEvaluate($ws, '"dragged"', 10, null, array_map(function ($params) {
            return ['method' => 'Input.dispatchMouseEvent', 'params' => $params];
        }, $events));
    };
    $drag(120);
    $s = $state();
    $check('dragging right widens the sidebar and updates ARIA', $s['width'] === 400 && $s['now'] === 400 && !$s['dragging'], $s);
    $check('width is remembered in this browser', $s['stored'] === '400', $s);
    $reload = function () use ($ws) {
        cdpEvaluate($ws, '"loaded"', 10, null, [
            ['method' => 'Page.enable', 'params' => new stdClass()],
            ['method' => 'Page.reload', 'params' => ['ignoreCache' => true]],
        ]);
    };
    $reload();
    $check('reload restores the saved panel width', $state()['width'] === 400, $state());
    $drag(-160);
    $check('dragging left narrows the sidebar', $state()['width'] === 240, $state());
    $drag(-500);
    $check('drag cannot shrink below 200px', $state()['width'] === 200, $state());
    $drag(1000);
    $check('drag cannot grow beyond 560px', $state()['width'] === 560, $state());
    $key = function ($key) use ($eval) {
        return $eval('(() => { const s = document.getElementById("kbSidebarResize"); s.focus({preventScroll:true}); s.dispatchEvent(new KeyboardEvent("keydown", {key:' . json_encode($key) . ',bubbles:true,cancelable:true})); return Number(s.getAttribute("aria-valuenow")); })()');
    };
    $check('Home and arrow keys resize the panel', $key('Home') === 200 && $key('ArrowRight') === 224 && $key('ArrowLeft') === 200);
    $check('End reaches the permitted maximum', $key('End') === 560);
    $eval('(() => { document.querySelector(".knowledge-container").style.width="900px"; return true; })()');
    usleep(100000);
    $s = $state();
    $check('container resize leaves at least half for articles', $s['width'] === 450 && $s['max'] === 450 && $s['main'] >= 450, $s);
    $eval('(() => { document.querySelector(".knowledge-container").style.width=""; return true; })()');
    usleep(100000);
    $check('widening the window restores the preferred width', $state()['width'] === 560, $state());
    $key('Home');
    $eval('(() => { document.querySelector(".knowledge-sidebar").scrollTop=500; document.querySelector(".knowledge-main").scrollTop=300; return true; })()');
    $drag(80);
    $check('drag handle still works after sidebar scrolling', $state()['width'] === 280, $state());
    $check('resizing preserves search, selection and content scroll', $eval('document.querySelector(".search-box input").value === "ZZ filter" && document.getElementById("selectedArticle").checked && document.querySelector(".knowledge-main").scrollTop === 300'));
    $drag(20, false);
    $eval('(() => { document.getElementById("kbSidebarResize").dispatchEvent(new PointerEvent("pointercancel", {pointerId:1})); return true; })()');
    $check('pointer cancellation clears the drag state', !$state()['dragging'], $state());
    $command('Input.dispatchMouseEvent', ['type' => 'mouseReleased', 'x' => 300, 'y' => 100, 'button' => 'left', 'clickCount' => 1]);
    $eval('(() => { document.querySelector(".knowledge-container").classList.add("sidebar-hover"); document.activeElement.blur(); return true; })()');
    $command('Input.dispatchMouseEvent', ['type' => 'mouseMoved', 'x' => 900, 'y' => 100]);
    usleep(250000);
    $check('hover mode still collapses to its 16px strip', $state()['width'] === 16 && !$state()['visible'], $state());
    $command('Input.dispatchMouseEvent', ['type' => 'mouseMoved', 'x' => 8, 'y' => 100]);
    usleep(250000);
    $check('hovering opens the saved width and exposes the handle', $state()['width'] === 300 && $state()['visible'], $state());
    $drag(140);
    $check('hover mode stays open throughout a drag', $state()['width'] === 440 && !$state()['dragging'], $state());
    $eval('(() => { document.querySelector(".knowledge-container").classList.add("editor-popout"); return true; })()');
    $check('expanded editor hides the splitter', !$state()['visible']);
    $eval('(() => { document.querySelector(".knowledge-container").classList.remove("editor-popout", "sidebar-hover"); return true; })()');
    $mobile = cdpEvaluate($ws, 'new Promise(resolve => setTimeout(() => { sidebarIntoPlace(); sheet.style.display="flex"; resolve(JSON.stringify({hidden:getComputedStyle(document.getElementById("kbSidebarResize")).display === "none", overflow:document.documentElement.scrollWidth > innerWidth, moved:sheet.contains(document.getElementById("kbSidebar")) && bar.contains(document.querySelector(".search-box")), sheetWidth:sheet.querySelector(".knowledge-sidebar").getBoundingClientRect().width})); },100))', 10, null,
        [['method' => 'Emulation.setDeviceMetricsOverride', 'params' => ['width' => 390, 'height' => 844, 'deviceScaleFactor' => 1, 'mobile' => true]]]);
    $mobile = json_decode($mobile, true);
    $check('mobile has no splitter or added horizontal overflow', $mobile['hidden'] && !$mobile['overflow'], $mobile);
    $check('mobile relocation still moves the sidebar and search into their controls', $mobile['moved'] && $mobile['sheetWidth'] <= 390, $mobile);
    $command('Emulation.clearDeviceMetricsOverride', new stdClass());
    $eval('(() => { sidebarBackToPage(); sheet.style.display="none"; document.documentElement.dataset.theme="dark"; return true; })()');
    $check('returning to desktop restores the sidebar ahead of the splitter', $eval('container.firstElementChild.id === "kbSidebar" && container.children[1].id === "kbSidebarResize" && document.getElementById("kbSidebar").contains(document.querySelector(".search-box"))'));
    $check('dark mode retains the resizable panel', $key('ArrowRight') === 464 && $state()['width'] === 464, $state());
    $eval('(() => { history.replaceState(null,"","?storage=invalid"); return true; })()');
    $reload();
    $check('invalid saved width falls back to 280px', $state()['width'] === 280, $state());
    $eval('(() => { history.replaceState(null,"","?storage=blocked"); return true; })()');
    $reload();
    $check('unavailable storage keeps the default and keyboard resizing usable', $eval('document.querySelector(".knowledge-sidebar").getBoundingClientRect().width') === 280 && $key('ArrowRight') === 304);
    $drag(40);
    $check('unavailable storage does not break pointer dragging', $eval('document.querySelector(".knowledge-sidebar").getBoundingClientRect().width') === 344);
    return $checks;
}]));
