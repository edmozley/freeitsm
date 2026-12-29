/**
 * Knowledge Base JavaScript
 */

// API base path - can be overridden by page before loading this script
const API_BASE = window.API_BASE || 'api/';

let articles = [];
// Whether the first fetch has come back. An empty `articles` means both
// "nothing here" and "not asked yet", and only the first should ever draw an
// empty state — see renderArticleList().
let kbArticlesLoaded = false;
let tags = [];
let selectedTags = [];
let currentArticle = null;
let articleEditor = null;
let searchTimeout = null;
let activeTagFilters = [];
// GH #477: a search or tag filter is a question about the whole knowledge base - its
// answer is a ranked list, not a pruned tree. The words to highlight come from the server.
let kbQueryActive = false;
// GH #480: the Start view is showing (not a folder, not a search).
let kbStartActive = false;
const KB_OPEN_AT_KEY = 'knowledge_open_at';   // 'start' | '' (Home - today's behaviour)
let kbSearchTerms = [];
let isRecycleBinView = false;

// Folders. `activeFolder` is '' for every article, 'root' for the ones filed
// nowhere, or a folder id — three distinct states, which is why it is not a
// nullable number: "no filter" and "the folder that is not a row" are different
// questions and an empty value cannot mean both.
let kbFolders = [];
let activeFolder = '';
let kbRootArticleCount = 0;
// Whether the folder list has come back, successfully or not. The article-link
// handler waits on it before placing the article in the tree (#252).
let kbFoldersSettled = false;
// Whether this analyst may EDIT access, which is a stricter question than
// whether they may read a folder: anyone who could merely read one must not be
// able to hand it to somebody else.
let kbCanManagePerms = false;

// Initialize on page load
/*
 * GH #640: information classification - a label for what an article is, never a permission
 * (includes/knowledge/classifications.php). Loaded once; while it is switched off nothing about it
 * shows. The list may draw before this arrives, so it redraws once it has.
 */
let kbClass = { on: false, list: [], byId: {} };
let kbClassFilterValue = '';
async function loadClassifications() {
    try {
        const d = await (await fetch(API_BASE + 'classifications.php')).json();
        if (!d.success) return;
        kbClass = { on: !!d.on, list: d.classifications || [], byId: {} };
        kbClass.list.forEach(c => { kbClass.byId[c.id] = c; });
    } catch (e) { return; }
    const grp = document.getElementById('articleClassGroup');
    if (grp) grp.hidden = !kbClass.on;
    const sec = document.getElementById('kbClassSection');
    if (sec) sec.hidden = !kbClass.on;
    const f = document.getElementById('kbClassFilter');
    if (f && kbClass.on) {
        f.innerHTML = '<option value="">' + escapeHtml(window.t('knowledge.class.filter_any')) + '</option>'
            + kbClass.list.map(c => '<option value="' + c.id + '">' + escapeHtml(c.name) + '</option>').join('')
            + '<option value="none">' + escapeHtml(window.t('knowledge.class.filter_none')) + '</option>';
        f.onchange = () => { kbClassFilterValue = f.value; loadArticles(document.getElementById('articleSearch').value, activeTagFilters); };
    }
    if (typeof articles !== 'undefined' && articles.length) renderArticleList();
}
/** The editor's classification picker: the ones offered, plus the article's own even when switched off. */
function kbClassToControls(currentId) {
    const sel = document.getElementById('articleClass');
    if (!sel || !kbClass.on) return;
    const cur = currentId ? Number(currentId) : 0;
    sel.innerHTML = '<option value="">' + escapeHtml(window.t('knowledge.class.field_none')) + '</option>'
        + kbClass.list.filter(c => c.is_active || c.id === cur)
              .map(c => '<option value="' + c.id + '"' + (c.id === cur ? ' selected' : '') + '>' + escapeHtml(c.name) + '</option>').join('');
}
/** A classification badge for a list row (nothing while switched off or unclassified). */
function kbClassBadge(article) {
    if (!kbClass.on || !article.classification_id) return '';
    const c = kbClass.byId[Number(article.classification_id)];
    return c ? ' <span class="kb-class-badge kb-class-' + escapeHtml(c.colour) + '">' + escapeHtml(c.name) + '</span>' : '';
}

document.addEventListener('DOMContentLoaded', function() {
    loadClassifications();   // GH #640
    loadTags();
    loadFolders();
    loadBrowseModePreference();
    loadLayoutPreference();
    loadArticles();
    loadAnalysts();
    loadCompanies();
    const audienceSel = document.getElementById('articleAudience');
    if (audienceSel) {
        audienceSel.addEventListener('change', updateAudienceHint);
        updateAudienceHint();
    }
    // GH #480: open at Start if this analyst chose it - not when a link names an article or folder.
    (async () => {
        const p = new URLSearchParams(window.location.search);
        if (p.get('article') || p.get('id') || p.get('folder') || p.get('askai') || p.get('draft')) return;
        if (await kbGetOpenAt() === 'start') kbShowStart();
    })();
    initTinyMCE();
    initTagInput();
    initSidebarResize();
    loadSidebarModePreference();

    // Auto-open AI chat if redirected from Settings/Review
    const urlParams = new URLSearchParams(window.location.search);
    if (urlParams.get('askai') === '1') {
        // Strip only askai, not the whole querystring: `?article=N&askai=1` is a
        // legitimate combination, and blanking the search threw the article away
        // before the deep-link handler below ever looked at it.
        const url = new URL(window.location.href);
        url.searchParams.delete('askai');
        const qs = url.searchParams.toString();
        history.replaceState(null, '', url.pathname + (qs ? '?' + qs : ''));
        openAiChat();
    }
    if (urlParams.get('draft') === '1') kbOpenDraft();
});

/**
 * ?draft=1 - a new article drafted on another screen (the job log viewer's Write button,
 * Job-Logs-Design point 4). The draft comes through this browser's localStorage, never the
 * URL, so log text stays off the address bar and out of server logs. Read once and removed;
 * one older than five minutes is ignored (a stale draft must not surprise a later visit).
 * The content goes into the editor like typed text - saving sanitises it as always.
 */
function kbOpenDraft() {
    const url = new URL(window.location.href);
    url.searchParams.delete('draft');
    const qs = url.searchParams.toString();
    history.replaceState(null, '', url.pathname + (qs ? '?' + qs : ''));
    let draft = null;
    try {
        draft = JSON.parse(localStorage.getItem('freeitsm.kbDraft') || 'null');
        localStorage.removeItem('freeitsm.kbDraft');
    } catch (e) { draft = null; }
    openCreateArticle();
    if (!draft || typeof draft !== 'object' || !(Date.now() - (draft.ts || 0) < 5 * 60 * 1000)) return;
    document.getElementById('articleTitle').value = String(draft.title || '').slice(0, 255);
    if (Array.isArray(draft.tags)) { selectedTags = draft.tags.map(String).slice(0, 10); renderSelectedTags(); }
    // TinyMCE starts asynchronously: wait for it (up to ten seconds), then fill it.
    let tries = 0;
    const fill = () => {
        if (articleEditor && articleEditor.initialized) { articleEditor.setContent(String(draft.html || '')); return; }
        if (++tries < 100) setTimeout(fill, 100);
    };
    fill();
}

// ---------------------------------------------------------------------------
//  Visibility: which company owns an article, and who may read it
// ---------------------------------------------------------------------------

let kbCompanies = [];

/**
 * Companies this analyst can file an article against. Same source and
 * hide-unless-more-than-one idiom as the tickets/changes "Move to company"
 * pickers — on a single-company install the control never appears.
 */
async function loadCompanies() {
    const group = document.getElementById('articleCompanyGroup');
    try {
        const res = await fetch('../api/system/get_tenants.php?accessible=1');
        const data = await res.json();
        kbCompanies = (data.success && data.companies) ? data.companies : [];
    } catch (e) {
        kbCompanies = [];
    }
    if (!group) return;

    // One company (or none) => nothing to choose. Stay invisible at N=1.
    if (kbCompanies.length < 2) {
        group.style.display = 'none';
        return;
    }
    const select = document.getElementById('articleCompany');
    select.innerHTML = '<option value="">' + escapeHtml(window.t('knowledge.editor.company_shared')) + '</option>';
    kbCompanies.forEach(c => {
        const o = document.createElement('option');
        o.value = c.id;
        o.textContent = c.name;
        select.appendChild(o);
    });
    group.style.display = '';
}

/** What the editor's Documents panel last said about the Help Centre (GH #177), or null. */
let kbEditorHelpCentre = null;

/**
 * The editor shows the three stored audiences as TWO choices plus an opt-in
 * tickbox. This pair converts between the two shapes; nothing else in the
 * product knows the difference, because the stored value is unchanged.
 *
 *   internal  -> 'Analysts only',                 unticked
 *   customer  -> 'Analysts and signed-in...',     unticked
 *   public    -> 'Analysts and signed-in...',     TICKED
 */
function audienceFromControls() {
    const sel = document.getElementById('articleAudience');
    const pub = document.getElementById('articleAudiencePublic');
    const base = sel ? sel.value : 'internal';
    // ⚠️ Ticked only counts when the dropdown is already at 'customer'. The
    // stored values are a LADDER, and its guarantee is that a contradiction
    // cannot be expressed — "on the internet but not visible to analysts" must
    // stay unsayable. The tickbox is also disabled below, so this is the second
    // of two locks rather than the only one.
    return (base === 'customer' && pub && pub.checked) ? 'public' : base;
}

/**
 * Sets the audience dropdown and the public tickbox from a stored audience value ('public' becomes
 * 'customer' plus the tick), then refreshes the hint.
 */
function audienceToControls(stored) {
    const sel = document.getElementById('articleAudience');
    const pub = document.getElementById('articleAudiencePublic');
    const val = stored || 'internal';
    if (sel) sel.value = (val === 'public') ? 'customer' : val;
    if (pub) pub.checked = (val === 'public');
    updateAudienceHint();
}

/** Spell out what the chosen audience actually means, in the editor. */
function updateAudienceHint() {
    const sel  = document.getElementById('articleAudience');
    const hint = document.getElementById('audienceHint');
    const pub  = document.getElementById('articleAudiencePublic');
    if (!sel || !hint) return;

    // 'Analysts only' cannot also be on the internet. Rather than let someone
    // tick it and silently ignore them, the box is disabled and cleared — a
    // control that accepts input and discards it is worse than one that says no.
    if (pub) {
        const allowed = sel.value === 'customer';
        pub.disabled = !allowed;
        if (!allowed) pub.checked = false;
        const wrap = pub.closest('.kb-audience-public');
        if (wrap) wrap.classList.toggle('is-disabled', !allowed);
        const channels = document.getElementById('audiencePublicChannels');
        if (channels) channels.style.display = pub.checked ? '' : 'none';
    }

    hint.textContent = window.t('knowledge.editor.audience_hint_' + audienceFromControls());

    // GH #177: opening an article to customers also opens its documents. Said
    // here, at the moment of choosing, rather than discovered afterwards - but
    // only when it is a CHANGE (customers cannot read it yet) and there is
    // something shown to publish.
    const hc = kbEditorHelpCentre;
    if (hc && hc.ready && hc.shown > 0 && !hc.customer_facing && audienceFromControls() !== 'internal') {
        hint.textContent += ' ' + window.t('knowledge.editor.audience_docs_warning', { n: hc.shown });
    }
}

/** Put the two visibility controls back to the safe default (a new article). */
function resetVisibilityFields() {
    audienceToControls('internal');
    kbClassToControls(null);   // GH #640
    const co = document.getElementById('articleCompany');
    if (co) co.value = '';
    // A new article is created in whatever folder you are looking at — that is
    // what "New article" means while a folder is selected. 'root' and '' both
    // mean the top level here.
    const fo = document.getElementById('articleFolder');
    if (fo) fo.value = (activeFolder && activeFolder !== 'root') ? activeFolder : '';
}

/** The visibility half of a save payload. */
function visibilityPayload() {
    const co  = document.getElementById('articleCompany');
    const fo  = document.getElementById("articleFolder");
    const out = { audience: audienceFromControls() };
    // GH #640: only while classification is on - an editor that is not showing it must not clear it.
    const cl = document.getElementById('articleClass');
    if (cl && kbClass.on) out.classification_id = cl.value === '' ? null : parseInt(cl.value, 10);
    // Sent only when the picker exists, so an install whose page predates it
    // cannot post folder_id: null on every save and quietly unfile everything.
    if (fo) out.folder_id = fo.value === "" ? null : parseInt(fo.value, 10);
    // Only send a company when the picker is actually in play; otherwise a
    // single-company install would post an empty string on every save.
    if (co && kbCompanies.length >= 2) {
        out.tenant_id = co.value || null;
    }
    return out;
}

// Load analysts for owner dropdown
async function loadAnalysts() {
    try {
        const response = await fetch(API_BASE + 'get_analysts.php');
        const data = await response.json();

        if (data.success) {
            const select = document.getElementById('articleOwner');
            if (select) {
                // Keep the first "no owner" option
                select.innerHTML = '<option value="">' + escapeHtml(window.t('knowledge.editor.owner_none')) + '</option>';
                data.analysts.forEach(analyst => {
                    const option = document.createElement('option');
                    option.value = analyst.id;
                    option.textContent = analyst.name;
                    select.appendChild(option);
                });
            }
        }
    } catch (error) {
        console.error('Error loading analysts:', error);
    }
}

// Initialize TinyMCE editor
function initTinyMCE() {
    // Match the editor chrome + content area to the active palette. TinyMCE ships
    // its own skins (the editor renders in an iframe), so we use the bundled
    // oxide-dark UI skin + dark content CSS rather than CSS overrides. Switching
    // palette reloads the page, so this runs fresh with the right data-theme.
    // TinyMCE ships only a light + a dark skin, so we pick by the palette's
    // declared mode (data-theme-mode on <html>) — any new palette works with no
    // change here. Same approach as the tickets reply editor (inbox.js).
    const isDark = (document.documentElement.getAttribute('data-theme-mode') || 'light') === 'dark';

    tinymce.init({
        // Plugins and skins load without the page's ?v=, so a browser could pair a new
        // editor with old cached plugins after an update. TinyMCE's own version stamps them.
        cache_suffix: '?v=' + tinymce.majorVersion + '.' + tinymce.minorVersion,
        selector: '#articleBody',
        license_key: 'gpl',
        height: 400,
        menubar: true,
        skin: isDark ? 'oxide-dark' : 'oxide',
        content_css: isDark ? 'dark' : 'default',
        plugins: [
            'advlist', 'autolink', 'lists', 'link', 'image', 'charmap', 'preview',
            'anchor', 'searchreplace', 'visualblocks', 'code', 'fullscreen',
            'insertdatetime', 'media', 'table', 'help', 'wordcount', 'codesample'
        ],
        toolbar: 'undo redo | blocks | ' +
            'bold italic forecolor backcolor | alignleft aligncenter ' +
            'alignright alignjustify | bullist numlist outdent indent | ' +
            'link image' + (kbCanFilesPicture() ? ' filespicture' : '') + ' table | codesample code | removeformat | help | fullscreen',
        // TinyMCE places its browse button beside the Link dialog's URL field.
        // Only links get a picker; image and media dialogs keep their own flow.
        file_picker_types: 'file',
        file_picker_callback: function(callback, value, meta) {
            if (meta.filetype !== 'file') return;
            // assets/js/kb-article-link-picker.js, shared with the task description.
            kbOpenArticleLinkPicker(articleEditor, callback, meta, {
                api: API_BASE,
                href: article => '?article=' + article.id,
                place: article => article.folder_id == null ? window.t('knowledge.list.unfiled')
                    : folderPath(article.folder_id).map(folder => folder.name).join(' › ')
            });
        },
        // GH #391: the image dialog's Upload tab - choose a picture from your computer.
        // It is embedded in the article exactly as a pasted or dragged-in picture always
        // was (TinyMCE sends those through this same handler), but a large photo is
        // first scaled down so an article does not carry megabytes of camera image.
        images_upload_handler: blobInfo => kbEmbedImage(blobInfo.blob()),
        codesample_languages: [
            { text: 'PowerShell', value: 'powershell' },
            { text: 'Bash/Shell', value: 'bash' },
            { text: 'Command Prompt', value: 'batch' },
            { text: 'JavaScript', value: 'javascript' },
            { text: 'HTML/XML', value: 'markup' },
            { text: 'CSS', value: 'css' },
            { text: 'SQL', value: 'sql' },
            { text: 'Python', value: 'python' },
            { text: 'C#', value: 'csharp' },
            { text: 'JSON', value: 'json' },
            { text: 'Plain Text', value: 'plaintext' }
        ],
        // The `pointer: coarse` block is the one thing mobile.css cannot do
        // from outside: TinyMCE renders into an IFRAME, so no rule in our
        // stylesheet reaches this text. It has to be 16px on a touch device —
        // iOS zooms in on focus for anything smaller, which on a full-screen
        // mobile editor spills the layout wide and makes Safari reflow the
        // whole page to desktop width, switching every mobile rule off. Keyed
        // on the pointer rather than a width so a desktop browser resized
        // narrow is unaffected. Same single justified edit inbox.js took (#766).
        content_style: 'body { font-family: Segoe UI, Tahoma, Geneva, Verdana, sans-serif; font-size: 14px; line-height: 1.6; }' +
                       ' @media (pointer: coarse) { body { font-size: 16px; } }',
        /**
         * TinyMCE setup hook - keeps a reference to the editor, toggles the kb-editor-fullscreen body class
         * with full screen, and lets Esc leave full screen.
         */
        setup: function(editor) {
            articleEditor = editor;
            // GH #424: a picture from Files, put in as a copy - see kbInsertPictureFromFiles().
            if (kbCanFilesPicture()) {
                editor.ui.registry.addButton('filespicture', {
                    icon: 'gallery',
                    tooltip: window.t('knowledge.editor.picture_from_files'),
                    onAction: kbInsertPictureFromFiles
                });
            }
            // Full screen (the button by Save): lift the editor above the app's
            // own fixed layers while it is on - see knowledge.css.
            editor.on('FullscreenStateChanged', function(e) {
                document.body.classList.toggle('kb-editor-fullscreen', !!e.state);
            });
            // Esc comes back out. TinyMCE has no key for that itself; the
            // toolbar button and View -> Fullscreen do the same.
            editor.on('keydown', function(e) {
                if (e.key === 'Escape' && kbEditorIsFullScreen()) {
                    e.preventDefault();
                    editor.execCommand('mceFullScreen');
                }
            });
        }
    });
}

/** The longest side, in pixels, a picture is scaled down to before it is embedded. */
const KB_IMAGE_MAX_SIDE = 1600;
/** The most a picture may weigh once embedded (base64 adds a third). */
const KB_IMAGE_MAX_BYTES = 3 * 1024 * 1024;

/**
 * A picture chosen in the image dialog (or pasted / dragged in) as a data: URL for the
 * article (GH #391). PNG, JPEG, GIF and WebP only. Larger than KB_IMAGE_MAX_SIDE on its
 * longest side: scaled down (a GIF is left alone, so an animation keeps moving).
 * Rejects - TinyMCE shows the message - when it is not a picture or still too big.
 *
 * @param {Blob} blob  the file
 * @returns {Promise<string>} the data: URL to put in the article
 */
function kbEmbedImage(blob) {
    const t = (k, fallback) => { const v = window.t ? window.t('knowledge.editor.' + k) : ''; return v && v !== 'knowledge.editor.' + k ? v : fallback; };
    const read = b => new Promise((ok, bad) => { const r = new FileReader(); r.onload = () => ok(r.result); r.onerror = () => bad(t('image_unreadable', 'That picture could not be read.')); r.readAsDataURL(b); });
    const fits = url => url.length <= KB_IMAGE_MAX_BYTES * 4 / 3 ? url : Promise.reject(t('image_too_big', 'That picture is too large to add, even scaled down. Try a smaller one.'));
    if (!/^image\/(png|jpe?g|gif|webp)$/.test(blob.type)) {
        return Promise.reject(t('image_type', 'Choose a PNG, JPEG, GIF or WebP picture.'));
    }
    if (blob.type === 'image/gif') return read(blob).then(fits);
    return read(blob).then(url => new Promise((ok, bad) => {
        const img = new Image();
        img.onload = () => {
            const scale = Math.min(1, KB_IMAGE_MAX_SIDE / Math.max(img.naturalWidth, img.naturalHeight));
            if (scale === 1) { ok(url); return; }
            const c = document.createElement('canvas');
            c.width = Math.round(img.naturalWidth * scale);
            c.height = Math.round(img.naturalHeight * scale);
            c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
            // A PNG may be transparent (a diagram, a screenshot of a window), so it stays PNG.
            ok(blob.type === 'image/png' ? c.toDataURL('image/png') : c.toDataURL('image/jpeg', 0.85));
        };
        img.onerror = () => bad(t('image_unreadable', 'That picture could not be read.'));
        img.src = url;
    })).then(fits);
}

/** May this analyst pick from Files here? (Files on, their access, the picker loaded.) */
function kbCanFilesPicture() {
    return !!(window.KB_CAN_FILES && window.FilesPicker);
}

/**
 * Insert picture from Files (GH #424). The Files picker, pictures only, opens; the chosen
 * picture goes into the article AS A COPY - scaled and capped exactly as a picture chosen
 * from the computer (kbEmbedImage()). Not a link: most readers of an article (other
 * analysts, portal users) cannot open the Files folder it came from, so a linked picture
 * would be blank for them. Copy needs Download on the folder, as everywhere in Files.
 */
function kbInsertPictureFromFiles() {
    const T = k => window.t('knowledge.editor.' + k);
    const bookmark = articleEditor ? articleEditor.selection.getBookmark(2, true) : null;
    FilesPicker.open({
        mode: 'copy', accept: 'image',
        title: T('picture_from_files_title'), copyLabel: T('picture_insert'), copyTip: T('picture_insert_tip'),
        onPick: async function (itemId, how, name, picked) {
            try {
                const r = await fetch((window.KB_BASE || '../') + 'api/files/download.php?id=' + encodeURIComponent(itemId), { credentials: 'same-origin' });
                if (!r.ok) throw new Error(T('picture_files_failed'));
                // Downloads come as application/octet-stream: the type Files stored decides.
                const ext = String(name || '').split('.').pop().toLowerCase();
                const type = picked && picked.mime ? picked.mime : ({ png: 'image/png', jpg: 'image/jpeg', jpeg: 'image/jpeg', gif: 'image/gif', webp: 'image/webp' }[ext] || '');
                const blob = new Blob([await r.blob()], { type });
                const url = await kbEmbedImage(blob);
                if (bookmark) articleEditor.selection.moveToBookmark(bookmark);
                const alt = String(name || '').replace(/\.[a-z0-9]+$/i, '');
                articleEditor.insertContent('<img src="' + url + '" alt="' + articleEditor.dom.encode(alt) + '">');
                articleEditor.focus();
            } catch (e) {
                showToast(typeof e === 'string' ? e : (e && e.message) || T('picture_files_failed'), 'error');
            }
        }
    });
}

/** Just the editor, filling the screen - TinyMCE's own fullscreen plugin. */
function kbEditorFullScreen() {
    if (!articleEditor) return;
    if (!kbEditorIsFullScreen()) articleEditor.execCommand('mceFullScreen');
    articleEditor.focus();
}

/** Returns true when the article editor is currently in TinyMCE's full-screen mode. */
function kbEditorIsFullScreen() {
    return !!(articleEditor && articleEditor.plugins.fullscreen && articleEditor.plugins.fullscreen.isFullscreen());
}

// GH #476: Esc closes the topmost Knowledge dialog (History, Permissions, Move, Tags, Share by
// email, ...) by clicking its own Close or Cancel, the first secondary button in its footer, so it
// tidies up exactly as a click does. Capture phase: with a dialog open, the list behind must not
// also take the Esc (clearing a selection). Not while a TinyMCE dialog or menu, or a showConfirm()
// question on top of the dialog, is open: Esc belongs to that first.
document.addEventListener('keydown', function(e) {
    if (e.key !== 'Escape' || document.querySelector('.tox-dialog, .tox-menu, .fitsm-confirm-overlay.active')) return;
    const modal = Array.from(document.querySelectorAll('.modal.active')).pop();
    const close = modal && modal.querySelector('.modal-footer .btn-secondary');
    if (!close) return;
    e.preventDefault();
    e.stopPropagation();
    close.click();
}, true);

// When a Knowledge dialog closes (Esc, Close, Cancel or its own action), the focus goes back to what
// opened it, so a keyboard user carries on from there rather than from the top of the page. Recorded
// per dialog as it opens, so a dialog opened from another one returns into that one. Only when the
// focus was in the dialog or nowhere, and only to something still on the page: a close that moved the
// focus on purpose, or an opener that has gone (a right-click menu, a redrawn list), is left alone.
const kbDialogOpeners = new WeakMap();
const kbDialogFocus = new MutationObserver(changes => changes.forEach(({ target: modal }) => {
    const focused = document.activeElement;
    if (modal.classList.contains('active')) {
        if (!kbDialogOpeners.has(modal) && focused && focused !== document.body && !modal.contains(focused)) {
            kbDialogOpeners.set(modal, focused);
        }
        return;
    }
    const opener = kbDialogOpeners.get(modal);
    kbDialogOpeners.delete(modal);
    if (opener && opener.isConnected && (!focused || focused === document.body || modal.contains(focused))) opener.focus();
}));
document.querySelectorAll('.modal').forEach(m => kbDialogFocus.observe(m, { attributes: true, attributeFilter: ['class'] }));

// Esc with the focus on the toolbar or a menu rather than in the text. Not
// while one of TinyMCE's own dialogs is open: Esc belongs to that first.
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape' && kbEditorIsFullScreen() && !document.querySelector('.tox-dialog, .tox-menu')) {
        articleEditor.execCommand('mceFullScreen');
    }
});

// Initialize tag input functionality
function initTagInput() {
    const tagInput = document.getElementById('tagInput');

    tagInput.addEventListener('keydown', function(e) {
        if (e.key === 'Enter' || e.key === ',') {
            e.preventDefault();
            addTag(this.value.trim());
            this.value = '';
            hideSuggestions();
        } else if (e.key === 'Backspace' && this.value === '' && selectedTags.length > 0) {
            removeTag(selectedTags[selectedTags.length - 1]);
        }
    });

    tagInput.addEventListener('input', function() {
        const query = this.value.trim();
        if (query.length > 0) {
            showTagSuggestions(query);
        } else {
            hideSuggestions();
        }
    });

    tagInput.addEventListener('blur', function() {
        setTimeout(hideSuggestions, 200);
    });
}

// Load all tags
// Per-analyst sidebar visibility preference — 'always' (default) keeps the
// 280px sidebar pinned open; 'hover' collapses it to a thin 16px hot-zone
// that expands when the cursor approaches. CSS does the actual sliding via
// the .sidebar-hover class on .knowledge-container. Pattern mirrors the
// Process Mapper module (#324). Set under Knowledge → Settings → Left panel.
const KB_SIDEBAR_MODE_KEY = 'knowledge_sidebar_mode';

/** Sizes the folder panel without reloading its contents; follows the ticket-table divider. */
function initSidebarResize() {
    const container = document.querySelector('.knowledge-container');
    const splitter = document.getElementById('kbSidebarResize');
    if (!container || !splitter) return;
    const storageKey = 'knowledge_sidebar_width';
    let preferredWidth = 280, drag = null;
    // TRAP: blocked browser storage must not disable the panel or its resize control.
    try {
        const saved = Number(localStorage.getItem(storageKey));
        if (Number.isFinite(saved) && saved >= 200 && saved <= 560) preferredWidth = saved;
    } catch (e) { /* keep the default for this visit */ }
    const maximum = () => Math.max(200, Math.min(560, Math.floor(container.clientWidth / 2)));
    const clamp = width => Math.round(Math.max(200, Math.min(maximum(), width)));
    // Saved once a drag ends (and on each key press) - not on every pointermove, which is dozens of writes a drag.
    const save = () => {
        try { localStorage.setItem(storageKey, String(preferredWidth)); } catch (e) { /* kept for this visit */ }
    };
    const stop = () => {
        if (!drag) return;
        const id = drag.id;
        drag = null;
        save();
        container.classList.remove('kb-sidebar-resizing');
        if (splitter.hasPointerCapture(id)) splitter.releasePointerCapture(id);
    };
    const layout = () => {
        const width = clamp(preferredWidth);
        container.style.setProperty('--kb-sidebar-width', width + 'px');
        splitter.setAttribute('aria-valuemin', '200');
        splitter.setAttribute('aria-valuemax', String(maximum()));
        splitter.setAttribute('aria-valuenow', String(width));
        if (!matchMedia('(min-width: 769px)').matches) stop();
    };
    const setWidth = width => {
        preferredWidth = clamp(width);
        layout();
    };
    splitter.addEventListener('keydown', event => {
        const current = Number(splitter.getAttribute('aria-valuenow'));
        const widths = {ArrowLeft: current - 24, ArrowRight: current + 24, Home: 200, End: maximum()};
        if (!(event.key in widths)) return;
        event.preventDefault();
        setWidth(widths[event.key]);
        save();
    });
    splitter.addEventListener('pointerdown', event => {
        if (event.button !== 0 || drag) return;
        drag = {id: event.pointerId, x: event.clientX, width: Number(splitter.getAttribute('aria-valuenow'))};
        splitter.setPointerCapture(event.pointerId);
        container.classList.add('kb-sidebar-resizing');
        event.preventDefault();
    });
    splitter.addEventListener('pointermove', event => {
        if (drag && event.pointerId === drag.id) setWidth(drag.width + event.clientX - drag.x);
    });
    ['pointerup', 'pointercancel', 'lostpointercapture'].forEach(type => splitter.addEventListener(type, stop));
    window.addEventListener('blur', stop);
    new ResizeObserver(layout).observe(container);
    layout();
}

/**
 * WHERE you browse folders. Per analyst, like the sidebar mode above.
 *
 *   'panel'    (default) the tree lives in the left panel and the main pane
 *              shows a flat list at "All articles" — the behaviour that has
 *              always existed.
 *   'explorer' the tree section is taken OUT of the left panel and the main
 *              pane does the browsing: top-level folders at "All articles",
 *              then in and out with the breadcrumb.
 *
 * A preference rather than a toggle in the toolbar, matching how the left panel
 * itself is configured — and because it is a working style, not something you
 * flip twice an hour. Ed's reason for wanting it is the one that decides the
 * default: the left panel already carries search, folders, tags, three buttons
 * and the bin, and folders are the newest and largest addition to it. Moving
 * them out is a choice, not an improvement everyone wants, so 'panel' stays the
 * default and nobody's screen changes without them asking.
 */
const KB_BROWSE_MODE_KEY = 'knowledge_browse_mode';
let kbBrowseMode = 'panel';

/**
 * HOW the main pane draws things: 'list' (default) | 'cards' | 'tree'.
 *
 * I argued against offering three layouts, on the grounds that "details" and
 * "tree" already existed as the list and the left panel. Ed asked for them in
 * the MAIN PANE twice, having used the thing, and that settles it — the
 * argument was about duplication in a 280px strip, and the main pane is where
 * the room is. Recorded because the reasoning against is still on the wiki and
 * a later reader deserves to know it was overtaken rather than forgotten.
 *
 *   list   full-width rows with a preview. What has always existed.
 *   cards  a grid, matching the System landing page — many titles at a glance,
 *          which is what you want when you know roughly what you are after.
 *   tree   folders expanded in place with their articles inside, so the whole
 *          shape is visible at once rather than one level at a time.
 *
 * A toggle in the header rather than only a setting: unlike where you browse,
 * this is something people genuinely flip during a session. It still persists,
 * so it is not forgotten between visits.
 */
const KB_LAYOUT_KEY = 'knowledge_main_layout';
let kbLayout = 'list';

