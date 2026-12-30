/**
 * Pictures inside a ticket note (GH #224) - the note box, and drawing a saved note.
 *
 * A note stays PLAIN TEXT. A pasted picture travels with the note as a file and
 * the text holds a marker where it sits: "[image:new-1]" in the browser, which
 * api/tickets/save_note.php swaps for "[image:<document id>]" once the picture is
 * stored. includes/note_images.php says why notes are not HTML.
 *
 *   NoteImages.attachEditor(el)      the note box: paste a screenshot at the cursor
 *   NoteImages.render(text, docs, o) a saved note's text as HTML, pictures in place
 *
 * Loaded by the Tickets page and the self-service portal; the portal only renders.
 */
(function () {
    'use strict';

    var MARKER_RE = /\[image:(\d+)\]/g;
    // What may be drawn inline. SVG is deliberately absent: it can carry script.
    var PICTURE_RE = /\.(png|jpe?g|gif|webp|bmp)$/i;
    var PASTE_TYPES = /^image\/(png|jpeg|gif|webp|bmp)$/;

    function escapeHtml(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    // The viewer and editor must agree on which markers may fetch an image.
    function picturesById(docs) {
        var byId = {};
        (docs || []).forEach(function (d) {
            var name = d.original_name || d.title || '';
            if (d.kind !== 'link' && PICTURE_RE.test(name)) byId[String(d.id)] = d;
        });
        return byId;
    }

    // A note is still plain text. Split off complete fenced blocks before
    // looking for pictures. A command containing "[image:42]" is just code.
    // Keep this small grammar in step with includes/note_code.php.
    function noteParts(text, prose, code) {
        var last = 0;
        var blocks = /^(`{3,})([a-zA-Z0-9_+#.-]*)[ \t]*\n([\s\S]*?)^\1[ \t]*$/gm;
        text = String(text || '').replace(/\r\n?/g, '\n');
        text.replace(blocks, function (match, fence, language, value, at) {
            prose(text.slice(last, at));
            code(value.replace(/\n$/, ''), language, fence);
            last = at + match.length;
            return match;
        });
        prose(text.slice(last));
    }

    // One handler for the ticket and portal lists, including notes loaded later.
    document.addEventListener('click', async function (event) {
        var button = event.target.closest('button.note-code-copy');
        if (!button) return;
        var block = button.closest('.note-code');
        var code = block && block.querySelector('pre > code');
        if (!code) return;
        var ok = await window.copyToClipboard(code.textContent);
        button.textContent = window.t(ok ? 'common.copied' : 'common.note_code.copy_failed');
        clearTimeout(button.resetLabel);
        button.resetLabel = setTimeout(function () { button.textContent = window.t('common.copy'); }, 2200);
    });

    /**
     * A saved note's text as HTML: escaped, with each marker drawn as its picture.
     *
     * TRAP: a marker becomes a picture ONLY when that document is one of THIS
     * note's own files. Anyone can type "[image:123]"; it must never pull in a
     * file from another ticket, so an unknown id is left as the text it is.
     *
     * @param {string} text   the note's text
     * @param {Array}  docs   the note's documents ({id, kind, original_name, title, size_bytes})
     * @param {Object} o      url(doc) -> where the picture is served; attrs(doc, name) ->
     *                        extra attributes for its link (the viewer hook); alt
     * @return {{html: string, used: Object}} used = the document ids drawn inline,
     *         so the caller can leave them out of the note's file list
     */
    function render(text, docs, o) {
        o = o || {};
        var byId = picturesById(docs);
        var used = {};
        var html = '';
        noteParts(text, function (src) {
            var last = 0;
            src.replace(MARKER_RE, function (m, id, at) {
                html += escapeHtml(src.slice(last, at));
                var d = byId[id];
                if (d) {
                    used[id] = true;
                    var name = d.original_name || d.title || '';
                    var url = o.url(d);
                    html += '<a class="note-inline-image" href="' + escapeHtml(url) + '"'
                          + (o.attrs ? ' ' + o.attrs(d, name) : '') + '>'
                          + '<img src="' + escapeHtml(url) + '" alt="' + escapeHtml(o.alt || name) + '" loading="lazy"></a>';
                } else {
                    html += escapeHtml(m);
                }
                last = at + m.length;
                return m;
            });
            html += escapeHtml(src.slice(last));
        }, function (value) {
            html += '<div class="note-code"><button type="button" class="note-code-copy" aria-live="polite">'
                  + escapeHtml(window.t('common.copy')) + '</button><pre><code>' + escapeHtml(value) + '</code></pre></div>';
        });
        return { html: html, used: used };
    }

    /**
     * Make a contenteditable element the note box.
     *
     * Plain text in, plain text out: pasted or dropped text goes in as text (no
     * formatting from Word or a web page), and a pasted picture goes in at the
     * cursor. Uses the paste EVENT, not navigator.clipboard - that one needs
     * HTTPS, and FreeITSM runs on plain HTTP too.
     *
     * Text wins over a picture when the clipboard has both: a cell copied from
     * Excel carries a PNG of itself as well, and the analyst wanted the text.
     */
    function attachEditor(el) {
        var files = {};   // key -> File, for the pictures pasted since clear()
        var saved = {};
        var moving = null;
        var seq = 0;
        var urls = [];

        function syncEmpty() {
            var empty = !el.textContent.trim() && !el.querySelector('img');
            // .note-editor-empty, not .is-empty: that name is the Forms module's (inbox.css says why).
            el.classList.toggle('note-editor-empty', empty);
        }

        function insertText(txt) {
            if (!document.execCommand('insertText', false, txt)) {
                insertNode(document.createTextNode(txt));
            }
        }

        function insertNode(node) {
            var sel = window.getSelection();
            if (sel && sel.rangeCount && el.contains(sel.getRangeAt(0).commonAncestorContainer)) {
                var r = sel.getRangeAt(0);
                r.deleteContents();
                r.insertNode(node);
                r.setStartAfter(node);
                r.collapse(true);
                sel.removeAllRanges();
                sel.addRange(r);
            } else {
                el.appendChild(node);
            }
        }

        // Use a real textarea for commands. Its line breaks, tabs and leading
        // spaces survive paste and edits without the browser adding HTML.
        function codeBlock(value, language, fence) {
            var block = document.createElement('span');
            block.className = 'note-code note-code-edit';
            block.contentEditable = 'false';
            block.dataset.language = language || '';
            block.dataset.fence = fence || '```';
            var input = document.createElement('textarea');
            input.setAttribute('autocorrect', 'off');
            input.value = value;
            input.spellcheck = false;
            input.wrap = 'off';
            input.autocapitalize = 'off';
            input.setAttribute('aria-label', window.t('common.note_code.label'));
            function fit() {
                input.rows = Math.max(3, Math.min(12, input.value.split('\n').length + 1));
            }
            fit();
            input.addEventListener('input', fit);
            block.appendChild(input);

            function action(key, handler) {
                var button = document.createElement('button');
                button.type = 'button';
                button.textContent = window.t('common.note_code.' + key);
                button.addEventListener('click', handler);
                block.appendChild(button);
            }
            function resume(plain) {
                var range = document.createRange();
                if (plain) {
                    var node = document.createTextNode(input.value);
                    block.replaceWith(node);
                    range.setStartAfter(node);
                } else {
                    // An empty text node after a non-editable block is not a
                    // caret stop in Chromium. Give the final line a real break.
                    var next = block.nextSibling;
                    if (!next || (next.nodeType === 3 && !next.length)) {
                        block.after(document.createElement('br'));
                    }
                    range.setStartAfter(block);
                }
                range.collapse(true);
                el.focus();
                var selection = window.getSelection();
                selection.removeAllRanges();
                selection.addRange(range);
                syncEmpty();
            }
            action('continue', function () { resume(false); });
            action('plain', function () { resume(true); });
            block.noteResume = resume;
            return block;
        }

        function insertCode() {
            var sel = window.getSelection();
            var value = '';
            if (sel && sel.rangeCount && el.contains(sel.getRangeAt(0).commonAncestorContainer)) {
                var range = sel.getRangeAt(0);
                // Never replace a screenshot or another block with a text-only selection.
                if (range.cloneContents().querySelector('img, .note-code')) range.collapse(false);
                else value = sel.toString();
            }
            var block = codeBlock(value);
            insertNode(block);
            block.querySelector('textarea').focus();
            syncEmpty();
        }

        function fenced(block) {
            var value = block.querySelector('textarea').value;
            if (!value.trim()) return '';
            var fence = block.dataset.fence;
            (value.match(/`{3,}/g) || []).forEach(function (run) {
                if (run.length >= fence.length) fence = run + '`';
            });
            return fence + block.dataset.language + '\n' + value + '\n' + fence;
        }

        // Edit the plain text, never the rendered conversation HTML. Only
        // markers backed by this note's own documents become image nodes.
        function load(text, docs, url) {
            clear();
            saved = picturesById(docs);
            noteParts(text, function (text) {
                var last = 0;
                text.replace(MARKER_RE, function (marker, id, at) {
                    var doc = saved[id];
                    if (!doc) return marker;
                    el.appendChild(document.createTextNode(text.slice(last, at)));
                    var img = document.createElement('img');
                    img.src = url(doc);
                    img.alt = doc.original_name || doc.title || '';
                    img.setAttribute('data-note-image', id);
                    el.appendChild(img);
                    last = at + marker.length;
                    return marker;
                });
                el.appendChild(document.createTextNode(text.slice(last)));
            }, function (value, language, fence) {
                el.appendChild(codeBlock(value, language, fence));
            });
            syncEmpty();
        }

        function insertPicture(file) {
            var key = 'new-' + (++seq);
            var ext = (file.type.split('/')[1] || 'png').replace('jpeg', 'jpg');
            // A screenshot arrives named "image.png", every one of them; give each
            // its own name, which is the title it will carry as a document.
            var f = new File([file], 'Pasted picture ' + seq + '.' + ext, { type: file.type });
            files[key] = f;
            var url = URL.createObjectURL(f);
            urls.push(url);
            var img = document.createElement('img');
            img.src = url;
            img.setAttribute('data-note-image', key);
            img.alt = f.name;
            insertNode(img);
        }

        function pictures(list) {
            var out = [];
            for (var i = 0; i < (list ? list.length : 0); i++) {
                var it = list[i];
                var f = it.getAsFile ? (it.kind === 'file' ? it.getAsFile() : null) : it;
                if (f && PASTE_TYPES.test(f.type)) out.push(f);
            }
            return out;
        }

        el.addEventListener('paste', function (e) {
            if (e.target.tagName === 'TEXTAREA') return;
            var cd = e.clipboardData;
            if (!cd) return;   // very old browser: leave it to the default
            e.preventDefault();
            var txt = cd.getData('text/plain');
            if (txt) insertText(txt);
            else pictures(cd.items).forEach(insertPicture);
            syncEmpty();
        });

        // A drag inside the same editor moves the node. Letting the browser
        // paste the download URL would lose its marker or upload a second copy.
        el.addEventListener('dragstart', function (e) {
            moving = e.target.closest('img[data-note-image]');
        });
        el.addEventListener('dragend', function () { moving = null; });
        el.addEventListener('drop', function (e) {
            if (e.target.tagName === 'TEXTAREA') {
                // A drop of text belongs to the command. Do not navigate to a
                // file or turn a local drag into a document URL inside it.
                if (moving || (e.dataTransfer && e.dataTransfer.files.length)) e.preventDefault();
                return;
            }
            var dt = e.dataTransfer;
            if (!dt) return;
            e.preventDefault();
            if (document.caretRangeFromPoint) {
                var r = document.caretRangeFromPoint(e.clientX, e.clientY);
                if (r && el.contains(r.startContainer)) {
                    var sel = window.getSelection();
                    sel.removeAllRanges();
                    sel.addRange(r);
                }
            }
            if (moving && el.contains(moving)) {
                insertNode(moving);
                moving = null;
                syncEmpty();
                return;
            }
            var pics = pictures(dt.files);
            if (pics.length) pics.forEach(insertPicture);
            else if (dt.getData('text/plain')) insertText(dt.getData('text/plain'));
            syncEmpty();
        });

        el.addEventListener('input', syncEmpty);
        // Clicking the empty space below a code block that ends the note does
        // what Continue does - you click where you want to type, as in other
        // editors (Ed, 30 Dec 2026). Below that block the browser has no caret
        // stop of its own, so without this the click did nothing.
        el.addEventListener('mousedown', function (e) {
            if (e.target !== el) return;
            var last = el.lastChild;
            while (last && ((last.nodeType === 3 && !last.textContent.trim()) || last.nodeName === 'BR')) last = last.previousSibling;
            if (!last || last.nodeType !== 1 || !last.classList.contains('note-code-edit') || typeof last.noteResume !== 'function') return;
            if (e.clientY <= last.getBoundingClientRect().bottom) return;
            e.preventDefault();
            last.noteResume(false);
        });

        /**
         * The box as {text, images: [{key, file}]}. Line breaks come from
         * whichever of <div>, <br> or a newline the browser chose for Enter; any
         * other markup (Ctrl+B, say) is dropped and its text kept.
         */
        function serialize() {
            var out = '';
            var images = [];
            var seen = {};
            var afterCode = false;
            function append(value) {
                if (!value) return;
                if (afterCode && !value.startsWith('\n')) out += '\n';
                afterCode = false;
                out += value;
            }
            (function walk(node) {
                node.childNodes.forEach(function (c) {
                    if (c.nodeType === 3) { append(c.nodeValue.replace(/\u00a0/g, ' ')); return; }
                    if (c.nodeType !== 1) return;
                    if (c.classList.contains('note-code-edit')) {
                        var code = fenced(c);
                        if (!code) return;
                        if (out && !out.endsWith('\n')) append('\n');
                        append(code);
                        afterCode = true;
                        return;
                    }
                    var tag = c.tagName;
                    if (tag === 'BR') { append('\n'); return; }
                    if (tag === 'IMG') {
                        var key = c.getAttribute('data-note-image');
                        if (key && saved[key]) {
                            append('[image:' + key + ']');
                        } else if (key && files[key]) {
                            append('[image:' + key + ']');
                            if (!seen[key]) { seen[key] = 1; images.push({ key: key, file: files[key] }); }
                        }
                        return;
                    }
                    if ((tag === 'DIV' || tag === 'P') && out !== '' && out.slice(-1) !== '\n') append('\n');
                    walk(c);
                });
            })(el);
            return { text: out, images: images };
        }

        function clear() {
            el.innerHTML = '';
            files = {};
            saved = {};
            moving = null;
            urls.forEach(function (u) { URL.revokeObjectURL(u); });
            urls = [];
            syncEmpty();
        }

        syncEmpty();
        return { load: load, insertCode: insertCode, serialize: serialize, clear: clear, focus: function () { el.focus(); } };
    }

    window.NoteImages = { render: render, attachEditor: attachEditor };
})();
