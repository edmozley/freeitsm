/**
 * The File question on a form (#625) - the same control on the analyst's filler and the
 * self-service portal.
 *
 *   FormFiles.html(field)        the control's markup, inside the question's wrapper
 *   FormFiles.attach(root)       wire Add / Remove once the markup is on the page
 *   FormFiles.count(fieldId)     how many files are chosen (for "required")
 *   FormFiles.hasAny()           any files at all - then Submit posts multipart
 *   FormFiles.appendTo(fd)       put them on a FormData as files[<fieldId>][]
 *   FormFiles.list(value)        a stored answer as [{id, name, size}] (submissions, PDF)
 *
 * The files stay in the browser until Submit: a draft keeps the other answers, never the
 * files (they are added when the request is sent). The server checks every file again -
 * the kinds, the size and the count here only save a wasted upload.
 */
(function (global) {
    'use strict';

    var held = {};   // fieldId -> [File]
    var KINDS = {
        any: '',
        documents: '.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.csv,.rtf',
        pdf: '.pdf,application/pdf',
        images: 'image/*',
        spreadsheets: '.xls,.xlsx,.csv'
    };

    function T(key, vars) {
        var s = global.t ? global.t('common.form_files.' + key, vars || {}) : key;
        return s;
    }
    function esc(s) {
        return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }
    function cfgOf(f) {
        var c = f && f.config;
        if (typeof c === 'string') { try { c = JSON.parse(c); } catch (e) { c = {}; } }
        c = c || {};
        var max = parseInt(c.file_max, 10);
        return {
            max: max >= 1 && max <= 10 ? max : 1,
            kinds: KINDS.hasOwnProperty(c.file_types) ? c.file_types : 'any',
            maxMb: parseInt(c.file_max_mb, 10) || 0
        };
    }
    function size(n) {
        n = Number(n) || 0;
        if (n >= 1048576) return (n / 1048576).toFixed(1) + ' MB';
        if (n >= 1024) return Math.round(n / 1024) + ' KB';
        return n + ' B';
    }

    function html(f) {
        var c = cfgOf(f);
        var hint = c.max > 1 ? T('hint_many', { n: c.max }) : T('hint_one');
        if (c.kinds !== 'any') hint += ' ' + T('kind_' + c.kinds);
        if (c.maxMb) hint += ' ' + T('hint_mb', { n: c.maxMb });
        return '<div class="form-files" data-file-field="' + esc(f.id) + '" data-max="' + c.max + '" data-max-mb="' + c.maxMb + '">'
             + '<input type="file" class="form-files-input"' + (c.max > 1 ? ' multiple' : '')
             + (KINDS[c.kinds] ? ' accept="' + esc(KINDS[c.kinds]) + '"' : '') + ' hidden>'
             + '<button type="button" class="form-files-add">' + esc(T('add')) + '</button>'
             + '<span class="form-files-hint">' + esc(hint) + '</span>'
             + '<ul class="form-files-list"></ul>'
             + '<div class="form-files-note">' + esc(T('sent_note')) + '</div>'
             + '</div>';
    }

    function draw(box) {
        var id = box.getAttribute('data-file-field');
        var list = held[id] || [];
        box.querySelector('.form-files-list').innerHTML = list.map(function (file, i) {
            return '<li><span class="form-files-name">' + esc(file.name) + '</span> <span class="form-files-size">' + esc(size(file.size)) + '</span>'
                 + ' <button type="button" class="form-files-remove" data-i="' + i + '">' + esc(T('remove')) + '</button></li>';
        }).join('');
        var max = parseInt(box.getAttribute('data-max'), 10) || 1;
        box.querySelector('.form-files-add').disabled = list.length >= max;
    }

    function attach(root) {
        if (!root || root.dataset.formFiles) return;
        root.dataset.formFiles = '1';
        root.addEventListener('click', function (e) {
            var add = e.target.closest('.form-files-add');
            var rm = e.target.closest('.form-files-remove');
            var box = e.target.closest('.form-files');
            if (!box) return;
            if (add) { box.querySelector('.form-files-input').click(); return; }
            if (rm) {
                var id = box.getAttribute('data-file-field');
                (held[id] || []).splice(parseInt(rm.getAttribute('data-i'), 10), 1);
                draw(box);
                box.dispatchEvent(new Event('change', { bubbles: true }));
            }
        });
        root.addEventListener('change', function (e) {
            if (!e.target.classList || !e.target.classList.contains('form-files-input')) return;
            var box = e.target.closest('.form-files');
            var id = box.getAttribute('data-file-field');
            var max = parseInt(box.getAttribute('data-max'), 10) || 1;
            var maxMb = parseInt(box.getAttribute('data-max-mb'), 10) || 0;
            var list = held[id] = held[id] || [];
            var tooBig = [];
            Array.prototype.forEach.call(e.target.files || [], function (file) {
                if (list.length >= max) return;
                if (maxMb && file.size > maxMb * 1048576) { tooBig.push(file.name); return; }
                list.push(file);
            });
            e.target.value = '';
            draw(box);
            if (tooBig.length && global.showToast) global.showToast(T('too_big', { name: tooBig.join(', '), n: maxMb }), 'error');
        });
    }

    function count(fieldId) { return (held[String(fieldId)] || []).length; }
    function hasAny() { return Object.keys(held).some(function (k) { return held[k].length > 0; }); }
    function appendTo(fd) {
        Object.keys(held).forEach(function (id) {
            held[id].forEach(function (file) { fd.append('files[' + id + '][]', file, file.name); });
        });
    }
    function reset() { held = {}; }
    function list(value) {
        var v = value;
        if (typeof v === 'string') { try { v = JSON.parse(v); } catch (e) { v = []; } }
        return Array.isArray(v) ? v.filter(function (x) { return x && typeof x === 'object' && x.id; }) : [];
    }

    global.FormFiles = { html: html, attach: attach, count: count, hasAny: hasAny, appendTo: appendTo, reset: reset, list: list, size: size };
})(window);