/** Loads the analyst's browse-mode preference ('panel' or 'explorer', defaulting to 'panel') and applies it. */
async function loadBrowseModePreference() {
    try {
        const r = await fetch('../api/system/get_user_preference.php?key=' + encodeURIComponent(KB_BROWSE_MODE_KEY), { credentials: 'same-origin' });
        const d = await r.json();
        kbBrowseMode = (d.success && d.value === 'explorer') ? 'explorer' : 'panel';
    } catch (e) {
        kbBrowseMode = 'panel';
    }
    applyBrowseMode();
}

/**
 * Loads the analyst's saved main-pane layout (list, cards, tree or details) and applies it,
 * re-fetching the articles first for the tree.
 */
async function loadLayoutPreference() {
    try {
        const r = await fetch('../api/system/get_user_preference.php?key=' + encodeURIComponent(KB_LAYOUT_KEY), { credentials: 'same-origin' });
        const d = await r.json();
        kbLayout = (d.success && ['list', 'cards', 'tree', 'details'].includes(d.value)) ? d.value : 'list';
    } catch (e) {
        kbLayout = 'list';
    }
    // ⚠️ The first fetch may already have gone out while this was still in
    // flight, and it would have asked for the top level only — which the tree
    // cannot draw from. Re-fetch once, and only for the tree, where the whole
    // shape is the point.
    if (kbLayout === 'tree') {
        const box = document.getElementById('articleSearch');
        loadArticles(box ? box.value : '', activeTagFilters).then(() => applyLayout(false));
        return;
    }
    applyLayout(false);
}

/**
 * Highlights the active layout button, redraws the article list, and saves the layout as a user
 * preference when save is true.
 */
function applyLayout(save) {
    document.querySelectorAll('.kb-layout-btn').forEach(b => {
        b.classList.toggle('active', b.dataset.layout === kbLayout);
    });
    if (typeof articles !== 'undefined') renderArticleList();
    if (save) {
        fetch('../api/system/set_user_preference.php', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ key: KB_LAYOUT_KEY, value: kbLayout })
        }).catch(() => { /* the layout still changed; only the memory of it failed */ });
    }
}

/**
 * Switches the main pane to another layout; tree and details reset to "All articles" and reload the
 * unfiltered list before applying, and leaving the tree reloads too (GH #473).
 */
function setLayout(mode) {
    if (!['list', 'cards', 'tree', 'details'].includes(mode)) return;
    const leavingTree = kbLayout === 'tree' && mode !== 'tree';
    kbLayout = mode;
    // The tree draws the WHOLE shape, so it needs every folder's articles rather
    // than the one folder currently selected. Reload unfiltered when switching
    // into it, or it would show a tree containing one branch.
    if (mode === 'tree' || mode === 'details') {
        activeFolder = '';
        renderBreadcrumb();
        loadArticles(document.getElementById('articleSearch').value, activeTagFilters).then(() => applyLayout(true));
        return;
    }
    // GH #473: the tree loaded every article in the knowledge base. List and Cards show only the
    // current folder's (the top level at "All articles"), so reload rather than draw the tree's set.
    if (leavingTree) {
        loadArticles(document.getElementById('articleSearch').value, activeTagFilters).then(() => applyLayout(true));
        return;
    }
    applyLayout(true);
}

/**
 * The Details table — Explorer's, with columns you can sort.
 *
 * Folders come FIRST and stay first whatever the sort, exactly as Explorer does:
 * they are containers rather than a kind of file, and mixing them into a sort by
 * date would scatter the way into the tree through the middle of the list.
 *
 * Sorting is done here rather than by re-querying: the rows are already loaded
 * and already permission-filtered, so a round trip would add latency and a
 * second place for the rules to be got wrong.
 */
let kbDetailsSort = { col: 'title', dir: 1 };

/** Sorts the Details table by the clicked column, reversing the direction when the same column is clicked again. */
function kbSortDetails(col) {
    kbDetailsSort = (kbDetailsSort.col === col)
        ? { col: col, dir: -kbDetailsSort.dir }
        : { col: col, dir: 1 };
    renderArticleList();
}

/**
 * Builds the HTML for the Details table - the subfolders of the current folder first, then the
 * articles sorted by the chosen column.
 */
function renderDetailsLayout() {
    const folders = (activeFolder === 'root') ? []
        : kbFolders.filter(f => activeFolder === ''
            ? f.parent_id === null
            : String(f.parent_id) === String(activeFolder));

    const dir = kbDetailsSort.dir;
    /** Returns the sort key for an article in the given Details column. */
    const val = (a, col) => {
        if (col === 'modified') return a.modified_datetime || '';
        if (col === 'author')   return (a.author_name || '').toLowerCase();
        if (col === 'tags')     return (a.tags || []).length;
        return (a.title || '').toLowerCase();
    };
    const rows = articles.slice().sort((x, y) => {
        const a = val(x, kbDetailsSort.col), b = val(y, kbDetailsSort.col);
        return (a < b ? -1 : a > b ? 1 : 0) * dir;
    });

    /** Returns the up or down arrow for the column currently sorted on, or nothing for the others. */
    const arrow = c => kbDetailsSort.col === c ? (dir === 1 ? ' ▲' : ' ▼') : '';
    const head = `
        <div class="kb-details-row kb-details-head">
            <span></span>
            <span class="kb-details-name" onclick="kbSortDetails('title')">${escapeHtml(window.t('knowledge.details.name'))}${arrow('title')}</span>
            <span class="kb-details-author" onclick="kbSortDetails('author')">${escapeHtml(window.t('knowledge.details.author'))}${arrow('author')}</span>
            <span class="kb-details-date" onclick="kbSortDetails('modified')">${escapeHtml(window.t('knowledge.details.modified'))}${arrow('modified')}</span>
            <span class="kb-details-tags" onclick="kbSortDetails('tags')">${escapeHtml(window.t('knowledge.details.tags'))}${arrow('tags')}</span>
        </div>`;

    const folderRows = folders.map(f => `
        <div class="kb-details-row kb-details-folder" onclick="selectFolder('${f.id}')"
             draggable="true" ondragstart="kbDragStart(event, 'folder', ${f.id})" ondragend="kbDragEnd()"
             ondragover="kbDragOver(event)" ondragleave="kbDragLeave(event)" ondrop="kbDrop(event, ${f.id})"
             data-folder="${f.id}"
             oncontextmenu="kbContextMenu(event, 'folder', ${f.id}, ${jsAttr(f.name)})">
            <span></span>
            <span class="kb-details-name">📁 ${escapeHtml(f.name)}${Number(f.inherits) === 0 ? ' 🔒' : ''}
                <span class="kb-folder-count">${(n => n + ' ' + escapeHtml(window.t(
                    n === 1 ? 'knowledge.folders.item_one' : 'knowledge.folders.items')))(folderTotal(f))}</span></span>
            <span class="kb-details-author">—</span>
            <span class="kb-details-date">—</span>
            <span class="kb-details-tags"></span>
        </div>`).join('');

    const articleRows = rows.map(a => `
        <div class="kb-details-row" onclick="kbRowClick(event, ${a.id})"
             data-article="${a.id}"
             draggable="true" ondragstart="kbDragStart(event, 'article', ${a.id})" ondragend="kbDragEnd()"
             oncontextmenu="kbContextMenu(event, 'article', ${a.id}, ${jsAttr(a.title)})">
            ${kbSelectBox(a.id)}
            <span class="kb-details-name">📄 ${kbRowIsShortcut(a.id) ? '↗ ' : ''}${Number(a.inherit_permissions) === 0 ? '🔒 ' : ''}${escapeHtml(a.title)}${Number(a.is_published) === 0 ? ' <span class="kb-draft-badge">' + escapeHtml(window.t('knowledge.detail.draft')) + '</span>' : ''}${kbStateBadges(a)}</span>
            <span class="kb-details-author">${escapeHtml(a.author_name || '')}</span>
            <span class="kb-details-date">${formatDate(a.modified_datetime)}</span>
            <span class="kb-details-tags">${(a.tags || []).map(t => `<span class="article-tag">${escapeHtml(t.name)}</span>`).join('')}</span>
        </div>`).join('');

    if (!folderRows && !articleRows) {
        return `<div class="no-results">${escapeHtml(window.t(
            activeFolder === '' ? 'knowledge.list.no_articles' : 'knowledge.folders.empty'))}</div>`;
    }
    return head + folderRows + articleRows;
}

/**
 * The whole shape at once: every folder, expanded, with its articles inside.
 *
 * Built from what is already loaded rather than from a new endpoint — the tree
 * comes from loadFolders() and the articles from the unfiltered list, both of
 * which are already filtered to what this analyst may see. A second endpoint
 * would be a second place for the permission rules to be got wrong.
 */
function renderTreeLayout() {
    // ⚠️ ALPHABETICAL, and by NAME rather than by whatever order the list
    // happened to arrive in. The articles come back newest-first, which is right
    // for a list you are scanning for recent work and wrong for a tree, where
    // you are looking for a particular thing by its name.
    //
    // localeCompare with numeric:true so "Step 2" sorts before "Step 10" rather
    // than after it — the ordering people actually expect of names with numbers.
    const byName = (a, b) => String(a).localeCompare(String(b), undefined, { numeric: true, sensitivity: 'base' });

    const byFolder = {};
    for (const a of articles) {
        const k = a.folder_id === null ? 'root' : String(a.folder_id);
        (byFolder[k] = byFolder[k] || []).push(a);
    }
    for (const k of Object.keys(byFolder)) {
        byFolder[k].sort((x, y) => byName(x.title, y.title));
    }

    /** Builds one article row of the tree layout, indented for its depth. */
    const article = (a, depth) => `
        <div class="kb-tree-article" style="padding-left:${10 + depth * 18}px" onclick="kbRowClick(event, ${a.id})"
             data-article="${a.id}"
             draggable="true" ondragstart="kbDragStart(event, 'article', ${a.id})" ondragend="kbDragEnd()"
             oncontextmenu="kbContextMenu(event, 'article', ${a.id}, ${jsAttr(a.title)})">
            ${kbSelectBox(a.id)}
            <span class="kb-tree-icon">📄</span>
            <span class="kb-tree-label">${Number(a.inherit_permissions) === 0 ? '🔒 ' : ''}${escapeHtml(a.title)}</span>
        </div>`;

    let html = '';
    // GH #464: Collapse all / Expand all above the tree, when there are folders to fold.
    if (kbFolders.length) {
        html += `<div class="kb-tree-tools">
            <button type="button" class="kb-tree-tool" data-tree-tool="collapse" onclick="kbTreeCollapseAll()">${escapeHtml(window.t('knowledge.tree.collapse_all'))}</button>
            <button type="button" class="kb-tree-tool" data-tree-tool="expand" onclick="kbTreeExpandAll()">${escapeHtml(window.t('knowledge.tree.expand_all'))}</button>
        </div>`;
    }
    /**
     * Walks the folder tree from a parent, adding each folder row (alphabetical) followed by its
     * subfolders and then its own articles - unless the folder is collapsed (GH #464).
     */
    const walk = (parent, depth) => {
        for (const f of kbFolders.filter(x => x.parent_id === parent).sort((a, b) => byName(a.name, b.name))) {
            const hasKids = kbFolders.some(x => x.parent_id === f.id) || (byFolder[String(f.id)] || []).length > 0;
            const open = !kbTreeCollapsed.has(String(f.id));
            // A button of its own, so folding never selects the folder, opens anything or
            // ticks a box - and Tab, Enter and Space reach it like any other control.
            const toggle = hasKids
                ? `<button type="button" class="kb-tree-toggle" data-tree-toggle="${f.id}" aria-expanded="${open}"
                           aria-label="${escapeHtml(window.t(open ? 'knowledge.tree.collapse' : 'knowledge.tree.expand', { name: f.name }))}"
                           onclick="event.stopPropagation(); kbToggleTreeFolder('${f.id}')"></button>`
                : '<span class="kb-tree-toggle-gap"></span>';
            html += `
                <div class="kb-tree-folder${String(activeFolder) === String(f.id) ? ' active' : ''}" style="padding-left:${10 + depth * 18}px"
                     draggable="true" ondragstart="kbDragStart(event, 'folder', ${f.id})" ondragend="kbDragEnd()"
                     ondragover="kbDragOver(event)" ondragleave="kbDragLeave(event)" ondrop="kbDrop(event, ${f.id})"
                     data-folder="${f.id}" onclick="selectFolder('${f.id}')"
                     oncontextmenu="kbContextMenu(event, 'folder', ${f.id}, ${jsAttr(f.name)})">
                    ${toggle}
                    <span class="kb-tree-icon">📁</span>
                    <span class="kb-tree-label">${escapeHtml(f.name)}${Number(f.inherits) === 0 ? ' 🔒' : ''}</span>
                    <span class="kb-folder-count">${folderTotal(f)}</span>
                </div>`;
            if (!open) continue;
            // ⚠️ SUBFOLDERS BEFORE DOCUMENTS. This was the other way round, so a
            // folder's articles came first and its subfolders appeared below
            // them — which puts the way FURTHER IN underneath the contents of
            // where you already are, and is not what any file browser does.
            walk(f.id, depth + 1);
            for (const a of (byFolder[String(f.id)] || [])) html += article(a, depth + 1);
        }
    };
    walk(null, 0);

    // Articles filed nowhere belong at the bottom, not silently omitted — the
    // tree is meant to show everything, and "everything except the unfiled ones"
    // is exactly the sort of quiet gap that makes people distrust a view.
    for (const a of (byFolder['root'] || [])) html += article(a, 0);

    return html || `<div class="no-results">${escapeHtml(window.t('knowledge.list.no_articles'))}</div>`;
}

/**
 * GH #464: which folders are folded in the Tree layout, by id. Everything starts open, as
 * the tree always has. Kept in this browser between visits - a convenience, so it never
 * needs the server, and an id that no longer exists is simply never asked about.
 *
 * TRAP: a collapsed folder's articles are left OUT of the page rather than hidden. The
 * selection (Shift-click ranges, Ctrl+A) reads the rows on screen - kbVisibleArticleIds() -
 * so an article you cannot see can never be swept into a bulk move.
 */
const KB_TREE_COLLAPSED_KEY = 'knowledge_tree_collapsed';
const kbTreeCollapsed = new Set((() => {
    try { const v = JSON.parse(localStorage.getItem(KB_TREE_COLLAPSED_KEY) || '[]'); return Array.isArray(v) ? v.map(String) : []; }
    catch (e) { return []; }
})());

/** Remembers the folded folders in this browser; a private window that refuses is fine. */
function kbSaveTreeCollapsed() {
    try { localStorage.setItem(KB_TREE_COLLAPSED_KEY, JSON.stringify(Array.from(kbTreeCollapsed))); } catch (e) { /* not remembered */ }
}

/**
 * Redraws the tree in place - same filters, same selection, same scroll - and puts the
 * keyboard focus back on the control that was used, which the redraw replaced.
 */
function kbRedrawTree(focusSelector) {
    const container = document.getElementById('articleList');
    if (!container || kbLayout !== 'tree') return;
    container.innerHTML = renderTreeLayout();
    kbRenderSelection();
    if (focusSelector) {
        const el = container.querySelector(focusSelector);
        if (el) el.focus({ preventScroll: true });
    }
}

/** Folds or unfolds one folder of the tree. */
function kbToggleTreeFolder(id) {
    id = String(id);
    if (kbTreeCollapsed.has(id)) kbTreeCollapsed.delete(id); else kbTreeCollapsed.add(id);
    kbSaveTreeCollapsed();
    kbRedrawTree('[data-tree-toggle="' + id + '"]');
}

/** Folds every folder, leaving the top-level folders (and unfiled articles) showing. */
function kbTreeCollapseAll() {
    kbFolders.forEach(f => kbTreeCollapsed.add(String(f.id)));
    kbSaveTreeCollapsed();
    kbRedrawTree('[data-tree-tool="collapse"]');
}

/** Unfolds every folder - within the current search and tag filters, which stay as they are. */
function kbTreeExpandAll() {
    kbTreeCollapsed.clear();
    kbSaveTreeCollapsed();
    kbRedrawTree('[data-tree-tool="expand"]');
}

/** Unfolds the folders above a folder so its row is on screen; true when anything changed. */
function kbTreeExpandTo(id) {
    let changed = false;
    folderPath(id).slice(0, -1).forEach(f => {
        if (kbTreeCollapsed.delete(String(f.id))) changed = true;
    });
    if (changed) kbSaveTreeCollapsed();
    return changed;
}

/** Hides the folder tree in the left panel on the explorer setting and redraws the article list. */
function applyBrowseMode() {
    // Hiding the tree section is the whole point on the explorer setting: the
    // complaint was a crowded panel, so leaving the tree there and ALSO putting
    // folders in the main pane would make it worse, not better.
    const sec = document.getElementById('kbFolderSection');
    if (sec) sec.style.display = (kbBrowseMode === 'explorer') ? 'none' : '';
    if (typeof articles !== 'undefined') renderArticleList();
}
/** Loads the analyst's left panel preference ('always' or 'hover') and applies it, falling back to 'always'. */
async function loadSidebarModePreference() {
    try {
        const r = await fetch('../api/system/get_user_preference.php?key=' + encodeURIComponent(KB_SIDEBAR_MODE_KEY), { credentials: 'same-origin' });
        const d = await r.json();
        const mode = (d.success && d.value === 'hover') ? 'hover' : 'always';
        applySidebarMode(mode);
    } catch (e) {
        applySidebarMode('always');
    }
}
/** Adds or removes the sidebar-hover class on the knowledge container for the chosen left panel mode. */
function applySidebarMode(mode) {
    const container = document.querySelector('.knowledge-container');
    if (!container) return;
    container.classList.toggle('sidebar-hover', mode === 'hover');
}

// ---------------------------------------------------------------------------
//  Asking for a name
//
//  The browser's prompt() is unstyled, says "freeitsm.internal says", cannot be
//  translated, and blocks the whole tab. Returning a Promise keeps every call
//  site reading exactly as it did with prompt() — `const name = await kbPrompt(…)`
//  — so replacing it changed the dialog and nothing else.
// ---------------------------------------------------------------------------

let kbPromptResolve = null;

/**
 * The app's shared confirmation dialog, with a safety net.
 *
 * showConfirm() lives in assets/js/confirm.js and is auto-loaded by the waffle
 * menu, so it is normally there. Falling back to the browser's confirm() rather
 * than assuming: if the shared one is ever missing, the choice is between an
 * ugly dialog and NO CONFIRMATION AT ALL on a destructive action — and a
 * `showConfirm(...)` that throws would take the whole handler with it, deleting
 * nothing and reporting nothing.
 */
async function kbConfirm(opts) {
    if (typeof window.showConfirm === 'function') {
        return await window.showConfirm(opts);
    }
    return confirm(opts.message || '');
}

/**
 * Opens the app's own name dialog and returns a Promise of the typed text, falling back to the
 * browser's prompt() when the dialog is missing.
 */
function kbPrompt(title, value) {
    const modal = document.getElementById('kbPromptModal');
    // No dialog on the page (an older cached template): fall back rather than
    // silently doing nothing, because "nothing happens when I click New folder"
    // is a much worse failure than an ugly box.
    if (!modal) return Promise.resolve(prompt(title, value || ''));

    document.getElementById('kbPromptTitle').textContent = title;
    const input = document.getElementById('kbPromptInput');
    input.value = value || '';
    modal.classList.add('active');
    // Focus and select, so typing replaces a suggested name the way it does in
    // every rename box people already use.
    setTimeout(() => { input.focus(); input.select(); }, 30);

    return new Promise(resolve => {
        kbPromptResolve = resolve;
        // Esc is the page-wide dialog handler's (GH #476): it clicks this dialog's Cancel.
        input.onkeydown = (e) => {
            if (e.key === 'Enter') { e.preventDefault(); kbPromptAccept(); }
        };
    });
}

/** Closes the name dialog and resolves the pending kbPrompt() with the typed value. */
function kbPromptAccept() {
    const v = document.getElementById('kbPromptInput').value;
    kbPromptClose();
    if (kbPromptResolve) { const r = kbPromptResolve; kbPromptResolve = null; r(v); }
}

/** Cancel resolves with null — the same thing prompt() returns, so callers
    that check for null keep working unchanged. */
function kbPromptCancel() {
    kbPromptClose();
    if (kbPromptResolve) { const r = kbPromptResolve; kbPromptResolve = null; r(null); }
}

/** Hides the name dialog. */
function kbPromptClose() {
    const modal = document.getElementById('kbPromptModal');
    if (modal) modal.classList.remove('active');
}

// ---------------------------------------------------------------------------
//  Folders
//
//  The tree arrives ALREADY FILTERED — a folder you may not read is not sent at
//  all, rather than sent with a flag for this code to respect. Filtering here
//  would mean the names had already crossed the wire, and a folder name is
//  exactly the sort of thing worth restricting.
// ---------------------------------------------------------------------------

/**
 * Fetches the folder tree the analyst may see, then redraws the article list, the left panel tree and
 * the editor's folder picker.
 */
async function loadFolders() {
    const box = document.getElementById('kbFolderTree');
    if (!box) { kbFoldersSettled = true; return; }
    try {
        const r = await fetch(API_BASE + 'folders.php?action=list');
        const d = await r.json();
        if (!d.success) throw new Error(d.error || 'failed');
        kbFolders = d.folders || [];
        kbRootArticleCount = d.root_count || 0;
        kbCanManagePerms = !!d.can_manage;
        if (typeof tags !== 'undefined' && tags.length) renderTagFilters();   // GH #463: the tidy link depends on it
        // ⚠️ REPAINT THE MAIN PANE TOO. The folders and the articles are fetched
        // in parallel, and both the tree layout and the folder rows are drawn
        // from kbFolders — so whichever request finishes second has to redraw,
        // or the pane keeps whatever it rendered while the folders were still in
        // flight. On a fast local install the articles usually lose that race
        // and it looks fine; on a slow one you get a tree with no folders in it.
        if (!isRecycleBinView && typeof articles !== 'undefined' && articles.length >= 0) renderArticleList();
        // The exceptions report is an administrator's tool, so it appears only for
        // someone who can act on what it shows.
        const exSec = document.getElementById('kbExceptionsSection');
        if (exSec) exSec.style.display = kbCanManagePerms ? '' : 'none';
        renderFolderTree(kbRootArticleCount);
        renderFolderPicker();
        // GH #478: an article opened from a link can arrive before the folders - name its
        // folder in the breadcrumb and the sidebar now that they are known.
        const detailView = document.getElementById('articleDetailView');
        if (currentArticle && detailView && detailView.style.display === 'block') {
            const crumbs = document.querySelector('#articleContent .kb-article-crumbs');
            if (crumbs) crumbs.outerHTML = kbArticleBreadcrumb(currentArticle);
            kbHighlightSidebarFolder(currentArticle.folder_id);
        }
    } catch (e) {
        // Say so rather than rendering an empty tree: "no folders" and "the
        // folders did not load" look identical, and one of them is a lie that
        // makes a document look deleted.
        box.innerHTML = '<div class="no-results">' + escapeHtml(window.t('knowledge.folders.load_failed')) + '</div>';
    } finally {
        kbFoldersSettled = true;
    }
}

/** Children of `parent`, in the order the server sent them (by name). */
function folderChildren(parent) {
    return kbFolders.filter(f => f.parent_id === parent);
}

/**
 * A folder's count: its own articles plus those in every subfolder (GH #472). article_count is the
 * folder's own; a folder holding only subfolders showed 0. Adds up the folders this analyst may see,
 * as kbFolders already leaves out the rest.
 */
function folderTotal(folder) {
    return folderChildren(folder.id).reduce((n, child) => n + folderTotal(child), folder.article_count);
}

/**
 * Draws the folder tree in the left panel, with "All articles" at the top as a drop target and a key
 * button on each folder for those who can manage permissions.
 */
function renderFolderTree(rootCount) {
    const box = document.getElementById('kbFolderTree');
    if (!box) return;

    // "All articles" is the no-filter state, not a folder — hence value ''. It
    // IS a drop target though: dropping here means "take it out of its folder",
    // which is the only way back to the top level without opening the editor.
    // GH #480: Start, above Home - search, recent changes, mine, drafts, most read, pinned.
    let html = `<div class="kb-folder kb-start-row${kbStartActive ? ' active' : ''}">
                    <span class="kb-folder-name" onclick="kbShowStart()">⭐ ${escapeHtml(window.t('knowledge.start.nav'))}</span>
                 </div>`;
    html += `<div class="kb-folder${activeFolder === '' && !kbStartActive ? ' active' : ''}" data-folder=""
                     ondragover="kbDragOver(event)" ondragleave="kbDragLeave(event)" ondrop="kbDrop(event, null)">
                    <span class="kb-folder-name" onclick="selectFolder('')">${escapeHtml(window.t('knowledge.folders.root'))}</span>
                    <span class="kb-folder-count">${rootCount + kbFolders.reduce((n, f) => n + f.article_count, 0)}</span>
                 </div>`;

    /** Walks the folders from a parent, adding an indented, draggable tree row for each one and then its subfolders. */
    const walk = (parent, depth) => {
        for (const f of folderChildren(parent)) {
            // 🔒 marks a folder with its own rules. The badge is the whole point
            // of §9's "visible and rare": an exception you cannot see from the
            // tree is one nobody can audit.
            // TRAP: inheritance leaves is_restricted stored but inactive, just as it does for articles.
            const ownPermissions = Number(f.inherits) === 0;
            const manage = kbCanManagePerms
                ? `<button type="button" class="kb-folder-perm" title="${escapeHtml(window.t('knowledge.perm.manage'))}"
                           onclick="openPermModal('folder', ${f.id}, ${jsAttr(f.name)})">🔑</button>`
                : '';
            html += `<div class="kb-folder${activeFolder === String(f.id) ? ' active' : ''}" data-folder="${f.id}" style="padding-left:${8 + depth * 14}px"
                          title="${ownPermissions ? escapeHtml(window.t('knowledge.exceptions.own_rules')) : ''}"
                          draggable="true"
                          ondragstart="kbDragStart(event, 'folder', ${f.id})"
                          ondragend="kbDragEnd()"
                          ondragover="kbDragOver(event)" ondragleave="kbDragLeave(event)" ondrop="kbDrop(event, ${f.id})"
                          oncontextmenu="kbContextMenu(event, 'folder', ${f.id}, ${jsAttr(f.name)})">
                        <span class="kb-folder-name" onclick="selectFolder('${f.id}', true)">${escapeHtml(f.name)}${ownPermissions ? ' 🔒' : ''}</span>
                        ${manage}
                        <span class="kb-folder-count">${folderTotal(f)}</span>
                     </div>`;
            walk(f.id, depth + 1);
        }
    };
    walk(null, 0);

    box.innerHTML = html;
}

/** Fill the editor's folder picker, indented so the shape is readable. */
function renderFolderPicker() {
    const sel = document.getElementById('articleFolder');
    if (!sel) return;
    const keep = sel.value;
    sel.innerHTML = '';
    const root = document.createElement('option');
    root.value = '';
    root.textContent = window.t('knowledge.folders.root');
    sel.appendChild(root);

    /** Walks the folders from a parent, adding an indented option for each one to the editor's folder picker. */
    const walk = (parent, depth) => {
        for (const f of folderChildren(parent)) {
            const o = document.createElement('option');
            o.value = String(f.id);
            o.textContent = ' '.repeat(depth * 3) + f.name;
            sel.appendChild(o);
            walk(f.id, depth + 1);
        }
    };
    walk(null, 0);
    sel.value = keep;
}

/**
 * Up one level.
 *
 * ⚠️ From a TOP-LEVEL folder this goes to "All articles", not to nothing — the
 * root is a real destination even though it is not a row in the table. Without
 * that, the button would be dead exactly where people expect it to take them
 * out of the tree.
 */
function goUpOneLevel() {
    if (activeFolder === '' || activeFolder === 'root') return;
    const path = folderPath(activeFolder);
    const parent = path.length >= 2 ? path[path.length - 2].id : '';
    selectFolder(String(parent), true);   // the tree follows you up a level
}

/** Selects a folder and updates the URL; folder-scoped layouts reload their contents. */
function selectFolder(value, revealInTree = false) {
    // GH #480: leaving Start - the tree's "just highlight" shortcut below would keep it on screen.
    if (kbStartActive) { kbStartActive = false; kbListNeedsReload = true; }
    activeFolder = String(value);
    // GH #464: a folder inside a folded branch of the Tree layout has no row - unfold the branch.
    const unfolded = kbLayout === 'tree' && kbTreeExpandTo(activeFolder);
    // A folder click leaves an open article detail for the selected folder's list (#250).
    // TRAP: an open editor stays visible, so an unsaved draft is not hidden.
    if (document.getElementById('articleDetailView').style.display === 'block') {
        showView('list');
    } else {
        // ⚠️ The URL syncs from showView(), and changing folder does not change
        // VIEW here - so without this the address bar keeps naming whichever folder
        // you arrived on and every link copied afterwards is wrong.
        syncArticleUrl('list');
    }
    if (kbLayout === 'tree' && kbArticlesLoaded && !isRecycleBinView && !kbListNeedsReload) {
        // TRAP: reloading the whole tree collapses it to a spinner and loses its scroll position.
        if (unfolded) kbRedrawTree();
        document.querySelectorAll('#kbFolderTree .kb-folder, #articleList .kb-tree-folder').forEach(row => {
            row.classList.toggle('active', row.dataset.folder === activeFolder);
        });
        renderBreadcrumb();
        if (revealInTree) {
            const row = document.querySelector('#articleList .kb-tree-folder.active');
            if (row) {
                const bounds = row.getBoundingClientRect();
                const viewport = row.closest('.knowledge-main').getBoundingClientRect();
                if (bounds.top < viewport.top || bounds.bottom > viewport.bottom) {
                    row.scrollIntoView({ block: 'start' });
                }
            }
        }
        return;
    }
    renderFolderTree(0);   // repaint the selection; counts come back on reload
    loadFolders();
    loadArticles(document.getElementById('articleSearch').value, activeTagFilters);
}

/** Asks for a name and creates a folder inside the current folder, or at the top level from "All articles". */
async function createFolderPrompt() {
    const name = await kbPrompt(window.t('knowledge.folders.new_prompt'));
    if (name === null || name.trim() === '') return;
    // Create inside whatever is selected, which is what "new folder" means when
    // you are looking at one. '' (All articles) means the top level.
    const parent = (activeFolder && activeFolder !== 'root') ? activeFolder : null;
    await folderAction({ action: 'create', name: name.trim(), parent_id: parent }, 'knowledge.folders.created');
}

/** Asks for a new name and renames the folder. */
async function renameFolderPrompt(id, current) {
    const name = await kbPrompt(window.t('knowledge.folders.rename_prompt'), current);
    if (name === null || name.trim() === '') return;
    await folderAction({ action: 'rename', id: id, name: name.trim() }, 'knowledge.folders.renamed');
}

/** Asks for confirmation and deletes the folder. */
async function deleteFolderPrompt(id, name) {
    if (!await kbConfirm({
        title: window.t('knowledge.folders.delete'),
        message: window.t('knowledge.folders.delete_confirm', { name: name }),
        okLabel: window.t('knowledge.folders.delete'),
        okClass: 'danger'
    })) return;
    await folderAction({ action: 'delete', id: id }, 'knowledge.folders.deleted');
}

/**
 * Posts a folder or filing action to folders.php, shows the result as a toast and reloads the folders
 * and articles on success.
 */
