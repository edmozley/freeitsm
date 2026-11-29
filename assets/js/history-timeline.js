/**
 * The history timeline (GH #430) - one component for a task's History and a ticket's Audit.
 *
 * Newest first, one line per event: what happened, who, when (and, for a time entry, the
 * work date beside it), with a filter built from the kinds of change this record actually
 * has - never an empty choice. Each page hands it ITS entries already turned into words:
 *
 *   HistoryTimeline.open({ title, entries })           in a dialog
 *   HistoryTimeline.render(host, { entries })          inline (the ticket workspace)
 *
 *   entry = { at: 'YYYY-MM-DD HH:MM:SS' (UTC), who: 'Jane' | null, text: 'Priority: Normal → High',
 *             category: 'priority', categoryLabel: 'Priority', note: 'as it is now' | '',
 *             action: { label: 'View', run: function () {} } | null }
 *
 * Everything shown is escaped here; a page never passes markup.
 */
(function () {
    'use strict';

    function esc(s) {
        return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }
    function T(k, p) { return window.t ? window.t('common.history.' + k, p) : k; }

    /** "29 Nov 2026 14:05" in the viewer's zone, from a stored UTC time. */
    function when(at) {
        if (!at) return '';
        const d = new Date(String(at).replace(' ', 'T') + (String(at).length <= 19 ? 'Z' : ''));
        if (isNaN(d)) return String(at);
        try {
            return d.toLocaleString(undefined, { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
        } catch (e) { return d.toISOString().slice(0, 16).replace('T', ' '); }
    }

    function draw(host, entries, state) {
        const cats = [];
        entries.forEach(function (e) { if (e.category && !cats.some(function (c) { return c.key === e.category; })) cats.push({ key: e.category, label: e.categoryLabel || e.category }); });
        cats.sort(function (a, b) { return a.label.localeCompare(b.label); });
        if (state.filter && !cats.some(function (c) { return c.key === state.filter; })) state.filter = '';
        const shown = state.filter ? entries.filter(function (e) { return e.category === state.filter; }) : entries;

        host.innerHTML =
            (cats.length > 1 ? '<div class="ht-filter" role="toolbar" aria-label="' + esc(T('filter')) + '">'
                + '<button type="button" class="ht-chip' + (state.filter ? '' : ' active') + '" data-cat="">' + esc(T('all', { n: entries.length })) + '</button>'
                + cats.map(function (c) {
                    const n = entries.filter(function (e) { return e.category === c.key; }).length;
                    return '<button type="button" class="ht-chip' + (state.filter === c.key ? ' active' : '') + '" data-cat="' + esc(c.key) + '">' + esc(c.label) + ' <span>' + n + '</span></button>';
                }).join('') + '</div>' : '')
            + (shown.length ? '<ol class="ht-list">' + shown.map(function (e, i) {
                return '<li class="ht-item">'
                    + '<div class="ht-what">' + esc(e.text)
                    + (e.action ? ' <button type="button" class="ht-action" data-i="' + i + '">' + esc(e.action.label) + '</button>' : '')
                    + (e.note ? ' <span class="ht-note">' + esc(e.note) + '</span>' : '') + '</div>'
                    + '<div class="ht-meta">' + esc(e.who || T('nobody')) + ' &middot; ' + esc(when(e.at)) + '</div>'
                    + '</li>';
            }).join('') + '</ol>' : '<p class="ht-empty">' + esc(T('none')) + '</p>');

        host.querySelectorAll('.ht-chip').forEach(function (b) {
            b.addEventListener('click', function () { state.filter = b.getAttribute('data-cat') || ''; draw(host, entries, state); });
        });
        host.querySelectorAll('.ht-action').forEach(function (b) {
            b.addEventListener('click', function () { const e = shown[Number(b.getAttribute('data-i'))]; if (e && e.action) e.action.run(); });
        });
    }

    function render(host, opts) {
        if (!host) return;
        draw(host, opts.entries || [], { filter: opts.filter || '' });
    }

    function close() {
        const m = document.getElementById('historyTimelineModal');
        if (m) m.remove();
        document.removeEventListener('keydown', onKey);
    }
    function onKey(e) { if (e.key === 'Escape') close(); }

    function open(opts) {
        close();
        const m = document.createElement('div');
        m.className = 'modal active';
        m.id = 'historyTimelineModal';
        m.innerHTML = '<div class="modal-content ht-modal" role="dialog" aria-modal="true" aria-labelledby="htTitle">'
            + '<div class="modal-header"><span id="htTitle">' + esc(opts.title || T('title')) + '</span></div>'
            + '<div class="modal-body"><div id="htBody"></div></div>'
            + '<div class="modal-footer"><button type="button" class="btn btn-secondary" id="htClose">' + esc(window.t ? window.t('common.close') : 'Close') + '</button></div>'
            + '</div>';
        document.body.appendChild(m);
        m.addEventListener('click', function (e) { if (e.target === m) close(); });
        m.querySelector('#htClose').addEventListener('click', close);
        document.addEventListener('keydown', onKey);
        render(m.querySelector('#htBody'), opts);
    }

    /** A before / after view of two pieces of text (a description revision). HTML is cleaned first. */
    function compare(title, before, after) {
        const clean = function (h) {
            if (!h) return '<p class="ht-empty">' + esc(T('empty_text')) + '</p>';
            // The one cleaner (assets/js/safe-html.js); without it, fail closed - shown as text.
            return typeof window.safeHtmlFragment === 'function' ? window.safeHtmlFragment(h) : esc(h);
        };
        const m = document.createElement('div');
        m.className = 'modal active';
        m.id = 'historyCompareModal';
        m.innerHTML = '<div class="modal-content ht-modal ht-compare-modal" role="dialog" aria-modal="true">'
            + '<div class="modal-header"><span>' + esc(title) + '</span></div>'
            + '<div class="modal-body"><div class="ht-compare">'
            + '<div><div class="ht-compare-h">' + esc(T('before')) + '</div><div class="ht-compare-box">' + clean(before) + '</div></div>'
            + '<div><div class="ht-compare-h">' + esc(T('after')) + '</div><div class="ht-compare-box">' + clean(after) + '</div></div>'
            + '</div></div>'
            + '<div class="modal-footer"><button type="button" class="btn btn-secondary">' + esc(window.t ? window.t('common.close') : 'Close') + '</button></div></div>';
        document.body.appendChild(m);
        const shut = function () { m.remove(); };
        m.querySelector('.modal-footer button').addEventListener('click', shut);
        m.addEventListener('click', function (e) { if (e.target === m) shut(); });
    }

    window.HistoryTimeline = { open: open, render: render, close: close, compare: compare };
})();
