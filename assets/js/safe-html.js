/**
 * safeHtmlFragment() — the one cleaner for untrusted HTML we have to display.
 *
 * WHAT COUNTS AS UNTRUSTED
 * ------------------------
 * Email bodies and chat messages. Anyone can email a service desk, so this
 * content is written by people outside the organisation, and it is rendered
 * inside a signed-in session — an analyst's reading pane, or a requester's own
 * ticket page in the self-service portal.
 *
 * WHY THIS IS SHARED
 * ------------------
 * The analyst inbox and the portal both display the same email bodies. A
 * security control kept in two copies drifts, and the copy that falls behind is
 * the one nobody is looking at. One function, both surfaces.
 *
 * THE MISTAKE THIS FIXES
 * ----------------------
 * The inbox's original cleaner was written for LAYOUT hygiene — balancing
 * unclosed tags and stripping <style> blocks that bled into the app's chrome —
 * and it reasoned about <script> correctly: scripts genuinely do NOT execute
 * when HTML is assigned via innerHTML. But that is only true of <script>.
 * Inline event handlers DO fire:
 *
 *     <img src=x onerror="...">        fires on insertion, every browser
 *     <svg onload="...">               same
 *
 * Shadow DOM does not help either — it isolates CSS, not script execution. So
 * an email could run code in the reader's session. Removing <script> alone is
 * not a defence; the handlers are the actual hole.
 *
 * WHAT IT DOES
 * ------------
 *   1. Parses into an inert <template> of the LIVE page, so nothing executes and
 *      nothing loads while we clean it. This also balances the unclosed tags real
 *      email is full of - without that, a runaway <div> swallows the siblings that
 *      follow it in the reading pane.
 *      TRAP: it must be parsed the way the page will parse the RESULT. It used to
 *      be a DOMParser document, where scripting is off, while the reading pane
 *      parses the cleaned string again with scripting on - and the two read
 *      <noscript> differently, so "<noscript><!--</noscript><img onerror>-->"
 *      hid a live <img onerror> in a comment that the cleaner never saw
 *      (GHSA-q84q-j3v8-8r2x, reported by @ooclaar). A template in the live
 *      document parses with the page's own rules and is still inert.
 *   2. Drops tags that execute, navigate, or leak styling into the page - and the
 *      ones whose content two parsers can read differently (noscript, noembed,
 *      noframes, xmp, plaintext, template, svg, math) - and EVERY comment, where
 *      that kind of payload hides.
 *   3. Drops EVERY inline event handler (any attribute starting "on").
 *   4. Keeps a link or image address only if its scheme is on an ALLOW-list
 *      (safeHtmlUrlAllowed below) - javascript:, vbscript:, data:text/html and
 *      anything new are script by another route.
 *      TRAP: browsers ignore every control character U+0000-U+0020 at the start
 *      of a URL, so "&#1;javascript:" is javascript: to them. The old block-list
 *      stripped only \s, which misses U+0001. Same rule as sanitiseUrlSchemeAllowed()
 *      in includes/html_sanitise.php - change both together.
 *
 * It deliberately keeps ordinary formatting, links and images: this has to stay
 * usable for reading genuine mail, and a cleaner so aggressive that people stop
 * trusting the reading pane gets worked around.
 *
 * @param {string} html
 * @param {{attachmentBase?: string, allowEmbeds?: boolean}} [options]
 *        allowEmbeds — Knowledge articles only: keep a video embed as a rebuilt,
 *        sandboxed https iframe from another site (see below). Off everywhere else.
 *        attachmentBase — rewrite inline-image (cid:) URLs that the importer
 *        pointed at get_attachment.php onto this base, so they resolve wherever
 *        the app is mounted rather than at the web root.
 * @returns {string} cleaned HTML, safe to assign to innerHTML
 */
function safeHtmlUrlAllowed(url, kind) {
    // Every C0 control character and space removed - browsers ignore them in a scheme.
    var v = String(url || '').replace(/[\u0000-\u0020\u007F]+/g, '').toLowerCase();
    var m = /^([a-z][a-z0-9+.\-]*):/.exec(v);
    if (!m) return true;                                   // relative, #anchor, /path, ?query
    var scheme = m[1];
    if (kind === 'src') {
        // Images: inline pictures in mail arrive as cid: or data:image/...; an <img>
        // never runs script, but a data: of any other type is not a picture.
        if (scheme === 'data') return v.indexOf('data:image/') === 0;
        return scheme === 'http' || scheme === 'https' || scheme === 'cid' || scheme === 'blob';
    }
    return scheme === 'http' || scheme === 'https' || scheme === 'mailto' || scheme === 'tel';
}

/**
 * The cleaner itself - see the header above.
 */