async function folderAction(payload, okKey) {
    try {
        const r = await fetch(API_BASE + 'folders.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        });
        const d = await r.json();
        if (!d.success) { showToast(d.error || window.t('knowledge.folders.load_failed'), 'error'); return; }
        showToast(window.t(okKey), 'success');
        if (payload.action === 'delete' && String(activeFolder) === String(payload.id)) {
            const folder = kbFolders.find(f => String(f.id) === String(payload.id));
            activeFolder = folder && folder.parent_id !== null ? String(folder.parent_id) : '';
            syncArticleUrl('list');
        }
        await loadFolders();
        loadArticles(document.getElementById('articleSearch').value, activeTagFilters);
    } catch (e) {
        showToast(window.t('knowledge.folders.load_failed'), 'error');
    }
}

// ---------------------------------------------------------------------------
//  Who can see this — the access list for one folder or one article
//
//  The list means the OPPOSITE thing in each mode: on an Open object it is who
//  is excluded, on a Restricted one it is who is admitted. So the heading, the
//  empty state and the confirmation all change with the tickbox. A fixed
//  heading would be wrong half the time, and wrong about a permission.
// ---------------------------------------------------------------------------

let permTarget = null;   // { type: 'folder'|'article', id, name }
let permState  = null;   // the last server answer
let permSearchTimer = null;

// ---------------------------------------------------------------------------
//  Drag and drop, and the right-click menu
//
//  ⚠️ DESKTOP ONLY, and that is a decision rather than an omission. A drag needs
//  a pointer that can hover, and a right-click needs a second button; a phone
//  has neither. Everything reachable here is ALSO reachable another way — the
//  folder picker in the editor files an article, the key opens permissions — so
//  a phone loses convenience, never capability.
// ---------------------------------------------------------------------------

let kbDrag = null;   // { type: 'article'|'folder', id }

/** Starts dragging an article or folder - records what is in flight and fades the row being dragged. */
function kbDragStart(e, type, id) {
    kbDrag = { type: type, id: id };
    // Fade the row being dragged. Half of "where will this land?" is knowing
    // what is in flight - especially in cards view, where the pointer is often
    // nowhere near the card it picked up.
    if (e.currentTarget && e.currentTarget.classList) e.currentTarget.classList.add('kb-dragging');
    // Some browsers refuse to start a drag with no payload, even when the
    // handler carries the state itself.
    try { e.dataTransfer.setData('text/plain', type + ':' + id); } catch (_) {}
    e.dataTransfer.effectAllowed = 'move';
    e.stopPropagation();
}

/** Clears the drag state, the faded row and any drop-target highlights left by an abandoned drag. */
function kbDragEnd() {
    kbDrag = null;
    document.querySelectorAll('.kb-dragging').forEach(el => el.classList.remove('kb-dragging'));
    // Every kind of drop target, not just the tree in the panel — the folder
    // CARDS and the tree ROWS in the main pane are targets too, and a highlight
    // left behind after an abandoned drag looks like the row is selected.
    document.querySelectorAll('.drop-target')
            .forEach(el => el.classList.remove('drop-target'));
}

/** Allows a drop on a folder row and highlights it, except a folder dragged over itself. */
function kbDragOver(e) {
    if (!kbDrag) return;
    // A folder cannot be dropped on itself. Refusing here rather than letting
    // the drop land and the server say no means the row never lights up as a
    // target, so the answer is visible before the mouse is released.
    if (kbDrag.type === 'folder' && String(kbDrag.id) === e.currentTarget.dataset.folder) return;
    e.preventDefault();
    e.dataTransfer.dropEffect = 'move';
    e.currentTarget.classList.add('drop-target');
}

/** Removes the drop-target highlight when the drag leaves a row. */
function kbDragLeave(e) {
    e.currentTarget.classList.remove('drop-target');
}

/** Files the dropped article in the folder (Ctrl makes a shortcut instead) or moves the dropped folder under it. */
async function kbDrop(e, folderId) {
    e.preventDefault();
    e.stopPropagation();
    e.currentTarget.classList.remove('drop-target');
    if (!kbDrag) return;
    const drag = kbDrag;
    kbDrag = null;

    if (drag.type === 'article') {
        // Ctrl-drag makes a SHORTCUT instead of moving — the same modifier
        // Explorer uses for "copy here rather than move here", so the muscle
        // memory already exists. A shortcut needs a destination folder, so
        // dropping on "All articles" (null) is always a move.
        if (e.ctrlKey && folderId !== null) {
            await folderAction({ action: 'add_shortcut', article_id: drag.id, folder_id: folderId }, 'knowledge.folders.shortcut_added');
        } else {
            await folderAction({ action: 'move_article', article_id: drag.id, folder_id: folderId }, 'knowledge.folders.moved_article');
        }
    } else {
        if (String(drag.id) === String(folderId)) return;
        // The server refuses a cycle; this only avoids the pointless round trip.
        await folderAction({ action: 'move', id: drag.id, parent_id: folderId }, 'knowledge.folders.moved');
    }
}

/**
 * The right-click menu.
 *
 * One menu element, moved and refilled, rather than one per row: a tree of 200
 * folders would otherwise carry 200 hidden menus, and only one can ever be open.
 */
function kbContextMenu(e, type, id, name) {
    e.preventDefault();
    e.stopPropagation();
    closeContextMenu();

    // ⚠️ EACH ITEM IS A LABEL AND A FUNCTION, never a string of code.
    //
    // These used to be JavaScript source built by interpolation and dropped into
    // an onclick attribute. That is the same defect that stopped the menu
    // OPENING (a name containing a quote closed the attribute), and I fixed the
    // opening while leaving the items alone — reasoning that wrapping the whole
    // call in escapeHtml made it safe. It does not: escapeHtml here is
    // `textContent -> innerHTML`, which escapes < > and & but deliberately NOT
    // quotes. So the menu opened and every item on it did nothing.
    //
    // Escaping harder would have worked and been wrong. A closure carries the
    // name as a VALUE; there is no text for a quote to escape from, and no
    // amount of punctuation in a folder name can ever break it again.
    const items = [];
    if (type === 'folder') {
        items.push([window.t('knowledge.folders.new'),    () => createFolderIn(id)]);
        items.push([window.t('knowledge.folders.rename'), () => renameFolderPrompt(id, name)]);
        if (kbCanManagePerms) items.push([window.t('knowledge.perm.manage'), () => openPermModal('folder', id, name)]);
        if (kbCanManagePerms) items.push([window.t('knowledge.audit.button'),  () => openAuditModal('folder', id, name)]);
        items.push([window.t('knowledge.folders.delete'), () => deleteFolderPrompt(id, name)]);
    } else {
        items.push([window.t('knowledge.folders.rename'), () => renameArticlePrompt(id, name)]);
        items.push([window.t('knowledge.detail.edit'),    () => Promise.resolve(viewArticle(id)).then(editCurrentArticle)]);
        if (kbCanManagePerms) items.push([window.t('knowledge.perm.manage'), () => openPermModal('article', id, name)]);
        if (kbCanManagePerms) items.push([window.t('knowledge.audit.button'),  () => openAuditModal('article', id, name)]);
        // A row showing in a folder it does not LIVE in is being shown by a
        // shortcut, which is computable from what we already have — the article
        // carries its real folder_id. Removing the shortcut must never be
        // offered as "delete": it takes away a pointer and leaves the document
        // exactly where it lives.
        if (kbRowIsShortcut(id)) {
            items.push([window.t('knowledge.folders.shortcut_remove'),
                () => folderAction({ action: 'remove_shortcut', article_id: id, folder_id: activeFolder }, 'knowledge.folders.shortcut_removed')]);
        } else {
            items.push([window.t('knowledge.folders.move_to_root'),
                () => folderAction({ action: 'move_article', article_id: id, folder_id: null }, 'knowledge.folders.moved_article')]);
            items.push([window.t('knowledge.confirm.delete_ok'), () => deleteArticle(id)]);
        }
    }

    const menu = document.createElement('div');
    menu.className = 'kb-context-menu';
    menu.id = 'kbContextMenu';
    for (const [label, fn] of items) {
        const row = document.createElement('div');
        row.className = 'kb-context-item';
        row.textContent = label;
        row.addEventListener('click', (ev) => {
            ev.stopPropagation();
            closeContextMenu();
            fn();
        });
        menu.appendChild(row);
    }
    document.body.appendChild(menu);

    // Keep it on screen: a menu opened near the right or bottom edge would
    // otherwise hang off the page with its last item unreachable.
    const r = menu.getBoundingClientRect();
    const x = Math.min(e.clientX, window.innerWidth  - r.width  - 8);
    const y = Math.min(e.clientY, window.innerHeight - r.height - 8);
    menu.style.left = Math.max(4, x) + 'px';
    menu.style.top  = Math.max(4, y) + 'px';

    setTimeout(() => document.addEventListener('click', closeContextMenu, { once: true }), 0);
}

/** Removes the right-click menu if one is open. */
function closeContextMenu() {
    const m = document.getElementById('kbContextMenu');
    if (m) m.remove();
}

/**
 * Rename an article without opening the editor.
 *
 * Sends ONLY the id and the title. KnowledgeService updates the fields it is
 * given and leaves the rest alone, so this cannot touch the body — which
 * matters, because loading a body just to send it straight back is how a rename
 * quietly overwrites an edit somebody else has open. Same reasoning as
 * move_article being its own action rather than a save.
 */
async function renameArticlePrompt(id, current) {
    const title = await kbPrompt(window.t('knowledge.folders.rename_article_prompt'), current);
    if (title === null || title.trim() === '') return;
    try {
        const r = await fetch(API_BASE + 'knowledge_save.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ id: id, title: title.trim() })
        });
        const d = await r.json();
        if (!d.success) { showToast(d.error || window.t('knowledge.toast.save_failed'), 'error'); return; }
        showToast(window.t('knowledge.folders.renamed_article'), 'success');
        loadFolders();
        loadArticles(document.getElementById('articleSearch').value, activeTagFilters);
    } catch (e) {
        showToast(window.t('knowledge.toast.save_failed'), 'error');
    }
}

/** "New folder" from a folder's own menu means a subfolder of THAT folder. */
async function createFolderIn(parentId) {
    const name = await kbPrompt(window.t('knowledge.folders.new_prompt'));
    if (name === null || name.trim() === '') return;
    await folderAction({ action: 'create', name: name.trim(), parent_id: parentId }, 'knowledge.folders.created');
}

// ---------------------------------------------------------------------------
//  Going INTO a folder from the main pane
//
//  Deliberately NOT a view-mode switcher. Of the three modes such a thing
//  usually offers, two already exist — "details" is this list, "tree" is the
//  left panel — so a switcher would mostly let you choose between what you have
//  and the same thing again. The only genuinely missing piece was seeing folders
//  where you are actually working, so the main pane simply shows where you are:
//  a breadcrumb, then the subfolders, then the articles. Nothing to choose,
//  nothing to remember, and one renderer rather than three.
//
//  At "All articles" there are no folder rows and the list is flat — exactly
//  what the module did before folders existed.
// ---------------------------------------------------------------------------

/**
 * Is the folder tree actually on screen?
 *
 * ⚠️ offsetWidth, NOT `display`. On a phone the panel is not display:none — it
 * is laid out and collapsed to ZERO WIDTH, so a display check returns "block"
 * and reads as visible. That exact mistake made the measuring harness report
 * "folder tree reachable on a phone: YES" about a tree nobody could see.
 */
function kbTreeIsVisible() {
    const el = document.querySelector('.knowledge-sidebar');
    return !!el && el.offsetWidth > 0;
}

/** The chain from the root down to the folder being viewed. */
function folderPath(id) {
    const out = [];
    let cursor = kbFolders.find(f => String(f.id) === String(id));
    const seen = {};
    while (cursor && !seen[cursor.id]) {   // a cycle would otherwise hang the page
        seen[cursor.id] = true;
        out.unshift(cursor);
        cursor = kbFolders.find(f => f.id === cursor.parent_id);
    }
    return out;
}

/** Draws the breadcrumb for the current folder with an "up one level" button, or hides it at "All articles". */
function renderBreadcrumb() {
    const bar = document.getElementById('kbBreadcrumb');
    if (!bar) return;
    if (activeFolder === '' || activeFolder === 'root') { bar.innerHTML = ''; bar.style.display = 'none'; return; }

    const parts = [`<a onclick="selectFolder('', true)">${escapeHtml(window.t('knowledge.folders.root'))}</a>`];
    for (const f of folderPath(activeFolder)) {
        parts.push(`<a onclick="selectFolder('${f.id}', true)">${escapeHtml(f.name)}</a>`);
    }
    bar.style.display = '';
    // An explicit "up one level" as well as the trail. The trail tells you where
    // you are and lets you jump anywhere along it; going up ONE step is the
    // commonest move of all and should not require reading the trail first to
    // work out which crumb is the parent — which is precisely why Explorer has
    // both.
    bar.innerHTML =
        `<button type="button" class="kb-crumb-up" onclick="goUpOneLevel()"
                 title="${escapeHtml(window.t('knowledge.folders.up'))}"
                 aria-label="${escapeHtml(window.t('knowledge.folders.up'))}">↑</button>`
        + parts.join('<span class="kb-crumb-sep">›</span>');
}

/**
 * Subfolders of wherever we are, as rows above the articles.
 *
 * Returns '' at "All articles" and at the unfiled view — neither is a place you
 * can be inside, so neither has children to show.
 */
function renderFolderRows() {
    if (activeFolder === 'root') return '';

    let kids;
    if (activeFolder === '') {
        // ⚠️ ON A PHONE THE TREE IS NOT ON SCREEN. mobile.css collapses the left
        // panel to nothing, so without this there is no way into a folder at all
        // — the breadcrumb and the folder rows only appear once you are already
        // inside one, and nothing could get you there.
        //
        // The test is whether the tree is ACTUALLY VISIBLE, not what the viewport
        // width is. A width guess duplicates the breakpoint in a second place and
        // then drifts from it; measuring the panel asks the real question, and
        // answers it correctly for a narrow window on a desktop too.
        // ⚠️ ALWAYS, in every layout — Ed's call, and it overrides an earlier
        // decision of mine that folders should only appear here when the tree
        // was absent. That was defensible as "do not change the view people
        // already have", but it made the main pane a dead end at the top level:
        // you could see folders once you were inside one, and had no way to get
        // inside one without the panel.
        //
        // Explorer shows folders in the tree AND in the list, and that is the
        // thing being imitated. The browse preference now decides only whether
        // the panel KEEPS its copy, not whether the main pane gets one.
        kids = kbFolders.filter(f => f.parent_id === null);
    } else {
        kids = kbFolders.filter(f => String(f.parent_id) === String(activeFolder));
    }
    if (!kids.length) return '';

    return kids.map(f => `
        <div class="article-card kb-folder-card" onclick="selectFolder('${f.id}')"
             draggable="true" ondragstart="kbDragStart(event, 'folder', ${f.id})" ondragend="kbDragEnd()"
             ondragover="kbDragOver(event)" ondragleave="kbDragLeave(event)" ondrop="kbDrop(event, ${f.id})"
             data-folder="${f.id}"
             oncontextmenu="kbContextMenu(event, 'folder', ${f.id}, ${jsAttr(f.name)})">
            <div class="article-card-title">📁 ${escapeHtml(f.name)}${Number(f.inherits) === 0 ? ' 🔒' : ''}</div>
            <div class="article-card-meta">
                <div class="article-card-info">
                    <span>${(n => n + ' ' + escapeHtml(window.t(
                        n === 1 ? 'knowledge.folders.item_one' : 'knowledge.folders.items')))(folderTotal(f))}</span>
                </div>
            </div>
        </div>`).join('');
}

/**
 * Tags on a card, capped so every card is the same height.
 *
 * ⚠️ ONLY IN THE CARD LAYOUT. A grid is a grid because the cells line up; one
 * article with four tags and its neighbour with none makes a ragged wall with
 * gaps under the short ones, which is what a grid is FOR avoiding. The list and
 * the tree have a whole row each and no such problem, so they are left alone —
 * capping tags there would hide information for no gain.
 *
 * Two shown, then "+N more". Clicking it reveals the rest IN PLACE rather than
 * opening anything: you wanted to see the tags, not to be taken somewhere.
 */
const KB_CARD_TAG_LIMIT = 5;

/** Returns the tag pills for an article, capped in the cards layout with a "+N more" pill that opens the full list. */
function renderCardTags(article) {
    const tags = article.tags || [];
    /** Returns the HTML for one tag pill. */
    const pill = t => `<span class="article-tag">${escapeHtml(t.name)}</span>`;
    // FIVE, not two. The first cut capped at two because the meta line was still
    // fighting the author and date for half a card; now each has the full width
    // there is room for a normal number of tags, and hiding what fits is just
    // hiding things. The pill is for the genuinely over-tagged article.
    if (kbLayout !== 'cards' || tags.length <= KB_CARD_TAG_LIMIT) {
        return tags.map(pill).join('');
    }
    const shown  = tags.slice(0, KB_CARD_TAG_LIMIT).map(pill).join('');
    const hidden = tags.length - KB_CARD_TAG_LIMIT;
    // ⚠️ A JSON ARRAY on the attribute, never a joined string. Joining names and
    // splitting them apart needs a separator no tag can contain, and there is no
    // such character — an earlier attempt joined on '' and split on '', which
    // does not round-trip: it would have exploded "Firewall" into eight
    // single-letter tags.
    //
    // ALL the tags go on the pill, not just the hidden ones: the dialog it opens
    // shows the article's whole set, which is the question being asked ("what is
    // this tagged with?") rather than "what did you crop?".
    return shown
        + `<span class="article-tag article-tag--more" onclick="event.stopPropagation(); kbShowAllTags(this)"
                 data-tags="${jsAttr(JSON.stringify(tags.map(t => t.name)))}"
                 data-title="${jsAttr(article.title)}">`
        + escapeHtml(window.t('knowledge.list.tags_more', { count: hidden }))
        + '</span>';
}

/**
 * Show every tag on the article in a small dialog.
 *
 * A dialog rather than expanding in place, at Ed's ask — and it is the better
 * answer: expanding reflows the card, which re-ragged the grid the cap exists to
 * keep even, and it left no way to put it back.
 */
function kbShowAllTags(el) {
    let names = [];
    try {
        // jsAttr JSON-encodes for the attribute, and what it encoded was itself
        // JSON — so this returns a JSON string containing JSON.
        names = JSON.parse(JSON.parse(el.dataset.tags || '"[]"'));
    } catch (e) { return; }
    if (!Array.isArray(names)) return;

    let title = '';
    try { title = JSON.parse(el.dataset.title || '""'); } catch (e) { title = ''; }

    document.getElementById('kbTagsModalTitle').textContent = title || window.t('knowledge.sidebar.tags_heading');
    document.getElementById('kbTagsModalList').innerHTML =
        names.map(n => `<span class="article-tag">${escapeHtml(n)}</span>`).join('');
    document.getElementById('kbTagsModal').classList.add('active');
}

/** Closes the all-tags dialog. */
function closeTagsModal() {
    document.getElementById('kbTagsModal').classList.remove('active');
}

/**
 * Is this row appearing here because of a shortcut rather than because it lives
 * here? No extra column needed: a row whose real folder_id differs from the
 * folder being viewed is, by definition, being shown by a pointer.
 */
/**
 * Which folder an article is in, shown on the card at "All articles".
 *
 * ⚠️ THIS IS WHY A MOVE LOOKED LIKE A COPY. "All articles" shows every article
 * whatever folder it is in — correctly — so after dragging one into a folder the
 * card is still sitting there, and the folder now shows it too. Two copies, as
 * far as anyone can see. The data was always right; nothing on screen said
 * where the article had gone.
 *
 * Naming the folder on the card fixes it at the source: drag it and the label
 * changes from "Unfiled" to "Service Desk", which is a move, visibly.
 *
 * Only when the rows come from more than one folder (GH #481 - it was "only at
 * All articles while searching"). Inside a folder every article is in that
 * folder, so the label would be the same on every row and would say nothing.
 */
function kbFolderLabel(article, mixed) {
    // GH #481: whenever the list holds articles from more than one folder - a search, a tag
    // filter, a folder with shortcuts in it - every row names its folder, as a PATH: two
    // articles called "Installing" in "v4 › Client" and "v5 › Client" looked identical when
    // only the last folder was named. Browsing one folder, every row would say the same
    // thing, so nothing is shown.
    if (!mixed) return '';
    let names;
    if (article.folder_id === null || article.folder_id === undefined) {
        names = [window.t('knowledge.list.unfiled')];
    } else {
        names = folderPath(article.folder_id).map(f => f.name);
        if (!names.length) return '';   // a folder this analyst cannot see: say nothing rather than guess
    }
    // Long paths lose their MIDDLE: the top folder says which area, the last two say where.
    const shown = names.length > 3 ? [names[0], '…'].concat(names.slice(-2)) : names;
    return `<span class="kb-card-folder" title="${escapeHtml(window.t('knowledge.editor.field_folder') + ': ' + names.join(' › '))}">📁 ${escapeHtml(shown.join(' › '))}</span>`;
}

/** GH #481: does the list hold articles from more than one folder (unfiled counting as one)? */
function kbListIsMixed() {
    return new Set(articles.map(a => a.folder_id === null || a.folder_id === undefined ? 'root' : String(a.folder_id))).size > 1;
}

/**
 * GH #481: the small badges beside Draft - "Review overdue" / "Review due soon" (the
 * Review page's 30 days, decided on the server), and "Customers" / "Public" for an
 * article people outside the team can read. Internal articles, the usual case, carry none.
 */
function kbStateBadges(article) {
    let html = '';
    if (article.review_state === 'overdue') {
        html += ` <span class="kb-state-badge kb-badge-overdue">${escapeHtml(window.t('knowledge.list.badge_review_overdue'))}</span>`;
    } else if (article.review_state === 'soon') {
        html += ` <span class="kb-state-badge kb-badge-soon">${escapeHtml(window.t('knowledge.list.badge_review_soon'))}</span>`;
    }
    if (article.audience === 'customer' || article.audience === 'public') {
        html += ` <span class="kb-state-badge kb-badge-audience">${escapeHtml(window.t('knowledge.list.badge_' + article.audience))}</span>`;
    }
    // GH #640: its classification, and the version it is on.
    html += kbClassBadge(article);
    if (Number(article.version) > 0) {
        html += ` <span class="kb-version" title="${escapeHtml(window.t('knowledge.class.version_title', { n: Number(article.version) }))}">${escapeHtml(window.t('knowledge.class.version', { n: Number(article.version) }))}</span>`;
    }
    return html;
}

/**
 * GH #481: who a card or row names - Knowledge -> Settings -> Display (KB_LIST_PERSON):
 *   author  "By ..." - today's behaviour and the default
 *   owner   the owner, falling back to the author when there is none. After an import
 *           every article's author is whoever ran it; the owner is the person to ask.
 *   both    the author, and the owner too when there is one who is someone else
 */
function kbCardPerson(article) {
    const by = `<span>${escapeHtml(window.t('knowledge.list.by', { name: article.author_name }))}</span>`;
    const owner = article.owner_name
        ? `<span>${escapeHtml(window.t('knowledge.list.owner', { name: article.owner_name }))}</span>` : '';
    const mode = window.KB_LIST_PERSON || 'author';
    if (mode === 'owner') return owner || by;
    if (mode === 'both') return by + (owner && article.owner_name !== article.author_name ? owner : '');
    return by;
}

/**
 * Returns true when the article is shown in the current folder by a shortcut, because its real folder
 * is a different one.
 */
function kbRowIsShortcut(articleId) {
    // The full tree groups originals by their home folder, regardless of sidebar selection.
    if (kbLayout === 'tree') return false;
    if (activeFolder === '' || activeFolder === 'root') return false;
    const a = articles.find(x => x.id === articleId);
    return !!a && String(a.folder_id) !== String(activeFolder);
}

/**
 * Everything with its OWN permissions rather than its parent's.
 *
 * ⚠️ THIS SCREEN IS WHY PER-DOCUMENT PERMISSIONS ARE MANAGEABLE AT ALL. An
 * exception is invisible from the tree — you cannot look at a folder and know
 * what is true inside it — so without a list of them, the count only ever goes
 * up and nobody can audit it.
 */
async function openExceptionsModal() {
    const box = document.getElementById('kbExceptionsList');
    document.getElementById('kbExceptionsModal').classList.add('active');
    box.innerHTML = '<div class="loading"><div class="spinner"></div></div>';
    try {
        const r = await fetch(API_BASE + 'folders.php?action=exceptions');
        const d = await r.json();
        if (!d.success) { box.innerHTML = '<div class="no-results">' + escapeHtml(d.error) + '</div>'; return; }
        const rows = d.exceptions || [];
        if (!rows.length) {
            box.innerHTML = '<div class="no-results">' + escapeHtml(window.t('knowledge.exceptions.none')) + '</div>';
            return;
        }
        box.innerHTML = rows.map(x => `
            <div class="kb-perm-entry">
                <span class="kb-perm-entry-name">${x.is_restricted ? '🔒 ' : ''}${escapeHtml(x.name)}</span>
                <span class="kb-perm-entry-kind">${escapeHtml(window.t('knowledge.exceptions.' + x.type))}
                    · ${x.entries} ${escapeHtml(window.t('knowledge.exceptions.listed'))}</span>
                <button type="button" class="btn btn-secondary btn-sm"
                        onclick="closeExceptionsModal(); openPermModal(${jsArg(x.type)}, ${x.id}, ${jsAttr(x.name)})">
                    ${escapeHtml(window.t('knowledge.perm.manage'))}</button>
            </div>`).join('');
    } catch (e) {
        box.innerHTML = '<div class="no-results">' + escapeHtml(window.t('knowledge.perm.failed')) + '</div>';
    }
}

/** Closes the permission exceptions dialog. */
function closeExceptionsModal() {
    document.getElementById('kbExceptionsModal').classList.remove('active');
}

/** The article being read. Its own rules, not its folder's. */
function openArticlePermModal() {
    if (!currentArticle) return;
    openPermModal('article', currentArticle.id, currentArticle.title);
}

/** Opens the "Who can see this" dialog for a folder or an article and loads its access list. */
function openPermModal(type, id, name) {
    permTarget = { type: type, id: id, name: name || '' };
    document.getElementById('kbPermTitle').textContent = name
        ? window.t('knowledge.perm.title_folder', { name: name })
        : window.t('knowledge.perm.title');
    // GH #640: say how this list and the audience combine - and, for an article, what its audience is.
    const art = type === 'article' && currentArticle && Number(currentArticle.id) === Number(id) ? currentArticle : null;
    document.getElementById('kbPermAudienceNote').textContent = window.t('knowledge.perm.audience_note')
        + (art ? ' ' + window.t('knowledge.perm.audience_is', { audience: window.t('knowledge.detail.audience_' + (art.audience || 'internal')) }) : '');
    document.getElementById('kbPermSearch').value = '';
    document.getElementById('kbPermResults').innerHTML = '';
    document.getElementById('kbPermModal').classList.add('active');
    permLoad();
}

/** Closes the permissions dialog and reloads the folders and articles, since visibility may have changed. */
function closePermModal() {
    document.getElementById('kbPermModal').classList.remove('active');
    permTarget = null;
    // Permissions may have changed what is visible, so repaint rather than
    // leaving a tree that reflects the state before the edit.
    loadFolders();
    loadArticles(document.getElementById('articleSearch').value, activeTagFilters);
}

/** Fetches the access list and mode for the current permissions target and draws the inherited rules and the list. */
async function permLoad() {
    if (!permTarget) return;
    const box = document.getElementById('kbPermList');
    box.innerHTML = '<div class="loading"><div class="spinner"></div></div>';
    try {
        const r = await fetch(`${API_BASE}permissions.php?action=get&object_type=${permTarget.type}&object_id=${permTarget.id}`);
        const d = await r.json();
        if (!d.success) {
            // Say WHY rather than showing an empty list: an empty list and "you
            // may not look" are the same picture and opposite meanings.
            box.innerHTML = '<div class="no-results">' + escapeHtml(d.error || window.t('knowledge.perm.failed')) + '</div>';
            document.getElementById('kbPermOwnRules').style.display = 'none';
            return;
        }
        permState = d;
        document.getElementById('kbPermOwnRules').style.display = d.inherits ? 'none' : '';
        document.getElementById('kbPermInherit').checked = !!d.inherits;
        document.getElementById('kbPermRestricted').checked = !!d.is_restricted;
        renderInherited(d);
        renderPermList();
    } catch (e) {
        box.innerHTML = '<div class="no-results">' + escapeHtml(window.t('knowledge.perm.failed')) + '</div>';
    }
}

/**
 * What this inherits, shown READ-ONLY.
 *
 * ⚠️ Ticking "use the same permissions as the folder above" used to hide
 * everything, leaving a dialog headed "Who can see this" that answered nothing
 * — the single question it exists for. Inheriting is the ordinary case, so that
 * was the ordinary case showing the least.
 *
 * Read-only rather than editable, because these rules belong to the FOLDER
 * ABOVE: editing them here would change what other things see without saying
 * so. The folder is named, so the way to change them is obvious.
 */
function renderInherited(d) {
    const box = document.getElementById('kbPermInherited');
    if (!box) return;
    if (!d.inherits) { box.style.display = 'none'; box.innerHTML = ''; return; }
    box.style.display = '';

    // Nothing above restricts anything. Say so plainly: an empty list and "no
    // restrictions anywhere" look identical and mean opposite things.
    if (!d.inherited) {
        box.innerHTML = '<p class="field-hint">'
            + escapeHtml(window.t('knowledge.perm.inherit_none')) + '</p>';
        return;
    }

    const inh = d.inherited;
    const rows = (inh.entries || []).length
        ? inh.entries.map(e => `
            <div class="kb-perm-entry kb-perm-entry--readonly">
                <span class="kb-perm-entry-name">${escapeHtml(e.name)}</span>
                <span class="kb-perm-entry-kind">${escapeHtml(e.principal_type.replace('_', ' '))}</span>
            </div>`).join('')
        : `<div class="no-results">${escapeHtml(window.t(
              inh.is_restricted ? 'knowledge.perm.none_restricted' : 'knowledge.perm.none_open'))}</div>`;

    box.innerHTML =
        `<p class="field-hint">${escapeHtml(window.t('knowledge.perm.inherit_from', { folder: inh.folder_name }))}</p>`
      + `<p class="field-hint">${escapeHtml(window.t(
             inh.is_restricted ? 'knowledge.perm.explain_restricted' : 'knowledge.perm.explain_open'))}</p>`
      + `<div class="kb-perm-list">${rows}</div>`
      + `<p class="field-hint">${escapeHtml(window.t('knowledge.perm.inherit_readonly'))}</p>`;
}

/**
 * Draws the access list for the current target, with the explanation and empty state worded for open
 * or restricted mode.
 */
function renderPermList() {
    const restricted = document.getElementById('kbPermRestricted').checked;
    document.getElementById('kbPermExplain').textContent =
        window.t(restricted ? 'knowledge.perm.explain_restricted' : 'knowledge.perm.explain_open');

    const box = document.getElementById('kbPermList');
    const entries = (permState && permState.entries) || [];
    if (!entries.length) {
        box.innerHTML = '<div class="no-results">'
            + escapeHtml(window.t(restricted ? 'knowledge.perm.none_restricted' : 'knowledge.perm.none_open'))
            + '</div>';
        return;
    }
    box.innerHTML = entries.map(e => `
        <div class="kb-perm-entry">
            <span class="kb-perm-entry-name">${escapeHtml(e.name)}</span>
            <span class="kb-perm-entry-kind">${escapeHtml(e.principal_type.replace('_', ' '))}</span>
            <button type="button" class="btn btn-secondary btn-sm" onclick="permRemove(${e.id}, ${jsAttr(e.name)})">${escapeHtml(window.t('knowledge.perm.remove'))}</button>
        </div>`).join('');
}

/**
 * Save the two tickboxes.
 *
 * $askIfWiping is true only for the polarity tickbox, because only that one
 * destroys the list. The count comes from what is already on screen, so the
 * question names a real number rather than warning vaguely.
 */
