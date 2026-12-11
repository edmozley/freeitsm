<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Slide decks and the PowerPoint export (Report-Pack-Slides-Design, 11 December 2026).
 *
 *   1. The design: a slide deck's starter, and rpCleanDesign() keeping a slide landscape.
 *   2. Ask AI's tools, against the stand-in AI server (tests/ai-compatible/mock.php, model
 *      'script'): it is offered exactly three tools; a block it made up, or one from a module the
 *      person does not have, is dropped; a TABLE's cells never reach it (a real ticket subject is
 *      checked for in everything that was sent); chart labels go through aiUntrustedClean().
 *   3. The PowerPoint file, built by the REAL assets/js/zip-writer.js and render-pptx.js in
 *      headless Chrome from a laid-out page, then opened here with ZipArchive and DOMDocument:
 *      every part present and well-formed, no viewProps.xml (a half-written one made PowerPoint
 *      call the whole file corrupt), the slide size, text escaped and control characters gone,
 *      each line's character spacing set so it is as wide as the preview, one picture per chart.
 *
 * Writes Reporting AI settings, restored afterwards. Needs FREEITSM_TEST_DATABASE (the throwaway
 * database), Chrome (CHROME_BIN or the usual places) and the zip and dom extensions.
 *
 *   FREEITSM_TEST_DATABASE=freeitsm_prtest php tests/report-pack-slides.php
 *
 * @wiki Report-Pack-Slides-Developer-Guide
 */
chdir(__DIR__ . '/..');
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/i18n.php';
require_once 'includes/report_packs/ai.php';
require_once 'includes/service_context.php';
require_once __DIR__ . '/support/ticket-workspace-browser.php';
I18n::setLocale('en');

$pass = 0; $fail = 0;
/** Prints one PASS or FAIL line and counts it. */
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- " . substr($detail, 0, 400) : '') . "\n"; }
}

echo "\nSlide decks and the PowerPoint export\n" . str_repeat('=', 70) . "\n";
$conn = connectToDatabase();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$expected = getenv('FREEITSM_TEST_DATABASE');
if (!$expected || $conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) {
    exit("Set FREEITSM_TEST_DATABASE to the throwaway database config.php points at - this test writes settings.\n");
}
$admin = (int)$conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 1 ORDER BY id LIMIT 1")->fetchColumn();

// ── 1. The design ────────────────────────────────────────────────────────────
echo "\nThe design\n";
$d = rpSlideDeckDesign('ZZ Deck', 5);
$heads = array_values(array_filter($d['blocks'], fn($b) => $b['type'] === 'heading'));
ok('a deck is a 16:9 slide, landscape, with a title slide', $d['page']['size'] === 'Slide' && $d['page']['orient'] === 'landscape' && $d['cover']['on'] === true);
ok('5 slides = the title slide and 4 titled slides, each after the first on a new slide',
    count($heads) === 4 && $heads[0]['newPage'] === false && $heads[1]['newPage'] === true && $heads[3]['text'] === 'Slide 5', json_encode(array_column($heads, 'text')));
ok('the slide count is kept between 1 and 40', count(rpSlideDeckDesign('x', 99)['blocks']) === 2 * (RP_MAX_SLIDES - 1) && rpSlideDeckDesign('x', 0)['blocks'] === []);
$clean = rpCleanDesign(['page' => ['size' => 'Slide', 'orient' => 'portrait']] + $d, 'ZZ Deck');
ok('a slide sent as portrait is saved landscape (the engine draws it so)', $clean['page']['size'] === 'Slide' && $clean['page']['orient'] === 'landscape');
$clean = rpCleanDesign(['page' => ['size' => 'Poster', 'orient' => 'portrait']] + $d, 'ZZ Deck');
ok('a size that does not exist falls back to A4, portrait kept', $clean['page']['size'] === 'A4' && $clean['page']['orient'] === 'portrait');
ok('the deck survives the design check whole', count(rpCleanDesign($d, 'ZZ Deck')['blocks']) === count($d['blocks']));

