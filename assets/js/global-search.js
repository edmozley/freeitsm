/*
 * Global Search - the results page (search/index.php).
 *
 * The query TEXT is the source of truth: the tabs, dropdowns and filter ticks
 * are drawn from it and write back to it, and the URL carries ?q= (plus
 * &sort=newest, an order rather than a filter), so a search can be bookmarked,
 * shared and walked with Back/Forward. Results come from api/search/query.php.
 *
 * Two layouts, the analyst's choice (user preference search_layout, the two
 * buttons beside the box): list - tabs per type and one column; split - type
 * ticks, date and company on the left, results, and the picked result's preview
 * on the right, walked with the arrow keys. Split needs a wide window
 * (splitActive()); narrower it is drawn as the list, without changing the
 * saved choice.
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
    var clearBtn = document.getElementById('gs-clear');
    var tabsEl = document.getElementById('gs-tabs');
    var dropdownsEl = document.getElementById('gs-dropdowns');
    var filtersEl = document.getElementById('gs-filters');
    var summaryRow = document.getElementById('gs-summary-row');
    var summaryEl = document.getElementById('gs-summary');
    var sortEl = document.getElementById('gs-sort');
    var noticesEl = document.getElementById('gs-notices');
    var previewEl = document.getElementById('gs-preview');
    var T = function (k, p) { return window.t ? window.t('search.' + k, p) : k; };
    var groupLabel = function (g) { return T('groups.' + g); };
    var fmt = function (v) { return window.fmtDate ? window.fmtDate(v) : String(v || '').slice(0, 10); };
    // rows: every result drawn, in screen order - what ↑ ↓ walk and the preview shows.
    var current = { q: '', sort: 'relevance', offset: 0, data: null, results: [], rows: [], selected: -1, expanded: false };
    var seq = 0;

    // Each result type's group (for its colour) and icon. Feather-style, 24-unit.
    var TYPE_GROUP = { ticket: 'tickets', task: 'tasks', change: 'changes', problem: 'problems', contract: 'contracts',
                       project: 'projects', kb_article: 'knowledge', document: 'documents' };
    var ICON_PATHS = {
        tickets:   '<path d="M3 7a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v3a2 2 0 0 0 0 4v3a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-3a2 2 0 0 0 0-4z"/><line x1="13" y1="5" x2="13" y2="19" stroke-dasharray="2 2"/>',
        tasks:     '<polyline points="9 11 12 14 22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/>',
        changes:   '<polyline points="23 4 23 10 17 10"/><polyline points="1 20 1 14 7 14"/><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"/>',
        problems:  '<path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/>',
        contracts: '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><path d="M8 17c1.5-2 2.5-2 3.5 0s2 2 4.5-1"/>',
        projects:  '<rect x="3" y="3" width="18" height="18" rx="2"/><line x1="8" y1="8" x2="8" y2="16"/><line x1="12" y1="8" x2="12" y2="13"/><line x1="16" y1="8" x2="16" y2="11"/>',
        knowledge: '<path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/><line x1="9" y1="7" x2="16" y2="7"/><line x1="9" y1="11" x2="14" y2="11"/>',
        documents: '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="8" y1="13" x2="16" y2="13"/><line x1="8" y1="17" x2="13" y2="17"/>'
    };
    function typeIcon(group, size) {
        return '<svg viewBox="0 0 24 24" width="' + (size || 18) + '" height="' + (size || 18) + '" fill="none" stroke="currentColor"'
             + ' stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + (ICON_PATHS[group] || ICON_PATHS.documents) + '</svg>';
    }

    // ── The layout ────────────────────────────────────────────────────────
    var WIDE = window.matchMedia ? window.matchMedia('(min-width: 1100px)') : { matches: true };
    /** True when the split layout is chosen AND the window is wide enough to draw it. */
    function splitActive() { return document.body.classList.contains('gs-view-split') && WIDE.matches; }

    function setView(view) {
        document.body.classList.toggle('gs-view-split', view === 'split');
        document.body.classList.toggle('gs-view-list', view !== 'split');
        document.querySelectorAll('.gs-view-btn').forEach(function (b) { b.setAttribute('aria-pressed', b.dataset.view === view ? 'true' : 'false'); });
        if (current.data) render(current.data);
        // A personal preference: saved for next time; this page has already switched.
        fetch(BASE + 'api/system/set_user_preference.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ key: 'search_layout', value: view })
        }).then(function (r) { return r.json(); }).then(function (d) {
            if (!d || !d.success) throw new Error((d && d.error) || 'failed');
        }).catch(function () {
            noticesEl.insertAdjacentHTML('beforeend', '<div class="gs-notice">' + esc(T('layout_not_saved')) + '</div>');
        });
    }

    // ── Keywords in q ─────────────────────────────────────────────────────
    /** q with every in: replaced by one in: per group in list (none: every group). */
    function setGroups(q, list) {
        var kept = tokens(q).filter(function (t) { var k = keyOf(t); return !k || k.key !== 'in'; });
        return list.map(function (g) { return 'in:' + g; }).concat(kept).join(' ');
    }
    /** The words of q without its keywords - what the summary says was searched for. */
    function plainText(q) {
        return tokens(q).filter(function (t) { return !keyOf(t); }).join(' ');
    }
    function ymd(d) {
        return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    }
    /** The date presets, as the after: day each one writes. */
    function presetDays() {
        var d30 = new Date(); d30.setDate(d30.getDate() - 30);
        var d12 = new Date(); d12.setFullYear(d12.getFullYear() - 1);
        return { d30: ymd(d30), d12: ymd(d12) };
    }
    /** Which date choice q holds: any, d30, d12 or custom. */
    function datePreset(kw) {
        if (!kw.after && !kw.before) return 'any';
        var p = presetDays();
        if (!kw.before && kw.after === p.d30) return 'd30';
        if (!kw.before && kw.after === p.d12) return 'd12';
        return 'custom';
    }
    function customLabel(kw) {
        if (kw.after && kw.before) return T('custom_dates', { from: chipDate(kw.after), to: chipDate(kw.before) });
        if (kw.after) return T('after_chip', { date: chipDate(kw.after) });
        return T('before_chip', { date: chipDate(kw.before) });
    }
    /** q with the date choice applied. 'custom' is not applied here: it opens the date picker. */
    function applyDate(q, choice) {
        q = setKeyword(setKeyword(q, 'after', null), 'before', null);
        var p = presetDays();
        if (choice === 'd30') return setKeyword(q, 'after', p.d30);
        if (choice === 'd12') return setKeyword(q, 'after', p.d12);
        return q;
    }
    /** Type a keyword into the box so its picker opens (assets/js/search-box.js). */
    function openPicker(key) {
        input.value = (input.value.trim() + ' ' + key + ':').trim();
        input.focus();
        input.setSelectionRange(input.value.length, input.value.length);
        input.dispatchEvent(new Event('input', { bubbles: true }));
        syncClear();
    }

    // ── Searching ─────────────────────────────────────────────────────────
    function urlFor(q, sort) {
        return '?q=' + encodeURIComponent(q) + (sort === 'newest' ? '&sort=newest' : '');
    }

    function go(q, push, sort) {
        q = String(q || '').trim();
        if (sort) current.sort = sort === 'newest' ? 'newest' : 'relevance';
        input.value = q;
        syncClear();
        if (push) history.pushState({ q: q, sort: current.sort }, '', urlFor(q, current.sort));
        document.title = T('title') + (q ? ': ' + q : '');
        current.expanded = false;
        current.selected = -1;
        run(q, 0);
    }

    async function run(q, offset) {
        var mine = ++seq;
        current.q = q;
        sortEl.value = current.sort;
        if (!q) {
            current.data = null;
            clearChrome();
            resultsEl.innerHTML = '<p class="gs-empty">' + esc(T('type_something')) + '</p>';
            return;
        }
        if (!offset) resultsEl.innerHTML = '<p class="gs-empty">' + esc(T('searching')) + '</p>';
        try {
            var r = await fetch(BASE + 'api/search/query.php?q=' + encodeURIComponent(q) + (offset ? '&offset=' + offset : '')
                                + (current.sort === 'newest' ? '&sort=newest' : ''),
                                { headers: { 'Accept': 'application/json' } });
            var d = await r.json();
            if (mine !== seq) return;   // a newer search has started
            if (!d.success) throw new Error(d.error || 'failed');
            current.results = offset ? current.results.concat(d.results || []) : (d.results || []);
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
            clearChrome();
            resultsEl.innerHTML = '<p class="gs-empty">' + esc(T('failed')) + '</p>';
        }
    }

    function clearChrome() {
        tabsEl.innerHTML = ''; dropdownsEl.innerHTML = ''; filtersEl.innerHTML = ''; noticesEl.innerHTML = '';
        summaryRow.hidden = true; previewEl.innerHTML = '';
        current.rows = []; current.selected = -1;
    }

    // ── Drawing: tabs, dropdowns, filters, summary ────────────────────────
    function countsOf(d) { return d.counts || {}; }
    function allTotal(d) {
        var c = countsOf(d);
        return DATA.groups.reduce(function (s, g) { return s + (c[g.key] || 0); }, 0);
    }

    function renderTabs(d) {
        var kw = parseChips(current.q), c = countsOf(d);
        var active = kw.groups.length === 1 ? kw.groups[0] : (kw.groups.length ? null : 'all');
        var tab = function (key, label, n, q) {
            return '<a class="gs-tab' + (active === key ? ' active' : '') + '" href="' + esc(urlFor(q, current.sort)) + '" data-q="' + esc(q) + '"'
                 + (active === key ? ' aria-current="page"' : '') + '>' + esc(label) + ' <span class="gs-tab-n">' + n + '</span></a>';
        };
        var html = tab('all', T('all_groups'), allTotal(d), setKeyword(current.q, 'in', null));
        DATA.groups.forEach(function (g) {
            if ((c[g.key] || 0) > 0 || active === g.key) html += tab(g.key, g.label, c[g.key] || 0, setKeyword(current.q, 'in', g.key));
        });
        tabsEl.innerHTML = html;
    }

    function dateOptions(kw) {
        var preset = datePreset(kw);
        var opt = function (v, label) { return '<option value="' + v + '"' + (preset === v ? ' selected' : '') + '>' + esc(label) + '</option>'; };
        return opt('any', T('any_date')) + opt('d30', T('last_30_days')) + opt('d12', T('last_12_months'))
             + (preset === 'custom' ? opt('custom', customLabel(kw)) : '')
             + '<option value="pick">' + esc(T('custom_range')) + '</option>';
    }
    function companyOptions(kw) {
        var chosen = kw.company ? kw.company.toLowerCase() : '';
        var found = false;
        var html = DATA.companies.map(function (c) {
            var on = c.name.toLowerCase() === chosen;
            if (on) found = true;
            return '<option value="' + esc(c.name) + '"' + (on ? ' selected' : '') + '>' + esc(c.name) + '</option>';
        }).join('');
        // A company typed by hand that is not one of the names: still shown as chosen.
        if (chosen && !found) html = '<option value="' + esc(kw.company) + '" selected>' + esc(T('company_named', { name: kw.company })) + '</option>' + html;
        return '<option value="">' + esc(T('all_companies')) + '</option>' + html;
    }

    function renderDropdowns() {
        var kw = parseChips(current.q);
        var html = '<select class="gs-select" data-filter="date" aria-label="' + esc(T('filter_created')) + '">' + dateOptions(kw) + '</select>';
        if (DATA.multi_company) html += '<select class="gs-select" data-filter="company" aria-label="' + esc(T('filter_company')) + '">' + companyOptions(kw) + '</select>';
        dropdownsEl.innerHTML = html;
    }

    function renderFilters(d) {
        var kw = parseChips(current.q), c = countsOf(d), preset = datePreset(kw);
        var html = '<div class="gs-filter-group"><div class="gs-filter-title">' + esc(T('filter_type')) + '</div>';
        DATA.groups.forEach(function (g) {
            var on = !kw.groups.length || kw.groups.indexOf(g.key) !== -1;
            html += '<label class="gs-check' + ((c[g.key] || 0) ? '' : ' gs-check-none') + '"><input type="checkbox" data-filter="type" value="' + esc(g.key) + '"' + (on ? ' checked' : '') + '>'
                  + '<span class="gs-check-label">' + esc(g.label) + '</span><span class="gs-check-n">' + (c[g.key] || 0) + '</span></label>';
        });
        html += '</div><div class="gs-filter-group"><div class="gs-filter-title">' + esc(T('filter_created')) + '</div>';
        [['any', T('any_date')], ['d30', T('last_30_days')], ['d12', T('last_12_months')]].forEach(function (o) {
            html += '<label class="gs-check"><input type="radio" name="gs-date" data-filter="date" value="' + o[0] + '"' + (preset === o[0] ? ' checked' : '') + '>'
                  + '<span class="gs-check-label">' + esc(o[1]) + '</span></label>';
        });
        html += '<label class="gs-check"><input type="radio" name="gs-date" data-filter="date" value="pick"' + (preset === 'custom' ? ' checked' : '') + '>'
              + '<span class="gs-check-label">' + esc(preset === 'custom' ? customLabel(kw) : T('custom_range')) + '</span></label></div>';
        if (DATA.multi_company) {
            html += '<div class="gs-filter-group"><div class="gs-filter-title">' + esc(T('filter_company')) + '</div>'
                  + '<select class="gs-select" data-filter="company" aria-label="' + esc(T('filter_company')) + '">' + companyOptions(kw) + '</select></div>';
        }
        filtersEl.innerHTML = html;
    }

    function renderSummary(d) {
        if (!d.ok) { summaryRow.hidden = true; return; }
        var n = d.group ? d.total : (d.groups || []).reduce(function (s, g) { return s + g.total; }, 0);
        var text = plainText(current.q);
        summaryEl.innerHTML = esc(!text ? T('summary_filters', { n: n }) : n === 1 ? T('summary_one', { q: text }) : T('summary', { n: n, q: text }))
            .replace(/^(\d[\d,.\s]*)/, '<strong>$1</strong>');
        summaryRow.hidden = false;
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

    // ── Drawing: results ──────────────────────────────────────────────────
    // A result's type as the preview endpoint names it (includes/record_preview.php).
    var PREVIEW_TYPE = { kb_article: 'knowledge_article' };

    /** The ⓘ preview badge (D8), or nothing when the page has no previews loaded. */
    function previewBadge(r) {
        if (!window.FreeITSMPreview || !r.type || !r.id) return '';
        return ' ' + window.FreeITSMPreview.badge(PREVIEW_TYPE[r.type] || r.type, r.id);
    }

    function titleLink(r, inner, cls) {
        if (!r.link) return '<span class="' + cls + '">' + inner + '</span>';
        // A link document: download.php answers with where it lives (JSON), so it is opened from that answer.
        return '<a class="' + cls + '" href="' + esc(BASE + r.link) + '"'
             + (r.type === 'document' && r.doc_kind === 'link' ? ' data-doc-link="' + esc(r.id) + '"' : '') + '>' + inner + '</a>';
    }

    function statusPill(s) {
        if (!s) return '';
        // The colour is a #hex the server checked; escaped all the same.
        return '<span class="gs-pill gs-status' + (s.closed ? ' closed' : '') + '">'
             + (s.colour ? '<span class="gs-dot" style="background:' + esc(s.colour) + '"></span>' : '') + esc(s.name) + '</span>';
    }

    function row(r, terms) {
        var idx = current.rows.length;
        current.rows.push(r);
        var group = TYPE_GROUP[r.type] || 'documents';
        var title = (r.reference ? '<span class="gs-ref">' + esc(r.reference) + '</span> ' : '') + highlight(r.title, terms);
        var meta = ['<span class="gs-type-name">' + esc(T('type.' + r.type)) + '</span>'];
        if (r.status) meta.push(statusPill(r.status));
        if (r.department) meta.push('<span class="gs-pill">' + esc(r.department) + '</span>');
        if (!(current.data && current.data.single_company) && r.company_name) meta.push('<span class="gs-pill gs-company">' + esc(r.company_name) + '</span>');
        if (r.created) meta.push('<span class="gs-meta-date">' + esc(T('created', { date: fmt(r.created) })) + '</span>');
        return '<li class="gs-row gs-t-' + group + (idx === current.selected ? ' selected' : '') + '" data-idx="' + idx + '">'
            + '<span class="gs-type-icon">' + typeIcon(group) + '</span>'
            + '<div class="gs-row-body">'
            + '<div class="gs-row-head">' + titleLink(r, title, 'gs-title') + previewBadge(r)
            + (r.internal ? ' <span class="gs-badge">' + esc(T('internal_note')) + '</span>' : '')
            + (r.created ? '<span class="gs-row-date">' + esc(fmt(r.created)) + '</span>' : '') + '</div>'
            + (r.snippet ? '<div class="gs-snippet">' + highlight(r.snippet, terms) + '</div>' : '')
            + '<div class="gs-meta">' + meta.join('') + '</div>'
            + '</div></li>';
    }

    function groupHead(label, n, more) {
        return '<div class="gs-group-head"><h2>' + esc(label) + ' <span class="gs-group-n">' + n + '</span></h2>' + (more || '') + '</div>';
    }

    function renderResults(d) {
        current.rows = [];
        var terms = d.terms || [];
        if (!d.ok) {
            var msg = d.reason === 'not_ready' ? (d.is_admin ? T('not_ready_admin') : T('not_ready'))
                    : d.reason === 'no_usable_terms' ? T('no_usable_terms') : T('none');
            resultsEl.innerHTML = '<p class="gs-empty">' + esc(msg) + '</p>';
            return;
        }
        if (d.group) {
            if (!current.results.length) { resultsEl.innerHTML = '<p class="gs-empty">' + esc(T('none')) + '</p>'; return; }
            var html = '<section class="gs-group">' + groupHead(groupLabel(d.group), d.total) + '<ul>'
                     + current.results.map(function (r) { return row(r, terms); }).join('') + '</ul>';
            if (d.next_offset != null) html += '<button type="button" class="gs-more" data-action="more">' + esc(T('more')) + '</button>';
            resultsEl.innerHTML = html + '</section>';
            return;
        }
        if (!d.groups || !d.groups.length) { resultsEl.innerHTML = '<p class="gs-empty">' + esc(T('none')) + '</p>'; return; }
        // Many groups: the strongest two, and one button for the rest (already loaded).
        var shown = d.groups, rest = [];
        if (!current.expanded && d.groups.length > 3) { shown = d.groups.slice(0, 2); rest = d.groups.slice(2); }
        var out = shown.map(function (g) {
            var q = setKeyword(current.q, 'in', g.group);
            var more = g.total > g.results.length
                ? '<a class="gs-see-all" href="' + esc(urlFor(q, current.sort)) + '" data-q="' + esc(q) + '">' + esc(T('see_all_short', { n: g.total })) + ' →</a>' : '';
            return '<section class="gs-group">' + groupHead(groupLabel(g.group), g.total, more)
                 + '<ul>' + g.results.map(function (r) { return row(r, terms); }).join('') + '</ul></section>';
        }).join('');
        if (rest.length) {
            var n = rest.reduce(function (s, g) { return s + g.total; }, 0);
            var labels = rest.map(function (g) { return groupLabel(g.group); });
            var list = window.Intl && Intl.ListFormat
                ? new Intl.ListFormat(document.documentElement.lang || undefined, { type: 'conjunction' }).format(labels)
                : labels.join(', ');
            out += '<button type="button" class="gs-more gs-more-groups" data-action="expand">' + esc(T('show_more_in', { n: n, groups: list })) + '</button>';
        }
        resultsEl.innerHTML = out;
    }

    function render(d) {
        renderNotices(d);
        renderSummary(d);
        if (splitActive()) { tabsEl.innerHTML = ''; dropdownsEl.innerHTML = ''; renderFilters(d); }
        else { filtersEl.innerHTML = ''; renderTabs(d); renderDropdowns(); }
        renderResults(d);
        if (splitActive()) {
            if (current.selected < 0 || current.selected >= current.rows.length) current.selected = current.rows.length ? 0 : -1;
            select(current.selected, false);
        } else {
            previewEl.innerHTML = '';
        }
    }

    // ── The preview (split layout) ────────────────────────────────────────
    var previewSeq = 0;
    function select(idx, scroll) {
        resultsEl.querySelectorAll('.gs-row.selected').forEach(function (el) { el.classList.remove('selected'); });
        current.selected = idx;
        var r = current.rows[idx];
        if (!r) { previewEl.innerHTML = current.data && current.data.ok ? '<p class="gs-empty">' + esc(T('preview_empty')) + '</p>' : ''; return; }
        var el = resultsEl.querySelector('.gs-row[data-idx="' + idx + '"]');
        if (el) { el.classList.add('selected'); if (scroll) el.scrollIntoView({ block: 'nearest' }); }
        drawPreview(r, null);
        if (window.FreeITSMPreview && window.FreeITSMPreview.get) {
            var mine = ++previewSeq;
            window.FreeITSMPreview.get(PREVIEW_TYPE[r.type] || r.type, r.id).then(function (p) {
                if (mine === previewSeq && current.rows[current.selected] === r && p) drawPreview(r, p);
            });
        }
    }

    function drawPreview(r, p) {
        var group = TYPE_GROUP[r.type] || 'documents', terms = (current.data && current.data.terms) || [];
        var fields = '';
        if (r.created) fields += '<div><div class="gs-pv-label">' + esc(T('preview_created')) + '</div><div class="gs-pv-value">' + esc(fmt(r.created)) + '</div></div>';
        if (r.company_name && !(current.data && current.data.single_company)) {
            fields += '<div><div class="gs-pv-label">' + esc(T('preview_company')) + '</div><div class="gs-pv-value">' + esc(r.company_name) + '</div></div>';
        }
        ((p && p.fields) || []).forEach(function (f) {
            if (f.value == null || f.value === '') return;
            fields += '<div><div class="gs-pv-label">' + esc(f.label) + '</div><div class="gs-pv-value">'
                    + (f.colour ? '<span class="gs-dot" style="background:' + esc(f.colour) + '"></span>' : '') + esc(f.value) + '</div></div>';
        });
        var text = r.snippet ? highlight(r.snippet, terms) : (p && p.lead ? esc(p.lead) : '');
        var open = r.link ? titleLink(r, esc(T('open')), 'gs-pv-open') : '';
        previewEl.innerHTML = '<div class="gs-pv">'
            + '<span class="gs-pv-type gs-t-' + group + '">' + typeIcon(group, 14) + esc(T('type.' + r.type)) + '</span>'
            + '<h3 class="gs-pv-title">' + (r.reference ? '<span class="gs-ref">' + esc(r.reference) + '</span> ' : '') + esc(r.title) + '</h3>'
            // The pills only until the record's own fields arrive: those say the status again.
            + ((r.status || r.department) && !(p && p.fields && p.fields.length) ? '<div class="gs-pv-pills">' + statusPill(r.status) + (r.department ? '<span class="gs-pill">' + esc(r.department) + '</span>' : '') + '</div>' : '')
            + (text ? '<div class="gs-pv-text">' + text + '</div>' : '')
            + (fields ? '<div class="gs-pv-fields">' + fields + '</div>' : '')
            + '<div class="gs-pv-actions">' + open
            + (r.link ? '<button type="button" class="gs-pv-copy" data-action="copy" title="' + esc(T('copy_title')) + '">' + esc(T('copy')) + '</button>' : '') + '</div>'
            + '<div class="gs-pv-keys">' + esc(T('keys_hint')) + '</div>'
            + '</div>';
    }

    // ── Wiring ────────────────────────────────────────────────────────────
    function syncClear() { clearBtn.hidden = input.value === ''; }
    input.addEventListener('input', syncClear);
    clearBtn.addEventListener('click', function () { input.value = ''; syncClear(); input.focus(); });

    if (!window.FreeITSMSearchBox) {
        // Without the pickers, the form submits here; with them, the box does (below).
        form.addEventListener('submit', function (e) { e.preventDefault(); go(input.value, true); });
    }

    document.addEventListener('click', function (e) {
        var vb = e.target.closest('.gs-view-btn');
        if (vb) { setView(vb.dataset.view); return; }
        var kwBtn = e.target.closest('.gs-kw');
        if (kwBtn) { openPicker(kwBtn.dataset.action); return; }
        if (e.target.closest('[data-action="copy"]')) {
            var r = current.rows[current.selected];
            if (!r || !r.link) return;
            var url = new URL(BASE + r.link, location.href).href;
            var done = function () { noticesEl.insertAdjacentHTML('beforeend', '<div class="gs-notice gs-notice-ok">' + esc(T('copied')) + '</div>');
                                     setTimeout(function () { var n = noticesEl.querySelector('.gs-notice-ok'); if (n) n.remove(); }, 2500); };
            if (navigator.clipboard) navigator.clipboard.writeText(url).then(done, function () { window.prompt(T('copy_title'), url); });
            else window.prompt(T('copy_title'), url);
            return;
        }
        var el = e.target.closest('[data-q], [data-action="more"], [data-action="expand"]');
        if (el && (resultsEl.contains(el) || tabsEl.contains(el))) {
            e.preventDefault();
            if (el.dataset.action === 'more') { if (current.data && current.data.next_offset != null) run(current.q, current.data.next_offset); return; }
            if (el.dataset.action === 'expand') { current.expanded = true; render(current.data); return; }
            go(el.dataset.q, true);
            return;
        }
        // Split layout: a click on a row (not on its link or badge) picks it for the preview.
        var rowEl = e.target.closest('.gs-row');
        if (rowEl && splitActive() && !e.target.closest('a, .rp-badge, button')) select(+rowEl.dataset.idx, false);
    });

    // The dropdowns and the filter panel: each writes its keyword into q.
    document.addEventListener('change', function (e) {
        var f = e.target.dataset && e.target.dataset.filter;
        if (!f || !(dropdownsEl.contains(e.target) || filtersEl.contains(e.target))) return;
        var q = current.q;
        if (f === 'date') {
            if (e.target.value === 'pick') { if (current.data) render(current.data); openPicker('after'); return; }
            go(applyDate(q, e.target.value), true);
        } else if (f === 'company') {
            go(setKeyword(q, 'company', e.target.value || null), true);
        } else if (f === 'type') {
            var ticked = Array.prototype.map.call(filtersEl.querySelectorAll('input[data-filter="type"]:checked'), function (c) { return c.value; });
            if (!ticked.length) { e.target.checked = true; return; }   // at least one type: searching in nothing finds nothing
            go(setGroups(q, ticked.length === DATA.groups.length ? [] : ticked), true);
        }
    });

    sortEl.addEventListener('change', function () { go(current.q, true, sortEl.value); });

    // ↑ ↓ walk the results and Enter opens the picked one - split layout, and only
    // when no box, list or picker has the keyboard.
    document.addEventListener('keydown', function (e) {
        if (!splitActive() || !current.rows.length || e.altKey || e.ctrlKey || e.metaKey) return;
        var a = document.activeElement;
        if (a && (/^(INPUT|SELECT|TEXTAREA|BUTTON|A)$/.test(a.tagName) || a.isContentEditable || a.closest('.rp-popover'))) return;
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            var i = current.selected + (e.key === 'ArrowDown' ? 1 : -1);
            if (i >= 0 && i < current.rows.length) select(i, true);
        } else if (e.key === 'Enter') {
            var link = resultsEl.querySelector('.gs-row[data-idx="' + current.selected + '"] a.gs-title');
            if (link) { e.preventDefault(); link.click(); }
        }
    });

    // The window crossing the wide/narrow line swaps the layout's parts.
    if (WIDE.addEventListener) WIDE.addEventListener('change', function () { if (current.data) render(current.data); });

    // A link document: ask download.php (which checks access and records it) where it
    // lives, and open that - only an http(s) address, never javascript: or data:.
    document.addEventListener('click', async function (e) {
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
        var p = new URLSearchParams(location.search);
        current.sort = p.get('sort') === 'newest' ? 'newest' : 'relevance';
        go(p.get('q') || '', false);
    });

    if (window.FreeITSMSearchBox) window.FreeITSMSearchBox.attach(input, DATA, { onSubmit: function (q) { go(q, true); } });
    current.sort = new URLSearchParams(location.search).get('sort') === 'newest' ? 'newest' : 'relevance';
    history.replaceState({ q: input.value.trim(), sort: current.sort }, '', location.href);
    go(input.value, false);
})();
