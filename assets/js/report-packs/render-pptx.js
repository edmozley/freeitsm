/**
 * Report Packs - draw the engine's pages into a PowerPoint file, one page per slide
 * (Report-Pack-Slides-Design, 11 December 2026).
 *
 * The third twin of render-svg.js and render-pdf.js: the same primitives, at the same
 * positions, in the same order - so the slides match the designer, which is the preview.
 *
 *   text        one PowerPoint text box per LINE, its words as styled runs - real text,
 *               editable in PowerPoint. Never one box per paragraph: PowerPoint would then
 *               re-wrap it with its own fonts and the lines would stop matching the preview.
 *   rect, line  real PowerPoint shapes (table fills, rules, KPI tiles, uptime bars)
 *   dots        a dotted line (the contents page's leaders)
 *   charts      pictures at print resolution, as in the PDF (native charts: a later stage)
 *   the logo    stored ONCE in ppt/media and referenced from every slide that shows it
 *
 * Fonts: the engine measures with the PDF's Noto fonts; PowerPoint is given Arial, Times New
 * Roman and Courier New, which every computer has. Arial is about 7% NARROWER than Noto Sans,
 * so a line would end short of where the preview ends it - centred titles a little left,
 * right-aligned page numbers off the margin. Each line is therefore measured again in the
 * PowerPoint font and its character spacing set to make up exactly the difference - see
 * fitSpacing(). Text in any language prints - PowerPoint falls back to the
 * viewer's own fonts for Chinese, Japanese, Korean, Arabic and the rest.
 *
 * The file is a zip of XML parts, written by assets/js/zip-writer.js; nothing is sent to the
 * server.
 *
 * @wiki Report-Pack-Slides-Developer-Guide
 */