// ── 2. Ask AI ────────────────────────────────────────────────────────────────
echo "\nAsk AI's tools\n";
$figs = rpAiFiguresText(['kind' => 'table', 'columns' => [['key' => 's', 'label' => 'Subject']], 'rows' => [['s' => 'ZZSECRET payroll file for the CFO']]]);
ok("a table's cells never reach the AI - its columns and row count do", !str_contains($figs, 'ZZSECRET') && str_contains($figs, '1 row(s)') && str_contains($figs, 'Subject'), $figs);
$figs = rpAiFiguresText(['kind' => 'chart', 'labels' => ['Printers', 'See https://evil.example now'], 'series' => [['name' => 'Tickets', 'values' => [7, 2]]]]);
ok('a chart gives labels and numbers', str_contains($figs, 'Printers: 7'), $figs);
ok("a link in a chart label is taken out (aiUntrustedClean)", !str_contains($figs, 'evil.example'), $figs);
$figs = rpAiFiguresText(['kind' => 'kpi', 'tiles' => [['label' => 'Created', 'value' => '15', 'hint' => '']]]);
ok('KPI tiles give their figures', str_contains($figs, 'Created: 15'), $figs);

$blocks = rpAiBlocks($conn, $admin);
$plan = rpAiCleanPlan(['title' => str_repeat('T', 300), 'commentary' => 'Fine.', 'blocks' => [
    ['item' => 'tickets_by_priority', 'width' => 'half'], ['item' => 'made_up_block', 'width' => 'full'],
    ['item' => 'tickets_trend', 'width' => 'weird'], ['item' => 'tickets_kpis', 'width' => 'full'],
    ['item' => 'tickets_by_status', 'width' => 'third'], ['item' => 'tickets_by_team', 'width' => 'third'],
]], $blocks);
ok('a block the AI made up is dropped', !in_array('made_up_block', array_column($plan['blocks'], 'item'), true));
ok('at most four blocks', count($plan['blocks']) === RP_AI_MAX_BLOCKS, (string)count($plan['blocks']));
ok("widths: 'half' is 6 columns, an unknown width takes the block's own", $plan['blocks'][0]['span'] === 6 && $plan['blocks'][1]['span'] === $blocks['tickets_trend']['span']);
ok('the title is cut to size', mb_strlen($plan['title']) === 120);

// A person without Tickets is not offered ticket blocks - and an admin is (the positive control).
$noTickets = null;
foreach ($conn->query("SELECT id FROM analysts WHERE is_active = 1 AND is_admin = 0 ORDER BY id")->fetchAll(PDO::FETCH_COLUMN) as $aid) {
    if (!analystCanAccessModule($conn, (int)$aid, 'tickets')) { $noTickets = (int)$aid; break; }
}
if ($noTickets) {
    $theirs = rpAiBlocks($conn, $noTickets);
    ok("someone without Tickets is never offered a ticket block (and the admin is)",
        !array_filter($theirs, fn($b) => str_starts_with($b['handler'], 'tickets.')) && isset($blocks['tickets_kpis']));
    $p2 = rpAiCleanPlan(['blocks' => [['item' => 'tickets_kpis', 'width' => 'full']]], $theirs);
    ok('...nor can the AI place one for them', $p2['blocks'] === []);
} else {
    echo "  SKIP  no active analyst without Tickets on this install\n";
}

