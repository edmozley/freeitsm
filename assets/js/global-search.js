/*
 * Global Search - the results page (search/index.php).
 *
 * The query TEXT is the source of truth: chips are drawn from it and write back
 * to it, and the URL carries only ?q=, so a search can be bookmarked, shared and
 * walked with Back/Forward. Results come from api/search/query.php.
 *
 * 🔴 Everything the server returns is plain text. It is escaped here, and only
 * then are the search terms wrapped in <mark> (highlight()). Never put a title
 * or snippet into innerHTML any other way.
 *
 * The pure helpers (highlight, parseChips, setKeyword, tokenAt, replaceToken)
 * are on window.FreeITSMGlobalSearch, shared with assets/js/search-box.js and
 * tested by tests/global-search-helpers.html.
 */
(function () {
    'use strict';

    var KEYS = ['in', 'after', 'before', 'company'];

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function reEscape(s) { return String(s).replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); }

    /** Escape text, then wrap each case-insensitive occurrence of a term in <mark>. */
    function highlight(text, terms) {
        text = String(text == null ? '' : text);
        var list = (terms || []).filter(function (t) { return t && String(t).trim() !== ''; })
            .map(function (t) { return reEscape(String(t).trim()); })
            .sort(function (a, b) { return b.length - a.length; });   // longest first: phrases before their words
        if (!list.length) return esc(text);
        var re = new RegExp(list.join('|'), 'gi'), out = '', last = 0, m;
        while ((m = re.exec(text)) !== null) {
            if (m[0] === '') { re.lastIndex++; continue; }
            out += esc(text.slice(last, m.index)) + '<mark>' + esc(m[0]) + '</mark>';
            last = m.index + m[0].length;
        }
        return out + esc(text.slice(last));
    }

    /** Split q into tokens the way the server does: key:"quoted", "phrase", or a word. */
    function tokens(q) {
        return String(q || '').match(/(?:in|after|before|company):"[^"]*"|"[^"]*"|\S+/gi) || [];
    }
    function keyOf(tok) {
        if (tok.charAt(0) === '"') return null;
        var m = /^(in|after|before|company):(.*)$/i.exec(tok);
        if (!m) return null;
        var v = m[2];
        if (v.length >= 2 && v.charAt(0) === '"' && v.charAt(v.length - 1) === '"') v = v.slice(1, -1);
        return { key: m[1].toLowerCase(), value: v.trim() };
    }

    /** The keywords in q, for drawing chips. The server's parse is what counts. */
    function parseChips(q) {
        var out = { groups: [], after: null, before: null, company: null };
        tokens(q).forEach(function (t) {
            var k = keyOf(t);
            if (!k || k.value === '') return;
            if (k.key === 'in') { var g = k.value.toLowerCase(); if (out.groups.indexOf(g) < 0) out.groups.push(g); }
            else out[k.key] = k.value;
        });
        return out;
    }

    function keywordText(key, value) {
        return key + ':' + (/\s/.test(value) ? '"' + value + '"' : value);
    }

    /** q with every `key:` removed, then (if value is given) one `key:value` appended - or prepended for in:. */
    function setKeyword(q, key, value) {
        var kept = tokens(q).filter(function (t) { var k = keyOf(t); return !k || k.key !== key; });
        if (value != null && value !== '') {
            if (key === 'in') kept.unshift(keywordText(key, value));
            else kept.push(keywordText(key, value));
        }
        return kept.join(' ');
    }

    /** The keyword token the caret is in: {start, end, key, value}, or null. */
    function tokenAt(text, caret) {
        var re = /(?:in|after|before|company):(?:"[^"]*"?|\S*)/gi, m;
        while ((m = re.exec(text)) !== null) {
            var start = m.index, end = start + m[0].length;
            var before = start === 0 ? ' ' : text.charAt(start - 1);
            if (!/\s/.test(before)) continue;
            if (caret >= start && caret <= end) {
                var k = keyOf(m[0].replace(/:"([^"]*)$/, ':"$1"'));
                return { start: start, end: end, key: k.key, value: k.value };
            }
        }
        return null;
    }

    /** text with the token at range replaced by key:value. */
    function replaceToken(text, range, key, value) {
        return text.slice(0, range.start) + keywordText(key, value) + text.slice(range.end);
    }

    /**
     * A keyword date (after:/before:) for display. It is a calendar day in the
     * reader's zone, not an instant - fmtDate() would convert it from UTC and
     * show the day before anywhere west of Greenwich.
     */
    function chipDate(ymd) {
        if (window.fmtNaiveDate) return window.fmtNaiveDate(ymd);
        return String(ymd || '');
    }

    window.FreeITSMGlobalSearch = {
        highlight: highlight, parseChips: parseChips, setKeyword: setKeyword,
        tokenAt: tokenAt, replaceToken: replaceToken, chipDate: chipDate, esc: esc, KEYS: KEYS
    };

    // ── The page ──────────────────────────────────────────────────────────
    var resultsEl = document.getElementById('gs-results');
    if (!resultsEl) return;   // loaded as a library (the test page, the home page)

    var BASE = window.GS_BASE || '/';
    var DATA = window.GS_DATA || { groups: [], companies: [], multi_company: false };
    var input = document.getElementById('gs-input');
    var form = document.getElementById('gs-form');
    var chipsEl = document.getElementById('gs-chips');
    var noticesEl = document.getElementById('gs-notices');
    var T = function (k, p) { return window.t ? window.t('search.' + k, p) : k; };
    var groupLabel = function (g) { return T('groups.' + g); };
    var fmt = function (v) { return window.fmtDate ? window.fmtDate(v) : String(v || '').slice(0, 10); };
    var current = { q: '', offset: 0, data: null, results: [] };
    var seq = 0;

    function go(q, push) {
        q = String(q || '').trim();
        input.value = q;
        if (push) history.pushState({ q: q }, '', '?q=' + encodeURIComponent(q));
        document.title = T('title') + (q ? ': ' + q : '');
        run(q, 0);
    }

    async function run(q, offset) {
        var mine = ++seq;
        current.q = q;
        if (!q) {
            chipsEl.innerHTML = ''; noticesEl.innerHTML = '';
            resultsEl.innerHTML = '<p class="gs-empty">' + esc(T('type_something')) + '</p>';
            return;
        }
        if (!offset) resultsEl.innerHTML = '<p class="gs-empty">' + esc(T('searching')) + '</p>';
        try {
            var r = await fetch(BASE + 'api/search/query.php?q=' + encodeURIComponent(q) + (offset ? '&offset=' + offset : ''),
                                { headers: { 'Accept': 'application/json' } });
            var d = await r.json();
            if (mine !== seq) return;   // a newer search has started
            if (!d.success) throw new Error(d.error || 'failed');
            if (offset) {
                current.results = current.results.concat(d.results || []);
            } else {
                current.results = d.results || [];
            }
            current.offset = offset;
            current.data = d;
            render(d);
        } catch (e) {
            if (mine !== seq) return;
            if (offset) {
                // "More" failed: keep what is already listed, and say so above it.
                noticesEl.insertAdjacentHTML('beforeend', '<div class="gs-notice">' + esc(T('failed')) + '</div>');
                return;
            }
            resultsEl.innerHTML = '<p class="gs-empty">' + esc(T('failed')) + '</p>';
        }
    }

    function chip(label, attrs, removable) {
        return '<button type="button" class="gs-chip' + (attrs.active ? ' active' : '') + '"'
            + (attrs.q != null ? ' data-q="' + esc(attrs.q) + '"' : '')
            + (attrs.action ? ' data-action="' + esc(attrs.action) + '"' : '') + '>'
            + esc(label) + (removable ? ' <span class="gs-chip-x" aria-label="' + esc(T('remove')) + '">✕</span>' : '')
            + '</button>';
    }

    function renderChips(d) {
        var q = current.q, kw = parseChips(q), html = '';
        if (d.group) {
            html += chip(T('all_groups'), { q: setKeyword(q, 'in', null) });
            html += chip(T('group_count', { group: groupLabel(d.group), n: d.total }), { active: true, q: q });
        } else if (d.groups) {
            var sum = d.groups.reduce(function (s, g) { return s + g.total; }, 0);
            html += chip(T('all', { n: sum }), { active: !kw.groups.length, q: setKeyword(q, 'in', null) });
            d.groups.forEach(function (g) {
                html += chip(T('group_count', { group: groupLabel(g.group), n: g.total }), { q: setKeyword(q, 'in', g.group) });
            });
        }
        // Date chips: remove a date that is set, or open the box's date picker to add one.
        html += kw.after
            ? chip(T('after_chip', { date: chipDate(kw.after) }), { q: setKeyword(q, 'after', null) }, true)
            : chip(T('after_pick') + ' ▾', { action: 'after' });
        html += kw.before
            ? chip(T('before_chip', { date: chipDate(kw.before) }), { q: setKeyword(q, 'before', null) }, true)
            : chip(T('before_pick') + ' ▾', { action: 'before' });
        if (DATA.multi_company) {
            html += kw.company
                ? chip(T('company_named', { name: kw.company }), { q: setKeyword(q, 'company', null) }, true)
                : chip(T('company_chip') + ' ▾', { action: 'company' });
        }
        chipsEl.innerHTML = html;
    }

    function renderNotices(d) {
        var out = [];
        (d.notices || []).forEach(function (n) {
            var i = n.indexOf(':');
            if (n === 'company_not_found') out.push(T('company_not_found'));
            else if (n.indexOf('unknown_module:') === 0) out.push(T('unknown_module', { name: n.slice(i + 1) }));
            else if (n.indexOf('bad_date:') === 0) out.push(T('bad_date', { value: n.slice(i + 1) }));
        });
        if (d.dropped && d.dropped.length) out.push(T('too_short', { words: d.dropped.join(' '), n: d.min_length }));
        if (d.ok && !d.index_current && d.is_admin) out.push(T('rebuild_needed'));
        noticesEl.innerHTML = out.map(function (m) { return '<div class="gs-notice">' + esc(m) + '</div>'; }).join('');
    }

    // A result's type as the preview endpoint names it (includes/record_preview.php).
    var PREVIEW_TYPE = { kb_article: 'knowledge_article' };

    /** The ⓘ preview badge (D8), or nothing when the page has no previews loaded. */
    function previewBadge(r) {
        if (!window.FreeITSMPreview || !r.type || !r.id) return '';
        return ' ' + window.FreeITSMPreview.badge(PREVIEW_TYPE[r.type] || r.type, r.id);
    }

    function row(r, terms) {
        var meta = [];
        if (!(current.data && current.data.single_company) && r.company_name) meta.push('<span class="gs-company">' + esc(r.company_name) + '</span>');
        var title = (r.reference ? '<span class="gs-ref">' + esc(r.reference) + '</span> ' : '') + highlight(r.title, terms);
        var link = !r.link ? '<span class="gs-title">' + title + '</span>'
            // A link document: download.php answers with where it lives (JSON), so it is opened from that answer.
            : r.type === 'document' && r.doc_kind === 'link'
                ? '<a class="gs-title" href="' + esc(BASE + r.link) + '" data-doc-link="' + esc(r.id) + '">' + title + '</a>'
                : '<a class="gs-title" href="' + esc(BASE + r.link) + '">' + title + '</a>';
        return '<li class="gs-row">'
            + '<div class="gs-row-head">' + meta.join('') + link + previewBadge(r)
            + (r.internal ? ' <span class="gs-badge">' + esc(T('internal_note')) + '</span>' : '') + '</div>'
            + (r.snippet ? '<div class="gs-snippet">' + highlight(r.snippet, terms) + '</div>' : '')
            + (r.created ? '<div class="gs-meta">' + esc(T('created', { date: fmt(r.created) })) + '</div>' : '')
            + '</li>';
    }

    function render(d) {
        renderChips(d);
        renderNotices(d);
        if (!d.ok) {
            var msg = d.reason === 'not_ready' ? (d.is_admin ? T('not_ready_admin') : T('not_ready'))
                    : d.reason === 'no_usable_terms' ? T('no_usable_terms') : T('none');
            resultsEl.innerHTML = '<p class="gs-empty">' + esc(msg) + '</p>';
            return;
        }
        var terms = d.terms || [];
        if (d.group) {
            if (!current.results.length) { resultsEl.innerHTML = '<p class="gs-empty">' + esc(T('none')) + '</p>'; return; }
            var html = '<section class="gs-group"><h2>' + esc(T('group_count', { group: groupLabel(d.group), n: d.total })) + '</h2><ul>'
                     + current.results.map(function (r) { return row(r, terms); }).join('') + '</ul>';
            if (d.next_offset != null) html += '<button type="button" class="gs-more" data-action="more">' + esc(T('more')) + '</button>';
            resultsEl.innerHTML = html + '</section>';
            return;
        }
        if (!d.groups || !d.groups.length) { resultsEl.innerHTML = '<p class="gs-empty">' + esc(T('none')) + '</p>'; return; }
        resultsEl.innerHTML = d.groups.map(function (g) {
            var more = g.total > g.results.length
                ? '<a class="gs-see-all" href="?q=' + esc(encodeURIComponent(setKeyword(current.q, 'in', g.group))) + '" data-q="'
                  + esc(setKeyword(current.q, 'in', g.group)) + '">' + esc(T('see_all', { n: g.total })) + ' →</a>' : '';
            return '<section class="gs-group"><div class="gs-group-head"><h2>' + esc(T('group_count', { group: groupLabel(g.group), n: g.total })) + '</h2>' + more + '</div>'
                 + '<ul>' + g.results.map(function (r) { return row(r, terms); }).join('') + '</ul></section>';
        }).join('');
    }

    if (!window.FreeITSMSearchBox) {
        // Without the pickers, the form submits here; with them, the box does (below).
        form.addEventListener('submit', function (e) { e.preventDefault(); go(input.value, true); });
    }
    document.addEventListener('click', function (e) {
        var el = e.target.closest('[data-q], [data-action]');
        if (!el || !(chipsEl.contains(el) || resultsEl.contains(el))) return;
        e.preventDefault();
        if (el.dataset.action === 'more') { if (current.data && current.data.next_offset != null) run(current.q, current.data.next_offset); return; }
        if (['company', 'after', 'before'].indexOf(el.dataset.action) !== -1) {
            // Type the keyword into the box: its picker opens (search-box.js).
            input.value = (input.value.trim() + ' ' + el.dataset.action + ':').trim();
            input.focus();
            input.setSelectionRange(input.value.length, input.value.length);
            input.dispatchEvent(new Event('input', { bubbles: true }));
            return;
        }
        go(el.dataset.q, true);
    });
    // A link document: ask download.php (which checks access and records it) where it
    // lives, and open that - only an http(s) address, never javascript: or data:.
    resultsEl.addEventListener('click', async function (e) {
        var a = e.target.closest('[data-doc-link]');
        if (!a) return;
        e.preventDefault();
        var win = window.open('', '_blank');   // opened now, inside the click, so no popup blocker
        try {
            var r = await fetch(BASE + 'api/documents/download.php?id=' + encodeURIComponent(a.dataset.docLink), { headers: { 'Accept': 'application/json' } });
            var d = await r.json();
            if (d && d.success && /^https?:\/\//i.test(d.external_url || '')) {
                if (win) { win.opener = null; win.location.href = d.external_url; } else { window.location.href = d.external_url; }
                return;
            }
        } catch (err) { /* below */ }
        if (win) win.close();
        noticesEl.insertAdjacentHTML('beforeend', '<div class="gs-notice">' + esc(T('failed')) + '</div>');
    });
    window.addEventListener('popstate', function () {
        go(new URLSearchParams(location.search).get('q') || '', false);
    });

    if (window.FreeITSMSearchBox) window.FreeITSMSearchBox.attach(input, DATA, { onSubmit: function (q) { go(q, true); } });
    history.replaceState({ q: input.value.trim() }, '', location.href);
    go(input.value, false);
})();
