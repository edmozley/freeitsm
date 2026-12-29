/**
 * The Knowledge articles card on a CMDB configuration item (GH #639): the procedures,
 * troubleshooting and workarounds kept with the CI, a search to link one, and unlink.
 *
 *   KnowledgeCmdbLinks.mount(hostEl, { ci: id, base: BASE_URL, cardClass, headClass, titleClass, editable });
 *
 * Looks like the Projects card beside it - it uses project-links.css's .pl-* classes, which the
 * CI page already loads. Every rule (only articles the analyst may read, only CIs they can reach,
 * not with read-only CMDB access) is in includes/knowledge/cmdb_links.php.
 *
 * TRAP: the results list hangs under the search box (position: absolute). That is safe only
 * because .o2-card does not clip; on a card with overflow: hidden it would be cut off (GH #635) -
 * use a dialog there instead.
 */
(function () {
    'use strict';
    if (window.KnowledgeCmdbLinks) return;
    const L = (k, en, p) => (window.tf ? window.tf('cmdb.kb_links.' + k, en, p) : en);
    const esc = v => (v === null || v === undefined) ? '' : String(v).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const toast = (m, k) => { if (window.showToast) window.showToast(m, k); };

    async function call(base, path, body) {
        const opts = body === undefined ? {} : { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) };
        const r = await fetch(base + 'api/knowledge/' + path, Object.assign({ credentials: 'same-origin' }, opts));
        const d = await r.json();
        if (!d.success) throw new Error(d.error || 'Error');
        return d;
    }

    function mount(host, o) {
        if (!host) return;
        const base = o.base || window.APP_BASE || '/';
        const editable = o.editable !== false;
        let rows = [], ready = true;

        function draw() {
            if (!ready) { host.innerHTML = ''; host.hidden = true; return; }
            host.hidden = false;
            const list = rows.length
                ? '<ul class="pl-list">' + rows.map(a => '<li class="pl-row">'
                    + '<a class="pl-main" href="' + esc(base + 'knowledge/?article=' + a.id) + '">'
                    + '<span class="pl-text"><span class="pl-name">' + esc(a.title) + '</span>'
                    + '<span class="pl-sub">' + esc(L('audience_' + a.audience, a.audience)) + (a.is_published ? '' : ' &middot; ' + esc(L('draft', 'Draft'))) + (a.linked_by ? ' &middot; ' + esc(L('linked_by', 'Linked by {name}', { name: a.linked_by })) : '') + '</span></span></a>'
                    + (editable ? '<button type="button" class="pl-unlink" data-kc-unlink="' + a.id + '" title="' + esc(L('unlink', 'Unlink')) + '" aria-label="' + esc(L('unlink', 'Unlink')) + '">&times;</button>' : '')
                    + '</li>').join('') + '</ul>'
                : '<p class="pl-empty">' + esc(L('none', 'No knowledge articles linked yet.')) + '</p>';
            const add = editable ? '<div class="pl-add"><input type="text" placeholder="' + esc(L('add_ph', 'Link an article...')) + '" aria-label="' + esc(L('add_ph', 'Link an article...')) + '" autocomplete="off"><ul class="pl-results" hidden></ul></div>' : '';
            host.innerHTML = '<div class="' + esc(o.cardClass || 'pl-card') + '">'
                + '<div class="' + esc(o.headClass || 'pl-head') + '"><span class="' + esc(o.titleClass || 'pl-title') + '">' + esc(L('title', 'Knowledge articles')) + (rows.length ? ' <span class="pl-count">' + rows.length + '</span>' : '') + '</span></div>'
                + '<div class="pl-body">' + list + add + '</div></div>';
        }

        async function load() {
            try { const d = await call(base, 'cmdb_links.php?ci=' + o.ci); rows = d.articles || []; ready = d.ready !== false; }
            catch (e) { rows = []; }
            draw();
        }

        let timer = null;
        host.addEventListener('input', e => {
            const input = e.target.closest('.pl-add input'); if (!input) return;
            clearTimeout(timer);
            const list = host.querySelector('.pl-results');
            timer = setTimeout(async () => {
                try {
                    const d = await call(base, 'cmdb_links.php?ci=' + o.ci + '&pick=1&q=' + encodeURIComponent(input.value.trim()));
                    list.innerHTML = (d.articles || []).length
                        ? d.articles.map(a => '<li><button type="button" data-kc-link="' + a.id + '"><span class="pl-name">' + esc(a.title) + '</span></button></li>').join('')
                        : '<li class="pl-noresult">' + esc(L('no_match', 'No article you can read matches.')) + '</li>';
                    list.hidden = false;
                } catch (err) { toast(err.message, 'error'); }
            }, 180);
        });
        // A list opened from a box also closes when the box loses focus (house rule, #595) - after a
        // short wait, so a click on a result still lands.
        host.addEventListener('focusout', e => {
            if (!e.target.closest('.pl-add input')) return;
            setTimeout(() => { const l = host.querySelector('.pl-results'); if (l && !host.contains(document.activeElement)) l.hidden = true; }, 200);
        });
        host.addEventListener('click', async e => {
            const add = e.target.closest('[data-kc-link]');
            const un = e.target.closest('[data-kc-unlink]');
            if (!add && !un) return;
            e.preventDefault();
            try {
                await call(base, 'cmdb_links.php', { action: add ? 'link' : 'unlink', ci: o.ci, article: Number((add || un).dataset[add ? 'kcLink' : 'kcUnlink']) });
                toast(add ? L('linked', 'Linked') : L('unlinked', 'Unlinked'));
                await load();
            } catch (err) { toast(err.message, 'error'); }
        });
        load();
    }

    window.KnowledgeCmdbLinks = { mount: mount };
})();