async function permSetMode(askIfWiping) {
    if (!permTarget) return;
    const inherits   = document.getElementById('kbPermInherit').checked;
    const restricted = document.getElementById('kbPermRestricted').checked;

    if (askIfWiping) {
        const n = ((permState && permState.entries) || []).length;
        // The question has to explain BOTH states, because the whole difficulty
        // is that the same list means opposite things either side of the switch.
        // Naming only the consequence ("this clears N") tells somebody what will
        // be destroyed without telling them why, which reads as an obstacle
        // rather than an explanation.
        const people = window.t(n === 1 ? 'knowledge.perm.wipe_people_one' : 'knowledge.perm.wipe_people', { count: n });
        if (n > 0 && !await kbConfirm({
            title:   window.t(restricted ? 'knowledge.perm.wipe_title_restrict' : 'knowledge.perm.wipe_title_open'),
            message: window.t(restricted ? 'knowledge.perm.wipe_to_restricted'  : 'knowledge.perm.wipe_to_open', { people: people }),
            okLabel: window.t(restricted ? 'knowledge.perm.wipe_ok_restrict'    : 'knowledge.perm.wipe_ok_open'),
            okClass: 'danger'
        })) {
            // Put the tickbox back: it must show what is stored, not what was
            // clicked and then abandoned.
            document.getElementById('kbPermRestricted').checked = !restricted;
            return;
        }
    }

    await permPost({ action: 'set_mode', is_restricted: restricted ? 1 : 0, inherits: inherits ? 1 : 0 });
    await permLoad();
}

/**
 * Take somebody off the list.
 *
 * Asked for first, because on a RESTRICTED object this takes access away and
 * the person it happens to is not in the room to notice. The name is in the
 * question rather than a bare "are you sure?" — the rows all look alike, and
 * the mis-click this guards against is removing the one below the one you meant.
 */
async function permRemove(entryId, name) {
    const ok = await kbConfirm({
        title: window.t('knowledge.perm.remove'),
        message: window.t('knowledge.perm.remove_confirm', { name: name || '' }),
        okLabel: window.t('knowledge.perm.remove'),
        okClass: 'danger'
    });
    if (!ok) return;

    const d = await permPost({ action: 'remove', entry_id: entryId });
    if (!d) return;                       // permPost already said why
    showToast(window.t('knowledge.perm.removed', { name: name || '' }), 'success');
    // Said AFTER the removal succeeded, and as a warning rather than a success:
    // "restricted to nobody" is legal and occasionally meant, but it is almost
    // never what somebody intended by removing one person.
    if (d.now_unreachable) showToast(window.t('knowledge.perm.now_unreachable'), 'warning');
    await permLoad();
}

/** Adds a person or group to the current target's access list and reloads it. */
async function permAdd(type, id) {
    const d = await permPost({ action: 'add', principal_type: type, principal_id: id });
    if (d) showToast(window.t('knowledge.perm.added'), 'success');
    document.getElementById('kbPermSearch').value = '';
    document.getElementById('kbPermResults').innerHTML = '';
    await permLoad();
}

/**
 * Posts a permissions change for the current target to permissions.php, toasting any error; returns
 * the reply or null on failure.
 */
async function permPost(payload) {
    if (!permTarget) return null;
    try {
        const r = await fetch(API_BASE + 'permissions.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(Object.assign({
                object_type: permTarget.type,
                object_id:   permTarget.id
            }, payload))
        });
        const d = await r.json();
        if (!d.success) { showToast(d.error || window.t('knowledge.perm.failed'), 'error'); return null; }
        return d;
    } catch (e) {
        showToast(window.t('knowledge.perm.failed'), 'error');
        return null;
    }
}

/** Searches people and groups to add to the access list, debounced and only from two characters. */
function permSearch() {
    clearTimeout(permSearchTimer);
    permSearchTimer = setTimeout(async () => {
        const q = document.getElementById('kbPermSearch').value.trim();
        const box = document.getElementById('kbPermResults');
        if (q.length < 2) { box.innerHTML = ''; return; }
        try {
            const r = await fetch(`${API_BASE}permissions.php?action=search_principals&q=${encodeURIComponent(q)}`);
            const d = await r.json();
            const rows = (d.results || []);
            box.innerHTML = rows.length
                ? rows.map(p => `<div class="kb-perm-result" onclick="permAdd(${jsArg(p.type)}, ${p.id})">
                        <span>${escapeHtml(p.name)}</span><span class="kb-perm-entry-kind">${escapeHtml(p.kind)}</span>
                     </div>`).join('')
                : '';
        } catch (e) { box.innerHTML = ''; }
    }, 250);
}

/** Fetches all knowledge tags and redraws the tag filters in the sidebar. */
async function loadTags() {
    try {
        const response = await fetch(API_BASE + 'knowledge_tags.php');
        const data = await response.json();

        if (data.success) {
            tags = data.tags;
            renderTagFilters();
        }
    } catch (error) {
        console.error('Error loading tags:', error);
    }
}

// Load articles
async function loadArticles(search = '', tagIds = []) {
    if (isRecycleBinView) return;
    // GH #480: a search or a tag filter leaves Start; a plain reload (after a save, the
    // tree's second fetch at start-up) keeps it - renderArticleList() leaves Start alone.
    if (kbStartActive && (search || tagIds.length)) { kbStartActive = false; renderFolderTree(kbRootArticleCount); }
    const articleList = document.getElementById('articleList');
    if (!kbStartActive) articleList.innerHTML = '<div class="loading"><div class="spinner"></div></div>';   // GH #480: never over Start

    try {
        let url = API_BASE + 'knowledge_articles.php?';
        if (search) url += `search=${encodeURIComponent(search)}&`;
        if (tagIds.length > 0) url += `tags=${tagIds.join(',')}&`;
        if (kbClassFilterValue !== '' && kbClass.on) url += `classification=${encodeURIComponent(kbClassFilterValue)}&`;   // GH #640
        // ⚠️ THE TOP LEVEL SHOWS THE TOP LEVEL, not everything.
        //
        // It used to list every article whatever folder it was in, which is what
        // made a drag look like a copy: move an article into a folder and the
        // card stayed exactly where it was, while the folder now showed it too.
        // Explorer's root shows what is AT the root, not every file on the disk,
        // and Ed's instinct was the same.
        //
        // ⚠️ EXCEPT WHEN SEARCHING OR FILTERING BY TAG. Those are questions about
        // the whole knowledge base, not about a place in it — a search that
        // silently ignored everything inside folders would be worse than useless,
        // because it would answer "no results" about articles that exist.
        // ⚠️ NOT IN TREE VIEW. The tree draws the WHOLE SHAPE from this one
        // fetch — every folder with its articles nested inside — so restricting
        // it to the top level gives a tree of folders with nothing in any of
        // them. That is exactly what happened the moment the root-only change
        // landed, and only a test that looked for the DOCUMENTS caught it.
        //
        // ⚠️ AND A FOLDER NEVER NARROWS THE TREE EITHER, for the same reason.
        // Clicking JML used to refetch "articles in JML" - so every document
        // elsewhere vanished from the tree while every FOLDER stayed, because
        // the folder list is not filtered by this call. The result was a
        // skeleton of folders with nothing in any of them, which reads as a
        // broken screen rather than as a selection. A tree earns its keep by
        // showing the whole shape at once; selecting a place inside it must not
        // destroy the view of everywhere else. In the tree, clicking a folder
        // SELECTS it - breadcrumb, highlight, and where a new folder or article
        // will go - and nothing more.
        //
        // Search and tags still filter the tree: those are questions about the
        // whole knowledge base, and a pruned tree is the answer.
        const treeShowsEverything = kbLayout === 'tree';
        const browsingTop = activeFolder === '' && !search && tagIds.length === 0
                         && !treeShowsEverything;
        if (browsingTop) {
            url += 'folder=root&';
        } else if (activeFolder !== '' && !treeShowsEverything) {
            url += `folder=${encodeURIComponent(activeFolder)}&`;
        }

        const response = await fetch(url);
        const data = await response.json();

        if (data.success) {
            articles = data.articles;
            kbArticlesLoaded = true;
            kbQueryActive = !!search || tagIds.length > 0;   // GH #477
            kbSearchTerms = data.terms || [];
            renderArticleList();
        } else {
            articleList.innerHTML = '<div class="no-results">' + escapeHtml(window.t('knowledge.list.error_loading')) + '</div>';
        }
    } catch (error) {
        console.error('Error loading articles:', error);
        articleList.innerHTML = '<div class="no-results">' + escapeHtml(window.t('knowledge.list.failed_load')) + '</div>';
    }
}

// Render tag filters in sidebar
function renderTagFilters() {
    const container = document.getElementById('tagFilterList');

    if (tags.length === 0) {
        container.innerHTML = '<div class="no-results">' + escapeHtml(window.t('knowledge.sidebar.no_tags')) + '</div>';
        return;
    }

    /* GH #640: the chosen tags first, then A-Z; the search box (above 8 tags) narrows the rest -
       never the chosen ones, so what the list is filtered by is always in view. */
    const search = document.getElementById('kbTagSearch');
    if (search) {
        search.hidden = tags.length <= 8;
        if (!search.dataset.bound) { search.dataset.bound = '1'; search.addEventListener('input', renderTagFilters); }
    }
    const q = search && !search.hidden ? search.value.trim().toLowerCase() : '';
    const isOn = t => activeTagFilters.includes(t.id);
    const shown = tags.filter(t => isOn(t) || !q || String(t.name).toLowerCase().includes(q))
                      .sort((a, b) => (isOn(b) ? 1 : 0) - (isOn(a) ? 1 : 0));
    container.innerHTML = shown.map(tag => `
        <div class="tag-filter ${activeTagFilters.includes(tag.id) ? 'active' : ''}"
             onclick="toggleTagFilter(${tag.id})">
            ${escapeHtml(tag.name)}
            <span class="tag-count">(${tag.article_count || 0})</span>
        </div>
    `).join('')
        + (q && !shown.length ? '<div class="no-results">' + escapeHtml(window.t('knowledge.sidebar.no_tags')) + '</div>' : '')
        // GH #463: only a Knowledge administrator may tidy the tags away, and only when the
        // sidebar suggests there is something to tidy (a 0 count). The server decides what is
        // really unused - the count leaves out archived articles and ones this analyst cannot see.
        + (kbCanManagePerms && tags.some(t => Number(t.article_count) === 0)
            ? '<button type="button" class="kb-tags-tidy" onclick="kbDeleteUnusedTags()">' + escapeHtml(window.t('knowledge.tags.delete_unused')) + '</button>'
            : '');
}

/**
 * GH #463: delete the tags no article uses at all (archived and drafts included). Asks the
 * server which they are, names them in the confirmation, then sends exactly those ids - the
 * server re-checks each, so one that gained an article in between is kept.
 */
async function kbDeleteUnusedTags() {
    try {
        const r = await fetch(API_BASE + 'knowledge_tags.php?action=unused');
        const d = await r.json();
        if (!d.success) { showToast(d.error || window.t('knowledge.tags.failed'), 'error'); return; }
        const unused = d.tags || [];
        if (!unused.length) { showToast(window.t('knowledge.tags.none_unused'), 'success'); return; }
        const names = unused.map(t => t.name).join(', ');
        if (!await kbConfirm({
            title: window.t('knowledge.tags.delete_unused'),
            message: window.t(unused.length === 1 ? 'knowledge.tags.delete_unused_one' : 'knowledge.tags.delete_unused_confirm',
                { count: unused.length, names: names }),
            okLabel: window.t('knowledge.tags.delete'),
            okClass: 'danger'
        })) return;
        const del = await fetch(API_BASE + 'knowledge_tags.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'delete_unused', ids: unused.map(t => t.id) })
        });
        const res = await del.json();
        if (!res.success) { showToast(res.error || window.t('knowledge.tags.failed'), 'error'); return; }
        showToast(window.t('knowledge.tags.deleted', { count: res.deleted }), 'success');
        // A deleted tag that was an active filter must stop filtering.
        const gone = new Set(unused.map(t => Number(t.id)));
        const before = activeTagFilters.length;
        activeTagFilters = activeTagFilters.filter(id => !gone.has(Number(id)));
        await loadTags();
        if (activeTagFilters.length !== before) loadArticles(document.getElementById('articleSearch').value, activeTagFilters);
    } catch (e) {
        showToast(window.t('knowledge.tags.failed'), 'error');
    }
}

// Toggle tag filter
function toggleTagFilter(tagId) {
    const index = activeTagFilters.indexOf(tagId);
    if (index === -1) {
        activeTagFilters.push(tagId);
    } else {
        activeTagFilters.splice(index, 1);
    }
    renderTagFilters();
    loadArticles(document.getElementById('articleSearch').value, activeTagFilters);
}

/*
 * Selecting more than one article.
 *
 * ⚠️ THE CONSTRAINT THAT SHAPES ALL OF THIS: a plain click on a card must open
 * the article. That is what a card is for, and Ed ruled it out of scope for
 * selection early — so the tickets inbox model, where a plain click on a row
 * selects it and a modifier extends, cannot simply be copied across. The
 * TICKBOX is the selection mechanism here; the card body stays a link.
 *
 * What that leaves, and what is implemented:
 *
 *   tickbox click          toggle that one, and become the anchor
 *   Shift + tickbox        take the block from the anchor to here
 *   Ctrl/Shift + card      select rather than open — the modifier is a clear
 *                          statement of intent, so the card can serve both
 *   Arrow up/down          move the focused row (and select just it)
 *   Shift + arrow          extend the block from the anchor
 *   Ctrl + arrow           move the focus WITHOUT changing the selection
 *   Space                  toggle the focused row
 *   Ctrl + A               select everything on screen
 *   Escape                 clear
 *
 * Selection survives a re-render — it lives in a Set here, not in the DOM —
 * because filtering to "VPN", ticking six, then filtering to "printer" and
 * ticking four more is the whole point.
 */
const kbSelected = new Set();

// Where a Shift-range measures FROM. It deliberately does NOT move when a range
// is taken, so a second Shift-click re-measures from the same origin and can
// shrink the block as well as grow it.
let kbAnchorId = null;
// The row the keyboard is on. Separate from the anchor: Ctrl+arrow moves this
// without disturbing the origin of a range.
let kbFocusId = null;

/**
 * The article ids in the order they are ON SCREEN.
 *
 * ⚠️ NOT the order of `articles`. The details view sorts by whichever column
 * was clicked, and the tree groups by folder — so a Shift-range built from the
 * data order would select rows the user never saw between the two they clicked.
 * A range means "everything BETWEEN these two, as displayed", which makes the
 * DOM the only honest source.
 */
function kbVisibleArticleIds() {
    return Array.from(document.querySelectorAll('#articleList [data-article]'))
                .map(el => Number(el.dataset.article))
                .filter(id => !Number.isNaN(id));
}

/** Returns the on-screen row element for an article id. */
function kbRowEl(id) {
    return document.querySelector('#articleList [data-article="' + id + '"]');
}

/** Repaint ticks, row highlighting and the bar from the Set. */
function kbRenderSelection() {
    document.querySelectorAll('#articleList [data-article]').forEach(el => {
        const id = Number(el.dataset.article);
        const on = kbSelected.has(id);
        el.classList.toggle('kb-row-selected', on);
        el.classList.toggle('kb-row-focus', id === kbFocusId);
        const cb = el.querySelector('.article-select input[type="checkbox"]');
        if (cb) cb.checked = on;
    });
    renderBulkBar();
}

/** Replaces the selection with the given article ids, optionally moving the anchor and the focus, and repaints. */
function kbSetSelection(ids, { anchor = null, focus = null } = {}) {
    kbSelected.clear();
    ids.forEach(id => kbSelected.add(id));
    if (anchor !== null) kbAnchorId = anchor;
    if (focus !== null) kbFocusId = focus;
    kbRenderSelection();
}

/** Everything between the anchor and `id`, as displayed. */
function kbSelectRangeTo(id, { add = false } = {}) {
    const ids = kbVisibleArticleIds();
    const from = ids.indexOf(kbAnchorId === null ? id : kbAnchorId);
    const to = ids.indexOf(id);
    if (from === -1 || to === -1) { kbToggleOne(id); return; }
    const block = ids.slice(Math.min(from, to), Math.max(from, to) + 1);
    if (!add) kbSelected.clear();
    block.forEach(x => kbSelected.add(x));
    kbFocusId = id;                 // the anchor stays put, on purpose
    kbRenderSelection();
}

/** Toggles one article in or out of the selection and makes it the anchor and the focused row. */
function kbToggleOne(id) {
    if (kbSelected.has(id)) kbSelected.delete(id); else kbSelected.add(id);
    kbAnchorId = id;
    kbFocusId = id;
    kbRenderSelection();
}

/**
 * A click on the tick itself. Returns nothing — the tick is the mechanism, so
 * this never opens anything.
 */
function kbCheckboxClick(e, id) {
    e.stopPropagation();            // the card underneath opens the article
    // TRAP: cancelling an input click restores its old checked state after we repaint it.
    if (e.target.tagName !== 'INPUT') e.preventDefault(); // a label click must not activate the input again
    if (e.shiftKey) kbSelectRangeTo(id, { add: true });
    else kbToggleOne(id);
}

/**
 * A click on the row itself. Returns true if it was handled as a SELECTION, in
 * which case the caller must not open the article.
 *
 * ⚠️ Only a modifier can do this. A bare click opens the article, always — that
 * is the rule the rest of this file is built around.
 */
function kbRowSelectClick(e, id) {
    const ctrl = e.ctrlKey || e.metaKey;
    if (e.shiftKey) { e.preventDefault(); kbSelectRangeTo(id, { add: ctrl }); return true; }
    if (ctrl) { e.preventDefault(); kbToggleOne(id); return true; }
    return false;
}

/** Every article row's onclick. */
function kbRowClick(e, id) {
    if (kbRowSelectClick(e, id)) return;
    viewArticle(id);
}

/** Clears the selection, the anchor and the focus. */
function clearArticleSelection() {
    kbSelected.clear();
    kbAnchorId = null;
    kbFocusId = null;
    kbRenderSelection();
}

/** Selects every article row currently on screen. */
function selectAllVisibleArticles() {
    // ⚠️ What is ON SCREEN, not every article loaded. In the tree that is the
    // whole knowledge base; in a folder it is that folder. Either way it is
    // what the person can see, which is what "all" has to mean or the count in
    // the bar describes a selection nobody can inspect.
    kbSetSelection(kbVisibleArticleIds());
}

/**
 * Moves the keyboard focus up or down a row, either selecting just that row, extending the range from
 * the anchor, or keeping the selection as it is.
 */
function kbMoveFocus(delta, { extend = false, keepSelection = false } = {}) {
    const ids = kbVisibleArticleIds();
    if (!ids.length) return;
    let i = ids.indexOf(kbFocusId);
    if (i === -1) i = delta > 0 ? -1 : 0;
    const next = Math.max(0, Math.min(ids.length - 1, i + delta));
    const id = ids[next];

    if (extend) {
        if (kbAnchorId === null) kbAnchorId = kbFocusId === null ? id : kbFocusId;
        kbSelectRangeTo(id);
    } else if (keepSelection) {
        kbFocusId = id;
        kbRenderSelection();
    } else {
        kbSetSelection([id], { anchor: id, focus: id });
    }
    const el = kbRowEl(id);
    if (el && el.scrollIntoView) el.scrollIntoView({ block: 'nearest' });
}

/**
 * ⚠️ A DOCUMENT-LEVEL KEY HANDLER IN A MODULE THAT CONTAINS A RICH TEXT EDITOR
 * has to be paranoid about when it is allowed to act. Swallowing Space or
 * Ctrl+A while somebody is writing an article would be a far worse bug than
 * the one this fixes, so the guards come first and refuse by default.
 */
function kbSelectionKeydown(e) {
    const listView = document.getElementById('articleListView');
    if (!listView || listView.style.display === 'none') return;   // not on the list
    if (document.querySelector('.kb-modal-backdrop, .kb-perm-modal')) return;

    const t = e.target;
    if (t && (t.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName))) return;

    if (e.key === 'Escape') { if (kbSelected.size) { clearArticleSelection(); e.preventDefault(); } return; }

    if ((e.ctrlKey || e.metaKey) && (e.key === 'a' || e.key === 'A')) {
        selectAllVisibleArticles(); e.preventDefault(); return;
    }
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        kbMoveFocus(e.key === 'ArrowDown' ? 1 : -1, {
            extend: e.shiftKey,
            keepSelection: (e.ctrlKey || e.metaKey) && !e.shiftKey,
        });
        e.preventDefault(); return;
    }
    if (e.key === ' ' || e.key === 'Spacebar') {
        if (kbFocusId !== null) { kbToggleOne(kbFocusId); e.preventDefault(); }
        return;
    }
    if (e.key === 'Enter' && kbFocusId !== null) { viewArticle(kbFocusId); e.preventDefault(); }
}
document.addEventListener('keydown', kbSelectionKeydown);

/** The tick, rendered the same way in every view that has rows. */
function kbSelectBox(id) {
    return `<label class="article-select" onclick="kbCheckboxClick(event, ${id})"
                   title="${escapeHtml(window.t('knowledge.bulk.select_title'))}">
                <input type="checkbox" ${kbSelected.has(id) ? 'checked' : ''} tabindex="-1">
            </label>`;
}

/**
 * Shows the bulk-action bar with the selected count while anything is selected and refreshes its
 * folder list, or hides it.
 */
function renderBulkBar() {
    const bar = document.getElementById('kbBulkBar');
    if (!bar) return;
    const n = kbSelected.size;
    if (n === 0) { bar.style.display = 'none'; return; }
    bar.style.display = '';
    const countEl = document.getElementById('kbBulkCount');
    if (countEl) {
        countEl.textContent = window.t(n === 1 ? 'knowledge.bulk.selected_one' : 'knowledge.bulk.selected', { count: n });
    }
    kbRenderBulkFolders();
}

/**
 * "Move them to…" — the folder list, rebuilt whenever the bar appears because
 * folders can be created while a selection is held.
 */
function kbRenderBulkFolders() {
    const sel = document.getElementById('kbBulkFolder');
    if (!sel) return;
    const keep = sel.value;
    const opts = ['<option value="">' + escapeHtml(window.t('knowledge.bulk.move_choose')) + '</option>',
                  '<option value="root">' + escapeHtml(window.t('knowledge.folders.root')) + '</option>'];
    /**
     * Walks the folders from a parent, adding an indented option for each one to the bulk "Move" list in
     * name order.
     */
    const walk = (parent, depth) => {
        kbFolders.filter(f => String(f.parent_id) === String(parent) || (parent === null && f.parent_id === null))
                 .sort((a, b) => String(a.name).localeCompare(String(b.name), undefined, { numeric: true, sensitivity: 'base' }))
                 .forEach(f => {
                     opts.push('<option value="' + f.id + '">' + '&nbsp;'.repeat(depth * 3) + escapeHtml(f.name) + '</option>');
                     walk(f.id, depth + 1);
                 });
    };
    walk(null, 0);
    sel.innerHTML = opts.join('');
    if (keep) sel.value = keep;
}

/**
 * Move everything selected into one folder.
 *
 * ⚠️ ONE AT A TIME THROUGH THE ORDINARY ENDPOINT, not a new bulk one. Every
 * move then goes through the same permission checks, the same audit entry and
 * the same cycle refusal as a drag does — a bulk path that reimplemented any of
 * that would be a second place for the rules to drift.
 */
async function applyBulkMove() {
    const sel = document.getElementById('kbBulkFolder');
    const value = sel ? sel.value : '';
    if (!value || kbSelected.size === 0) return;
    const folderId = value === 'root' ? null : Number(value);
    const btn = document.getElementById('kbBulkMove');
    if (btn) { btn.disabled = true; btn.textContent = window.t('knowledge.bulk.applying'); }

    let moved = 0, failed = 0;
    for (const id of Array.from(kbSelected)) {
        try {
            // ⚠️ API_BASE, never a hardcoded relative path. This page is
            // reachable at more than one URL depth, and a relative path is
            // correct at exactly one of them - the fault behind GH #74.
            const r = await fetch(API_BASE + 'folders.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'move_article', article_id: id, folder_id: folderId }),
            });
            const data = await r.json();
            if (data.success) moved++; else failed++;
        } catch (_) { failed++; }
    }

    if (btn) { btn.disabled = false; btn.textContent = window.t('knowledge.bulk.move'); }
    if (failed && moved) showToast(window.t('knowledge.bulk.moved_partial', { moved: moved, failed: failed }), 'warning');
    else if (failed) showToast(window.t('knowledge.bulk.move_failed'), 'error');
    else showToast(window.t('knowledge.bulk.moved', { count: moved }), 'success');

    clearArticleSelection();
    loadFolders();
    loadArticles(document.getElementById('articleSearch').value, activeTagFilters);
}

/**
 * Sets the chosen audience on every selected article in one call to knowledge_bulk_audience.php and
 * reports any articles that could not be changed.
 */
async function applyBulkAudience() {
    const select = document.getElementById('kbBulkAudience');
    const audience = select ? select.value : '';
    if (!audience || kbSelected.size === 0) return;

    const ids = Array.from(kbSelected);
    const btn = document.getElementById('kbBulkApply');
    if (btn) { btn.disabled = true; btn.textContent = window.t('knowledge.bulk.applying'); }

    try {
        const response = await fetch('../api/knowledge/knowledge_bulk_audience.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ ids: ids, audience: audience })
        });
        const data = await response.json();

        if (!data.success) {
            showToast(data.error || window.t('knowledge.bulk.failed'), 'error');
            return;
        }

        // Report partial success honestly: silently skipping articles the analyst
        // can't reach is how someone believes a document is published when it
        // isn't.
        if (data.failed && data.failed.length) {
            showToast(window.t('knowledge.bulk.partial', {
                updated: data.updated, failed: data.failed.length
            }), 'error');
        } else {
            showToast(window.t('knowledge.bulk.done', { count: data.updated }), 'success');
        }

        clearArticleSelection();
        loadArticles();
    } catch (e) {
        showToast(window.t('knowledge.bulk.failed'), 'error');
    } finally {
        if (btn) { btn.disabled = false; btn.textContent = window.t('knowledge.bulk.apply'); }
    }
}

// Render article list
function renderArticleList() {
    const container = document.getElementById('articleList');
    const countEl = document.getElementById('articleCount');

    // ⚠️ NOTHING IS DRAWN UNTIL THE ARTICLES HAVE ARRIVED, and this is a bug I
    // introduced. `articles` starts as [], and I added several callers that
    // repaint the list — applyBrowseMode(), applyLayout(), loadFolders() — every
    // one of which can fire before the fetch returns. Each painted the empty
    // state over the spinner, so a refresh flashed "No articles found", then a
    // count of 0, then the real content.
    //
    // An empty array means TWO different things: "nothing here" and "not asked
    // yet". Only the first deserves an empty state; the second is a spinner. The
    // flag is what tells them apart, because the array cannot.
    if (!kbArticlesLoaded) {
        if (container && !container.querySelector('.spinner')) {
            container.innerHTML = '<div class="loading"><div class="spinner"></div></div>';
        }
        if (countEl) countEl.textContent = '';
        return;
    }

    if (kbStartActive) return;   // GH #480: the Start view owns the pane until you leave it
    countEl.textContent = window.t(articles.length === 1 ? 'knowledge.list.count_one' : 'knowledge.list.count', { count: articles.length });
    renderBreadcrumb();

    // The tree and the details table both draw folders and articles together, so
    // each replaces the whole pane rather than sitting above the usual rows.
    container.className = 'article-list kb-layout-' + kbLayout;
    // ⚠️ EVERY PATH OUT OF THIS FUNCTION HAS TO REPAINT THE SELECTION. The ticks
    // come out right because each row asks the Set as it is built, but the row
    // HIGHLIGHT is a class applied afterwards - so without this, changing view
    // or searching left the ticks on and the highlighting off, which reads as a
    // half-selected list.
    // GH #477: searching or filtering by tag shows the same result list in every layout.
    if (kbQueryActive) {
        container.className = 'article-list kb-layout-results';
        container.innerHTML = kbRenderResults();
        kbRenderSelection();
        return;
    }
    if (kbLayout === 'tree') {
        container.innerHTML = renderTreeLayout();
        kbRenderSelection();
        return;
    }
    if (kbLayout === 'details') {
        container.innerHTML = renderDetailsLayout();
        kbRenderSelection();
        return;
    }

    // ⚠️ An empty FOLDER is not an empty knowledge base. Showing "create your
    // first article" inside a folder that merely holds subfolders would be
    // alarming and wrong — and it would hide the subfolders, which are the only
    // way further in.
    const folderRows = renderFolderRows();
    if (articles.length === 0 && !folderRows) {
        container.innerHTML = `
            <div class="empty-state">
                <div class="empty-state-icon">📚</div>
                <div class="empty-state-text">${escapeHtml(window.t(
                    activeFolder === '' ? 'knowledge.list.no_articles' : 'knowledge.folders.empty'))}</div>
                <button class="btn btn-primary" onclick="openCreateArticle()">${escapeHtml(window.t('knowledge.list.create_first'))}</button>
            </div>
        `;
        return;
    }

    // ⚠️ BY NAME, not newest-first. The API returns articles in modified order,
    // which suits a feed of recent work and not a folder you are looking
    // something up in - and it left the folders sorted alphabetically above a
    // list of documents that were not, which reads as no order at all. The tree
    // was fixed first; Ed spotted that cards had the same fault. Sorted on a
    // COPY so nothing else that reads `articles` is disturbed.
    const ordered = articles.slice().sort((a, b) =>
        String(a.title).localeCompare(String(b.title), undefined, { numeric: true, sensitivity: 'base' }));

    const mixed = kbListIsMixed();   // GH #481: name each row's folder when they differ
    container.innerHTML = folderRows + ordered.map(article => `
        <div class="article-card" onclick="kbRowClick(event, ${article.id})"
             data-article="${article.id}"
             draggable="true"
             ondragstart="kbDragStart(event, 'article', ${article.id})"
             ondragend="kbDragEnd()"
             oncontextmenu="kbContextMenu(event, 'article', ${article.id}, ${jsAttr(article.title)})">
            ${kbSelectBox(article.id)}
            <div class="article-card-title">${
                // ↗ it is here via a shortcut; 🔒 it carries its OWN permissions.
                // The second is the §9 badge: an exception you cannot see from
                // the list is an exception nobody will ever audit.
                (kbRowIsShortcut(article.id) ? '<span class="kb-badge" title="' + escapeHtml(window.t('knowledge.folders.is_shortcut')) + '">↗</span> ' : '')
              + (Number(article.inherit_permissions) === 0 ? '<span class="kb-badge" title="' + escapeHtml(window.t('knowledge.exceptions.own_rules')) + '">🔒</span> ' : '')
            }${escapeHtml(article.title)}${Number(article.is_published) === 0 ? ' <span class="kb-draft-badge">' + escapeHtml(window.t('knowledge.detail.draft')) + '</span>' : ''}${kbStateBadges(article)}</div>
            <div class="article-card-preview">${escapeHtml(article.preview || '')}</div>
            <div class="article-card-meta">
                <div class="article-card-tags">
                    ${renderCardTags(article)}
                </div>
                <div class="article-card-info">
                    ${kbCardPerson(article)}
                    <span class="kb-card-date">${formatDate(article.modified_datetime)}</span>
                    ${kbFolderLabel(article, mixed)}
                </div>
            </div>
        </div>
    `).join('');
    kbRenderSelection();
}

/**
 * GH #477: the answer to a search or a tag filter - one row per article, best match
 * first (the server ranks: title hits above body hits), each with its folder path,
 * tags, date and the text around the hit with the words highlighted. The active
 * tags are chips that can be removed; tags and words combine.
 */
