/**
 * Knowledge -> Settings -> Classifications (GH #640): switch classification on or off, and keep
 * the list - add, edit, offer or not, order, delete (refused while articles carry one).
 * Talks to api/knowledge/classifications.php. A classification is a label, never a permission.
 */
(function () {
    const API = '../../api/knowledge/classifications.php';
    const $ = id => document.getElementById(id);
    const T = (k, p) => window.t('knowledge.class.' + k, p);
    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const toast = (m, kind) => (window.showToast ? window.showToast(m, kind) : alert(m));
    let list = [], colours = [];

    async function post(body) {
        const r = await fetch(API, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
        const d = await r.json().catch(() => ({}));
        if (!d.success) throw new Error(d.error || T('failed'));
        return d;
    }

    async function load() {
        const d = await (await fetch(API)).json();
        if (!d.success) return;
        list = d.classifications || [];
        colours = d.colours || [];
        $('kbClassNotReady').hidden = !!d.ready;
        $('kbClassOn').checked = !!d.on;
        $('kbClassOn').disabled = !d.ready;
        $('kbClassAdd').disabled = !d.ready;
        render();
    }

    function render() {
        $('kbClassRows').innerHTML = list.length ? list.map((c, i) => `
            <tr>
                <td><span class="kb-class-badge kb-class-${esc(c.colour)}">${esc(c.name)}</span></td>
                <td>${Number(c.article_count)}</td>
                <td>${esc(T(c.is_active ? 'yes' : 'no'))}</td>
                <td>
                    <button type="button" class="kb-class-icon" data-up="${i}" title="${esc(T('up'))}" aria-label="${esc(T('up'))}"${i === 0 ? ' disabled' : ''}>&#8593;</button>
                    <button type="button" class="kb-class-icon" data-down="${i}" title="${esc(T('down'))}" aria-label="${esc(T('down'))}"${i === list.length - 1 ? ' disabled' : ''}>&#8595;</button>
                    <button type="button" class="kb-class-icon" data-edit="${c.id}">${esc(T('edit'))}</button>
                    <button type="button" class="kb-class-icon" data-del="${c.id}"${c.article_count ? ' disabled title="' + esc(T('active_hint')) + '"' : ''}>${esc(T('delete'))}</button>
                </td>
            </tr>`).join('') : `<tr><td colspan="4" class="kb-class-empty">${esc(T('none'))}</td></tr>`;
    }

    function open(c) {
        $('kbClassTitle').textContent = T(c ? 'edit_title' : 'add_title');
        $('kbClassId').value = c ? c.id : '';
        $('kbClassName').value = c ? c.name : '';
        $('kbClassColour').innerHTML = colours.map(k => `<option value="${esc(k)}"${(c ? c.colour : 'grey') === k ? ' selected' : ''}>${esc(T('colour_' + k))}</option>`).join('');
        $('kbClassActive').checked = c ? !!c.is_active : true;
        $('kbClassModal').classList.add('active');
        $('kbClassModal').setAttribute('aria-hidden', 'false');
        setTimeout(() => $('kbClassName').focus(), 50);
    }
    function close() {
        $('kbClassModal').classList.remove('active');
        $('kbClassModal').setAttribute('aria-hidden', 'true');
    }

    $('kbClassAdd').addEventListener('click', () => open(null));
    $('kbClassCancel').addEventListener('click', close);
    $('kbClassModal').addEventListener('click', e => { if (e.target === $('kbClassModal')) close(); });
    $('kbClassSave').addEventListener('click', async () => {
        try {
            await post({ action: 'save', id: Number($('kbClassId').value || 0), name: $('kbClassName').value,
                         colour: $('kbClassColour').value, is_active: $('kbClassActive').checked });
            close(); toast(T('saved'), 'success'); load();
        } catch (e) { toast(e.message, 'error'); }
    });
    $('kbClassOn').addEventListener('change', async function () {
        try { await post({ action: 'switch', on: this.checked }); toast(T('saved'), 'success'); }
        catch (e) { this.checked = !this.checked; toast(e.message, 'error'); }
    });
    $('kbClassRows').addEventListener('click', async e => {
        const b = e.target.closest('button');
        if (!b || b.disabled) return;
        try {
            if (b.dataset.edit) open(list.find(c => c.id === Number(b.dataset.edit)));
            else if (b.dataset.del) {
                const c = list.find(x => x.id === Number(b.dataset.del));
                if (!confirm(T('delete_confirm', { name: c.name }))) return;
                await post({ action: 'delete', id: c.id }); toast(T('deleted'), 'success'); load();
            } else if (b.dataset.up || b.dataset.down) {
                const i = Number(b.dataset.up || b.dataset.down), j = b.dataset.up ? i - 1 : i + 1;
                [list[i], list[j]] = [list[j], list[i]];
                render();
                await post({ action: 'order', ids: list.map(c => c.id) });
            }
        } catch (err) { toast(err.message, 'error'); load(); }
    });

    load();
})();