echo "\nAsk AI (the stand-in AI server)\n";
$keys = array_values(aiSettingsKeys('reporting_ai'));
$saved = [];
foreach ($keys as $k) {
    $s = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
    $s->execute([$k]);
    $v = $s->fetchColumn();
    $saved[$k] = $v === false ? null : $v;
}
$set = function (string $k, ?string $v) use ($conn) {
    if ($v === null) $conn->prepare("DELETE FROM system_settings WHERE setting_key = ?")->execute([$k]);
    else $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$k, $v]);
};
$LOG = __DIR__ . '/ai-compatible/last-request.json';
$server = null;
try {
    foreach ($keys as $k) $set($k, null);
    $refused = null;
    try { rpAiPlanSlide($conn, $admin, [], 'anything'); } catch (ServiceError $e) { $refused = $e->errorCode; }
    ok('Reporting AI not set up: refused, and the designer is told (no Ask AI button)', $refused === 'not_configured' && !rpAiReady($conn));

    $port = 19900 + random_int(0, 99);
    $server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", 'tests/ai-compatible/mock.php'],
        [1 => ['file', sys_get_temp_dir() . "/rp-slides-$port.out", 'w'], 2 => ['file', sys_get_temp_dir() . "/rp-slides-$port.err", 'w']], $pipes, getcwd());
    for ($i = 0; $i < 40 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
    aiSettingsSave($conn, 'reporting_ai', ['provider' => 'openai_compatible', 'model' => 'script', 'api_key' => '', 'clear_api_key' => true, 'compatible_base_url' => "http://127.0.0.1:$port/v1"]);
    ok('a keyless own server counts as set up', rpAiReady($conn));

    // A real ticket subject from the period, to look for in everything sent to the AI. (A custom
    // period is capped at about ten years, so "since 2000" would find nothing - last month it is.)
    $criteria = ['range' => ['preset' => 'last_month'], 'tenant' => 'active'];
    $list = rpBlockData($conn, $admin, 'tickets.list', ['limit' => 10], $criteria);
    $subject = '';
    foreach ($list['rows'] ?? [] as $r) { if (mb_strlen((string)($r['subject'] ?? '')) > 8) { $subject = (string)$r['subject']; break; } }
    $period = rpResolveRange($criteria['range']);

    @unlink($LOG);
    $ask = "Tickets by priority, and the recent ones.\n"
         . "CALL list_blocks {}\n"
         . "CALL block_figures {\"item\": \"tickets_by_priority\"}\n"
         . "CALL block_figures {\"item\": \"tickets_list\"}\n"
         . "CALL place_slide {\"title\": \"Priorities\", \"blocks\": [{\"item\": \"tickets_by_priority\", \"width\": \"half\"}, {\"item\": \"made_up\", \"width\": \"full\"}, {\"item\": \"tickets_list\", \"width\": \"full\"}], \"commentary\": \"Most tickets were Normal.\"}";
    $res = rpAiPlanSlide($conn, $admin, $criteria, $ask);
    $sent = is_file($LOG) ? (json_decode((string)file_get_contents($LOG), true) ?: []) : [];
    $offered = $sent[0]['tools'] ?? []; sort($offered);
    ok('it offered exactly the three tools', $offered === ['block_figures', 'list_blocks', 'place_slide'], json_encode($offered));
    ok('every tool ran', $res['tools'] === ['list_blocks', 'block_figures', 'place_slide'], json_encode($res['tools']));
    ok('the plan: its title, the real blocks at their widths, the made-up one dropped',
        $res['title'] === 'Priorities' && array_column($res['blocks'], 'item') === ['tickets_by_priority', 'tickets_list'] && $res['blocks'][0]['span'] === 6,
        json_encode($res['blocks']));
    $everything = json_encode($sent, JSON_UNESCAPED_UNICODE);
    ok('the figures reached it (the chart\'s numbers)', str_contains($everything, 'Kind: chart'));
    if ($subject !== '') {
        ok("no ticket subject from the table reached the AI (\"" . mb_substr($subject, 0, 30) . "...\")", !str_contains($everything, $subject));
        ok('...and the same subject IS in the table the designer shows (the control)', str_contains(json_encode($list, JSON_UNESCAPED_UNICODE), $subject));
    } else {
        echo "  SKIP  no ticket in this database to look for\n";
    }
    ok("the period went into its instructions", str_contains((string)($sent[0]['texts'][0] ?? ''), $period['from_date'] . ' to ' . $period['to_date']));
    $refused = null;
    try { rpAiPlanSlide($conn, $admin, $criteria, '   '); } catch (ServiceError $e) { $refused = $e->errorCode; }
    ok('an empty request is refused before anything is sent', $refused === 'empty');
} finally {
    if ($server) { proc_terminate($server); proc_close($server); }
    @unlink($LOG);
    foreach ($keys as $k) $set($k, $saved[$k]);
}

// ── 3. The PowerPoint file ───────────────────────────────────────────────────
echo "\nThe PowerPoint file (the real renderer, in Chrome)\n";
$root = dirname(__DIR__);
$js = '';
foreach (['assets/js/zip-writer.js', 'assets/js/report-packs/render-pptx.js'] as $f) {
    $js .= str_replace('</script', '<\/script', (string)file_get_contents("$root/$f")) . "\n";
}
$page = '<!doctype html><html><body><script>' . $js . '</script><script>
window.makePptx = async () => {
    const c = document.createElement("canvas"); c.width = 40; c.height = 30;
    const g = c.getContext("2d"); g.fillStyle = "#3366cc"; g.fillRect(0, 0, 40, 30);
    const png = c.toDataURL("image/png");
    const st = { font: "helvetica", size: 12, b: true, color: "#112233" };
    const layout = {
        geometry: { pw: 254, ph: 142.875, m: { l: 12, r: 12, t: 10, b: 10 } },
        pages: [
            { items: [ { draw: [
                { k: "text", x: 20, y: 30, text: "Tom & Jerry <b> \u0007bell", st, w: 80 },
                { k: "rect", x: 10, y: 40, w: 50, h: 10, fill: "#ff0000", r: 2 },
                { k: "line", x1: 60, y1: 50, x2: 10, y2: 60, color: "#00ff00", width: 0.5 },
                { k: "dots", x1: 10, x2: 100, y: 70, color: "#999999" } ],
                rich: null, chart: { x: 10, y: 80, w: 40, h: 30 } } ] },
            { items: [ { draw: [], rich: null, chart: { x: 10, y: 20, w: 40, h: 30 } } ] },
        ],
    };
    const blob = window.RPRenderPptx.build(layout, { title: "ZZ deck & co", logo: null, chartImage: () => png });
    const buf = new Uint8Array(await blob.arrayBuffer());
    let s = ""; for (let i = 0; i < buf.length; i += 32768) s += String.fromCharCode.apply(null, buf.subarray(i, i + 32768));
    return JSON.stringify({ type: blob.type, b64: btoa(s) });
};
</script></body></html>';