function kbRenderResults() {
    const chips = activeTagFilters.map(id => {
        const tg = tags.find(t => Number(t.id) === Number(id));
        return `<span class="kb-filter-chip">🏷 ${escapeHtml(tg ? tg.name : String(id))}
            <button type="button" onclick="toggleTagFilter(${Number(id)})" title="${escapeHtml(window.t('knowledge.results.remove_tag'))}" aria-label="${escapeHtml(window.t('knowledge.results.remove_tag'))}">&times;</button></span>`;
    }).join('');
    const head = chips ? `<div class="kb-filter-chips">${chips}</div>` : '';
    if (!articles.length) {
        return head + `<div class="no-results">${escapeHtml(window.t('knowledge.results.none'))}</div>`;
    }
    return head + articles.map(article => `
        <div class="kb-result article-card" onclick="kbRowClick(event, ${article.id})" data-article="${article.id}"
             oncontextmenu="kbContextMenu(event, 'article', ${article.id}, ${jsAttr(article.title)})">
            ${kbSelectBox(article.id)}
            <div class="kb-result-title">${kbMark(article.title)}${Number(article.is_published) === 0 ? ' <span class="kb-draft-badge">' + escapeHtml(window.t('knowledge.detail.draft')) + '</span>' : ''}${kbStateBadges(article)}</div>
            <div class="kb-result-meta">${kbFolderLabel(article, true)}<span class="kb-card-date">${formatDate(article.modified_datetime)}</span></div>
            <div class="kb-result-excerpt">${kbMark(article.excerpt || article.preview || '')}</div>
            <div class="article-card-tags">${renderCardTags(article)}</div>
        </div>`).join('');
}

/**
 * Escape text and wrap the search words in <mark>. Split on the RAW text and escape
 * each piece - marking already-escaped HTML could cut through an entity (&amp;).
 */
function kbMark(text) {
    text = String(text == null ? '' : text);
    const words = (kbSearchTerms || []).map(w => String(w).replace(/\*+$/, '')).filter(w => w.length > 1);
    if (!words.length) return escapeHtml(text);
    const re = new RegExp('(' + words.map(w => w.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).join('|') + ')', 'giu');
    return text.split(re).map((part, i) => i % 2 ? '<mark class="kb-hit">' + escapeHtml(part) + '</mark>' : escapeHtml(part)).join('');
}


/**
 * GH #477: an article opened from search results shows the search words highlighted,
 * with a button above the text to hide (and show) them again. Text nodes only, so no
 * markup is touched; run again after every render.
 */
let kbHighlightOn = true;
function kbHighlightArticle() {
    const body = document.querySelector('#articleContent .article-content-body');
    if (!body) return;
    body.querySelectorAll('mark.kb-hit').forEach(m => m.replaceWith(document.createTextNode(m.textContent)));
    body.normalize();
    const old = document.getElementById('kbHitToggle');
    if (old) old.remove();
    const words = (kbSearchTerms || []).map(w => String(w).replace(/\*+$/, '')).filter(w => w.length > 1);
    if (!kbQueryActive || !words.length) return;
    if (kbHighlightOn) {
        const re = new RegExp('(' + words.map(w => w.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).join('|') + ')', 'giu');
        const walker = document.createTreeWalker(body, NodeFilter.SHOW_TEXT);
        const nodes = [];
        // TRAP: a /g regex keeps lastIndex between test() calls - reset it per node or matches are skipped.
        while (walker.nextNode()) { re.lastIndex = 0; if (re.test(walker.currentNode.nodeValue)) nodes.push(walker.currentNode); }
        nodes.forEach(node => {
            re.lastIndex = 0;
            const frag = document.createDocumentFragment();
            node.nodeValue.split(re).forEach((part, i) => {
                if (!part) return;
                if (i % 2) { const m = document.createElement('mark'); m.className = 'kb-hit'; m.textContent = part; frag.appendChild(m); }
                else frag.appendChild(document.createTextNode(part));
            });
            node.replaceWith(frag);
        });
    }
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.id = 'kbHitToggle';
    btn.className = 'kb-hit-toggle';
    btn.textContent = window.t(kbHighlightOn ? 'knowledge.results.hide_highlights' : 'knowledge.results.show_highlights');
    btn.onclick = () => { kbHighlightOn = !kbHighlightOn; kbHighlightArticle(); };
    // TRAP: above the table-of-contents host, never just before the body. The body sits in
    // .kb-article-grid, which on a long article is a two-column grid (text | contents): a
    // button inserted there became the first grid cell, took the text's column and pushed
    // the article into the narrow contents column (found 2026-12-05).
    (body.closest('.kb-toc-host') || body).before(btn);
}


/**
 * GH #480: the Start view - what an analyst usually wants first: a search box, the
 * articles changed lately, my articles (reviews due first), my drafts, the most
 * read in 30 days and my pinned articles. Every list comes from
 * api/knowledge/knowledge_start.php, which applies the same visibility clause as
 * the article list. "Open Knowledge here" is each analyst's own preference
 * (knowledge_open_at); unset, Knowledge opens at Home as before.
 */
async function kbShowStart() {
    kbStartActive = true;
    if (document.getElementById('articleDetailView').style.display === 'block') showView('list');
    const box = document.getElementById('articleSearch');
    if (box) box.value = '';
    activeTagFilters = [];
    renderTagFilters();
    renderFolderTree(kbRootArticleCount);
    const container = document.getElementById('articleList');
    container.className = 'article-list kb-start';
    container.innerHTML = '<div class="loading"><div class="spinner"></div></div>';
    const countEl = document.getElementById('articleCount');
    if (countEl) countEl.textContent = '';
    let d = null;
    try { d = await (await fetch(API_BASE + 'knowledge_start.php')).json(); } catch (e) { d = null; }
    if (!kbStartActive) return;   // left Start while it loaded
    if (!d || !d.success) {
        container.innerHTML = '<div class="no-results">' + escapeHtml(window.t('knowledge.start.failed')) + '</div>';
        return;
    }
    const openAt = await kbGetOpenAt();
    const row = (a, extra) => `<a href="#" class="kb-start-item" onclick="event.preventDefault();viewArticle(${Number(a.id)})">
            <span class="kb-start-title">${escapeHtml(a.title)}${Number(a.is_published) === 0 ? ' <span class="kb-draft-badge">' + escapeHtml(window.t('knowledge.detail.draft')) + '</span>' : ''}${kbStateBadges(a)}</span>
            <span class="kb-start-meta">${extra || formatDate(a.modified_datetime)}</span></a>`;
    const section = (key, items, extra) => `<section class="kb-start-section">
            <h3>${escapeHtml(window.t('knowledge.start.' + key))}</h3>
            ${items.length ? items.map(a => row(a, extra ? extra(a) : '')).join('') : '<div class="kb-start-empty">' + escapeHtml(window.t('knowledge.start.' + key + '_none')) + '</div>'}
        </section>`;
    container.innerHTML = `
        <div class="kb-start-search">
            <input type="search" id="kbStartSearch" placeholder="${escapeHtml(window.t('knowledge.start.search_ph'))}"
                   onkeydown="if (event.key === 'Enter') { document.getElementById('articleSearch').value = this.value; debounceSearch({ key: 'Enter' }); }">
        </div>
        <div class="kb-start-grid">
            ${section('pinned', d.pinned || [])}
            ${section('mine', d.mine || [])}
            ${section('recent', d.recent || [])}
            ${section('most_read', d.most_read || [], a => window.t('knowledge.start.reads', { n: a.read_count }))}
            ${section('drafts', d.drafts || [])}
        </div>
        <label class="kb-start-pref"><input type="checkbox" id="kbOpenAtStart" ${openAt === 'start' ? 'checked' : ''}
               onchange="kbSetOpenAt(this.checked ? 'start' : '')"> ${escapeHtml(window.t('knowledge.start.open_here'))}</label>`;
    const input = document.getElementById('kbStartSearch');
    if (input) input.focus();
}

/** The analyst's own "open Knowledge at" preference: 'start' or '' (Home). */
async function kbGetOpenAt() {
    try {
        const d = await (await fetch('../api/system/get_user_preference.php?key=' + encodeURIComponent(KB_OPEN_AT_KEY), { credentials: 'same-origin' })).json();
        return d.success && d.value === 'start' ? 'start' : '';
    } catch (e) { return ''; }
}

function kbSetOpenAt(value) {
    fetch('../api/system/set_user_preference.php', {
        method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ key: KB_OPEN_AT_KEY, value: value })
    }).then(r => r.json()).then(d => showToast(window.t(d.success ? 'knowledge.start.pref_saved' : 'knowledge.toast.load_failed'), d.success ? 'success' : 'error'))
      .catch(() => showToast(window.t('knowledge.toast.load_failed'), 'error'));
}

/** GH #480: Pin / Unpin in the open article's More menu - my own list, nobody else's. */
async function kbRefreshPinItem() {
    const item = document.getElementById('kbArticlePinBtn');
    if (!item || !currentArticle) return;
    item.dataset.pinned = '';
    try {
        const d = await (await fetch(API_BASE + 'knowledge_pin.php?article_id=' + Number(currentArticle.id))).json();
        if (!d.success) { item.style.display = 'none'; return; }
        item.dataset.pinned = d.pinned ? '1' : '';
        item.querySelector('.kb-pin-label').textContent = window.t(d.pinned ? 'knowledge.start.unpin' : 'knowledge.start.pin');
        item.style.display = '';
    } catch (e) { item.style.display = 'none'; }
}

async function kbTogglePin() {
    const item = document.getElementById('kbArticlePinBtn');
    if (!item || !currentArticle) return;
    const want = item.dataset.pinned !== '1';
    try {
        const d = await (await fetch(API_BASE + 'knowledge_pin.php', { method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ article_id: Number(currentArticle.id), pinned: want }) })).json();
        if (!d.success) { showToast(d.error || window.t('knowledge.toast.load_failed'), 'error'); return; }
        showToast(window.t(d.pinned ? 'knowledge.start.pinned_toast' : 'knowledge.start.unpinned_toast'), 'success');
    } catch (e) { showToast(window.t('knowledge.toast.load_failed'), 'error'); }
    kbRefreshPinItem();
}


/**
 * GH #468: "Was this helpful?" at the end of an article, "Report as outdated", and -
 * for analysts only - the comments readers left, which the article's owner (or a
 * Knowledge manager) can mark resolved. api/knowledge/article_feedback.php.
 */
async function kbLoadFeedback(data) {
    const box = document.getElementById('kbFeedback');
    if (!box || !currentArticle) return;
    const articleId = Number(currentArticle.id);
    if (!data) {
        try { data = await (await fetch(API_BASE + 'article_feedback.php?article_id=' + articleId)).json(); } catch (e) { data = null; }
    }
    if (!currentArticle || Number(currentArticle.id) !== articleId) return;   // moved on while it loaded
    if (!data || !data.success || !data.ready) { box.innerHTML = ''; return; }
    const T = (k, p) => window.t('knowledge.feedback.' + k, p);
    const mine = data.mine;
    const comments = (data.comments || []).map(c => `
        <li class="kb-fb-comment${c.resolved_datetime ? ' resolved' : ''}">
            <span class="kb-fb-kind">${escapeHtml(T(c.kind === 'outdated' ? 'kind_outdated' : 'kind_no'))}</span>
            <span class="kb-fb-text">${escapeHtml(c.comment)}</span>
            <span class="kb-fb-meta">${escapeHtml(c.who || T('someone'))}${c.who_kind === 'portal' ? ' (' + escapeHtml(T('portal')) + ')' : ''} · ${formatDate(c.updated_datetime)}${c.resolved_datetime ? ' · ' + escapeHtml(T('resolved_by', { name: c.resolved_by || '' })) : ''}</span>
            ${data.can_resolve ? `<button type="button" class="kb-fb-resolve" onclick="kbFeedbackPost({ action: 'resolve', feedback_id: ${Number(c.id)}, resolved: ${c.resolved_datetime ? 'false' : 'true'} })">${escapeHtml(T(c.resolved_datetime ? 'reopen' : 'resolve'))}</button>` : ''}
        </li>`).join('');
    box.innerHTML = `
        <div class="kb-fb-vote">
            <span>${escapeHtml(T('question'))}</span>
            <button type="button" class="kb-fb-btn${mine && mine.helpful ? ' on' : ''}" onclick="kbFeedbackPost({ action: 'vote', helpful: true })">${escapeHtml(T('yes'))}</button>
            <button type="button" class="kb-fb-btn${mine && !mine.helpful ? ' on' : ''}" onclick="kbFeedbackNo()">${escapeHtml(T('no'))}</button>
            <span class="kb-fb-count">${escapeHtml(T('counts', { yes: data.yes, no: data.no }))}</span>
            <button type="button" class="kb-fb-link" onclick="kbFeedbackOutdated()">${escapeHtml(T('report'))}</button>
        </div>
        <div class="kb-fb-form" id="kbFbForm" hidden>
            <textarea id="kbFbText" rows="2" placeholder=""></textarea>
            <button type="button" class="btn btn-primary btn-sm" id="kbFbSend"></button>
        </div>
        ${comments ? `<details class="kb-fb-list"${data.open ? ' open' : ''}><summary>${escapeHtml(T('comments', { n: data.comments.length, open: data.open }))}</summary><ul>${comments}</ul></details>` : ''}`;
}

/** Open the comment box for a No (optional comment) or an outdated report (comment needed). */
function kbFeedbackForm(kind) {
    const form = document.getElementById('kbFbForm');
    const text = document.getElementById('kbFbText');
    const send = document.getElementById('kbFbSend');
    if (!form) return;
    form.hidden = false;
    text.value = '';
    text.placeholder = window.t(kind === 'outdated' ? 'knowledge.feedback.outdated_ph' : 'knowledge.feedback.no_ph');
    send.textContent = window.t('knowledge.feedback.send');
    send.onclick = () => kind === 'outdated'
        ? kbFeedbackPost({ action: 'outdated', comment: text.value })
        : kbFeedbackPost({ action: 'vote', helpful: false, comment: text.value });
    text.focus();
}
function kbFeedbackNo() { kbFeedbackForm('no'); }
function kbFeedbackOutdated() { kbFeedbackForm('outdated'); }

async function kbFeedbackPost(body) {
    if (!currentArticle) return;
    if (body.action === 'outdated' && !String(body.comment || '').trim()) {
        showToast(window.t('knowledge.feedback.outdated_need'), 'error');
        return;
    }
    try {
        const d = await (await fetch(API_BASE + 'article_feedback.php', { method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(Object.assign({ article_id: Number(currentArticle.id) }, body)) })).json();
        if (!d.success) { showToast(d.error || window.t('knowledge.toast.load_failed'), 'error'); return; }
        if (body.action !== 'resolve') showToast(window.t(body.action === 'outdated' ? 'knowledge.feedback.reported' : 'knowledge.feedback.thanks'), 'success');
        kbLoadFeedback(d);
    } catch (e) { showToast(window.t('knowledge.toast.load_failed'), 'error'); }
}

// Debounced search
let kbSearchedFor = '';
function debounceSearch(e) {
    clearTimeout(searchTimeout);
    const enter = !!(e && e.key === 'Enter');
    searchTimeout = setTimeout(() => {
        const value = document.getElementById('articleSearch').value;
        // GH #475: a search from an open article shows its results, as a folder click does (#250).
        // Only a changed search or Enter: Tab or an arrow key landing in the box keeps the article.
        // TRAP: an open editor stays visible, so an unsaved draft is not hidden.
        if ((enter || value !== kbSearchedFor) && document.getElementById('articleDetailView').style.display === 'block') {
            showView('list');
        }
        kbSearchedFor = value;
        loadArticles(value, activeTagFilters);
    }, 300);
}

// View article detail
/**
 * GH #467: "Used in N tickets" under an article - every ticket a reply or note
 * linked it in, or that was linked to it by hand. The count is every ticket; the
 * list only the ones this analyst may open (api/knowledge/article_tickets.php).
 * Nothing is drawn while no ticket has used it.
 */
async function kbLoadTickets() {
    const box = document.getElementById('kbTickets');
    if (!box || !currentArticle) return;
    const articleId = currentArticle.id;
    let data = null;
    try { data = await (await fetch(API_BASE + 'article_tickets.php?id=' + articleId)).json(); } catch (e) { data = null; }
    if (!currentArticle || currentArticle.id !== articleId) return;
    if (!data || !data.success || !data.total) { box.innerHTML = ''; return; }
    const T = (k, p) => window.t('knowledge.tickets.' + k, p);
    const head = escapeHtml(T(data.total === 1 ? 'used_one' : 'used_many', { n: data.total }));
    const list = data.tickets || [];
    const rows = list.map(tk => `<li><a href="../tickets/?ticket_id=${Number(tk.id)}" target="_blank" rel="noopener">${escapeHtml(tk.ticket_number || ('#' + tk.id))}</a>
        <span class="kb-tickets-subject">${escapeHtml(tk.subject || '')}</span>
        <span class="kb-tickets-meta">${escapeHtml(tk.status || '')} &middot; ${escapeHtml(T('source_' + (tk.source || 'manual')))}</span></li>`).join('');
    const hidden = data.total - list.length;
    box.innerHTML = list.length
        ? `<details><summary>${head}</summary><ul class="kb-tickets-list">${rows}</ul>${hidden > 0 ? `<p class="kb-tickets-note">${escapeHtml(T('not_shown', { n: hidden }))}</p>` : ''}</details>`
        : `<p class="kb-tickets-head">${head}</p>`;
}

async function viewArticle(articleId) {
    try {
        const response = await fetch(`${API_BASE}knowledge_article.php?id=${articleId}`);
        const data = await response.json();

        if (data.success) {
            currentArticle = data.article;
            // The recent trail (#124) — recorded on success only, so an article
            // that failed to open never appears as one you read.
            if (window.trailVisit) window.trailVisit('knowledge_article', articleId);
            renderArticleDetail();
            showView('detail');
        } else {
            showToast(window.t('knowledge.toast.error_loading', { message: data.error }), 'error');
        }
    } catch (error) {
        console.error('Error:', error);
        showToast(window.t('knowledge.toast.load_failed'), 'error');
    }
}

/**
 * Publish the draft being read. Sends ONLY the id and is_published - like the
 * rename, it must not send a body back and overwrite an edit somebody has open.
 * Publishing fires the knowledge.published workflow event and refreshes the
 * article's search and AI index, exactly as a normal save does.
 */
async function publishCurrentArticle() {
    if (!currentArticle) return;
    const ok = await showConfirm({
        title: window.t('knowledge.confirm.publish_title'),
        message: window.t('knowledge.confirm.publish_message'),
        okLabel: window.t('knowledge.confirm.publish_ok'),
        okClass: 'primary'
    });
    if (!ok) return;
    try {
        const r = await fetch(API_BASE + 'knowledge_save.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ id: currentArticle.id, is_published: true })
        });
        const d = await r.json();
        if (!d.success) throw new Error(d.error || '');
        showToast(window.t('knowledge.toast.published'), 'success');
        loadArticles();
        viewArticle(currentArticle.id);
    } catch (e) {
        showToast(window.t('knowledge.toast.error_saving', { message: e.message }), 'error');
    }
}

// Render article detail
function renderArticleDetail() {
    const container = document.getElementById('articleContent');

    // The Permissions button appears only for someone who may change access.
    // Hidden rather than disabled: a control you can see but never use is a
    // question you have to ask somebody, every time.
    const permBtn = document.getElementById('kbArticlePermBtn');
    if (permBtn) permBtn.style.display = kbCanManagePerms ? '' : 'none';
    // The history names people and says when they read something, so it sits
    // behind the same capability as the access list rather than being open to
    // anyone who can open the article.
    const auditBtn = document.getElementById('kbArticleAuditBtn');
    if (auditBtn) auditBtn.style.display = kbCanManagePerms ? '' : 'none';
    // A draft (an AI write-up, a project tool's article, a REST import staged
    // with is_published=false) is not shown to requesters, the Help Centre, web
    // chat or AI answers until somebody publishes it. Before 5.7.0 nothing on
    // screen said so and nothing could publish it. Found reviewing PR #378.
    const isDraft = Number(currentArticle.is_published) === 0;
    const pubBtn = document.getElementById('kbArticlePublishBtn');
    if (pubBtn) pubBtn.style.display = isDraft ? '' : 'none';

    container.innerHTML = `
        <div class="article-content-header">
            ${kbArticleBreadcrumb(currentArticle)}
            <h1 class="article-content-title">${escapeHtml(currentArticle.title)}</h1>
            ${isDraft ? `<div class="kb-draft-note"><span class="kb-draft-badge">${escapeHtml(window.t('knowledge.detail.draft'))}</span> ${escapeHtml(window.t('knowledge.detail.draft_hint'))}</div>` : ''}
            <div id="kbPolicyNote"></div>
            <!-- The four meta lines carry a class each purely so a stylesheet
                 can name them. Nothing targets these on desktop; mobile.css
                 collapses all but "modified" behind a tap (LAYER 17h), and
                 doing that by :nth-child would silently point at the wrong
                 line the moment a fifth is added or the order changes. -->
            <div class="article-content-meta">
                <span class="kb-meta-by">${escapeHtml(window.t('knowledge.detail.by', { name: currentArticle.author_name }))}</span>
                <span class="kb-meta-created">${escapeHtml(window.t('knowledge.detail.created', { date: formatDate(currentArticle.created_datetime), version: currentArticle.version || 1 }))}</span>
                <span class="kb-meta-modified">${escapeHtml(window.t('knowledge.detail.modified', { date: formatDate(currentArticle.modified_datetime) }))}</span>
                <span class="kb-meta-views">${escapeHtml(window.t('knowledge.detail.views', { count: currentArticle.view_count }))}</span>
                ${kbArticleStewardMeta(currentArticle)}
            </div>
            <div class="article-content-tags">
                ${(currentArticle.tags || []).map(tag => `<span class="article-tag">${escapeHtml(tag.name)}</span>`).join('')}
            </div>
        </div>
        <div class="kb-toc-host">
            <div class="kb-article-grid">
                <div class="article-content-body">
                    ${kbSafeBody(currentArticle.body)}
                </div>
            </div>
        </div>
        <div id="kbDocuments" style="margin-top:var(--space-6, 24px);"></div>
        <div id="kbDomains" style="margin-top:var(--space-4, 16px);"></div>
        <div id="kbProjects" style="margin-top:var(--space-4, 16px);"></div>
        <div id="kbDiagrams" style="margin-top:var(--space-4, 16px);"></div>
        <div id="kbFeedback" class="kb-feedback"></div>
        <div id="kbTickets" class="kb-tickets"></div>
    `;
    kbShowPolicyNote(currentArticle.id);   // Policies-Design: say so when people accept this article in LMS

    // Apply syntax highlighting to any code blocks
    if (typeof Prism !== 'undefined') {
        Prism.highlightAll();
    }
    kbHighlightArticle();   // GH #477: the search words, highlighted, with a way to turn it off
    kbRefreshPinItem();     // GH #480: Pin or Unpin in the More menu
    kbLoadFeedback();       // GH #468: Was this helpful? and the feedback for analysts
    kbLoadTickets();        // GH #467: the tickets that used it

    // Attached documents (discussion #76) — the manuals, procedures and PDFs the
    // feature request asked for. Mounted rather than re-pointed because this
    // container is rebuilt for every article; see the note in documents.js.
    //
    // ⚠️ canEdit: false — READING an article is not EDITING it. The panel used
    // to bring its drop zone, its "add a link" row and its "find an existing
    // document" box onto the page you land on just to read something, which put
    // three pieces of editing furniture under every article for everybody. It is
    // most obvious on a phone, where they take most of a screen, but the
    // reasoning is not about screen size: everything else that changes an
    // article is behind Edit, and this was the one exception. The list itself
    // stays - the attachments are part of the article and you are here to read
    // it. Adding and removing moved to the editor.
    if (window.FreeITSMDocuments) {
        FreeITSMDocuments.mount(document.getElementById('kbDocuments'), {
            parentType: 'knowledge_article',
            parentId:   currentArticle.id,
            apiBase:    '../api/documents/',
            canEdit:    false,
            showHeading: true,     // nothing else on this page names the section
            helpCentreHelpUrl: kbHelpCentreHelpUrl()
        });
    }

    // The domains this article is a runbook for (3.0.0). Listed here, linked in
    // the editor - the documents rule above: reading is not editing. Nothing at
    // all when none are linked.
    if (window.KB_SHOW_DOMAINS && window.DomainLinks) {
        DomainLinks.mount(document.getElementById('kbDomains'), {
            kind: 'article', id: currentArticle.id, base: window.KB_BASE, editable: false, hideEmpty: true
        });
    }
    // Projects (3.2.0) this article is part of - listed when reading, linked in the editor.
    if (window.KB_SHOW_PROJECTS && window.ProjectLinks) {
        ProjectLinks.mount(document.getElementById('kbProjects'), { kind: 'article', id: currentArticle.id, base: window.KB_BASE, editable: false, hideEmpty: true });
    }
    // GH #433: the network diagrams that use this article - linked from the diagram's side.
    if (window.KB_SHOW_DIAGRAMS) kbMountDiagrams(document.getElementById('kbDiagrams'), currentArticle.id);
    kbInitArticlePictures(container.querySelector('.article-content-body'));
    kbBuildToc(container);
    kbHighlightSidebarFolder(currentArticle.folder_id);
}

/**
 * GH #478: where the article is filed, above its title - "All articles › A › B". Each part
 * opens that folder. Only the folders this analyst may see are known (kbFolders), so an
 * article in a folder they cannot see shows the start alone rather than a name they may
 * not have.
 */
function kbArticleBreadcrumb(article) {
    const crumb = (id, name) => `<a href="#" onclick="event.preventDefault(); selectFolder('${id}', true)">${escapeHtml(name)}</a>`;
    const parts = [crumb('', window.t('knowledge.folders.root'))];
    if (article.folder_id !== null && article.folder_id !== undefined) {
        folderPath(article.folder_id).forEach(f => parts.push(crumb(f.id, f.name)));
    }
    return `<nav class="kb-article-crumbs" aria-label="${escapeHtml(window.t('knowledge.detail.crumbs_label'))}">`
        + parts.join('<span class="kb-crumb-sep" aria-hidden="true">›</span>') + '</nav>';
}

/**
 * GH #478: who looks after the article, when it is due for review and who can read it -
 * set in the editor and, until now, never shown to the person reading it. The review
 * state comes from the server (includes/knowledge/review_state.php) so it matches the
 * Review page; the date has no time of day, so it is shown as it is stored.
 */
function kbArticleStewardMeta(article) {
    let html = '';
    if (article.owner_name) {
        html += `<span class="kb-meta-owner">${escapeHtml(window.t('knowledge.detail.owner', { name: article.owner_name }))}</span>`;
    }
    if (article.next_review_date) {
        const date = fmtNaiveDate(article.next_review_date);
        const state = article.review_state === 'overdue' ? 'overdue' : article.review_state === 'soon' ? 'soon' : '';
        html += `<span class="kb-meta-review${state ? ' is-' + state : ''}">${escapeHtml(window.t(
            state === 'overdue' ? 'knowledge.detail.review_overdue' : 'knowledge.detail.review_due', { date }))}</span>`;
    }
    const audience = ['internal', 'customer', 'public'].includes(article.audience) ? article.audience : 'internal';
    html += `<span class="kb-meta-audience">${escapeHtml(window.t('knowledge.detail.audience', {
        audience: window.t('knowledge.detail.audience_' + audience) }))}</span>`;
    return html;
}

/**
 * GH #478: the sidebar names the folder the open article is filed in, not wherever you
 * came from. Only the highlight moves - activeFolder stays, so Back still returns to the
 * list you left - and the next list repaint puts it back (renderFolderTree).
 */
function kbHighlightSidebarFolder(folderId) {
    const want = folderId === null || folderId === undefined ? '' : String(folderId);
    document.querySelectorAll('#kbFolderTree .kb-folder').forEach(row => {
        row.classList.toggle('active', row.dataset.folder === want);
    });
}

/**
 * GH #478: a table of contents from the article's H2 and H3 headings, when there are at
 * least three. Beside the text, and staying in view, when the article is wide enough
 * for both; a folded "Contents" block above the text when it is not - one rule, a
 * container query on .kb-toc-host, so a narrow window on a desktop gets it too.
 *
 * A personal choice: Knowledge -> Settings -> Left panel -> Table of contents
 * (knowledge_article_toc, on unless switched off), read into KB_SHOW_TOC by the page.
 *
 * TRAP: the header above the article is sticky, so a heading scrolled "to the top" would
 * sit under it. --kb-head-h carries the header's height into scroll-margin-top and the
 * column's sticky top.
 */
function kbBuildToc(container) {
    if (container._kbTocObserver) { container._kbTocObserver.disconnect(); container._kbTocObserver = null; }
    const host = container.querySelector('.kb-toc-host');
    const body = container.querySelector('.article-content-body');
    if (!host || !body || window.KB_SHOW_TOC === false) return;
    const heads = Array.from(body.querySelectorAll('h2, h3')).filter(h => h.textContent.trim() !== '');
    if (heads.length < 3) return;

    const header = container.querySelector('.article-content-header');
    const setHead = () => container.style.setProperty('--kb-head-h', ((header ? header.offsetHeight : 0) + 12) + 'px');
    setHead();
    // TRAP: the article is drawn while its view is still hidden, so the header measures 0
    // here - the list then stuck BEHIND the sticky header. Watch the header instead: it
    // reports its real height once shown, and again whenever it wraps differently.
    if (header && window.ResizeObserver) {
        container._kbTocObserver = new ResizeObserver(setHead);
        container._kbTocObserver.observe(header);
    }

    const label = window.t('knowledge.toc.title');
    const list = () => '<ol class="kb-toc-list">' + heads.map((h, i) =>
        `<li class="kb-toc-${h.tagName.toLowerCase()}"><a href="#" data-toc="${i}">${escapeHtml(h.textContent.trim())}</a></li>`).join('') + '</ol>';
    host.insertAdjacentHTML('afterbegin',
        `<details class="kb-toc-top"><summary>${escapeHtml(label)}</summary>${list()}</details>`);
    host.querySelector('.kb-article-grid').insertAdjacentHTML('beforeend',
        `<nav class="kb-toc-side" aria-label="${escapeHtml(label)}"><div class="kb-toc-heading">${escapeHtml(label)}</div>${list()}</nav>`);
    host.classList.add('has-toc');

    host.addEventListener('click', e => {
        const link = e.target.closest('a[data-toc]');
        if (!link) return;
        e.preventDefault();
        const h = heads[Number(link.dataset.toc)];
        if (!h) return;
        setHead();   // the header can wrap differently since the page was drawn
        h.scrollIntoView({ block: 'start' });
        // The heading takes the focus, so a keyboard or screen reader user is where the eye is.
        if (!h.hasAttribute('tabindex')) h.setAttribute('tabindex', '-1');
        h.focus({ preventScroll: true });
    });
}

/**
 * GH #474: a picture in an article opens enlarged in the shared Files viewer. The code is in
 * assets/js/article-pictures.js, shared with the portal's Help Centre - see the TRAP there.
 */
function kbInitArticlePictures(body) {
    if (window.ArticlePictures) window.ArticlePictures.init(body, n => window.t('knowledge.detail.picture', { n: n }));
}

/**
 * GH #433: "Network diagrams" under an article - the current diagrams that list it as related
 * or have a node or shape linked to it. Nothing at all when there are none. The server answers
 * only for someone with the Network Mapper module who may read the article.
 */
