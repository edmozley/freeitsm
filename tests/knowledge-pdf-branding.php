<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * GH #493: the Knowledge article PDF uses System -> Branding's header and footer, numbers
 * its pages "Page X of Y" with the final total, keeps the article out of both bands on
 * every page, and leaves a clear gap between the logo and the title.
 *
 * Runs the shipped buildArticlePdf() in Chrome against a stand-in for the PDF writer that
 * records every line of text, rule and picture with its page - the layout decisions are
 * the builder's, so that is what is checked. No database or real article data.
 */
require __DIR__ . '/support/ticket-workspace-browser.php';

$root = dirname(__DIR__);
$source = file_get_contents($root . '/assets/js/knowledge.js');
$code = '';
foreach (['buildArticlePdf', 'kbPdfBranding'] as $name) {
    if (!preg_match('/^(?:async )?function ' . preg_quote($name, '/') . '\([^\n]*\).*?^\}/ms', $source, $match)) {
        throw new RuntimeException('Cannot find Knowledge function: ' . $name);
    }
    $code .= $match[0] . "\n";
}

// The page counter follows the reader's language - German as the issue asked.
$langFail = 0;
$de = require $root . '/lang/de/knowledge.php';
$ok = ($de['share']['pdf_page_of'] ?? '') === 'Seite {page} von {pages}';
echo ($ok ? '  PASS ' : '  FAIL ') . "German PDFs say \"Seite X von Y\"\n";
if (!$ok) $langFail++;

$html = '<!doctype html><html><body><pre id="result">RUNNING</pre><script>' . <<<'JS'
window.t = (key, p) => key + (p ? ':' + Object.values(p).join('|') : '');
const formatDate = d => 'F' + d, kbSafeBody = s => s;
let kbBrandingCache = null, branding = {}, currentArticle = null;
window.fetch = async () => ({ json: async () => ({ success: true, branding }) });

// A stand-in for the shared writer: same calls, and a record of where everything went.
let rec, page, pages, inChrome;
function makeDoc() {
    rec = []; page = 1; pages = 1; inChrome = false;
    const doc = {
        internal: { pageSize: { getWidth: () => 210, getHeight: () => 297 } },
        size: 10,
        setFont() { return doc; }, setFontSize(s) { doc.size = s; return doc; }, setTextColor() { return doc; },
        setDrawColor() { return doc; }, setLineWidth() { return doc; }, setFillColor() { return doc; }, link() { return doc; },
        rect() { return doc; },
        getTextWidth: s => String(s).length * doc.size * 0.18,
        splitTextToSize(text, w) {
            const out = []; let line = '';
            for (const word of String(text).split(' ')) {
                const t = line ? line + ' ' + word : word;
                if (doc.getTextWidth(t) > w && line) { out.push(line); line = word; } else line = t;
            }
            if (line) out.push(line);
            return out;
        },
        text(t, x, y, o) {
            (Array.isArray(t) ? t : String(t).split('\n')).forEach((ln, i) =>
                rec.push({ kind: 'text', page, text: ln, x, y: y + i * doc.size * 0.45, size: doc.size, chrome: inChrome, align: o && o.align }));
            return doc;
        },
        line(x1, y1) { rec.push({ kind: 'line', page, y: y1, chrome: inChrome }); return doc; },
        addImage(src, f, x, y, w, h) { rec.push({ kind: 'img', page, x, y, w, h, chrome: inChrome }); return doc; },
        addPage() { pages++; page = pages; return doc; },
        getNumberOfPages: () => pages,
        setPage(n) { page = n; inChrome = true; return doc; },
        autoTable(o) {
            doc.tableMargin = o.margin;
            let y = o.startY;
            for (const row of o.body) {
                if (y + 6 > 297 - o.margin.bottom) { doc.addPage(); y = o.margin.top; }
                y += 6;
                doc.text(row.join(' '), o.margin.left, y);
            }
            doc.lastAutoTable = { finalY: y };
            return doc;
        },
    };
    window.lastDoc = doc;
    return doc;
}
const FitsmPdf = { create: async () => makeDoc() };
JS
    . $code . <<<'JS'
const checks = [], check = (label, pass, detail) => checks.push({label, pass: !!pass, detail});
const PT = 25.4 / 72;
const longBody = Array.from({length: 40}, (_, i) => '<h2>ZZ Section ' + i + '</h2><p>' + 'Words in the article. '.repeat(30) + '</p>').join('')
    + '<table><tr><th>ZZ A</th><th>ZZ B</th></tr>' + Array.from({length: 70}, (_, i) => '<tr><td>ZZ row ' + i + '</td><td>x</td></tr>').join('') + '</table>';
const article = (title, body) => ({ id: 1, title, body, author_name: 'ZZ Author', version: 3,
    created_datetime: '2026-01-01 10:00:00', modified_datetime: '2026-02-02 10:00:00' });
// A wide logo with a tagline-height aspect, as a real one would be.
const cv = document.createElement('canvas'); cv.width = 300; cv.height = 120;
cv.getContext('2d').fillRect(0, 0, 300, 120);
const LOGO = cv.toDataURL('image/png');

