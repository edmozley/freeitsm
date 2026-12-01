/**
 * Per-company override tables that list only the companies with an override (GH #398).
 *
 * A settings table of "every company, each with its own choice or (inherit)" does not
 * work with 3,000 companies (@pappas81). This keeps the table's rows as they are - every
 * company, in the page - but HIDES the ones that follow the install's setting, and adds:
 *
 *   - "Add a company": search by name; the company's row appears, to set its own choice
 *   - Remove on each row: puts it back to following the install's setting, and hides it
 *
 * TRAP: rows are hidden, never removed. Each table's Save sends every row, and a company
 * left out of the save would keep its old override - so a "removed" row must still be
 * there, set back to inherit, for Save to clear it. Nothing about saving changes.
 *
 *   CompanyOverrides.attach(tbody)   after the table's rows are drawn
 *
 * A row is overridden when any of its selects has a value other than '' (inherit).
 */
(function () {
    'use strict';

    function T(k, p) { return window.t ? window.t('common.company_overrides.' + k, p) : k; }
    function esc(s) {
        return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }
    let seq = 0;

    function overridden(tr) {
        return [...tr.querySelectorAll('select')].some(function (s) { return s.value !== ''; });
    }

    function attach(tbody) {
        if (!tbody) return;
        const table = tbody.closest('table');
        const rows = [...tbody.querySelectorAll('tr[data-id]')];
        const name = function (tr) { return (tr.cells[0] && tr.cells[0].textContent || '').trim(); };

        // A header cell for the Remove column, once.
        const head = table && table.tHead && table.tHead.rows[0];
        if (head && !head.querySelector('.co-th')) { const th = document.createElement('th'); th.className = 'co-th'; head.appendChild(th); }

        rows.forEach(function (tr) {
            if (!tr.querySelector('.co-remove')) {
                const td = document.createElement('td');
                td.innerHTML = '<button type="button" class="btn-link-small co-remove">' + esc(T('remove')) + '</button>';
                tr.appendChild(td);
                td.querySelector('button').addEventListener('click', function () {
                    tr.querySelectorAll('select').forEach(function (s) { s.value = ''; s.dispatchEvent(new Event('change', { bubbles: true })); });
                    tr.hidden = true;
                    refresh();
                });
            }
            tr.hidden = !overridden(tr);
        });

        // The Add line, once, after the table.
        let bar = table.nextElementSibling && table.nextElementSibling.classList && table.nextElementSibling.classList.contains('co-bar') ? table.nextElementSibling : null;
        if (!bar) {
            const listId = 'coList' + (++seq);
            bar = document.createElement('div');
            bar.className = 'co-bar';
            bar.innerHTML = '<p class="co-note"></p>'
                + '<div class="co-add"><input type="text" class="co-input" list="' + listId + '" autocomplete="off" placeholder="' + esc(T('add_placeholder')) + '">'
                + '<datalist id="' + listId + '"></datalist>'
                + '<button type="button" class="btn btn-secondary btn-sm co-add-btn">' + esc(T('add')) + '</button></div>';
            table.parentNode.insertBefore(bar, table.nextSibling);
            const input = bar.querySelector('.co-input');
            const add = function () {
                const want = input.value.trim().toLowerCase();
                if (!want) return;
                const tr = rows.find(function (r) { return r.hidden && name(r).toLowerCase() === want; })
                        || rows.find(function (r) { return r.hidden && name(r).toLowerCase().indexOf(want) === 0; });
                if (!tr) { if (typeof showToast === 'function') showToast(T('not_found'), 'error'); return; }
                tr.hidden = false;
                input.value = '';
                refresh();
                const first = tr.querySelector('select');
                if (first) first.focus();
            };
            bar.querySelector('.co-add-btn').addEventListener('click', add);
            input.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); add(); } });
        }

        function refresh() {
            const hidden = rows.filter(function (r) { return r.hidden; });
            const shown = rows.length - hidden.length;
            table.hidden = shown === 0;
            bar.querySelector('.co-note').textContent = shown === 0 ? T('none') : T('others', { n: hidden.length });
            bar.querySelector('datalist').innerHTML = hidden.map(function (r) { return '<option value="' + esc(name(r)) + '">'; }).join('');
            bar.querySelector('.co-add').hidden = hidden.length === 0;
        }
        refresh();
    }

    window.CompanyOverrides = { attach: attach };
})();