async function kbMountDiagrams(host, articleId) {
    if (!host) return;
    host.innerHTML = '';
    host.hidden = true;
    try {
        const r = await fetch('../api/network-mapper/articles.php?article_id=' + encodeURIComponent(articleId), { credentials: 'same-origin' });
        const d = await r.json();
        const rows = (d && d.success && d.diagrams) || [];
        if (!rows.length || !currentArticle || currentArticle.id !== articleId) return;
        const how = x => window.t(x.how === 'related' ? 'knowledge.diagrams.related' : 'knowledge.diagrams.item');
        host.innerHTML = '<div class="pl-card"><div class="pl-head"><span class="pl-title">' + escapeHtml(window.t('knowledge.diagrams.title'))
            + ' <span class="pl-count">' + rows.length + '</span></span></div><div class="pl-body"><ul class="pl-list">'
            + rows.map(x => '<li class="pl-row"><a class="pl-main" href="../network-mapper/diagram.php?id=' + encodeURIComponent(x.id) + '">'
                + '<span class="pl-dot" style="background:var(--nm-accent, #06b6d4)"></span>'
                + '<span class="pl-text"><span class="pl-name">' + escapeHtml(x.title) + '</span>'
                + '<span class="pl-sub">' + (x.version_label ? escapeHtml(x.version_label) + ' &middot; ' : '') + escapeHtml(how(x)) + '</span></span></a></li>').join('')
            + '</ul></div></div>';
        host.hidden = false;
    } catch (e) {
        // not shown - the article reads the same without it
    }
}

// Open create article view
function openCreateArticle() {
    currentArticle = null;
    selectedTags = [];
    document.getElementById('editArticleId').value = '';
    document.getElementById('articleTitle').value = '';
    document.getElementById('editorTitle').textContent = window.t('knowledge.editor.new_title');
    renderSelectedTags();

    // Clear owner and review date
    const ownerSelect = document.getElementById('articleOwner');
    if (ownerSelect) ownerSelect.value = '';
    const reviewDateInput = document.getElementById('articleReviewDate');
    if (reviewDateInput) reviewDateInput.value = '';
    // A new article starts internal + shared: never public until someone says so.
    resetVisibilityFields();

    if (articleEditor) {
        articleEditor.setContent('');
    }

    mountEditorDocuments();      // new article: says "save it first"
    document.getElementById('btnSaveAsVersion').style.display = 'none';
    showView('editor');
    applyEditorPopoutFromPref();
}

// Edit current article
function editCurrentArticle() {
    if (!currentArticle) return;

    document.getElementById('editArticleId').value = currentArticle.id;
    document.getElementById('articleTitle').value = currentArticle.title;
    document.getElementById('editorTitle').textContent = window.t('knowledge.editor.edit_title');

    selectedTags = (currentArticle.tags || []).map(t => t.name);
    renderSelectedTags();

    // Set visibility from the stored article. Fall back to the safe end if the
    // read endpoint hasn't been taught these fields yet.
    //
    // ⚠️ audienceToControls(), NOT a direct assignment to the dropdown. The
    // dropdown has only TWO options now, so `select.value = 'public'` silently
    // matches nothing and the browser clears the control — the editor would open
    // showing "Analysts only" on an article visible to the whole internet, and
    // saving would then quietly narrow it.
    audienceToControls(currentArticle.audience);
    kbClassToControls(currentArticle.classification_id);   // GH #640
    const companySelect = document.getElementById('articleCompany');
    if (companySelect) companySelect.value = currentArticle.tenant_id || '';
    const folderSelect = document.getElementById('articleFolder');
    if (folderSelect) folderSelect.value = currentArticle.folder_id ? String(currentArticle.folder_id) : '';

    // Set owner and review date
    const ownerSelect = document.getElementById('articleOwner');
    if (ownerSelect) ownerSelect.value = currentArticle.owner_id || '';
    const reviewDateInput = document.getElementById('articleReviewDate');
    if (reviewDateInput) {
        // Format date as YYYY-MM-DD for input[type=date]
        if (currentArticle.next_review_date) {
            const date = new Date(currentArticle.next_review_date);
            reviewDateInput.value = date.toISOString().split('T')[0];
        } else {
            reviewDateInput.value = '';
        }
    }

    if (articleEditor) {
        articleEditor.setContent(currentArticle.body || '');
    }

    document.getElementById('btnSaveAsVersion').style.display = '';
    mountEditorDocuments();      // existing article: the full panel
    showView('editor');
    // Restore the user's last popout preference on every entry to the editor.
    applyEditorPopoutFromPref();
}

// Per-analyst editor popout state — same localStorage pattern the tickets
// inbox uses for its full-screen toggle. The CSS does all the layout; this
// just flips a class on .knowledge-container.
function toggleEditorPopout() {
    const container = document.querySelector('.knowledge-container');
    if (!container) return;
    const on = container.classList.toggle('editor-popout');
    try { localStorage.setItem('knowledge_editor_popout', on ? '1' : '0'); } catch (e) {}
}

/** Restores the editor pop-out layout from the value saved in localStorage. */
function applyEditorPopoutFromPref() {
    const container = document.querySelector('.knowledge-container');
    if (!container) return;
    let prefersPopout = false;
    try { prefersPopout = localStorage.getItem('knowledge_editor_popout') === '1'; } catch (e) {}
    container.classList.toggle('editor-popout', prefersPopout);
}

// ── Policies (Policies-Design): an article people are asked to read and accept in LMS ──
let kbArticlePolicies = { articleId: 0, list: [], canManage: false };

/**
 * Is the open article a policy? Asks api/lms/policy.php and, when it is, says so under the title
 * - with a link to who has accepted for LMS managers. Remembered for the new-version question.
 */
async function kbShowPolicyNote(articleId) {
    kbArticlePolicies = { articleId, list: [], canManage: false };
    const el = document.getElementById('kbPolicyNote');
    try {
        const d = await (await fetch('../api/lms/policy.php?article_id=' + encodeURIComponent(articleId))).json();
        if (!d.success || !d.policies || !d.policies.length || !el || currentArticle.id != articleId) return;
        kbArticlePolicies = { articleId, list: d.policies, canManage: !!d.can_manage };
        const links = d.policies.map(p => d.can_manage
            ? `<a href="../lms/policy.php?course_id=${Number(p.id)}">${escapeHtml(p.title)}</a>` : escapeHtml(p.title)).join(', ');
        el.innerHTML = `<div class="kb-draft-note"><span class="kb-draft-badge kb-policy-badge">${escapeHtml(window.t('knowledge.policy.badge'))}</span> `
            + `${escapeHtml(window.t('knowledge.policy.note'))} ${links}</div>`;
    } catch (e) { /* no LMS, or no policies table yet: not a policy */ }
}

/**
 * After a new version of a POLICY article is saved: a minor change (everyone's acceptance stands -
 * the safe default, so closing the question changes nothing) or must everyone accept again?
 * Only an LMS manager or the article's owner may ask everyone again; anyone else is told where.
 */
async function kbPolicyVersionQuestion(policies, newVersion) {
    for (const p of policies) {
        const again = await showConfirm({
            title: window.t('knowledge.policy.version_title'),
            message: window.t('knowledge.policy.version_message', { title: p.title, version: newVersion }),
            okLabel: window.t('knowledge.policy.version_again'),
            cancelLabel: window.t('knowledge.policy.version_minor'),
            okClass: 'primary',
        });
        if (!again) continue;
        if (!p.may_require_again) { showToast(window.t('knowledge.policy.version_not_allowed'), 'warning'); continue; }
        try {
            const r = await fetch('../api/lms/policy.php', { method: 'POST', headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'require_again', course_id: p.id, days: 14 }) });
            const d = await r.json();
            if (!d.success) throw new Error(d.error);
            showToast(window.t('knowledge.policy.version_done', { n: d.people_reset }), 'success');
        } catch (e) {
            showToast(e.message || window.t('knowledge.policy.version_failed'), 'error');
        }
    }
}

// Save as new version
async function saveAsNewVersion() {
    const currentVersion = currentArticle.version || 1;
    // Asked about after the save, so remembered now - the article view is left behind on success.
    const policies = kbArticlePolicies.articleId == currentArticle.id ? kbArticlePolicies.list.slice() : [];
    const confirmed = await showConfirm({
        title: window.t('knowledge.confirm.version_title'),
        message: window.t('knowledge.confirm.version_message', { old: currentVersion, new: currentVersion + 1 }),
        okLabel: window.t('knowledge.confirm.version_ok'),
        okClass: 'primary'
    });
    if (!confirmed) return;

    const articleId = document.getElementById('editArticleId').value;
    const title = document.getElementById('articleTitle').value.trim();
    const body = articleEditor ? articleEditor.getContent() : '';
    const ownerSelect = document.getElementById('articleOwner');
    const ownerId = ownerSelect ? ownerSelect.value : null;
    const reviewDateInput = document.getElementById('articleReviewDate');
    const nextReviewDate = reviewDateInput ? reviewDateInput.value : null;

    if (!title) {
        showToast(window.t('knowledge.toast.need_title_save'), 'warning');
        return;
    }

    try {
        const response = await fetch(API_BASE + 'knowledge_save.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(Object.assign({
                id: articleId,
                title: title,
                body: body,
                tags: selectedTags,
                owner_id: ownerId || null,
                next_review_date: nextReviewDate || null,
                save_as_version: true
            }, visibilityPayload()))
        });

        const data = await response.json();

        if (data.success) {
            showToast(window.t('knowledge.toast.saved_version', { version: currentVersion + 1 }), 'success');
            loadTags();
            loadArticles();
            showView('list');
            if (policies.length) kbPolicyVersionQuestion(policies, currentVersion + 1);
        } else {
            showToast(data.error || window.t('knowledge.toast.save_version_failed'), 'error');
        }
    } catch (error) {
        console.error('Error:', error);
        showToast(window.t('knowledge.toast.save_version_failed'), 'error');
    }
}

// Save article
async function saveArticle() {
    const articleId = document.getElementById('editArticleId').value;
    const title = document.getElementById('articleTitle').value.trim();
    const body = articleEditor ? articleEditor.getContent() : '';

    // Get owner and review date
    const ownerSelect = document.getElementById('articleOwner');
    const ownerId = ownerSelect ? ownerSelect.value : null;
    const reviewDateInput = document.getElementById('articleReviewDate');
    const nextReviewDate = reviewDateInput ? reviewDateInput.value : null;

    if (!title) {
        showToast(window.t('knowledge.toast.need_title'), 'error');
        return;
    }

    try {
        const response = await fetch(API_BASE + 'knowledge_save.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(Object.assign({
                id: articleId || null,
                title: title,
                body: body,
                tags: selectedTags,
                owner_id: ownerId || null,
                next_review_date: nextReviewDate || null
            }, visibilityPayload()))
        });

        const data = await response.json();

        if (data.success) {
            showToast(window.t(articleId ? 'knowledge.toast.article_updated' : 'knowledge.toast.article_created'), 'success');
            loadTags(); // Refresh tags in case new ones were added
            loadArticles();
            showView('list');
        } else {
            showToast(window.t('knowledge.toast.error_saving', { message: data.error }), 'error');
        }
    } catch (error) {
        console.error('Error:', error);
        showToast(window.t('knowledge.toast.save_failed'), 'error');
    }
}

// Delete current article
async function deleteCurrentArticle() {
    if (!currentArticle) return;
    return deleteArticle(currentArticle.id);
}

// Capture the target before confirmation, whether opened or right-clicked.
async function deleteArticle(id) {
    if (!(await showConfirm({ title: window.t('knowledge.confirm.delete_title'), message: window.t('knowledge.confirm.delete_message'), okLabel: window.t('knowledge.confirm.delete_ok'), okClass: 'danger' }))) return;

    try {
        const response = await fetch(API_BASE + 'knowledge_delete.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ id: id })
        });

        const data = await response.json();

        if (data.success) {
            showToast(window.t('knowledge.toast.archived'), 'success');
            kbSelected.delete(id);
            if (kbAnchorId === id) kbAnchorId = null;
            if (kbFocusId === id) kbFocusId = null;
            kbRenderSelection();
            loadTags();
            loadFolders();
            loadArticles(document.getElementById('articleSearch').value, activeTagFilters);
            showView('list');
        } else {
            showToast(window.t('knowledge.toast.error_archiving', { message: data.error }), 'error');
        }
    } catch (error) {
        console.error('Error:', error);
        showToast(window.t('knowledge.toast.archive_failed'), 'error');
    }
}

// Recycle Bin functions
async function toggleRecycleBin() {
    const toggle = document.getElementById('recycleBinToggle');
    const header = document.getElementById('articleListHeader');

    if (isRecycleBinView) {
        // Exit recycle bin
        isRecycleBinView = false;
        toggle.classList.remove('active');
        header.textContent = window.t('knowledge.list.heading');
        loadArticles();
        showView('list');
    } else {
        // Enter recycle bin
        isRecycleBinView = true;
        toggle.classList.add('active');
        header.textContent = window.t('knowledge.list.recycle_bin');
        showView('list');
        await loadRecycleBin();
    }
}

/**
 * Lists the archived articles in the main pane with their retention notice and View, Restore and
 * Delete forever buttons.
 */
async function loadRecycleBin() {
    const articleList = document.getElementById('articleList');
    const articleCount = document.getElementById('articleCount');
    articleList.innerHTML = '<div class="loading"><div class="spinner"></div></div>';

    try {
        const response = await fetch(API_BASE + 'knowledge_archive.php?action=list');
        const data = await response.json();

        if (!data.success) {
            articleList.innerHTML = '<div class="empty-state">' + escapeHtml(window.t('knowledge.recycle.error_loading')) + '</div>';
            return;
        }

        const items = data.articles || [];
        const retentionDays = data.retention_days || 0;
        articleCount.textContent = window.t('knowledge.list.archived', { count: items.length });

        if (items.length === 0) {
            articleList.innerHTML = '<div class="empty-state">' + escapeHtml(window.t('knowledge.recycle.empty')) + '</div>';
            return;
        }

        let html = '';
        if (retentionDays > 0) {
            html += `<div class="recycle-bin-notice">${escapeHtml(window.t('knowledge.recycle.notice_days', { days: retentionDays }))}</div>`;
        } else {
            html += `<div class="recycle-bin-notice">${escapeHtml(window.t('knowledge.recycle.notice_forever'))}</div>`;
        }

        items.forEach(item => {
            const archivedDate = item.archived_datetime ? formatDate(item.archived_datetime) : window.t('knowledge.recycle.unknown');
            const archivedBy = item.archived_by_name || window.t('knowledge.recycle.unknown');
            html += `
                <div class="article-card recycle-bin-card">
                    <div class="article-card-title recycle-bin-title">
                        <span>${escapeHtml(item.title)}</span>
                        ${(item.tags || []).map(tag => `<span class="article-tag">${escapeHtml(tag.name)}</span>`).join('')}
                    </div>
                    <div class="article-card-meta">
                        ${escapeHtml(window.t('knowledge.recycle.archived_by', { author: item.author_name, date: archivedDate, by: archivedBy }))}
                    </div>
                    <div class="recycle-bin-actions">
                        <button class="btn btn-secondary btn-sm" onclick="viewArchivedArticle(${item.id})">${escapeHtml(window.t('knowledge.recycle.view'))}</button>
                        <button class="btn btn-primary btn-sm" onclick="restoreArticle(${item.id})">${escapeHtml(window.t('knowledge.recycle.restore'))}</button>
                        <button class="btn btn-danger btn-sm" onclick="hardDeleteArticle(${item.id}, ${jsArg(item.title)})">${escapeHtml(window.t('knowledge.recycle.delete_forever'))}</button>
                    </div>
                </div>
            `;
        });

        articleList.innerHTML = html;
    } catch (error) {
        console.error('Error loading recycle bin:', error);
        articleList.innerHTML = '<div class="empty-state">' + escapeHtml(window.t('knowledge.recycle.failed_load')) + '</div>';
    }
}

/** Restores an archived article and refreshes the tags and the recycle bin. */
async function restoreArticle(id) {
    try {
        const response = await fetch(API_BASE + 'knowledge_archive.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'restore', id: id })
        });
        const data = await response.json();

        if (data.success) {
            showToast(window.t('knowledge.toast.restored'), 'success');
            loadTags();
            await loadFolders();
            await loadRecycleBin();
        } else {
            showToast(window.t('knowledge.toast.error_restoring', { message: data.error }), 'error');
        }
    } catch (error) {
        console.error('Error:', error);
        showToast(window.t('knowledge.toast.restore_failed'), 'error');
    }
}

/** Asks for confirmation, then permanently deletes an archived article and refreshes the tags and the recycle bin. */
async function hardDeleteArticle(id, title) {
    if (!(await showConfirm({ title: window.t('knowledge.confirm.delete_title'), message: window.t('knowledge.confirm.hard_delete_message', { title: title }), okLabel: window.t('knowledge.confirm.delete_ok'), okClass: 'danger' }))) return;

    try {
        const response = await fetch(API_BASE + 'knowledge_archive.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'hard_delete', id: id })
        });
        const data = await response.json();

        if (data.success) {
            showToast(window.t('knowledge.toast.deleted_forever'), 'success');
            loadTags();
            await loadRecycleBin();
        } else {
            showToast(window.t('knowledge.toast.error_deleting', { message: data.error }), 'error');
        }
    } catch (error) {
        console.error('Error:', error);
        showToast(window.t('knowledge.toast.delete_failed'), 'error');
    }
}

/** Shows an archived article read-only in a dialog. */
async function viewArchivedArticle(id) {
    try {
        const response = await fetch(`${API_BASE}knowledge_article.php?id=${id}&include_archived=1`);
        const data = await response.json();

        if (data.success) {
            const article = data.article;
            document.getElementById('archivedArticleTitle').textContent = article.title;
            document.getElementById('archivedArticleMeta').innerHTML =
                escapeHtml(window.t('knowledge.recycle.meta', { author: article.author_name, created: formatDate(article.created_datetime), modified: formatDate(article.modified_datetime) })) +
                (article.tags && article.tags.length ? '<div style="margin-top: var(--space-2, 8px);">' + article.tags.map(t => `<span class="article-tag">${escapeHtml(t.name)}</span>`).join(' ') + '</div>' : '');
            document.getElementById('archivedArticleBody').innerHTML = kbSafeBody(article.body);
            document.getElementById('archivedArticleModal').classList.add('active');

            if (typeof Prism !== 'undefined') {
                Prism.highlightAll();
            }
        } else {
            showToast(window.t('knowledge.toast.error_loading', { message: data.error }), 'error');
        }
    } catch (error) {
        console.error('Error:', error);
        showToast(window.t('knowledge.toast.load_failed'), 'error');
    }
}

/** Closes the archived article dialog. */
function closeArchivedArticleModal() {
    document.getElementById('archivedArticleModal').classList.remove('active');
}


// Cancel edit
function cancelEdit() {
    if (currentArticle) {
        showView('detail');
    } else {
        showView('list');
    }
}

/**
 * Back to list - shows the list that is already in the page behind the article.
 *
 * It used to be a plain link to ./ (May 2026), so the address bar would stop
 * naming the article. That reloaded the whole module on every press - the page,
 * ~25 scripts including TinyMCE, then folders, articles and tags - which is the
 * "couple of seconds" the folder list and tag filters took to come back, and it
 * dropped your folder, search and tag filters too. syncArticleUrl() keeps the
 * address bar right now, so the reload bought nothing.
 *
 * TRAP: it is still an <a href="./">, so Ctrl/Cmd/Shift-click opens the list in
 * a new tab (middle-click never fires click). Only a plain click stays in-page.
 *
 * TRAP: refetch only when the list behind is not the list. An article opened
 * from the recycle bin leaves the BIN's rows behind it (showView() switches the
 * bin off and flags it), and a link that opened before the first list arrived
 * leaves nothing.
 */
let kbListNeedsReload = false;
function kbBackToList(e) {
    if (e && (e.ctrlKey || e.metaKey || e.shiftKey)) return true;
    if (e) e.preventDefault();
    currentArticle = null;
    showView('list');
    if (kbListNeedsReload || !kbArticlesLoaded) {
        kbListNeedsReload = false;
        loadArticles(document.getElementById('articleSearch').value, activeTagFilters);
    }
    return false;
}

/**
 * Keep the address bar on the article you are actually looking at.
 *
 * Deep links IN already worked (`?article=N`); what was missing was the other
 * direction, so clicking through the list left the URL on the bare module page
 * and there was nothing to copy, bookmark or reload. Same behaviour Assets
 * gained in #1198.
 *
 * Called from showView() rather than from viewArticle(): that is the ONE place
 * every view transition passes through, so the URL cannot drift out of step
 * with the screen via a path somebody forgot to update.
 *
 * replaceState, NOT pushState — on purpose. A list-and-detail screen would
 * otherwise stack a history entry per article clicked, and Back would crawl
 * through them one at a time instead of leaving the module.
 *
 * `?id=` (the accepted alias) and `&edit=1` are dropped as the URL is rewritten,
 * so a link arriving in either form quietly corrects itself to the canonical
 * `?article=N` that includes/entity_links.php produces. `edit=1` is deliberately
 * NOT re-added when the editor opens: the URL names the ARTICLE, not what you
 * happen to be doing to it, and a copied link should not drop a colleague
 * straight into an editor.
 */
function syncArticleUrl(view) {
    if (!window.history || !history.replaceState) return;

    const url = new URL(window.location.href);
    const showsAnArticle = (view === 'detail' || view === 'editor')
                        && currentArticle && currentArticle.id;

    if (showsAnArticle) {
        url.searchParams.set('article', currentArticle.id);
    } else if (view === 'list' || view === 'editor') {
        // 'editor' with no current article is a NEW article — there is no id to
        // name yet, so the URL must not keep pointing at the last one read.
        url.searchParams.delete('article');
    } else {
        return;
    }

    // The folder you are looking at, so a folder can be linked to and reloaded
    // as easily as an article. Only on the list: while an article is open the
    // URL names the ARTICLE, which is the more specific thing and the one
    // somebody means to share.
    if (view === 'list' && activeFolder !== '') {
        url.searchParams.set('folder', activeFolder);
    } else {
        url.searchParams.delete('folder');
    }
    // One-shot params that must never survive into a copied link.
    ['id', 'edit', 'askai'].forEach(function (k) { url.searchParams.delete(k); });

    const qs = url.searchParams.toString();
    const next = url.pathname + (qs ? '?' + qs : '');
    if (next !== window.location.pathname + window.location.search) {
        history.replaceState(null, '', next);
    }
}

// Show/hide views
function showView(view) {
    // Never leave the page behind a full-screen editor that is no longer shown.
    if (view !== 'editor' && kbEditorIsFullScreen()) articleEditor.execCommand('mceFullScreen');
    document.getElementById('articleListView').style.display = view === 'list' ? 'block' : 'none';
    document.getElementById('articleDetailView').style.display = view === 'detail' ? 'block' : 'none';
    // 'flex' (not 'block') so the column layout that holds the sticky-footer
    // action row activates — overrides the inline display: none from PHP.
    document.getElementById('articleEditorView').style.display = view === 'editor' ? 'flex' : 'none';

    // Editor popout is only meaningful for the editor view. Strip the class
    // when navigating elsewhere so the sidebar reappears on the list/detail
    // pages. The localStorage pref is preserved — next edit restores it.
    if (view !== 'editor') {
        const container = document.querySelector('.knowledge-container');
        if (container) container.classList.remove('editor-popout');
    }

    // Reset recycle bin state when navigating away from list
    if (view !== 'list' && isRecycleBinView) {
        isRecycleBinView = false;
        kbListNeedsReload = true;   // the list behind is the bin's rows - see kbBackToList()
        const toggle = document.getElementById('recycleBinToggle');
        const header = document.getElementById('articleListHeader');
        if (toggle) toggle.classList.remove('active');
        if (header) header.textContent = window.t('knowledge.list.heading');
    }

    // GH #478: the article view highlighted the article's folder; the list highlights the list's.
    if (view === 'list') kbHighlightSidebarFolder(activeFolder);
    syncArticleUrl(view);
}

// Tag input functions
function addTag(tagName) {
    tagName = tagName.replace(/,/g, '').trim();
    if (tagName && !selectedTags.includes(tagName)) {
        selectedTags.push(tagName);
        renderSelectedTags();
    }
}

/** Removes a tag from the article being edited. */
function removeTag(tagName) {
    selectedTags = selectedTags.filter(t => t !== tagName);
    renderSelectedTags();
}

/** Draws the tags chosen for the article being edited, each with a remove button. */
function renderSelectedTags() {
    const container = document.getElementById('selectedTags');
    container.innerHTML = selectedTags.map(tag => `
        <span class="selected-tag">
            ${escapeHtml(tag)}
            <span class="remove-tag" onclick="removeTag(${jsArg(tag)})">&times;</span>
        </span>
    `).join('');
}

/**
 * Shows existing tags matching what has been typed, plus an option to create a new tag when there is
 * no exact match.
 */
function showTagSuggestions(query) {
    const container = document.getElementById('tagSuggestions');
    const matchingTags = tags.filter(t =>
        t.name.toLowerCase().includes(query.toLowerCase()) &&
        !selectedTags.includes(t.name)
    );

    let html = matchingTags.map(tag => `
        <div class="tag-suggestion" onclick="addTag(${jsArg(tag.name)}); document.getElementById('tagInput').value = '';">
            ${escapeHtml(tag.name)}
        </div>
    `).join('');

    // Option to create new tag
    const exactMatch = tags.some(t => t.name.toLowerCase() === query.toLowerCase());
    if (!exactMatch && query.length > 0) {
        html += `
            <div class="tag-suggestion new-tag" onclick="addTag(${jsArg(query)}); document.getElementById('tagInput').value = '';">
                ${escapeHtml(window.t('knowledge.editor.create_tag', { name: query }))}
            </div>
        `;
    }

    if (html) {
        container.innerHTML = html;
        container.classList.add('active');
    } else {
        hideSuggestions();
    }
}

/** Hides the tag suggestions list. */
function hideSuggestions() {
    document.getElementById('tagSuggestions').classList.remove('active');
}

// Utility functions
/**
 * A JS string literal that is safe INSIDE a double-quoted HTML attribute.
 *
 * ⚠️ JSON.stringify() ALONE IS NOT ENOUGH, and this is the bug it caused:
 * it returns "Policies", WITH double quotes, and dropping that into
 * `oncontextmenu="fn(event, 1, "Policies")"` ends the attribute at the first
 * quote. The handler is then malformed and the browser silently does nothing —
 * so right-clicking any row appeared to be unimplemented rather than broken.
 *
 * It survived a Chrome harness because that harness called kbContextMenu()
 * DIRECTLY. Calling the function proves the function works; only dispatching a
 * real contextmenu event at a real row proves the WIRING does.
 */
function jsAttr(value) {
    // ⚠️ NOT escapeHtml(). That one is `div.textContent = x; return div.innerHTML`,
    // which escapes < > and & but deliberately NOT quotes — a quote is harmless
    // in TEXT, which is the only thing that idiom is for. In an ATTRIBUTE the
    // surviving quote closes it, which is precisely how the right-click handler
    // came out as
    //     oncontextmenu="kbContextMenu(event, 'folder', 116, "
    // with the rest of the folder's name reinterpreted as stray attributes. The
    // browser reports nothing: the element simply has no usable handler.
    //
    // So escape the quotes explicitly here. The whole file uses escapeHtml() in
    // attribute positions elsewhere; those are safe only because their values
    // cannot contain a quote, which is a property of today's data rather than a
    // guarantee — worth revisiting.
    return String(value === null || value === undefined ? '' : JSON.stringify(String(value)))
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

/**
 * An article body, made safe to put into the page.
 *
 * 🔴 Bodies are stored exactly as sent, and TinyMCE's cleaning only happens in
 * the editor - so a body posted straight to knowledge_save.php, or through the
 * REST API, reached innerHTML untouched, and an <img onerror> in it ran in the
 * session of every analyst who opened the article, administrators included.
 * Reported privately, October 2026. safeHtmlFragment() is the same cleaner the
 * inbox and the portal Help Centre use; allowEmbeds keeps a Media-button video
 * as a sandboxed https iframe. Fails CLOSED: without the cleaner, the body is
 * shown as text, never raw.
 */
function kbSafeBody(html) {
    return typeof safeHtmlFragment === 'function'
        ? safeHtmlFragment(html || '', { allowEmbeds: true })
        : escapeHtml(html || '');
}

/**
 * Escapes text for use as HTML content; does not escape quotes, so it is not safe on its own inside an
 * attribute (use jsAttr there).
 */
function escapeHtml(text) {
    if (!text) return '';
    const div = document.createElement('div');
    div.textContent = text;
    return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
}

// ── GH #479: the "⋯" menu above an article (Move, History, Permissions, Archive) ──

/** Opens or closes the "⋯" menu; the first item takes the focus when it opens. */
function kbToggleMoreMenu() {
    const menu = document.getElementById('kbMoreMenu');
    if (!menu) return;
    if (menu.classList.contains('active')) { kbCloseMoreMenu(); return; }
    closeShareDropdown();
    menu.classList.add('active');
    document.getElementById('kbMoreBtn').setAttribute('aria-expanded', 'true');
    const first = Array.from(menu.querySelectorAll('[role="menuitem"]')).find(a => a.style.display !== 'none');
    if (first) first.focus();
    setTimeout(() => document.addEventListener('click', kbMoreMenuOutside), 0);
    document.addEventListener('keydown', kbMoreMenuKeys, true);
}

/** Closes the menu; returnFocus puts the focus back on the "⋯" button (Esc). */
function kbCloseMoreMenu(returnFocus) {
    const menu = document.getElementById('kbMoreMenu');
    if (!menu) return;
    menu.classList.remove('active');
    const btn = document.getElementById('kbMoreBtn');
    if (btn) { btn.setAttribute('aria-expanded', 'false'); if (returnFocus) btn.focus(); }
    document.removeEventListener('click', kbMoreMenuOutside);
    document.removeEventListener('keydown', kbMoreMenuKeys, true);
}

function kbMoreMenuOutside(e) {
    const box = document.querySelector('.kb-more-dropdown');
    if (box && !box.contains(e.target)) kbCloseMoreMenu();
}

/** Esc closes the menu (and nothing behind it); Up / Down move between the items. */
function kbMoreMenuKeys(e) {
    const items = Array.from(document.querySelectorAll('#kbMoreMenu [role="menuitem"]')).filter(a => a.style.display !== 'none');
    if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); kbCloseMoreMenu(true); return; }
    if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') return;
    e.preventDefault();
    const at = items.indexOf(document.activeElement);
    const next = e.key === 'ArrowDown' ? (at + 1) % items.length : (at - 1 + items.length) % items.length;
    if (items[next]) items[next].focus();
}

/** Runs a menu item's action once the menu has closed. */
function kbMoreAction(fn) {
    kbCloseMoreMenu();
    if (typeof fn === 'function') fn();
}

// Share dropdown functions
function toggleShareDropdown() {
    const menu = document.getElementById('shareDropdownMenu');
    menu.classList.toggle('active');

    // Close when clicking outside
    if (menu.classList.contains('active')) {
        setTimeout(() => {
            document.addEventListener('click', closeShareDropdownOnClickOutside);
        }, 0);
    }
}

/** Closes the share menu when a click lands outside it. */
function closeShareDropdownOnClickOutside(e) {
    const dropdown = document.querySelector('.share-dropdown');
    if (!dropdown.contains(e.target)) {
        document.getElementById('shareDropdownMenu').classList.remove('active');
        document.removeEventListener('click', closeShareDropdownOnClickOutside);
    }
}

/** Closes the share menu and removes its outside-click listener. */
function closeShareDropdown() {
    document.getElementById('shareDropdownMenu').classList.remove('active');
    document.removeEventListener('click', closeShareDropdownOnClickOutside);
}