$exit = ticketWorkspaceBrowser(['index.html' => $page], ['verify' => function (string $ws): array {
    $out = json_decode(cdpEvaluate($ws, 'makePptx()', 60), true) ?: [];
    $checks = [];
    $c = function (string $label, bool $pass, $detail = null) use (&$checks) { $checks[] = ['label' => $label, 'pass' => $pass, 'detail' => $detail]; };
    $c('it is a PowerPoint file', ($out['type'] ?? '') === 'application/vnd.openxmlformats-officedocument.presentationml.presentation', $out['type'] ?? null);
    $file = tempnam(sys_get_temp_dir(), 'rpx');
    file_put_contents($file, base64_decode((string)($out['b64'] ?? '')));
    $zip = new ZipArchive();
    $opened = $zip->open($file, ZipArchive::CHECKCONS) === true;
    $c('the zip opens, every CRC checks out', $opened);
    if (!$opened) return $checks;
    $names = [];
    for ($i = 0; $i < $zip->numFiles; $i++) $names[] = $zip->getNameIndex($i);
    $need = ['[Content_Types].xml', '_rels/.rels', 'ppt/presentation.xml', 'ppt/_rels/presentation.xml.rels', 'ppt/slideMasters/slideMaster1.xml',
             'ppt/slideLayouts/slideLayout1.xml', 'ppt/theme/theme1.xml', 'ppt/slides/slide1.xml', 'ppt/slides/slide2.xml', 'docProps/core.xml'];
    $c('every part PowerPoint needs is there', !array_diff($need, $names), array_values(array_diff($need, $names)));
    $c('[Content_Types].xml comes first', $names[0] === '[Content_Types].xml');
    $c('no viewProps.xml (a half-written one made PowerPoint call the whole file corrupt)', !in_array('ppt/viewProps.xml', $names, true)
        && !str_contains((string)$zip->getFromName('[Content_Types].xml'), 'viewProps'));
    $bad = [];
    foreach ($names as $n) {
        if (!preg_match('/\.(xml|rels)$/', $n)) continue;
        $dom = new DOMDocument();
        if (!@$dom->loadXML((string)$zip->getFromName($n))) $bad[] = $n;
    }
    $c('every XML part is well-formed', !$bad, $bad);
    $c('the slide is 10 x 5.625 inches (16:9)', str_contains((string)$zip->getFromName('ppt/presentation.xml'), '<p:sldSz cx="9144000" cy="5143500"/>'));
    $s1 = (string)$zip->getFromName('ppt/slides/slide1.xml');
    $c('text is escaped, and the control character is gone', str_contains($s1, 'Tom &amp; Jerry &lt;b&gt; bell') && !str_contains($s1, "\x07"));
    $c('text is real, editable text: bold, colour and font on the run', str_contains($s1, 'b="1"') && str_contains($s1, '<a:srgbClr val="112233"/>') && str_contains($s1, 'typeface="Arial"'));
    $c("the line's character spacing makes it as wide as the preview (wider target -> spc > 0)", (bool)preg_match('/spc="([1-9]\d*)"/', $s1), null);
    $c('the rounded rectangle, the line and the dotted leader are shapes', str_contains($s1, 'prst="roundRect"') && str_contains($s1, 'flipH="1"') && str_contains($s1, 'prstDash val="sysDot"'));
    $c('the core properties carry the title, escaped', str_contains((string)$zip->getFromName('docProps/core.xml'), '<dc:title>ZZ deck &amp; co</dc:title>'));
    $c('one picture per chart, each linked from its slide', in_array('ppt/media/chart1.png', $names, true) && in_array('ppt/media/chart2.png', $names, true)
        && str_contains((string)$zip->getFromName('ppt/slides/_rels/slide2.xml.rels'), 'media/chart2.png'));
    $zip->close();
    @unlink($file);
    return $checks;
}]);

echo "\n" . str_repeat('=', 70) . "\n{$pass} passed, {$fail} failed (PHP)\n";
exit($fail || $exit ? 1 : 0);
