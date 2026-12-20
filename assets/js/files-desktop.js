/**
 * Files — the desktop's apps: desktop icons, the start menu, Explorer windows,
 * uploads, the clipboard, Permissions, Properties, Recent, Search, Personalise,
 * Help, and the phone list view.
 *
 * Windows, menus and dialogs come from files-wm.js (window.FilesWM); icons from
 * files-icons.js. Everything the server knows comes from api/files/ - and the
 * server decides every permission. The levels this file reads only decide which
 * menu items are offered; a hidden button is a courtesy, never the protection.
 *
 * Levels (includes/files/acl.php): 1 View, 2 Download, 3 Upload, 4 Modify, 5 Full control.
 *
 * @wiki Files-Developer-Guide
 */
(function () {
    'use strict';

    var B   = window.FILES_BOOT;
    var WM  = window.FilesWM;
    var FI  = window.FilesIcons;
    var L   = WM.L;
    var esc = WM.esc;

    var LV = { VIEW: 1, DOWNLOAD: 2, UPLOAD: 3, MODIFY: 4, FULL: 5 };
    /** Returns the translated name of each access level (1 View to 5 Full control), keyed by number. */
    var LEVEL_NAMES = function () {
        return {
            1: L('level.view', 'View'), 2: L('level.download', 'Download'), 3: L('level.upload', 'Upload'),
            4: L('level.modify', 'Modify'), 5: L('level.full', 'Full control')
        };
    };

    // ── Small helpers ──────────────────────────────────────────────────────
    /** 'image', 'pdf' or null - which files can have a thumbnail (GH #424; the server's FilesThumbs::kind). */
    function thumbKind(name) {
        var m = /\.([a-z0-9]+)$/i.exec(name || '');
        var x = m ? m[1].toLowerCase() : '';
        return ['jpg', 'jpeg', 'png', 'gif', 'webp'].indexOf(x) >= 0 ? 'image' : x === 'pdf' ? 'pdf' : null;
    }
    /** A thumbnail that will not load shows the type icon kept beside it instead. */
    function thumbFallbacks(root) {
        root.querySelectorAll('img.fx-thumb').forEach(function (img) {
            img.addEventListener('error', function () {
                var ic = img.nextElementSibling;
                if (ic) ic.hidden = false;
                img.remove();
            }, { once: true });
        });
    }
    function api(path, body, method) {
        var opts = { method: method || (body !== undefined ? 'POST' : 'GET'), credentials: 'same-origin', headers: {} };
        if (body !== undefined) { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify(body); }
        return fetch(B.api + path, opts).then(function (r) {
            return r.text().then(function (t) {
                try { return JSON.parse(t); } catch (e) { return { success: false, error: badReply(r.status, t) }; }
            });
        }).then(function (j) {
            if (!j || !j.success) throw new Error((j && j.error) || L('err.generic', 'Something went wrong.'));
            return j;
        });
    }
    /**
     * A reply that was not JSON, said in words. "HTTP 200" alone told nobody
     * anything: the usual cause is a PHP warning printed ahead of the JSON (with
     * display_errors on) or a proxy's own page, so show the start of what came back.
     */
    function badReply(status, text) {
        var t = String(text || '').replace(/<[^>]*>/g, ' ').replace(/&nbsp;/g, ' ').replace(/\s+/g, ' ').trim();
        if (t.length > 300) t = t.slice(0, 300) + '…';
        return t
            ? L('err.bad_reply', 'The server replied with something other than JSON (HTTP {status}): {text}', { status: status, text: t })
            : L('err.empty_reply', 'The server sent an empty reply (HTTP {status}).', { status: status });
    }
    /**
     * A name test for what someone typed. With * or ? it is a Windows-style
     * wildcard over the WHOLE name (*.png ends in .png, report* starts with
     * report); without, it is "contains". Case never matters. The same rules
     * as api/files/search.php, which does this for the Search window.
     */
    function hasWildcard(q) { return /[*?]/.test(q); }
    /**
     * Returns a test function for a name: a whole-name wildcard match when the text holds * or ?, otherwise a case-insensitive "contains".
     */
    function nameMatcher(q) {
        q = String(q).toLowerCase();
        if (!hasWildcard(q)) return function (name) { return name.toLowerCase().indexOf(q) >= 0; };
        var re = new RegExp('^' + q.replace(/[.+^${}()|[\]\\]/g, '\\$&').replace(/\*/g, '.*').replace(/\?/g, '.') + '$', 'i');
        return function (name) { return re.test(name); };
    }
    /** Shows an error (or anything thrown) as an error notification. */
    function fail(e) { WM.notify(e && e.message ? e.message : String(e), 'error'); }
    /** Formats a byte count as B, KB, MB, GB or TB with sensible rounding; empty for null. */
    function fmtSize(n) {
        if (n == null) return '';
        if (n < 1024) return n + ' B';
        var u = ['KB', 'MB', 'GB', 'TB'], i = -1;
        do { n /= 1024; i++; } while (n >= 1024 && i < u.length - 1);
        return (n >= 100 ? Math.round(n) : n.toFixed(n >= 10 ? 1 : 2)) + ' ' + u[i];
    }
    /**
     * Formats a date-time with the app's fmtDateTime when it is loaded, else returns it as given; empty for none.
     */
    function fmtWhen(s) { return s ? (window.fmtDateTime ? window.fmtDateTime(s) : s) : ''; }
    /**
     * Returns the friendly type of a file from its name ("PDF document", "Spreadsheet", "PNG file"), as shown in Details view and Properties.
     */
    function typeName(name) {
        var t = FI.type(name);
        var names = {
            pdf: L('type.pdf', 'PDF document'), word: L('type.word', 'Word document'), excel: L('type.excel', 'Spreadsheet'),
            ppt: L('type.ppt', 'Presentation'), image: L('type.image', 'Image'), video: L('type.video', 'Video'),
            audio: L('type.audio', 'Audio'), archive: L('type.archive', 'Compressed archive'), app: L('type.app', 'Application'),
            disk: L('type.disk', 'Disk image'), text: L('type.text', 'Text document'), code: L('type.code', 'Code'),
            email: L('type.email', 'Email message'), cert: L('type.cert', 'Certificate or key')
        };
        return names[t.key] || (t.ext ? L('type.other', '{ext} file', { ext: t.ext.toUpperCase() }) : L('type.file', 'File'));
    }
    /** Returns a wrapper that runs fn only once calls have stopped for ms milliseconds. */
    function debounce(fn, ms) {
        var t = null;
        return function () { var a = arguments, s = this; clearTimeout(t); t = setTimeout(function () { fn.apply(s, a); }, ms); };
    }
    /** Creates an element with an optional class and optional inner HTML. */
    function h(tag, cls, html) {
        var e = document.createElement(tag);
        if (cls) e.className = cls;
        if (html != null) e.innerHTML = html;
        return e;
    }
    /** Wraps SVG path markup in a 16px stroked icon, for the toolbar and menu icons in IC. */
    function svgIcon(path) {
        return '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' + path + '</svg>';
    }
    var IC = {
        back: svgIcon('<path d="M19 12H5M12 19l-7-7 7-7"/>'),
        fwd: svgIcon('<path d="M5 12h14M12 5l7 7-7 7"/>'),
        up: svgIcon('<path d="M12 19V5M5 12l7-7 7 7"/>'),
        refresh: svgIcon('<path d="M23 4v6h-6M1 20v-6h6"/><path d="M3.5 9a9 9 0 0 1 14.9-3.4L23 10M1 14l4.6 4.4A9 9 0 0 0 20.5 15"/>'),
        newFolder: svgIcon('<path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/><line x1="12" y1="11" x2="12" y2="17"/><line x1="9" y1="14" x2="15" y2="14"/>'),
        upload: svgIcon('<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M17 8l-5-5-5 5M12 3v12"/>'),
        download: svgIcon('<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M7 10l5 5 5-5M12 15V3"/>'),
        cut: svgIcon('<circle cx="6" cy="6" r="3"/><circle cx="6" cy="18" r="3"/><line x1="20" y1="4" x2="8.12" y2="15.88"/><line x1="14.47" y1="14.48" x2="20" y2="20"/><line x1="8.12" y1="8.12" x2="12" y2="12"/>'),
        copy: svgIcon('<rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>'),
        paste: svgIcon('<path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><rect x="8" y="2" width="8" height="4" rx="1"/>'),
        rename: svgIcon('<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/>'),
        del: svgIcon('<polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6M10 11v6M14 11v6M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/>'),
        perms: svgIcon('<rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>'),
        props: svgIcon('<circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/>'),
        icons: svgIcon('<rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/>'),
        thumbs: svgIcon('<rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/>'),
        details: svgIcon('<line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18" x2="3.01" y2="18"/>'),
        open: svgIcon('<path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/>'),
        shortcut: svgIcon('<rect x="3" y="3" width="18" height="18" rx="3"/><path d="M8 16c0-4.5 2.5-7 7-7M12 6l3 3-3 3"/>'),
        location: svgIcon('<path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/>'),
        restore: svgIcon('<path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5"/>'),
        offline: svgIcon('<path d="M20 16.6A5 5 0 0 0 18 7h-1.3A8 8 0 1 0 4 15.3"/><path d="M12 12v9M8 17l4 4 4-4"/>'),
        offlineOff: svgIcon('<path d="M22.6 17.3A5 5 0 0 0 18 10h-1.3A8 8 0 0 0 9.3 4.2M5 5.4A8 8 0 0 0 4 16.3"/><line x1="1" y1="1" x2="23" y2="23"/>'),
        chevron: '<svg viewBox="0 0 10 10" width="10" height="10"><path d="M3 2l4 3-4 3" fill="none" stroke="currentColor" stroke-width="1.6"/></svg>'
    };

    // ── Preferences (remembered window sizes, view, colour, navbar) ─────────
    var prefs = B.prefs;
    var windowsPref = prefs.windows && !Array.isArray(prefs.windows) ? prefs.windows : {};
    var saveWindows = debounce(function () { api('prefs.php', { windows: windowsPref }).catch(function () {}); }, 800);
    WM.onGeometry(function (kind, g) { windowsPref[kind] = g; saveWindows(); });
    /** Returns the remembered size and position for a kind of window, or null when there is none. */
    function geoFor(kind) { return windowsPref[kind] || null; }

    // ── A tiny event bus: "these folders changed, refresh what shows them" ──
    var explorers = [];
    /**
     * Tells every open Explorer (and the phone list) that these folders changed, so each refreshes what it shows; an empty list means refresh everything.
     */
    function changed(folderIds) {
        explorers.forEach(function (x) { x.onChanged(folderIds || []); });
    }

    // ── The clipboard ──────────────────────────────────────────────────────
    var clip = null;   // {mode: 'cut'|'copy', entries: [{type, id, name}], from: folderId}
    /**
     * Puts entries on the clipboard as a cut or a copy (or clears it when there are none) and repaints the faded cut look in every Explorer.
     */
    function setClip(mode, entries, from) {
        clip = entries.length ? { mode: mode, entries: entries, from: from } : null;
        explorers.forEach(function (x) { x.markCut(); });
    }
    /** Paste is a drop that came via the clipboard: files and folders through
     *  transfer.php, shortcuts through shortcut.php 'place' (dropEntries). */
    function paste(target) {
        if (!clip) return Promise.resolve();
        var c = clip;
        return dropEntries({ entries: c.entries, from: c.from }, target, c.mode === 'copy')
            .then(function () { if (c.mode === 'cut') setClip('cut', []); });
    }
    /**
     * Moves or copies files and folders into a target folder through transfer.php, reports each one that failed, then refreshes both folders.
     */
    function transfer(mode, entries, from, target) {
        return api('transfer.php', { mode: mode, target: target, entries: entries })
            .then(function (r) { (r.failed || []).forEach(function (f) { WM.notify(f.error, 'error'); }); changed([target, from]); })
            .catch(fail);
    }

    // ── Shortcuts ──────────────────────────────────────────────────────────
    /** A target's icon with the shortcut arrow over its corner. */
    function shortcutIcon(targetType, targetName, px) {
        var base = targetType === 'folder' ? FI.folder(px) : targetType === 'article' ? FI.app('knowledge', px) : FI.file(targetName || '', px);
        var a = Math.max(10, Math.round(px * 0.42));
        return '<span class="fi-sc" style="width:' + px + 'px;height:' + px + 'px">' + base +
            '<svg class="fi-sc-arrow" width="' + a + '" height="' + a + '" viewBox="0 0 16 16" aria-hidden="true">' +
            '<rect x=".5" y=".5" width="15" height="15" rx="2" fill="#fff" stroke="#9aa5b1"/>' +
            '<path d="M5 11.5c0-3.5 2-5.5 5.5-5.5M8.5 3.5l2.5 2.5-2.5 2.5" fill="none" stroke="#2563eb" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></span>';
    }
    // ── Offline copies ("Make available offline", S3-compatible storage only) ──
    /**
     * What an entry's offline badge says: left out, still being copied, could not be copied
     * (tried again later), or available - kept itself or by a folder above. A folder is
     * available once everything it keeps offline is (offline_status from list.php).
     */
    function offlineLabel(e) {
        if (e.offline === 'excluded') return L('ex.offline_excluded', 'Not kept offline (left out of a folder kept offline)');
        if (e.offline_status === 'pending') return L('ex.offline_pending', 'Being made available offline');
        if (e.offline_status === 'failed') return L('ex.offline_failed', 'Not available offline yet: the copy failed and is tried again later');
        if (e.offline_status === 'unknown') return L('ex.offline_unknown', 'Kept offline - whether the copy is ready could not be read');
        return e.offline === 'self' ? L('ex.offline_self', 'Available offline') : L('ex.offline_folder', 'Available offline (from a folder)');
    }
    /**
     * An icon with the offline tick over its bottom-right corner: solid when available,
     * hollow while copying, amber when the copy failed, grey when it could not be read.
     * Colours are theme tokens (dark mode, palettes).
     */
    function offlineIcon(base, e, px, fit) {
        var a = Math.max(10, Math.round(px * 0.38)), s = e.offline_status, ready = s === 'ready' || !s;
        var tone = s === 'failed' ? 'var(--warning-text, #92400e)' : s === 'unknown' ? 'var(--text-muted, #666666)' : 'var(--success-accent, #16a34a)';
        var plain = 'var(--surface, #ffffff)';
        var fg = ready ? plain : tone, bg = ready ? tone : plain;
        return '<span class="fi-sc"' + (fit ? '' : ' style="width:' + px + 'px;height:' + px + 'px"') + '>' + base +
            '<svg class="fi-off" width="' + a + '" height="' + a + '" viewBox="0 0 16 16" role="img" aria-label="' + esc(offlineLabel(e)) + '">' +
            '<title>' + esc(offlineLabel(e)) + '</title>' +
            '<circle cx="8" cy="8" r="7" stroke-width="1.5" style="fill:' + bg + ';stroke:' + fg + '"/>' +
            '<path d="M4.8 8.2l2.1 2.1 4.3-4.6" fill="none" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" style="stroke:' + fg + '"/></svg></span>';
    }
    /**
     * Runs an offline action on each selected file or folder in turn, then redraws.
     *
     * @param {string} action  'on' (Make available offline), 'off' (Remove offline copy),
     *                         'exclude' (Don't keep offline), 'include' (Keep offline again)
     */
    function setOffline(ex, sel, action) {
        var chain = Promise.resolve(), anyFolder = false;
        sel.forEach(function (e) {
            if (e.type !== 'folder' && e.type !== 'item') return;
            if (e.type === 'folder') anyFolder = true;
            chain = chain.then(function () { return api('offline.php', { action: action, type: e.type, id: e.id }).catch(fail); });
        });
        chain.then(function () {
            if ((action === 'on' || action === 'include') && anyFolder) WM.notify(L('ex.offline_bg', 'Copies are being made in the background.'));
            ex.reload();
        });
    }
    /**
     * The entry menu's offline items: none when they do not apply here. Each file or folder
     * gets the one action that fits it - not kept: "Make available offline"; marked itself:
     * "Remove offline copy"; kept by a folder above: "Don't keep offline" (left out here,
     * back to S3 only - the folder's own mark is removed on the folder itself);
     * left out: "Keep offline again". With several selected, each action that fits
     * one of them is offered, and runs on those it fits. Only for things the person may
     * change: Modify there, or the Files storage permission (can.offline_any).
     */
    function offlineMenu(ex, e, many) {
        if (!ex.data || !ex.data.offline_enabled) return [];
        var any = !!(ex.data.can && ex.data.can.offline_any);
        var groups = { on: [], off: [], exclude: [], include: [] };
        (many ? ex.selected() : [e]).forEach(function (s) {
            if (s.type !== 'folder' && s.type !== 'item') return;
            if (!any && !(s.level >= LV.MODIFY)) return;
            groups[s.offline === 'self' ? 'off' : s.offline === 'folder' ? 'exclude' : s.offline === 'excluded' ? 'include' : 'on'].push(s);
        });
        var labels = {
            on: L('ex.offline_on', 'Make available offline'),
            off: L('ex.offline_off', 'Remove offline copy'),
            exclude: L('ex.offline_exclude', "Don't keep offline"),
            include: L('ex.offline_include', 'Keep offline again')
        };
        return ['on', 'off', 'exclude', 'include'].filter(function (k) { return groups[k].length; }).map(function (k) {
            return { label: labels[k], icon: (k === 'on' || k === 'include') ? IC.offline : IC.offlineOff, action: function () { setOffline(ex, groups[k], k); } };
        });
    }

    /** "Create shortcut >" for a file or folder: beside it, or on my desktop. */
    function shortcutMenu(type, id, canHere, disabled) {
        return { label: L('sc.create', 'Create shortcut'), icon: IC.shortcut, disabled: disabled, sub: [
            { label: L('sc.here', 'In this folder'), action: function () { createShortcut(type, id, 'folder'); }, disabled: !canHere },
            { label: L('sc.desktop', 'On desktop'), action: function () { createShortcut(type, id, 'desktop'); } }
        ] };
    }
    /**
     * Creates a shortcut to a file, folder or Knowledge article through shortcut.php - in a folder or on the desktop - then refreshes where it landed.
     *
     * @return Promise  the server's reply (name, where, folder_id), or undefined after an error
     */
    function createShortcut(type, id, where, folderId) {
        return api('shortcut.php', { action: 'create', target_type: type, target_id: id, where: where, folder_id: folderId || 0 }).then(function (r) {
            if (r.where === 'desktop') {
                WM.notify(L('sc.made_desktop', 'Shortcut "{name}" put on your desktop.', { name: r.name }));
                loadDesktopShortcuts();
            } else {
                changed([r.folder_id]);
            }
            return r;
        }).catch(fail);
    }
    /**
     * Open what a shortcut points to. A folder opens in `inExplorer` when given
     * (else a new window); a file in the viewer; a Knowledge article in Knowledge,
     * in a new tab - where Knowledge's own permissions apply again.
     */
    function openShortcutTarget(s, inExplorer) {
        if (s.target_type === 'article') { previewArticle(s.target_id); return; }
        if (s.target_type === 'folder') { if (inExplorer) inExplorer(s.target_id); else new Explorer(s.target_id); return; }
        viewFile(s.target_id);
    }
    /**
     * A Knowledge article in a desktop window, with a button to open it in
     * Knowledge itself (new tab). ⚠️ Knowledge stores bodies as raw HTML and does
     * not sanitise them, so the body goes into a SANDBOXED frame - no scripts,
     * no same-origin access - never into the desktop's own DOM.
     */
    function previewArticle(id) {
        var w = WM.open({ kind: 'kbview', title: L('sc.article_loading', 'Knowledge article'), icon: FI.app('knowledge', 16), width: 760, height: 560, geometry: geoFor('kbview') });
        w.body.classList.add('fd-kbv');
        w.body.innerHTML = '<div class="fd-kbv-bar"><span class="fd-kbv-title"></span>' +
            '<button type="button" class="fd-btn fd-btn-primary">' + esc(L('sc.open_kb', 'Open in Knowledge')) + '</button></div>' +
            '<iframe class="fd-kbv-frame" sandbox="allow-popups allow-popups-to-escape-sandbox" referrerpolicy="no-referrer"></iframe>';
        w.body.querySelector('.fd-btn').addEventListener('click', function () { window.open(B.base + 'knowledge/?article=' + id, '_blank', 'noopener'); });
        api('shortcut.php?article=' + id).then(function (r) {
            var a = r.article;
            w.setTitle(a.title);
            w.body.querySelector('.fd-kbv-title').textContent = a.title;
            // The frame cannot see the theme, so hand it the colours it needs.
            var cs = getComputedStyle(document.documentElement);
            /** Reads a theme colour variable from the page, or the fallback when it is not set. */
            var v = function (n, d) { return (cs.getPropertyValue(n) || '').trim() || d; };
            w.body.querySelector('iframe').srcdoc = '<!DOCTYPE html><html><head><meta charset="utf-8"><base target="_blank">' +
                '<style>body{margin:0;padding:18px 22px;font:14px/1.6 system-ui,-apple-system,"Segoe UI",sans-serif;background:' + v('--surface', '#fff') + ';color:' + v('--text', '#333') + '}' +
                'img{max-width:100%;height:auto}table{border-collapse:collapse}td,th{border:1px solid ' + v('--border-soft', '#eee') + ';padding:var(--space-1, 4px) var(--space-2, 8px)}' +
                'pre,code{white-space:pre-wrap}a{color:' + v('--fil-accent', '#1e3a8a') + '}</style></head><body>' + (a.body || '') + '</body></html>';
        }).catch(function (e) { w.close(); fail(e); });
    }
    /** "Shortcut to article…" - pick a Knowledge article, then place a shortcut to it. */
    function pickArticle(where, folderId) {
        var w = WM.open({ kind: 'kbpick', single: true, title: L('sc.article_title', 'Shortcut to article'), icon: FI.app('knowledge', 16), width: 520, height: 440, geometry: geoFor('kbpick') });
        w.body.classList.add('fd-search');
        w.body.innerHTML = '<div class="fd-search-bar"><input type="search" class="fd-input" placeholder="' + esc(L('sc.article_ph', 'Search Knowledge articles by title')) + '"></div><div class="fd-search-out fd-scroll"></div>';
        var input = w.body.querySelector('input'), out = w.body.querySelector('.fd-search-out');
        var run = debounce(function () {
            api('shortcut.php?articles=1&q=' + encodeURIComponent(input.value.trim())).then(function (r) {
                if (!r.articles.length) { out.innerHTML = '<div class="fd-pad fd-muted">' + esc(L('sc.article_none', 'No articles match.')) + '</div>'; return; }
                out.innerHTML = r.articles.map(function (a) {
                    return '<button type="button" class="fd-kb-row" data-a="' + a.id + '">' + FI.app('knowledge', 28) +
                        '<span class="fd-kb-name"></span><span class="fd-kb-meta">' + esc(fmtWhen(a.modified)) + '</span></button>';
                }).join('');
                // Titles go in as text, never markup.
                out.querySelectorAll('.fd-kb-name').forEach(function (n, i) { n.textContent = r.articles[i].title; });
            }).catch(fail);
        }, 300);
        out.addEventListener('click', function (ev) {
            var b = ev.target.closest('[data-a]');
            if (!b) return;
            createShortcut('article', +b.dataset.a, where, folderId).then(function (r) { if (r) w.close(); });
        });
        input.addEventListener('input', run);
        run();
        input.focus();
    }
    /** Open the folder holding a shortcut's target, with the target selected. */
    function shortcutLocation(s) {
        if (s.target_type === 'folder') new Explorer(s.target_id);
        else openLocation(s.target_folder_id, 'i:' + s.target_id);
    }

    /**
     * Open a file in the viewer (files-viewer.js). Every open is a 'view' in the audit trail.
     *
     * list (GH #424): the folder's files in the order shown, so the viewer can step on
     * to the next one with the arrow keys.
     */
    function viewFile(itemId, versionId, list) {
        return window.FilesViewer.open(itemId, versionId || 0, {
            geometry: geoFor('viewer'),
            list: list || null,
            phone: window.matchMedia('(max-width: 768px)').matches,
            /** Opens Properties for the file shown in the viewer. */
            onProperties: function (id) { openProperties('item', id); }
        }).catch(fail);
    }

    /** Downloads a file (or one version of it) by clicking a temporary link to download.php. */
    function download(itemId, versionId) {
        var a = document.createElement('a');
        a.href = B.api + 'download.php?id=' + itemId + (versionId ? '&version=' + versionId : '');
        a.rel = 'noopener';
        document.body.appendChild(a);
        a.click();
        a.remove();
    }

    // ════════════════════════════════════════════════════════════════════════
    //  EXPLORER
    // ════════════════════════════════════════════════════════════════════════
    function Explorer(folderId, opts) {
        opts = opts || {};
        var self = this;
        this.folderId = folderId || 0;
        this.back = [];
        this.fwd = [];
        this.data = null;
        this.view = prefs.view || 'icons';
        this.sort = { key: 'name', dir: 1 };
        this.filter = '';
        this.sel = {};         // 'f:12' / 'i:34' -> true
        this.anchor = null;
        this.order = [];       // rendered order of keys, for shift-select and arrows
        this.selectAfterLoad = opts.select || null;

        this.win = WM.open({
            kind: 'explorer', title: L('app.documents', 'Documents'), icon: FI.folder(16),
            width: 900, height: 560, geometry: geoFor('explorer'), cascade: explorers.length > 0,
            /** Removes this Explorer from the list that hears about folder changes when its window closes. */
            onClose: function () { var i = explorers.indexOf(self); if (i >= 0) explorers.splice(i, 1); },
            /** Puts keyboard focus on the file pane when the window is focused, unless the filter box has it. */
            onFocus: function () { if (self.pane && document.activeElement !== self.filterInput) self.pane.focus({ preventScroll: true }); }
        });
        var b = this.win.body;
        b.classList.add('fx');
        b.innerHTML =
            '<div class="fx-nav">' +
                '<button type="button" class="fx-navbtn" data-act="back" title="' + esc(L('ex.back', 'Back')) + '">' + IC.back + '</button>' +
                '<button type="button" class="fx-navbtn" data-act="fwd" title="' + esc(L('ex.forward', 'Forward')) + '">' + IC.fwd + '</button>' +
                '<button type="button" class="fx-navbtn" data-act="up" title="' + esc(L('ex.up', 'Up')) + '">' + IC.up + '</button>' +
                '<button type="button" class="fx-navbtn" data-act="refresh" title="' + esc(L('ex.refresh', 'Refresh')) + '">' + IC.refresh + '</button>' +
                '<div class="fx-address"></div>' +
                '<div class="fx-filter"><svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="7"/><path d="M21 21l-5-5"/></svg>' +
                    '<input type="search" placeholder="' + esc(L('ex.filter', 'Filter this folder')) + '"></div>' +
            '</div>' +
            '<div class="fx-cmd">' +
                '<button type="button" data-act="newfolder">' + IC.newFolder + '<span>' + esc(L('ex.new_folder', 'New folder')) + '</span></button>' +
                '<button type="button" data-act="upload">' + IC.upload + '<span>' + esc(L('ex.upload', 'Upload')) + '</span></button>' +
                '<span class="fx-cmd-sep"></span>' +
                '<button type="button" data-act="cut" title="' + esc(L('ex.cut', 'Cut')) + '">' + IC.cut + '</button>' +
                '<button type="button" data-act="copy" title="' + esc(L('ex.copy', 'Copy')) + '">' + IC.copy + '</button>' +
                '<button type="button" data-act="paste" title="' + esc(L('ex.paste', 'Paste')) + '">' + IC.paste + '</button>' +
                '<button type="button" data-act="rename" title="' + esc(L('ex.rename', 'Rename')) + '">' + IC.rename + '</button>' +
                '<button type="button" data-act="delete" title="' + esc(L('ex.delete', 'Delete')) + '">' + IC.del + '</button>' +
                '<span class="fx-cmd-sep"></span>' +
                '<button type="button" data-act="download">' + IC.download + '<span>' + esc(L('ex.download', 'Download')) + '</span></button>' +
                '<button type="button" data-act="perms" title="' + esc(L('ex.permissions', 'Permissions')) + '">' + IC.perms + '</button>' +
                '<button type="button" data-act="props" title="' + esc(L('ex.properties', 'Properties')) + '">' + IC.props + '</button>' +
                '<span class="fx-cmd-grow"></span>' +
                '<button type="button" data-act="view-icons" title="' + esc(L('ex.view_icons', 'Icons')) + '">' + IC.icons + '</button>' +
                '<button type="button" data-act="view-thumbs" title="' + esc(L('ex.view_thumbs', 'Thumbnails')) + '">' + IC.thumbs + '</button>' +
                '<button type="button" data-act="view-details" title="' + esc(L('ex.view_details', 'Details')) + '">' + IC.details + '</button>' +
            '</div>' +
            '<div class="fx-main">' +
                '<div class="fx-tree" role="tree"></div>' +
                '<div class="fx-split" title=""></div>' +
                '<div class="fx-pane" tabindex="0"><div class="fx-list"></div><div class="fx-empty" hidden></div><div class="fx-marquee" hidden></div></div>' +
            '</div>' +
            '<div class="fx-status"><span class="fx-st-count"></span><span class="fx-st-sel"></span></div>';

        this.address = b.querySelector('.fx-address');
        this.filterInput = b.querySelector('.fx-filter input');
        this.treeEl = b.querySelector('.fx-tree');
        this.pane = b.querySelector('.fx-pane');
        this.list = b.querySelector('.fx-list');
        this.emptyEl = b.querySelector('.fx-empty');
        this.marquee = b.querySelector('.fx-marquee');
        this.stCount = b.querySelector('.fx-st-count');
        this.stSel = b.querySelector('.fx-st-sel');

        b.querySelector('.fx-nav').addEventListener('click', function (ev) {
            var btn = ev.target.closest('[data-act]');
            if (!btn) return;
            ({ back: self.goBack, fwd: self.goForward, up: self.goUp, refresh: self.reload })[btn.dataset.act].call(self);
        });
        b.querySelector('.fx-cmd').addEventListener('click', function (ev) {
            var btn = ev.target.closest('[data-act]');
            if (btn && !btn.disabled) self.command(btn.dataset.act);
        });
        this.filterInput.addEventListener('input', function () { self.filter = this.value.trim().toLowerCase(); self.render(); });
        this.filterInput.addEventListener('keydown', function (ev) { if (ev.key === 'Escape') { this.value = ''; self.filter = ''; self.render(); self.pane.focus(); } });

        this.bindPane();
        this.bindSplit(b.querySelector('.fx-split'));
        this.tree = new Tree(this);
        explorers.push(this);
        this.load(this.folderId, true);
    }

    Explorer.prototype.load = function (folderId, noHistory) {
        var self = this;
        if (!noHistory && folderId !== this.folderId) { this.back.push(this.folderId); this.fwd = []; }
        this.folderId = folderId;
        this.sel = {};
        this.anchor = null;
        this.filter = '';
        this.filterInput.value = '';
        this.list.classList.add('fx-loading');
        return api('list.php?folder=' + folderId).then(function (r) {
            self.data = r;
            self.list.classList.remove('fx-loading');
            var title = r.folder ? r.folder.name : L('app.documents', 'Documents');
            self.win.setTitle(title);
            self.renderAddress();
            self.render();
            // Expand the tree down to the open folder, as Explorer does.
            var opened = false;
            (r.crumbs || []).slice(0, -1).forEach(function (c) {
                if (!self.tree.open[c.id]) { self.tree.open[c.id] = true; opened = true; }
            });
            if (opened) self.tree.render();
            else self.tree.highlight(folderId);
            if (self.selectAfterLoad) {
                self.sel = {}; self.sel[self.selectAfterLoad] = true; self.anchor = self.selectAfterLoad;
                self.selectAfterLoad = null;
                self.render();
                var n = self.list.querySelector('[data-key="' + self.anchor + '"]');
                if (n) n.scrollIntoView({ block: 'nearest' });
            }
        }).catch(function (e) {
            self.list.classList.remove('fx-loading');
            fail(e);
            // The folder vanished (deleted, or access removed): fall back to the top.
            if (folderId !== 0) self.load(0, true);
        });
    };
    Explorer.prototype.reload = function () {
        var keep = this.sel, anchor = this.anchor, filter = this.filter, self = this;
        return this.load(this.folderId, true).then(function () {
            self.sel = {};
            Object.keys(keep).forEach(function (k) { if (self.findEntry(k)) self.sel[k] = true; });
            self.anchor = anchor;
            self.filter = filter;
            self.filterInput.value = filter;
            self.render();
            self.tree.refresh();
        });
    };
    Explorer.prototype.onChanged = function (ids) {
        // GH #587: never redraw under an open rename box - the redraw removes the focused
        // box, its blur saves and redraws the same list mid-removal, and the browser throws
        // "Failed to set innerHTML ... moved in a blur event handler" (New folder hit it every
        // time: it calls changed() and opens the box straight after). Refreshed when it closes.
        if (this.renaming) { this.refreshAfterRename = true; return; }
        if (ids.indexOf(this.folderId) >= 0 || ids.length === 0) this.reload();
        else this.tree.refresh();
    };
    Explorer.prototype.goBack = function () { if (this.back.length) { this.fwd.push(this.folderId); this.load(this.back.pop(), true); } };
    Explorer.prototype.goForward = function () { if (this.fwd.length) { this.back.push(this.folderId); this.load(this.fwd.pop(), true); } };
    Explorer.prototype.goUp = function () { if (this.data && this.data.folder) this.load(this.data.folder.parent || 0); };

    Explorer.prototype.renderAddress = function () {
        var self = this, a = this.address;
        a.innerHTML = '';
        var root = h('button', 'fx-crumb', FI.app('documents', 16) + '<span>' + esc(L('app.documents', 'Documents')) + '</span>');
        root.type = 'button';
        root.addEventListener('click', function () { self.load(0); });
        a.appendChild(root);
        (this.data.crumbs || []).forEach(function (c) {
            a.appendChild(h('span', 'fx-crumb-sep', IC.chevron));
            var btn = h('button', 'fx-crumb');
            btn.type = 'button';
            btn.textContent = c.name;
            btn.addEventListener('click', function () { self.load(c.id); });
            self.dropTarget(btn, function () { return c.id; });
            a.appendChild(btn);
        });
        var nav = this.win.body.querySelector('.fx-nav');
        nav.querySelector('[data-act="back"]').disabled = !this.back.length;
        nav.querySelector('[data-act="fwd"]').disabled = !this.fwd.length;
        nav.querySelector('[data-act="up"]').disabled = !this.data.folder;
    };

    /** Every entry in the folder as one list: folders first. */
    Explorer.prototype.entries = function () {
        var d = this.data, out = [];
        if (!d) return out;
        var lvl = d.folder ? d.folder.level : 0;
        d.folders.forEach(function (f) { out.push({ key: 'f:' + f.id, type: 'folder', id: f.id, name: f.name, modified: f.modified, level: f.level, path: f.path, offline: f.offline || null, offline_status: f.offline_status || null }); });
        d.items.forEach(function (i) { out.push({ key: 'i:' + i.id, type: 'item', id: i.id, name: i.name, modified: i.modified, size: i.size, level: lvl, by: i.modified_by, versions: i.versions, offline: i.offline || null, offline_status: i.offline_status || null, thumb: i.thumb || null, sha: i.sha || null }); });
        // Shortcuts: `level` is THIS folder's (it decides rename/delete); the
        // target's own permissions decide what opening it does.
        (d.shortcuts || []).forEach(function (s) {
            out.push({ key: 's:' + s.id, type: 'shortcut', id: s.id, name: s.name, modified: s.modified, level: lvl,
                       target_type: s.target_type, target_id: s.target_id, target_name: s.target_name,
                       target_folder_id: s.target_folder_id, target_level: s.target_level, path: s.path });
        });
        return out;
    };
    Explorer.prototype.findEntry = function (key) {
        var e = this.entries();
        for (var i = 0; i < e.length; i++) if (e[i].key === key) return e[i];
        return null;
    };
    Explorer.prototype.selected = function () {
        var self = this;
        return this.entries().filter(function (e) { return self.sel[e.key]; });
    };

    Explorer.prototype.render = function () {
        // GH #587: never redraw under an open rename box (see onChanged); the data is kept
        // and the list is reloaded when the box closes. The guard is HERE, not only in
        // onChanged: New folder starts a refresh before it opens the box, and that refresh
        // lands after - so the check has to happen when the drawing would.
        if (this.renaming) { this.refreshAfterRename = true; return; }
        var self = this;
        var all = this.entries();
        var f = this.filter;
        var m = f ? nameMatcher(f) : null;
        var shown = m ? all.filter(function (e) { return m(e.name); }) : all;
        var s = this.sort;
        shown.sort(function (a, b) {
            if (a.type !== b.type) return a.type === 'folder' ? -1 : 1;
            var va, vb;
            if (s.key === 'modified') { va = a.modified || ''; vb = b.modified || ''; }
            else if (s.key === 'size') { va = a.size || 0; vb = b.size || 0; }
            else if (s.key === 'type') { va = a.type === 'folder' ? '' : typeName(a.name); vb = b.type === 'folder' ? '' : typeName(b.name); }
            else { return s.dir * a.name.localeCompare(b.name, undefined, { numeric: true, sensitivity: 'base' }); }
            return s.dir * (va < vb ? -1 : va > vb ? 1 : a.name.localeCompare(b.name, undefined, { numeric: true }));
        });
        this.order = shown.map(function (e) { return e.key; });

        var L_ = this.list;
        // Thumbnails is Icons with bigger tiles, so it keeps every Icons rule (selection, drag, focus).
        L_.className = 'fx-list fx-view-' + (this.view === 'thumbs' ? 'icons fx-view-thumbs' : this.view);
        var html = '';
        if (this.view === 'details') {
            /** Returns the up or down sort arrow for a Details column header when that column is the sort. */
            var arrow = function (k) { return s.key === k ? '<span class="fx-sort">' + (s.dir > 0 ? '▲' : '▼') + '</span>' : ''; };
            html += '<div class="fx-dhead">' +
                '<button type="button" data-sort="name">' + esc(L('col.name', 'Name')) + arrow('name') + '</button>' +
                '<button type="button" data-sort="modified">' + esc(L('col.modified', 'Date modified')) + arrow('modified') + '</button>' +
                '<button type="button" data-sort="type">' + esc(L('col.type', 'Type')) + arrow('type') + '</button>' +
                '<button type="button" data-sort="size">' + esc(L('col.size', 'Size')) + arrow('size') + '</button></div>';
        }
        var grid = self.view === 'icons' || self.view === 'thumbs';
        shown.forEach(function (e) {
            var cls = 'fx-item' + (self.sel[e.key] ? ' fx-sel' : '') + (self.isCut(e) ? ' fx-cut' : '');
            var px = self.view === 'thumbs' ? 96 : self.view === 'icons' ? 48 : 18;
            var icon = e.type === 'shortcut' ? shortcutIcon(e.target_type, e.target_name, px)
                     : e.type === 'folder' ? FI.folder(px) : FI.file(e.name, px);
            // GH #424: a picture or PDF shows its thumbnail - 'make' is a picture the server
            // makes on this first request; 'draw' a PDF waiting for a browser (wireThumbs).
            var thumbed = e.type === 'item' && (e.thumb === 'ready' || e.thumb === 'make') && window.FilesThumbs;
            if (thumbed) {
                icon = '<img class="fx-thumb" alt="" loading="lazy" decoding="async" src="' + esc(window.FilesThumbs.url(e.id, e.sha)) + '">' +
                       '<span class="fx-thumb-ic" hidden>' + icon + '</span>';
            }
            // The offline tick sits on the thumbnail too, sized to the picture rather than the icon.
            if (e.offline && e.offline !== 'excluded') icon = offlineIcon(icon, e, px, thumbed);   // left out: no tick
            var tip = e.type === 'shortcut' ? L('sc.tip', 'Shortcut to {path}', { path: e.path }) : (e.path ? e.path : e.name);
            var drag = 'true';
            if (grid) {
                html += '<div class="' + cls + '" data-key="' + e.key + '" draggable="' + drag + '" title="' + esc(tip) + '"' +
                    (e.type === 'item' && e.thumb === 'draw' ? ' data-draw="' + e.id + '"' : '') + '>' +
                    '<div class="fx-ic">' + icon + '</div><div class="fx-name">' + esc(e.name) + '</div></div>';
            } else {
                html += '<div class="' + cls + '" data-key="' + e.key + '" draggable="' + drag + '" title="' + esc(tip) + '">' +
                    '<div class="fx-c fx-c-name"><span class="fx-ic">' + icon + '</span><span class="fx-name">' + esc(e.name) + '</span>' +
                    (e.type === 'item' && e.versions > 1 ? '<span class="fx-ver" title="' + esc(L('ex.versions_n', '{n} versions - right-click for Version history', { n: e.versions })) + '">v' + e.versions + '</span>' : '') + '</div>' +
                    '<div class="fx-c">' + esc(fmtWhen(e.modified)) + '</div>' +
                    '<div class="fx-c">' + esc(e.type === 'folder' ? L('type.folder', 'File folder') : e.type === 'shortcut' ? L('type.shortcut', 'Shortcut') : typeName(e.name)) + '</div>' +
                    '<div class="fx-c fx-c-size">' + esc(e.type === 'item' ? fmtSize(e.size) : '') + '</div></div>';
            }
        });
        L_.innerHTML = html;
        this.wireThumbs();
        L_.querySelectorAll('.fx-dhead [data-sort]').forEach(function (b) {
            b.addEventListener('click', function () {
                var k = b.dataset.sort;
                self.sort = { key: k, dir: self.sort.key === k ? -self.sort.dir : 1 };
                self.render();
            });
        });
        L_.querySelectorAll('.fx-item').forEach(function (n) {
            var e = self.findEntry(n.dataset.key);
            if (e && e.type === 'folder') self.dropTarget(n, function () { return e.id; });
        });

        var empty = !shown.length;
        this.emptyEl.hidden = !empty;
        if (empty) {
            this.emptyEl.textContent = f ? L('ex.no_match', 'Nothing here matches "{q}".', { q: this.filter })
                : (this.data && this.data.folder ? L('ex.empty_folder', 'This folder is empty.')
                : L('ex.empty_root', 'Nothing has been shared with you yet.'));
        }
        this.updateStatus();
        this.updateCommands();
    };

    /**
     * GH #424: a thumbnail that fails to load falls back to the type icon; and for someone who
     * may upload here, PDFs with no thumbnail yet are drawn by this browser as they come on
     * screen (two at a time, each once - the server keeps the result for everybody).
     */
    Explorer.prototype.wireThumbs = function () {
        var self = this, L_ = this.list;
        thumbFallbacks(L_);
        if (this.drawObs) { this.drawObs.disconnect(); this.drawObs = null; }
        var can = this.data && this.data.can && this.data.can.upload;
        var targets = L_.querySelectorAll('[data-draw]');
        if (!can || !targets.length || !window.FilesThumbs || !window.IntersectionObserver) return;
        this.drawObs = new IntersectionObserver(function (seen) {
            seen.forEach(function (s) {
                if (!s.isIntersecting) return;
                var n = s.target, id = +n.dataset.draw;
                self.drawObs.unobserve(n);
                window.FilesThumbs.fromItem(id).then(function () { self.showThumb(id); }).catch(function () { /* keeps its icon */ });
            });
        }, { root: this.pane, rootMargin: '100px' });
        targets.forEach(function (n) { self.drawObs.observe(n); });
    };
    /** Swaps an item's icon for its (new) thumbnail without listing the folder again. */
    Explorer.prototype.showThumb = function (id) {
        var e = this.data && (this.data.items || []).filter(function (x) { return x.id === id; })[0];
        if (!e) return;
        e.thumb = 'ready';
        var n = this.list.querySelector('.fx-item[data-key="i:' + id + '"]');
        var ic = n && n.querySelector('.fx-ic');
        if (!ic) return;
        n.removeAttribute('data-draw');
        var old = ic.querySelector('.fx-thumb-ic') ? ic.querySelector('.fx-thumb-ic').innerHTML : ic.innerHTML;
        ic.innerHTML = '<img class="fx-thumb" alt="" decoding="async" src="' + esc(window.FilesThumbs.url(id, (e.sha || '') + '-' + Date.now())) + '"><span class="fx-thumb-ic" hidden>' + old + '</span>';
        thumbFallbacks(ic);
    };

    Explorer.prototype.updateStatus = function () {
        var all = this.order.length;
        var sel = this.selected();
        this.stCount.textContent = all === 1 ? L('ex.count_one', '1 item') : L('ex.count', '{n} items', { n: all });
        if (sel.length) {
            var bytes = 0, files = 0;
            sel.forEach(function (e) { if (e.type === 'item') { bytes += e.size || 0; files++; } });
            this.stSel.textContent = L('ex.selected', '{n} selected', { n: sel.length }) + (files ? '  ' + fmtSize(bytes) : '');
        } else this.stSel.textContent = '';
    };

    /** What the person may do right now - decides which buttons are live. */
    Explorer.prototype.can = function () {
        var d = this.data || { can: {} };
        var sel = this.selected();
        /** True when something is selected and every selected entry has at least the given access level. */
        var min = function (need) { return sel.length > 0 && sel.every(function (e) { return e.level >= need; }); };
        return {
            upload: !!(d.can.upload),
            newFolder: !!(d.can.upload),
            uploadFiles: !!(d.folder && d.can.upload),
            paste: !!(clip && d.can.upload),
            // Shortcuts cut and copy too - paste places them the way a drag does.
            cut: min(LV.MODIFY),
            copy: min(LV.DOWNLOAD),
            rename: sel.length === 1 && sel[0].level >= LV.MODIFY,
            del: min(LV.MODIFY),
            download: sel.length > 0 && sel.every(function (e) { return e.type === 'item' && e.level >= LV.DOWNLOAD; }),
            perms: sel.length === 1 ? sel[0].type === 'folder' : (sel.length === 0 && !!d.folder),
            shortcutHere: !!(d.folder && d.can.upload),
            props: sel.length === 1 || (sel.length === 0 && !!d.folder)
        };
    };
    Explorer.prototype.updateCommands = function () {
        var c = this.can(), cmd = this.win.body.querySelector('.fx-cmd');
        /** Enables or disables one command-bar button. */
        var set = function (act, on) { var b = cmd.querySelector('[data-act="' + act + '"]'); if (b) b.disabled = !on; };
        set('newfolder', c.newFolder); set('upload', c.uploadFiles); set('cut', c.cut); set('copy', c.copy);
        set('paste', c.paste); set('rename', c.rename); set('delete', c.del); set('download', c.download);
        set('perms', c.perms); set('props', c.props);
        cmd.querySelector('[data-act="view-icons"]').classList.toggle('fx-on', this.view === 'icons');
        cmd.querySelector('[data-act="view-thumbs"]').classList.toggle('fx-on', this.view === 'thumbs');
        cmd.querySelector('[data-act="view-details"]').classList.toggle('fx-on', this.view === 'details');
    };

    Explorer.prototype.isCut = function (e) {
        return !!(clip && clip.mode === 'cut' && clip.entries.some(function (c) { return c.type === e.type && c.id === e.id; }));
    };
    Explorer.prototype.markCut = function () {
        var self = this;
        this.list.querySelectorAll('.fx-item').forEach(function (n) {
            var e = self.findEntry(n.dataset.key);
            n.classList.toggle('fx-cut', !!(e && self.isCut(e)));
        });
        this.updateCommands();
    };

    Explorer.prototype.setView = function (v) {
        this.view = v;
        prefs.view = v;
        api('prefs.php', { view: v }).catch(function () {});
        this.render();
    };

    Explorer.prototype.command = function (act, entry) {
        var self = this, sel = this.selected();
        var d = this.data;
        switch (act) {
            case 'newfolder': return this.newFolder();
            case 'upload': if (d.folder) Uploads.pick(d.folder.id); return;
            case 'cut': return setClip('cut', sel.map(toRef), this.folderId);
            case 'copy': return setClip('copy', sel.map(toRef), this.folderId);
            case 'paste': return paste(entry && entry.type === 'folder' ? entry.id : this.folderId);
            case 'rename': if (sel[0]) this.rename(sel[0]); return;
            case 'delete': return this.remove(sel);
            case 'download': sel.forEach(function (e, i) { if (e.type === 'item') setTimeout(function () { download(e.id); }, i * 400); }); return;
            case 'perms':
                if (sel[0] && sel[0].type === 'folder') openPermissions(sel[0].id);
                else if (d.folder) openPermissions(d.folder.id);
                return;
            case 'props':
                if (sel[0] && sel[0].type === 'shortcut') { if (sel[0].target_type !== 'article') openProperties(sel[0].target_type, sel[0].target_id); }
                else if (sel[0]) openProperties(sel[0].type, sel[0].id);
                else if (d.folder) openProperties('folder', d.folder.id);
                return;
            case 'view-icons': return this.setView('icons');
            case 'view-thumbs': return this.setView('thumbs');
            case 'view-details': return this.setView('details');
        }
    };
    /** Reduces an entry to the type, id and name the clipboard and drag data carry. */
    function toRef(e) { return { type: e.type, id: e.id, name: e.name }; }

    Explorer.prototype.open = function (e, newWindow) {
        if (e.type === 'shortcut') {
            var self = this;
            openShortcutTarget(e, newWindow ? null : function (id) { self.load(id); });
            return;
        }
        if (e.type === 'folder') {
            if (newWindow) new Explorer(e.id);
            else this.load(e.id);
            return;
        }
        viewFile(e.id, 0, this.fileList(this.order));
    };

    /** The files (not folders or shortcuts) among these keys, in that order, as the viewer wants them. */
    Explorer.prototype.fileList = function (keys) {
        var byKey = {};
        this.entries().forEach(function (x) { byKey[x.key] = x; });
        return keys.map(function (k) { return byKey[k]; })
            .filter(function (x) { return x && x.type === 'item'; })
            .map(function (x) { return { id: x.id, name: x.name }; });
    };

    // GH #424: more windows than this at once is a mess, not a comparison.
    var SEPARATE_MAX = 10;
    /**
     * Opens the selected files together. 'viewer' (or more than SEPARATE_MAX files): one
     * viewer window that steps through them. 'windows': one window each, staggered.
     * Folders and shortcuts in the selection are left out - Open on one of those
     * goes somewhere else.
     *
     * @param string how  'viewer' | 'windows' | omitted = the person's own choice in Personalise
     */
    Explorer.prototype.openSelection = function (how) {
        var self = this;
        var keys = this.order.filter(function (k) { return self.sel[k]; });
        var files = this.fileList(keys);
        if (!files.length) { if (keys.length === 1) this.open(this.findEntry(keys[0])); return; }
        if (files.length === 1) { viewFile(files[0].id, 0, this.fileList(this.order)); return; }
        how = how || prefs.multi_open || 'viewer';
        if (how === 'windows' && files.length <= SEPARATE_MAX) {
            // No saved geometry: the window manager staggers each one, so all of them show.
            // One after another, so they stack in the order they were listed.
            files.reduce(function (chain, f) {
                return chain.then(function () {
                    return window.FilesViewer.open(f.id, 0, { onProperties: function (id) { openProperties('item', id); } }).catch(fail);
                });
            }, Promise.resolve());
            return;
        }
        window.FilesViewer.openList(files, 0, { geometry: geoFor('viewer'), onProperties: function (id) { openProperties('item', id); } });
    };

    Explorer.prototype.newFolder = function () {
        var self = this;
        api('folder.php', { action: 'create', parent_id: this.folderId, name: L('ex.new_folder', 'New folder') })
            .then(function (r) {
                self.selectAfterLoad = 'f:' + r.id;
                return self.reload().then(function () {
                    changed([]);
                    var e = self.findEntry('f:' + r.id);
                    if (e) self.rename(e);
                });
            }).catch(fail);
    };

    /** Rename in place, as Explorer does: an edit box over the name. */
    Explorer.prototype.rename = function (e) {
        var self = this;
        var node = this.list.querySelector('[data-key="' + e.key + '"]');
        if (!node) return;
        var nameEl = node.querySelector('.fx-name');
        var input = h('textarea', 'fx-rename');
        input.value = e.name;
        input.rows = 1;
        input.spellcheck = false;
        nameEl.replaceWith(input);
        node.draggable = false;
        input.focus();
        var dot = e.type === 'item' ? e.name.lastIndexOf('.') : -1;
        input.setSelectionRange(0, dot > 0 ? dot : e.name.length);
        var done = false;
        self.renaming = true;   // GH #587: onChanged() waits until the box closes
        /**
         * Ends an in-place rename once: saves the new name through the folder, shortcut or item API when it changed, otherwise just redraws.
         */
        function finish(commit) {
            if (done) return;
            done = true;
            self.renaming = false;
            var refresh = self.refreshAfterRename;   // a change that arrived while the box was open
            self.refreshAfterRename = false;
            var v = input.value.replace(/[\r\n]+/g, ' ').trim();
            if (!commit || !v || v === e.name) {
                if (refresh) self.reload(); else self.render();
                self.pane.focus();
                return;
            }
            api(e.type === 'folder' ? 'folder.php' : e.type === 'shortcut' ? 'shortcut.php' : 'item.php', { action: 'rename', id: e.id, name: v })
                .then(function () { self.reload(); if (e.type === 'folder') changed([]); self.pane.focus(); })
                .catch(function (err) { fail(err); self.render(); });
        }
        input.addEventListener('keydown', function (ev) {
            ev.stopPropagation();
            if (ev.key === 'Enter') { ev.preventDefault(); finish(true); }
            else if (ev.key === 'Escape') { ev.preventDefault(); finish(false); }
        });
        // TRAP: finish on the NEXT tick, never inside the blur. A blur can fire because
        // something else is removing the box (a redraw); redrawing the same list from
        // inside that removal is what threw "...moved in a 'blur' event handler" (GH #587).
        input.addEventListener('blur', function () { setTimeout(function () { finish(true); }, 0); });
        input.addEventListener('pointerdown', function (ev) { ev.stopPropagation(); });
    };

    Explorer.prototype.remove = function (sel) {
        var self = this;
        if (!sel.length) return;
        var msg = sel.length === 1
            ? (sel[0].type === 'shortcut'
                ? L('sc.del_q', 'Delete the shortcut "{name}"? What it points to is not affected.', { name: sel[0].name })
                : sel[0].type === 'folder'
                ? L('ex.del_folder_q', 'Delete the folder "{name}" and everything in it?', { name: sel[0].name })
                : L('ex.del_file_q', 'Delete "{name}"?', { name: sel[0].name }))
            : L('ex.del_many_q', 'Delete these {n} items?', { n: sel.length });
        WM.dialog({
            title: L('ex.delete', 'Delete'), message: msg + '\n\n' + (B.recycleDays > 0
                ? L('ex.del_note_days', 'It goes to the recycle bin, where it can be restored until it is deleted permanently (days kept: {days}).', { days: B.recycleDays })
                : L('ex.del_note', 'It goes to the recycle bin, where it can be restored.')),
            buttons: [{ label: L('btn.delete', 'Delete'), value: true, primary: true }, { label: L('btn.cancel', 'Cancel'), value: false, cancel: true }]
        }).then(function (ok) {
            if (!ok) return;
            var chain = Promise.resolve(), anyFolder = false;
            sel.forEach(function (e) {
                if (e.type === 'folder') anyFolder = true;
                chain = chain.then(function () {
                    return api(e.type === 'folder' ? 'folder.php' : e.type === 'shortcut' ? 'shortcut.php' : 'item.php', { action: 'delete', id: e.id }).catch(fail);
                });
            });
            // Always tell the bus: the Recycle bin window listens too.
            chain.then(function () { self.reload(); changed(anyFolder ? [] : [self.folderId]); });
        });
    };

    // Context menus: on an entry, or on empty space.
    Explorer.prototype.entryMenu = function (ev, e) {
        var self = this, c = this.can(), many = this.selected().length > 1;
        var nFiles = many ? this.selected().filter(function (x) { return x.type === 'item'; }).length : 0;
        if (e.type === 'shortcut') {
            WM.menu(ev.clientX, ev.clientY, [
                { label: L('ex.open', 'Open'), icon: IC.open, action: function () { self.open(e); }, disabled: many },
                { label: L('ex.open_location', 'Open file location'), icon: IC.location, action: function () { shortcutLocation(e); }, disabled: many || e.target_type === 'article' },
                { sep: true },
                { label: L('ex.cut', 'Cut'), icon: IC.cut, shortcut: 'Ctrl+X', action: function () { self.command('cut'); }, disabled: !c.cut },
                { label: L('ex.copy', 'Copy'), icon: IC.copy, shortcut: 'Ctrl+C', action: function () { self.command('copy'); }, disabled: !c.copy },
                { sep: true },
                { label: L('ex.rename', 'Rename'), icon: IC.rename, shortcut: 'F2', action: function () { self.command('rename'); }, disabled: !c.rename },
                { label: L('ex.delete', 'Delete'), icon: IC.del, shortcut: 'Del', action: function () { self.command('delete'); }, disabled: !c.del },
                { sep: true },
                { label: L('ex.properties', 'Properties'), icon: IC.props, action: function () { openProperties(e.target_type, e.target_id); }, disabled: many || e.target_type === 'article' }
            ]);
            return;
        }
        var items = [
            // GH #424: with several selected, Open opens the files among them together.
            { label: L('ex.open', 'Open'), icon: IC.open, action: function () { if (many) self.openSelection(); else self.open(e); }, disabled: many && !nFiles },
            many && nFiles >= 2 && nFiles <= SEPARATE_MAX ? { label: L('ex.open_separately', 'Open separately'), action: function () { self.openSelection('windows'); } } : null,
            e.type === 'folder' ? { label: L('ex.open_new', 'Open in new window'), action: function () { self.open(e, true); }, disabled: many } : null,
            e.type === 'item' ? { label: L('ex.download', 'Download'), icon: IC.download, action: function () { self.command('download'); }, disabled: !c.download } : null,
            // GH #303
            e.type === 'item' ? { label: L('ex.new_version', 'Upload new version'), icon: IC.upload || null, action: function () { Uploads.newVersion(e, self.data.folder.id); }, disabled: many || e.level < LV.UPLOAD } : null,
            e.type === 'item' ? { label: L('ex.version_history', 'Version history'), action: function () { openProperties('item', e.id, true); }, disabled: many } : null,
            // GH #424: fixes a straggler, or redraws one that looks wrong. A PDF needs Upload (its
            // picture comes from this browser); a picture is made by the server.
            e.type === 'item' && thumbKind(e.name) ? { label: L('ex.make_thumbnail', 'Make thumbnail'), action: function () { self.makeThumb(e); },
                disabled: many || (thumbKind(e.name) === 'pdf' && e.level < LV.UPLOAD) } : null,
            { sep: true },
            { label: L('ex.cut', 'Cut'), icon: IC.cut, shortcut: 'Ctrl+X', action: function () { self.command('cut'); }, disabled: !c.cut },
            { label: L('ex.copy', 'Copy'), icon: IC.copy, shortcut: 'Ctrl+C', action: function () { self.command('copy'); }, disabled: !c.copy },
            e.type === 'folder' && clip ? { label: L('ex.paste_into', 'Paste into folder'), icon: IC.paste, action: function () { paste(e.id); }, disabled: e.level < LV.UPLOAD || many } : null,
            shortcutMenu(e.type, e.id, c.shortcutHere, many),
            offlineMenu(self, e, many),
            { sep: true },
            { label: L('ex.rename', 'Rename'), icon: IC.rename, shortcut: 'F2', action: function () { self.command('rename'); }, disabled: !c.rename },
            { label: L('ex.delete', 'Delete'), icon: IC.del, shortcut: 'Del', action: function () { self.command('delete'); }, disabled: !c.del },
            { sep: true },
            e.type === 'folder' ? { label: L('ex.permissions', 'Permissions'), icon: IC.perms, action: function () { openPermissions(e.id); }, disabled: many } : null,
            { label: L('ex.properties', 'Properties'), icon: IC.props, action: function () { openProperties(e.type, e.id); }, disabled: many }
        ];
        // offlineMenu() gives a list (one item per action that fits the selection): spread it in.
        WM.menu(ev.clientX, ev.clientY, items.reduce(function (all, x) { return all.concat(Array.isArray(x) ? x : [x]); }, []));
    };
    /** Make thumbnail: the server remakes a picture; a PDF is drawn here and sent. */
    Explorer.prototype.makeThumb = function (e) {
        var self = this;
        api('thumbnail.php', { action: 'make', item: e.id }).then(function (r) {
            if (r.draw) return window.FilesThumbs.fromItem(e.id, true).then(function () { return 'ready'; });
            return r.status;
        }).then(function (status) {
            if (status === 'ready') { self.showThumb(e.id); return; }
            alert(L('thumb.cannot', 'This file cannot have a thumbnail ({why}).', { why: L('thumb.why_' + status, status) }));
        }).catch(function (err) { alert(err.message); });
    };

    Explorer.prototype.paneMenu = function (ev) {
        var self = this, c = this.can(), d = this.data;
        /** Returns a menu action that sorts by a column, flipping the direction when it is already the sort. */
        var sortBy = function (k) { return function () { self.sort = { key: k, dir: self.sort.key === k ? -self.sort.dir : 1 }; self.render(); }; };
        WM.menu(ev.clientX, ev.clientY, [
            { label: L('ex.view', 'View'), sub: [
                { label: L('ex.view_icons', 'Icons'), checked: this.view === 'icons', action: function () { self.setView('icons'); } },
                { label: L('ex.view_thumbs', 'Thumbnails'), checked: this.view === 'thumbs', action: function () { self.setView('thumbs'); } },
                { label: L('ex.view_details', 'Details'), checked: this.view === 'details', action: function () { self.setView('details'); } }
            ] },
            { label: L('ex.sort_by', 'Sort by'), sub: [
                { label: L('col.name', 'Name'), checked: this.sort.key === 'name', action: sortBy('name') },
                { label: L('col.modified', 'Date modified'), checked: this.sort.key === 'modified', action: sortBy('modified') },
                { label: L('col.type', 'Type'), checked: this.sort.key === 'type', action: sortBy('type') },
                { label: L('col.size', 'Size'), checked: this.sort.key === 'size', action: sortBy('size') }
            ] },
            { label: L('ex.refresh', 'Refresh'), icon: IC.refresh, shortcut: 'F5', action: function () { self.reload(); } },
            { sep: true },
            { label: L('ex.paste', 'Paste'), icon: IC.paste, shortcut: 'Ctrl+V', action: function () { self.command('paste'); }, disabled: !c.paste },
            { sep: true },
            { label: L('ex.new_folder', 'New folder'), icon: IC.newFolder, action: function () { self.newFolder(); }, disabled: !c.newFolder },
            { label: L('ex.upload_files', 'Upload files'), icon: IC.upload, action: function () { self.command('upload'); }, disabled: !c.uploadFiles },
            B.caps.knowledge ? { label: L('sc.article', 'Shortcut to article...'), icon: IC.shortcut, action: function () { pickArticle('folder', d.folder.id); }, disabled: !c.shortcutHere } : null,
            d && d.folder ? { sep: true } : null,
            d && d.folder ? { label: L('ex.permissions', 'Permissions'), icon: IC.perms, action: function () { openPermissions(d.folder.id); } } : null,
            d && d.folder ? { label: L('ex.properties', 'Properties'), icon: IC.props, action: function () { openProperties('folder', d.folder.id); } } : null
        ]);
    };

    // Mouse, keyboard, drag and drop on the right-hand pane.
    Explorer.prototype.bindPane = function () {
        var self = this, pane = this.pane;

        pane.addEventListener('click', function (ev) {
            var n = ev.target.closest('.fx-item');
            if (ev.target.closest('.fx-rename')) return;
            if (!n) { if (!self.marqueeMoved) { self.sel = {}; self.paint(); } return; }
            var k = n.dataset.key;
            if (ev.shiftKey && self.anchor) {
                var a = self.order.indexOf(self.anchor), b = self.order.indexOf(k);
                if (!ev.ctrlKey && !ev.metaKey) self.sel = {};
                self.order.slice(Math.min(a, b), Math.max(a, b) + 1).forEach(function (x) { self.sel[x] = true; });
            } else if (ev.ctrlKey || ev.metaKey) {
                if (self.sel[k]) delete self.sel[k]; else self.sel[k] = true;
                self.anchor = k;
            } else {
                // A second click on an already-selected lone item renames it, after a pause - as Explorer does.
                var wasOnly = self.sel[k] && Object.keys(self.sel).length === 1;
                self.sel = {}; self.sel[k] = true; self.anchor = k;
                if (wasOnly && ev.target.closest('.fx-name')) {
                    clearTimeout(self.renameTimer);
                    self.renameTimer = setTimeout(function () { var e = self.findEntry(k); if (e && e.level >= LV.MODIFY) self.rename(e); }, 600);
                }
            }
            self.paint();
        });
        pane.addEventListener('dblclick', function (ev) {
            clearTimeout(self.renameTimer);
            var n = ev.target.closest('.fx-item');
            if (!n || ev.target.closest('.fx-rename')) return;
            var e = self.findEntry(n.dataset.key);
            if (e) self.open(e);
        });
        pane.addEventListener('contextmenu', function (ev) {
            ev.preventDefault();
            var n = ev.target.closest('.fx-item');
            if (!n) { self.sel = {}; self.paint(); self.paneMenu(ev); return; }
            var k = n.dataset.key;
            if (!self.sel[k]) { self.sel = {}; self.sel[k] = true; self.anchor = k; self.paint(); }
            self.entryMenu(ev, self.findEntry(k));
        });
        pane.addEventListener('keydown', function (ev) {
            if (ev.target.closest('.fx-rename')) return;
            var ctrl = ev.ctrlKey || ev.metaKey, sel = self.selected();
            if (ctrl && ev.key.toLowerCase() === 'a') { ev.preventDefault(); self.order.forEach(function (k) { self.sel[k] = true; }); self.paint(); }
            else if (ctrl && ev.key.toLowerCase() === 'c') { if (self.can().copy) self.command('copy'); }
            else if (ctrl && ev.key.toLowerCase() === 'x') { if (self.can().cut) self.command('cut'); }
            else if (ctrl && ev.key.toLowerCase() === 'v') { if (self.can().paste) self.command('paste'); }
            else if (ctrl && ev.key.toLowerCase() === 'f') { ev.preventDefault(); self.filterInput.focus(); }
            else if (ev.key === 'Delete') { if (self.can().del) self.command('delete'); }
            else if (ev.key === 'F2') { ev.preventDefault(); if (self.can().rename) self.command('rename'); }
            else if (ev.key === 'F5') { ev.preventDefault(); self.reload(); }
            else if (ev.key === 'Enter') { if (sel.length === 1) self.open(sel[0]); else if (sel.length > 1) self.openSelection(); }
            else if (ev.key === 'Backspace' || (ev.altKey && ev.key === 'ArrowLeft')) { ev.preventDefault(); self.goBack(); }
            else if (ev.altKey && ev.key === 'ArrowRight') { ev.preventDefault(); self.goForward(); }
            else if (ev.altKey && ev.key === 'ArrowUp') { ev.preventDefault(); self.goUp(); }
            else if (['ArrowDown', 'ArrowUp', 'ArrowLeft', 'ArrowRight', 'Home', 'End'].indexOf(ev.key) >= 0) {
                ev.preventDefault();
                self.moveCursor(ev.key, ev.shiftKey);
            }
        });

        // Rubber-band selection, starting on empty space.
        pane.addEventListener('pointerdown', function (ev) {
            self.marqueeMoved = false;
            if (ev.button !== 0 || ev.target.closest('.fx-item') || ev.target.closest('.fx-dhead')) return;
            var pr = pane.getBoundingClientRect();
            var sx = ev.clientX - pr.left + pane.scrollLeft, sy = ev.clientY - pr.top + pane.scrollTop;
            var base = (ev.ctrlKey || ev.metaKey) ? Object.assign({}, self.sel) : {};
            var m = self.marquee;
            pane.setPointerCapture(ev.pointerId);
            /**
             * Draws the rubber-band rectangle as the pointer moves and selects every entry it touches (after 5px, so a click stays a click).
             */
            function move(e) {
                var x = e.clientX - pr.left + pane.scrollLeft, y = e.clientY - pr.top + pane.scrollTop;
                if (!self.marqueeMoved && Math.abs(x - sx) + Math.abs(y - sy) < 5) return;
                self.marqueeMoved = true;
                var r = { l: Math.min(sx, x), t: Math.min(sy, y), r: Math.max(sx, x), b: Math.max(sy, y) };
                m.hidden = false;
                m.style.left = r.l + 'px'; m.style.top = r.t + 'px';
                m.style.width = (r.r - r.l) + 'px'; m.style.height = (r.b - r.t) + 'px';
                self.sel = Object.assign({}, base);
                self.list.querySelectorAll('.fx-item').forEach(function (n) {
                    var nr = n.getBoundingClientRect();
                    var nl = nr.left - pr.left + pane.scrollLeft, nt = nr.top - pr.top + pane.scrollTop;
                    if (nl < r.r && nl + nr.width > r.l && nt < r.b && nt + nr.height > r.t) self.sel[n.dataset.key] = true;
                });
                self.paint();
            }
            /** Ends the rubber-band selection: unhooks the handlers and hides the rectangle. */
            function up() {
                pane.removeEventListener('pointermove', move);
                pane.removeEventListener('pointerup', up);
                m.hidden = true;
                setTimeout(function () { self.marqueeMoved = false; }, 0);
            }
            pane.addEventListener('pointermove', move);
            pane.addEventListener('pointerup', up);
        });

        // Drag out: entries to another folder, window, or the tree.
        pane.addEventListener('dragstart', function (ev) {
            var n = ev.target.closest('.fx-item');
            if (!n) return;
            var k = n.dataset.key;
            if (!self.sel[k]) { self.sel = {}; self.sel[k] = true; self.paint(); }
            var sel = self.selected();
            // 'all': copy and move between folders, and 'link' for the desktop,
            // where a dropped file or folder becomes a shortcut.
            ev.dataTransfer.effectAllowed = 'all';
            ev.dataTransfer.setData('application/x-freeitsm-files', JSON.stringify({ from: self.folderId, entries: sel.map(toRef) }));
            dragging = { from: self.folderId, entries: sel };
        });
        pane.addEventListener('dragend', function () { dragging = null; });
        this.dropTarget(pane, function () { return self.folderId; }, true);
    };

    /**
     * Make an element accept drops: files from the computer (upload) or entries
     * from any Explorer (move; Ctrl = copy). getFolder() says which folder.
     */
    Explorer.prototype.dropTarget = function (node, getFolder, isPane) {
        var self = this;
        /**
         * Says what is being dragged: 'entries' from an Explorer or the desktop, 'files' from the computer, or null.
         */
        function kind(ev) {
            var t = ev.dataTransfer && ev.dataTransfer.types ? Array.prototype.slice.call(ev.dataTransfer.types) : [];
            if (t.indexOf('application/x-freeitsm-files') >= 0) return 'entries';
            if (t.indexOf('Files') >= 0) return 'files';
            return null;
        }
        node.addEventListener('dragover', function (ev) {
            var k = kind(ev), target = getFolder();
            if (!k) return;
            if (isPane && ev.target.closest('.fx-item[data-key^="f:"]')) return;   // the folder under the pointer handles it
            if (k === 'entries' && dragging && dragging.entries.some(function (e) { return e.type === 'folder' && e.id === target; })) return;
            if (k === 'files' && !target) return;
            ev.preventDefault();
            ev.stopPropagation();
            ev.dataTransfer.dropEffect = (k === 'files' || ev.ctrlKey) ? 'copy' : 'move';
            node.classList.add('fx-drop');
        });
        node.addEventListener('dragleave', function (ev) { if (!node.contains(ev.relatedTarget)) node.classList.remove('fx-drop'); });
        node.addEventListener('drop', function (ev) {
            var k = kind(ev), target = getFolder();
            node.classList.remove('fx-drop');
            if (!k) return;
            if (isPane && ev.target.closest('.fx-item[data-key^="f:"]')) return;
            ev.preventDefault();
            ev.stopPropagation();
            if (k === 'files') {
                Uploads.add(Array.prototype.slice.call(ev.dataTransfer.files), target);
                return;
            }
            var payload;
            try { payload = JSON.parse(ev.dataTransfer.getData('application/x-freeitsm-files')); } catch (e) { return; }
            if (!payload || (payload.from === target && !ev.ctrlKey)) return;
            dropEntries(payload, target, ev.ctrlKey);
        });
    };

    /**
     * Entries dropped on a folder (target; 0 = the top level). Files and folders
     * move or copy through transfer.php; shortcuts - from a folder or from the
     * desktop - through shortcut.php 'place'. The server checks every one.
     */
    function dropEntries(payload, target, copy) {
        var sc = payload.entries.filter(function (e) { return e.type === 'shortcut'; });
        var rest = payload.entries.filter(function (e) { return e.type !== 'shortcut'; });
        var jobs = [];
        if (rest.length) jobs.push(transfer(copy ? 'copy' : 'move', rest.map(function (e) { return { type: e.type, id: e.id }; }), payload.from, target));
        if (sc.length && !target) {
            WM.notify(L('sc.not_top', 'Shortcuts go inside a folder or on the desktop.'), 'error');
        } else {
            sc.forEach(function (s) { jobs.push(api('shortcut.php', { action: 'place', id: s.id, to: target, copy: !!copy }).catch(fail)); });
        }
        return Promise.all(jobs).then(function () {
            if (sc.length) {
                changed([target, payload.from === 'desktop' ? -1 : payload.from]);
                if (payload.from === 'desktop') loadDesktopShortcuts();
            }
        });
    }

    /**
     * Entries dropped on the desktop. Nothing is STORED on the desktop, so a
     * file or folder dropped there becomes a desktop shortcut to it (Windows'
     * "Create shortcuts here"); a shortcut dragged from a folder moves to the
     * desktop - or, with Ctrl, is copied there and stays in the folder too.
     */
    function dropOnDesktop(payload, copy) {
        var jobs = [];
        payload.entries.forEach(function (e) {
            if (e.type === 'shortcut') {
                jobs.push(api('shortcut.php', { action: 'place', id: e.id, to: 'desktop', copy: !!copy }).catch(fail));
            } else {
                jobs.push(api('shortcut.php', { action: 'create', target_type: e.type === 'folder' ? 'folder' : 'item', target_id: e.id, where: 'desktop' }).catch(fail));
            }
        });
        return Promise.all(jobs).then(function () {
            loadDesktopShortcuts();
            if (payload.entries.some(function (e) { return e.type === 'shortcut'; }) && !copy) changed([payload.from]);
        });
    }

    Explorer.prototype.moveCursor = function (key, extend) {
        if (!this.order.length) return;
        var i = this.order.indexOf(this.anchor);
        var cols = 1;
        var gridView = this.view === 'icons' || this.view === 'thumbs';
        if (gridView) {
            var first = this.list.querySelector('.fx-item');
            if (first) cols = Math.max(1, Math.floor(this.list.clientWidth / first.offsetWidth));
        }
        var step = { ArrowDown: cols, ArrowUp: -cols, ArrowRight: gridView ? 1 : 0, ArrowLeft: gridView ? -1 : 0 }[key];
        var j = key === 'Home' ? 0 : key === 'End' ? this.order.length - 1 : (i < 0 ? 0 : Math.max(0, Math.min(this.order.length - 1, i + step)));
        var k = this.order[j];
        if (!extend) this.sel = {};
        this.sel[k] = true;
        this.anchor = k;
        this.paint();
        var n = this.list.querySelector('[data-key="' + k + '"]');
        if (n) n.scrollIntoView({ block: 'nearest' });
    };

    /** Repaint selection without rebuilding the list. */
    Explorer.prototype.paint = function () {
        var self = this;
        this.list.querySelectorAll('.fx-item').forEach(function (n) { n.classList.toggle('fx-sel', !!self.sel[n.dataset.key]); });
        this.updateStatus();
        this.updateCommands();
    };

    Explorer.prototype.bindSplit = function (bar) {
        var self = this;
        bar.addEventListener('pointerdown', function (ev) {
            ev.preventDefault();
            bar.setPointerCapture(ev.pointerId);
            var x0 = ev.clientX, w0 = self.treeEl.offsetWidth;
            /** Resizes the folder tree as the splitter is dragged, between 120px and 480px. */
            function move(e) { self.treeEl.style.width = Math.max(120, Math.min(480, w0 + e.clientX - x0)) + 'px'; }
            /** Stops the splitter drag by unhooking its pointer handlers. */
            function up() { bar.removeEventListener('pointermove', move); bar.removeEventListener('pointerup', up); }
            bar.addEventListener('pointermove', move);
            bar.addEventListener('pointerup', up);
        });
    };

    var dragging = null;

    // ── The left-hand folder tree ──────────────────────────────────────────
    function Tree(ex) {
        this.ex = ex;
        this.el = ex.treeEl;
        this.open = { 0: true };     // expanded folder ids
        this.render();
    }
    Tree.prototype.render = function () {
        var self = this;
        this.el.innerHTML = '';
        var root = this.node({ id: 0, name: L('app.documents', 'Documents'), has_children: true }, 0, true);
        this.el.appendChild(root);
        this.fill(0, root.querySelector('.fx-tkids'), 1);
    };
    Tree.prototype.node = function (f, depth, isRoot) {
        var self = this;
        var wrap = h('div', 'fx-tnode');
        var row = h('div', 'fx-trow');
        row.dataset.id = f.id;
        row.style.paddingLeft = (6 + depth * 14) + 'px';
        row.setAttribute('role', 'treeitem');
        row.innerHTML = '<span class="fx-ttog">' + (f.has_children ? IC.chevron : '') + '</span>' +
            '<span class="fx-tic">' + (isRoot ? FI.app('documents', 16) : FI.folder(16)) + '</span><span class="fx-tname"></span>';
        row.querySelector('.fx-tname').textContent = f.name;
        if (f.path) row.title = f.path;
        var kids = h('div', 'fx-tkids');
        if (this.open[f.id]) row.classList.add('fx-open');
        row.querySelector('.fx-ttog').addEventListener('click', function (ev) {
            ev.stopPropagation();
            if (self.open[f.id]) { delete self.open[f.id]; row.classList.remove('fx-open'); kids.innerHTML = ''; }
            else { self.open[f.id] = true; row.classList.add('fx-open'); self.fill(f.id, kids, depth + 1); }
        });
        row.addEventListener('click', function () { self.ex.load(f.id); });
        row.addEventListener('contextmenu', function (ev) {
            ev.preventDefault();
            if (!f.id) return;
            WM.menu(ev.clientX, ev.clientY, [
                { label: L('ex.open', 'Open'), icon: IC.open, action: function () { self.ex.load(f.id); } },
                { label: L('ex.open_new', 'Open in new window'), action: function () { new Explorer(f.id); } },
                { sep: true },
                clip ? { label: L('ex.paste_into', 'Paste into folder'), icon: IC.paste, action: function () { paste(f.id); }, disabled: (f.level || 0) < LV.UPLOAD } : null,
                shortcutMenu('folder', f.id, true, false),
                { label: L('ex.permissions', 'Permissions'), icon: IC.perms, action: function () { openPermissions(f.id); } },
                { label: L('ex.properties', 'Properties'), icon: IC.props, action: function () { openProperties('folder', f.id); } }
            ]);
        });
        this.ex.dropTarget(row, function () { return f.id; });
        wrap.appendChild(row);
        wrap.appendChild(kids);
        return wrap;
    };
    Tree.prototype.fill = function (id, container, depth) {
        var self = this;
        return api('list.php?tree=1&folder=' + id).then(function (r) {
            container.innerHTML = '';
            r.folders.forEach(function (f) {
                var n = self.node(f, depth);
                container.appendChild(n);
                if (self.open[f.id]) self.fill(f.id, n.querySelector('.fx-tkids'), depth + 1);
            });
            self.highlight(self.ex.folderId);
        }).catch(function () { container.innerHTML = ''; });
    };
    Tree.prototype.refresh = function () { this.render(); };
    Tree.prototype.highlight = function (id) {
        this.el.querySelectorAll('.fx-trow').forEach(function (r) { r.classList.toggle('fx-tcur', +r.dataset.id === id); });
    };

    // ════════════════════════════════════════════════════════════════════════
    //  UPLOADS - chunked, two at a time, with a Transfers window
    // ════════════════════════════════════════════════════════════════════════
    var Uploads = (function () {
        var queue = [], running = 0, MAX_PARALLEL = 2, seqId = 0;
        var win = null, listEl = null;
        var tray = document.getElementById('fdTrayTransfers');
        var input = document.getElementById('fdFileInput');
        var pickFolder = 0;
        var conflictAll = null;   // a "do this for all" answer for the current batch

        input.addEventListener('change', function () {
            add(Array.prototype.slice.call(input.files), pickFolder);
            input.value = '';
        });
        tray.addEventListener('click', openWindow);
        window.addEventListener('beforeunload', function (ev) {
            if (queue.some(function (u) { return u.status === 'queued' || u.status === 'uploading'; })) { ev.preventDefault(); ev.returnValue = ''; }
        });

        /** Opens the computer's file picker to upload into a folder. */
        function pick(folderId) { pickFolder = folderId; input.click(); }

        /**
         * Queues files for upload into a folder (refusing any over the size limit or with no folder), opens Transfers and starts the queue.
         */
        function add(files, folderId, opts) {
            if (!folderId) { WM.notify(L('up.need_folder', 'Open a folder first - files go inside folders.'), 'error'); return; }
            conflictAll = null;
            opts = opts || {};
            files.forEach(function (f) {
                if (f.size > B.maxUpload) {
                    WM.notify(L('up.too_big', '"{name}" is larger than the {max} limit.', { name: f.name, max: fmtSize(B.maxUpload) }), 'error');
                    return;
                }
                // opts.itemId: Upload new version of that file (GH #303), with opts.note.
                queue.push({ id: ++seqId, file: f, folder: folderId, name: opts.itemName || f.name, size: f.size, sent: 0, status: 'queued', error: '', itemId: opts.itemId || 0, note: opts.note || '' });
            });
            openWindow(true);
            pump();
        }

        /** Starts queued uploads until two are running; each one finishing calls it again for the next. */
        function pump() {
            while (running < MAX_PARALLEL) {
                var next = queue.filter(function (u) { return u.status === 'queued'; })[0];
                if (!next) break;
                running++;
                next.status = 'uploading';
                run(next).then(function () {}, function () {}).then(function () { running--; paint(); pump(); });
            }
            paint();
        }

        /**
         * Asks whether to replace, keep both or skip when the folder already has a file of that name, and remembers a "do this for all" answer for the rest of the batch.
         *
         * @return Promise  'version', 'rename' or 'skip'
         */
        function askConflict(u, name, offer) {
            if (conflictAll) return Promise.resolve(conflictAll);
            var more = queue.filter(function (x) { return x.status === 'queued'; }).length > 0;
            // GH #303: the choices Files -> Settings -> Versions offers, and which is highlighted.
            var choices = (offer && offer.choices) || ['version', 'rename', 'skip'];
            var dflt = (offer && offer.default) || 'version';
            var LABEL = { version: L('up.new_version', 'New version'), rename: L('up.keep_both', 'Keep both'), overwrite: L('up.overwrite', 'Overwrite'), skip: L('up.skip', 'Skip') };
            var says = choices.filter(function (c) { return c !== 'skip'; }).map(function (c) { return L('up.explain_' + c, ''); }).filter(Boolean).join(' ');
            var buttons = choices.map(function (c) { return { label: LABEL[c], value: c, primary: c === dflt, cancel: c === 'skip' }; });
            if (choices.indexOf('skip') < 0) buttons.push({ label: L('btn.cancel', 'Cancel'), value: 'skip', cancel: true });
            return WM.dialog({
                title: L('up.conflict_title_v', 'A file with this name is already here'),
                message: L('up.conflict_msg', 'This folder already has a file called "{name}".', { name: name }) + (says ? '\n\n' + says : ''),
                check: more ? L('up.do_for_all', 'Do this for every clash in this upload') : null,
                buttons: buttons
            }).then(function (r) {
                var v = r && typeof r === 'object' ? r.button : r;
                if (r && r.checked) conflictAll = v;
                return v || 'skip';
            });
        }

        /**
         * Uploads one file: starts it with upload.php (asking about a name clash first), sends the chunks, finishes it and refreshes the folder.
         *
         * On failure the upload is marked as an error and the server's half-finished upload is cancelled.
         */
        function run(u, onConflict) {
            return api('upload.php?action=start', { folder_id: u.folder, name: u.name, size: u.size, on_conflict: onConflict || 'ask', item_id: u.itemId || 0, note: u.note || '' })
                .then(function (r) {
                    if (r.conflict) {
                        return askConflict(u, r.name, r).then(function (choice) {
                            if (choice === 'skip') { u.status = 'skipped'; return; }
                            return run(u, choice);
                        });
                    }
                    u.token = r.token;
                    u.name = r.name;
                    return sendChunks(u, r.chunk).then(function () {
                        return api('upload.php?action=finish', { token: u.token });
                    }).then(function (fin) {
                        u.status = 'done';
                        u.versionNo = fin.version_no;
                        changed([u.folder]);
                        // GH #424: a PDF's first page is drawn from the file on THIS computer -
                        // nothing downloaded - and kept for everybody. Never holds the upload up.
                        if (window.FilesThumbs && fin.item_id && thumbKind(u.name) === 'pdf') {
                            window.FilesThumbs.fromFile(fin.item_id, u.file).then(function (ok) { if (ok) changed([u.folder]); });
                        }
                    });
                })
                .catch(function (e) {
                    if (u.status === 'cancelled') return;
                    u.status = 'error';
                    u.error = e.message;
                    if (u.token) api('upload.php?action=cancel', { token: u.token }).catch(function () {});
                });
        }

        /**
         * Sends the file to upload.php in chunks of the size the server asked for, one after another, updating progress as it goes.
         */
        function sendChunks(u, chunk) {
            return new Promise(function (resolve, reject) {
                /**
                 * Sends the chunk starting at offset, then carries on from what the server says it has received.
                 */
                function next(offset) {
                    if (u.status === 'cancelled') { reject(new Error('cancelled')); return; }
                    if (offset >= u.size) { resolve(); return; }
                    var end = Math.min(u.size, offset + chunk);
                    var xhr = u.xhr = new XMLHttpRequest();
                    xhr.open('POST', B.api + 'upload.php?action=chunk&token=' + u.token + '&offset=' + offset);
                    xhr.setRequestHeader('Content-Type', 'application/octet-stream');
                    xhr.upload.onprogress = function (e) { u.sent = offset + (e.loaded || 0); paintOne(u); };
                    /**
                     * Checks the server's reply to a chunk and moves on, or fails with the server's error or a description of a non-JSON reply.
                     */
                    xhr.onload = function () {
                        var j = null;
                        try { j = JSON.parse(xhr.responseText); } catch (e) { /* not JSON */ }
                        if (!j || !j.success) { reject(new Error((j && j.error) || badReply(xhr.status, xhr.responseText))); return; }
                        u.sent = j.received;
                        paintOne(u);
                        next(j.received);
                    };
                    /** Fails the upload when the connection drops. */
                    xhr.onerror = function () { reject(new Error(L('up.network', 'The connection dropped.'))); };
                    xhr.send(u.file.slice(offset, end));
                }
                next(0);
            });
        }

        /**
         * Cancels a waiting or running upload, aborting the request and telling the server to throw away what it has.
         */
        function cancel(u) {
            if (u.status === 'queued') { u.status = 'cancelled'; paint(); return; }
            if (u.status !== 'uploading') return;
            u.status = 'cancelled';
            if (u.xhr) try { u.xhr.abort(); } catch (e) { /* gone */ }
            if (u.token) api('upload.php?action=cancel', { token: u.token }).catch(function () {});
            paint();
        }

        /** Opens the Transfers window, or brings it forward when it is already open (unless quiet). */
        function openWindow(quiet) {
            if (win && !win.closed) { if (!quiet) { win.restore(); win.focus(); } return; }
            win = WM.open({ kind: 'transfers', title: L('app.transfers', 'Transfers'), icon: FI.app('transfers', 16),
                width: 460, height: 320, geometry: geoFor('transfers'), single: true,
                /** Forgets the Transfers window when it closes. */
                onClose: function () { win = null; } });
            win.body.classList.add('fd-transfers');
            win.body.innerHTML = '<div class="fd-tr-head"><button type="button" class="fd-btn fd-tr-clear">' + esc(L('up.clear', 'Clear')) + '</button></div><div class="fd-tr-list"></div>';
            listEl = win.body.querySelector('.fd-tr-list');
            win.body.querySelector('.fd-tr-clear').addEventListener('click', function () {
                queue = queue.filter(function (u) { return u.status === 'queued' || u.status === 'uploading'; });
                paint();
            });
            paint();
        }

        /**
         * Returns the status line for one upload: waiting, progress, uploaded (with its version), skipped, cancelled or the error.
         */
        function statusText(u) {
            switch (u.status) {
                case 'queued': return L('up.waiting', 'Waiting');
                case 'uploading': return fmtSize(u.sent) + ' / ' + fmtSize(u.size);
                case 'done': return u.versionNo > 1 ? L('up.done_version', 'Uploaded as version {n}', { n: u.versionNo }) : L('up.done', 'Uploaded');
                case 'skipped': return L('up.skipped', 'Skipped');
                case 'cancelled': return L('up.cancelled', 'Cancelled');
                case 'error': return u.error;
            }
            return '';
        }
        /** Returns how far one upload has got, as a whole percentage. */
        function pct(u) { return u.size ? Math.round(100 * u.sent / u.size) : (u.status === 'done' ? 100 : 0); }

        /** Updates one upload's progress bar and status in the Transfers window, and the taskbar tray. */
        function paintOne(u) {
            var row = listEl && listEl.querySelector('[data-up="' + u.id + '"]');
            if (!row) return;
            row.querySelector('.fd-tr-bar i').style.width = (u.status === 'done' ? 100 : pct(u)) + '%';
            row.querySelector('.fd-tr-st').textContent = statusText(u);
            paintTray();
        }
        /**
         * Redraws the whole Transfers list (with Cancel and "Get help with this" buttons where they apply) and the taskbar tray.
         */
        function paint() {
            paintTray();
            if (!listEl || !win || win.closed) return;
            if (!queue.length) { listEl.innerHTML = '<div class="fd-tr-empty">' + esc(L('up.none', 'No transfers.')) + '</div>'; return; }
            listEl.innerHTML = '';
            queue.forEach(function (u) {
                var row = h('div', 'fd-tr-row fd-tr-' + u.status);
                row.dataset.up = u.id;
                row.innerHTML = '<div class="fd-tr-ic">' + FI.file(u.name, 24) + '</div><div class="fd-tr-mid"><div class="fd-tr-name"></div>' +
                    '<div class="fd-tr-bar"><i></i></div><div class="fd-tr-st"></div>' +
                    (u.status === 'error' ? '<button type="button" class="fd-tr-help">' + esc(L('up.get_help', 'Get help with this')) + '</button>' : '') + '</div>' +
                    ((u.status === 'queued' || u.status === 'uploading') ? '<button type="button" class="fd-tr-x" title="' + esc(L('btn.cancel', 'Cancel')) + '">&times;</button>' : '');
                row.querySelector('.fd-tr-name').textContent = u.name;
                var x = row.querySelector('.fd-tr-x');
                if (x) x.addEventListener('click', function () { cancel(u); });
                var hb = row.querySelector('.fd-tr-help');
                if (hb) hb.addEventListener('click', function () { openHelp('upload_errors'); });
                listEl.appendChild(row);
                paintOne(u);
            });
        }
        /**
         * Shows the taskbar upload indicator with the count and overall progress of active uploads, or hides it when none are running.
         */
        function paintTray() {
            var active = queue.filter(function (u) { return u.status === 'queued' || u.status === 'uploading'; });
            if (!active.length) { tray.hidden = true; return; }
            var total = 0, sent = 0;
            active.forEach(function (u) { total += u.size; sent += u.sent; });
            tray.hidden = false;
            tray.innerHTML = IC.upload + '<span>' + active.length + '</span><i style="width:' + (total ? Math.round(100 * sent / total) : 0) + '%"></i>';
            tray.title = L('up.tray', '{n} uploading', { n: active.length });
        }

        /**
         * Upload new version (GH #303): pick one file from the computer, ask for an optional
         * note, and upload it as the given file's next version - whatever it is called.
         */
        function newVersion(item, folderId) {
            var pickOne = document.createElement('input');
            pickOne.type = 'file';
            pickOne.addEventListener('change', function () {
                var f = pickOne.files && pickOne.files[0];
                if (!f) return;
                WM.dialog({
                    title: L('up.new_version_title', 'New version of {name}', { name: item.name }),
                    message: L('up.new_version_note', 'What changed? (optional - shown in the version history)'),
                    input: { value: '' },
                    buttons: [{ label: L('btn.upload', 'Upload'), value: true, primary: true }, { label: L('btn.cancel', 'Cancel'), value: false, cancel: true }]
                }).then(function (r) {
                    if (!r || !r.button) return;
                    add([f], folderId, { itemId: item.id, itemName: item.name, note: r.value || '' });
                });
            });
            pickOne.click();
        }

        return { pick: pick, add: add, open: openWindow, newVersion: newVersion };
    })();

    // ════════════════════════════════════════════════════════════════════════
    //  PERMISSIONS
    // ════════════════════════════════════════════════════════════════════════
    function openPermissions(folderId) {
        var w = WM.open({ kind: 'perms', key: 'p' + folderId, single: true, title: L('perm.title', 'Permissions'),
            icon: FI.app('permissions', 16), width: 620, height: 520, geometry: geoFor('perms') });
        if (w.loaded) return;
        w.loaded = true;
        var state = null;
        w.body.classList.add('fd-perm');
        w.body.innerHTML = '<div class="fd-pad">' + esc(L('loading', 'Loading...')) + '</div>';

        /**
         * Fetches the folder's permissions, keeps its own (not inherited) entries as the editable list, and draws the window.
         */
        function load() {
            return api('permissions.php?folder=' + folderId).then(function (r) {
                state = r;
                state.own = r.entries.filter(function (e) { return !e.inherited; }).map(function (e) {
                    return { principal_type: e.principal_type, principal_id: e.principal_id, name: e.name, level: e.level };
                });
                w.setTitle(L('perm.title_for', 'Permissions - {name}', { name: r.folder.name }));
                render();
            }).catch(function (e) { fail(e); w.close(); });
        }

        /**
         * Draws the Permissions window - own and inherited entries, inherit tick, watermark, add-a-person search and buttons - read-only without Full control.
         *
         * The inherit tick and the watermark save at once; the access list saves only on Save.
         */
        function render() {
            var names = LEVEL_NAMES();
            var ro = !state.can_edit;
            var b = w.body;
            b.innerHTML =
                '<div class="fd-perm-head">' + FI.folder(32) + '<div><div class="fd-perm-name"></div><div class="fd-perm-path"></div></div></div>' +
                (ro ? '<div class="fd-note">' + esc(L('perm.read_only', 'You can see who has access here, but only someone with Full control can change it.')) + '</div>' : '') +
                // A top-level folder has nothing above it to inherit from.
                (state.has_parent ? '<label class="fd-perm-inherit"><input type="checkbox"' + (state.inherit ? ' checked' : '') + (ro ? ' disabled' : '') + '> ' +
                    esc(L('perm.inherit', 'Include permissions from the parent folder')) + '</label>'
                    : '<div class="fd-perm-inherit fd-muted">' + esc(L('perm.top_level', 'A top-level folder: only the entries below apply.')) + '</div>') +
                '<div class="fd-perm-tablewrap"><table class="fd-table"><thead><tr><th>' + esc(L('perm.who', 'Person or team')) + '</th><th>' + esc(L('perm.access', 'Access')) + '</th><th></th></tr></thead><tbody></tbody></table></div>' +
                (ro ? '' : '<div class="fd-perm-add"><input type="search" class="fd-input" placeholder="' + esc(L('perm.add_ph', 'Add a person or team...')) + '"><div class="fd-perm-results" hidden></div></div>') +
                '<div class="fd-perm-wm"><label>' + esc(L('perm.watermark', 'Watermark')) + ' <select class="fd-select"' + (ro ? ' disabled' : '') + '>' +
                    '<option value="">' + esc(state.has_parent
                        ? L('perm.wm_inherit', 'As the parent folder (currently {state})', { state: state.watermark_parent ? L('perm.wm_on_word', 'on') : L('perm.wm_off_word', 'off') })
                        : L('perm.wm_default', 'Off (the default)')) + '</option>' +
                    '<option value="1"' + (state.watermark === 1 ? ' selected' : '') + '>' + esc(L('perm.wm_on', 'On')) + '</option>' +
                    '<option value="0"' + (state.watermark === 0 ? ' selected' : '') + '>' + esc(L('perm.wm_off', 'Off')) + '</option>' +
                '</select></label><div class="fd-muted">' + esc(L('perm.wm_desc', 'Stamps the viewer\'s name, the time and their IP address across every file opened from this folder and the folders inside it, so a screenshot shows who took it.')) + '</div></div>' +
                '<div class="fd-perm-legend">' + esc(L('perm.legend', 'View: see and open. Download: also take a copy. Upload: also add files and folders. Modify: also rename, move and delete. Full control: also change these permissions.')) + '</div>' +
                '<div class="fd-dialog-btns">' + (ro ? '<button type="button" class="fd-btn fd-btn-primary" data-act="close">' + esc(L('btn.close', 'Close')) + '</button>'
                    : '<button type="button" class="fd-btn fd-btn-primary" data-act="save">' + esc(L('btn.save', 'Save')) + '</button><button type="button" class="fd-btn" data-act="close">' + esc(L('btn.cancel', 'Cancel')) + '</button>') + '</div>';
            b.querySelector('.fd-perm-name').textContent = state.folder.name;
            b.querySelector('.fd-perm-path').textContent = state.folder.path;
            var tb = b.querySelector('tbody');
            /** Returns the escaped name of a permission entry, with a Team badge for a team. */
            var who = function (e) {
                return (e.principal_type === 'team' ? '<span class="fd-badge">' + esc(L('perm.team', 'Team')) + '</span> ' : '') + esc(e.name);
            };
            state.own.forEach(function (e, idx) {
                var tr = h('tr');
                var opts = [1, 2, 3, 4, 5].map(function (l) { return '<option value="' + l + '"' + (l === e.level ? ' selected' : '') + '>' + esc(names[l]) + '</option>'; }).join('');
                tr.innerHTML = '<td>' + who(e) + '</td><td><select class="fd-select"' + (ro ? ' disabled' : '') + '>' + opts + '</select></td>' +
                    '<td>' + (ro ? '' : '<button type="button" class="fd-iconbtn" title="' + esc(L('perm.remove', 'Remove')) + '">' + IC.del + '</button>') + '</td>';
                tr.querySelector('select').addEventListener('change', function () { e.level = +this.value; });
                var rm = tr.querySelector('.fd-iconbtn');
                if (rm) rm.addEventListener('click', function () { state.own.splice(idx, 1); render(); });
                tb.appendChild(tr);
            });
            state.entries.filter(function (e) { return e.inherited; }).forEach(function (e) {
                var tr = h('tr', 'fd-inherited');
                tr.innerHTML = '<td>' + who(e) + '</td><td>' + esc(names[e.level]) + '</td><td class="fd-muted">' +
                    esc(L('perm.from', 'From {path}', { path: e.from_name })) + '</td>';
                tb.appendChild(tr);
            });
            if (!state.own.length && !state.entries.some(function (e) { return e.inherited; })) {
                tb.innerHTML = '<tr><td colspan="3" class="fd-muted">' + esc(L('perm.nobody', 'Nobody has access to this folder.')) + '</td></tr>';
            }

            var wmSel = b.querySelector('.fd-perm-wm select');
            wmSel.addEventListener('change', function () {
                api('folder.php', { action: 'watermark', id: folderId, value: wmSel.value === '' ? null : +wmSel.value })
                    .then(function (r) {
                        WM.notify(r.effective ? L('perm.wm_now_on', 'Files opened from here will be watermarked.') : L('perm.wm_now_off', 'Files opened from here will not be watermarked.'));
                        return load();
                    }).catch(function (e) { fail(e); load(); });
            });
            var inheritBox = b.querySelector('.fd-perm-inherit input');
            if (inheritBox) inheritBox.addEventListener('change', function () {
                var cb = this;
                if (cb.checked) {
                    api('folder.php', { action: 'inherit', id: folderId, inherit: true }).then(load).then(function () { changed([]); }).catch(function (e) { fail(e); load(); });
                    return;
                }
                WM.dialog({
                    title: L('perm.stop_title', 'Stop inheriting?'),
                    message: L('perm.stop_msg', 'This folder will no longer get its permissions from the folder above it. What should happen to the permissions it has inherited?'),
                    buttons: [
                        { label: L('perm.stop_copy', 'Copy'), value: 'copy', primary: true },
                        { label: L('perm.stop_remove', 'Remove'), value: 'remove' },
                        { label: L('btn.cancel', 'Cancel'), value: null, cancel: true }
                    ]
                }).then(function (v) {
                    if (!v) { cb.checked = true; return; }
                    api('folder.php', { action: 'inherit', id: folderId, inherit: false, copy: v === 'copy' })
                        .then(load).then(function () { changed([]); }).catch(function (e) { fail(e); load(); });
                });
            });

            var search = b.querySelector('.fd-perm-add input');
            if (search) {
                var res = b.querySelector('.fd-perm-results');
                var find = debounce(function () {
                    var q = search.value.trim();
                    api('principals.php?q=' + encodeURIComponent(q)).then(function (r) {
                        res.innerHTML = '';
                        r.principals.forEach(function (p) {
                            if (state.own.some(function (e) { return e.principal_type === p.principal_type && e.principal_id === p.principal_id; })) return;
                            var row = h('button', 'fd-perm-res');
                            row.type = 'button';
                            row.innerHTML = (p.principal_type === 'team' ? '<span class="fd-badge">' + esc(L('perm.team', 'Team')) + '</span> ' : '') + esc(p.name);
                            row.addEventListener('click', function () {
                                state.own.push({ principal_type: p.principal_type, principal_id: p.principal_id, name: p.name, level: LV.VIEW });
                                render();
                            });
                            res.appendChild(row);
                        });
                        res.hidden = !res.children.length;
                    }).catch(fail);
                }, 250);
                search.addEventListener('input', find);
                search.addEventListener('focus', find);
                search.addEventListener('keydown', function (ev) { if (ev.key === 'Escape') { res.hidden = true; } });
            }

            b.querySelector('.fd-dialog-btns').addEventListener('click', function (ev) {
                var act = ev.target.closest('[data-act]');
                if (!act) return;
                if (act.dataset.act === 'close') { w.close(); return; }
                save();
            });
        }

        /**
         * Saves the folder's own permission entries, first warning when the person is lowering their own Full control; closes the window when they can no longer see the folder.
         */
        function save() {
            // Warn before someone removes their own Full control - they would lose
            // the ability to undo it (Take ownership is the only way back).
            var mine = state.own.filter(function (e) { return e.principal_type === 'analyst' && e.principal_id === B.me.id; })[0];
            var hadMine = state.entries.filter(function (e) { return !e.inherited && e.principal_type === 'analyst' && e.principal_id === B.me.id && e.level === LV.FULL; })[0];
            var go = Promise.resolve(true);
            if (hadMine && (!mine || mine.level < LV.FULL)) {
                go = WM.dialog({
                    title: L('perm.self_title', 'Lower your own access?'),
                    message: L('perm.self_msg', 'You are removing your own Full control here. Unless you have it some other way (a team, or a parent folder) you will not be able to change these permissions again.'),
                    buttons: [{ label: L('btn.save', 'Save'), value: true, primary: true }, { label: L('btn.cancel', 'Cancel'), value: false, cancel: true }]
                });
            }
            go.then(function (ok) {
                if (!ok) return;
                api('permissions.php', { action: 'save', folder: folderId, entries: state.own })
                    .then(function (r) {
                        WM.notify(r.changed ? L('perm.saved', 'Permissions saved.') : L('perm.nochange', 'Nothing changed.'));
                        changed([]);
                        if (r.my_level < LV.VIEW) { w.close(); return; }
                        load();
                    }).catch(fail);
            });
        }
        load();
    }

    // ════════════════════════════════════════════════════════════════════════
    //  PROPERTIES
    // ════════════════════════════════════════════════════════════════════════
    function openProperties(type, id, atVersions) {
        var w = WM.open({ kind: 'props', key: type + id, single: true, title: L('props.title', 'Properties'),
            icon: FI.app('properties', 16), width: 480, height: 500, geometry: geoFor('props') });
        if (w.loaded) return;
        w.loaded = true;
        w.body.classList.add('fd-props');
        w.body.innerHTML = '<div class="fd-pad">' + esc(L('loading', 'Loading...')) + '</div>';
        api('properties.php?type=' + (type === 'folder' ? 'folder' : 'item') + '&id=' + id).then(function (r) {
            var p = r.properties, names = LEVEL_NAMES();
            w.setTitle(L('props.title_for', '{name} Properties', { name: p.name }));
            /** Builds the label and value table rows for Properties, leaving out any with no value. */
            var rows = function (pairs) {
                return pairs.filter(function (x) { return x && x[1] !== null && x[1] !== undefined && x[1] !== ''; })
                    .map(function (x) { return '<tr><th>' + esc(x[0]) + '</th><td>' + esc(x[1]) + '</td></tr>'; }).join('');
            };
            var head = '<div class="fd-props-head">' + (p.type === 'folder' ? FI.folder(48) : FI.file(p.name, 48)) + '<div class="fd-props-name"></div></div>';
            /** The Offline row: only for something kept offline (marked itself or by a folder). */
            var offlineRow = function (p) {
                var o = p.offline || {};
                return o.state ? [L('props.offline', 'Offline'), offlineLabel({ type: p.type, offline: o.state, offline_status: o.status || null })] : null;
            };
            var general;
            if (p.type === 'folder') {
                general = rows([
                    [L('props.type', 'Type'), L('type.folder', 'File folder')],
                    [L('props.location', 'Location'), p.path],
                    [L('props.size', 'Size'), fmtSize(p.size) + ' (' + p.size.toLocaleString() + ' ' + L('props.bytes', 'bytes') + ')'],
                    [L('props.contains', 'Contains'), L('props.contains_n', '{files} files, {folders} folders', { files: p.files, folders: p.folders })],
                    [L('props.created', 'Created'), fmtWhen(p.created) + (p.created_by ? ' - ' + p.created_by : '')],
                    [L('props.modified', 'Modified'), p.modified ? fmtWhen(p.modified) + (p.modified_by ? ' - ' + p.modified_by : '') : ''],
                    [L('props.inherits', 'Inherits permissions'), p.inherit ? L('yes', 'Yes') : L('no', 'No')],
                    [L('props.your_access', 'Your access'), names[p.level]],
                    offlineRow(p)
                ]);
            } else {
                general = rows([
                    [L('props.type', 'Type'), typeName(p.name) + (p.mime ? ' (' + p.mime + ')' : '')],
                    [L('props.location', 'Location'), p.path],
                    [L('props.size', 'Size'), fmtSize(p.size) + ' (' + p.size.toLocaleString() + ' ' + L('props.bytes', 'bytes') + ')'],
                    [L('props.created', 'Created'), fmtWhen(p.created) + (p.created_by ? ' - ' + p.created_by : '')],
                    [L('props.modified', 'Modified'), fmtWhen(p.modified)],
                    [L('props.your_access', 'Your access'), names[p.level]],
                    offlineRow(p)
                ]);
            }
            var versions = '';
            if (p.type === 'item') {
                versions = '<h4>' + esc(L('props.versions', 'Versions')) + '</h4><div class="fd-props-versions"><table class="fd-table"><thead><tr><th>#</th><th>' +
                    esc(L('props.uploaded', 'Uploaded')) + '</th><th>' + esc(L('col.size', 'Size')) + '</th><th></th></tr></thead><tbody>' +
                    p.versions.map(function (v) {
                        return '<tr><td>' + v.version_no + (v.id === p.current_version_id ? ' <span class="fd-badge">' + esc(L('props.current', 'Current')) + '</span>' : '') + '</td>' +
                            '<td>' + esc(fmtWhen(v.uploaded)) + '<div class="fd-muted">' + esc(v.uploaded_by || '') + '</div>' +
                            (v.restored_from ? '<div class="fd-muted">' + esc(L('props.restored_from', 'Restored from version {n}', { n: v.restored_from })) + '</div>' : '') +
                            (v.note ? '<div class="fd-ver-note">' + esc(v.note) + '</div>' : '') +
                            '<div class="fd-sha" title="SHA-256">' + esc(v.sha256 || '') + '</div></td>' +
                            '<td>' + esc(fmtSize(v.size)) + '</td>' +
                            '<td class="fd-nowrap"><button type="button" class="fd-iconbtn" data-view="' + v.id + '" title="' + esc(L('ex.open', 'Open')) + '">' + IC.open + '</button>' +
                            (p.level >= LV.DOWNLOAD ? '<button type="button" class="fd-iconbtn" data-v="' + v.id + '" title="' + esc(L('ex.download', 'Download')) + '">' + IC.download + '</button>' : '') +
                            // GH #303: Restore (Upload) and Delete (Modify) - never on the current version
                            (v.id !== p.current_version_id && p.level >= LV.UPLOAD ? '<button type="button" class="fd-btn fd-btn-sm" data-restore="' + v.id + '">' + esc(L('props.restore', 'Restore')) + '</button>' : '') +
                            (v.id !== p.current_version_id && p.level >= LV.MODIFY ? '<button type="button" class="fd-btn fd-btn-sm" data-delv="' + v.id + '" data-no="' + v.version_no + '">' + esc(L('btn.delete', 'Delete')) + '</button>' : '') +
                            '</td></tr>';
                    }).join('') + '</tbody></table></div>';
            }
            w.body.innerHTML = head + '<table class="fd-kv">' + general + '</table>' + versions +
                '<div class="fd-dialog-btns">' + (p.type === 'folder' ? '<button type="button" class="fd-btn" data-act="perms">' + esc(L('ex.permissions', 'Permissions')) + '</button>'
                    : '<button type="button" class="fd-btn" data-act="view">' + esc(L('ex.open', 'Open')) + '</button>') +
                '<button type="button" class="fd-btn fd-btn-primary" data-act="close">' + esc(L('btn.close', 'Close')) + '</button></div>';
            w.body.querySelector('.fd-props-name').textContent = p.name;
            if (atVersions) { var vs = w.body.querySelector('.fd-props-versions'); if (vs) vs.scrollIntoView({ block: 'start' }); }
            /** After a restore or delete: refresh the folder, and reopen Properties at the versions. */
            var again = function () { changed([]); w.close(); openProperties(type, id, true); };
            w.body.addEventListener('click', function (ev) {
                var rs = ev.target.closest('[data-restore]');
                if (rs) {
                    api('item.php', { action: 'restore_version', id: id, version_id: +rs.dataset.restore })
                        .then(function (r2) { WM.notify(L('props.restored', 'Restored - it is now version {n}.', { n: r2.version_no })); again(); }).catch(fail);
                    return;
                }
                var dv = ev.target.closest('[data-delv]');
                if (dv) {
                    WM.dialog({
                        title: L('props.delete_version', 'Delete version {n}?', { n: dv.dataset.no }),
                        message: L('props.delete_version_msg', 'This version is deleted for good. The current version and the others are not touched.'),
                        buttons: [{ label: L('btn.delete', 'Delete'), value: true, primary: true }, { label: L('btn.cancel', 'Cancel'), value: false, cancel: true }]
                    }).then(function (ok) {
                        if (!ok) return;
                        api('item.php', { action: 'delete_version', id: id, version_id: +dv.dataset.delv }).then(again).catch(fail);
                    });
                    return;
                }
                var v = ev.target.closest('[data-v]');
                if (v) { download(id, +v.dataset.v); return; }
                var vw = ev.target.closest('[data-view]');
                if (vw) { viewFile(id, +vw.dataset.view); return; }
                var a = ev.target.closest('[data-act]');
                if (!a) return;
                if (a.dataset.act === 'close') w.close();
                if (a.dataset.act === 'perms') openPermissions(id);
                if (a.dataset.act === 'view') viewFile(id);
            });
        }).catch(function (e) { fail(e); w.close(); });
    }

    // ════════════════════════════════════════════════════════════════════════
    //  RECENT, SEARCH, PERSONALISE, HELP
    // ════════════════════════════════════════════════════════════════════════
    /** Open the folder a file lives in, with the file selected. */
    function openLocation(folderId, itemKey) {
        new Explorer(folderId, { select: itemKey });
    }

    /**
     * Draws a Details-style list of files and folders for Recent and Search: double-click opens, right-click offers open, location, download, desktop shortcut and Properties.
     */
    function resultsTable(container, rows) {
        if (!rows.length) { container.innerHTML = '<div class="fd-pad fd-muted">' + esc(L('none_found', 'Nothing found.')) + '</div>'; return; }
        container.innerHTML = '<div class="fx-list fx-view-details fd-results"><div class="fx-dhead"><button type="button">' + esc(L('col.name', 'Name')) +
            '</button><button type="button">' + esc(L('props.location', 'Location')) + '</button><button type="button">' + esc(L('col.modified', 'Date modified')) +
            '</button><button type="button">' + esc(L('col.size', 'Size')) + '</button></div>' +
            rows.map(function (r, i) {
                return '<div class="fx-item" data-i="' + i + '"><div class="fx-c fx-c-name"><span class="fx-ic">' + (r.type === 'folder' ? FI.folder(18) : FI.file(r.name, 18)) +
                    '</span><span class="fx-name">' + esc(r.name) + '</span></div><div class="fx-c">' + esc(r.path || '') + '</div><div class="fx-c">' + esc(fmtWhen(r.modified || r.at)) +
                    '</div><div class="fx-c fx-c-size">' + esc(r.type === 'folder' ? '' : fmtSize(r.size)) + '</div></div>';
            }).join('') + '</div>';
        container.querySelectorAll('.fx-item').forEach(function (n) {
            var r = rows[+n.dataset.i];
            /** Opens a result's location: a folder in a new Explorer, a file's folder with the file selected. */
            var go = function () { r.type === 'folder' ? new Explorer(r.id) : openLocation(r.folder_id, 'i:' + r.id); };
            n.addEventListener('dblclick', function () { r.type === 'folder' ? new Explorer(r.id) : viewFile(r.id); });
            n.addEventListener('click', function () {
                container.querySelectorAll('.fx-sel').forEach(function (x) { x.classList.remove('fx-sel'); });
                n.classList.add('fx-sel');
            });
            n.addEventListener('contextmenu', function (ev) {
                ev.preventDefault();
                WM.menu(ev.clientX, ev.clientY, [
                    r.type !== 'folder' ? { label: L('ex.open', 'Open'), icon: IC.open, action: function () { viewFile(r.id); } } : null,
                    { label: L('ex.open_location', 'Open file location'), icon: IC.location, action: go },
                    r.type !== 'folder' ? { label: L('ex.download', 'Download'), icon: IC.download, action: function () { download(r.id); }, disabled: (r.level || LV.DOWNLOAD) < LV.DOWNLOAD } : null,
                    { label: L('sc.desktop_full', 'Create shortcut on desktop'), icon: IC.shortcut, action: function () { createShortcut(r.type === 'folder' ? 'folder' : 'item', r.id, 'desktop'); } },
                    { label: L('ex.properties', 'Properties'), icon: IC.props, action: function () { openProperties(r.type === 'folder' ? 'folder' : 'item', r.id); } }
                ]);
            });
        });
    }

    /** Opens the Recent window listing files the person recently used, from recent.php. */
    function openRecent() {
        var w = WM.open({ kind: 'recent', single: true, title: L('app.recent', 'Recent'), icon: FI.app('recent', 16), width: 720, height: 420, geometry: geoFor('recent') });
        w.body.classList.add('fd-scroll');
        api('recent.php').then(function (r) {
            resultsTable(w.body, r.recent.map(function (x) { return Object.assign({ type: 'item' }, x); }));
        }).catch(fail);
    }

    /**
     * Opens the Search window, which searches file and folder names through search.php as the person types (two letters, or a wildcard).
     */
    function openSearch() {
        var w = WM.open({ kind: 'search', single: true, title: L('app.search', 'Search'), icon: FI.app('search', 16), width: 760, height: 460, geometry: geoFor('search') });
        if (w.loaded) { w.body.querySelector('input').focus(); return; }
        w.loaded = true;
        w.body.classList.add('fd-search');
        w.body.innerHTML = '<div class="fd-search-bar"><input type="search" class="fd-input" placeholder="' + esc(L('search.ph', 'Search names of files and folders you can see')) + '"></div><div class="fd-search-out fd-scroll"></div>';
        var input = w.body.querySelector('input'), out = w.body.querySelector('.fd-search-out');
        var run = debounce(function () {
            var q = input.value.trim();
            if (q.length < 2 && !hasWildcard(q)) { out.innerHTML = '<div class="fd-pad fd-muted">' + esc(L('search.hint', 'Type at least two letters.')) + '</div>'; return; }
            api('search.php?q=' + encodeURIComponent(q)).then(function (r) {
                resultsTable(out, r.folders.map(function (f) { return Object.assign({ type: 'folder' }, f); })
                    .concat(r.items.map(function (i) { return Object.assign({ type: 'item' }, i); })));
            }).catch(fail);
        }, 350);
        input.addEventListener('input', run);
        run();
        input.focus();
    }

    var SWATCHES = ['#1e3a5f', '#0b5394', '#134f5c', '#274e13', '#7f6000', '#783f04', '#660000', '#4c1130', '#20124d', '#3c3c3c', '#111827', '#5b6b7f'];
    /**
     * Opens Personalise, where the person picks their desktop colour and how the top navigation bar shows; both save to their own preferences.
     */
    function openPersonalise() {
        var w = WM.open({ kind: 'personalise', single: true, title: L('app.personalise', 'Personalise'), icon: FI.app('personalise', 16), width: 440, height: 520, geometry: geoFor('personalise') });
        if (w.loaded) return;
        w.loaded = true;
        w.body.classList.add('fd-pers');
        var nav = document.body.dataset.navbar;
        w.body.innerHTML =
            '<h4>' + esc(L('pers.colour', 'Desktop colour')) + '</h4>' +
            '<div class="fd-swatches">' + SWATCHES.map(function (c) { return '<button type="button" class="fd-swatch" data-c="' + c + '" style="background:' + c + '" title="' + c + '"></button>'; }).join('') +
            '<label class="fd-swatch fd-swatch-custom" title="' + esc(L('pers.custom', 'Choose any colour')) + '"><input type="color"></label></div>' +
            '<h4>' + esc(L('pers.navbar', 'Top navigation bar')) + '</h4>' +
            ['on', 'auto', 'off'].map(function (m) {
                var lab = { on: L('pers.nav_on', 'Always show'), auto: L('pers.nav_auto', 'Show when the mouse reaches the top'), off: L('pers.nav_off', 'Hide - use the start menu instead') }[m];
                return '<label class="fd-radio"><input type="radio" name="fdnav" value="' + m + '"' + (nav === m ? ' checked' : '') + '> ' + esc(lab) + '</label>';
            }).join('') +
            // GH #424
            '<h4>' + esc(L('pers.multi', 'Opening several files')) + '</h4>' +
            ['viewer', 'windows'].map(function (m) {
                var lab = { viewer: L('pers.multi_viewer', 'In one viewer - step through them with the arrow keys'),
                            windows: L('pers.multi_windows', 'In separate windows - up to 10; more than that open in one viewer') }[m];
                return '<label class="fd-radio"><input type="radio" name="fdmulti" value="' + m + '"' + ((prefs.multi_open || 'viewer') === m ? ' checked' : '') + '> ' + esc(lab) + '</label>';
            }).join('') +
            '<p class="fd-muted fd-pers-note">' + esc(L('pers.note', 'These choices are yours alone. The logo on the desktop is set by an administrator.')) + '</p>';
        var current = getComputedStyle(document.getElementById('fdDesktop')).getPropertyValue('--fd-bg').trim();
        var picker = w.body.querySelector('input[type=color]');
        picker.value = /^#[0-9a-f]{6}$/i.test(current) ? current : '#1e3a5f';
        var saveColour = debounce(function (c) { api('prefs.php', { desktop_colour: c }).catch(fail); }, 400);
        /** Applies a desktop colour straight away, marks its swatch and saves it (debounced). */
        function setColour(c) {
            document.getElementById('fdDesktop').style.setProperty('--fd-bg', c);
            w.body.querySelectorAll('.fd-swatch').forEach(function (s) { s.classList.toggle('fd-on', s.dataset.c === c); });
            saveColour(c);
        }
        w.body.querySelectorAll('.fd-swatch[data-c]').forEach(function (s) {
            s.classList.toggle('fd-on', s.dataset.c === current);
            s.addEventListener('click', function () { setColour(s.dataset.c); picker.value = s.dataset.c; });
        });
        picker.addEventListener('input', function () { setColour(picker.value); });
        w.body.querySelectorAll('input[name=fdnav]').forEach(function (r) {
            r.addEventListener('change', function () {
                WM.setNavbar(r.value);
                api('prefs.php', { navbar: r.value }).catch(fail);
            });
        });
        w.body.querySelectorAll('input[name=fdmulti]').forEach(function (r) {
            r.addEventListener('change', function () {
                prefs.multi_open = r.value;
                api('prefs.php', { multi_open: r.value }).catch(fail);
            });
        });
    }

    /** Help, optionally at one section (an id in files/help.php, e.g. 'upload_errors'). */
    function openHelp(section) {
        var w = WM.open({ kind: 'help', single: true, title: L('app.help', 'Help'), icon: FI.app('help', 16), width: 900, height: 600, geometry: geoFor('help') });
        var hash = typeof section === 'string' && section ? '#' + section : '';
        if (w.loaded) {
            // Already open: changing only the hash scrolls it there without a reload.
            if (hash) { try { w.body.querySelector('iframe').contentWindow.location.hash = hash; } catch (e) { /* not loaded yet */ } }
            return;
        }
        w.loaded = true;
        w.body.innerHTML = '<iframe class="fd-frame" src="' + esc(B.urls.help + hash) + '" title="' + esc(L('app.help', 'Help')) + '"></iframe>';
    }

    // ════════════════════════════════════════════════════════════════════════
    //  THE RECYCLE BIN (api/files/recycle.php)
    // ════════════════════════════════════════════════════════════════════════
    /**
     * Opens the Recycle bin: what the person deleted, or could see before it was
     * deleted. Restore puts things back; Delete permanently and Empty recycle bin
     * remove them and their stored bytes for good. Double-click a folder to see
     * what is in it.
     */
    function openRecycle() {
        var listener = null;
        var w = WM.open({ kind: 'recycle', single: true, title: L('app.recycle', 'Recycle bin'), icon: FI.app('recycle', 16),
                          width: 860, height: 480, geometry: geoFor('recycle'),
                          /** Stops hearing about deletes once the window is closed. */
                          onClose: function () { var i = explorers.indexOf(listener); if (i >= 0) explorers.splice(i, 1); } });
        if (w.loaded) { w.reload(); return; }
        w.loaded = true;
        var rows = [], sel = {}, anchor = null, days = 0;
        var b = w.body;
        b.classList.add('fx', 'fd-rb');
        b.innerHTML =
            '<div class="fx-cmd">' +
                '<button type="button" data-act="restore">' + IC.restore + '<span>' + esc(L('rb.restore', 'Restore')) + '</span></button>' +
                '<button type="button" data-act="purge">' + IC.del + '<span>' + esc(L('rb.purge', 'Delete permanently')) + '</span></button>' +
                '<span class="fx-cmd-sep"></span>' +
                '<button type="button" data-act="empty">' + IC.del + '<span>' + esc(L('rb.empty', 'Empty')) + '</span></button>' +
                '<span class="fx-cmd-grow"></span>' +
                '<button type="button" data-act="refresh" title="' + esc(L('ex.refresh', 'Refresh')) + '">' + IC.refresh + '</button>' +
            '</div>' +
            '<div class="fd-rb-note"></div>' +
            '<div class="fx-pane" tabindex="0"><div class="fx-list fx-view-details"></div><div class="fx-empty" hidden></div></div>' +
            '<div class="fx-status"><span class="fx-st-count"></span><span class="fx-st-sel"></span></div>';
        var list = b.querySelector('.fx-list'), empty = b.querySelector('.fx-empty'), note = b.querySelector('.fd-rb-note');
        var stCount = b.querySelector('.fx-st-count'), stSel = b.querySelector('.fx-st-sel');

        /** The rows the person has selected. */
        var selected = function () { return rows.filter(function (r) { return sel[r.type + r.id]; }); };
        /** Greys out the commands that do not apply to the selection, and updates the status bar. */
        var refreshCmds = function () {
            // Restore needs Modify on the entry; Delete permanently also on every folder inside it (can_purge).
            var s = selected(), mod = s.length > 0 && s.every(function (r) { return r.can_modify; });
            var purgeable = s.length > 0 && s.every(function (r) { return r.can_purge; });
            b.querySelector('[data-act="restore"]').disabled = !mod;
            b.querySelector('[data-act="purge"]').disabled = !purgeable;
            b.querySelector('[data-act="empty"]').disabled = !rows.some(function (r) { return r.can_purge; });
            stCount.textContent = rows.length === 1 ? L('ex.count_one', '1 item') : L('ex.count', '{n} items', { n: rows.length });
            stSel.textContent = s.length ? L('ex.selected', '{n} selected', { n: s.length }) : '';
            list.querySelectorAll('.fx-item').forEach(function (n) { n.classList.toggle('fx-sel', !!sel[n.dataset.k]); });
        };
        /** Draws the list. */
        var render = function () {
            note.textContent = days > 0
                ? L('rb.note_days', 'Items are deleted permanently once they have been here longer than the retention period (days kept: {days}).', { days: days })
                : L('rb.note_forever', 'Items stay here until someone restores them or deletes them permanently.');
            empty.hidden = rows.length > 0;
            empty.textContent = L('rb.empty_bin', 'The recycle bin is empty.');
            list.hidden = !rows.length;
            list.innerHTML = rows.length ? '<div class="fx-dhead"><button type="button">' + esc(L('col.name', 'Name')) + '</button><button type="button">' +
                esc(L('rb.col_location', 'Original location')) + '</button><button type="button">' + esc(L('rb.col_deleted', 'Date deleted')) +
                '</button><button type="button">' + esc(L('rb.col_by', 'Deleted by')) + '</button><button type="button">' + esc(L('col.size', 'Size')) + '</button></div>' +
                rows.map(function (r) {
                    var tip = (r.rescue ? L('rb.rescue_tip', 'This folder went into the recycle bin with a folder above it that you do not have access to. Restore brings it back on its own, with the same people able to open it.') + ' ' : '') +
                        (r.type === 'folder' ? L('rb.files_inside', 'Files inside: {n}', { n: r.files }) : '') +
                        (r.purge_at ? (r.type === 'folder' ? ' - ' : '') + L('rb.purge_on', 'Deleted permanently on {date}', { date: fmtWhen(r.purge_at) }) : '');
                    return '<div class="fx-item" data-k="' + r.type + r.id + '" title="' + esc(tip) + '"><div class="fx-c fx-c-name"><span class="fx-ic">' +
                        (r.type === 'folder' ? FI.folder(18) : FI.file(r.name, 18)) + '</span><span class="fx-name">' + esc(r.name) + '</span></div>' +
                        // A rescue row: the folder above it is not theirs to see, so it is not named.
                        '<div class="fx-c">' + esc(r.rescue ? L('rb.loc_rescue', 'Deleted along with a folder above it') : (r.location || L('app.documents', 'Documents'))) + '</div><div class="fx-c">' + esc(fmtWhen(r.deleted_at)) + '</div>' +
                        '<div class="fx-c">' + esc(r.deleted_by_name || '') + '</div><div class="fx-c fx-c-size">' +
                        esc(fmtSize(r.size)) + '</div></div>';
                }).join('') : '';
            refreshCmds();
        };
        /** Fetches the bin again, keeping the selection where the rows still exist. */
        var reload = function () {
            return api('recycle.php').then(function (r) {
                rows = r.entries; days = r.days;
                var keep = {};
                rows.forEach(function (x) { if (sel[x.type + x.id]) keep[x.type + x.id] = true; });
                sel = keep;
                render();
            }).catch(fail);
        };
        w.reload = reload;
        // Deletes and restores elsewhere refresh this window (the Explorer change bus).
        listener = { onChanged: function () { reload(); }, markCut: function () {} };
        explorers.push(listener);

        /**
         * Restores the rows one by one. When one was in a folder that is in the bin
         * too, offers to restore that folder first (api() would drop the reply's
         * restore_first, so this one call is made by hand).
         */
        var restore = function (todo) {
            var chain = Promise.resolve(), touched = 0;
            todo.forEach(function (r) {
                chain = chain.then(function () {
                    return fetch(B.api + 'recycle.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
                                                          body: JSON.stringify({ action: 'restore', type: r.type, id: r.id }) })
                        .then(function (res) { return res.json(); })
                        .then(function (j) {
                            if (j.success) {
                                touched++;
                                if (j.renamed) WM.notify(L('rb.restored_as', '"{name}" was restored as "{new}" - the name was taken.', { name: r.name, 'new': j.name }));
                                return;
                            }
                            if (!j.restore_first) { WM.notify(j.error || L('err.generic', 'Something went wrong.'), 'error'); return; }
                            return WM.dialog({ title: L('rb.restore', 'Restore'), message: j.error,
                                buttons: [{ label: L('rb.restore_folder', 'Restore "{name}"', { name: j.restore_first.name }), value: true, primary: true },
                                          { label: L('btn.cancel', 'Cancel'), value: false, cancel: true }] })
                                .then(function (ok) {
                                    if (!ok) return;
                                    return restore([{ type: 'folder', id: j.restore_first.id, name: j.restore_first.name }]).then(function () { return restore([r]); });
                                });
                        }, fail);
                });
            });
            return chain.then(function () { if (touched) changed([]); else reload(); });
        };
        /**
         * Asks, then deletes the rows for good.
         *
         * @param {number} [left] selected items left out because this person may not
         *                        delete them permanently - the dialog says so
         */
        var purge = function (todo, left) {
            if (!todo.length) return;
            var msg = todo.length === 1
                ? (todo[0].type === 'folder'
                    ? L('rb.purge_folder_q', 'Permanently delete the folder "{name}" and everything in it?', { name: todo[0].name })
                    : L('rb.purge_file_q', 'Permanently delete "{name}"?', { name: todo[0].name }))
                : L('rb.purge_many_q', 'Permanently delete these {n} items?', { n: todo.length });
            if (left) msg += '\n\n' + L('rb.purge_left', 'Items you cannot delete permanently stay in the recycle bin (Items: {n}).', { n: left });
            WM.dialog({ title: L('rb.purge', 'Delete permanently'), message: msg + '\n\n' + L('rb.purge_note', 'This cannot be undone. The stored files are removed too.'),
                buttons: [{ label: L('rb.purge', 'Delete permanently'), value: true, primary: true }, { label: L('btn.cancel', 'Cancel'), value: false, cancel: true }] })
                .then(function (ok) {
                    if (!ok) return;
                    var chain = Promise.resolve();
                    todo.forEach(function (r) { chain = chain.then(function () { return api('recycle.php', { action: 'purge', type: r.type, id: r.id }).catch(fail); }); });
                    chain.then(reload);
                });
        };
        /** Asks, then empties everything in the bin the person may delete. */
        var emptyBin = function () {
            var mine = rows.filter(function (r) { return r.can_purge; });
            WM.dialog({ title: L('rb.empty_title', 'Empty recycle bin'),
                message: L('rb.empty_q', 'Permanently delete everything in the recycle bin? (Items: {n})', { n: mine.length }) +
                    (mine.length < rows.length ? '\n\n' + L('rb.empty_some', 'Items you can see but not change stay in the bin.') : '') +
                    '\n\n' + L('rb.purge_note', 'This cannot be undone. The stored files are removed too.'),
                buttons: [{ label: L('rb.empty', 'Empty'), value: true, primary: true }, { label: L('btn.cancel', 'Cancel'), value: false, cancel: true }] })
                .then(function (ok) {
                    if (!ok) return;
                    // The server works in slices (a big bin must not outrun one request): ask until done.
                    var failed = 0;
                    var round = function () {
                        return api('recycle.php', { action: 'empty' }).then(function (r) {
                            failed += r.failed;
                            if (r.more) return round();
                            if (failed) WM.notify(L('rb.empty_failed', 'Some items could not be deleted permanently (Items: {n}). They are still in the recycle bin.', { n: failed }), 'error');
                        });
                    };
                    round().catch(fail).then(reload);
                });
        };
        /** Shows what is inside a deleted folder - nothing can be opened from here. */
        var peek = function (r) {
            var v = WM.open({ kind: 'rbpeek', key: 'rb' + r.id, single: true, title: r.name, icon: FI.folder(16), width: 620, height: 400, geometry: geoFor('rbpeek') });
            v.body.classList.add('fd-scroll');
            v.body.innerHTML = '<div class="fd-pad fd-muted">' + esc(L('loading', 'Loading...')) + '</div>';
            api('recycle.php?folder=' + r.id).then(function (c) {
                if (!c.files.length) { v.body.innerHTML = '<div class="fd-pad fd-muted">' + esc(L('ex.empty_folder', 'This folder is empty.')) + '</div>'; return; }
                v.body.innerHTML = '<div class="fd-rb-note">' + esc(L('rb.peek_note', 'This folder is in the recycle bin. Restore it to open these files.')) + '</div>' +
                    '<div class="fx-list fx-view-details fd-results"><div class="fx-dhead"><button type="button">' + esc(L('col.name', 'Name')) + '</button><button type="button">' +
                    esc(L('props.location', 'Location')) + '</button><button type="button"></button><button type="button">' + esc(L('col.size', 'Size')) + '</button></div>' +
                    c.files.map(function (f) {
                        return '<div class="fx-item"><div class="fx-c fx-c-name"><span class="fx-ic">' + FI.file(f.name, 18) + '</span><span class="fx-name">' + esc(f.name) +
                            '</span></div><div class="fx-c">' + esc(f.path ? r.name + ' / ' + f.path : r.name) + '</div><div class="fx-c"></div><div class="fx-c fx-c-size">' + esc(fmtSize(f.size)) + '</div></div>';
                    }).join('') + '</div>';
            }).catch(function (e) { v.body.innerHTML = '<div class="fd-pad">' + esc(e.message) + '</div>'; });
        };

        b.querySelector('.fx-cmd').addEventListener('click', function (ev) {
            var btn = ev.target.closest('[data-act]');
            if (!btn || btn.disabled) return;
            var a = btn.dataset.act;
            if (a === 'restore') restore(selected());
            else if (a === 'purge') purge(selected());
            else if (a === 'empty') emptyBin();
            else reload();
        });
        list.addEventListener('click', function (ev) {
            var n = ev.target.closest('.fx-item');
            if (!n) { sel = {}; refreshCmds(); return; }
            var k = n.dataset.k;
            if (ev.shiftKey && anchor) {
                var keys = rows.map(function (r) { return r.type + r.id; }), i = keys.indexOf(anchor), j = keys.indexOf(k);
                if (!(ev.ctrlKey || ev.metaKey)) sel = {};
                keys.slice(Math.min(i, j), Math.max(i, j) + 1).forEach(function (x) { sel[x] = true; });
            } else if (ev.ctrlKey || ev.metaKey) {
                if (sel[k]) delete sel[k]; else sel[k] = true;
                anchor = k;
            } else {
                sel = {}; sel[k] = true; anchor = k;
            }
            refreshCmds();
        });
        list.addEventListener('dblclick', function (ev) {
            var n = ev.target.closest('.fx-item');
            var r = n && rows.filter(function (x) { return x.type + x.id === n.dataset.k; })[0];
            if (r && r.type === 'folder') peek(r);
        });
        list.addEventListener('contextmenu', function (ev) {
            var n = ev.target.closest('.fx-item');
            if (!n) return;
            ev.preventDefault();
            if (!sel[n.dataset.k]) { sel = {}; sel[n.dataset.k] = true; anchor = n.dataset.k; refreshCmds(); }
            var s = selected(), mod = s.every(function (r) { return r.can_modify; }), purgeable = s.every(function (r) { return r.can_purge; });
            WM.menu(ev.clientX, ev.clientY, [
                s.length === 1 && s[0].type === 'folder' ? { label: L('rb.look_inside', 'Look inside'), icon: IC.open, action: function () { peek(s[0]); } } : null,
                { label: L('rb.restore', 'Restore'), icon: IC.restore, action: function () { restore(s); }, disabled: !mod },
                { label: L('rb.purge', 'Delete permanently'), icon: IC.del, action: function () { purge(s); }, disabled: !purgeable }
            ]);
        });
        // The Delete key deletes for good what it may, and says what it leaves (the
        // button and the menu are simply off while anything selected cannot go).
        b.querySelector('.fx-pane').addEventListener('keydown', function (ev) {
            var all = selected();
            if (ev.key !== 'Delete' || !all.length) return;
            ev.preventDefault();
            var s = all.filter(function (r) { return r.can_purge; });
            if (!s.length) { WM.notify(L('rb.purge_none', 'You cannot delete the selected items permanently (Items: {n}).', { n: all.length }), 'error'); return; }
            purge(s, all.length - s.length);
        });
        reload();
    }

    // ════════════════════════════════════════════════════════════════════════
    //  THE DESKTOP AND THE START MENU
    // ════════════════════════════════════════════════════════════════════════
    var APPS = [
        { key: 'documents', label: function () { return L('app.documents', 'Documents'); }, run: function () { new Explorer(0); } },
        { key: 'recent', label: function () { return L('app.recent', 'Recent'); }, run: openRecent },
        { key: 'search', label: function () { return L('app.search', 'Search'); }, run: openSearch },
        { key: 'recycle', label: function () { return L('app.recycle', 'Recycle bin'); }, run: openRecycle },
        { key: 'transfers', label: function () { return L('app.transfers', 'Transfers'); }, run: function () { Uploads.open(); } },
        { key: 'personalise', label: function () { return L('app.personalise', 'Personalise'); }, run: openPersonalise },
        { key: 'help', label: function () { return L('app.help', 'Help'); }, run: openHelp }
    ];
    var anySettings = B.caps.folders || B.caps.storage || B.caps.recycle;
    if (anySettings) {
        APPS.push({ key: 'settings', label: function () { return L('app.settings', 'Settings'); }, run: function () { location.href = B.urls.settings; } });
    }
    var DESKTOP_ICONS = ['documents', 'recent', 'search', 'recycle', 'help'].concat(anySettings ? ['settings'] : []);
    /** Returns the app (Documents, Recent, Search...) with this key. */
    function appByKey(k) { return APPS.filter(function (a) { return a.key === k; })[0]; }

    /**
     * Draws the desktop's app icons (double-click or Enter opens), then the person's desktop shortcuts after them.
     */
    function renderDesktopIcons() {
        var box = document.getElementById('fdIcons');
        box.innerHTML = '';
        DESKTOP_ICONS.forEach(function (k) {
            var a = appByKey(k);
            var b = h('button', 'fd-dicon');
            b.type = 'button';
            b.setAttribute('role', 'listitem');
            b.innerHTML = FI.app(k, 44) + '<span></span>';
            b.querySelector('span').textContent = a.label();
            b.addEventListener('click', function () {
                box.querySelectorAll('.fd-dicon').forEach(function (x) { x.classList.remove('fd-sel'); });
                b.classList.add('fd-sel');
            });
            b.addEventListener('dblclick', function () { a.run(); });
            b.addEventListener('keydown', function (ev) { if (ev.key === 'Enter') { ev.preventDefault(); a.run(); } });
            b.addEventListener('contextmenu', function (ev) {
                ev.preventDefault();
                ev.stopPropagation();
                WM.menu(ev.clientX, ev.clientY, [{ label: L('ex.open', 'Open'), icon: IC.open, action: a.run }]);
            });
            if (k === 'documents') {
                // Files dropped on Documents have nowhere to go - folders only at the top.
            }
            box.appendChild(b);
        });
        renderDesktopShortcuts(box);
    }

    var desktopShortcuts = [];
    /** Fetches the person's desktop shortcuts from shortcut.php and redraws the desktop icons. */
    function loadDesktopShortcuts() {
        return api('shortcut.php?desktop=1').then(function (r) { desktopShortcuts = r.shortcuts; renderDesktopIcons(); }).catch(function () {});
    }
    /**
     * Adds a desktop icon for each desktop shortcut - open, drag into a folder, rename, delete, Properties - greyed out when its target has gone.
     */
    function renderDesktopShortcuts(box) {
        desktopShortcuts.forEach(function (s) {
            var b = h('button', 'fd-dicon fd-dicon-sc' + (s.ok ? '' : ' fd-dicon-gone'));
            b.type = 'button';
            b.setAttribute('role', 'listitem');
            b.title = s.ok ? L('sc.tip', 'Shortcut to {path}', { path: s.path }) : L('sc.gone', 'What this shortcut pointed to has been deleted, or is no longer shared with you.');
            b.innerHTML = shortcutIcon(s.target_type, s.target_name || s.name, 44) + '<span></span>';
            b.querySelector('span:last-child').textContent = s.name;
            /** Opens what a desktop shortcut points to, or says it has gone. */
            var openIt = function () {
                if (!s.ok) { WM.notify(L('sc.gone', 'What this shortcut pointed to has been deleted, or is no longer shared with you.'), 'error'); return; }
                openShortcutTarget(s);
            };
            /** Asks, then deletes a desktop shortcut (never what it points to) and redraws the desktop. */
            var removeIt = function () {
                WM.dialog({ title: L('ex.delete', 'Delete'), message: L('sc.del_q', 'Delete the shortcut "{name}"? What it points to is not affected.', { name: s.name }),
                    buttons: [{ label: L('btn.delete', 'Delete'), value: true, primary: true }, { label: L('btn.cancel', 'Cancel'), value: false, cancel: true }] })
                    .then(function (ok) { if (ok) api('shortcut.php', { action: 'delete', id: s.id }).then(loadDesktopShortcuts).catch(fail); });
            };
            b.addEventListener('click', function () {
                box.querySelectorAll('.fd-dicon').forEach(function (x) { x.classList.remove('fd-sel'); });
                b.classList.add('fd-sel');
            });
            b.addEventListener('dblclick', openIt);
            b.draggable = true;
            b.addEventListener('dragstart', function (ev) {
                var p = { from: 'desktop', entries: [{ type: 'shortcut', id: s.id, name: s.name }] };
                ev.dataTransfer.effectAllowed = 'copyMove';
                ev.dataTransfer.setData('application/x-freeitsm-files', JSON.stringify(p));
                dragging = p;
            });
            b.addEventListener('dragend', function () { dragging = null; });
            b.addEventListener('keydown', function (ev) {
                if (ev.key === 'Enter') { ev.preventDefault(); openIt(); }
                if (ev.key === 'Delete') { ev.preventDefault(); removeIt(); }
            });
            b.addEventListener('contextmenu', function (ev) {
                ev.preventDefault();
                ev.stopPropagation();
                WM.menu(ev.clientX, ev.clientY, [
                    { label: L('ex.open', 'Open'), icon: IC.open, action: openIt, disabled: !s.ok },
                    { label: L('ex.open_location', 'Open file location'), icon: IC.location, action: function () { shortcutLocation(s); }, disabled: !s.ok || s.target_type === 'article' },
                    { sep: true },
                    { label: L('ex.rename', 'Rename'), icon: IC.rename, action: function () {
                        WM.dialog({ title: L('ex.rename', 'Rename'), input: { value: s.name },
                            buttons: [{ label: L('btn.save', 'Save'), value: true, primary: true }, { label: L('btn.cancel', 'Cancel'), value: false, cancel: true }] })
                            .then(function (r) { if (r.button && r.value.trim()) api('shortcut.php', { action: 'rename', id: s.id, name: r.value }).then(loadDesktopShortcuts).catch(fail); });
                    } },
                    { label: L('ex.delete', 'Delete'), icon: IC.del, action: removeIt },
                    { sep: true },
                    { label: L('ex.properties', 'Properties'), icon: IC.props, action: function () { openProperties(s.target_type, s.target_id); }, disabled: !s.ok || s.target_type === 'article' }
                ]);
            });
            box.appendChild(b);
        });
    }

    var desktopEl = document.getElementById('fdDesktop');
    desktopEl.addEventListener('pointerdown', function (ev) {
        if (ev.target === desktopEl || ev.target.id === 'fdIcons') {
            document.querySelectorAll('.fd-dicon.fd-sel').forEach(function (x) { x.classList.remove('fd-sel'); });
            var a = WM.active();
            if (a) a.blur();
        }
    });
    /** Says what is being dragged over the page: 'entries' from Files, 'files' from the computer, or null. */
    function dragKind(ev) {
        var t = ev.dataTransfer && ev.dataTransfer.types ? Array.prototype.slice.call(ev.dataTransfer.types) : [];
        if (t.indexOf('application/x-freeitsm-files') >= 0) return 'entries';
        if (t.indexOf('Files') >= 0) return 'files';
        return null;
    }
    desktopEl.addEventListener('dragover', function (ev) {
        if (ev.target.closest('.fd-win')) return;   // a window under the pointer decides for itself
        var k = dragKind(ev);
        if (!k) return;
        ev.preventDefault();
        if (k === 'files' || (dragging && dragging.from === 'desktop')) { ev.dataTransfer.dropEffect = 'none'; return; }
        var allShortcuts = dragging && dragging.entries.every(function (e) { return e.type === 'shortcut'; });
        ev.dataTransfer.dropEffect = allShortcuts ? (ev.ctrlKey ? 'copy' : 'move') : 'link';
        desktopEl.classList.add('fd-drop');
    });
    desktopEl.addEventListener('dragleave', function (ev) { if (!desktopEl.contains(ev.relatedTarget)) desktopEl.classList.remove('fd-drop'); });
    desktopEl.addEventListener('drop', function (ev) {
        desktopEl.classList.remove('fd-drop');
        if (ev.target.closest('.fd-win')) return;
        var k = dragKind(ev);
        if (!k) return;
        ev.preventDefault();
        if (k === 'files') { WM.notify(L('up.drop_in_folder', 'Drop files into a folder window to upload them - the desktop is not a folder.')); return; }
        var p;
        try { p = JSON.parse(ev.dataTransfer.getData('application/x-freeitsm-files')); } catch (e) { return; }
        if (!p || p.from === 'desktop') return;
        dropOnDesktop(p, ev.ctrlKey);
    });
    // TRAP: a file from the computer dropped where nothing accepts it (a
    // window's title bar, the taskbar) makes the BROWSER open it - leaving Files.
    // Swallow any drop nobody handled.
    document.addEventListener('dragover', function (ev) { if (dragKind(ev) === 'files') ev.preventDefault(); });
    document.addEventListener('drop', function (ev) { if (dragKind(ev) === 'files') ev.preventDefault(); });

    desktopEl.addEventListener('contextmenu', function (ev) {
        if (ev.target !== desktopEl && ev.target.id !== 'fdIcons') return;
        ev.preventDefault();
        WM.menu(ev.clientX, ev.clientY, [
            { label: L('app.documents', 'Documents'), icon: FI.app('documents', 16), action: function () { new Explorer(0); } },
            { label: L('app.search', 'Search'), icon: FI.app('search', 16), action: openSearch },
            B.caps.knowledge ? { label: L('sc.article', 'Shortcut to article...'), icon: IC.shortcut, action: function () { pickArticle('desktop'); } } : null,
            { sep: true },
            { label: L('app.personalise', 'Personalise'), icon: FI.app('personalise', 16), action: openPersonalise }
        ]);
    });

    // Start menu
    var startBtn = document.getElementById('fdStart');
    var startMenu = document.getElementById('fdStartMenu');
    /** Hides the start menu. */
    function closeStart() { startMenu.hidden = true; startBtn.classList.remove('fd-on'); }
    /** Builds and shows the start menu: search box, apps, the other FreeITSM modules, recent files and Sign out. */
    function openStart() {
        WM.closeMenus();
        WM.hidePreview();
        startBtn.classList.add('fd-on');
        startMenu.innerHTML =
            '<div class="fd-sm-search"><input type="search" class="fd-input" placeholder="' + esc(L('start.search', 'Search files and folders')) + '"></div>' +
            '<div class="fd-sm-cols">' +
                '<div class="fd-sm-col fd-sm-left">' +
                    '<div class="fd-sm-pane fd-sm-pane-apps"><div class="fd-sm-h"><span>' + esc(L('start.apps', 'Apps')) + '</span>' +
                        '<button type="button" class="fd-sm-toggle" data-to="mods">' + esc(L('start.all_modules', 'All modules')) + ' &rsaquo;</button></div><div class="fd-sm-apps"></div></div>' +
                    '<div class="fd-sm-pane fd-sm-pane-mods" hidden><div class="fd-sm-h"><span>' + esc(L('start.modules', 'FreeITSM modules')) + '</span>' +
                        '<button type="button" class="fd-sm-toggle" data-to="apps">&lsaquo; ' + esc(L('start.back', 'Back')) + '</button></div><div class="fd-sm-mods"></div></div>' +
                '</div>' +
                '<div class="fd-sm-col"><div class="fd-sm-h">' + esc(L('start.recent', 'Recent files')) + '</div><div class="fd-sm-recent"><div class="fd-muted fd-pad">' + esc(L('loading', 'Loading...')) + '</div></div></div>' +
            '</div>' +
            '<div class="fd-sm-foot"><span class="fd-sm-me"></span>' +
                '<a class="fd-sm-out" href="' + esc(B.urls.logout) + '">' + FI.app('signout', 18) + '<span>' + esc(L('start.sign_out', 'Sign out')) + '</span></a></div>';
        startMenu.querySelector('.fd-sm-me').textContent = B.me.name;
        var apps = startMenu.querySelector('.fd-sm-apps');
        APPS.forEach(function (a) {
            var b = h('button', 'fd-sm-app');
            b.type = 'button';
            b.innerHTML = FI.app(a.key, 26) + '<span></span>';
            b.querySelector('span').textContent = a.label();
            b.addEventListener('click', function () { closeStart(); a.run(); });
            apps.appendChild(b);
        });
        var mods = startMenu.querySelector('.fd-sm-mods');
        B.modules.forEach(function (m) {
            if (m.key === 'files') return;
            var a = h('a', 'fd-sm-mod');
            a.href = m.url;
            a.innerHTML = '<span class="waffle-module-icon ' + esc(m.key) + '"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' + m.icon + '</svg></span><span></span>';
            a.lastChild.textContent = m.name;
            mods.appendChild(a);
        });
        // "All modules" swaps the left column, as Windows' All apps does - 25-odd
        // modules under the apps made the menu taller than the screen.
        startMenu.querySelectorAll('.fd-sm-toggle').forEach(function (b) {
            b.addEventListener('click', function () {
                startMenu.querySelector('.fd-sm-pane-apps').hidden = b.dataset.to !== 'apps';
                startMenu.querySelector('.fd-sm-pane-mods').hidden = b.dataset.to !== 'mods';
            });
        });
        startMenu.querySelector('.fd-sm-search input').addEventListener('keydown', function (ev) {
            if (ev.key === 'Enter') {
                var q = this.value.trim();
                closeStart();
                openSearch();
                var w = WM.windows().filter(function (x) { return x.kind === 'search'; })[0];
                if (w) { var i = w.body.querySelector('input'); i.value = q; i.dispatchEvent(new Event('input')); }
            }
        });
        startMenu.hidden = false;
        startMenu.style.zIndex = 99500;
        startMenu.querySelector('.fd-sm-search input').focus();
        api('recent.php').then(function (r) {
            var box = startMenu.querySelector('.fd-sm-recent');
            if (!box) return;
            box.innerHTML = r.recent.length ? '' : '<div class="fd-muted fd-pad">' + esc(L('start.no_recent', 'Files you open, download or upload will appear here.')) + '</div>';
            r.recent.forEach(function (it) {
                var b = h('button', 'fd-sm-file');
                b.type = 'button';
                b.innerHTML = FI.file(it.name, 22) + '<span><span class="fd-sm-fname"></span><span class="fd-sm-fpath"></span></span>';
                b.querySelector('.fd-sm-fname').textContent = it.name;
                b.querySelector('.fd-sm-fpath').textContent = it.path;
                b.addEventListener('click', function () { closeStart(); viewFile(it.id); });
                box.appendChild(b);
            });
        }).catch(function () {});
    }
    startBtn.addEventListener('click', function () { startMenu.hidden ? openStart() : closeStart(); });
    document.addEventListener('pointerdown', function (ev) {
        if (!startMenu.hidden && !startMenu.contains(ev.target) && !startBtn.contains(ev.target)) closeStart();
    });
    document.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape' && !startMenu.hidden) closeStart();
        // The Windows key cannot be caught in a browser; Ctrl+Esc opens Start, as it always has.
        if (ev.key === 'Escape' && ev.ctrlKey) { ev.preventDefault(); startMenu.hidden ? openStart() : closeStart(); }
    });

    // ════════════════════════════════════════════════════════════════════════
    //  PHONES - the same folders as a plain list (no desktop below 768px)
    // ════════════════════════════════════════════════════════════════════════
    var Mobile = (function () {
        var box = document.getElementById('fdMobile');
        var cur = 0, data = null;
        /** Loads a folder into the phone list, falling back to the top level when it cannot be opened. */
        function load(id) {
            cur = id;
            box.innerHTML = '<div class="fd-pad fd-muted">' + esc(L('loading', 'Loading...')) + '</div>';
            api('list.php?folder=' + id).then(function (r) { data = r; render(); }).catch(function (e) { fail(e); if (id) load(0); });
        }
        /**
         * Draws the phone list of the current folder: a bar with back, upload and new folder, then its folders, files and shortcuts.
         */
        function render() {
            var d = data;
            var html = '<div class="fdm-bar">' +
                (d.folder ? '<button type="button" class="fdm-back" data-act="up">' + IC.back + '</button>' : '') +
                '<div class="fdm-title"></div>' +
                (d.folder && d.can.upload ? '<button type="button" class="fdm-btn" data-act="upload">' + IC.upload + '</button>' : '') +
                (d.can.upload ? '<button type="button" class="fdm-btn" data-act="newfolder">' + IC.newFolder + '</button>' : '') +
                '</div><div class="fdm-list">';
            d.folders.forEach(function (f) {
                html += '<button type="button" class="fdm-row" data-f="' + f.id + '">' + FI.folder(28) + '<span class="fdm-name">' + esc(f.name) +
                    (f.path ? '<span class="fdm-meta">' + esc(f.path) + '</span>' : '') + '</span></button>';
            });
            d.items.forEach(function (i) {
                html += '<button type="button" class="fdm-row" data-i="' + i.id + '">' + FI.file(i.name, 28) + '<span class="fdm-name">' + esc(i.name) +
                    '<span class="fdm-meta">' + esc(fmtSize(i.size) + ' - ' + fmtWhen(i.modified)) + '</span></span></button>';
            });
            (d.shortcuts || []).forEach(function (s) {
                html += '<button type="button" class="fdm-row" data-s="' + s.id + '">' + shortcutIcon(s.target_type, s.target_name, 28) + '<span class="fdm-name">' + esc(s.name) +
                    '<span class="fdm-meta">' + esc(L('sc.tip', 'Shortcut to {path}', { path: s.path })) + '</span></span></button>';
            });
            if (!d.folders.length && !d.items.length && !(d.shortcuts || []).length) {
                html += '<div class="fd-pad fd-muted">' + esc(d.folder ? L('ex.empty_folder', 'This folder is empty.') : L('ex.empty_root', 'Nothing has been shared with you yet.')) + '</div>';
            }
            box.innerHTML = html + '</div>';
            box.querySelector('.fdm-title').textContent = d.folder ? d.folder.name : L('app.documents', 'Documents');
        }
        box.addEventListener('click', function (ev) {
            var a = ev.target.closest('[data-act]');
            if (a) {
                if (a.dataset.act === 'up') load(data.folder.parent || 0);
                if (a.dataset.act === 'upload') Uploads.pick(cur);
                if (a.dataset.act === 'newfolder') {
                    WM.dialog({ title: L('ex.new_folder', 'New folder'), input: { value: L('ex.new_folder', 'New folder') },
                        buttons: [{ label: L('btn.create', 'Create'), value: true, primary: true }, { label: L('btn.cancel', 'Cancel'), value: false, cancel: true }] })
                        .then(function (r) { if (r.button) api('folder.php', { action: 'create', parent_id: cur, name: r.value }).then(function () { load(cur); }).catch(fail); });
                }
                return;
            }
            var f = ev.target.closest('[data-f]');
            if (f) { load(+f.dataset.f); return; }
            var sc = ev.target.closest('[data-s]');
            if (sc) {
                var s = (data.shortcuts || []).filter(function (x) { return x.id === +sc.dataset.s; })[0];
                if (s) openShortcutTarget(s, load);
                return;
            }
            var i = ev.target.closest('[data-i]');
            if (i) {
                var lvl = data.folder ? data.folder.level : 0;
                viewFile(+i.dataset.i);
            }
        });
        return { load: load, current: function () { return cur; } };
    })();

    // ── Start ──────────────────────────────────────────────────────────────
    renderDesktopIcons();
    loadDesktopShortcuts();
    var phone = window.matchMedia('(max-width: 768px)');
    if (phone.matches) Mobile.load(0);
    else new Explorer(0);
    phone.addEventListener && phone.addEventListener('change', function (e) { if (e.matches) Mobile.load(0); });

    // Uploads finishing refresh the phone list too.
    explorers.push({ onChanged: function () { if (phone.matches) Mobile.load(Mobile.current()); }, markCut: function () {} });

    // GH #303: files/?item=ID opens that file in the viewer - how a Files link on a task or
    // ticket opens. The viewer asks the server, so the folder's permissions, View only and
    // the watermark apply exactly as when it is opened from a folder.
    var deepItem = parseInt(new URLSearchParams(window.location.search).get('item') || '', 10);
    if (deepItem > 0) viewFile(deepItem);

    window.FilesDesktop = { explorer: function (id) { return new Explorer(id || 0); }, uploads: Uploads };
})();
