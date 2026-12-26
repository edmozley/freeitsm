/**
 * News - draws ONE story (wiki News-Design, mock-ups 2 and 3), the same in three places: the
 * portal's story page, the editor's Preview, and the editor itself, where every field is
 * edited where it sits. One renderer, so what the writer sees is what people get.
 *
 *   NewsStory.render(el, story, opts)
 *     story: {title, summary, topic: {name, colour}|null, is_pinned, blocks: [{type, content}],
 *             live_from_utc, confirm_required, confirm_by, is_confirmed, confirmed_utc}
 *     opts:  {mode: 'view'|'edit', imageUrl(id) -> url, icsUrl(blockIndex) -> url|null,
 *             onConfirm() -> Promise (view: the "I've read this" button),
 *             onChange() (edit: anything changed), upload() -> Promise<image id> (edit),
 *             people(q) -> Promise<[{id, name, job_title}]> (edit: the people spotlight)}
 *
 * TRAP: everything a person typed is put on the page through esc() or textContent - except a
 * text block's html, which the server has already cleaned (NewsService::cleanBlock, the HTML
 * sanitiser). Never insert anything else as HTML.
 *
 * @wiki News-Developer-Guide
 */
(function () {
    'use strict';
    const T = (k, p) => (typeof window.t === 'function' ? window.t('news.' + k, p) : k);
    const esc = v => String(v == null ? '' : v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    const safeUrl = u => /^(https?:\/\/|mailto:)/i.test(String(u || '')) ? String(u) : '';
    const initials = n => String(n || '?').trim().split(/\s+/).slice(0, 2).map(w => w[0] || '').join('').toUpperCase() || '?';
    const fmtDate = (iso, withTime) => {
        if (!iso) return '';
        const d = new Date(String(iso).replace(' ', 'T') + (/[zZ]|[+-]\d\d:?\d\d$/.test(iso) ? '' : 'Z'));
        if (isNaN(d)) return '';
        const o = withTime ? { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' } : { day: 'numeric', month: 'short', year: 'numeric' };
        try { return d.toLocaleString(document.documentElement.lang || undefined, Object.assign(o, window.TZ && window.TZ.zone ? { timeZone: window.TZ.zone } : {})); }
        catch (e) { return d.toLocaleString(undefined, o); }
    };
    const dayDate = ymd => { const d = new Date(ymd + 'T12:00:00Z'); return isNaN(d) ? null : d; };
    const PALETTES = ['portal', 'topic', 'ocean', 'sunset', 'forest', 'berry', 'violet', 'slate', 'gold'];
    /** The story's colours: its first headline block's palette - a class, or the topic's colour as a variable. */
    function paletteAttrs(story) {
        const h = (story.blocks || []).find(b => b.type === 'headline');
        const p = h && PALETTES.includes(h.content.palette) ? h.content.palette : 'portal';
        if (p === 'topic') return story.topic && /^#[0-9a-f]{6}$/i.test(story.topic.colour || '') ? ' ns-pal-topic" style="--ns-topic:' + story.topic.colour : '';
        return p === 'portal' ? '' : ' ns-pal-' + p;
    }

    function blank(type) {
        switch (type) {
            case 'headline': return { image_id: null, style: 'gradient', palette: 'portal' };
            case 'text': return { html: '' };
            case 'facts': return { items: [{ value: '', label: '' }, { value: '', label: '' }, { value: '', label: '' }] };
            case 'steps': return { items: ['', ''] };
            case 'quote': return { text: '', by: '' };
            case 'cta': return { text: '', label: '', kind: 'url', url: '', target_id: null };
            case 'event': return { title: '', date: '', start: '', end: '', place: '' };
            case 'people': return { people: [{ user_id: null, name: '', line: '' }] };
            case 'gallery': return { images: [] };
            case 'items': return { items: [{ heading: '', text: '', url: '' }, { heading: '', text: '', url: '' }] };
        }
        return {};
    }

    // =================================================================== view
    function heroHtml(story, b, opts, editing) {
        const c = (b && b.content) || {};
        const img = c.style === 'image' && c.image_id ? opts.imageUrl(c.image_id) : '';
        const kicker = [story.topic && story.topic.name, story.is_pinned ? T('story.pinned') : ''].filter(Boolean).map(esc).join(' &middot; ');
        const inner = editing
            ? '<div class="ns-kicker">' + (kicker || '&nbsp;') + '</div>'
              + '<textarea class="ns-in ns-title" data-f="title" rows="1" maxlength="200" placeholder="' + esc(T('editor.title_ph')) + '">' + esc(story.title) + '</textarea>'
              + '<textarea class="ns-in ns-summary" data-f="summary" rows="2" maxlength="500" placeholder="' + esc(T('editor.summary_ph')) + '">' + esc(story.summary) + '</textarea>'
            : (kicker ? '<div class="ns-kicker">' + kicker + '</div>' : '')
              + '<h1 class="ns-title">' + esc(story.title) + '</h1>'
              + (story.summary ? '<p class="ns-summary">' + esc(story.summary) + '</p>' : '');
        return '<div class="ns-hero' + (img ? ' ns-has-image' : '') + '"' + (img ? ' style="background-image:url(\'' + esc(img) + '\')"' : '') + '>'
            + (editing ? '<div class="ns-hero-tools">'
                + '<select data-f="palette" title="' + esc(T('editor.colour')) + '" aria-label="' + esc(T('editor.colour')) + '">'
                + PALETTES.map(p => '<option value="' + p + '"' + ((c.palette || 'portal') === p ? ' selected' : '') + '>' + esc(T('palette.' + p)) + '</option>').join('') + '</select>'
                + '<button type="button" data-hero="style">' + esc(c.style === 'image' ? T('editor.style_gradient') : T('editor.style_image')) + '</button>'
                + (c.style === 'image' ? '<button type="button" data-hero="upload">' + esc(c.image_id ? T('editor.change_picture') : T('editor.upload')) + '</button>' : '')
                + '</div>' : '')
            + '<div class="ns-hero-inner">' + inner + '</div></div>';
    }

    function blockHtml(b, i, opts) {
        const c = b.content || {};
        switch (b.type) {
            case 'headline': return '';   // drawn as the banner
            case 'text': return '<div class="ns-text">' + (c.html || '') + '</div>';   // cleaned by the server (TRAP above)
            case 'facts': return '<div class="ns-facts">' + (c.items || []).map(f => '<div class="ns-fact"><div class="ns-fact-v">' + esc(f.value) + '</div><div class="ns-fact-l">' + esc(f.label) + '</div></div>').join('') + '</div>';
            case 'steps': return '<ol class="ns-steps">' + (c.items || []).map(s => '<li><span>' + esc(s) + '</span></li>').join('') + '</ol>';
            case 'quote': return '<blockquote class="ns-quote"><div class="ns-quote-t">&ldquo;' + esc(c.text) + '&rdquo;</div>' + (c.by ? '<div class="ns-quote-by">' + esc(c.by) + '</div>' : '') + '</blockquote>';
            case 'cta': {
                const href = safeUrl(c.url);
                return '<div class="ns-cta"><div class="ns-cta-t">' + esc(c.text) + '</div>'
                    + (c.label ? (href ? '<a class="ns-btn" href="' + esc(href) + '" target="_blank" rel="noopener">' + esc(c.label) + '</a>' : '<span class="ns-btn" aria-disabled="true">' + esc(c.label) + '</span>') : '') + '</div>';
            }
            case 'event': {
                const d = c.date ? dayDate(c.date) : null;
                const when = [d ? fmtDate(c.date + ' 12:00:00') : '', [c.start, c.end].filter(Boolean).join(' - ')].filter(Boolean).join(', ');
                const ics = opts.icsUrl ? opts.icsUrl(i) : null;
                return '<div class="ns-event"><div class="ns-event-cal"><div class="ns-event-m">' + (d ? esc(d.toLocaleString(document.documentElement.lang || undefined, { month: 'short', timeZone: 'UTC' })) : '&nbsp;') + '</div>'
                    + '<div class="ns-event-d">' + (d ? d.getUTCDate() : '-') + '</div></div>'
                    + '<div class="ns-event-info"><div class="ns-event-title">' + esc(c.title) + '</div>'
                    + (when ? '<div class="ns-event-when">' + esc(when) + '</div>' : '') + (c.place ? '<div class="ns-event-place">' + esc(c.place) + '</div>' : '') + '</div>'
                    + (c.date ? (ics ? '<a class="ns-btn" href="' + esc(ics) + '">' + esc(T('story.add_calendar')) + '</a>' : '<span class="ns-btn" aria-disabled="true">' + esc(T('story.add_calendar')) + '</span>') : '') + '</div>';
            }
            case 'people': return '<div class="ns-people">' + (c.people || []).map(p => '<div class="ns-person"><span class="ns-avatar">' + esc(initials(p.name)) + '</span><div><div class="ns-person-name">' + esc(p.name) + '</div>'
                    + (p.line ? '<div class="ns-person-line">' + esc(p.line) + '</div>' : '') + '</div></div>').join('') + '</div>';
            case 'gallery': return '<div class="ns-gallery">' + (c.images || []).map(g => '<figure><img src="' + esc(opts.imageUrl(g.image_id)) + '" alt="' + esc(g.caption) + '" loading="lazy">'
                    + (g.caption ? '<figcaption>' + esc(g.caption) + '</figcaption>' : '') + '</figure>').join('') + '</div>';
            case 'items': return '<div class="ns-items">' + (c.items || []).map(it => {
                    const href = safeUrl(it.url);
                    return '<div class="ns-item"><div class="ns-item-h">' + (href ? '<a href="' + esc(href) + '" target="_blank" rel="noopener">' + esc(it.heading) + '</a>' : esc(it.heading)) + '</div>'
                        + (it.text ? '<div class="ns-item-t">' + esc(it.text) + '</div>' : '') + '</div>';
                }).join('') + '</div>';
        }
        return '';
    }

    function renderView(el, story, opts) {
        const blocks = story.blocks || [];
        const hi = blocks.findIndex(b => b.type === 'headline');
        let html = '<article class="ns-story' + paletteAttrs(story) + '">';
        html += hi >= 0 ? heroHtml(story, blocks[hi], opts, false)
            : '<div class="ns-plain-head">' + (story.topic ? '<div class="ns-kicker">' + esc(story.topic.name) + '</div>' : '') + '<h1 class="ns-title">' + esc(story.title) + '</h1>'
              + (story.summary ? '<p class="ns-summary">' + esc(story.summary) + '</p>' : '') + '</div>';
        if (story.live_from_utc) {
            html += '<div class="ns-meta">' + (story.topic ? '<span class="ns-topic-dot" style="--ns-dot:' + esc(story.topic.colour || '') + '"></span><span>' + esc(story.topic.name) + '</span><span>&middot;</span>' : '')
                + '<span>' + esc(fmtDate(story.live_from_utc)) + '</span></div>';
        }
        html += '<div class="ns-body">' + blocks.map((b, i) => i === hi ? '' : (blockHtml(b, i, opts) ? '<div class="ns-block ns-b-' + esc(b.type) + '">' + blockHtml(b, i, opts) + '</div>' : '')).join('') + '</div>';
        if (story.confirm_required) {
            html += story.is_confirmed
                ? '<div class="ns-confirm done">' + esc(T('story.confirmed', { date: fmtDate(story.confirmed_utc) })) + '</div>'
                : '<div class="ns-confirm"><span>' + esc(story.confirm_by ? T('story.confirm_ask_by', { date: fmtDate(story.confirm_by + ' 12:00:00') }) : T('story.confirm_ask')) + '</span>'
                  + '<button type="button" class="ns-btn" data-ns-confirm>' + esc(T('story.read_this')) + '</button></div>';
        }
        html += '</article>';
        el.innerHTML = html;
        const btn = el.querySelector('[data-ns-confirm]');
        if (btn && opts.onConfirm) btn.addEventListener('click', () => {
            btn.disabled = true;
            Promise.resolve(opts.onConfirm()).then(when => { story.is_confirmed = true; story.confirmed_utc = when; renderView(el, story, opts); })
                .catch(() => { btn.disabled = false; });
        });
        // Placeholders for a block with nothing in it, so a half-written story is still readable.
        el.querySelectorAll('.ns-body > .ns-block').forEach(b => { if (!b.textContent.trim() && !b.querySelector('img')) b.remove(); });
    }

    // =================================================================== edit
    function editBlockHtml(b, i) {
        const c = b.content || {};
        const inp = (f, val, ph, max, cls) => '<input type="text" class="ns-in ' + (cls || '') + '" data-f="' + f + '" value="' + esc(val) + '" placeholder="' + esc(ph) + '" maxlength="' + (max || 200) + '" autocomplete="off">';
        switch (b.type) {
            case 'text':
                return '<div class="ns-rich-bar">'
                    + [['bold', 'B', 'bold'], ['italic', 'I', 'italic'], ['h2', 'H2', 'h2'], ['link', T('editor.link'), 'link'], ['ul', '&bull;', 'bullets'], ['ol', '1.', 'numbers']]
                        .map(x => '<button type="button" data-rich="' + x[0] + '" title="' + esc(x[0] === 'h2' ? 'H2' : T('editor.' + x[2])) + '">' + (x[0] === 'link' ? esc(x[1]) : x[1]) + '</button>').join('')
                    + '</div><div class="ns-text ns-rich" contenteditable="true" data-f="html" data-placeholder="' + esc(T('block.text')) + '">' + (c.html || '') + '</div>';
            case 'facts':
                return '<div class="ns-facts">' + (c.items || []).map((f, j) => '<div class="ns-fact"><button type="button" class="ns-x" data-del="items" data-j="' + j + '" aria-label="' + esc(T('editor.remove')) + '">&times;</button>'
                        + '<div class="ns-fact-v">' + inp('items.' + j + '.value', f.value, T('editor.fact_value'), 20) + '</div><div class="ns-fact-l">' + inp('items.' + j + '.label', f.label, T('editor.fact_label'), 80) + '</div></div>').join('') + '</div>'
                    + ((c.items || []).length < 4 ? '<div class="ns-add-row"><button type="button" class="ns-mini" data-add="fact">+ ' + esc(T('editor.add_fact')) + '</button></div>' : '');
            case 'steps':
                return '<ol class="ns-steps">' + (c.items || []).map((s, j) => '<li>' + inp('items.' + j, s, T('editor.step_ph'), 300) + '<button type="button" class="ns-x" data-del="items" data-j="' + j + '" aria-label="' + esc(T('editor.remove')) + '">&times;</button></li>').join('') + '</ol>'
                    + '<div class="ns-add-row"><button type="button" class="ns-mini" data-add="step">+ ' + esc(T('editor.add_step')) + '</button></div>';
            case 'quote':
                return '<blockquote class="ns-quote"><textarea class="ns-in ns-quote-t" data-f="text" rows="2" maxlength="600" placeholder="' + esc(T('editor.quote_ph')) + '">' + esc(c.text) + '</textarea>'
                    + '<div class="ns-quote-by">' + inp('by', c.by, T('editor.quote_by_ph'), 120) + '</div></blockquote>';
            case 'cta':
                return '<div class="ns-cta"><div class="ns-cta-t" style="flex:1 1 260px">' + inp('text', c.text, T('editor.cta_text_ph'), 300) + inp('url', c.url, T('editor.cta_url_ph'), 1000, 'ns-dim-in') + '</div>'
                    + '<span class="ns-btn">' + inp('label', c.label, T('editor.cta_label_ph'), 40) + '</span></div>';
            case 'event':
                return '<div class="ns-event"><div class="ns-event-info"><div class="ns-event-title">' + inp('title', c.title, T('editor.event_title_ph'), 150) + '</div>'
                    + '<div class="ns-event-place">' + inp('place', c.place, T('editor.event_place_ph'), 200) + '</div>'
                    + '<div class="ns-event-grid"><label>' + esc(T('editor.event_date')) + '<input type="date" data-f="date" value="' + esc(c.date) + '"></label>'
                    + '<label>' + esc(T('editor.event_start')) + '<input type="time" data-f="start" value="' + esc(c.start) + '"></label>'
                    + '<label>' + esc(T('editor.event_end')) + '<input type="time" data-f="end" value="' + esc(c.end) + '"></label></div></div></div>';
            case 'people':
                return '<div class="ns-people">' + (c.people || []).map((p, j) => '<div class="ns-person"><button type="button" class="ns-x" data-del="people" data-j="' + j + '" aria-label="' + esc(T('editor.remove')) + '">&times;</button>'
                        + '<span class="ns-avatar">' + esc(initials(p.name)) + '</span><div style="flex:1;min-width:0;position:relative">'
                        + '<div class="ns-person-name">' + inp('people.' + j + '.name', p.name, T('editor.person_ph'), 120, 'ns-person-search') + '</div>'
                        + '<div class="ns-person-line">' + inp('people.' + j + '.line', p.line, T('editor.person_line_ph'), 200) + '</div></div></div>').join('') + '</div>'
                    + '<div class="ns-add-row"><button type="button" class="ns-mini" data-add="person">+ ' + esc(T('editor.add_person')) + '</button></div>';
            case 'gallery':
                return '<div class="ns-gallery">' + (c.images || []).map((g, j) => '<figure><button type="button" class="ns-x" data-del="images" data-j="' + j + '" aria-label="' + esc(T('editor.remove')) + '">&times;</button>'
                        + '<img src="" data-img="' + esc(g.image_id) + '" alt="">' + '<figcaption>' + inp('images.' + j + '.caption', g.caption, T('editor.caption_ph'), 200) + '</figcaption></figure>').join('') + '</div>'
                    + ((c.images || []).length < 6 ? '<div class="ns-add-row"><button type="button" class="ns-mini" data-add="picture">+ ' + esc(T('editor.upload')) + '</button></div>' : '<p class="ns-dim">' + esc(T('editor.gallery_full')) + '</p>');
            case 'items':
                return '<div class="ns-items">' + (c.items || []).map((it, j) => '<div class="ns-item"><button type="button" class="ns-x" data-del="items" data-j="' + j + '" aria-label="' + esc(T('editor.remove')) + '">&times;</button>'
                        + '<div class="ns-item-h">' + inp('items.' + j + '.heading', it.heading, T('editor.item_heading_ph'), 150) + '</div>'
                        + '<div class="ns-item-t">' + inp('items.' + j + '.text', it.text, T('editor.item_text_ph'), 400) + inp('items.' + j + '.url', it.url, T('editor.item_url_ph'), 1000) + '</div></div>').join('') + '</div>'
                    + '<div class="ns-add-row"><button type="button" class="ns-mini" data-add="item">+ ' + esc(T('editor.add_item')) + '</button></div>';
        }
        return '';
    }

    function setPath(obj, path, val) {
        const parts = path.split('.');
        let o = obj;
        for (let k = 0; k < parts.length - 1; k++) o = o[/^\d+$/.test(parts[k]) ? +parts[k] : parts[k]];
        const last = parts[parts.length - 1];
        o[/^\d+$/.test(last) ? +last : last] = val;
    }

    function renderEdit(el, story, opts) {
        const blocks = story.blocks;
        const hi = blocks.findIndex(b => b.type === 'headline');
        const tools = i => '<span class="ns-eb-tag">' + esc(T('block.' + blocks[i].type)) + '</span><span class="ns-eb-tools">'
            + '<button type="button" data-move="-1" data-i="' + i + '" title="' + esc(T('editor.move_up')) + '"' + (i === 0 ? ' disabled' : '') + '>&uarr;</button>'
            + '<button type="button" data-move="1" data-i="' + i + '" title="' + esc(T('editor.move_down')) + '"' + (i === blocks.length - 1 ? ' disabled' : '') + '>&darr;</button>'
            + '<button type="button" data-remove="' + i + '">' + esc(T('editor.remove')) + '</button></span>';
        let html = '<article class="ns-story ns-edit' + paletteAttrs(story) + '">';
        if (hi < 0) {
            html += '<div class="ns-plain-head"><textarea class="ns-in ns-title" data-f="title" rows="1" maxlength="200" placeholder="' + esc(T('editor.title_ph')) + '">' + esc(story.title) + '</textarea>'
                + '<textarea class="ns-in ns-summary" data-f="summary" rows="2" maxlength="500" placeholder="' + esc(T('editor.summary_ph')) + '">' + esc(story.summary) + '</textarea></div>';
        }
        html += '<div class="ns-canvas">';
        blocks.forEach((b, i) => {
            html += '<div class="ns-eb" data-i="' + i + '">' + tools(i)
                + (b.type === 'headline' ? (i === hi ? heroHtml(story, b, opts, true) : '<div class="ns-dim">' + esc(T('block.headline')) + '</div>')
                   : '<div class="ns-body">' + '<div class="ns-block ns-b-' + esc(b.type) + '">' + editBlockHtml(b, i) + '</div></div>') + '</div>';
        });
        if (!blocks.length) html += '<div class="ns-empty-canvas">' + esc(T('editor.empty_canvas')) + '</div>';
        html += '</div></article>';
        el.innerHTML = html;
        el.querySelectorAll('img[data-img]').forEach(im => { im.src = opts.imageUrl(im.dataset.img); });
        // Grow the title / summary / quote boxes with their text.
        const grow = ta => { ta.style.height = 'auto'; ta.style.height = ta.scrollHeight + 'px'; };
        el.querySelectorAll('textarea.ns-in').forEach(grow);

        const changed = () => { if (opts.onChange) opts.onChange(); };
        const redraw = () => { renderEdit(el, story, opts); changed(); };

        el.oninput = e => {
            const f = e.target.dataset && e.target.dataset.f;
            if (!f) return;
            const eb = e.target.closest('.ns-eb');
            const val = e.target.isContentEditable ? e.target.innerHTML : e.target.value;
            if (f === 'title' || f === 'summary') story[f] = val;
            else if (eb) setPath(blocks[+eb.dataset.i].content, f, val);
            if (e.target.tagName === 'TEXTAREA') grow(e.target);
            if (e.target.classList.contains('ns-person-search')) suggest(e.target, eb);
            changed();
            if (f === 'palette' && e.type === 'change') renderEdit(el, story, opts);
        };
        el.onchange = el.oninput;
        el.querySelectorAll('select[data-f=palette]').forEach(sel => sel.addEventListener('input', e => e.stopPropagation()));
        el.onclick = e => {
            const t = e.target.closest('button');
            if (!t || !el.contains(t)) return;
            const eb = t.closest('.ns-eb');
            const i = eb ? +eb.dataset.i : -1;
            const c = i >= 0 ? blocks[i].content : null;
            if (t.dataset.move) {
                const j = +t.dataset.i + (+t.dataset.move);
                if (j >= 0 && j < blocks.length) { const x = blocks[+t.dataset.i]; blocks[+t.dataset.i] = blocks[j]; blocks[j] = x; redraw(); }
            } else if (t.dataset.remove !== undefined) {
                blocks.splice(+t.dataset.remove, 1); redraw();
            } else if (t.dataset.del) {
                c[t.dataset.del].splice(+t.dataset.j, 1); redraw();
            } else if (t.dataset.add) {
                const a = t.dataset.add;
                if (a === 'fact') c.items.push({ value: '', label: '' });
                else if (a === 'step') c.items.push('');
                else if (a === 'person') c.people.push({ user_id: null, name: '', line: '' });
                else if (a === 'item') c.items.push({ heading: '', text: '', url: '' });
                if (a === 'picture') {
                    if (!opts.upload) return;
                    opts.upload().then(id => { if (id) { c.images.push({ image_id: id, caption: '' }); redraw(); } });
                    return;
                }
                redraw();
            } else if (t.dataset.hero) {
                if (t.dataset.hero === 'style') { c.style = c.style === 'image' ? 'gradient' : 'image'; redraw(); }
                else if (opts.upload) opts.upload().then(id => { if (id) { c.image_id = id; c.style = 'image'; redraw(); } });
            } else if (t.dataset.rich) {
                e.preventDefault();
                const r = t.dataset.rich;
                const box = eb.querySelector('.ns-rich');
                box.focus();
                if (r === 'link') {
                    const u = window.prompt(T('editor.link_prompt'), 'https://');
                    if (u && /^(https?:\/\/|mailto:)/i.test(u)) document.execCommand('createLink', false, u);
                } else if (r === 'h2') document.execCommand('formatBlock', false, 'h2');
                else if (r === 'ul') document.execCommand('insertUnorderedList');
                else if (r === 'ol') document.execCommand('insertOrderedList');
                else document.execCommand(r);
                blocks[i].content.html = box.innerHTML;
                changed();
            } else if (t.dataset.pick) {
                const j = +t.dataset.j;
                c.people[j].user_id = +t.dataset.pick || null;
                c.people[j].name = t.dataset.name;
                if (!c.people[j].line && t.dataset.title) c.people[j].line = t.dataset.title;
                redraw();
            }
        };

        // The people spotlight: suggestions from People as you type.
        let timer = null;
        function suggest(input, eb) {
            clearTimeout(timer);
            const box = input.parentElement.parentElement;
            const old = box.querySelector('.ns-suggest'); if (old) old.remove();
            const q = input.value.trim();
            const j = +input.dataset.f.split('.')[1];
            blocks[+eb.dataset.i].content.people[j].user_id = null;   // typed, not picked
            if (q.length < 2 || !opts.people) return;
            timer = setTimeout(() => opts.people(q).then(list => {
                if (!list || !list.length || document.activeElement !== input) return;
                const div = document.createElement('div');
                div.className = 'ns-suggest';
                div.innerHTML = list.map(p => '<button type="button" data-pick="' + p.id + '" data-j="' + j + '" data-name="' + esc(p.name) + '" data-title="' + esc(p.job_title || '') + '">'
                    + esc(p.name) + (p.job_title ? ' <span class="ns-dim">' + esc(p.job_title) + '</span>' : '') + '</button>').join('');
                box.appendChild(div);
            }), 250);
        }
    }

    window.NewsStory = {
        BLOCKS: ['headline', 'text', 'facts', 'steps', 'quote', 'cta', 'event', 'people', 'gallery', 'items'],
        blank,
        render(el, story, opts) {
            opts = Object.assign({ mode: 'view', imageUrl: () => '' }, opts || {});
            if (opts.mode === 'edit') renderEdit(el, story, opts); else renderView(el, story, opts);
        },
        fmtDate,
    };
})();
