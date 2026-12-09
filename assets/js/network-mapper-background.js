/**
 * Network Mapper: preparing a page's background picture in the browser (discussion #434).
 *
 *   NMBackground.isPdf(file)                 a PDF, by its type or name
 *   NMBackground.openPdf(file) -> {pages, render(n) -> Blob, close()}
 *   NMBackground.isSvg(file) / renderSvg(file) -> Blob   an SVG drawn as a sharp picture (discussion #503)
 *   NMBackground.prepare(blobOrFile, name) -> {blob, name}   small enough to upload
 *
 * WHY IN THE BROWSER: a floor plan is often a PDF, or a picture far bigger than the 4 MB the
 * server takes (and a stock PHP install takes only 2 MB). Drawing the PDF page and making the
 * picture smaller here means no server needs Ghostscript or Imagick, and every install works.
 * The server still checks the result by its bytes like any upload (NetworkIconService::addUpload).
 *
 * TRAP: pdf.js is loaded with isEvalSupported false - a PDF can carry font programs, and pdf.js
 * must never eval them. Same files and setting as the Files thumbnails (assets/js/files-thumbs.js).
 *
 * @wiki Network-Mapper-Background-Design
 */
(function () {
    'use strict';
    if (window.NMBackground) return;

    const BASE = (document.currentScript && document.currentScript.src || '').replace(/assets\/js\/network-mapper-background\.js.*$/, '');
    /** The longest side a background is kept at: sharp enough to zoom into a floor plan. */
    const MAX_SIDE = 4000;
    /** Under PHP's stock 2 MB upload limit, with room for the form around it. */
    const TARGET_BYTES = Math.round(1.8 * 1024 * 1024);
    const OK_TYPES = /^image\/(png|jpeg|gif|webp)$/;

    let pdfjsPromise = null;
    function pdfjs() {
        if (!pdfjsPromise) {
            const V = BASE + 'assets/js/vendor/';
            pdfjsPromise = import(V + 'pdfjs/pdf.min.js?v=6.5.438').then(lib => {
                lib.GlobalWorkerOptions.workerSrc = V + 'pdfjs/pdf.worker.min.js?v=6.5.438';
                return lib;
            });
        }
        return pdfjsPromise;
    }

    function isPdf(file) {
        return !!file && (file.type === 'application/pdf' || /\.pdf$/i.test(file.name || ''));
    }

    /** Opens a PDF. render(n) draws page n (1-based) at MAX_SIDE on its longer side, as a PNG Blob. */
    async function openPdf(file) {
        const lib = await pdfjs();
        const task = lib.getDocument({ data: new Uint8Array(await file.arrayBuffer()), isEvalSupported: false });
        const pdf = await task.promise;
        return {
            pages: pdf.numPages,
            async render(n) {
                const page = await pdf.getPage(Math.max(1, Math.min(pdf.numPages, n)));
                const v1 = page.getViewport({ scale: 1 });
                const vp = page.getViewport({ scale: MAX_SIDE / Math.max(v1.width, v1.height) });
                const cv = document.createElement('canvas');
                cv.width = Math.max(1, Math.round(vp.width));
                cv.height = Math.max(1, Math.round(vp.height));
                const ctx = cv.getContext('2d');
                ctx.fillStyle = '#ffffff';   // a PDF page is white unless it says otherwise
                ctx.fillRect(0, 0, cv.width, cv.height);
                await page.render({ canvasContext: ctx, viewport: vp }).promise;
                return toBlob(cv, 'image/png');
            },
            close() { try { task.destroy(); } catch (e) { /* already gone */ } }
        };
    }

    /** An SVG drawing, by its type or name (discussion #503). */
    function isSvg(file) {
        return !!file && (file.type === 'image/svg+xml' || /\.svg$/i.test(file.name || ''));
    }

    /**
     * Discussion #503: an SVG floor plan, drawn as a picture MAX_SIDE pixels on its longer side,
     * so it stays sharp when the background is stretched to fit the rooms.
     * TRAP: the SVG is drawn through an <img>, never put in the page and never uploaded - an SVG
     * can carry script, and an <img> runs none and fetches nothing outside the file.
     */
    async function renderSvg(file) {
        const text = await file.text();
        // The drawing's own size: width/height, else its viewBox, else a sensible default.
        const doc = new DOMParser().parseFromString(text, 'image/svg+xml');
        const root = doc.documentElement;
        if (!root || root.nodeName.toLowerCase() !== 'svg') throw new Error('not_image');
        const num = v => { const n = parseFloat(v || ''); return isFinite(n) && n > 0 ? n : 0; };
        let w = num(root.getAttribute('width')), h = num(root.getAttribute('height'));
        const vb = (root.getAttribute('viewBox') || '').trim().split(/[\s,]+/).map(Number);
        if ((!w || !h) && vb.length === 4 && vb[2] > 0 && vb[3] > 0) { w = vb[2]; h = vb[3]; }
        if (!w || !h) { w = 1600; h = 1200; }
        const k = MAX_SIDE / Math.max(w, h);
        const cw = Math.max(1, Math.round(w * k)), ch = Math.max(1, Math.round(h * k));
        // Give the root the size we draw at, so a drawing with only a viewBox fills the canvas.
        root.setAttribute('width', String(cw));
        root.setAttribute('height', String(ch));
        const url = URL.createObjectURL(new Blob([new XMLSerializer().serializeToString(root)], { type: 'image/svg+xml' }));
        try {
            const img = await new Promise((res, rej) => { const i = new Image(); i.onload = () => res(i); i.onerror = () => rej(new Error('not_image')); i.src = url; });
            const cv = document.createElement('canvas');
            cv.width = cw; cv.height = ch;
            const ctx = cv.getContext('2d');
            ctx.fillStyle = '#ffffff';   // an SVG is see-through unless it says otherwise; a plan reads on white
            ctx.fillRect(0, 0, cw, ch);
            ctx.drawImage(img, 0, 0, cw, ch);
            return toBlob(cv, 'image/png');
        } finally {
            URL.revokeObjectURL(url);
        }
    }

    function toBlob(cv, type, q) {
        return new Promise(res => cv.toBlob(b => res(b), type, q));
    }

    /** Draws a picture onto a canvas no bigger than maxSide on its longer side. */
    async function draw(blob, maxSide) {
        const bmp = await createImageBitmap(blob);
        const k = Math.min(1, maxSide / Math.max(bmp.width, bmp.height));
        const cv = document.createElement('canvas');
        cv.width = Math.max(1, Math.round(bmp.width * k));
        cv.height = Math.max(1, Math.round(bmp.height * k));
        cv.getContext('2d').drawImage(bmp, 0, 0, cv.width, cv.height);
        if (bmp.close) bmp.close();
        return cv;
    }

    /**
     * A picture small enough to upload: unchanged when it already is (a supported type, under
     * TARGET_BYTES and MAX_SIDE), otherwise redrawn as WebP (JPEG where the browser cannot write
     * WebP), lowering the quality and then the size until it fits.
     */
    async function prepare(blob, name) {
        const base = String(name || 'background').replace(/\.[a-z0-9]+$/i, '') || 'background';
        let w = 0, h = 0;
        try { const b = await createImageBitmap(blob); w = b.width; h = b.height; if (b.close) b.close(); }
        catch (e) { throw new Error('not_image'); }
        if (OK_TYPES.test(blob.type) && blob.type !== 'image/gif' && blob.size <= TARGET_BYTES && Math.max(w, h) <= MAX_SIDE) {
            return { blob: blob, name: name || base + '.png' };
        }
        let side = Math.min(MAX_SIDE, Math.max(w, h));
        for (let round = 0; round < 6; round++) {
            const cv = await draw(blob, side);
            for (const q of [0.88, 0.78, 0.66]) {
                let out = await toBlob(cv, 'image/webp', q);
                let ext = 'webp';
                if (!out || out.type !== 'image/webp') { out = await toBlob(cv, 'image/jpeg', q); ext = 'jpg'; }
                if (out && out.size <= TARGET_BYTES) return { blob: out, name: base + '.' + ext };
            }
            side = Math.round(side * 0.75);
        }
        throw new Error('too_big');
    }

    window.NMBackground = { isPdf, openPdf, isSvg, renderSvg, prepare, MAX_SIDE };
})();