function safeHtmlFragment(html, options) {
    if (!html) return '';
    var opts = options || {};

    try {
        // See step 1 of the header: parsed like the page will parse the result, and inert.
        var tpl = document.createElement('template');
        tpl.innerHTML = String(html);
        var doc = document;            // builds the rebuilt iframes below
        var root = tpl.content;

        // allowEmbeds (Knowledge articles only): an embedded video - the editor's
        // Media button writes an <iframe> - survives, rebuilt from scratch with only
        // an https src, its size and a sandbox. Nothing else of the original iframe
        // is kept, so it cannot carry a handler, a srcdoc or a javascript: URL; and
        // the sandbox withholds top-level navigation and forms, so a framed page
        // cannot take over the one around it.
        // TRAP: remember the rebuilt iframes by REFERENCE, never by an attribute.
        //   A marker attribute is something the untrusted HTML can simply include.
        var embeds = [];
        if (opts.allowEmbeds) {
            root.querySelectorAll('iframe').forEach(function (el) {
                var src = (el.getAttribute('src') || '').trim();
                if (!/^https:\/\//i.test(src)) { el.remove(); return; }
                // TRAP: never an embed of THIS site. With allow-scripts and
                //   allow-same-origin, a same-origin frame can remove its own sandbox
                //   and reach the page around it - so the sandbox only holds for
                //   somebody else's origin, which is all a video embed ever is.
                try {
                    if (new URL(src).origin === window.location.origin) { el.remove(); return; }
                } catch (e) { el.remove(); return; }
                var safe = doc.createElement('iframe');
                safe.setAttribute('src', src);
                ['width', 'height', 'title'].forEach(function (a) {
                    var v = el.getAttribute(a);
                    if (v !== null && /^[\w .%-]{0,80}$/.test(v)) safe.setAttribute(a, v);
                });
                safe.setAttribute('sandbox', 'allow-scripts allow-same-origin allow-presentation allow-popups');
                safe.setAttribute('referrerpolicy', 'strict-origin-when-cross-origin');
                safe.setAttribute('allowfullscreen', '');
                el.replaceWith(safe);
                embeds.push(safe);
            });
        }

        // Executes, navigates, or leaks styling into the host page - and (step 2) the
        // elements whose content a second parser can read differently.
        root.querySelectorAll('script, style, link, base, meta, iframe, frame, frameset, object, embed, form, '
                            + 'noscript, noembed, noframes, xmp, plaintext, template, svg, math, title')
           .forEach(function (el) { if (embeds.indexOf(el) === -1) el.remove(); });

        // Every comment (step 2): a comment is where a payload hides from a cleaner.
        var walker = document.createTreeWalker(root, NodeFilter.SHOW_COMMENT, null);
        var comments = [];
        while (walker.nextNode()) comments.push(walker.currentNode);
        comments.forEach(function (c) { c.parentNode.removeChild(c); });

        root.querySelectorAll('*').forEach(function (el) {
            // Copy the list: removing attributes mutates it as we iterate.
            Array.prototype.slice.call(el.attributes).forEach(function (attr) {
                var name = attr.name.toLowerCase();

                if (name.indexOf('on') === 0) {
                    el.removeAttribute(attr.name);          // onerror, onload, onclick, ...
                } else if (name === 'srcdoc' || name === 'formaction') {
                    el.removeAttribute(attr.name);          // script by another name
                } else if ((name === 'href' || name === 'src' || name === 'xlink:href' || name === 'action')
                           && !safeHtmlUrlAllowed(attr.value, name === 'src' ? 'src' : 'link')) {
                    el.removeAttribute(attr.name);
                }
            });
        });

        // Inbound inline images (cid:) are saved server-side and their <img src>
        // rewritten to a get_attachment.php URL. That rewrite emits a ROOT-ABSOLUTE
        // path that ignores the app's deployment sub-path, so on any install not
        // served from the web root the images 404. Normalise them onto the caller's
        // base. Idempotent — already-relative URLs pass straight through.
        if (opts.attachmentBase) {
            root.querySelectorAll('img[src*="get_attachment.php"]').forEach(function (img) {
                var raw = img.getAttribute('src') || '';
                var qs = raw.indexOf('?');
                img.setAttribute('src', opts.attachmentBase + 'get_attachment.php' + (qs >= 0 ? raw.slice(qs) : ''));
            });
        }

        return tpl.innerHTML;
    } catch (e) {
        return '';
    }
}

/**
 * Fallback for callers when this file failed to load. Returns the text with all
 * markup escaped — visible but inert. Fails CLOSED: a missing security control
 * must never mean "render it raw".
 */
function escapeHtmlText(text) {
    var div = document.createElement('div');
    div.textContent = text == null ? '' : String(text);
    return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
}

/**
 * Render one message body, honouring what the message actually IS.
 *
 * `emails.body_type` has always recorded this, and every caller ignored it:
 * bodies were fed through the HTML cleaner regardless. Web chat and WhatsApp
 * write body_type='text' with the sender's message stored verbatim, so their
 * messages were being INTERPRETED AS MARKUP.
 *
 * That is both a security problem and a correctness one:
 *   - security: a web-chat visitor is anonymous — they need no mailbox and no
 *     account, just one POST to a public endpoint — so treating their text as
 *     markup was the shortest path to running code in an analyst's session.
 *   - correctness: a visitor typing "a < b" or "<3" had part of their message
 *     silently swallowed by the HTML parser.
 *
 * Escaping text is strictly better than cleaning it: there is no cleaner to
 * outsmart, because nothing is ever parsed as markup in the first place.
 *
 * @param {string} body
 * @param {string} bodyType  'text' | 'html' (anything not 'text' is treated as HTML)
 * @param {{attachmentBase?: string}} [options]
 */
function messageBodyHtml(body, bodyType, options) {
    if (!body) return '';
    if (String(bodyType || '').toLowerCase() === 'text') {
        // Escape everything, then honour the line breaks the sender typed.
        return escapeHtmlText(body).replace(/\r\n|\r|\n/g, '<br>');
    }
    return safeHtmlFragment(body, options);
}