(async () => {
    try {
        // ---- 1. The defaults: logo + title in the header; author, version, modified in the footer ----
        branding = { header_left: '{{logo}}', header_center: '{{title}}', header_right: '',
                     footer_left: 'Author: {{author}}', footer_center: '{{version}}', footer_right: 'Modified: {{modified}}' };
        kbBrandingCache = null; window.KB_PDF_LOGO = LOGO;
        currentArticle = article('ZZ A long title that goes on to wrap onto a second line in the PDF because it is long', longBody);
        await buildArticlePdf();
        const total = pages;
        check('a long article runs to several pages', total >= 3, total);
        let everyPage = true, counted = true;
        for (let p = 1; p <= total; p++) {
            const chrome = rec.filter(r => r.page === p && r.chrome);
            const texts = chrome.filter(r => r.kind === 'text').map(r => r.text);
            if (!chrome.some(r => r.kind === 'img') || !texts.some(t => t.startsWith('ZZ A long title'))
                || !texts.includes('Author: ZZ Author') || !texts.includes('knowledge.share.pdf_version:3')
                || !texts.includes('Modified: F2026-02-02 10:00:00')) everyPage = false;
            if (!texts.includes('knowledge.share.pdf_page_of:' + p + '|' + total)) counted = false;
        }
        check('every page carries the Branding header and footer, tokens filled in', everyPage);
        check('every page says "Page X of Y" with the final total', counted);
        const rules = p => rec.filter(r => r.page === p && r.kind === 'line' && r.chrome).map(r => r.y).sort((a, b) => a - b);
        let inside = true, worst = null;
        for (const r of rec.filter(r => !r.chrome && r.kind === 'text')) {
            const [top, bottom] = [rules(r.page)[0], rules(r.page).slice(-1)[0]];
            const capTop = r.y - r.size * PT * 0.75;
            if (capTop < top + 2 || r.y > bottom - 2) { inside = false; worst = r; break; }   // 2mm clear of each rule
        }
        check('no article text comes within 2mm of the header or footer, on any page', inside, worst);
        const m = lastDoc.tableMargin, r1 = rules(1);
        check('a table that crosses pages starts and stops inside the bands', m && m.top > r1[0] && 297 - m.bottom < r1[r1.length - 1], m);
        const logo = rec.find(r => r.page === 1 && r.kind === 'img');
        const title = rec.find(r => r.page === 1 && !r.chrome && r.kind === 'text');
        const gap = (title.y - title.size * PT * 0.75) - (logo.y + logo.h);
        check('a clear gap between the bottom of the logo and the title (at least 6mm)', gap >= 6, gap.toFixed(1) + 'mm');
        check('the footer\'s three boxes are full, so the counter goes under the right one', rec.some(r => r.chrome && r.page === 1 && r.text === 'knowledge.share.pdf_page_of:1|' + total && r.align === 'right'));

        // ---- 2. A slot that names the page itself ----
        branding = Object.assign({}, branding, { footer_center: '{{page}} / {{pages}}' });
        kbBrandingCache = null;
        await buildArticlePdf();
        const t2 = rec.filter(r => r.chrome && r.kind === 'text').map(r => r.text);
        check('{{page}} / {{pages}} where Branding puts them', t2.includes('1 / ' + pages) && t2.includes(pages + ' / ' + pages));
        check('...and then no second counter of its own', !t2.some(t => t.startsWith('knowledge.share.pdf_page_of')));

        // ---- 3. No logo uploaded, every box empty ----
        branding = { header_left: '{{logo}}', header_center: '', header_right: '', footer_left: '', footer_center: '', footer_right: '' };
        kbBrandingCache = null; window.KB_PDF_LOGO = null;
        currentArticle = article('ZZ Short', '<p>One line.</p>');
        await buildArticlePdf();
        const t3 = rec.filter(r => r.kind === 'text').map(r => r.text);
        check('no logo and empty boxes: no picture, no header rule', !rec.some(r => r.kind === 'img') && rec.filter(r => r.kind === 'line' && r.chrome).length === 1);
        check('...no token or placeholder text left behind', !t3.some(t => t.includes('{{')), t3);
        check('...and the counter takes the empty right-hand footer box', rec.some(r => r.chrome && r.text === 'knowledge.share.pdf_page_of:1|1' && r.align === 'right'));

        // ---- 4. Branding could not be read: the PDF still prints ----
        window.fetch = async () => { throw new Error('offline'); };
        kbBrandingCache = null;
        await buildArticlePdf();
        check('Branding unreadable: the PDF still prints, with its page counter', rec.some(r => r.text === 'ZZ Short') && rec.some(r => r.text === 'knowledge.share.pdf_page_of:1|1'));
    } catch (error) {
        check('Knowledge PDF executes: ' + error.message, false);
    }
    document.getElementById('result').textContent = JSON.stringify(checks);
})();
</script></body></html>
JS;

$exit = ticketWorkspaceBrowser(['index.html' => $html]);
exit($exit || $langFail ? 1 : 0);
