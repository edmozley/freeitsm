/**
 * Pictures in an article open enlarged in the shared Files viewer (GH #474) - the same window,
 * zoom, previous / next and Esc as a file in Files or a ticket attachment, with the article's
 * other pictures to step through. Used by the analyst Knowledge page (knowledge.js) and the
 * portal's Help Centre (self-service/help-centre.php). Needs files-viewer.js loaded first;
 * without it pictures simply stay as they are.
 *
 * TRAP: imported articles often wrap each picture in a link to the picture itself
 * (<a href="image.php?id=374"><img src="image.php?id=381"></a>, a wiki export). Followed, that
 * link left the article for the bare image. Only a link that holds nothing but a picture and
 * points at a picture opens the viewer - and at the LINK's address, often the full-size one.
 * Every other link stays a link, and Ctrl / middle click still open a new tab.
 *
 *   ArticlePictures.init(bodyElement, n => 'Picture ' + n)
 */
(function () {
    'use strict';

    /** True for a link that holds only one picture and points at a picture. */
    function linkIsPicture(link) {
        if (!link || link.querySelectorAll('img').length !== 1 || link.textContent.trim() !== '') return false;
        var href = link.getAttribute('href') || '';
        return /api\/knowledge\/image\.php/i.test(href) || /\.(png|jpe?g|gif|webp|bmp|svg)(\?|#|$)/i.test(href)
            || href === link.querySelector('img').getAttribute('src');
    }

    /**
     * Makes the pictures in one rendered article body open in the viewer.
     *
     * @param {Element} body          the element holding the article's HTML
     * @param {Function} pictureName  n (1-based) -> a name for a picture with no alt text
     */
    function init(body, pictureName) {
        if (!body || !window.FilesViewer || !window.FilesViewer.openUrls) return;
        var pictures = Array.prototype.filter.call(body.querySelectorAll('img'), function (img) { return img.getAttribute('src'); });
        if (!pictures.length) return;
        body.classList.add('kb-pictures-zoomable');
        var srcOf = function (img) {
            var link = img.closest('a');
            return link && body.contains(link) && linkIsPicture(link) ? link.href : img.src;
        };
        body.addEventListener('click', function (event) {
            var img = event.target.closest('img');
            if (!img || !body.contains(img) || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            var link = img.closest('a');
            if (link && body.contains(link) && !linkIsPicture(link)) return;   // a real link round a picture stays a link
            event.preventDefault();
            var list = pictures.map(function (p, i) {
                return {
                    kind: 'image',
                    name: (p.getAttribute('alt') || '').trim() || (pictureName ? pictureName(i + 1) : String(i + 1)),
                    src: srcOf(p), downloadUrl: srcOf(p)
                };
            });
            window.FilesViewer.openUrls(list, pictures.indexOf(img));
        });
    }

    window.ArticlePictures = { init: init, linkIsPicture: linkIsPicture };
})();