// Share article link - copy to clipboard
function shareArticleLink() {
    closeShareDropdown();

    if (!currentArticle) return;

    const url = `${window.location.origin}${window.location.pathname}?article=${currentArticle.id}`;

    // ⚠️ copyToClipboard(), not navigator.clipboard directly — see clipboard.js.
    // The old code read `.writeText` off an object that does not exist outside a
    // secure context, which throws before the promise is created, so the
    // `.catch()` fallback never ran. On a phone this was silent: no message, and
    // nothing copied.
    copyToClipboard(url).then(ok => {
        if (ok) {
            showToast(window.t('knowledge.toast.link_copied'), 'success');
            return;
        }
        // Do not claim it worked. Hand over the link instead, selected and ready
        // to copy by hand — the browser refused, the person has not.
        kbPrompt(window.t('knowledge.share.copy_manually'), url);
    });
}


/**
 * Build a searchable PDF of the current article - through the shared PDF writer
 * (assets/js/pdf-writer.js), so Polish, Hindi and every other language prints right
 * and text is measured with the font it is printed in (GH #254).
 */
async function buildArticlePdf() {
    // --- GH #493: System -> Branding's header and footer, on every page ---
    // The same left / centre / right slots and tokens a Network Mapper diagram uses, so
    // there is one place to brand output rather than a second template for Knowledge.
    const PT = 25.4 / 72;                 // one point in mm
    const branding = await kbPdfBranding();
    const tokens = {
        title:    currentArticle.title || '',
        author:   currentArticle.author_name || '',
        version:  window.t('knowledge.share.pdf_version', { n: currentArticle.version || 1 }),
        modified: formatDate(currentArticle.modified_datetime),
    };
    const slotsOf = row => ['left', 'center', 'right'].map(pos => ({ pos, raw: String(branding[row + '_' + pos] || '') }));
    const header = slotsOf('header');
    const footer = slotsOf('footer');
    const LOGO_TOKEN = /\{\{\s*logo\s*\}\}/i;
    // "Page X of Y" on every page. Where a slot names {{page}} / {{pages}}, that slot is
    // where it goes; otherwise it takes the first empty footer slot, right first, or
    // a second line under the right one when all three are in use.
    if (![...header, ...footer].some(s => /\{\{\s*pages?\s*\}\}/i.test(s.raw))) {
        const free = ['right', 'center', 'left'].map(p => footer.find(s => s.pos === p)).find(s => !s.raw.trim());
        const slot = free || footer[2];
        slot.raw = (slot.raw.trim() ? slot.raw + '\n' : '') + '{{pagelabel}}';
    }
    /** A slot's text for one page: tokens filled in, {{logo}} taken out (it is drawn), empty lines dropped. */
    const resolveSlot = (raw, page, pages) => raw
        .replace(/\{\{\s*logo\s*\}\}/gi, '')
        .replace(/\{\{\s*([a-z]+)\s*\}\}/gi, (m, k) => {
            k = k.toLowerCase();
            if (k === 'page') return String(page);
            if (k === 'pages') return String(pages);
            if (k === 'pagelabel') return window.t('knowledge.share.pdf_page_of', { page, pages });
            return Object.prototype.hasOwnProperty.call(tokens, k) ? tokens[k] : m;
        })
        .split('\n').map(s => s.trim()).filter(Boolean).join('\n');

    // The writer fetches only the fonts the text needs, so hand it ALL the text first -
    // the article, and the header and footer as they will print.
    const probe = document.createElement('div');
    probe.innerHTML = kbSafeBody(currentArticle.body);
    const chromeText = [...header, ...footer].map(s => resolveSlot(s.raw, 1, 9)).join(' ');
    const doc = await FitsmPdf.create({ unit: 'mm', format: 'a4', orientation: 'portrait' },
        currentArticle.title + ' ' + probe.textContent + ' ' + (currentArticle.author_name || '') + ' ' + chromeText + ' 0123456789');
    const pageW = doc.internal.pageSize.getWidth();
    const pageH = doc.internal.pageSize.getHeight();
    const margin = 15;
    const contentW = pageW - margin * 2;

    // --- Logo: the organisation's own, where a slot asks for {{logo}}, or none ---
    // TRAP: never a hard-coded file. This used '../assets/images/CompanyLogo.png' -
    // FreeITSM's own logo - on every organisation's articles (GH #254).
    let logo = null;
    if (window.KB_PDF_LOGO && [...header, ...footer].some(s => LOGO_TOKEN.test(s.raw))) {
        try {
            const img = new Image();
            img.crossOrigin = 'anonymous';
            await new Promise((resolve, reject) => {
                img.onload = resolve;
                img.onerror = reject;
                img.src = window.KB_PDF_LOGO;
            });
            if (img.width && img.height) logo = img;
        } catch (e) { /* continue without logo - no broken-image marker */ }
    }

    // --- Header and footer bands: measured once, drawn on every page at the end ---
    const BAND = { header: { size: 8.5, logoH: 12 }, footer: { size: 8, logoH: 6 } };
    const slotW = contentW / 3 - 2;
    const lineH = size => size * PT * 1.3;
    /** Lays out one slot for one page: its logo (if any) and up to three lines of text. */
    function layoutSlot(slot, band, page, pages) {
        const cfg = BAND[band];
        doc.setFont('helvetica', 'normal');
        doc.setFontSize(cfg.size);
        const hasLogo = !!logo && LOGO_TOKEN.test(slot.raw);
        let lw = 0, lh = 0;
        if (hasLogo) {
            lh = cfg.logoH;
            lw = lh * logo.width / logo.height;
            if (lw > slotW) { lh *= slotW / lw; lw = slotW; }
        }
        const text = resolveSlot(slot.raw, page, pages);
        let lines = text ? text.split('\n').flatMap(t => doc.splitTextToSize(t, slotW)) : [];
        if (lines.length > 3) { lines = lines.slice(0, 3); lines[2] += '…'; }
        const h = lh + (hasLogo && lines.length ? 1.5 : 0) + lines.length * lineH(cfg.size);
        return { hasLogo, lw, lh, lines, h };
    }
    /** Draws a band's three slots from the given top, for one page. */
    function drawBand(slots, band, top, page, pages) {
        const size = BAND[band].size;
        for (const s of slots) {
            const L = layoutSlot(s, band, page, pages);
            const x = s.pos === 'left' ? margin : s.pos === 'center' ? pageW / 2 : pageW - margin;
            let yy = top;
            if (L.hasLogo) {
                const lx = s.pos === 'left' ? x : s.pos === 'center' ? x - L.lw / 2 : x - L.lw;
                doc.addImage(logo, 'PNG', lx, yy, L.lw, L.lh, 'kb-brand-logo');
                yy += L.lh + (L.lines.length ? 1.5 : 0);
            }
            doc.setFont('helvetica', 'normal');
            doc.setFontSize(size);
            doc.setTextColor(110, 110, 110);
            for (const ln of L.lines) {
                yy += lineH(size);
                doc.text(ln, x, yy - lineH(size) * 0.28, { align: s.pos === 'left' ? 'left' : s.pos });
            }
        }
    }
    // Measured with three-digit page numbers, so a long PDF never outgrows its band.
    const TOP = 10, BOTTOM = 10;
    const headerH = Math.max(0, ...header.map(s => layoutSlot(s, 'header', 999, 999).h));
    const footerH = Math.max(0, ...footer.map(s => layoutSlot(s, 'footer', 999, 999).h));
    const headerRule = headerH ? TOP + headerH + 2 : 0;
    const footerRule = footerH ? pageH - BOTTOM - footerH - 2 : 0;
    // The article never enters the bands: every page break below starts at topLimit and
    // stops at bottomLimit - paragraphs, pictures and tables alike.
    const topLimit = headerH ? headerRule + 5 : margin;
    const bottomLimit = footerH ? footerRule - 4 : pageH - margin;
    let y = topLimit;

    // --- Title ---
    // GH #493: a clear gap below the header - the title's capitals sat on the logo's
    // bottom edge, worst with a logo that carries a tagline.
    y = topLimit + (headerH ? 7 : 5);
    doc.setFontSize(18);
    doc.setFont('helvetica', 'bold');
    doc.setTextColor(30, 30, 30);
    const titleLines = doc.splitTextToSize(currentArticle.title, contentW);
    doc.text(titleLines, margin, y);
    y += titleLines.length * 7 + 2;

    // --- Meta line ---
    doc.setFontSize(9);
    doc.setFont('helvetica', 'normal');
    doc.setTextColor(120, 120, 120);
    const meta = window.t('knowledge.detail.by', { name: currentArticle.author_name }) + '  |  ' +
        window.t('knowledge.detail.created', { date: formatDate(currentArticle.created_datetime), version: currentArticle.version || 1 }) + '  |  ' +
        window.t('knowledge.detail.modified', { date: formatDate(currentArticle.modified_datetime) });
    // Wrapped: in a longer language the meta line ran past the margin (GH #254).
    const metaLines = doc.splitTextToSize(meta, contentW);
    doc.text(metaLines, margin, y);
    y += metaLines.length * 4;

    // --- Divider ---
    doc.setDrawColor(200, 200, 200);
    doc.line(margin, y, pageW - margin, y);
    y += 6;

    // --- Body ---
    // GH #423: the body is laid out as RICH TEXT - bold, italic, underline, strikethrough,
    // superscript, subscript, inline code, links and <br> inside a paragraph, nested lists
    // with their own bullets and numbers, block quotes, all six heading levels and pictures.
    // It used to print each block's textContent, which kept the words and lost the rest.
    const temp = document.createElement('div');
    temp.innerHTML = kbSafeBody(currentArticle.body);   // a detached element still fires onerror

    const BASE = 10;                      // body text size, pt
    const TEXT = [50, 50, 50];
    const LINK = [37, 99, 235];

    /** Starts a new PDF page when the next block would run past the bottom margin. */
    function ensureSpace(needed) {
        // y is a BASELINE: the first line on a new page starts a line's height down, so its
        // capitals sit below the header rule rather than against it.
        if (y + needed > bottomLimit) { doc.addPage(); y = topLimit + 4; }
    }

    // Pictures are loaded before anything is drawn, because drawing is synchronous.
    // A picture that cannot be read - another site that does not allow it, a broken
    // file - becomes a short "[Picture: ...]" line rather than vanishing without a word.
    const pictures = new Map();
    await Promise.all(Array.from(temp.querySelectorAll('img')).map(img => new Promise(resolve => {
        const src = img.getAttribute('src') || '';
        if (!src) { pictures.set(img, null); return resolve(); }
        const im = new Image();
        im.crossOrigin = 'anonymous';
        const timer = setTimeout(() => { pictures.set(img, null); resolve(); }, 8000);
        im.onload = () => {
            clearTimeout(timer);
            try {
                // Through a canvas: any format the browser shows becomes a PNG the PDF can hold,
                // and a picture from a site that forbids it throws here instead of later.
                const cv = document.createElement('canvas');
                cv.width = im.naturalWidth; cv.height = im.naturalHeight;
                cv.getContext('2d').drawImage(im, 0, 0);
                pictures.set(img, { data: cv.toDataURL('image/png'), w: im.naturalWidth, h: im.naturalHeight });
            } catch (e) { pictures.set(img, null); }
            resolve();
        };
        im.onerror = () => { clearTimeout(timer); pictures.set(img, null); resolve(); };
        im.src = src;
    })));

    const INLINE = new Set(['a', 'abbr', 'b', 'bdi', 'bdo', 'big', 'br', 'cite', 'code', 'del', 'dfn', 'em', 'font', 'i', 'img', 'ins',
        'kbd', 'label', 'mark', 'q', 's', 'samp', 'small', 'span', 'strike', 'strong', 'sub', 'sup', 'time', 'tt', 'u', 'var']);
    const isInline = n => n.nodeType === 3 || (n.nodeType === 1 && INLINE.has(n.tagName.toLowerCase()));

    /** The style a child element adds to its parent's: tags, and the inline styles the editor writes. */
    function styleFor(el, st) {
        const s = Object.assign({}, st);
        const tag = el.tagName.toLowerCase();
        if (tag === 'b' || tag === 'strong') s.bold = true;
        if (tag === 'i' || tag === 'em' || tag === 'cite' || tag === 'dfn' || tag === 'var') s.italic = true;
        if (tag === 'u' || tag === 'ins') s.underline = true;
        if (tag === 's' || tag === 'del' || tag === 'strike') s.strike = true;
        if (tag === 'sup') { s.sup = true; s.sub = false; }
        if (tag === 'sub') { s.sub = true; s.sup = false; }
        if (tag === 'code' || tag === 'kbd' || tag === 'samp' || tag === 'tt') s.code = true;
        if (tag === 'a' && el.getAttribute('href')) {
            try { s.href = new URL(el.getAttribute('href'), location.href).href; } catch (e) { /* not a link */ }
        }
        const css = el.style;
        if (css) {
            if (/^(bold|[6-9]00)$/.test(css.fontWeight)) s.bold = true;
            if (css.fontStyle === 'italic') s.italic = true;
            const deco = css.textDecoration || css.textDecorationLine || '';
            if (deco.includes('underline')) s.underline = true;
            if (deco.includes('line-through')) s.strike = true;
        }
        return s;
    }

    /** Flattens inline content into runs: { text, st }, { br: true } or { img }. */
    function collectRuns(nodes, st, out) {
        for (const n of nodes) {
            if (n.nodeType === 3) { if (n.textContent) out.push({ text: n.textContent, st }); continue; }
            if (n.nodeType !== 1) continue;
            const tag = n.tagName.toLowerCase();
            if (tag === 'br') { out.push({ br: true }); continue; }
            if (tag === 'img') { out.push({ img: n }); continue; }
            collectRuns(n.childNodes, styleFor(n, st), out);
        }
        return out;
    }

    /** Sets the font, size and colour for a run's style; returns its size in points. */
    function applyStyle(st) {
        let size = st.size || BASE;
        if (st.sup || st.sub) size *= 0.72;
        else if (st.code) size *= 0.9;
        const face = st.bold && st.italic ? 'bolditalic' : st.bold ? 'bold' : st.italic ? 'italic' : 'normal';
        doc.setFont(st.code ? 'courier' : 'helvetica', face);
        doc.setFontSize(size);
        const c = st.href ? LINK : (st.colour || TEXT);
        doc.setTextColor(c[0], c[1], c[2]);
        return size;
    }

    /**
     * Places one picture at the left edge x, at most w wide and never taller than a page,
     * at the size the article gives it (its width attribute, in CSS pixels) or its own.
     */
    function drawPicture(img, x, w) {
        const pic = pictures.get(img);
        if (!pic) {
            const what = img.getAttribute('alt') || (img.getAttribute('src') || '').replace(/^data:.*/, '').split('/').pop() || '';
            flow([{ text: '[' + window.t('knowledge.share.pdf_picture_missing') + (what ? ': ' + what : '') + ']', st: { italic: true, colour: [130, 130, 130] } }], x, w);
            return;
        }
        const attrW = parseFloat(img.getAttribute('width')) || 0;
        const attrH = parseFloat(img.getAttribute('height')) || 0;
        const ratio = pic.h / pic.w;
        let mmW = (attrW || pic.w) * 25.4 / 96;
        let mmH = attrW && attrH ? attrH * 25.4 / 96 : mmW * ratio;
        if (mmW > w) { mmH *= w / mmW; mmW = w; }
        const maxH = bottomLimit - topLimit - 4;
        if (mmH > maxH) { mmW *= maxH / mmH; mmH = maxH; }
        const top = y - 3.5;                               // y is the next baseline; pictures hang from the line's top
        if (top + mmH > bottomLimit) { doc.addPage(); y = topLimit + 3.5; }
        doc.addImage(pic.data, 'PNG', x, y - 3.5, mmW, mmH, 'kbimg-' + pic.data.length + '-' + pic.data.slice(-32));
        y += mmH + 2;
    }

    /**
     * Lays runs out as wrapped lines from x, w wide. opts.marker is drawn left of the first
     * line (a bullet or number); opts.bars are x positions of quote bars drawn beside every line.
     */
    function flow(runs, x, w, opts) {
        opts = opts || {};
        let line = [];          // { text, st, w, size }
        let lineW = 0;
        let first = true;
        let drewAny = false;

        const lineHeight = () => Math.max(BASE, ...line.map(p => p.st.size || BASE)) * 0.5;

        function emit(force) {
            while (line.length && line[line.length - 1].text === ' ') { lineW -= line.pop().w; }
            if (!line.length && !force) return;
            const lh = lineHeight();
            ensureSpace(lh);
            if (first && opts.marker) {
                applyStyle(Object.assign({}, opts.markerStyle || {}));
                doc.text(opts.marker, x - 6, y);
            }
            (opts.bars || []).forEach(bx => {
                doc.setDrawColor(200, 205, 215); doc.setLineWidth(0.8);
                doc.line(bx, y - lh * 0.8, bx, y + lh * 0.25);
                doc.setLineWidth(0.2);
            });
            let px = x;
            for (const p of line) {
                const size = applyStyle(p.st);
                const dy = p.st.sup ? -(p.st.size || BASE) * 0.33 * PT : p.st.sub ? (p.st.size || BASE) * 0.18 * PT : 0;
                if (p.text !== ' ') doc.text(p.text, px, y + dy);
                const c = p.st.href ? LINK : (p.st.colour || TEXT);
                if (p.st.underline || p.st.href) {
                    doc.setDrawColor(c[0], c[1], c[2]); doc.setLineWidth(0.2);
                    doc.line(px, y + dy + 0.7, px + p.w, y + dy + 0.7);
                }
                if (p.st.strike) {
                    doc.setDrawColor(c[0], c[1], c[2]); doc.setLineWidth(0.2);
                    doc.line(px, y + dy - size * PT * 0.3, px + p.w, y + dy - size * PT * 0.3);
                }
                if (p.st.href) doc.link(px, y + dy - size * PT * 0.8, p.w, size * PT, { url: p.st.href });
                px += p.w;
            }
            y += lh;
            line = []; lineW = 0; first = false; drewAny = true;
        }

        for (const r of runs) {
            if (r.br) { emit(true); continue; }
            if (r.img) { emit(false); drawPicture(r.img, x, w); first = false; drewAny = true; continue; }
            // Whitespace collapses to one space, as on screen.
            const parts = r.text.replace(/[\t\r\n ]+/g, ' ').split(/( )/);
            for (const word of parts) {
                if (word === '') continue;
                if (word === ' ') {
                    if (!line.length || line[line.length - 1].text === ' ') continue;
                    applyStyle(r.st);
                    const sw = doc.getTextWidth(' ');
                    line.push({ text: ' ', st: r.st, w: sw }); lineW += sw;
                    continue;
                }
                applyStyle(r.st);
                let ww = doc.getTextWidth(word);
                if (lineW + ww > w && line.length) emit(false);
                if (ww > w) {
                    // A word longer than the line: the writer breaks it between characters.
                    const pieces = doc.splitTextToSize(word, w);
                    pieces.forEach((pc, i) => {
                        applyStyle(r.st);
                        const pw = doc.getTextWidth(pc);
                        line.push({ text: pc, st: r.st, w: pw }); lineW += pw;
                        if (i < pieces.length - 1) emit(false);
                    });
                    continue;
                }
                line.push({ text: word, st: r.st, w: ww }); lineW += ww;
            }
        }
        emit(false);
        // A list item with nothing but a nested list still gets its bullet.
        if (!drewAny && opts.marker) { line = []; emit(true); }
        return drewAny;
    }

    const HEAD = { h1: 16, h2: 14, h3: 12, h4: 11, h5: 10.5, h6: 10 };
    const BULLETS = ['•', '◦', '▪'];

    /** Draws a list; nested lists indent and change bullet, numbers honour <ol start>. */
    function renderList(node, x, w, level, bars) {
        const ordered = node.tagName.toLowerCase() === 'ol';
        let n = ordered ? (parseInt(node.getAttribute('start'), 10) || 1) : 0;
        for (const li of node.children) {
            if (li.tagName.toLowerCase() !== 'li') continue;
            const marker = ordered ? (n++) + '.' : BULLETS[Math.min(level, BULLETS.length - 1)];
            renderBlocks(li.childNodes, x + 8, w - 8, { marker, level: level + 1, bars });
            if (!level) y += 1;
        }
    }

    /**
     * Draws a run of block and inline nodes from x, w wide. Consecutive inline nodes form one
     * paragraph. ctx.marker (a list item's bullet) goes on the first line drawn; ctx.bars are
     * the quote bars of any block quotes it sits in.
     */
    function renderBlocks(nodes, x, w, ctx) {
        ctx = ctx || {};
        let pending = [];
        const takeMarker = () => { const m = ctx.marker; ctx.marker = null; return m; };
        const flush = () => {
            if (!pending.length) return;
            const runs = collectRuns(pending, ctx.style || {}, []);
            pending = [];
            const hasText = runs.some(r => r.br || r.img || (r.text && r.text.trim()));
            if (!hasText) return;
            const m = takeMarker();
            flow(runs, x, w, { marker: m, bars: ctx.bars });
        };

        for (const node of nodes) {
            if (isInline(node)) { pending.push(node); continue; }
            if (node.nodeType !== 1) continue;
            flush();
            const tag = node.tagName.toLowerCase();

            if (HEAD[tag]) {
                y += 3;
                ensureSpace(HEAD[tag] * 0.5 + 3);
                flow(collectRuns(node.childNodes, { bold: true, size: HEAD[tag], colour: [30, 30, 30] }, []), x, w, { marker: takeMarker(), bars: ctx.bars });
                y += 2;
                continue;
            }

            if (tag === 'p') {
                const runs = collectRuns(node.childNodes, ctx.style || {}, []);
                if (!runs.some(r => r.br || r.img || (r.text && r.text.replace(/ /g, ' ').trim()))) {
                    // An empty paragraph (the editor's <p>&nbsp;</p>) is a blank line, as on screen.
                    if (!ctx.marker) y += 4;
                    continue;
                }
                flow(runs, x, w, { marker: takeMarker(), bars: ctx.bars });
                y += 2;
                continue;
            }

            if (tag === 'ul' || tag === 'ol') {
                const m = takeMarker();
                if (m) { flow([], x, w, { marker: m, bars: ctx.bars }); y -= BASE * 0.5; }   // bullet of an item that starts with a list
                renderList(node, x, w, ctx.level || 0, ctx.bars);
                if (!ctx.level) y += 2;   // a nested list adds no gap of its own - its item already does
                continue;
            }

            if (tag === 'blockquote') {
                y += 1;
                renderBlocks(node.childNodes, x + 6, w - 6,
                    { marker: takeMarker(), bars: (ctx.bars || []).concat([x + 1.5]), level: ctx.level, style: Object.assign({}, ctx.style || {}, { colour: [85, 85, 85] }) });
                y += 2;
                continue;
            }

            if (tag === 'pre') {
                const text = node.textContent.replace(/\s+$/, '');
                if (!text) continue;
                doc.setFontSize(9);
                doc.setFont('courier', 'normal');
                doc.setTextColor(80, 80, 80);
                const lines = doc.splitTextToSize(text, w - 6);
                const lineH = 4.5;
                // Each line with its own grey strip, so a page break needs no special case.
                for (let i = 0; i < lines.length; i++) {
                    ensureSpace(lineH + 2);
                    doc.setFillColor(245, 245, 245);
                    doc.rect(x, y - 3, w, lineH + 1, 'F');
                    doc.text(lines[i], x + 3, y);
                    y += lineH;
                }
                y += 3;
                continue;
            }

            if (tag === 'hr') {
                y += 2;
                ensureSpace(4);
                doc.setDrawColor(200, 200, 200);
                doc.setLineWidth(0.2);
                doc.line(x, y, x + w, y);
                y += 4;
                continue;
            }

            // A table is drawn AS A TABLE - columns, a header row, wrapping cells, the header
            // repeated on a new page. It used to be "cell | cell" text lines (GH #254).
            if (tag === 'table') {
                const rows = Array.from(node.querySelectorAll('tr'));
                const cellsOf = row => Array.from(row.querySelectorAll('th, td')).map(c => c.textContent.replace(/\s+/g, ' ').trim());
                const headRow = rows.length && rows[0].querySelector('th') ? rows.shift() : null;
                if (!rows.length && !headRow) continue;
                ensureSpace(12);
                doc.setFont('helvetica', 'normal');
                doc.autoTable({
                    startY: y,
                    head: headRow ? [cellsOf(headRow)] : [],
                    body: rows.map(cellsOf),
                    styles: { fontSize: 9, cellPadding: 1.8, textColor: [50, 50, 50] },
                    headStyles: { fillColor: [240, 242, 245], textColor: [30, 30, 30], fontStyle: 'bold' },
                    alternateRowStyles: { fillColor: [250, 251, 252] },
                    margin: { left: x, right: pageW - x - w, top: topLimit, bottom: pageH - bottomLimit },
                });
                y = doc.lastAutoTable.finalY + 4;
                continue;
            }

            if (tag === 'img') { drawPicture(node, x, w); continue; }

            // Anything else (div, section, figure, dl...) is a box around more blocks.
            renderBlocks(node.childNodes, x, w, ctx);
        }
        flush();
    }

    renderBlocks(temp.childNodes, margin, contentW, {});

    // GH #493: the header and footer go on LAST, page by page, because only now is the
    // number of pages known - so "Page 2 of 3" is right whatever the content did.
    const pages = doc.getNumberOfPages();
    for (let p = 1; p <= pages; p++) {
        doc.setPage(p);
        doc.setDrawColor(200, 200, 200);
        doc.setLineWidth(0.2);
        if (headerH) {
            drawBand(header, 'header', TOP, p, pages);
            doc.line(margin, headerRule, pageW - margin, headerRule);
        }
        if (footerH) {
            doc.line(margin, footerRule, pageW - margin, footerRule);
            drawBand(footer, 'footer', footerRule + 2, p, pages);
        }
    }

    return doc;
}

/**
 * GH #493: System -> Branding's header and footer slots for the article PDF. Fetched once
 * and kept for the page; a failure is not kept, so the next PDF tries again. With nothing
 * to go on the PDF still prints - just without the branded text.
 */
let kbBrandingCache = null;
async function kbPdfBranding() {
    if (kbBrandingCache) return kbBrandingCache;
    try {
        const r = await fetch('../api/system/get_branding.php', { credentials: 'same-origin' });
        const d = await r.json();
        if (d && d.success && d.branding) kbBrandingCache = d.branding;
    } catch (e) { /* below */ }
    return kbBrandingCache || {};
}

// Export article as PDF
async function shareArticlePdf() {
    closeShareDropdown();
    if (!currentArticle) return;

    const doc = await buildArticlePdf();
    await doc.save(`${currentArticle.title.replace(/[^a-z0-9]/gi, '_')}.pdf`);
}

// Open email share modal with both link and PDF options
function shareArticleBoth() {
    closeShareDropdown();

    if (!currentArticle) return;

    // Reset form
    document.getElementById('shareEmailTo').value = '';
    document.getElementById('shareEmailMessage').value = '';
    document.getElementById('shareIncludeLink').checked = true;
    document.getElementById('shareIncludePdf').checked = true;

    // Show modal
    document.getElementById('shareEmailModal').classList.add('active');
}

/** Closes the share-by-email dialog. */
function closeShareEmailModal() {
    document.getElementById('shareEmailModal').classList.remove('active');
}

// Send share email
async function sendShareEmail() {
    const toEmail = document.getElementById('shareEmailTo').value.trim();
    const message = document.getElementById('shareEmailMessage').value.trim();
    const includeLink = document.getElementById('shareIncludeLink').checked;
    const includePdf = document.getElementById('shareIncludePdf').checked;

    if (!toEmail) {
        showToast(window.t('knowledge.toast.need_recipient'), 'error');
        return;
    }

    if (!includeLink && !includePdf) {
        showToast(window.t('knowledge.toast.need_include'), 'error');
        return;
    }

    // Generate PDF if needed
    let pdfBase64 = null;
    if (includePdf) {
        try {
            const doc = await buildArticlePdf();
            const pdfBlob = await doc.output('blob');   // the PDF writer's output is async
            pdfBase64 = await blobToBase64(pdfBlob);
        } catch (error) {
            console.error('Error generating PDF:', error);
            showToast(window.t('knowledge.toast.pdf_error'), 'error');
            return;
        }
    }

    // Build article URL
    const articleUrl = `${window.location.origin}${window.location.pathname}?article=${currentArticle.id}`;

    try {
        const response = await fetch(API_BASE + 'send_share_email.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                to_email: toEmail,
                article_id: currentArticle.id,
                article_title: currentArticle.title,
                article_url: includeLink ? articleUrl : null,
                message: message,
                pdf_data: pdfBase64,
                pdf_filename: includePdf ? `${currentArticle.title.replace(/[^a-z0-9]/gi, '_')}.pdf` : null
            })
        });

        const data = await response.json();

        if (data.success) {
            closeShareEmailModal();
            showToast(window.t('knowledge.toast.email_sent'), 'success');
        } else {
            showToast(window.t('knowledge.toast.error_email', { message: data.error }), 'error');
        }
    } catch (error) {
        console.error('Error:', error);
        showToast(window.t('knowledge.toast.email_failed'), 'error');
    }
}

// Convert blob to base64
function blobToBase64(blob) {
    return new Promise((resolve, reject) => {
        const reader = new FileReader();
        reader.onloadend = () => {
            const base64 = reader.result.split(',')[1];
            resolve(base64);
        };
        reader.onerror = reject;
        reader.readAsDataURL(blob);
    });
}

// Check for article ID in URL on page load (for shared links)
//
// Supports two flavours of deep-link:
//   ?article=N        — opens the article in view mode
//   ?article=N&edit=1 — opens straight into edit mode (used by the
//                       review screen's edit icon so the user doesn't
//                       have to click View → Edit themselves)
(function() {
    const urlParams = new URLSearchParams(window.location.search);
    const articleId = urlParams.get('article') || urlParams.get('id');
    const wantEdit = urlParams.get('edit') === '1';

    // ?folder=N (or 'root') opens straight into that folder, so a folder can be
    // linked to and reloaded exactly as an article can. Applied only when no
    // article is named: an article link is the more specific request, and
    // opening a folder underneath it would just be a flicker on the way past.
    const folderParam = urlParams.get('folder');
    if (!articleId && folderParam !== null && folderParam !== '') {
        activeFolder = (folderParam === 'root' || /^\d+$/.test(folderParam)) ? folderParam : '';
        // No fetch here — the initial loadArticles() has not run yet and will
        // pick this up. Kicking off a second one would race the first, and the
        // loser would overwrite the winner.
    }

    if (!articleId) return;

    // Keep the list out of sight while the article is on its way - otherwise the
    // folder's contents show for a moment and then get swapped for the article.
    // Put back below if the article cannot be opened.
    const listView = document.getElementById('articleListView');
    if (listView) listView.style.display = 'none';

    const checkAndLoad = setInterval(() => {
        // A valid top level can contain only folders. Its empty article array is
        // still a completed load; matching English empty-state text breaks links
        // in translated installs and in the other layouts.
        // The folders too: the article is placed in the tree below, and the tree
        // is not known until they arrive. Settled, not succeeded - a folder list
        // that failed must not stop the article opening.
        if (kbArticlesLoaded && kbFoldersSettled) {
            clearInterval(checkAndLoad);
            Promise.resolve(viewArticle(articleId)).then(() => {
                if (!currentArticle || String(currentArticle.id) !== String(articleId)) { showView('list'); return; }
                kbHomeLinkedArticle();
                if (!wantEdit) return;
                // editCurrentArticle populates TinyMCE — wait until the
                // editor instance is ready so the article body isn't lost.
                const editCheck = setInterval(() => {
                    if (articleEditor) {
                        clearInterval(editCheck);
                        editCurrentArticle();
                    }
                }, 100);
                setTimeout(() => clearInterval(editCheck), 8000);
            });
        }
    }, 100);
    // Gave up waiting for the list: show it rather than leave an empty page.
    setTimeout(() => {
        clearInterval(checkAndLoad);
        if (!currentArticle && listView && listView.style.display === 'none') showView('list');
    }, 5000);
})();

