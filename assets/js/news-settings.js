/**
 * News -> Settings (wiki News-Design, stage 1): General, Topics, Templates.
 *
 * The house layout (UI-Style-Guide, "Layout of a settings page"; the pattern of
 * assets/js/major-incidents-settings.js): each list tab is a table - name first, order as up
 * and down arrows, row actions as icons - and Add / Edit open the shared dialog (.modal). Saved
 * through api/news/settings.php, which checks each tab's permission; NewsService validates
 * every value. Nothing is deleted: a topic or template no longer wanted is switched off.
 *
 * TRAP: renderSettingsTabBar()'s buttons call window.switchTab() - without it the first tab
 * shows and the others can never open (Logistics shipped that way, 22 Dec 2026).
 *
 * @wiki News-Developer-Guide
 */
(function () {
    'use strict';
    const API = window.NW_SETTINGS_API;
    const S = (k, p) => window.t('news.settings.' + k, p);
    const B = k => window.t('news.block.' + k);
    const $ = id => document.getElementById(id);
    const esc = v => String(v == null ? '' : v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    const toast = (m, k) => { if (typeof window.showToast === 'function') window.showToast(m, k || 'success'); else if (k === 'error') alert(m); };
    const post = body => fetch(API, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) }).then(r => r.json());
    const ICON_EDIT = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>';
    const ICON_UP = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="18 15 12 9 6 15"/></svg>';
    const ICON_DOWN = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>';
    let data = null;

    /** The switcher renderSettingsTabBar()'s buttons call. */
    window.switchTab = function (tab) {
        document.querySelectorAll('.tabs .tab').forEach(b => b.classList.toggle('active', b.dataset.tab === tab));
        document.querySelectorAll('.tab-content').forEach(c => c.classList.toggle('active', c.id === tab + '-tab'));
        history.replaceState(null, '', '?tab=' + tab);
    };

    const openModal = id => { $(id).classList.add('active'); $(id).setAttribute('aria-hidden', 'false'); const f = $(id).querySelector('input:not([type=hidden])'); if (f) setTimeout(() => f.focus(), 50); };
    const closeModal = id => { $(id).classList.remove('active'); $(id).setAttribute('aria-hidden', 'true'); };
    document.addEventListener('click', e => {
        const c = e.target.closest('[data-nw-close]');
        if (c) closeModal(c.dataset.nwClose);
        else if (e.target.classList && e.target.classList.contains('modal')) closeModal(e.target.id);
    });
    document.addEventListener('keydown', e => { if (e.key === 'Escape') document.querySelectorAll('.modal.active').forEach(m => closeModal(m.id)); });

    const inUse = on => '<span class="nw-set-state' + (on ? ' on' : '') + '">' + esc(on ? S('yes') : S('no')) + '</span>';
    const editBtn = (kind, id) => '<button type="button" class="table-action-btn" data-edit="' + kind + '" data-id="' + id + '" title="' + esc(S('edit')) + '" aria-label="' + esc(S('edit')) + '">' + ICON_EDIT + '</button>';
    const moveBtns = (kind, id, i, n) =>
        '<button type="button" class="table-action-btn" data-move="' + kind + '" data-id="' + id + '" data-dir="-1" title="' + esc(S('move_up')) + '" aria-label="' + esc(S('move_up')) + '"' + (i === 0 ? ' disabled' : '') + '>' + ICON_UP + '</button>'
        + '<button type="button" class="table-action-btn" data-move="' + kind + '" data-id="' + id + '" data-dir="1" title="' + esc(S('move_down')) + '" aria-label="' + esc(S('move_down')) + '"' + (i === n - 1 ? ' disabled' : '') + '>' + ICON_DOWN + '</button>';
    const empty = cols => '<tr><td colspan="' + cols + '" class="nw-dim">' + esc(S('none')) + '</td></tr>';

    // The RSS feed: its address is shown once it is on AND saved (the key is made on save).
    function drawRss() {
        const on = $('nsRss').checked, key = data.general.rss_key || '';
        const saved = on && data.general.rss_enabled && key !== '';
        $('nsRssRow').hidden = !saved;
        $('nsRssSaveFirst').hidden = !on || saved;
        $('nsRssUrl').value = saved ? new URL(window.NW_RSS_PATH + '?key=' + encodeURIComponent(key), location.href).href : '';
    }
    const general = extra => Object.assign({ default_expire_days: +$('nsExpire').value, confirm_default: $('nsConfirmDefault').checked,
        confirm_days: +$('nsConfirmDays').value, rss_enabled: $('nsRss').checked }, extra || {});

    function draw() {
        if ($('nsExpire')) {
            $('nsExpire').value = String(data.general.default_expire_days);
            $('nsConfirmDefault').checked = !!data.general.confirm_default;
            $('nsConfirmDays').value = String(data.general.confirm_days);
            $('nsRss').checked = !!data.general.rss_enabled;
            drawRss();
        }
        if ($('nsTopics')) {
            const t = data.topics;
            $('nsTopics').innerHTML = t.length ? t.map((x, i) => '<tr><td><strong>' + esc(x.name) + '</strong></td><td><span class="nw-swatch" style="--nw-dot:' + esc(x.colour) + '"></span> <span class="nw-dim">' + esc(x.colour) + '</span></td>'
                + '<td>' + moveBtns('topic', x.id, i, t.length) + '</td><td>' + inUse(x.is_active) + '</td><td>' + editBtn('topic', x.id) + '</td></tr>').join('') : empty(5);
        }
        if ($('nsTemplates')) {
            const t = data.templates;
            const opts = x => [x.options.pinned ? S('opt_pinned') : '', x.options.confirm ? S('opt_confirm') : '', x.options.expire === 'event' ? S('opt_expire') : ''].filter(Boolean).map(esc).join('<br>') || '<span class="nw-dim">-</span>';
            $('nsTemplates').innerHTML = t.length ? t.map((x, i) => '<tr><td><strong>' + esc(x.name) + '</strong>' + (x.builtin_key ? ' <span class="nw-dim">' + esc(S('builtin')) + '</span>' : '')
                + (x.description ? '<div class="nw-dim">' + esc(x.description) + '</div>' : '') + '</td>'
                + '<td class="nw-dim">' + x.block_types.map(b => esc(B(b))).join(', ') + '</td><td class="nw-dim">' + opts(x) + '</td>'
                + '<td>' + moveBtns('template', x.id, i, t.length) + '</td><td>' + inUse(x.is_active) + '</td><td>' + editBtn('template', x.id) + '</td></tr>').join('') : empty(6);
        }
    }
    function load() { fetch(API + '?action=all', { credentials: 'same-origin' }).then(r => r.json()).then(r => { if (r.success) { data = r; draw(); } else toast(r.error, 'error'); }); }

    function topicDialog(x) {
        $('nstTitle').textContent = x ? S('edit_topic') : S('add_topic');
        $('nstId').value = x ? x.id : '';
        $('nstName').value = x ? x.name : '';
        $('nstColour').value = x ? x.colour : '#2563eb';
        $('nstActive').checked = x ? x.is_active : true;
        openModal('nsTopicModal');
    }
    function templateDialog(x) {
        $('nspTitle').textContent = x ? S('edit_template') : S('add_template');
        $('nspId').value = x ? x.id : '';
        $('nspName').value = x ? x.name : '';
        $('nspDesc').value = x ? (x.description || '') : '';
        $('nspPinned').checked = x ? x.options.pinned : false;
        $('nspConfirm').checked = x ? x.options.confirm : false;
        $('nspExpire').checked = x ? x.options.expire === 'event' : false;
        $('nspActive').checked = x ? x.is_active : true;
        $('nspNewHint').hidden = !!x;
        openModal('nsTemplateModal');
    }

    document.addEventListener('click', e => {
        const ed = e.target.closest('[data-edit]');
        if (ed) {
            const id = +ed.dataset.id;
            if (ed.dataset.edit === 'topic') topicDialog(data.topics.find(t => t.id === id));
            else templateDialog(data.templates.find(t => t.id === id));
            return;
        }
        const mv = e.target.closest('[data-move]');
        if (mv) post({ action: 'move', kind: mv.dataset.move, id: +mv.dataset.id, dir: +mv.dataset.dir }).then(r => { if (r.success) load(); else toast(r.error, 'error'); });
    });
    if ($('nsAddTopic')) $('nsAddTopic').addEventListener('click', () => topicDialog(null));
    if ($('nsAddTemplate')) $('nsAddTemplate').addEventListener('click', () => templateDialog(null));
    if ($('nstSave')) $('nstSave').addEventListener('click', () => post({ action: 'save_topic', item: { id: +$('nstId').value || 0, name: $('nstName').value, colour: $('nstColour').value, is_active: $('nstActive').checked } })
        .then(r => { if (!r.success) return toast(r.error, 'error'); closeModal('nsTopicModal'); toast(S('saved')); load(); }));
    if ($('nspSave')) $('nspSave').addEventListener('click', () => post({ action: 'save_template', item: { id: +$('nspId').value || 0, name: $('nspName').value, description: $('nspDesc').value, is_active: $('nspActive').checked,
            options: { pinned: $('nspPinned').checked, confirm: $('nspConfirm').checked, expire: $('nspExpire').checked ? 'event' : '' } } })
        .then(r => { if (!r.success) return toast(r.error, 'error'); closeModal('nsTemplateModal'); toast(S('saved')); load(); }));
    if ($('nsSaveGeneral')) $('nsSaveGeneral').addEventListener('click', () => post({ action: 'save_general', item: general() })
        .then(r => { if (!r.success) return toast(r.error, 'error'); data.general = r.general; drawRss(); $('nsGeneralSaved').hidden = false; setTimeout(() => { $('nsGeneralSaved').hidden = true; }, 2500); toast(S('saved')); }));
    if ($('nsRss')) {
        $('nsRss').addEventListener('change', drawRss);
        $('nsRssCopy').addEventListener('click', () => {
            const done = () => toast(S('rss_copied'));
            if (navigator.clipboard) navigator.clipboard.writeText($('nsRssUrl').value).then(done, () => { $('nsRssUrl').select(); });
            else { $('nsRssUrl').select(); document.execCommand('copy'); done(); }
        });
        $('nsRssNew').addEventListener('click', () => {
            if (!confirm(S('rss_change_confirm'))) return;
            post({ action: 'save_general', item: general({ rss_new_key: true }) }).then(r => {
                if (!r.success) return toast(r.error, 'error');
                data.general = r.general; drawRss(); toast(S('rss_changed'));
            });
        });
    }

    load();
})();
