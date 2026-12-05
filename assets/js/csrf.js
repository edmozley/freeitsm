/**
 * Adds the session's CSRF token to every request this page sends to FreeITSM
 * (S4 - see includes/csrf.php). Loaded into every page's <head> by the server,
 * before any other script, so code written before tokens existed - and code
 * written after, by anyone - is covered without knowing about it.
 *
 *   fetch()                 X-CSRF-Token header
 *   XMLHttpRequest          X-CSRF-Token header
 *   <form method="post">    hidden _csrf_token field (on submit, and form.submit())
 *   navigator.sendBeacon()  ?_csrf= in the URL - a beacon cannot carry headers
 *   EventSource             ?_csrf= in the URL - neither can a stream
 *
 * Only same-origin requests get the token: it must never be sent to another site.
 * GET and HEAD are left alone, except for EventSource, whose streams can write.
 *
 * A TOKEN THAT WENT OUT OF DATE (GH #507). The token is read once, when the page
 * loads. If the session behind the page changes while it stays open - "Keep me
 * signed in" starts a new session after the browser restores its tabs - the server
 * refuses the page's old token (403, X-CSRF-Refused: token). A refused fetch() then
 * asks api/system/csrf_token.php for the session's current token (one request,
 * however many calls were refused at once), sends the same request again once with
 * it, and every later request uses the new token. A refused XMLHttpRequest is not
 * sent again - it cannot be replayed safely from here - but it fetches the new
 * token, so the next click works. A refusal for a request from another site
 * (X-CSRF-Refused: origin), and a signed-out session, are never retried.
 *
 * @wiki CSRF-Protection-Developer-Guide
 */
