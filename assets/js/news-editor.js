/**
 * News - the story editor (wiki News-Design, mock-up 3). The blocks palette, the story drawn by
 * NewsStory (assets/js/news-story.js) in edit mode, and the publishing panel. Saves through
 * api/news/stories.php; pictures through api/news/image.php (a new story is saved first, because
 * a picture belongs to its story - NewsService::save() refuses one from another story).
 *
 * Times: the "Goes live" / "Comes down" inputs are wall clocks in the analyst's own zone,
 * converted with inputToUTC() / utcToInput() from tz.js - never the browser's zone.
 *
 * @wiki News-Developer-Guide
 */
(function () {
    'use strict';
    const API = window.NW_API, IMG = window.NW_IMAGE;
    const T = (k, p) => window.t('news.' + k, p);
    const $ = id => document.getElementById(id);
    const esc = v => String(v == null ? '' : v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    const toast = (m, k) => { if (typeof window.showToast === 'function') window.showToast(m, k || 'success'); else if (k === 'error') alert(m); };
    const get = q => fetch(API + '?' + q, { credentials: 'same-origin' }).then(r => r.json());
    const post = body => fetch(API, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) }).then(r => r.json());
    const ICONS = { headline: '&#9632;', text: 'T', facts: '#', steps: '1.', quote: '&ldquo;', cta: '&#9654;', event: '&#128197;', people: '&#9786;', gallery: '&#9638;', items: '&#8801;' };

    let opts = null, story = null, dirty = false;
    const canEdit = () => !story.id || story.can_edit;

    const openModal = id => { $(id).classList.add('active'); $(id).setAttribute('aria-hidden', 'false'); };
    const closeModal = id => { $(id).classList.remove('active'); $(id).setAttribute('aria-hidden', 'true'); };
    document.addEventListener('click', e => {
        const c = e.target.closest('[data-nw-close]');
        if (c) closeModal(c.dataset.nwClose);
        else if (e.target.classList && e.target.classList.contains('modal')) closeModal(e.target.id);
    });
    document.addEventListener('keydown', e => { if (e.key === 'Escape') document.querySelectorAll('.modal.active').forEach(m => closeModal(m.id)); });
    window.addEventListener('beforeunload', e => { if (dirty) { e.preventDefault(); e.returnValue = T('editor.unsaved'); } });

    const markDirty = () => { dirty = true; };
    const topicOf = id => (opts.topics || []).find(t => t.id === +id) || null;
    const addDays = n => { const d = new Date(Date.now() + n * 86400000); return d.toISOString().slice(0, 10); };

    // ---------------------------------------------------------------- start
    Promise.all([get('action=options'), window.NW_ID ? get('action=get&id=' + window.NW_ID) : Promise.resolve(null)]).then(([o, s]) => {
        if (!o.success) { $('nwCanvas').innerHTML = '<div class="nw-empty">' + esc(o.error) + '</div>'; return; }
        opts = o;
        if (s) {
            if (!s.success) { $('nwCanvas').innerHTML = '<div class="nw-empty">' + esc(s.error) + '</div>'; return; }
            story = fromServer(s.story);
        } else {
            const tpl = (o.templates || []).find(t => t.id === +window.NW_TEMPLATE);
            const blocks = tpl ? JSON.parse(JSON.stringify(tpl.blocks)) : [{ type: 'headline', content: NewsStory.blank('headline') }, { type: 'text', content: NewsStory.blank('text') }];
            const confirm = tpl ? tpl.options.confirm : o.settings.confirm_default;
            story = { id: 0, title: '', summary: '', topic_id: null, topic: null, blocks, is_everyone: !o.limited, companies: [], groups: [],
                      is_pinned: tpl ? tpl.options.pinned : false, confirm_required: !!confirm, confirm_by: confirm ? addDays(o.settings.confirm_days) : null,
                      publish_at_utc: null, expire_at_utc: null, state: 'draft', template_id: tpl ? tpl.id : null, can_edit: true, can_publish: o.can_publish };
        }
        drawPalette();
        drawPublishing();
        drawCanvas();
    });

    function fromServer(s) {
        return Object.assign(s, { topic_id: s.topic ? s.topic.id : null, companies: s.audience.companies, groups: s.audience.groups });
    }

    // ---------------------------------------------------------------- draw
    function drawPalette() {
        $('nwPalette').innerHTML = NewsStory.BLOCKS.map(b => '<button type="button" data-addblock="' + b + '"' + (canEdit() ? '' : ' disabled') + '><span class="nw-ico">' + ICONS[b] + '</span>' + esc(T('block.' + b)) + '</button>').join('');
        $('nwPalette').onclick = e => {
            const b = e.target.closest('[data-addblock]');
            if (!b || !canEdit()) return;
            story.blocks.push({ type: b.dataset.addblock, content: NewsStory.blank(b.dataset.addblock) });
            markDirty();
            drawCanvas();
            const last = $('nwCanvas').querySelectorAll('.ns-eb');
            if (last.length) last[last.length - 1].scrollIntoView({ behavior: 'smooth', block: 'center' });
        };
    }

    function drawCanvas() {
        story.topic = topicOf(story.topic_id);
        $('nwCrumb').textContent = story.title || T('editor.untitled');
        NewsStory.render($('nwCanvas'), story, {
            mode: canEdit() ? 'edit' : 'view',
            imageUrl: id => IMG + '?id=' + encodeURIComponent(id),
            onChange: () => { markDirty(); $('nwCrumb').textContent = story.title || T('editor.untitled'); },
            upload: uploadPicture,
            people: q => get('action=people&q=' + encodeURIComponent(q)).then(r => r.success ? r.people : []),
        });
    }

    function drawPublishing() {
        const ro = !canEdit();
        const banner = $('nwBanner');
        banner.hidden = !ro;
        if (ro) banner.textContent = story.state !== 'draft' && opts.can_write ? T('editor.read_only_live') : T('editor.read_only');
        $('nwTopicPick').innerHTML = '<option value="">' + esc(T('editor.no_topic')) + '</option>' + (opts.topics || []).map(t => '<option value="' + t.id + '">' + esc(t.name) + '</option>').join('');
        $('nwTopicPick').value = story.topic_id ? String(story.topic_id) : '';
        // Who sees it
        $('nwEveryone').checked = !!story.is_everyone;
        $('nwEveryoneRow').hidden = opts.limited;
        $('nwCompaniesWrap').hidden = !(opts.companies || []).length;
        $('nwLimitedHint').hidden = !opts.limited;
        $('nwCompanies').innerHTML = (opts.companies || []).map(c => '<label class="nw-set-check"><input type="checkbox" value="' + c.id + '"' + (story.companies.includes(c.id) ? ' checked' : '') + '> ' + esc(c.name) + '</label>').join('');
        $('nwGroups').innerHTML = (opts.groups || []).length ? opts.groups.map(g => '<label class="nw-set-check"><input type="checkbox" value="' + g.id + '"' + (story.groups.includes(g.id) ? ' checked' : '') + '> ' + esc(g.name) + ' <span class="nw-dim">(' + g.members + ')</span></label>').join('')
            : '<span class="nw-dim">' + esc(T('editor.no_groups')) + '</span>';
        $('nwAudience').hidden = story.is_everyone;
        // When
        $('nwLiveMode').value = story.publish_at_utc ? 'at' : 'now';
        $('nwLiveAt').hidden = !story.publish_at_utc;
        $('nwLiveAt').value = story.publish_at_utc ? window.utcToInput(story.publish_at_utc) : '';
        $('nwDownMode').value = story.expire_at_utc ? 'at' : 'never';
        $('nwDownAt').hidden = !story.expire_at_utc;
        $('nwDownAt').value = story.expire_at_utc ? window.utcToInput(story.expire_at_utc) : '';
        $('nwPinned').checked = !!story.is_pinned;
        $('nwConfirm').checked = !!story.confirm_required;
        $('nwConfirmByRow').hidden = !story.confirm_required;
        $('nwConfirmBy').value = story.confirm_by || '';
        $('nwPub').querySelectorAll('input, select').forEach(el => { el.disabled = ro; });
        // Buttons
        const live = story.state === 'live' || story.state === 'scheduled' || story.state === 'expired';
        // A draft: Save + Publish (or Schedule). Once published, the one primary button saves it.
        $('nwSave').hidden = ro || (live && opts.can_publish);
        $('nwPublish').hidden = ro || !opts.can_publish;
        $('nwPublish').textContent = live ? T('editor.save') : (story.publish_at_utc ? T('editor.schedule') : T('editor.publish'));
        $('nwWithdraw').hidden = ro || !opts.can_publish || !live;
        $('nwDelete').hidden = ro || !story.id || live;
        $('nwAsTemplate').hidden = ro || !story.id;
        $('nwReach').hidden = !story.id;
        if (story.id) $('nwReach').textContent = T('editor.reach', { n: story.audience_size || 0 });
        drawReaders();
    }

    function drawReaders() {
        if (!story.id || story.state === 'draft') { $('nwReaders').hidden = true; return; }
        get('action=readers&id=' + story.id).then(r => {
            if (!r.success) return;
            const when = iso => { const d = window.parseUTCDate(iso); return d ? d.toLocaleString(document.documentElement.lang || undefined, window.tzOpts({ day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })) : ''; };
            let h = '<span class="nw-lbl">' + esc(T('editor.readers')) + '</span><p class="nw-hint">' + esc(T('editor.readers_counts', { reads: r.reads, audience: r.audience, confirmed: r.confirmed })) + '</p>';
            if (r.confirm_required) h += '<span class="nw-lbl">' + esc(T('editor.waiting', { n: r.waiting_count })) + '</span><ul>' + r.waiting.map(p => '<li>' + esc(p.name) + '</li>').join('') + '</ul>';
            h += '<span class="nw-lbl">' + esc(T('editor.read_list', { n: r.reads })) + '</span>'
                + (r.read.length ? '<ul>' + r.read.map(p => '<li>' + esc(p.name) + (p.confirmed_utc ? ' <span class="nw-dim">' + esc(T('editor.confirmed_at', { when: when(p.confirmed_utc) })) + '</span>' : '') + '</li>').join('') + '</ul>'
                   : '<p class="nw-hint">' + esc(T('editor.readers_none')) + '</p>');
            $('nwReaders').innerHTML = h;
            $('nwReaders').hidden = false;
        });
    }

    // ---------------------------------------------------------------- the publishing panel's inputs
    const ids = name => Array.from($(name).querySelectorAll('input:checked')).map(i => +i.value);
    $('nwPub').addEventListener('change', e => {
        const t = e.target;
        if (t.id === 'nwTopicPick') { story.topic_id = t.value ? +t.value : null; drawCanvas(); }
        if (t.id === 'nwEveryone') { story.is_everyone = t.checked; $('nwAudience').hidden = t.checked; }
        if (t.closest && t.closest('#nwCompanies')) story.companies = ids('nwCompanies');
        if (t.closest && t.closest('#nwGroups')) story.groups = ids('nwGroups');
        if (t.id === 'nwLiveMode') { $('nwLiveAt').hidden = t.value !== 'at'; if (t.value === 'at' && !$('nwLiveAt').value) $('nwLiveAt').value = window.nowForInput(); if (t.value !== 'at') story.publish_at_utc = null; else story.publish_at_utc = window.inputToUTC($('nwLiveAt').value); }
        if (t.id === 'nwLiveAt') story.publish_at_utc = t.value ? window.inputToUTC(t.value) : null;
        if (t.id === 'nwDownMode') { $('nwDownAt').hidden = t.value !== 'at'; if (t.value !== 'at') story.expire_at_utc = null; else if ($('nwDownAt').value) story.expire_at_utc = window.inputToUTC($('nwDownAt').value); }
        if (t.id === 'nwDownAt') story.expire_at_utc = t.value ? window.inputToUTC(t.value) : null;
        if (t.id === 'nwPinned') { story.is_pinned = t.checked; drawCanvas(); }
        if (t.id === 'nwConfirm') { story.confirm_required = t.checked; $('nwConfirmByRow').hidden = !t.checked; if (t.checked && !$('nwConfirmBy').value) { $('nwConfirmBy').value = addDays(opts.settings.confirm_days); story.confirm_by = $('nwConfirmBy').value; } }
        if (t.id === 'nwConfirmBy') story.confirm_by = t.value || null;
        if ((t.id === 'nwLiveMode' || t.id === 'nwLiveAt') && (story.state === 'draft' || story.state === 'withdrawn')) $('nwPublish').textContent = story.publish_at_utc ? T('editor.schedule') : T('editor.publish');
        markDirty();
    });

    // ---------------------------------------------------------------- save, publish, withdraw, delete
    function payload() {
        return { id: story.id || undefined, title: story.title, summary: story.summary, topic_id: story.topic_id, blocks: story.blocks,
                 is_everyone: story.is_everyone, companies: story.companies, groups: story.groups, is_pinned: story.is_pinned,
                 confirm_required: story.confirm_required, confirm_by: story.confirm_by,
                 publish_at_utc: story.publish_at_utc, expire_at_utc: story.expire_at_utc, template_id: story.template_id };
    }
    /**
     * TRAP: the story object is updated IN PLACE, never replaced - the canvas (news-story.js)
     * holds it and its blocks while a picture uploads. keepBlocks keeps the blocks being edited
     * (the save before a first picture); otherwise the server's cleaned blocks come back.
     */
    function apply(s, keepBlocks) {
        const keep = story.blocks;
        Object.assign(story, fromServer(s));
        if (keepBlocks) story.blocks = keep;
    }
    function save(quiet, keepBlocks) {
        return post({ action: 'save', story: payload() }).then(r => {
            if (!r.success) { toast(r.error, 'error'); throw new Error(r.error); }
            const wasNew = !story.id;
            apply(r.story, keepBlocks);
            dirty = false;
            if (wasNew) history.replaceState(null, '', 'edit.php?id=' + story.id);
            if (!quiet) toast(T('editor.saved'));
            drawPublishing();
            if (!keepBlocks) drawCanvas();
            return story;
        });
    }
    $('nwSave').addEventListener('click', () => save(false).catch(() => {}));
    $('nwPublish').addEventListener('click', () => {
        const isPublished = story.state === 'live' || story.state === 'scheduled' || story.state === 'expired';
        save(true).then(() => isPublished ? story : post({ action: 'publish', id: story.id }).then(r => {
            if (!r.success) { toast(r.error, 'error'); throw new Error(r.error); }
            apply(r.story);
            return story;
        })).then(() => {
            toast(isPublished ? T('editor.saved') : (story.state === 'scheduled' ? T('editor.scheduled_ok') : T('editor.published')));
            drawPublishing(); drawCanvas();
        }).catch(() => {});
    });
    $('nwWithdraw').addEventListener('click', () => {
        if (!confirm(T('editor.confirm_withdraw'))) return;
        post({ action: 'withdraw', id: story.id }).then(r => {
            if (!r.success) return toast(r.error, 'error');
            apply(r.story); toast(T('editor.withdrawn_ok')); drawPublishing(); drawCanvas();
        });
    });
    $('nwDelete').addEventListener('click', () => {
        if (!confirm(T('editor.confirm_delete'))) return;
        post({ action: 'delete', id: story.id }).then(r => {
            if (!r.success) return toast(r.error, 'error');
            dirty = false; toast(T('editor.deleted')); location.href = './';
        });
    });
    $('nwPreview').addEventListener('click', () => {
        NewsStory.render($('nwPreviewBody'), Object.assign({}, story, { live_from_utc: story.publish_at_utc || new Date().toISOString(), is_confirmed: false }),
            { mode: 'view', imageUrl: id => IMG + '?id=' + encodeURIComponent(id) });
        openModal('nwPreviewModal');
    });
    $('nwAsTemplate').addEventListener('click', () => { $('nwTplName').value = story.title || ''; openModal('nwTemplateModal'); setTimeout(() => $('nwTplName').focus(), 50); });
    $('nwTplSave').addEventListener('click', () => {
        const go = () => post({ action: 'save_template', id: story.id, name: $('nwTplName').value, description: story.summary || '' }).then(r => {
            if (!r.success) return toast(r.error, 'error');
            closeModal('nwTemplateModal'); toast(T('editor.template_saved'));
        });
        (dirty ? save(true) : Promise.resolve()).then(go).catch(() => {});
    });

    // ---------------------------------------------------------------- pictures
    /** Choose a file, save a new story first, upload it; resolves with the picture id (or null). */
    function uploadPicture() {
        return new Promise(resolve => {
            const input = $('nwFile');
            input.value = '';
            input.onchange = () => {
                const f = input.files[0];
                if (!f) return resolve(null);
                const ready = story.id ? Promise.resolve() : (toast(T('editor.save_first')), save(true, true));
                ready.then(() => {
                    const fd = new FormData();
                    fd.append('story_id', story.id);
                    fd.append('image', f);
                    toast(T('editor.uploading'));
                    return fetch(IMG, { method: 'POST', credentials: 'same-origin', body: fd }).then(r => r.json());
                }).then(r => {
                    if (!r || !r.success) { toast((r && r.error) || 'Upload failed', 'error'); return resolve(null); }
                    markDirty();
                    resolve(r.image.id);
                }).catch(() => resolve(null));
            };
            input.click();
        });
    }
})();