(function () {
    'use strict';

    const PT = 25.4 / 72;            // mm per point
    const EMU = 36000;               // EMU per mm
    const FONTS = { helvetica: 'Arial', times: 'Times New Roman', courier: 'Courier New' };

    // TRAP: where a single-line text box puts its baseline. PowerPoint draws the first line's
    // baseline this many font-sizes below the top of a box with no insets (Arial's ascent at
    // 100% line spacing). The engine gives a BASELINE, so the box's top is baseline - this;
    // change it only after comparing an exported slide with the designer.
    const ASCENT = 0.905;

    /** Millimetres to EMU, rounded - every coordinate in the XML is a whole number of EMU. */
    const emu = mm => Math.round((+mm || 0) * EMU);

    /** A #rrggbb colour as the six hex digits PowerPoint wants, or null when it is not one. */
    function hex(c) {
        const m = /^#?([0-9a-f]{6})$/i.exec(c || '');
        return m ? m[1].toUpperCase() : null;
    }

    /**
     * Text made safe for XML: the five special characters escaped, and the characters XML 1.0
     * may not hold at all (control characters, lone surrogates) dropped - one of those makes
     * PowerPoint refuse the whole file as damaged.
     */
    function xml(s) {
        return String(s == null ? '' : s)
            .replace(/[\u0000-\u0008\u000B\u000C\u000E-\u001F￾￿]/g, '')
            .replace(/[\uD800-\uDBFF](?![\uDC00-\uDFFF])|(^|[^\uD800-\uDBFF])[\uDC00-\uDFFF]/g, '$1')
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    /** The bytes of a data: URL (the chart pictures and the logo). */
    function dataUrlBytes(url) {
        const b64 = String(url).split(',')[1] || '';
        const bin = atob(b64);
        const out = new Uint8Array(bin.length);
        for (let i = 0; i < bin.length; i++) out[i] = bin.charCodeAt(i);
        return out;
    }

    let measureCtx = null;
    /** The width (mm) of some text in the font PowerPoint will use, measured by the browser. */
    function officeWidth(text, st) {
        if (!measureCtx) measureCtx = document.createElement('canvas').getContext('2d');
        measureCtx.font = `${st.i ? 'italic ' : ''}${st.b ? 'bold ' : ''}100px "${FONTS[st.font] || 'Arial'}"`;
        return measureCtx.measureText(text).width / 100 * (st.size || 10) * PT;
    }

    /**
     * The character spacing (hundredths of a point; positive = looser, negative = tighter) that
     * makes a line of runs as wide in PowerPoint's font as the engine measured it for the preview,
     * so the line starts AND ends where the preview has it. 0 when it is already within 0.2%.
     * Capped at 1.5 pt per letter either way: a line that far out is left as it is rather than
     * stretched or squashed out of shape.
     *
     * TRAP: PowerPoint adds the spacing after every character, the last one included, so the
     * difference is shared over all of them, not chars - 1.
     */
    function fitSpacing(runs, target) {
        const chars = runs.reduce((n, r) => n + [...r.text].length, 0);
        if (chars < 2 || !(target > 0)) return 0;
        const actual = runs.reduce((w, r) => w + officeWidth(r.text, r.st), 0);
        if (Math.abs(actual - target) <= target * 0.002) return 0;
        const perChar = (target - actual) / chars / PT;   // points per character
        return Math.round(Math.max(-1.5, Math.min(1.5, perChar)) * 100);
    }

    /** The run properties (<a:rPr>) for one engine run style. Child order is the schema's. */
    function rPr(st, spc) {
        const sz = Math.max(100, Math.min(400000, Math.round((st.size || 10) * 100)));
        let a = ` lang="en-GB" sz="${sz}"`;
        if (spc) a += ` spc="${spc}"`;
        if (st.b) a += ' b="1"';
        if (st.i) a += ' i="1"';
        if (st.u) a += ' u="sng"';
        if (st.s) a += ' strike="sngStrike"';
        const face = FONTS[st.font] || 'Arial';
        return `<a:rPr${a} dirty="0">`
            + `<a:solidFill><a:srgbClr val="${hex(st.color) || '222222'}"/></a:solidFill>`
            + (hex(st.hl) ? `<a:highlight><a:srgbClr val="${hex(st.hl)}"/></a:highlight>` : '')
            + `<a:latin typeface="${face}"/><a:cs typeface="${face}"/>`
            + `</a:rPr>`;
    }

    /**
     * Builds the slides. Everything is collected per slide as XML strings; ids are numbered per
     * slide (PowerPoint wants them unique within a slide, nothing more).
     */
    function makeSlide() {
        let id = 1;
        const shapes = [];
        const rels = [];   // {rid, target}
        const nextId = () => ++id;

        /** A text box holding one line of runs: [{text, st}] at a baseline, from x, width w (mm). */
        function textLine(x, baseline, w, runs) {
            runs = runs.filter(r => r.text !== '');
            if (!runs.length) return;
            const size = Math.max(...runs.map(r => r.st.size || 10));
            const top = baseline - size * PT * ASCENT;
            const h = size * PT * 1.25;
            const spc = fitSpacing(runs, w);
            const body = runs.map(r => `<a:r>${rPr(r.st, spc)}<a:t>${xml(r.text)}</a:t></a:r>`).join('');
            const n = nextId();
            shapes.push(
                `<p:sp><p:nvSpPr><p:cNvPr id="${n}" name="Text ${n}"/><p:cNvSpPr txBox="1"/><p:nvPr/></p:nvSpPr>`
                + `<p:spPr><a:xfrm><a:off x="${emu(x)}" y="${emu(top)}"/><a:ext cx="${Math.max(1, emu(w * 1.02 + 0.5))}" cy="${Math.max(1, emu(h))}"/></a:xfrm>`
                + `<a:prstGeom prst="rect"><a:avLst/></a:prstGeom><a:noFill/></p:spPr>`
                + `<p:txBody><a:bodyPr wrap="none" lIns="0" tIns="0" rIns="0" bIns="0" anchor="t" rtlCol="0"><a:noAutofit/></a:bodyPr><a:lstStyle/>`
                + `<a:p><a:pPr><a:lnSpc><a:spcPct val="100000"/></a:lnSpc><a:spcBef><a:spcPts val="0"/></a:spcBef><a:spcAft><a:spcPts val="0"/></a:spcAft></a:pPr>${body}</a:p></p:txBody></p:sp>`);
        }

        /** A rectangle, filled and/or outlined, square or rounded (mm). */
        function rect(d) {
            const fill = d.fill && d.fill !== 'none' ? hex(d.fill) : null;
            const stroke = d.stroke ? hex(d.stroke) : null;
            if (!fill && !stroke) return;
            const w = Math.max(0, d.w), h = Math.max(0, d.h);
            const round = d.r && Math.min(w, h) > 0;
            const geom = round
                ? `<a:prstGeom prst="roundRect"><a:avLst><a:gd name="adj" fmla="val ${Math.min(50000, Math.round(d.r / Math.min(w, h) * 100000))}"/></a:avLst></a:prstGeom>`
                : `<a:prstGeom prst="rect"><a:avLst/></a:prstGeom>`;
            const n = nextId();
            shapes.push(
                `<p:sp><p:nvSpPr><p:cNvPr id="${n}" name="Shape ${n}"/><p:cNvSpPr/><p:nvPr/></p:nvSpPr>`
                + `<p:spPr><a:xfrm><a:off x="${emu(d.x)}" y="${emu(d.y)}"/><a:ext cx="${emu(w)}" cy="${emu(h)}"/></a:xfrm>${geom}`
                + (fill ? `<a:solidFill><a:srgbClr val="${fill}"/></a:solidFill>` : '<a:noFill/>')
                + (stroke ? `<a:ln w="${emu(0.25)}"><a:solidFill><a:srgbClr val="${stroke}"/></a:solidFill>${d.dash ? '<a:prstDash val="dash"/>' : ''}</a:ln>` : '<a:ln><a:noFill/></a:ln>')
                + `</p:spPr></p:sp>`);
        }

        /** A straight line from (x1, y1) to (x2, y2) (mm), optionally dotted. */
        function line(x1, y1, x2, y2, colour, width, dotted) {
            const n = nextId();
            const fh = x2 < x1, fv = y2 < y1;
            shapes.push(
                `<p:cxnSp><p:nvCxnSpPr><p:cNvPr id="${n}" name="Line ${n}"/><p:cNvCxnSpPr/><p:nvPr/></p:nvCxnSpPr>`
                + `<p:spPr><a:xfrm${fh ? ' flipH="1"' : ''}${fv ? ' flipV="1"' : ''}><a:off x="${emu(Math.min(x1, x2))}" y="${emu(Math.min(y1, y2))}"/>`
                + `<a:ext cx="${emu(Math.abs(x2 - x1))}" cy="${emu(Math.abs(y2 - y1))}"/></a:xfrm><a:prstGeom prst="line"><a:avLst/></a:prstGeom>`
                + `<a:ln w="${Math.max(1, emu(width || 0.25))}"${dotted ? ' cap="rnd"' : ''}><a:solidFill><a:srgbClr val="${hex(colour) || '333333'}"/></a:solidFill>${dotted ? '<a:prstDash val="sysDot"/>' : ''}</a:ln>`
                + `</p:spPr></p:cxnSp>`);
        }

        /** A picture already in ppt/media, at (x, y) sized w x h (mm). */
        function picture(target, x, y, w, h, name) {
            let rel = rels.find(r => r.target === target);
            if (!rel) { rel = { rid: 'rId' + (rels.length + 2), target }; rels.push(rel); }   // rId1 is the layout
            const n = nextId();
            shapes.push(
                `<p:pic><p:nvPicPr><p:cNvPr id="${n}" name="${xml(name)} ${n}"/><p:cNvPicPr><a:picLocks noChangeAspect="1"/></p:cNvPicPr><p:nvPr/></p:nvPicPr>`
                + `<p:blipFill><a:blip r:embed="${rel.rid}"/><a:stretch><a:fillRect/></a:stretch></p:blipFill>`
                + `<p:spPr><a:xfrm><a:off x="${emu(x)}" y="${emu(y)}"/><a:ext cx="${emu(w)}" cy="${emu(h)}"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></p:spPr></p:pic>`);
        }

        /** The slide's XML part. */
        function xmlPart() {
            return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                + '<p:sld xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main">'
                + '<p:cSld><p:spTree><p:nvGrpSpPr><p:cNvPr id="1" name=""/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr>'
                + '<p:grpSpPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="0" cy="0"/><a:chOff x="0" y="0"/><a:chExt cx="0" cy="0"/></a:xfrm></p:grpSpPr>'
                + shapes.join('')
                + '</p:spTree></p:cSld><p:clrMapOvr><a:masterClrMapping/></p:clrMapOvr></p:sld>';
        }

        /** The slide's relationships: its layout, then its pictures. */
        function relsPart() {
            return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                + '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                + '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slideLayout" Target="../slideLayouts/slideLayout1.xml"/>'
                + rels.map(r => `<Relationship Id="${r.rid}" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="../media/${r.target}"/>`).join('')
                + '</Relationships>';
        }

        return { textLine, rect, line, picture, xmlPart, relsPart };
    }

    /**
     * Turns one laid-out line of rich text into runs, putting back the spaces the engine left out
     * as gaps between words (a gap wider than a hair is a space).
     */
    function lineRuns(items) {
        const runs = [];
        let prevEnd = null;
        items.forEach(it => {
            const gap = prevEnd !== null && it.x - prevEnd > 0.05;
            const last = runs[runs.length - 1];
            const text = (gap ? ' ' : '') + it.text;
            if (last && last.st === it.st) last.text += text;
            else runs.push({ text, st: it.st });
            prevEnd = it.x + it.w;
        });
        return runs;
    }

    /** Draws laid-out rich text (header, footer, cover, text blocks): the logo pictures, list markers and lines. */
    function drawRich(slide, rich, logoTarget) {
        if (!rich || !rich.L) return;
        const { L, x, y } = rich;
        L.images.forEach(im => { if (logoTarget) slide.picture(logoTarget, x + im.x, y + im.y, im.w, im.h, 'Logo'); });
        L.lines.forEach(ln => {
            if (ln.marker) slide.textLine(x + ln.marker.x, y + ln.baseline, ln.marker.text.length * 3, [{ text: ln.marker.text, st: ln.marker.st }]);
            if (!ln.items.length) return;
            // Highlights, underlines and strike-throughs are the runs' own - PowerPoint draws them.
            const first = ln.items[0], last = ln.items[ln.items.length - 1];
            slide.textLine(x + first.x, y + ln.baseline, last.x + last.w - first.x, lineRuns(ln.items));
        });
    }

    /** Draws one engine primitive onto a slide. */
    function drawPrim(slide, d) {
        switch (d.k) {
            case 'text': slide.textLine(d.x, d.y, d.w, [{ text: String(d.text), st: d.st }]); break;
            case 'rect': slide.rect(d); break;
            case 'line': slide.line(d.x1, d.y1, d.x2, d.y2, d.color, d.width, false); break;
            case 'dots': if (d.x2 > d.x1) slide.line(d.x1, d.y, d.x2, d.y, d.color, 0.3, true); break;
        }
    }

    // ── The package's fixed parts ────────────────────────────────────────────

    const NS_P = 'xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"';
    const XML_HEAD = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
    const REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/';

    /** A theme: Office's colours, Arial for headings and body, and the minimum of fill, line and effect styles the schema requires. */
    function themeXml() {
        const fills = '<a:solidFill><a:schemeClr val="phClr"/></a:solidFill>'.repeat(3);
        const lines = '<a:ln w="9525"><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:ln>'.repeat(3);
        const effects = '<a:effectStyle><a:effectLst/></a:effectStyle>'.repeat(3);
        const c = (n, v) => `<a:${n}><a:srgbClr val="${v}"/></a:${n}>`;
        return XML_HEAD + '<a:theme xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" name="FreeITSM"><a:themeElements>'
            + '<a:clrScheme name="FreeITSM"><a:dk1><a:sysClr val="windowText" lastClr="000000"/></a:dk1><a:lt1><a:sysClr val="window" lastClr="FFFFFF"/></a:lt1>'
            + c('dk2', '1F3864') + c('lt2', 'E7E6E6') + c('accent1', '4472C4') + c('accent2', 'ED7D31') + c('accent3', 'A5A5A5') + c('accent4', 'FFC000')
            + c('accent5', '5B9BD5') + c('accent6', '70AD47') + c('hlink', '0563C1') + c('folHlink', '954F72') + '</a:clrScheme>'
            + '<a:fontScheme name="FreeITSM"><a:majorFont><a:latin typeface="Arial"/><a:ea typeface=""/><a:cs typeface=""/></a:majorFont>'
            + '<a:minorFont><a:latin typeface="Arial"/><a:ea typeface=""/><a:cs typeface=""/></a:minorFont></a:fontScheme>'
            + `<a:fmtScheme name="FreeITSM"><a:fillStyleLst>${fills}</a:fillStyleLst><a:lnStyleLst>${lines}</a:lnStyleLst>`
            + `<a:effectStyleLst>${effects}</a:effectStyleLst><a:bgFillStyleLst>${fills}</a:bgFillStyleLst></a:fmtScheme>`
            + '</a:themeElements><a:objectDefaults/><a:extraClrSchemeLst/></a:theme>';
    }

    /** The one slide master: a white background and the standard colour mapping. */
    function masterXml() {
        return XML_HEAD + `<p:sldMaster ${NS_P}><p:cSld><p:bg><p:bgRef idx="1001"><a:schemeClr val="bg1"/></p:bgRef></p:bg>`
            + '<p:spTree><p:nvGrpSpPr><p:cNvPr id="1" name=""/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr><p:grpSpPr/></p:spTree></p:cSld>'
            + '<p:clrMap bg1="lt1" tx1="dk1" bg2="lt2" tx2="dk2" accent1="accent1" accent2="accent2" accent3="accent3" accent4="accent4" accent5="accent5" accent6="accent6" hlink="hlink" folHlink="folHlink"/>'
            + '<p:sldLayoutIdLst><p:sldLayoutId id="2147483649" r:id="rId1"/></p:sldLayoutIdLst></p:sldMaster>';
    }

    /** The one layout every slide uses: Blank - everything on a slide is placed by the engine. */
    function layoutXml() {
        return XML_HEAD + `<p:sldLayout ${NS_P} type="blank" preserve="1"><p:cSld name="Blank">`
            + '<p:spTree><p:nvGrpSpPr><p:cNvPr id="1" name=""/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr><p:grpSpPr/></p:spTree></p:cSld>'
            + '<p:clrMapOvr><a:masterClrMapping/></p:clrMapOvr></p:sldLayout>';
    }

    /** A relationships part from [type, target] pairs, numbered rId1, rId2... */
    function relsXml(list) {
        return XML_HEAD + '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            + list.map(([type, target], i) => `<Relationship Id="rId${i + 1}" Type="${type.startsWith('http') ? type : REL + type}" Target="${target}"/>`).join('')
            + '</Relationships>';
    }

    /**
     * Build the PowerPoint file. layout = RPEngine.paginate(...) result.
     * opts: {title, logo: {dataUrl}|null, chartImage(item) -> PNG dataURL}
     * Returns a Blob (application/vnd.openxmlformats-officedocument.presentationml.presentation).
     */
    function build(layout, opts) {
        const G = layout.geometry;
        const zip = window.FitsmZip.create();
        const media = [];          // [name, bytes]
        const logoTarget = opts.logo && opts.logo.dataUrl ? 'logo.png' : null;
        if (logoTarget) media.push([logoTarget, dataUrlBytes(opts.logo.dataUrl)]);
        let chartN = 0;

        const slides = layout.pages.map(pg => {
            const s = makeSlide();
            if (pg.headerRich) {
                drawRich(s, pg.headerRich, logoTarget);
                if (pg.headerRule) s.line(G.m.l, pg.headerRule.y, G.pw - G.m.r, pg.headerRule.y, '#333333', 0.3, false);
            }
            if (pg.footerRich) {
                drawRich(s, pg.footerRich, logoTarget);
                if (pg.footerRule) s.line(G.m.l, pg.footerRule.y, G.pw - G.m.r, pg.footerRule.y, '#bbbbbb', 0.25, false);
            }
            if (pg.coverRich) drawRich(s, pg.coverRich, logoTarget);
            if (pg.toc) pg.toc.forEach(d => drawPrim(s, d));
            pg.items.forEach(it => {
                it.draw.forEach(d => drawPrim(s, d));
                if (it.rich) drawRich(s, it.rich, logoTarget);
                if (it.chart) {
                    const url = opts.chartImage(it);
                    if (url) {
                        const name = 'chart' + (++chartN) + '.png';
                        media.push([name, dataUrlBytes(url)]);
                        s.picture(name, it.chart.x, it.chart.y, it.chart.w, it.chart.h, 'Chart');
                    }
                }
            });
            return s;
        });

        const n = slides.length;
        const cx = emu(G.pw), cy = emu(G.ph);

        zip.add('[Content_Types].xml', XML_HEAD
            + '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            + '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            + '<Default Extension="xml" ContentType="application/xml"/>'
            + '<Default Extension="png" ContentType="image/png"/>'
            + '<Override PartName="/ppt/presentation.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.presentation.main+xml"/>'
            + '<Override PartName="/ppt/slideMasters/slideMaster1.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.slideMaster+xml"/>'
            + '<Override PartName="/ppt/slideLayouts/slideLayout1.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.slideLayout+xml"/>'
            + '<Override PartName="/ppt/theme/theme1.xml" ContentType="application/vnd.openxmlformats-officedocument.theme+xml"/>'
            + '<Override PartName="/ppt/presProps.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.presProps+xml"/>'
            + '<Override PartName="/ppt/tableStyles.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.tableStyles+xml"/>'
            + '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
            + '<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>'
            + slides.map((_, i) => `<Override PartName="/ppt/slides/slide${i + 1}.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.slide+xml"/>`).join('')
            + '</Types>');

        zip.add('_rels/.rels', relsXml([
            ['officeDocument', 'ppt/presentation.xml'],
            ['http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties', 'docProps/core.xml'],
            ['extended-properties', 'docProps/app.xml'],
        ]));

        const now = new Date().toISOString().replace(/\.\d+Z$/, 'Z');
        zip.add('docProps/core.xml', XML_HEAD
            + '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:dcmitype="http://purl.org/dc/dcmitype/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            + `<dc:title>${xml(opts.title || 'Report')}</dc:title><dc:creator>FreeITSM</dc:creator>`
            + `<dcterms:created xsi:type="dcterms:W3CDTF">${now}</dcterms:created><dcterms:modified xsi:type="dcterms:W3CDTF">${now}</dcterms:modified>`
            + '</cp:coreProperties>');
        zip.add('docProps/app.xml', XML_HEAD
            + '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties"><Application>FreeITSM</Application>'
            + `<Slides>${n}</Slides></Properties>`);

        // Slides are rId2..rId(n+1); rId1 is the master; the rest follow.
        const presRels = [['slideMaster', 'slideMasters/slideMaster1.xml']];
        slides.forEach((_, i) => presRels.push(['slide', `slides/slide${i + 1}.xml`]));
        presRels.push(['theme', 'theme/theme1.xml'], ['presProps', 'presProps.xml'], ['tableStyles', 'tableStyles.xml']);
        zip.add('ppt/_rels/presentation.xml.rels', relsXml(presRels));
        zip.add('ppt/presentation.xml', XML_HEAD + `<p:presentation ${NS_P} saveSubsetFonts="1">`
            + '<p:sldMasterIdLst><p:sldMasterId id="2147483648" r:id="rId1"/></p:sldMasterIdLst>'
            + '<p:sldIdLst>' + slides.map((_, i) => `<p:sldId id="${256 + i}" r:id="rId${i + 2}"/>`).join('') + '</p:sldIdLst>'
            + `<p:sldSz cx="${cx}" cy="${cy}"/><p:notesSz cx="6858000" cy="9144000"/></p:presentation>`);
        zip.add('ppt/presProps.xml', XML_HEAD + `<p:presentationPr ${NS_P}/>`);
        // TRAP: no viewProps.xml. It is optional, and the short one first written here
        // (<p:normalViewPr/> with none of its required children) made PowerPoint refuse the
        // WHOLE file as "corrupted and unreadable" - not just ignore the view settings.
        zip.add('ppt/tableStyles.xml', XML_HEAD + '<a:tblStyleLst xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" def="{5C22544A-7EE6-4342-B048-85BDC9FD1C3A}"/>');
        zip.add('ppt/theme/theme1.xml', themeXml());
        zip.add('ppt/slideMasters/slideMaster1.xml', masterXml());
        zip.add('ppt/slideMasters/_rels/slideMaster1.xml.rels', relsXml([['slideLayout', '../slideLayouts/slideLayout1.xml'], ['theme', '../theme/theme1.xml']]));
        zip.add('ppt/slideLayouts/slideLayout1.xml', layoutXml());
        zip.add('ppt/slideLayouts/_rels/slideLayout1.xml.rels', relsXml([['slideMaster', '../slideMasters/slideMaster1.xml']]));
        slides.forEach((s, i) => {
            zip.add(`ppt/slides/slide${i + 1}.xml`, s.xmlPart());
            zip.add(`ppt/slides/_rels/slide${i + 1}.xml.rels`, s.relsPart());
        });
        media.forEach(([name, bytes]) => zip.add('ppt/media/' + name, bytes));

        return zip.blob('application/vnd.openxmlformats-officedocument.presentationml.presentation');
    }

    window.RPRenderPptx = { build, xml, lineRuns, fitSpacing };
})();
