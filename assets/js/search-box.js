/*
 * Global Search box: keyword pickers (results page and home page).
 *
 * While the caret is in a keyword token, a small picker opens under the box:
 *   in:       the modules this analyst may search
 *   company:  the companies they may access (multi-company installs only)
 *   after: / before:  a date box
 * Picking writes the token's text; the text stays the source of truth, so the
 * box works the same whether or not a picker was used.
 *
 * Keys while a picker is open: ↑/↓ move, Enter picks (and does not submit),
 * Esc closes and keeps the text, Tab closes. Enter with no picker open submits.
 *
 * Needs window.FreeITSMGlobalSearch (assets/js/global-search.js) for the
 * keyword grammar. Data: { groups:[{key,label}], companies:[{id,name}], multi_company }.
 */
(function () {
    'use strict';
    var open = new WeakMap();   // input -> close function, while its picker is open

    function attach(input, data, opts) {
        var G = window.FreeITSMGlobalSearch;
        if (!input || !G) return;
        data = data || { groups: [], companies: [], multi_company: false };
        opts = opts || {};
        var T = function (k) { return window.t ? window.t('search.' + k) : k; };
        var box = input.closest('.gs-box') || input.parentNode;
        var form = input.form;
        var picker = document.createElement('div');
        picker.className = 'gs-picker';
        picker.id = (input.id || 'gs') + '-picker';
        picker.hidden = true;
        box.appendChild(picker);
        input.setAttribute('role', 'combobox');
        input.setAttribute('aria-autocomplete', 'list');
        input.setAttribute('aria-expanded', 'false');
        input.setAttribute('aria-controls', picker.id);

        var state = { token: null, items: [], active: -1 };

        function close() {
            picker.hidden = true;
            picker.innerHTML = '';
            state.token = null; state.items = []; state.active = -1;
            input.setAttribute('aria-expanded', 'false');
            input.removeAttribute('aria-activedescendant');
            open.delete(input);
        }

        function write(value) {
            if (!state.token) return;
            var key = state.token.key;
            var text = G.replaceToken(input.value, state.token, key, value);
            var end = state.token.start + (key + ':' + (/\s/.test(value) ? '"' + value + '"' : value)).length;
            if (end >= text.length) { text += ' '; }
            input.value = text;
            close();
            input.focus();
            input.setSelectionRange(end + 1, end + 1);
        }

        function setActive(i) {
            var opts = picker.querySelectorAll('[role="option"]');
            if (!opts.length) return;
            state.active = (i + opts.length) % opts.length;
            opts.forEach(function (o, n) { o.setAttribute('aria-selected', n === state.active ? 'true' : 'false'); });
            input.setAttribute('aria-activedescendant', opts[state.active].id);
            opts[state.active].scrollIntoView({ block: 'nearest' });
        }

        function showList(title, items) {
            state.items = items;
            picker.innerHTML = '';
            var h = document.createElement('div');
            h.className = 'gs-picker-title';
            h.textContent = title;
            picker.appendChild(h);
            var list = document.createElement('div');
            list.setAttribute('role', 'listbox');
            items.forEach(function (it, i) {
                var o = document.createElement('div');
                o.setAttribute('role', 'option');
                o.id = picker.id + '-' + i;
                o.textContent = it.label;
                o.addEventListener('mousedown', function (e) { e.preventDefault(); write(it.value); });
                list.appendChild(o);
            });
            picker.appendChild(list);
            if (!items.length) { close(); return; }
            picker.hidden = false;
            input.setAttribute('aria-expanded', 'true');
            open.set(input, close);
            setActive(0);
        }

        function showDate(tok) {
            state.items = [];
            picker.innerHTML = '';
            var h = document.createElement('div');
            h.className = 'gs-picker-title';
            h.textContent = T('pick_date');
            var d = document.createElement('input');
            d.type = 'date';
            if (/^\d{4}-\d{2}-\d{2}$/.test(tok.value)) d.value = tok.value;
            d.addEventListener('change', function () { if (d.value) write(d.value); });
            d.addEventListener('keydown', function (e) {
                if (e.key === 'Escape') { e.preventDefault(); close(); input.focus(); }
                if (e.key === 'Enter') { e.preventDefault(); if (d.value) write(d.value); }
            });
            picker.appendChild(h);
            picker.appendChild(d);
            picker.hidden = false;
            input.setAttribute('aria-expanded', 'true');
            open.set(input, close);
        }

        function refresh() {
            var tok = G.tokenAt(input.value, input.selectionStart == null ? input.value.length : input.selectionStart);
            if (!tok) { close(); return; }
            if (state.token && state.token.key === tok.key && state.token.start === tok.start && tok.key !== 'in' && tok.key !== 'company') {
                state.token = tok;   // still in the same date token: keep the date box as it is
                return;
            }
            state.token = tok;
            var q = tok.value.toLowerCase();
            if (tok.key === 'in') {
                showList(T('pick_group'), (data.groups || [])
                    .filter(function (g) { return !q || g.key.indexOf(q) === 0 || g.label.toLowerCase().indexOf(q) === 0; })
                    .map(function (g) { return { label: g.label, value: g.key }; }));
            } else if (tok.key === 'company') {
                if (!data.multi_company) { close(); return; }
                showList(T('pick_company'), (data.companies || [])
                    .filter(function (c) { return !q || c.name.toLowerCase().indexOf(q) >= 0; })
                    .slice(0, 50)
                    .map(function (c) { return { label: c.name, value: c.name }; }));
            } else {
                showDate(tok);
            }
        }

        input.addEventListener('input', refresh);
        input.addEventListener('click', refresh);
        input.addEventListener('keyup', function (e) {
            if (e.key === 'ArrowLeft' || e.key === 'ArrowRight' || e.key === 'Home' || e.key === 'End') refresh();
        });
        input.addEventListener('keydown', function (e) {
            if (picker.hidden) return;
            if (e.key === 'Escape') { e.preventDefault(); close(); return; }
            if (e.key === 'Tab') { close(); return; }
            if (!state.items.length) {
                if (e.key === 'ArrowDown') { var d = picker.querySelector('input[type="date"]'); if (d) { e.preventDefault(); d.focus(); } }
                if (e.key === 'Enter') {
                    // A date already typed in full: close the date box and let Enter search.
                    // Half-typed: just close it, so the date can be finished.
                    var complete = state.token && /^\d{4}-\d{2}-\d{2}$/.test(state.token.value);
                    close();
                    if (!complete) e.preventDefault();
                }
                return;
            }
            if (e.key === 'ArrowDown') { e.preventDefault(); setActive(state.active + 1); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); setActive(state.active - 1); }
            else if (e.key === 'Enter') {
                e.preventDefault();   // pick, never submit
                var it = state.items[state.active];
                if (it) write(it.value);
            }
        });
        document.addEventListener('mousedown', function (e) {
            if (!picker.hidden && !box.contains(e.target)) close();
        });
        if (form && opts.onSubmit) {
            form.addEventListener('submit', function (e) {
                e.preventDefault();
                if (!picker.hidden) return;
                opts.onSubmit(input.value.trim());
            });
        }
    }

    window.FreeITSMSearchBox = {
        attach: attach,
        isOpen: function (input) { return open.has(input); }
    };
})();
