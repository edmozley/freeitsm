/**
 * Preferences -> Links (discussion #599, stage 2).
 *
 *   My links            the analyst's own links, first in the app launcher and Ctrl+K, seen by
 *                       nobody else. Name, address and a colour (the tile shows the first letter).
 *   Groups you look after
 *                       the shared link groups an administrator made this analyst an editor of:
 *                       add, change, order and remove their links. Who sees a link by role,
 *                       location or department stays with administrators (System -> Links) and is
 *                       kept as it is - the dialog says so when a link has such a limit.
 *
 * One dialog (#mlModal) serves both: the shared-link fields (description, icon, who it is for)
 * show only for a group's link. Endpoint: api/myaccount/links.php.
 */
(function () {
    const API = '../../api/myaccount/links.php';
    const $ = id => document.getElementById(id);
    if (!$('links-tab')) return;
    const T = (k, p) => window.t('system.preferences.' + k, p);
    const TL = (k, p) => window.t('system.links.' + k, p);
    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    let data = { mine: [], groups: [], icons: {}, colours: [], personal_on: false };
    let editing = null;      // { kind: 'mine' | 'group', group?, link? }
    let icon = '', colour = 'slate';

    const grad = key => { const c = (data.colours.find(x => x.key === key) || data.colours[data.colours.length - 1] || { gradient: ['', ''] }).gradient; return 'linear-gradient(135deg, ' + c[0] + ', ' + c[1] + ')'; };
    const tile = l => '<span class="lnk-tile" style="background:' + esc(grad(l.colour)) + '">'
        + (l.icon && data.icons[l.icon] ? '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + data.icons[l.icon] + '</svg>' : esc((l.name || '?').trim().charAt(0).toUpperCase())) + '</span>';
    const audLabel = a => a === 'portal' ? TL('aud_portal') : (a === 'both' ? TL('aud_both') : TL('aud_analysts'));

    async function call(body) {
        const r = await fetch(API, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) }).then(x => x.json());
        if (!r.success) throw new Error(r.error || TL('save_failed'));
        if (r.mine) data.mine = r.mine;
        if (r.groups) data.groups = r.groups;
        draw();
        return r;
    }

    /** One row: tile, name (+ description / audience), address, then up / down / Edit. */
    function row(l, i, count, scope) {
        const shared = scope === 'group';
        return '<div class="lnk-row">' + tile(l)
            + '<div class="lnk-main"><div class="lnk-name">' + esc(l.name) + (shared ? '<span class="lnk-aud">' + esc(audLabel(l.audience)) + '</span>' : '') + '</div>'
            + (shared && l.description ? '<div class="lnk-desc">' + esc(l.description) + '</div>' : '')
            + '<div class="lnk-url">' + esc(l.url) + '</div></div>'
            + '<div class="lnk-acts">'
            + '<button type="button" data-up="' + i + '" aria-label="' + esc(TL('move_up')) + '"' + (i === 0 ? ' disabled' : '') + '>&uarr;</button>'
            + '<button type="button" data-down="' + i + '" aria-label="' + esc(TL('move_down')) + '"' + (i === count - 1 ? ' disabled' : '') + '>&darr;</button>'
            + '<button type="button" data-edit="' + i + '">' + esc(window.t('common.edit')) + '</button>'
            + '</div></div>';
    }

    function wire(box, list, onMove, onEdit) {
        box.querySelectorAll('[data-up]').forEach(b => b.onclick = () => onMove(+b.dataset.up, -1));
        box.querySelectorAll('[data-down]').forEach(b => b.onclick = () => onMove(+b.dataset.down, 1));
        box.querySelectorAll('[data-edit]').forEach(b => b.onclick = () => onEdit(list[+b.dataset.edit]));
    }
    const swap = (list, i, d) => { const ids = list.map(l => l.id); const j = i + d; [ids[i], ids[j]] = [ids[j], ids[i]]; return ids; };

    function draw() {
        $('mlMineSection').hidden = !data.personal_on;
        const mine = $('mlMine');
        mine.innerHTML = data.mine.length
            ? data.mine.map((l, i) => row(l, i, data.mine.length, 'mine')).join('')
            : '<div class="lnk-empty">' + esc(T('links_mine_none')) + '</div>';
        wire(mine, data.mine, (i, d) => call({ action: 'mine_order', ids: swap(data.mine, i, d) }).catch(e => alert(e.message)),
             l => open({ kind: 'mine', link: l }));
        $('mlAdd').disabled = data.mine.length >= (data.max || 50);

        $('mlGroupsSection').hidden = !data.groups.length;
        $('mlGroups').innerHTML = data.groups.map((g, gi) =>
            '<div class="lnk-section-head" style="margin-top: var(--space-4, 16px)"><div><div class="lnk-section-title">' + esc(g.name) + '</div>'
            + (g.company ? '<div class="lnk-note">' + esc(g.company) + '</div>' : '') + '</div>'
            + '<button type="button" class="btn btn-secondary" data-add-group="' + gi + '">' + esc(window.t('common.add')) + '</button></div>'
            + '<div class="lnk-list" data-group="' + gi + '">'
            + (g.links.length ? g.links.map((l, i) => row(l, i, g.links.length, 'group')).join('') : '<div class="lnk-empty">' + esc(TL('group_empty')) + '</div>')
            + '</div>').join('');
        data.groups.forEach((g, gi) => {
            const box = document.querySelector('#mlGroups [data-group="' + gi + '"]');
            wire(box, g.links, (i, d) => call({ action: 'edit_order', group_id: g.id, ids: swap(g.links, i, d) }).catch(e => alert(e.message)),
                 l => open({ kind: 'group', group: g, link: l }));
        });
        document.querySelectorAll('#mlGroups [data-add-group]').forEach(b => b.onclick = () => open({ kind: 'group', group: data.groups[+b.dataset.addGroup], link: null }));
    }

    function pickers() {
        const shared = editing && editing.kind === 'group';
        if (shared) {
            const name = $('mlName').value;
            $('mlIcons').innerHTML = '<button type="button" data-icon="" aria-pressed="' + (icon === '') + '" title="' + esc(TL('icon_letter')) + '" aria-label="' + esc(TL('icon_letter')) + '"><span class="lnk-letter">' + esc(name.trim().charAt(0).toUpperCase() || '?') + '</span></button>'
                + Object.keys(data.icons).map(k => '<button type="button" data-icon="' + esc(k) + '" aria-pressed="' + (icon === k) + '" title="' + esc(k) + '" aria-label="' + esc(k) + '"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + data.icons[k] + '</svg></button>').join('');
            $('mlIcons').querySelectorAll('[data-icon]').forEach(b => b.onclick = () => { icon = b.dataset.icon; pickers(); });
        }
        $('mlColours').innerHTML = data.colours.map(c => '<button type="button" data-colour="' + c.key + '" aria-pressed="' + (colour === c.key) + '" title="' + esc(TL('colour_' + c.key)) + '" aria-label="' + esc(TL('colour_' + c.key)) + '" style="background:' + esc(grad(c.key)) + '"></button>').join('');
        $('mlColours').querySelectorAll('[data-colour]').forEach(b => b.onclick = () => { colour = b.dataset.colour; pickers(); });
    }

    function open(what) {
        editing = what;
        const l = what.link, shared = what.kind === 'group';
        $('mlModalTitle').textContent = shared
            ? T(l ? 'links_group_edit_title' : 'links_group_add_title', { group: what.group.name })
            : T(l ? 'links_mine_edit_title' : 'links_mine_add_title');
        $('mlName').value = l ? l.name : '';
        $('mlUrl').value = l ? l.url : '';
        $('mlDesc').value = l && l.description ? l.description : '';
        icon = l && l.icon ? l.icon : '';
        colour = l ? l.colour : 'slate';
        ['mlDescGroup', 'mlIconGroup', 'mlAudGroup'].forEach(id => $(id).hidden = !shared);
        const aud = (l && l.audience) || 'analysts';
        document.querySelectorAll('input[name=mlAud]').forEach(r => r.checked = r.value === aud);
        $('mlLimited').hidden = !(shared && l && l.limited);
        $('mlDelete').hidden = !l;
        $('mlError').hidden = true;
        pickers();
        $('mlModal').classList.add('active');
        $('mlName').focus();
    }
    function close() { $('mlModal').classList.remove('active'); editing = null; }

    async function save() {
        const l = editing.link, shared = editing.kind === 'group';
        const body = shared
            ? { action: 'edit_save', group_id: editing.group.id, id: l ? l.id : 0, name: $('mlName').value, url: $('mlUrl').value.trim(),
                description: $('mlDesc').value, icon: icon, colour: colour,
                audience: (document.querySelector('input[name=mlAud]:checked') || { value: 'analysts' }).value }
            : { action: 'mine_save', id: l ? l.id : 0, name: $('mlName').value, url: $('mlUrl').value.trim(), colour: colour };
        try { await call(body); close(); } catch (e) { $('mlError').textContent = e.message; $('mlError').hidden = false; }
    }
    async function remove() {
        const l = editing.link;
        if (!l) return;
        const shared = editing.kind === 'group';
        const ok = window.showConfirm
            ? await window.showConfirm({ title: TL('delete_title', { name: l.name }), message: shared ? TL('delete_body') : T('links_mine_delete_body'), okLabel: window.t('common.delete'), okClass: 'danger' })
            : confirm(TL('delete_title', { name: l.name }));
        if (!ok) return;
        try { await call(editing.kind === 'group' ? { action: 'edit_delete', id: l.id } : { action: 'mine_delete', id: l.id }); close(); }
        catch (e) { $('mlError').textContent = e.message; $('mlError').hidden = false; }
    }

    $('mlAdd').onclick = () => open({ kind: 'mine', link: null });
    $('mlSave').onclick = save;
    $('mlCancel').onclick = close;
    $('mlDelete').onclick = remove;
    $('mlName').addEventListener('input', () => { if (editing && editing.kind === 'group' && icon === '') pickers(); });
    $('mlModal').addEventListener('keydown', e => { if (e.key === 'Escape') close(); });

    fetch(API).then(r => r.json()).then(r => {
        if (!r.success) return;
        data = r;
        draw();
    }).catch(() => {});
})();
