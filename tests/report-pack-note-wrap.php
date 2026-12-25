<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Report Packs: a block's notes and messages wrap inside the block (GH #618).
 *
 * The SLA Compliance table's footnote was drawn as ONE line of text, so on a 16:9 slide it ran
 * off the right-hand edge. The same single-line drawing was used for a block's snapshot note and
 * for the uptime and timeline blocks' "nothing to show" messages. This loads the real layout
 * engine (assets/js/report-packs/engine.js) in headless Chrome, measures each case at a narrow
 * width, and checks every line of text ends inside the block and the long ones broke onto more
 * than one line.
 *
 *   php tests/report-pack-note-wrap.php            (no database; needs Chrome - CHROME_BIN or the usual places)
 *   RP_ENGINE=<path to another engine.js> php tests/report-pack-note-wrap.php   (the control: an older engine fails)
 */
chdir(__DIR__ . '/..');
require_once __DIR__ . '/support/ticket-workspace-browser.php';

$engine = getenv('RP_ENGINE') ?: 'assets/js/report-packs/engine.js';
$js = str_replace('</script', '<\/script', (string)file_get_contents($engine));
$long = 'Tickets closed in the period. A target is met when the ticket did not breach it, counted in business hours with the pauses taken out, and tickets with no SLA are counted on their own.';

$page = '<!doctype html><html><body><script>' . $js . '</script><script>
window.measure = () => {
    const E = window.RPEngine;
    if (!E || typeof E.measureBlock !== "function") return JSON.stringify({ error: "measureBlock is not exported" });
    const theme = { font: "courier", size: 9, heading: "#222222", stripe: true };
    const ctx = { labels: { snapshot: ' . json_encode('A snapshot - these figures were taken when the pack was built, not now, and will not change if you open it again later.') . ' } };
    const W = 120;   // mm: a narrow block, the width of half a slide
    const long = ' . json_encode($long) . ';
    const cases = {
        table_note: E.measureBlock({ type: "data", title: "SLA Compliance" }, { data: { kind: "table", columns: [{ key: "a", label: "Priority" }], rows: [{ a: "Low" }], note: long } }, W, theme, ctx),
        snapshot:   E.measureBlock({ type: "data", title: "SLA Compliance" }, { data: { kind: "table", snapshot: true, columns: [{ key: "a", label: "Priority" }], rows: [{ a: "Low" }] } }, W, theme, ctx),
        uptime_empty: E.measureBlock({ type: "data", title: "Uptime" }, { data: { kind: "uptime", services: [], empty: long } }, W, theme, ctx),
        gantt_empty:  E.measureBlock({ type: "data", title: "Timeline" }, { data: { kind: "gantt", rows: [], from: "2026-01-01", to: "2026-12-31", ticks: [], today: null, empty: long } }, W, theme, ctx),
    };
    const out = {};
    for (const k in cases) {
        const texts = (cases[k].draw || []).filter(d => d.k === "text");
        out[k] = { lines: texts.length, overflow: texts.filter(d => d.x + d.w > W + 0.5).map(d => d.text.slice(0, 40)), h: cases[k].h };
    }
    return JSON.stringify(out);
};
</script></body></html>';

$exit = ticketWorkspaceBrowser(['index.html' => $page], ['verify' => function (string $ws): array {
    $r = json_decode(cdpEvaluate($ws, 'measure()', 30), true) ?: [];
    $checks = [];
    $c = function (string $label, bool $pass, $detail = null) use (&$checks) { $checks[] = ['label' => $label, 'pass' => $pass, 'detail' => $detail]; };
    if (isset($r['error'])) { $c('the engine exports measureBlock', false, $r['error']); return $checks; }
    $c('the table footnote stays inside the block (the #618 SLA Compliance note)', isset($r['table_note']) && !$r['table_note']['overflow'], $r['table_note'] ?? null);
    $c('...because it wraps onto more than one line', ($r['table_note']['lines'] ?? 0) >= 5, $r['table_note'] ?? null);   // title + header + row + at least 2 note lines (one line = 4)
    $c('the snapshot note under a title stays inside the block', isset($r['snapshot']) && !$r['snapshot']['overflow'], $r['snapshot'] ?? null);
    $c('the uptime block\'s empty message stays inside the block', isset($r['uptime_empty']) && !$r['uptime_empty']['overflow'], $r['uptime_empty'] ?? null);
    $c('the timeline block\'s empty message stays inside the block', isset($r['gantt_empty']) && !$r['gantt_empty']['overflow'], $r['gantt_empty'] ?? null);
    return $checks;
}]);
exit($exit);