/**
 * After a link opens an article (#252), select that article's folder in the
 * sidebar and load its list behind the detail, so Back lands where the article
 * lives rather than on whatever the page opened to.
 *
 * TRAP: called from the link handler only, never from viewArticle(). A click on
 * a search result, a keyboard Enter, the context menu and the AI chat all open
 * articles through viewArticle() too, and there the list behind is already the
 * one you were using - re-homing it would drop a search for one folder's list.
 *
 * TRAP: only to a folder in this analyst's tree. An article can be shared with
 * someone whose folder is not (an article-level exception); selecting a folder
 * they cannot see would leave the list showing an error.
 */
function kbHomeLinkedArticle() {
    if (!currentArticle) return;
    const folder = currentArticle.folder_id == null ? '' : String(currentArticle.folder_id);
    if (activeFolder === folder) return;
    if (folder !== '' && !kbFolders.some(f => String(f.id) === folder)) return;
    activeFolder = folder;
    renderFolderTree(kbRootArticleCount);
    loadArticles(document.getElementById('articleSearch').value, activeTagFilters);
}

// Server-stamped UTC timestamps (created/modified/archived). Parse as UTC and
// render in the analyst's chosen zone so the calendar day is correct locally.
function formatDate(dateStr) {
    if (!dateStr) return '';
    const date = parseUTCDate(dateStr);
    return fmtDate(date);
}

// ===== AI Chat Functions =====

/** Opens the AI chat panel and focuses its input. */
function openAiChat() {
    document.getElementById('aiChatPanel').classList.add('active');
    document.getElementById('aiChatOverlay').classList.add('active');
    document.getElementById('aiChatInput').focus();
}

/** Closes the AI chat panel. */
function closeAiChat() {
    document.getElementById('aiChatPanel').classList.remove('active');
    document.getElementById('aiChatOverlay').classList.remove('active');
}

/** Sends the typed question to ai_chat.php and adds the answer, or the error, to the chat panel. */
async function askAi() {
    const input = document.getElementById('aiChatInput');
    const messagesContainer = document.getElementById('aiChatMessages');
    const sendBtn = document.getElementById('aiSendBtn');
    const question = input.value.trim();

    if (!question) return;

    // Clear welcome message on first question
    const welcome = messagesContainer.querySelector('.ai-chat-welcome');
    if (welcome) welcome.remove();

    // Add user message
    const userMsg = document.createElement('div');
    userMsg.className = 'ai-chat-message user';
    userMsg.innerHTML = '<div class="ai-chat-bubble">' + escapeHtml(question) + '</div>';
    messagesContainer.appendChild(userMsg);

    // Clear input and disable
    input.value = '';
    input.disabled = true;
    sendBtn.disabled = true;

    // Add thinking indicator
    const thinking = document.createElement('div');
    thinking.className = 'ai-chat-thinking';
    thinking.innerHTML = '<div class="dots"><span></span><span></span><span></span></div> ' + escapeHtml(window.t('knowledge.ai.searching'));
    messagesContainer.appendChild(thinking);

    // Scroll to bottom
    messagesContainer.scrollTop = messagesContainer.scrollHeight;

    try {
        const response = await fetch(API_BASE + 'ai_chat.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ question: question, include_archived: document.getElementById('aiIncludeArchived')?.checked || false })
        });
        const data = await response.json();

        // Remove thinking indicator
        thinking.remove();

        if (data.success) {
            const assistantMsg = document.createElement('div');
            assistantMsg.className = 'ai-chat-message assistant';
            assistantMsg.innerHTML = '<div class="ai-chat-bubble">' + formatAiResponse(data.answer, data.articles || []) + '</div>' +
                '<div class="ai-chat-meta">' + escapeHtml(window.t('knowledge.ai.searched', { count: data.articles_searched })) + '</div>';
            messagesContainer.appendChild(assistantMsg);
        } else {
            const errorMsg = document.createElement('div');
            errorMsg.className = 'ai-chat-error';
            errorMsg.textContent = data.error || window.t('knowledge.ai.error_default');
            messagesContainer.appendChild(errorMsg);
        }
    } catch (error) {
        thinking.remove();
        const errorMsg = document.createElement('div');
        errorMsg.className = 'ai-chat-error';
        errorMsg.textContent = window.t('knowledge.ai.error_network', { message: error.message });
        messagesContainer.appendChild(errorMsg);
    }

    // Re-enable input
    input.disabled = false;
    sendBtn.disabled = false;
    input.focus();

    // Scroll to bottom
    messagesContainer.scrollTop = messagesContainer.scrollHeight;
}

/**
 * Turns the AI's answer into HTML - quoted article titles become links to the articles, and simple
 * Markdown becomes bold, italics, code, paragraphs and lists.
 */
function formatAiResponse(text, articlesList) {
    // TRAP: escape the WHOLE answer first, then add markup. The answer is model
    // output built from article text, so it can contain HTML; formatting the raw
    // text and handing it to innerHTML would run it. Only the tags added below may appear.
    text = escapeHtml(String(text == null ? '' : text));
    // Replace quoted article titles with hyperlinks before any other formatting
    if (articlesList && articlesList.length > 0) {
        // Sort by title length descending so longer titles match first
        const sorted = [...articlesList].sort((a, b) => b.title.length - a.title.length);
        sorted.forEach(article => {
            // Match title in quotes: "Title" or "Title", with optional (ID: X) suffix -
            // against the escaped answer, so escape the title the same way
            const escapedTitle = escapeHtml(article.title).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
            // Match with optional " (ID: X)" suffix that AI sometimes adds
            const regex = new RegExp('["\u201c]' + escapedTitle + '(\\s*\\(ID:\\s*\\d+\\))?["\u201d]', 'gi');
            const link = '<a href="javascript:void(0)" data-article-id="' + article.id + '" class="ai-article-link">\u201c' + escapeHtml(article.title) + '\u201d</a>';
            text = text.replace(regex, link);
        });
    }

    // Convert markdown-like formatting to HTML
    // Bold: **text** or __text__
    text = text.replace(/\*\*(.*?)\*\*/g, '<strong>$1</strong>');
    text = text.replace(/__(.*?)__/g, '<strong>$1</strong>');

    // Italic: *text* or _text_
    text = text.replace(/\*([^*]+)\*/g, '<em>$1</em>');
    text = text.replace(/(?<!\w)_([^_]+)_(?!\w)/g, '<em>$1</em>');

    // Inline code: `text`
    text = text.replace(/`([^`]+)`/g, '<code>$1</code>');

    // Line breaks to paragraphs
    const paragraphs = text.split(/\n\n+/);
    if (paragraphs.length > 1) {
        text = paragraphs.map(p => {
            p = p.trim();
            if (!p) return '';
            // Check if it's a list
            if (/^[-*]\s/.test(p) || /^\d+\.\s/.test(p)) {
                const items = p.split(/\n/).map(line => {
                    line = line.replace(/^[-*]\s+/, '').replace(/^\d+\.\s+/, '');
                    return '<li>' + line + '</li>';
                }).join('');
                return '<ul>' + items + '</ul>';
            }
            return '<p>' + p.replace(/\n/g, '<br>') + '</p>';
        }).join('');
    } else {
        // Single paragraph - check for line breaks with list items
        if (/^[-*]\s/m.test(text) || /^\d+\.\s/m.test(text)) {
            const lines = text.split(/\n/);
            let html = '';
            let inList = false;
            lines.forEach(line => {
                const isListItem = /^[-*]\s/.test(line) || /^\d+\.\s/.test(line);
                if (isListItem) {
                    if (!inList) { html += '<ul>'; inList = true; }
                    line = line.replace(/^[-*]\s+/, '').replace(/^\d+\.\s+/, '');
                    html += '<li>' + line + '</li>';
                } else {
                    if (inList) { html += '</ul>'; inList = false; }
                    html += (line.trim() ? '<p>' + line + '</p>' : '');
                }
            });
            if (inList) html += '</ul>';
            text = html;
        } else {
            text = '<p>' + text.replace(/\n/g, '<br>') + '</p>';
        }
    }

    return text;
}

// Close AI chat on Escape key
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        const panel = document.getElementById('aiChatPanel');
        if (panel && panel.classList.contains('active')) {
            closeAiChat();
        }
    }
});

// Handle article link clicks inside AI chat — load article without closing chat
document.addEventListener('click', function(e) {
    const link = e.target.closest('.ai-article-link[data-article-id]');
    if (link) {
        e.preventDefault();
        e.stopPropagation();
        viewArticle(link.dataset.articleId);
    }
});

// ---------------------------------------------------------------------------
//  Moving ONE article, from the article itself.
//
//  ⚠️ There was no way to do this. An article could be filed by dragging it or
//  right-clicking it IN THE LIST — but the moment you are reading an article is
//  exactly when you notice it is filed in the wrong place, and from there the
//  only route was to go back, find it again, and right-click it.
// ---------------------------------------------------------------------------

/** Returns the option HTML for a folder picker, indented by depth with the given folder pre-selected. */
function kbFolderOptions(selectedId) {
    const opts = ['<option value="root">' + escapeHtml(window.t('knowledge.folders.root')) + '</option>'];
    /** Walks the folders from a parent, adding an indented option for each one in name order. */
    const walk = (parent, depth) => {
        kbFolders.filter(f => (parent === null ? f.parent_id === null : String(f.parent_id) === String(parent)))
                 .sort((a, b) => String(a.name).localeCompare(String(b.name), undefined, { numeric: true, sensitivity: 'base' }))
                 .forEach(f => {
                     const on = String(f.id) === String(selectedId) ? ' selected' : '';
                     opts.push('<option value="' + f.id + '"' + on + '>'
                             + '&nbsp;'.repeat(depth * 3) + escapeHtml(f.name) + '</option>');
                     walk(f.id, depth + 1);
                 });
    };
    walk(null, 0);
    return opts.join('');
}

/** Opens the move dialog for the article being read, pre-selected to its current folder. */
function kbMoveCurrentArticle() {
    const modal = document.getElementById('kbMoveModal');
    if (!modal || !currentArticle) return;
    const sel = document.getElementById('kbMoveFolder');
    // Pre-selected to where it lives now, so the box always opens telling you
    // the truth about where the article is rather than proposing a move.
    sel.innerHTML = kbFolderOptions(currentArticle.folder_id);
    if (currentArticle.folder_id === null) sel.value = 'root';
    modal.classList.add('active');
}

/** Closes the move dialog. */
function kbCloseMoveModal() {
    const modal = document.getElementById('kbMoveModal');
    if (modal) modal.classList.remove('active');
}

/** Moves the article being read to the chosen folder through the same action as a drag. */
async function kbConfirmMoveArticle() {
    if (!currentArticle) return;
    const sel = document.getElementById('kbMoveFolder');
    const value = sel ? sel.value : '';
    const folderId = value === 'root' ? null : Number(value);
    kbCloseMoveModal();
    // Same endpoint as the drag, so the permission check, the audit entry and
    // the refusals are the ones that already exist.
    await folderAction({ action: 'move_article', article_id: currentArticle.id, folder_id: folderId },
                       'knowledge.folders.moved_article');
    // The article is still on screen and its folder has changed underneath it.
    currentArticle.folder_id = folderId;
}

/**
 * The documents panel inside the EDITOR — where attaching actually happens.
 *
 * ⚠️ Only for an article that EXISTS. A document is attached to a parent id, and
 * a new article has none until it is saved, so the panel would be posting
 * attachments against nothing. Rather than hold files in the browser and flush
 * them after save — which is what ticket notes had to do, because a note has no
 * id either — an article gets saved in one step and reopened, so the honest
 * answer is to say "save it first" and mean it.
 */
function mountEditorDocuments() {
    const box  = document.getElementById('kbEditorDocuments');
    const hint = document.getElementById('kbEditorDocumentsHint');
    if (!box) return;

    const id = currentArticle && currentArticle.id ? currentArticle.id : null;
    if (!id || !window.FreeITSMDocuments) {
        // ⚠️ Drop the class as well as the contents. The widget puts `fd-panel`
        // on the container ITSELF, so emptying the container alone leaves its
        // border and padding behind — an empty bordered box under the editor
        // that reads as a panel which failed to load.
        box.innerHTML = '';
        box.classList.remove('fd-panel');
        if (hint) hint.style.display = id ? 'none' : '';
        // Nor a domains panel left from the last article: a new one has no id
        // to link to until it is saved.
        const leftover = document.getElementById('kbEditorDomains');
        if (leftover) leftover.innerHTML = '';
        return;
    }
    if (hint) hint.style.display = 'none';
    // Linking domains lives here with attaching documents (3.0.0).
    const dom = document.getElementById('kbEditorDomains');
    // onChange redraws the reading view's list too: Cancel returns to it without
    // fetching the article again, so it would otherwise show the old links.
    if (dom && window.DomainLinks) DomainLinks.mount(dom, { kind: 'article', id: id, base: window.KB_BASE, onChange: () => {
        const read = document.getElementById('kbDomains');
        if (read) DomainLinks.mount(read, { kind: 'article', id: id, base: window.KB_BASE, editable: false, hideEmpty: true });
    } });
    const prj = document.getElementById('kbEditorProjects');
    if (prj && window.KB_SHOW_PROJECTS && window.ProjectLinks) ProjectLinks.mount(prj, { kind: 'article', id: id, base: window.KB_BASE });
    // The panel reports what the Help Centre will show (GH #177); kept so the
    // audience hint can warn before a change publishes these documents.
    if (!box.dataset.hcListening) {
        box.dataset.hcListening = '1';
        box.addEventListener('fd:helpcentre', e => { kbEditorHelpCentre = e.detail; updateAudienceHint(); });
    }
    kbEditorHelpCentre = null;
    FreeITSMDocuments.mount(box, {
        parentType: 'knowledge_article',
        parentId:   id,
        apiBase:    '../api/documents/',
        canEdit:    true,
        showHeading: true,
        helpCentreHelpUrl: kbHelpCentreHelpUrl()
    });
}

/** The help page about documents in the Help Centre (GH #177). */
function kbHelpCentreHelpUrl() {
    return (window.KB_BASE || '../') + 'knowledge/help/documents-help-centre.php';
}

// ---------------------------------------------------------------------------
//  The history — who did what to this, and when.
//
//  ⚠️ Every event has been recorded since folders shipped and shown NOWHERE,
//  which made the audit a claim rather than a feature: the design said "every
//  use of the administrator floor is recorded" and nothing in the product could
//  demonstrate it. An override nobody can look at is not a safety net.
// ---------------------------------------------------------------------------

let kbAuditFor = null;   // { type, id, name }

/** Opens the history dialog for a folder or an article and loads its entries. */
function openAuditModal(type, id, name) {
    kbAuditFor = { type: type, id: id, name: name };
    const modal = document.getElementById('kbAuditModal');
    if (!modal) return;
    document.getElementById('kbAuditTitle').textContent =
        window.t('knowledge.audit.title_named', { name: name || '' });
    // A spinner, never an empty list. An empty list and "not asked yet" look
    // identical, and only one of them deserves "nothing has happened".
    document.getElementById('kbAuditList').innerHTML = '<div class="loading"><div class="spinner"></div></div>';
    modal.classList.add('active');
    auditLoad();
}

/** Closes the history dialog. */
function closeAuditModal() {
    const modal = document.getElementById('kbAuditModal');
    if (modal) modal.classList.remove('active');
    kbAuditFor = null;
}

// ── Versions (GH #465) ──────────────────────────────────────────────
//
// The saved versions of the open article: the current text first, then each one kept by
// "Save as new version" (or by every save, when Knowledge -> Settings -> Versions says so).
// Pick one to read it; "Compare with" shows what changed between it and another, words
// added in green and taken out in red; Restore puts it back. A restore keeps the current
// text as a version first, so it can always be undone. Server: api/knowledge/versions.php.

let kbVersions = { list: [], selected: null, cache: {} };

/** Opens the Versions window for the open article. */
async function openArticleVersions() {
    if (!currentArticle) return;
    const modal = document.getElementById('kbVersionsModal');
    if (!modal) return;
    kbVersions = { list: [], selected: null, cache: {} };
    document.getElementById('kbVersionsTitle').textContent = window.t('knowledge.versions.title_named', { name: currentArticle.title || '' });
    document.getElementById('kbVersionsList').innerHTML = '<div class="loading"><div class="spinner"></div></div>';
    document.getElementById('kbVersionsView').innerHTML = '';
    modal.classList.add('active');
    try {
        const d = await fetch(API_BASE + 'versions.php?article_id=' + encodeURIComponent(currentArticle.id)).then(r => r.json());
        if (!d.success) throw new Error(d.error || '');
        kbVersions.list = d.versions || [];
    } catch (e) {
        document.getElementById('kbVersionsList').innerHTML = '<div class="kb-versions-empty">' + escapeHtml(window.t('knowledge.versions.failed')) + '</div>';
        return;
    }
    kbVersionsRenderList();
    // The newest saved version, ready to compare with the current text - the usual question.
    kbVersionsSelect(kbVersions.list.length > 1 ? kbVersions.list[1].version : kbVersions.list[0].version);
}

/** Closes the Versions window. */
function closeArticleVersions() {
    const modal = document.getElementById('kbVersionsModal');
    if (modal) modal.classList.remove('active');
}

/** Draws the list of versions on the left. */
function kbVersionsRenderList() {
    const el = document.getElementById('kbVersionsList');
    if (kbVersions.list.length <= 1) {
        el.innerHTML = kbVersionsItem(kbVersions.list[0]) + '<div class="kb-versions-empty">' + escapeHtml(window.t('knowledge.versions.none')) + '</div>';
    } else {
        el.innerHTML = kbVersions.list.map(kbVersionsItem).join('');
    }
    el.querySelectorAll('[data-version]').forEach(b => b.addEventListener('click', () => kbVersionsSelect(Number(b.dataset.version))));
}

/** One row of the list. */
function kbVersionsItem(v) {
    if (!v) return '';
    const who = v.is_current ? window.t('knowledge.versions.current') : (v.saved_by || '');
    return `<button type="button" class="kb-versions-item" role="option" data-version="${Number(v.version)}" aria-selected="false">
        <span class="kb-versions-no">${escapeHtml(window.t('knowledge.versions.version_n', { n: v.version }))}</span>
        <span class="kb-versions-meta">${escapeHtml(who)}${v.saved_at ? ' &middot; ' + escapeHtml(formatDateTime(v.saved_at)) : ''}</span>
    </button>`;
}

/** Fetches one version's title and body, once. */
async function kbVersionsLoad(version) {
    if (kbVersions.cache[version]) return kbVersions.cache[version];
    const d = await fetch(API_BASE + 'versions.php?article_id=' + encodeURIComponent(currentArticle.id) + '&version=' + encodeURIComponent(version)).then(r => r.json());
    if (!d.success) throw new Error(d.error || '');
    return (kbVersions.cache[version] = d.version);
}

/** Selects a version: fills "Compare with" with the others and shows it. */
function kbVersionsSelect(version) {
    kbVersions.selected = version;
    document.querySelectorAll('#kbVersionsList [data-version]').forEach(b => {
        const on = Number(b.dataset.version) === version;
        b.classList.toggle('active', on);
        b.setAttribute('aria-selected', on ? 'true' : 'false');
    });
    const sel = document.getElementById('kbVersionsCompare');
    const current = kbVersions.list.find(v => v.is_current);
    const others = kbVersions.list.filter(v => v.version !== version);
    sel.innerHTML = '<option value="">' + escapeHtml(window.t('knowledge.versions.compare_none')) + '</option>'
        + others.map(v => `<option value="${Number(v.version)}">${escapeHtml(v.is_current ? window.t('knowledge.versions.compare_current', { n: v.version }) : window.t('knowledge.versions.version_n', { n: v.version }))}</option>`).join('');
    // A saved version opens compared with the current text; the current one with the version before it.
    const pick = current && current.version !== version ? current : others[0];
    sel.value = pick ? String(pick.version) : '';
    const isCurrent = !!(current && current.version === version);
    document.getElementById('kbVersionsRestore').style.display = isCurrent ? 'none' : '';
    kbVersionsShow();
}

/** Shows the selected version, or what changed between it and the one chosen in "Compare with". */
async function kbVersionsShow() {
    const view = document.getElementById('kbVersionsView');
    const other = document.getElementById('kbVersionsCompare').value;
    view.innerHTML = '<div class="loading"><div class="spinner"></div></div>';
    try {
        const a = await kbVersionsLoad(kbVersions.selected);
        if (!other) {
            view.innerHTML = `<h2 class="kb-versions-heading">${escapeHtml(a.title)}</h2><div class="article-content-body">${kbSafeBody(a.body_html)}</div>`;
            return;
        }
        const b = await kbVersionsLoad(Number(other));
        // Older on the left of the comparison, newer on the right: "added" always means added later.
        const [older, newer] = Number(other) < kbVersions.selected ? [b, a] : [a, b];
        const titleDiff = kbDiffWords(older.title, newer.title);
        const bodyDiff = kbDiffWords(kbVersionText(older.body_html), kbVersionText(newer.body_html));
        view.innerHTML = `<p class="kb-versions-legend">${escapeHtml(window.t('knowledge.versions.legend', { older: older.version, newer: newer.version }))}</p>
            <h2 class="kb-versions-heading kb-diff">${titleDiff.html}</h2>
            <div class="kb-diff">${bodyDiff.changed ? bodyDiff.html : escapeHtml(window.t('knowledge.versions.same_text'))}</div>`;
    } catch (e) {
        view.innerHTML = '<div class="kb-versions-empty">' + escapeHtml(window.t('knowledge.versions.failed')) + '</div>';
    }
}

/**
 * An article's HTML as plain text for comparing: one line per paragraph, heading, list item
 * or table row, and the words a picture is described with. Formatting changes do not show -
 * what #465 asked for is what the text says.
 */
function kbVersionText(html) {
    const div = document.createElement('div');
    div.innerHTML = kbSafeBody(html || '');
    div.querySelectorAll('img').forEach(img => img.replaceWith(document.createTextNode(' [' + (img.getAttribute('alt') || window.t('knowledge.versions.picture')) + '] ')));
    div.querySelectorAll('p, div, li, tr, h1, h2, h3, h4, h5, h6, pre, blockquote, br').forEach(el => el.after(document.createTextNode('\n')));
    return (div.textContent || '').replace(/[ \t\u00a0]+/g, ' ').replace(/ *\n */g, '\n').replace(/\n{3,}/g, '\n\n').trim();
}

/**
 * Word-level difference between two texts (Myers' algorithm on words and the spaces between
 * them). Returns { html, changed }: escaped text with <ins> for added and <del> for removed.
 * Past 40,000 words and spaces, or 3,000 edits, it gives up and shows the whole text as replaced -
 * a rewrite, not an edit - so a huge article cannot hang the page.
 */
function kbDiffWords(a, b) {
    const tok = s => (s || '').match(/\s+|[^\s]+/g) || [];
    const ops = kbDiff(tok(a), tok(b));
    let html = '', changed = false;
    ops.forEach(([op, text]) => {
        const t = escapeHtml(text);
        if (op === 0) html += t;
        else { changed = true; html += op > 0 ? '<ins class="kb-diff-add">' + t + '</ins>' : '<del class="kb-diff-del">' + t + '</del>'; }
    });
    return { html: html, changed: changed };
}

/** Myers' O(ND) difference of two token lists -> [[op, text]] with op -1 removed, 0 same, +1 added. */
function kbDiff(a, b) {
    const n = a.length, m = b.length, max = n + m;
    // Too different to be worth the work: show it all as replaced.
    if (max > 40000) return [[-1, a.join('')], [1, b.join('')]];
    const v = new Map([[1, 0]]), trace = [];
    let found = false;
    for (let d = 0; d <= max && !found; d++) {
        trace.push(new Map(v));
        for (let k = -d; k <= d; k += 2) {
            let x = (k === -d || (k !== d && (v.get(k - 1) ?? -1) < (v.get(k + 1) ?? -1))) ? (v.get(k + 1) ?? 0) : (v.get(k - 1) ?? 0) + 1;
            let y = x - k;
            while (x < n && y < m && a[x] === b[y]) { x++; y++; }
            v.set(k, x);
            if (x >= n && y >= m) { found = true; break; }
        }
        if (d > 3000) return [[-1, a.join('')], [1, b.join('')]];   // a rewrite, not an edit
    }
    // Walk back through the trace to recover the edits.
    const out = [];
    let x = n, y = m;
    for (let d = trace.length - 1; d >= 0; d--) {
        const vd = trace[d], k = x - y;
        const prevK = (k === -d || (k !== d && (vd.get(k - 1) ?? -1) < (vd.get(k + 1) ?? -1))) ? k + 1 : k - 1;
        const prevX = vd.get(prevK) ?? 0, prevY = prevX - prevK;
        while (x > prevX && y > prevY) { out.push([0, a[x - 1]]); x--; y--; }
        if (d > 0) {
            if (x === prevX) out.push([1, b[y - 1]]); else out.push([-1, a[x - 1]]);
        }
        x = prevX; y = prevY;
    }
    out.reverse();
    // Join neighbours with the same op, so the markup is words, not single tokens.
    const merged = [];
    out.forEach(([op, t]) => {
        const last = merged[merged.length - 1];
        if (last && last[0] === op) last[1] += t; else merged.push([op, t]);
    });
    return merged;
}

/** Puts the selected version back, after asking. The current text is kept as a version first. */
async function kbVersionsRestore() {
    const v = kbVersions.selected;
    const current = kbVersions.list.find(x => x.is_current);
    if (!v || !current || v === current.version) return;
    const ok = await kbConfirm({
        title: window.t('knowledge.versions.restore_title', { n: v }),
        message: window.t('knowledge.versions.restore_message', { n: v, current: current.version }),
        okLabel: window.t('knowledge.versions.restore'),
    });
    if (!ok) return;
    try {
        const d = await fetch(API_BASE + 'versions.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'restore', article_id: currentArticle.id, version: v })
        }).then(r => r.json());
        if (!d.success) throw new Error(d.error || '');
        closeArticleVersions();
        showToast(window.t('knowledge.versions.restored', { n: v }), 'success');
        if (typeof viewArticle === 'function') viewArticle(currentArticle.id);
    } catch (e) {
        showToast(window.t('knowledge.versions.restore_failed', { message: e.message }), 'error');
    }
}

/** The current article's history, from the article itself. */
function openArticleAuditModal() {
    if (!currentArticle) return;
    openAuditModal('article', currentArticle.id, currentArticle.title);
}

/** Fetches the history entries for the folder or article in the history dialog and draws them. */
async function auditLoad() {
    if (!kbAuditFor) return;
    const box = document.getElementById('kbAuditList');
    try {
        const r = await fetch(API_BASE + 'audit.php?type=' + encodeURIComponent(kbAuditFor.type)
                            + '&id=' + encodeURIComponent(kbAuditFor.id));
        const d = await r.json();
        if (!d.success) {
            box.innerHTML = `<div class="no-results">${escapeHtml(d.error || window.t('knowledge.audit.failed'))}</div>`;
            return;
        }
        if (!d.entries.length) {
            box.innerHTML = `<div class="no-results">${escapeHtml(window.t('knowledge.audit.none'))}</div>`;
            return;
        }
        box.innerHTML = d.entries.map(renderAuditEntry).join('');
    } catch (e) {
        box.innerHTML = `<div class="no-results">${escapeHtml(window.t('knowledge.audit.failed'))}</div>`;
    }
}

/**
 * One line of history.
 *
 * ⚠️ The ACTION is translated from a fixed list, never printed raw. `action` is
 * a machine value written by the engine; showing it directly would put
 * `admin_override` in front of somebody as though that were English, and would
 * also mean a new action type silently reaching the screen untranslated.
 */
function renderAuditEntry(e) {
    const known = ['create', 'edit', 'view', 'move', 'rename', 'delete',
                   'permissions', 'admin_override', 'restore', 'archive', 'version_restore'];   // GH #465
    const label = known.includes(e.action)
        ? window.t('knowledge.audit.action_' + e.action)
        : e.action;

    // The override is the row somebody is looking for when they open this at
    // all, so it is marked rather than left to be spotted in a list of forty.
    const isOverride = e.action === 'admin_override';

    return `
        <div class="kb-audit-entry${isOverride ? ' kb-audit-override' : ''}">
            <div class="kb-audit-line">
                <span class="kb-audit-action">${escapeHtml(label)}</span>
                <span class="kb-audit-when">${escapeHtml(formatDateTime(e.when))}</span>
            </div>
            <div class="kb-audit-who">
                ${escapeHtml(e.who)}${e.is_portal ? ' <span class="kb-badge">' + escapeHtml(window.t('knowledge.audit.portal_user')) + '</span>' : ''}
            </div>
            ${renderAuditDetail(e)}
        </div>`;
}

/**
 * The detail blob, in words where we understand it.
 *
 * The engine stores JSON so it can record anything; this turns the handful of
 * shapes that actually occur into a sentence, and falls back to showing the raw
 * value rather than hiding something it does not recognise. A detail that is
 * silently dropped is worse than an ugly one.
 */
function renderAuditDetail(e) {
    const d = e.detail;
    if (!d || typeof d !== 'object') return '';

    if (e.action === 'admin_override') {
        return `<div class="kb-audit-detail">${escapeHtml(window.t('knowledge.audit.detail_override'))}</div>`;
    }
    const bits = [];
    if (d.added)   bits.push(window.t('knowledge.audit.detail_added',   { who: principalLabel(d.added) }));
    if (d.removed_entry) bits.push(window.t('knowledge.audit.detail_removed'));
    if (typeof d.is_restricted !== 'undefined') {
        bits.push(window.t(d.is_restricted
            ? 'knowledge.audit.detail_restricted'
            : 'knowledge.audit.detail_opened'));
    }
    if (d.entries_dropped_by_polarity_change) {
        bits.push(window.t('knowledge.audit.detail_wiped', { count: d.entries_dropped_by_polarity_change }));
    }
    if (typeof d.folder_id !== 'undefined') {
        const f = kbFolders.find(x => String(x.id) === String(d.folder_id));
        // TRAP: a folder name is typed by any analyst who can rename the folder, and this
        // line ends up in innerHTML - escaped, like every other value in this list.
        bits.push(window.t('knowledge.audit.detail_moved', {
            folder: escapeHtml(f ? f.name : window.t('knowledge.folders.root'))
        }));
    }
    if (d.name) bits.push(escapeHtml(d.name));
    if (typeof d.help_centre_document !== 'undefined') {
        bits.push(escapeHtml(window.t(d.shown ? 'knowledge.audit.detail_doc_shown' : 'knowledge.audit.detail_doc_hidden',
            { name: d.help_centre_document })));
    }

    if (!bits.length) return `<div class="kb-audit-detail">${escapeHtml(JSON.stringify(d))}</div>`;
    return `<div class="kb-audit-detail">${bits.join(' · ')}</div>`;
}

/** "team:21" -> "Team 21" is useless; resolve what we can from what is loaded. */
function principalLabel(raw) {
    const parts = String(raw).split(':');
    if (parts.length !== 2) return escapeHtml(String(raw));
    const kind = window.t('knowledge.audit.principal_' + parts[0]);
    return escapeHtml(kind + ' #' + parts[1]);
}

/**
 * A stored timestamp as a date AND a time in the reader's zone.
 *
 * A history where every row says only the date is unreadable the moment more
 * than one thing happened in a day, which on a busy article is most days.
 * Same UTC-parse path as formatDate(), so the two cannot disagree about what
 * the stored value means; fmtDateTime comes from tz.js.
 */
function formatDateTime(dateStr) {
    if (!dateStr) return '';
    return fmtDateTime(parseUTCDate(dateStr));
}