(function () {
    'use strict';
    if (window.__freeitsmCsrf) return;
    var meta = document.querySelector('meta[name="csrf-token"]');
    var TOKEN = meta ? meta.getAttribute('content') : '';
    if (!TOKEN) return;
    var refreshMeta = document.querySelector('meta[name="csrf-refresh"]');
    var REFRESH_URL = refreshMeta ? refreshMeta.getAttribute('content') : '';
    window.__freeitsmCsrf = { token: TOKEN };

    var HEADER = 'X-CSRF-Token', FIELD = '_csrf_token', QUERY = '_csrf';
    var SAFE = { GET: 1, HEAD: 1, OPTIONS: 1 };

    /** Whether a URL points at this site - the token is never sent anywhere else. */
    function sameOrigin(url) {
        try { return new URL(url, location.href).origin === location.origin; } catch (e) { return false; }
    }
    /** Adds ?_csrf=token to a same-origin URL that does not already have it; any other URL comes back unchanged. */
    function withQuery(url) {
        try {
            var u = new URL(url, location.href);
            if (u.origin !== location.origin || u.searchParams.has(QUERY)) return url;
            u.searchParams.set(QUERY, TOKEN);
            return u.toString();
        } catch (e) { return url; }
    }

    // ── a token that went out of date (GH #507) ──────────────────────────────
    var refreshing = null;
    /**
     * Asks the server for the session's current token and starts using it. Resolves
     * true when the token changed (worth sending the refused request again). Calls
     * that are refused together share one request.
     */
    function refreshToken(fetchFn) {
        if (!REFRESH_URL || !fetchFn) return Promise.resolve(false);
        if (refreshing) return refreshing;
        var before = TOKEN;
        refreshing = fetchFn(REFRESH_URL, { method: 'GET', credentials: 'same-origin', cache: 'no-store' })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (d) {
                if (!d || !d.success || typeof d.token !== 'string' || !d.token) return false;
                TOKEN = d.token;
                window.__freeitsmCsrf.token = TOKEN;
                if (meta) meta.setAttribute('content', TOKEN);
                return TOKEN !== before;
            })
            .catch(function () { return false; })
            .then(function (changed) { refreshing = null; return changed; });
        return refreshing;
    }
    /** Was this response the server refusing an out-of-date token (not another site)? */
    function refusedForToken(status, header) {
        return status === 403 && String(header || '').toLowerCase() === 'token';
    }

    // ── fetch ────────────────────────────────────────────────────────────────
    if (window.fetch) {
        var origFetch = window.fetch;
        /**
         * Wraps fetch() to add the X-CSRF-Token header to same-origin requests that are not GET, HEAD or OPTIONS.
         */
        window.fetch = function (input, init) {
            var self = this, stamped = false, replayable = false;
            try {
                var isReq = typeof Request !== 'undefined' && input instanceof Request;
                var url = isReq ? input.url : String(input);
                var method = String((init && init.method) || (isReq ? input.method : 'GET')).toUpperCase();
                if (!SAFE[method] && sameOrigin(url)) {
                    init = Object.assign({}, init || {});
                    var h = new Headers(init.headers || (isReq ? input.headers : undefined));
                    // A header the caller set itself is theirs to keep, so it is never refreshed.
                    if (!h.has(HEADER)) { h.set(HEADER, TOKEN); stamped = true; }
                    init.headers = h;
                    // Only a body that can be sent twice: a string, FormData, a Blob,
                    // URLSearchParams or none - never a stream, nor a Request whose body is spent.
                    replayable = !isReq && !(typeof ReadableStream !== 'undefined' && init.body instanceof ReadableStream);
                }
            } catch (e) { /* never break a request over the token */ }
            var sent = origFetch.call(self, input, init);
            if (!stamped) return sent;
            return sent.then(function (res) {
                if (!refusedForToken(res.status, res.headers.get('X-CSRF-Refused'))) return res;
                return refreshToken(origFetch).then(function (changed) {
                    if (!changed || !replayable) return res;
                    var again = Object.assign({}, init);
                    var h2 = new Headers(again.headers);
                    h2.set(HEADER, TOKEN);
                    again.headers = h2;
                    return origFetch.call(self, input, again);
                });
            });
        };
    }

    // ── XMLHttpRequest ───────────────────────────────────────────────────────
    if (window.XMLHttpRequest) {
        var proto = XMLHttpRequest.prototype, origOpen = proto.open, origSend = proto.send, origSet = proto.setRequestHeader;
        /** Notes whether this XMLHttpRequest needs the token (same origin, unsafe method). */
        proto.open = function (method, url) {
            this.__csrf = !SAFE[String(method).toUpperCase()] && sameOrigin(url);
            this.__csrfSet = false;
            return origOpen.apply(this, arguments);
        };
        /** Notes when the caller sets the CSRF header itself, so send() does not add a second one. */
        proto.setRequestHeader = function (name) {
            if (String(name).toLowerCase() === HEADER.toLowerCase()) this.__csrfSet = true;
            return origSet.apply(this, arguments);
        };
        /** Adds the X-CSRF-Token header before sending, when open() decided it was needed. */
        proto.send = function () {
            if (this.__csrf && !this.__csrfSet) {
                try { origSet.call(this, HEADER, TOKEN); } catch (e) {}
                // Refused for an out-of-date token: fetch the current one, so the next try works.
                this.addEventListener('loadend', function () {
                    try { if (refusedForToken(this.status, this.getResponseHeader('X-CSRF-Refused'))) refreshToken(origFetch); } catch (e) {}
                });
            }
            return origSend.apply(this, arguments);
        };
    }

    // ── plain HTML forms ─────────────────────────────────────────────────────
    function stamp(form) {
        try {
            if (!form || String(form.method).toLowerCase() !== 'post') return;
            if (!sameOrigin(form.action || location.href)) return;
            var f = form.querySelector('input[name="' + FIELD + '"]');
            if (!f) { f = document.createElement('input'); f.type = 'hidden'; f.name = FIELD; form.appendChild(f); }
            f.value = TOKEN;
        } catch (e) {}
    }
    document.addEventListener('submit', function (e) { stamp(e.target); }, true);
    if (window.HTMLFormElement) {
        var origSubmit = HTMLFormElement.prototype.submit;
        HTMLFormElement.prototype.submit = function () { stamp(this); return origSubmit.apply(this, arguments); };
        var origRequest = HTMLFormElement.prototype.requestSubmit;
        if (origRequest) HTMLFormElement.prototype.requestSubmit = function () { stamp(this); return origRequest.apply(this, arguments); };
    }
    // FormData built from a form before it is posted by fetch already gets the
    // header; a FormData posted by a beacon gets the query string below.

    // ── sendBeacon and EventSource ───────────────────────────────────────────
    if (navigator.sendBeacon) {
        var origBeacon = navigator.sendBeacon.bind(navigator);
        /** Wraps navigator.sendBeacon() to carry the token in the URL, as a beacon cannot send headers. */
        navigator.sendBeacon = function (url, data) { return origBeacon(withQuery(url), data); };
    }
    if (window.EventSource) {
        var OrigES = window.EventSource;
        /** Stand-in EventSource constructor that carries the token in the URL, as a stream cannot send headers. */
        var ES = function (url, cfg) { return new OrigES(withQuery(url), cfg); };
        ES.prototype = OrigES.prototype;
        ES.CONNECTING = OrigES.CONNECTING; ES.OPEN = OrigES.OPEN; ES.CLOSED = OrigES.CLOSED;
        window.EventSource = ES;
    }
})();
