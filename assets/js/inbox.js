/**
 * Inbox JavaScript - Service Desk Ticketing System
 *
 * @wiki Tickets
 */

// API base path - can be overridden by page before loading this script
// Default is 'api/' for root-level pages; module pages should set window.API_BASE = '../api/'
const API_BASE = window.API_BASE || 'api/';

/**
 * Does closing a ticket offer a one-off message for the closing email? (#142)
 *
 * Only when an operator has actually put [ticket_closed_message] into an active
 * "Ticket closed" template. Without that, anything typed would be silently
 * discarded, and every install that has not configured it would gain an extra
 * click on every close.
 *
 * ⚠️ MODULE SCOPE, not inside the status handler. Declared in there, the `let`
 * is reinitialised on every call and the cache never caches — one request per
 * close, which is the thing it exists to avoid.
 *
 * Cached as the PROMISE, not the result, so two quick closes share one request
 * instead of racing to make two.
 */
let closeMessagePromise = null;
/**
 * Resolves true when closing a ticket should offer a one-off closing message (see the note above).
 *
 * @return Promise<boolean>  shared, cached promise; false if the config call fails
 */
function closeMessageEnabled() {
    if (!closeMessagePromise) {
        closeMessagePromise = fetch(API_BASE + 'get_close_message_config.php')
            .then(r => r.json())
            .then(d => !!(d && d.enabled))
            // A diagnostic must never block a close: on failure, no prompt.
            .catch(() => false);
    }
    return closeMessagePromise;
}

let emails = [];
let selectedEmailId = null;
let composeMode = 'new';
let folderGrouping = 'department'; // 'department' or 'analyst' — persisted via user_preferences
// The view filter (#149) — persisted as one JSON preference, tickets_view_filter.
// "mine" is ignored while grouped by analyst: there, "My tickets" is a folder.
let viewFilter = { mine: false, hide_closed: false };

/**
 * Defensive HTML cleaner for email bodies. The real work lives in
 * assets/js/safe-html.js, shared with the self-service portal so the two
 * surfaces that display the same email bodies can never drift apart.
 *
 * This wrapper only supplies the inbox's API_BASE for inline-image rewriting.
 *
 * WHAT THIS FUNCTION USED TO GET WRONG — worth keeping, because the reasoning
 * looked sound. It was written for LAYOUT hygiene: balancing the unclosed tags
 * real email is full of (a runaway <div> otherwise swallows the CMDB, notes and
 * time-entry panels that sit inside the reading pane) and stripping <style>
 * blocks whose page-wide selectors bled into our chrome — the grey-box overlap
 * in MFG-151-13903 was an Outlook footer's stylesheet repositioning content.
 * On <script> it reasoned correctly: scripts genuinely do NOT execute when HTML
 * is assigned via innerHTML.
 *
 * But that is true of <script> ONLY. `<img src=x onerror=...>` fires the moment
 * it is inserted, in every browser, and the Shadow DOM below isolates CSS — not
 * script execution. So any of the hundreds of people who can email your service
 * desk could run code in an analyst's signed-in session. The shared cleaner now
 * strips every inline event handler and javascript:/data: URL as well.
 *
 * Fails CLOSED if safe-html.js is missing: markup is escaped to visible-but-inert
 * text rather than rendered raw.
 */
function safeEmailHtml(html) {
    if (typeof safeHtmlFragment !== 'function') {
        console.error('FreeITSM: assets/js/safe-html.js did not load — email bodies are being shown as plain text.');
        return typeof escapeHtmlText === 'function' ? escapeHtmlText(html) : '';
    }
    return safeHtmlFragment(html, { attachmentBase: API_BASE });
}

/*
 * Email bodies are arbitrary third-party HTML. Injecting them into the page as
 * normal DOM means the app's own stylesheet cascades INTO them — most visibly
 * the global `* { box-sizing: border-box }` reset, but also link/table/list
 * rules — distorting layouts the sender authored for a bare browser. Rather
 * than keep patching individual leaks, we render each body inside a Shadow DOM:
 * outer-page selectors (including `*`) do not match elements inside a shadow
 * tree, so NO app CSS reaches the email. Inherited properties (font, colour)
 * still cross the boundary from the host, which is what we want — plain-text
 * replies keep the app's readable font while designed emails override inline.
 *
 * Flow: emailBodyHost() emits an empty host <div> carrying a token; the body
 * HTML is stashed by token. After the container's innerHTML is set, the caller
 * calls hydrateEmailBodies(root) to attach a shadow root to each host and inject
 * the (already sanitised) HTML. Hydration runs synchronously right after render,
 * so there's no flash and no stranded map entries.
 */
let _emailBodySeq = 0;
const _emailBodyPending = new Map();

/**
 * Returns an empty host <div> for one message body and stashes the cleaned body under its token.
 *
 * hydrateEmailBodies() later moves the stashed HTML into a shadow root on that host.
 *
 * @param bodyType  the row's `emails.body_type`. Chat channels (web chat,
 *                  WhatsApp) store the sender's message verbatim as 'text';
 *                  passing it through means their words are ESCAPED rather
 *                  than parsed as markup. Omitted / anything else = HTML.
 */
function emailBodyHost(rawHtml, cls, bodyType) {
    const token = 'eb' + (++_emailBodySeq);
    let cleaned;
    if (typeof messageBodyHtml === 'function') {
        cleaned = messageBodyHtml(rawHtml, bodyType, { attachmentBase: API_BASE });
    } else {
        // safe-html.js missing → fail closed, never render raw.
        console.error('FreeITSM: assets/js/safe-html.js did not load — message bodies are being shown as plain text.');
        cleaned = safeEmailHtml(rawHtml);
    }
    _emailBodyPending.set(token, cleaned);
    return `<div class="${cls}" data-email-body="${token}"></div>`;
}

/**
 * Fills every pending email-body host under root with its cleaned HTML inside a Shadow DOM.
 *
 * Falls back to plain innerHTML where Shadow DOM is unsupported, then runs mcSweep() so long
 * messages can be measured and collapsed now that they are in the document.
 */
function hydrateEmailBodies(root) {
    if (!root || !root.querySelectorAll) return;
    root.querySelectorAll('[data-email-body]').forEach(host => {
        const token = host.getAttribute('data-email-body');
        host.removeAttribute('data-email-body');
        if (!_emailBodyPending.has(token)) return;
        const bodyHtml = _emailBodyPending.get(token);
        _emailBodyPending.delete(token);
        try {
            const shadow = host.attachShadow({ mode: 'open' });
            // Belt-and-braces content-box (the app's `*` reset can't reach in here,
            // but keep it explicit); everything else the email brings itself.
            shadow.innerHTML = '<style>*{box-sizing:content-box}</style>' + bodyHtml;
        } catch (e) {
            // Shadow DOM unsupported (very old browser): fall back to inline render
            // — already sanitised, just without the CSS isolation.
            host.innerHTML = bodyHtml;
        }
    });
    /* …and now they are in the document, so they can be measured. One
       call here covers the thread view and the single-email view, because
       both go through this function. */
    mcSweep(root);
}

/* =====================================================================
   COLLAPSING LONG MESSAGES  (discussion #104)

   A long email buries the thing you opened the ticket to read. Gmail's
   "···" is the shape everybody knows, so this is that.

   🔑 MEASURED, NOT COUNTED. The request asked for a line threshold; real
   inbound mail says lines are the wrong unit. A vendor notification laid
   out in a <table> is a handful of source lines and renders about a metre
   tall. So the trigger is the message's RENDERED height — the only number
   that matches what somebody has to scroll past. The SETTING is still
   phrased in lines because that is a sentence an administrator can reason
   about; includes/ticket_display.php does the conversion, once.

   ⚠️ NOTHING IS REMOVED. The whole message is in the page the whole time,
   behind a `max-height`. Boundary detection for quoted text is genuinely
   hard — the best-known solver quotes 98% on ordinary replies and names
   forwarded HTML as its weak spot — so being wrong here costs a tap, and
   can never cost a fact. That is the difference between this and stripping.
   ===================================================================== */
const MC = window.MESSAGE_COLLAPSE || {};
const MC_KEY = 'freeitsm_expanded_messages';

/* Which messages this analyst has opened, so a thread they are working
   through does not re-collapse under them on every refresh. Per browser,
   deliberately: it is a reading position, not a preference worth a round
   trip. ⚠️ Wrapped, because localStorage THROWS in a private window rather
   than returning null. */
function mcOpened() {
    if (!MC.collapse_remember) return new Set();
    try { return new Set(JSON.parse(localStorage.getItem(MC_KEY) || '[]')); }
    catch (e) { return new Set(); }
}
/** Records in localStorage that a collapsed message was opened or closed, keeping the last 400. */
function mcRemember(id, open) {
    if (!MC.collapse_remember || !id) return;
    try {
        const set = mcOpened();
        open ? set.add(id) : set.delete(id);
        // Keep the last 400: a reading position from six months ago is not
        // worth carrying, and localStorage has a hard quota that throws.
        localStorage.setItem(MC_KEY, JSON.stringify([...set].slice(-400)));
    } catch (e) { /* private window — the setting simply does not persist */ }
}

/**
 * Collapse one rendered message if it is taller than the threshold.
 *
 * `host` is the div a message was hydrated into; `opts.newest` marks the
 * message the reader actually came for.
 */
function mcApply(host, opts) {
    opts = opts || {};
    if (!MC.collapse_enabled) return;
    if (host.dataset.mcDone) return;              // rendered twice; measure once

    /* ⚠️ Measured AFTER the body is in the document. The HOST is what to
       measure: its height comes from its shadow content, so it reports the
       real rendered height while the shadow root itself has no scrollHeight
       and its first child is the injected <style> — which is 0 tall and would
       quietly make every message look short enough to leave alone. */
    const full = Math.max(host.scrollHeight, host.offsetHeight);
    const limit = MC.collapse_px || 264;
    /* A message flagged as one that has arrived before is folded away whatever
       its height: its length is not the reason it is noise. */
    const forced = host.classList.contains('mc-force');
    if (!forced && full <= limit + 40) return;    // a shade over is not worth a control

    host.dataset.mcDone = '1';

    const id = opts.id || '';
    const startOpen = !forced && ((opts.newest && MC.collapse_expand_newest) || mcOpened().has(id));

    const wrap = document.createElement('div');
    wrap.className = 'mc-wrap';
    host.parentNode.insertBefore(wrap, host);
    wrap.appendChild(host);
    wrap.style.setProperty('--mc-max', limit + 'px');

    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'mc-toggle';

    /** Shows the message expanded or collapsed and sets the toggle's label and aria-expanded. */
    function paint(open) {
        wrap.classList.toggle('mc-collapsed', !open);
        btn.textContent = open ? t('tickets.reading.show_less') : t('tickets.reading.show_more');
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    }
    btn.addEventListener('click', () => {
        const open = wrap.classList.contains('mc-collapsed');
        paint(open);
        mcRemember(id, open);
    });
    wrap.appendChild(btn);
    paint(startOpen);
}

/* ---------------------------------------------------------------------
   FOLD THE OLDER PART OF A LONG TICKET  (idea #4 from discussion #104)

   Collapsing a long MESSAGE and collapsing a long TICKET are different
   problems. Eighty short messages defeat a per-message limit completely:
   every one of them is under it, and the ticket is still unreadable.

   So beyond `group_show` recent messages, the rest fold into one line you
   can open. They stay in the page — this moves them, it does not drop
   them — and the count is stated so nobody wonders what is behind it.
   --------------------------------------------------------------------- */
function tgGroupOlder(container) {
    if (!MC.group_older || !container) return;
    const show = Math.max(2, parseInt(MC.group_show, 10) || 6);

    /* A "message" is a meta block plus everything up to the next one. The
       separator, the meta, any duplicate note and the body all have to travel
       together or the fold leaves orphans behind. */
    const metas = [...container.querySelectorAll('.thread-meta')];
    if (metas.length <= show + 1) return;          // folding one message saves nothing

    /* TRAP: the thread is rendered NEWEST FIRST (loadEmailThread reverses
       it), so the older messages are the LAST ones on the page. This used to
       be metas.slice(0, metas.length - show) - written for oldest-first - and
       folded the NEWEST messages away, leaving the oldest on show: a
       customer's latest reply was hidden behind "14 older messages". The
       fold now sits below the recent ones, where older messages are. */
    const older = metas.slice(show);
    const fold = document.createElement('div');
    fold.className = 'tg-fold';
    container.insertBefore(fold, older[0].previousElementSibling || older[0]);

    older.forEach(meta => {
        const parts = [];
        let n = meta.previousElementSibling;
        if (n && n.classList.contains('thread-separator')) parts.push(n);
        parts.push(meta);
        n = meta.nextElementSibling;
        while (n && !n.classList.contains('thread-meta') && !n.classList.contains('thread-separator')) {
            const next = n.nextElementSibling;
            parts.push(n);
            n = next;
        }
        parts.forEach(el => fold.appendChild(el));
    });

    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'tg-toggle';
    btn.textContent = t('tickets.reading.older_messages').replace('{n}', older.length);
    btn.setAttribute('aria-expanded', 'false');
    fold.parentNode.insertBefore(btn, fold);
    fold.hidden = true;
    btn.addEventListener('click', () => {
        fold.hidden = !fold.hidden;
        btn.setAttribute('aria-expanded', fold.hidden ? 'false' : 'true');
        btn.textContent = fold.hidden
            ? t('tickets.reading.older_messages').replace('{n}', older.length)
            : t('tickets.reading.hide_older');
    });
}
/* Sweep a freshly rendered thread. The FIRST message host is the newest and is
   the one "Expand the newest message" keeps open.
   TRAP: the thread renders NEWEST FIRST (loadCorrespondenceThread reverses it -
   see the TRAP in tgGroupOlder). This said "the LAST host is the newest" until
   4.0.1, so with that setting on, a long ticket opened with its OLDEST message
   expanded and the customer's latest reply collapsed. The single-email view has
   one host, which is index 0 either way. */
function mcSweep(root) {
    if (!MC.collapse_enabled || !root || !root.querySelectorAll) return;
    const hosts = root.querySelectorAll('.thread-message-body, .email-body-content');
    hosts.forEach((h, i) => mcApply(h, {
        newest: i === 0,
        id: h.closest('[data-email-id]') ? h.closest('[data-email-id]').getAttribute('data-email-id') : ''
    }));
}

let departments = [];
let ticketTypes = [];
let ticketOrigins = [];
let ticketStatuses = [];
// Multi-tenancy: companies this analyst can move tickets into. Empty / length<=1 on a
// single-company install, so the "Company" picker + wrong-company warning stay hidden.
let moveCompanies = [];
let isMultiCompany = false;
// The consolidated view (#1554): true when the header switcher is set to "All
// companies". Set from each get_emails.php response — see loadEmails().
let allCompaniesView = false;

/* ⚠️ THE LOOKUP LISTS STOP BEING A PROPERTY OF THE PAGE (#1554).
   Ticket types, origins and categories are per-company ("global default + the
   company's own + the company may hide a global"). Loaded once for the active
   company — as they always were — they are correct in every view EXCEPT the
   consolidated board, where the page holds several companies' tickets at once
   and the reading pane would offer School A's type list on School B's ticket,
   and let you save it.
   So in that view the endpoints also send a map keyed by company id, and every
   picker resolves against the TICKET's company instead.
   Statuses, priorities and departments are install-wide and need none of this. */
let ticketTypesByCompany      = null;   // {tenantId: [types]}
let ticketOriginsByCompany    = null;
let ticketCategoriesByCompany = null;
let ticketTeams = [];   // #1566 — empty on an install that does not use teams
let ticketCodesByCompany      = null;
let classificationByCompany   = null;   // {tenantId: {category, closure_category, resolution_code}}

/**
 * The company a ticket's lookup lists should come from.
 * NULL tenant_id = unrouted, which Default owns by convention.
 */
function ticketCompanyId(email) {
    if (email && email.tenant_id != null) return Number(email.tenant_id);
    const def = (moveCompanies || []).find(c => c.is_default);
    return def ? Number(def.id) : null;
}

/** Per-company list if we have one for this ticket, else the page-wide list. */
function listForTicket(byCompany, fallback, email) {
    if (!allCompaniesView || !byCompany) return fallback;
    const id = ticketCompanyId(email);
    if (id == null) return fallback;
    // A company we hold no map for falls back rather than rendering empty — an
    // empty dropdown reads as "this ticket has no types", which is a lie.
    return byCompany[id] || byCompany[String(id)] || fallback;
}
let ticketPriorities = [];   // loaded once at init from get_ticket_priorities.php
let ticketPrioritiesByCompany = null;   // {tenantId: [priorities]}, in the consolidated view only

/** The priorities this ticket's company can use. */
function prioritiesForTicket(email) {
    return listForTicket(ticketPrioritiesByCompany, ticketPriorities, email);
}

/**
 * The priorities every one of these tickets' companies can use: one company's list,
 * or for several, only those in all of their lists - the shared ones none of them hides.
 */
function prioritiesForTickets(ticketEmails) {
    const lists = [...new Set(ticketEmails.map(ticketCompanyId).map(String))]
        .map(id => prioritiesForTicket({ tenant_id: id === 'null' ? null : Number(id) }));
    if (!lists.length) return ticketPriorities;
    return lists.reduce((acc, list) => acc.filter(p => list.some(q => q.id === p.id)));
}

/** A company's own default, else the shared one. */
function defaultPriorityOf(list) {
    return list.find(p => p.is_default && p.tenant_id !== null) || list.find(p => p.is_default) || null;
}
// Classification (#1540): the category tree, the resolution codes, and whether
// each of the three fields is switched on for this company at all.
//
// ⚠️ `ticketClassification` starts with all three OFF, and that is the SAFE
// default here in a way it usually is not: if the fetch never lands, the fields
// simply do not render. The dangerous direction would be defaulting them ON and
// drawing three empty dropdowns that write null over a real value on the next
// save. Nothing here writes anything, so absent = hidden = harmless.
let ticketCategories = [];
let ticketResolutionCodes = [];
let ticketClassification = { category: false, closure_category: false, resolution_code: false };
// GH #549: 'levels' shows a dropdown per level (assets/js/category-cascade.js) instead of one list.
let ticketCategoryPicker = 'list';
let analysts = [];
let analystEmails = new Set();   // GH #244: every analyst's address, lower-case, leavers included
let analystsMultiCompany = false;   // GH #176: set by loadAnalysts()

/**
 * GH #176. The analysts a ticket can be given to: on a multi-company install,
 * those who can work in the company of every one of these tickets (the server
 * decides who can work where - see get_analysts.php). One company: everybody.
 *
 * TRAP: this filters only what is OFFERED. `analysts` itself stays complete,
 * because getDisplayName('owner') reads it - filtering it would blank the name of
 * an owner outside the company.
 *
 * @param {Array} tickets  ticket rows (each with tenant_id)
 * @param {?number} keepId  always kept - the current owner, so a dropdown never loses its value
 */
function assignableAnalysts(tickets, keepId) {
    // GH #497: never offer someone who cannot open Tickets (a manager given Forms only,
    // to approve) - a ticket given to them could not be worked. The server decides.
    const canWork = analysts.filter(a => (keepId != null && a.id == keepId) || a.can_use_tickets !== false);
    if (!analystsMultiCompany) return canWork;
    const companies = [...new Set((tickets || []).map(ticketCompanyId).filter(id => id != null))];
    return canWork.filter(a => (keepId != null && a.id == keepId)
        || !Array.isArray(a.accessible_tenant_ids)
        || companies.every(c => a.accessible_tenant_ids.includes(c)));
}
let currentEmail = null;
let ticketRenderGeneration = 0;
let ticketSelectionGeneration = 0;
// Writes to the open ticket still in flight (PR #211). While it is above zero the
// workspace holds back a refresh of the ticket (TicketWorkspace.holdRender) and
// will not let it be left. assets/js/ticket-workspace.js counts each /api/ write
// itself; trackTicketWrite() below covers a writer's WHOLE handler, for the ones
// that re-load the thread after saving.
let ticketPendingWrites = 0;

/**
 * Run a write handler as one pending write, from its first line until it has
 * finished re-drawing - so a refresh cannot land between the save and the
 * handler's own update of the screen. Then draw any refresh that was held back.
 */
async function trackTicketWrite(handler) {
    ticketPendingWrites++;
    try {
        return await handler();
    } finally {
        ticketPendingWrites--;
        window.TicketWorkspace?.flushRender();
    }
}

/** A delayed response belongs to one rendering, not merely a reusable ticket ID. */
function ticketReadGuard(ticketId) {
    const generation = ticketRenderGeneration;
    return () => generation === ticketRenderGeneration && currentEmail && Number(currentEmail.ticket_id) === Number(ticketId);
}

function ticketHasUnsavedInput() {
    if (document.querySelector('#emailModal.active')) return true;
    if (document.querySelector('#noteModal.active')) return true;
    return !!document.getElementById('channelComposerText')?.value.trim()
        || !!document.getElementById('channelAttachFile')?.files.length;
}

function discardTicketDraft() {
    if (document.querySelector('#emailModal.active')) closeEmailModal();
    if (document.querySelector('#noteModal.active')) closeNoteModal();
    const channel = document.getElementById('channelComposerText');
    if (channel) channel.value = '';
    const attachment = document.getElementById('channelAttachFile');
    if (attachment) attachment.value = '';
}
let currentRecordings = [];
let folderCounts = {};
// Messaging channels (WhatsApp etc.): set when a ticket's thread loads, so the
// reading pane composes over the channel instead of email. 'email' = normal ticket.
let currentTicketChannel = 'email';
let currentChannelWindowOpen = false;
let currentChannelProvider = '';
let channelTemplates = [];
// Auto-refresh: channel tickets (WhatsApp etc.) poll for new inbound messages every
// 15s while open. lastComposerWindowOpen lets us avoid re-rendering (and wiping) the
// composer on a refresh unless the 24h-window state actually changed.
let channelRefreshTimer = null;
let lastComposerWindowOpen = null;
let currentFilter = { type: 'all' };
let expandedFolders = {};
// Guards against out-of-order list responses - see loadEmails().
let loadEmailsToken = 0;
let currentNotes = [];
// Photos in the ticket conversation (28 Dec 2026): set from get_notes / get_ticket_thread's
// `photos` - true only when photos are shown and this analyst has not turned them off.
let convPhotosNotes = false;
let convPhotosThread = false;

/**
 * The small round photo before a note's author or a message's sender - the photo when the
 * server sent its address (only ever one this analyst may see), otherwise the initials in a
 * grey circle so names still line up.
 */
function convAvatarHtml(url, name) {
    if (url) return `<img class="conv-avatar" src="${escapeHtml(url)}" alt="" loading="lazy">`;
    return `<span class="conv-avatar conv-avatar-initials" aria-hidden="true">${escapeHtml(inboxInitials(name) || '?')}</span>`;
}
let emailEditor = null;
let emailAttachments = [];
let ticketAttachments = []; // Attachments linked to current ticket

// Helper function to log audit entries
/**
 * TRAP: does nothing, on purpose (GH #430). Every ticket change is audited by the SERVER,
 *   in the same save (TicketsService::updateTicket(), writeAudit = true from assign_ticket.php
 *   and update_ticket_owner.php). This used to send each change to log_ticket_audit.php as a
 *   second request, so a closed tab or a lost connection saved the change with no audit line,
 *   and the API and workflows recorded it differently. Kept as a no-op so the many callers
 *   below need no change; do not bring the request back - it would write every line twice.
 */
async function logAudit(ticketId, fieldName, oldValue, newValue) {   // eslint-disable-line no-unused-vars
    return;
}

// Helper to get display name for IDs
function getDisplayName(type, id) {
    if (!id) return null;
    if (type === 'department') {
        const dept = departments.find(d => d.id == id);
        return dept ? dept.name : id;
    } else if (type === 'ticket_type') {
        const tt = ticketTypes.find(t => t.id == id);
        return tt ? tt.name : id;
    } else if (type === 'origin') {
        const o = ticketOrigins.find(x => x.id == id);
        return o ? o.name : id;
    } else if (type === 'owner') {
        const a = analysts.find(x => x.id == id);
        return a ? a.full_name : id;
    }
    return id;
}

// Resolve API base for shared endpoints (api/system/...) — works whether the page is at
// the repo root or inside a module folder.
function sharedApiBase() {
    return API_BASE.replace(/[^/]+\/?$/, '');
}

/** Loads the analyst's saved folder grouping (department, analyst or team) and syncs the toggle buttons. */
async function loadFolderGroupingPreference() {
    try {
        const res = await fetch(sharedApiBase() + 'system/get_user_preference.php?key=tickets_folder_grouping');
        const data = await res.json();
        // ⚠️ 'team' belongs here too (#1566). Without it a saved preference of
        // 'team' is silently discarded on every reload, so the setting appears
        // not to stick — and the cause would look like a save bug rather than a
        // read one. loadTicketTeams() separately drops back to 'department' if
        // the teams have since been deleted.
        if (data && data.success && ['analyst', 'department', 'team'].includes(data.value)) {
            folderGrouping = data.value;
        }
    } catch (e) { /* fall back to default */ }
    // Sync the toggle UI to whatever we ended up with
    document.querySelectorAll('.folder-group-btn').forEach(b => {
        b.classList.toggle('active', b.dataset.group === folderGrouping);
    });
}

// ── The view filter (#149) ───────────────────────────────────────────────
//
// "My tickets" and "Hide closed", from the funnel beside Search. A FILTER, not
// a folder: it narrows whichever tree the analyst is grouped by, rather than
// rebuilding a copy of that tree under "My tickets".
//
// 🔑 BOTH the counts and the list are fetched with it (viewFilterParams), and
// the server builds both from one helper — includes/inbox_view_filter.php — so
// a badge and the list under it cannot disagree.

/** Loads the saved view filter (My tickets / Hide closed) from user preferences and repaints its UI. */
async function loadViewFilterPreference() {
    try {
        const res = await fetch(sharedApiBase() + 'system/get_user_preference.php?key=tickets_view_filter');
        const data = await res.json();
        if (data && data.success && data.value) {
            const saved = JSON.parse(data.value);
            viewFilter = { mine: !!saved.mine, hide_closed: !!saved.hide_closed };
        }
    } catch (e) { /* unreadable or absent: no filter, which is the safe default */ }
    updateViewFilterUI();
}

// "Mine" means nothing while grouped by analyst — every other analyst's folder
// would read 0. The saved choice is kept and comes back with the other groupings.
function viewFilterMineActive() {
    return viewFilter.mine && folderGrouping !== 'analyst';
}

// What an analyst folder is CALLED — "My tickets" for your own (#149). Used for
// the folder row and the list title; NOT where a real name is needed, such as
// the toast after dragging a ticket onto someone.
function analystFolderLabel(an) {
    return an.id == (window.CURRENT_ANALYST_ID || 0) ? t('tickets.folders.my_tickets') : an.name;
}

/** Returns the view filter as a query string (mine=1, hide_closed=1) for the counts and list calls. */
function viewFilterParams() {
    const p = [];
    if (viewFilterMineActive()) p.push('mine=1');
    if (viewFilter.hide_closed) p.push('hide_closed=1');
    return p.join('&');
}

/**
 * Turns one view filter option on or off, reloads the folder counts and list, and saves the choice.
 *
 * Ignores "mine" while grouped by analyst, where My tickets is a folder instead.
 */
function setViewFilter(key, value) {
    if (key !== 'mine' && key !== 'hide_closed') return;
    if (key === 'mine' && folderGrouping === 'analyst') return;
    if (viewFilter[key] === !!value) return;
    viewFilter[key] = !!value;
    updateViewFilterUI();
    loadFolderCounts();
    loadEmails();
    fetch(sharedApiBase() + 'system/set_user_preference.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ key: 'tickets_view_filter', value: JSON.stringify(viewFilter) })
    }).catch(() => {});
}

/** Repaints the view filter button, its menu controls and the chips that show which filters are on. */
function updateViewFilterUI() {
    const mine = viewFilterMineActive();
    const inAnalyst = folderGrouping === 'analyst';
    const on = mine || viewFilter.hide_closed;

    const btn = document.getElementById('viewFilterBtn');
    if (btn) btn.classList.toggle('filter-on', on);

    document.querySelectorAll('.view-filter-show .folder-group-btn').forEach(b => {
        b.classList.toggle('active', (b.dataset.mine === '1') === mine);
    });
    // Hidden, not disabled, in Analyst grouping — a greyed-out All/Mine read as
    // broken (Ed). There "My tickets" is a folder, and only Hide closed applies.
    const showSection = document.getElementById('viewFilterShowSection');
    if (showSection) showSection.hidden = inAnalyst;
    const hc = document.getElementById('viewFilterHideClosed');
    if (hc) hc.checked = viewFilter.hide_closed;

    const chips = document.getElementById('viewFilterChips');
    if (chips) {
        let html = '';
        if (mine) html += `<button type="button" class="view-filter-chip" onclick="toggleViewFilterMenu(event)">${escapeHtml(t('tickets.list.filter_mine'))}</button>`;
        if (viewFilter.hide_closed) html += `<button type="button" class="view-filter-chip" onclick="toggleViewFilterMenu(event)">${escapeHtml(t('tickets.list.filter_chip_closed'))}</button>`;
        chips.innerHTML = html;
    }
}

/** Opens or closes the view filter drop-down beside Search. */
function toggleViewFilterMenu(event) {
    if (event) event.stopPropagation();
    const menu = document.getElementById('viewFilterMenu');
    const btn = document.getElementById('viewFilterBtn');
    if (!menu) return;
    const open = !menu.classList.contains('open');
    menu.classList.toggle('open', open);
    if (btn) btn.setAttribute('aria-expanded', open ? 'true' : 'false');
}

/** Closes the view filter drop-down if it is open. */
function closeViewFilterMenu() {
    const menu = document.getElementById('viewFilterMenu');
    if (!menu || !menu.classList.contains('open')) return;
    menu.classList.remove('open');
    document.getElementById('viewFilterBtn')?.setAttribute('aria-expanded', 'false');
}

document.addEventListener('click', e => {
    if (!e.target.closest('.view-filter-wrap')) closeViewFilterMenu();
});
document.addEventListener('keydown', e => {
    if (e.key === 'Escape') closeViewFilterMenu();
});

// Search's own "Include closed tickets" (#149) — separate from the view filter,
// and ON by default: a search is usually a hunt for an old ticket.
async function loadSearchIncludeClosedPreference() {
    try {
        const res = await fetch(sharedApiBase() + 'system/get_user_preference.php?key=tickets_search_include_closed');
        const data = await res.json();
        const box = document.getElementById('searchIncludeClosed');
        if (box && data && data.success && data.value === '0') box.checked = false;
    } catch (e) { /* default stays on */ }
}

/** Saves the Search "Include closed tickets" tick as a user preference. */
function saveSearchIncludeClosed(checked) {
    fetch(sharedApiBase() + 'system/set_user_preference.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ key: 'tickets_search_include_closed', value: checked ? '1' : '0' })
    }).catch(() => {});
}

/** Returns whether Search should include closed tickets (true when the tick box is missing). */
function searchIncludeClosed() {
    const box = document.getElementById('searchIncludeClosed');
    return box ? box.checked : true;
}

/**
 * Switches the folder pane between department, analyst and team grouping, resets to All Tickets and saves the choice.
 */
async function setFolderGrouping(mode) {
    // ⚠️ A WHITELIST, so an unknown value cannot become a grouping nothing
    // renders. 'team' was added in #1566 — and it is only reachable when the
    // button is visible, which happens only once teams exist.
    if (mode !== 'department' && mode !== 'analyst' && mode !== 'team') return;
    if (mode === folderGrouping) return;
    folderGrouping = mode;

    // Reset selection back to "All Tickets" so we don't leave a stale dept/analyst filter active
    currentFilter = { type: 'all' };
    document.getElementById('emailListTitle').textContent = t('tickets.list.all_tickets');

    // Update the toggle UI
    document.querySelectorAll('.folder-group-btn').forEach(b => {
        b.classList.toggle('active', b.dataset.group === folderGrouping);
    });

    renderFolders();
    loadEmails();
    // "Mine" switches off in Analyst grouping and back on outside it (#149), so
    // the counts on screen were fetched under the other rule — fetch them again.
    updateViewFilterUI();
    if (viewFilter.mine) loadFolderCounts();

    // Persist (fire-and-forget)
    fetch(sharedApiBase() + 'system/set_user_preference.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ key: 'tickets_folder_grouping', value: folderGrouping })
    }).catch(() => {});
}

// Load data on page load
document.addEventListener('DOMContentLoaded', function() {
    loadDepartments();
    loadTicketTypes();
    const classificationReady = loadTicketClassification();
    loadTicketTeams();
    loadTicketOrigins();
    loadTicketStatuses();
    loadTicketPriorities();
    loadAnalysts();
    loadMoveCompanies();
    loadMultiSelectPanePreference();
    loadSearchIncludeClosedPreference();
    // Both the counts and the list depend on the view filter (#149), so neither
    // is fetched until it is known — otherwise the list paints unfiltered and
    // then changes under the analyst a moment later.
    // GH #218: the field switches too - whether the Department grouping exists at all
    // depends on them (applyDeptFolderRule). Fetched in parallel, so no extra wait.
    const inboxPrefsReady = Promise.all([loadFolderGroupingPreference(), loadViewFilterPreference(), classificationReady]).then(applyDeptFolderRule);
    // updateViewFilterUI again once BOTH are in: whether "Mine" applies depends
    // on the grouping, and the two preferences can arrive in either order.
    inboxPrefsReady.then(() => { updateViewFilterUI(); loadFolderCounts(); });
    initTinyMCE();
    initAttachmentHandlers();

    // Load all tickets by default - or, arriving with ?status_id=N (Watchtower's status
    // counts link here, discussion #388), All Tickets on that status: the GH #73 view,
    // with its folder opened and lit so it is plain why the list is short. tickets/index.php
    // resolves the id to the status (the folders work by name); never a name in the URL.
    const startStatus = window.TICKET_LINK_STATUS || null;
    if (startStatus) {
        expandedFolders['all'] = true;
        inboxPrefsReady.then(() => selectAllStatus(startStatus));   // loads the list itself
    } else {
        inboxPrefsReady.then(openStartFolder);
    }

    // Check for ticket_id in URL and auto-load that ticket
    const urlParams = new URLSearchParams(window.location.search);
    const ticketId = urlParams.get('ticket_id');
    if (ticketId) {
        // Small delay to ensure page is ready, then load the ticket
        setTimeout(() => loadTicketById(ticketId), 500);
    }
});

/**
 * Discussion #487: the folder Tickets opens on, chosen under Preferences -> Ticket list
 * (tickets_start_folder): All tickets (the default - what it always did), My tickets
 * (the tickets assigned to me, whatever the folders are grouped by) or Unassigned.
 */
function openStartFolder() {
    const start = window.TICKETS_START_FOLDER || 'all';
    if (start === 'mine' && window.CURRENT_ANALYST_ID) {
        currentFilter = { type: 'analyst', id: window.CURRENT_ANALYST_ID };
        document.getElementById('emailListTitle').textContent = t('tickets.folders.my_tickets');
        updateActiveFolderClasses();
    } else if (start === 'unassigned') {
        currentFilter = { type: 'unassigned' };
        document.getElementById('emailListTitle').textContent = t('tickets.list.unassigned_tickets');
        updateActiveFolderClasses();
    }
    loadEmails();
}

// Initialize attachment drag/drop and file input handlers
function initAttachmentHandlers() {
    const dropzone = document.getElementById('attachmentDropzone');
    const fileInput = document.getElementById('attachmentInput');

    if (!dropzone || !fileInput) return;

    // File input change handler
    fileInput.addEventListener('change', function(e) {
        handleFiles(e.target.files);
        fileInput.value = ''; // Reset so same file can be selected again
    });

    // Drag and drop handlers
    dropzone.addEventListener('dragover', function(e) {
        e.preventDefault();
        e.stopPropagation();
        dropzone.classList.add('dragover');
    });

    dropzone.addEventListener('dragleave', function(e) {
        e.preventDefault();
        e.stopPropagation();
        dropzone.classList.remove('dragover');
    });

    dropzone.addEventListener('drop', function(e) {
        e.preventDefault();
        e.stopPropagation();
        dropzone.classList.remove('dragover');
        handleFiles(e.dataTransfer.files);
    });

    // Click on dropzone to open file browser
    dropzone.addEventListener('click', function(e) {
        if (e.target.tagName !== 'A') {
            fileInput.click();
        }
    });
}

// Handle selected files
function handleFiles(files) {
    for (let i = 0; i < files.length; i++) {
        const file = files[i];
        // Check if file already added
        if (!emailAttachments.some(a => a.name === file.name && a.size === file.size)) {
            emailAttachments.push(file);
        }
    }
    renderAttachments();
}

// ===== From Files in the reply box (GH #397) =================================
// A file already in Files, sent WITH the email as an ordinary attachment. Unlike a note
// (where a link can stay in Files' hands) an email leaves FreeITSM, so it is always a
// copy - fetched through api/files/download.php, which checks the person holds Download
// on the folder and audits it, exactly as if they had downloaded it and attached it by
// hand. It then joins emailAttachments like a file from the computer, so sending, the
// Sent copy and the ticket's record of it are unchanged. The picker offers only files
// the person can download.

/** Shows the From Files link to someone who can open Files, on a ticket. */
function syncReplyFromFiles() {
    const wrap = document.getElementById('replyFromFilesWrap');
    if (wrap) wrap.hidden = !(window.TICKET_SAVE_TO_FILES && window.FilesPicker && currentEmail);
}

/** Opens the Files picker; the pick is fetched and added to the email's attachments. */
function replyFromFiles() {
    if (!window.FilesPicker || !currentEmail) return;
    window.FilesPicker.open({
        mode: 'copy',
        title: t('tickets.reply_modal.from_files_title'),
        copyLabel: t('tickets.reply_modal.from_files_attach'),
        copyTip: t('tickets.reply_modal.from_files_attach_tip'),
        parentType: 'ticket', parentId: Number(currentEmail.ticket_id),
        onPick: (itemId, how, name, picked) => addReplyFromFiles(itemId, name, picked)
    });
}

/** Fetches a Files item and adds it to the email's attachments, as a File. */
async function addReplyFromFiles(itemId, name, picked) {
    try {
        const r = await fetch(`../api/files/download.php?id=${Number(itemId)}`, { credentials: 'same-origin' });
        // A refusal comes back as JSON; a file always as application/octet-stream.
        if (!r.ok || (r.headers.get('Content-Type') || '').includes('json')) throw new Error('refused');
        const blob = await r.blob();
        handleFiles([new File([blob], name, { type: (picked && picked.mime) || '' })]);
    } catch (e) {
        showToast(t('tickets.reply_modal.from_files_failed'), 'error');
    }
}

// Render attachment list
function renderAttachments() {
    const list = document.getElementById('attachmentList');
    if (!list) return;

    if (emailAttachments.length === 0) {
        list.innerHTML = '';
        return;
    }

    list.innerHTML = emailAttachments.map((file, index) => `
        <div class="attachment-item">
            <div class="attachment-info">
                <span class="attachment-icon">${getFileIcon(file.name)}</span>
                <span class="attachment-name">${escapeHtml(file.name)}</span>
                <span class="attachment-size">(${formatFileSize(file.size)})</span>
            </div>
            <button class="attachment-remove" onclick="removeAttachment(${index})" title="Remove">&times;</button>
        </div>
    `).join('');
}

// Remove attachment by index
function removeAttachment(index) {
    emailAttachments.splice(index, 1);
    renderAttachments();
}

// Get file icon based on extension
function getFileIcon(filename) {
    const ext = filename.split('.').pop().toLowerCase();
    const icons = {
        'pdf': '📄',
        'doc': '📝', 'docx': '📝',
        'xls': '📊', 'xlsx': '📊',
        'ppt': '📽️', 'pptx': '📽️',
        'jpg': '🖼️', 'jpeg': '🖼️', 'png': '🖼️', 'gif': '🖼️', 'bmp': '🖼️',
        'zip': '📦', 'rar': '📦', '7z': '📦',
        'txt': '📃',
        'html': '🌐', 'htm': '🌐',
        'mp3': '🎵', 'wav': '🎵',
        'mp4': '🎬', 'avi': '🎬', 'mov': '🎬'
    };
    return icons[ext] || '📎';
}

// Format file size
function formatFileSize(bytes) {
    if (bytes === 0) return '0 Bytes';
    const k = 1024;
    const sizes = ['Bytes', 'KB', 'MB', 'GB'];
    const i = Math.floor(Math.log(bytes) / Math.log(k));
    return parseFloat((bytes / Math.pow(k, i)).toFixed(1)) + ' ' + sizes[i];
}

// Initialize TinyMCE editor
function initTinyMCE() {
    // Match the editor chrome + content area to the active palette. TinyMCE ships
    // its own skins (the editor renders in an iframe), so we use the bundled
    // oxide-dark UI skin + dark content CSS rather than CSS overrides. Switching
    // palette reloads the page, so this runs fresh with the right data-theme.
    // The palette declares its own light/dark mode (Theme::THEMES in
    // includes/theme.php), surfaced as data-theme-mode on <html>. TinyMCE ships
    // only a light + a dark skin, so we pick by mode — any new palette (e.g.
    // "Miami Techno") works with no change here, just its registry mode.
    const isDark = (document.documentElement.getAttribute('data-theme-mode') || 'light') === 'dark';

    tinymce.init({
        // Plugins and skins load without the page's ?v=, so a browser could pair a new
        // editor with old cached plugins after an update. TinyMCE's own version stamps them.
        cache_suffix: '?v=' + tinymce.majorVersion + '.' + tinymce.minorVersion,
        selector: '#emailBody',
        license_key: 'gpl',
        height: 440,   // was 350: the Message label row and the To/Cc label rows were removed to give it this room (2.10.0)
        menubar: false,
        skin: isDark ? 'oxide-dark' : 'oxide',
        content_css: isDark ? 'dark' : 'default',
        plugins: [
            'advlist', 'autolink', 'lists', 'link', 'image', 'charmap', 'preview',
            'anchor', 'searchreplace', 'visualblocks', 'code', 'fullscreen',
            'insertdatetime', 'media', 'table', 'help', 'wordcount'
        ],
        toolbar: 'undo redo | blocks | ' +
            'bold italic forecolor backcolor | alignleft aligncenter ' +
            'alignright alignjustify | bullist numlist outdent indent | ' +
            'link | removeformat | help',
        // 14px on desktop; 16px on touch devices (pointer: coarse) so iOS Safari
        // doesn't auto-zoom when you tap into the reply/forward editor on a phone
        // — the same <16px focus-zoom that broke the note sheet. Mouse users
        // (pointer: fine) are unchanged.
        content_style: 'body { font-family: Segoe UI, Tahoma, Geneva, Verdana, sans-serif; font-size: 14px; } @media (pointer: coarse) { body { font-size: 16px; } }',
        extended_valid_elements: 'div[style|data-reply-marker|data-signature]',
        // GH #467: the folder icon beside the Link dialog's URL browses Knowledge. A reply goes
        // to the requester, so on a ticket it lists only what THEY can read in the portal and
        // inserts the full portal address; sending it records the article on the ticket.
        ...(ticketModuleOn('knowledge') && typeof kbOpenArticleLinkPicker === 'function' ? {
            file_picker_types: 'file',
            file_picker_callback: (callback, value, meta) => {
                const tid = currentEmail && currentEmail.ticket_id;
                kbOpenArticleLinkPicker(emailEditor, callback, meta, tid ? {
                    searchUrl: q => API_BASE + 'ticket_articles.php?pick=1&for=requester&ticket_id=' + encodeURIComponent(tid) + '&q=' + encodeURIComponent(q),
                    href: article => article.url
                } : {
                    api: '../api/knowledge/',
                    href: article => new URL('../knowledge/?article=' + article.id, location.href).href
                });
            }
        } : {}),
        /** Keeps a reference to the TinyMCE editor in emailEditor once it is created. */
        setup: function(editor) {
            emailEditor = editor;
            // GH #563: typing, pasting or a toolbar command (a template inserted is
            // one) makes the reply worth keeping. setContent() fires none of these, so
            // opening the window, the signature and a restored draft do not count.
            editor.on('input paste ExecCommand', markReplyDraftDirty);
        }
    });
}

// Load departments (filtered by team membership)
async function loadDepartments() {
    try {
        // Use get_my_departments.php which filters based on team membership
        const response = await fetch(API_BASE + 'get_my_departments.php');
        const data = await response.json();

        if (data.success) {
            // Already filtered by API based on team membership
            departments = data.departments;
        }
    } catch (error) {
        console.error('Error loading departments:', error);
    }
}

// Load ticket types
async function loadTicketTypes() {
    try {
        const response = await fetch(API_BASE + 'get_ticket_types.php');
        const data = await response.json();

        if (data.success) {
            ticketTypes = data.ticket_types.filter(t => t.is_active);
            // Present only in the consolidated view (#1554).
            ticketTypesByCompany = data.by_company
                ? Object.fromEntries(Object.entries(data.by_company)
                    .map(([k, v]) => [k, (v || []).filter(t => t.is_active)]))
                : null;
        }
    } catch (error) {
        console.error('Error loading ticket types:', error);
    }
}

/**
 * The teams a ticket can be handed to (#1566).
 *
 * ⚠️ EMPTY IS THE NORMAL CASE. A fresh install has no teams at all, and teams
 * are entirely opt-in — so an install that does not use them must see no team
 * picker and no team folder grouping, with nothing to switch off. Same rule the
 * company switcher follows: it renders nothing until a second company exists.
 */
async function loadTicketTeams() {
    try {
        const response = await fetch(API_BASE + 'get_teams.php');
        const data = await response.json();
        if (data.success) {
            ticketTeams = (data.teams || []).filter(t => t.is_active === undefined || t.is_active);
            // Reveal the Team folder grouping only once we know teams exist.
            const btn = document.getElementById('folderGroupTeamBtn');
            if (btn) btn.hidden = ticketTeams.length === 0;
            // ⚠️ If the saved preference is 'team' but the teams have since been
            // deleted, fall back rather than rendering an empty, unreachable
            // folder list with no visible way back to it.
            if (!ticketTeams.length && folderGrouping === 'team') {
                folderGrouping = 'department';
                loadFolderCounts();
            }
        }
    } catch (error) {
        // Left empty on failure, which hides the picker. That is the safe
        // direction: a dropdown that cannot list the teams is worse than none.
        console.error('Error loading teams:', error);
    }
}

/**
 * GH #218: is the Department field shown for this ticket's company? Per ticket, like
 * the category switches - a board of several companies can show it on one ticket and
 * hide it on the next. Anything unknown counts as shown: a switch that failed to load
 * must never hide a field.
 */
function deptShownFor(email) {
    // TRAP: keyed on classificationByCompany, NOT allCompaniesView. The per-company
    // settings only arrive in the all-companies view, and they are loaded before the
    // folder rule runs - allCompaniesView is set later, by loadEmails(), and never in
    // table mode. Gating on it answered for the active company alone.
    const s = (classificationByCompany && email)
        ? (classificationByCompany[ticketCompanyId(email)] || classificationByCompany[String(ticketCompanyId(email))] || ticketClassification)
        : ticketClassification;
    return !s || s.department !== false;
}

/**
 * GH #218: when every company on the board hides Department, the Department folder
 * grouping has nothing to group by - so its button goes, and an analyst grouped by
 * department sees the Analyst grouping instead. In memory only: the saved preference
 * is untouched, so it returns if Department is shown again. The same idea as
 * loadTicketTeams() dropping back from a team grouping once the teams are gone.
 */
function applyDeptFolderRule() {
    const shown = deptShownAnywhere();
    const btn = document.querySelector('.folder-group-btn[data-group="department"]');
    if (btn) btn.hidden = !shown;
    if (!shown && folderGrouping === 'department') {
        folderGrouping = 'analyst';
        document.querySelectorAll('.folder-group-btn[data-group]').forEach(b => b.classList.toggle('active', b.dataset.group === folderGrouping));
    }
}

/**
 * GH #218: for controls that act on many tickets at once (the bulk button, the
 * right-click menu, the department folders, the column): shown when ANY company on
 * the board shows Department. Per-ticket screens use deptShownFor().
 */
function deptShownAnywhere() {
    // Not gated on allCompaniesView - see the TRAP in deptShownFor().
    if (classificationByCompany) return Object.values(classificationByCompany).some(s => !s || s.department !== false);
    return !ticketClassification || ticketClassification.department !== false;
}

// Load the classification lists and the three switches (#1540) — one request,
// because a form that had the categories but not the switches could briefly
// render a field the settings say to hide.
async function loadTicketClassification() {
    try {
        const response = await fetch(API_BASE + 'get_ticket_classification.php');
        const data = await response.json();
        if (data.success) {
            ticketCategories      = data.categories || [];
            ticketResolutionCodes = data.resolution_codes || [];
            ticketClassification  = data.settings || ticketClassification;
            ticketCategoryPicker  = data.category_picker === 'levels' ? 'levels' : 'list';   // GH #549
            // Consolidated view (#1554): the categories AND the three switches
            // are both per-company answers, so both travel per company.
            ticketCategoriesByCompany = data.by_company || null;
            ticketCodesByCompany      = data.codes_by_company || null;
            classificationByCompany   = data.settings_by_company || null;
        }
    } catch (error) {
        console.error('Error loading ticket classification:', error);
    }
}

// Categories on offer for one ticket type. A category with no type is offered
// whatever the type is; one tied to a type is offered only on that type.
// The tie lives on the ROOT, so `effective_type_id` is what to compare - a
// sub-category has none of its own.
function categoriesForType(typeId, email) {
    const t = (typeId === '' || typeId === null || typeId === undefined) ? null : Number(typeId);
    // The TICKET's company in the consolidated view (#1554), the page's otherwise.
    const source = listForTicket(ticketCategoriesByCompany, ticketCategories, email);
    return source.filter(c => c.effective_type_id === null || c.effective_type_id === t);
}

// Options for a category picker, indented so the tree reads as a tree.
// `selectedId` is always included even when the type filter would drop it -
// a ticket already carrying a category must never render as blank, or the next
// save silently clears a value nobody chose to clear.
function categoryOptionsFor(typeId, selectedId, email) {
    const sel = selectedId === '' || selectedId === null || selectedId === undefined ? null : Number(selectedId);
    const list = categoriesForType(typeId, email);
    if (sel !== null && !list.some(c => c.id === sel)) {
        const missing = listForTicket(ticketCategoriesByCompany, ticketCategories, email).find(c => c.id === sel);
        if (missing) list.unshift(missing);
    }
    return list.map(c => {
        const indent = '  '.repeat(Math.max(0, (c.depth || 1) - 1));
        const prefix = (c.depth || 1) > 1 ? '└ ' : '';
        // data-depth: what category-cascade.js reads the tree from (GH #549).
        return `<option value="${c.id}" data-depth="${Number(c.depth || 1)}" ${sel === c.id ? 'selected' : ''}>${indent}${prefix}${escapeHtml(c.name)}</option>`;
    }).join('');
}

// Load ticket origins
async function loadTicketOrigins() {
    try {
        const response = await fetch(API_BASE + 'get_ticket_origins.php');
        const data = await response.json();

        if (data.success) {
            ticketOrigins = data.origins.filter(o => o.is_active);
            ticketOriginsByCompany = data.by_company
                ? Object.fromEntries(Object.entries(data.by_company)
                    .map(([k, v]) => [k, (v || []).filter(o => o.is_active)]))
                : null;
        }
    } catch (error) {
        console.error('Error loading ticket origins:', error);
    }
}

// Load the companies this analyst can move tickets into (multi-company installs only).
async function loadMoveCompanies() {
    try {
        const response = await fetch('../api/system/get_tenants.php?accessible=1');
        const data = await response.json();
        if (data.success) {
            moveCompanies = data.companies || [];
            // Multi-company UI only appears once there's more than one company in total.
            isMultiCompany = moveCompanies.length > 1;
        }
    } catch (error) {
        moveCompanies = [];
        isMultiCompany = false;
    }
}

// Dismiss the wrong-company banner, and remember it on the ticket so it does
// not come back for the same suggestion (GH #228). The banner goes at once; a
// failure to remember only means it returns next time, so it is said, not fatal.
async function dismissCompanyWarning(btn, suggestedId) {
    const banner = btn.closest('.wrong-company-banner');
    if (banner) banner.remove();
    if (!currentEmail) return;
    try {
        const res = await fetch(API_BASE + 'dismiss_company_warning.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ ticket_id: currentEmail.ticket_id, suggested_id: suggestedId })
        });
        const data = await res.json();
        if (!data.success) {
            showToast(data.error === 'not_ready' ? t('tickets.reading_pane.wrong_company_dismiss_not_ready') : (data.error || ''), 'error');
        }
    } catch (e) { /* the banner is gone for now; it returns on the next open */ }
}

// Move the current ticket to another company. targetId optional (used by the
// wrong-company banner's quick-move); otherwise read from the Company dropdown.
async function moveTicketCompany(targetId) {
    if (!currentEmail) return;
    const id = targetId || (document.getElementById('companySelect') || {}).value;
    if (!id) return;
    try {
        const res = await fetch(API_BASE + 'move_ticket_to_company.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ ticket_id: currentEmail.ticket_id, tenant_id: parseInt(id, 10) })
        });
        const data = await res.json();
        if (data.success) {
            showToast(data.message || 'Ticket moved', 'success');
            currentEmail.tenant_id = parseInt(id, 10);
            // Moving may take the ticket out of the active-company view, so refresh.
            loadFolderCounts();
            loadEmails();
            selectEmail(currentEmail.id, {refresh: true}); // refresh the company field + banner
        } else {
            showToast('Could not move ticket: ' + (data.error || 'unknown error'), 'error');
        }
    } catch (e) {
        showToast(window.t('tickets.inbox_ui.failed_to_move_ticket'), 'error');
    }
}

// Load ticket statuses (active only) for the reading-pane Status dropdown
async function loadTicketStatuses() {
    try {
        const response = await fetch(API_BASE + 'get_ticket_statuses.php');
        const data = await response.json();

        if (data.success) {
            ticketStatuses = data.statuses.filter(s => s.is_active);
        }
    } catch (error) {
        console.error('Error loading ticket statuses:', error);
    }
}

// Load ticket priorities (active only) for the reading-pane Priority dropdown
async function loadTicketPriorities() {
    try {
        const response = await fetch(API_BASE + 'get_ticket_priorities.php');
        const data = await response.json();

        if (data.success) {
            ticketPriorities = data.priorities.filter(p => p.is_active);
            ticketPrioritiesByCompany = data.by_company
                ? Object.fromEntries(Object.entries(data.by_company)
                    .map(([k, v]) => [k, (v || []).filter(p => p.is_active)]))
                : null;
        }
    } catch (error) {
        console.error('Error loading ticket priorities:', error);
    }
}

// Load analysts
async function loadAnalysts() {
    try {
        const response = await fetch(API_BASE + 'get_analysts.php?with_access=1');
        const data = await response.json();

        if (data.success) {
            analysts = data.analysts.filter(a => a.is_active);
            analystsMultiCompany = !!data.multi_company;
            // GH #244: every analyst's address, leavers included - see correspondentAddress().
            analystEmails = new Set(data.analysts.map(a => String(a.email || '').trim().toLowerCase()).filter(Boolean));
        }
    } catch (error) {
        console.error('Error loading analysts:', error);
    }
}

// Load folder counts
async function loadFolderCounts() {
    try {
        const vf = viewFilterParams();   // #149 — the badges obey the same filter as the list
        const response = await fetch(API_BASE + 'get_ticket_counts.php' + (vf ? '?' + vf : ''));
        const data = await response.json();

        if (data.success) {
            folderCounts = data;
            renderFolders();
        }
    } catch (error) {
        console.error('Error loading folder counts:', error);
    }
}

// Render folder structure. Branches on folderGrouping (department vs analyst).
function renderFolders() {
    const folderListEl = document.getElementById('folderList');

    let html = '';

    // All Tickets folder (GH #73) — expandable, with a count per status, exactly
    // as departments and analysts already are.
    //
    // 🔑 The counts were ALREADY being sent: get_ticket_counts.php has returned
    // `overall_statuses` all along and nothing consumed it. It is scoped by the
    // same $ttSql as total_count, so the children sum to the parent rather than
    // being a second, differently-filtered count that quietly disagrees.
    //
    // The leading 📁/📂 comes from CSS on .folder-item and now earns its place
    // here: on this row it is the expand indicator, the same as on a department.
    const allExpanded  = !!expandedFolders['all'];
    const allStatusMap = folderCounts.overall_statuses || {};
    html += `
        <div class="folder-item ${allExpanded ? 'expanded' : ''} ${currentFilter.type === 'all' ? 'active' : ''}"
             data-folder-key="all" onclick="toggleFolder('all', null, { kind: 'all' })">
            <div class="folder-name">
                <span class="folder-icon">📬</span>
                <span>${escapeHtml(t('tickets.list.all_tickets'))}</span>
            </div>
            <span class="folder-count">${folderCounts.total_count || 0}</span>
        </div>
    `;
    html += `<div class="subfolder-group ${allExpanded ? 'expanded' : ''}"><div class="subfolder-group-inner">`;
    (folderCounts.statuses || []).forEach(s => {
        const status = s.name;
        const count  = allStatusMap[status] || 0;
        const subActive = currentFilter.type === 'all_status' && currentFilter.status === status;
        html += `
            <div class="subfolder-item drop-zone ${subActive ? 'active' : ''} ${count === 0 ? 'empty' : ''}"
                 data-drop-type="all_status" data-status="${escapeHtml(status)}">
                <span>${escapeHtml(status)}</span>
                <span class="folder-count">${count}</span>
            </div>
        `;
    });
    html += `</div></div>`;

    // Unassigned folder — semantics depend on grouping mode (no department vs no
    // analyst), and so, therefore, do its status children: the folder is drawn
    // once but answers a different question in each mode, so the counts come from
    // a different map. Both are scoped exactly as their own total is.
    // #1566 adds a third answer: in team grouping it means "no team yet". No new
    // idea to explain — the word already changes meaning with the toggle.
    const unassignedCount = folderGrouping === 'analyst'
        ? (folderCounts.unassigned_analyst_count || 0)
        : folderGrouping === 'team'
            ? (folderCounts.unassigned_team_count || 0)
            : (folderCounts.unassigned_count || 0);
    // ⚠️ No per-status breakdown for the team case yet, so the children read 0
    // rather than borrowing the department map — which would show numbers that
    // do not add up to the parent. An honest 0 beats a confident wrong number.
    const unassignedStatusMap = folderGrouping === 'analyst'
        ? (folderCounts.unassigned_analyst_statuses || {})
        : folderGrouping === 'team'
            ? {}
            : (folderCounts.unassigned_statuses || {});
    const unassignedExpanded = !!expandedFolders['unassigned'];
    html += `
        <div class="folder-item drop-zone ${unassignedExpanded ? 'expanded' : ''} ${currentFilter.type === 'unassigned' ? 'active' : ''}"
             data-drop-type="unassigned" onclick="toggleFolder('unassigned', null, { kind: 'unassigned' })">
            <div class="folder-name">
                <span class="folder-icon">⚠️</span>
                <span>${escapeHtml(t('tickets.list.unassigned'))}</span>
            </div>
            <span class="folder-count">${unassignedCount}</span>
        </div>
    `;
    html += `<div class="subfolder-group ${unassignedExpanded ? 'expanded' : ''}"><div class="subfolder-group-inner">`;
    (folderCounts.statuses || []).forEach(s => {
        const status = s.name;
        const count  = unassignedStatusMap[status] || 0;
        const subActive = currentFilter.type === 'unassigned_status' && currentFilter.status === status;
        html += `
            <div class="subfolder-item drop-zone ${subActive ? 'active' : ''} ${count === 0 ? 'empty' : ''}"
                 data-drop-type="unassigned_status" data-status="${escapeHtml(status)}">
                <span>${escapeHtml(status)}</span>
                <span class="folder-count">${count}</span>
            </div>
        `;
    });
    html += `</div></div>`;

    html += '<div class="folder-divider"></div>';

    if (folderGrouping === 'analyst') {
        // "My tickets" (#149): your own folder is MOVED to the top under that
        // name, not copied — listed twice, it would carry the same count twice.
        // It stays an ordinary analyst folder underneath (same data-analyst-id),
        // so drag-to-assign, status children and the active highlight all work
        // unchanged. Anyone not in the list (an inactive account) sees no pin.
        const myId = window.CURRENT_ANALYST_ID || 0;
        const all = folderCounts.analysts || [];
        const me = all.find(a => a.id == myId);
        const analysts = me ? [me, ...all.filter(a => a !== me)] : all;
        analysts.forEach(an => {
            const isMe = an === me;
            const folderKey = `analyst_${an.id}`;
            const isExpanded = expandedFolders[folderKey];
            const isActive = currentFilter.type === 'analyst' && currentFilter.id == an.id;

            html += `
                <div class="folder-item drop-zone ${isExpanded ? 'expanded' : ''} ${isActive ? 'active' : ''}"
                     data-drop-type="analyst" data-analyst-id="${an.id}"
                     onclick="toggleFolder('${folderKey}', ${an.id}, { kind: 'analyst' })">
                    <div class="folder-name">
                        <span class="folder-icon">${isMe ? '🙋' : '👤'}</span>
                        <span>${escapeHtml(analystFolderLabel(an))}</span>
                        ${an.no_tickets_access ? `<span class="folder-warn" title="${escapeHtml(t('tickets.folders.no_access_hint'))}">${escapeHtml(t('tickets.folders.no_access'))}</span>` : ''}
                    </div>
                    <span class="folder-count">${an.count}</span>
                </div>
            `;

            html += `<div class="subfolder-group ${isExpanded ? 'expanded' : ''}"><div class="subfolder-group-inner">`;
            const statuses = (folderCounts.statuses || []).map(s => s.name);
            statuses.forEach(status => {
                const count = (an.statuses || {})[status] || 0;
                const subActive = currentFilter.type === 'analyst_status' && currentFilter.analyst_id == an.id && currentFilter.status === status;
                html += `
                    <div class="subfolder-item drop-zone ${subActive ? 'active' : ''} ${count === 0 ? 'empty' : ''}"
                         data-drop-type="analyst_status" data-analyst-id="${an.id}" data-status="${escapeHtml(status)}">
                        <span>${escapeHtml(status)}</span>
                        <span class="folder-count">${count}</span>
                    </div>
                `;
            });
            html += `</div></div>`;
            if (isMe && analysts.length > 1) html += '<div class="folder-divider"></div>';
        });
    } else if (folderGrouping === 'team') {
        // One folder per team (#1566). Teams that own no tickets are still listed,
        // so an empty queue is visibly empty rather than absent — "is anything
        // waiting for Infrastructure?" is a question you should be able to answer
        // by looking, not by noticing something missing.
        (folderCounts.teams || []).forEach(tm => {
            const folderKey = `team_${tm.id}`;
            const isExpanded = expandedFolders[folderKey];
            const isActive = currentFilter.type === 'team' && currentFilter.id == tm.id;

            html += `
                <div class="folder-item drop-zone ${isExpanded ? 'expanded' : ''} ${isActive ? 'active' : ''}"
                     data-drop-type="team" data-team-id="${tm.id}"
                     onclick="toggleFolder('${folderKey}', ${tm.id}, { kind: 'team' })">
                    <div class="folder-name">
                        <span class="folder-icon">👥</span>
                        <span>${escapeHtml(tm.name)}</span>
                    </div>
                    <span class="folder-count">${tm.count}</span>
                </div>
            `;

            html += `<div class="subfolder-group ${isExpanded ? 'expanded' : ''}"><div class="subfolder-group-inner">`;
            (folderCounts.statuses || []).map(s => s.name).forEach(status => {
                const count = (tm.statuses || {})[status] || 0;
                const subActive = currentFilter.type === 'team_status' && currentFilter.team_id == tm.id && currentFilter.status === status;
                html += `
                    <div class="subfolder-item drop-zone ${subActive ? 'active' : ''} ${count === 0 ? 'empty' : ''}"
                         data-drop-type="team_status" data-team-id="${tm.id}" data-status="${escapeHtml(status)}">
                        <span>${escapeHtml(status)}</span>
                        <span class="folder-count">${count}</span>
                    </div>
                `;
            });
            html += `</div></div>`;
        });
    } else if (folderCounts.departments) {
        folderCounts.departments.forEach(dept => {
            const folderKey = `dept_${dept.id}`;
            const isExpanded = expandedFolders[folderKey];
            const isActive = currentFilter.type === 'department' && currentFilter.id == dept.id;

            html += `
                <div class="folder-item drop-zone ${isExpanded ? 'expanded' : ''} ${isActive ? 'active' : ''}"
                     data-drop-type="department" data-dept-id="${dept.id}"
                     onclick="toggleFolder('${folderKey}', ${dept.id}, { kind: 'department' })">
                    <div class="folder-name">
                        <span class="folder-icon"></span>
                        <span>${escapeHtml(dept.name)}</span>
                    </div>
                    <span class="folder-count">${dept.count}</span>
                </div>
            `;

            html += `<div class="subfolder-group ${isExpanded ? 'expanded' : ''}"><div class="subfolder-group-inner">`;
            const statuses = (folderCounts.statuses || []).map(s => s.name);
            statuses.forEach(status => {
                const count = dept.statuses[status] || 0;
                const subActive = currentFilter.type === 'dept_status' && currentFilter.dept_id == dept.id && currentFilter.status === status;
                html += `
                    <div class="subfolder-item drop-zone ${subActive ? 'active' : ''} ${count === 0 ? 'empty' : ''}"
                         data-drop-type="dept_status" data-dept-id="${dept.id}" data-status="${escapeHtml(status)}">
                        <span>${escapeHtml(status)}</span>
                        <span class="folder-count">${count}</span>
                    </div>
                `;
            });
            html += `</div></div>`;
        });
    }

    html += '<div class="folder-divider"></div>';

    // Snoozed folder (#933) — tickets that have left the queue until their time
    // comes. Pinned above Trash: both are "not in the working queue", and this is
    // the one you actually visit. Not a drop target, because dropping a ticket
    // here would have to invent a wake time.
    html += `
        <div class="folder-item ${currentFilter.type === 'snoozed' ? 'active' : ''}" data-folder-key="snoozed"
             onclick="selectFolder('snoozed')">
            <div class="folder-name">
                <span class="folder-icon">🌙</span>
                <span>${escapeHtml(t('tickets.list.snoozed'))}</span>
            </div>
            <span class="folder-count">${folderCounts.snoozed_count || 0}</span>
        </div>
    `;

    // Trash folder — soft-deleted tickets, restorable. Pinned to the bottom.
    // It's a drop target (drag a ticket here to trash it) and has its own
    // right-click menu (Empty trash).
    html += `
        <div class="folder-item drop-zone ${currentFilter.type === 'trash' ? 'active' : ''}" data-folder-key="trash" data-drop-type="trash"
             onclick="selectFolder('trash')" oncontextmenu="openTrashContextMenu(event)">
            <div class="folder-name">
                <span class="folder-icon">🗑️</span>
                <span>${escapeHtml(t('tickets.list.trash'))}</span>
            </div>
            <span class="folder-count">${folderCounts.trash_count || 0}</span>
        </div>
    `;

    folderListEl.innerHTML = html;

    // Wire drag-and-drop on freshly rendered folder rows
    attachFolderDropHandlers();
}

// Update only the .active class on existing folder/subfolder rows — does NOT rebuild
// the folder list. Used by selection paths so the .subfolder-group expand transition
// (which requires the element to persist) actually fires.
function updateActiveFolderClasses() {
    const list = document.getElementById('folderList');
    if (!list) return;
    list.querySelectorAll('.folder-item, .subfolder-item').forEach(el => el.classList.remove('active'));

    if (currentFilter.type === 'unassigned_status') {
        const sel = `.subfolder-item[data-drop-type="unassigned_status"][data-status="${CSS.escape(currentFilter.status)}"]`;
        list.querySelector(sel)?.classList.add('active');
    } else if (currentFilter.type === 'all_status') {
        const sel = `.subfolder-item[data-drop-type="all_status"][data-status="${CSS.escape(currentFilter.status)}"]`;
        list.querySelector(sel)?.classList.add('active');
    } else if (currentFilter.type === 'all') {
        list.querySelector('[data-folder-key="all"]')?.classList.add('active');
    } else if (currentFilter.type === 'unassigned') {
        list.querySelector('[data-drop-type="unassigned"]')?.classList.add('active');
    } else if (currentFilter.type === 'department') {
        list.querySelector(`[data-drop-type="department"][data-dept-id="${currentFilter.id}"]`)
            ?.classList.add('active');
    } else if (currentFilter.type === 'dept_status') {
        const sel = `.subfolder-item[data-dept-id="${currentFilter.dept_id}"][data-status="${CSS.escape(currentFilter.status)}"]`;
        list.querySelector(sel)?.classList.add('active');
    } else if (currentFilter.type === 'team') {
        list.querySelector(`[data-drop-type="team"][data-team-id="${currentFilter.id}"]`)
            ?.classList.add('active');
    } else if (currentFilter.type === 'team_status') {
        const sel = `.subfolder-item[data-team-id="${currentFilter.team_id}"][data-status="${CSS.escape(currentFilter.status)}"]`;
        list.querySelector(sel)?.classList.add('active');
    } else if (currentFilter.type === 'analyst') {
        list.querySelector(`[data-drop-type="analyst"][data-analyst-id="${currentFilter.id}"]`)
            ?.classList.add('active');
    } else if (currentFilter.type === 'analyst_status') {
        const sel = `.subfolder-item[data-analyst-id="${currentFilter.analyst_id}"][data-status="${CSS.escape(currentFilter.status)}"]`;
        list.querySelector(sel)?.classList.add('active');
    } else if (currentFilter.type === 'snoozed') {
        list.querySelector('[data-folder-key="snoozed"]')?.classList.add('active');
    } else if (currentFilter.type === 'trash') {
        list.querySelector('[data-folder-key="trash"]')?.classList.add('active');
    }
}

// Toggle folder expansion. Works for both department and analyst folders.
// opts.kind — 'department' (default) or 'analyst'
// opts.selectAfter — if false, don't change the active filter/view (used by drag hover)
// opts.forceExpand — if true, only expand (no toggle), used by drag hover
function toggleFolder(folderId, groupId, opts = {}) {
    const { selectAfter = true, forceExpand = false, kind = 'department' } = opts;
    const wasExpanded = !!expandedFolders[folderId];
    let willBeExpanded;
    if (forceExpand) {
        if (wasExpanded) return;
        willBeExpanded = true;
    } else {
        willBeExpanded = !wasExpanded;
    }
    expandedFolders[folderId] = willBeExpanded;

    // Targeted class flip on the existing nodes so the CSS grid-row transition fires.
    const list = document.getElementById('folderList');
    // ⚠️ The All Tickets row is found by its folder-key: unlike a department or
    // an analyst it has no id and is not a drop target, so the generic
    // [data-drop-type][data-id] lookup below cannot see it.
    let folderRow;
    if (kind === 'all') {
        folderRow = list?.querySelector('.folder-item[data-folder-key="all"]');
    } else if (kind === 'unassigned') {
        folderRow = list?.querySelector('.folder-item[data-drop-type="unassigned"]');
    } else {
        const dataAttr = kind === 'analyst' ? 'data-analyst-id'
                       : kind === 'team'    ? 'data-team-id'
                       : 'data-dept-id';
        folderRow = list?.querySelector(`.folder-item[data-drop-type="${kind}"][${dataAttr}="${groupId}"]`);
    }
    const subGroup = folderRow?.nextElementSibling;
    folderRow?.classList.toggle('expanded', willBeExpanded);
    if (subGroup && subGroup.classList.contains('subfolder-group')) {
        subGroup.classList.toggle('expanded', willBeExpanded);
    }

    if (selectAfter) {
        if (kind === 'unassigned') {
            currentFilter = { type: 'unassigned' };
            document.getElementById('emailListTitle').textContent = t('tickets.list.unassigned_tickets');
        } else if (kind === 'all') {
            // Clicking All Tickets still selects All Tickets, exactly as before.
            // Expanding is additive: it must not change what you are looking at.
            currentFilter = { type: 'all' };
            document.getElementById('emailListTitle').textContent = t('tickets.list.all_tickets');
        } else if (kind === 'analyst') {
            currentFilter = { type: 'analyst', id: groupId };
            const an = folderCounts.analysts?.find(a => a.id == groupId);
            document.getElementById('emailListTitle').textContent = an ? analystFolderLabel(an) : 'Analyst';
        } else if (kind === 'team') {
            // ⚠️ WITHOUT THIS BRANCH a team folder falls through to the
            // department case below and filters by department_id = <team id>.
            // Two different id spaces, so it silently returns the wrong list —
            // the folder said 2 and the list showed 0, which is precisely the
            // count-disagrees-with-list class of bug this file already carries
            // scars from. Caught by driving the real page.
            currentFilter = { type: 'team', id: groupId };
            const tm = folderCounts.teams?.find(x => x.id == groupId);
            document.getElementById('emailListTitle').textContent = tm ? tm.name : 'Team';
        } else {
            currentFilter = { type: 'department', id: groupId };
            const dept = folderCounts.departments?.find(d => d.id == groupId);
            document.getElementById('emailListTitle').textContent = dept ? dept.name : 'Department';
        }
        updateActiveFolderClasses();
        loadEmails();
    }
}

// Select folder
function selectFolder(type, id = null) {
    if (type === 'all') {
        currentFilter = { type: 'all' };
        document.getElementById('emailListTitle').textContent = t('tickets.list.all_tickets');
    } else if (type === 'unassigned') {
        currentFilter = { type: 'unassigned' };
        document.getElementById('emailListTitle').textContent = t('tickets.list.unassigned_tickets');
    } else if (type === 'department') {
        currentFilter = { type: 'department', id: id };
        const dept = folderCounts.departments.find(d => d.id == id);
        document.getElementById('emailListTitle').textContent = dept ? dept.name : t('tickets.folders.group_department');
    } else if (type === 'trash') {
        currentFilter = { type: 'trash' };
        document.getElementById('emailListTitle').textContent = t('tickets.list.trash');
    } else if (type === 'snoozed') {
        currentFilter = { type: 'snoozed' };
        document.getElementById('emailListTitle').textContent = t('tickets.list.snoozed');
    }

    updateActiveFolderClasses();
    loadEmails();
}

// Select department + status
function selectDeptStatus(deptId, status) {
    currentFilter = { type: 'dept_status', dept_id: deptId, status: status };
    const dept = folderCounts.departments.find(d => d.id == deptId);
    document.getElementById('emailListTitle').textContent = `${dept ? dept.name : 'Department'} - ${status}`;

    updateActiveFolderClasses();
    loadEmails();
}

// Select team + status (#1566) — the team twin of selectDeptStatus.
function selectTeamStatus(teamId, status) {
    currentFilter = { type: 'team_status', team_id: teamId, status: status };
    const tm = folderCounts.teams?.find(x => x.id == teamId);
    document.getElementById('emailListTitle').textContent = `${tm ? tm.name : 'Team'} - ${status}`;

    updateActiveFolderClasses();
    loadEmails();
}

// Select a status within Unassigned. ⚠️ What "unassigned" means follows the
// active grouping, so this filter has to carry the grouping with it.
function selectUnassignedStatus(status) {
    currentFilter = { type: 'unassigned_status', status: status };
    document.getElementById('emailListTitle').textContent = `${t('tickets.list.unassigned_tickets')} - ${status}`;

    updateActiveFolderClasses();
    loadEmails();
}

// Select a status across every ticket (GH #73) — the All Tickets equivalent of
// selectDeptStatus / selectAnalystStatus.
function selectAllStatus(status) {
    currentFilter = { type: 'all_status', status: status };
    document.getElementById('emailListTitle').textContent = `${t('tickets.list.all_tickets')} - ${status}`;

    updateActiveFolderClasses();
    loadEmails();
}

// Select analyst + status
function selectAnalystStatus(analystId, status) {
    currentFilter = { type: 'analyst_status', analyst_id: analystId, status: status };
    const an = folderCounts.analysts?.find(a => a.id == analystId);
    document.getElementById('emailListTitle').textContent = `${an ? analystFolderLabel(an) : 'Analyst'} - ${status}`;

    updateActiveFolderClasses();
    loadEmails();
}

// ===== Drag-and-drop: tickets onto folders =====
let draggedTicketId = null;
let draggedTicketNumber = null;
// Every ticket travelling in the current drag. Length 1 for an ordinary drag, so
// the single-ticket path below stays the path it always was.
let draggedTicketIds = [];
let dragHoverTimer = null;
let dragHoverFolderId = null;

/**
 * Makes every ticket row draggable onto folders, carrying the whole selection when the row is part of it.
 *
 * Dragging several rows shows a stacked-sheets drag image with the count; dragend clears all drag state.
 */
function attachEmailDragHandlers() {
    document.querySelectorAll(ticketRowSelector('')).forEach(el => {
        el.addEventListener('dragstart', (e) => {
            if (ticketMenuIsSheet()) { e.preventDefault(); return; }
            const mailId = Number(el.dataset.emailId);

            // Dragging a row that is part of the selection drags the WHOLE
            // selection — same rule as the right-click menu, for the same reason.
            // Dragging a row outside it collapses the selection to that row first,
            // so you can never drop a set you thought you had deselected.
            if (!selectedEmailIds.has(mailId)) {
                selectedEmailIds  = new Set([mailId]);
                selectionAnchorId = mailId;
                selectionFocusId  = mailId;
                renderSelectionUi();
            }
            draggedTicketIds = selectedTicketIds();

            draggedTicketId = el.dataset.ticketId;
            draggedTicketNumber = el.dataset.ticketNumber;
            e.dataTransfer.effectAllowed = 'move';
            e.dataTransfer.setData('text/plain', draggedTicketId);

            // Every dragged row dims, not just the one under the cursor, so the drag
            // visibly carries the set. Driven from the selection SET rather than from
            // whichever rows happen to be painted `.selected`, so the dimming can
            // never disagree with what is actually being dragged.
            selectedEmailIds.forEach(id => {
                const r = document.querySelector(ticketRowSelector(`[data-email-id="${id}"]`));
                if (r) r.classList.add('dragging');
            });

            // Dragging several shows a STACK OF SHEETS with the count on it, rather
            // than the browser's default ghost of the single row under the cursor —
            // which would say "one ticket" while carrying twelve. Three offset,
            // slightly-rotated sheets read as "a pile" at a glance; the badge gives
            // the exact number.
            //
            // Built from real child elements, not ::before/::after, because
            // setDragImage rasterises the element and pseudo-element support in that
            // snapshot is not something to rely on across browsers. It has to be in
            // the document to rasterise at all, so it is parked off-screen and
            // removed on the next tick — by then the browser has taken its bitmap.
            if (draggedTicketIds.length > 1 && e.dataTransfer.setDragImage) {
                const ghost = document.createElement('div');
                ghost.className = 'drag-stack-ghost';
                ghost.innerHTML =
                    '<span class="drag-sheet drag-sheet-3"></span>' +
                    '<span class="drag-sheet drag-sheet-2"></span>' +
                    '<span class="drag-sheet drag-sheet-1">' +
                        '<span class="drag-sheet-line"></span>' +
                        '<span class="drag-sheet-line short"></span>' +
                        '<span class="drag-sheet-line"></span>' +
                    '</span>' +
                    '<span class="drag-stack-badge">' + draggedTicketIds.length + '</span>';
                document.body.appendChild(ghost);
                // Grab point near the top-left of the front sheet, so the stack sits
                // under the pointer the way a picked-up pile would.
                e.dataTransfer.setDragImage(ghost, 26, 22);
                setTimeout(() => ghost.remove(), 0);
            }
        });
        el.addEventListener('dragend', () => {
            document.querySelectorAll(ticketRowSelector('.dragging')).forEach(r => r.classList.remove('dragging'));
            draggedTicketId = null;
            draggedTicketNumber = null;
            draggedTicketIds = [];
            cancelDragHover();
            document.querySelectorAll('.drop-target').forEach(t => t.classList.remove('drop-target'));
        });
    });
}

/**
 * Wires the folder pane: clicks on status sub-folders, and dragover/drop on folders that accept tickets.
 *
 * Hovering a dragged ticket over a collapsed group folder for 600ms expands it.
 */
function attachFolderDropHandlers() {
    // Click handler for subfolder rows (delegated so status names with apostrophes are safe)
    document.querySelectorAll('#folderList .subfolder-item').forEach(el => {
        el.addEventListener('click', (e) => {
            e.stopPropagation();
            const dropType = el.dataset.dropType;
            const status = el.dataset.status;
            if (dropType === 'unassigned_status') {
                if (status) selectUnassignedStatus(status);
            } else if (dropType === 'all_status') {
                if (status) selectAllStatus(status);
            } else if (dropType === 'analyst_status') {
                const analystId = parseInt(el.dataset.analystId, 10);
                if (analystId && status) selectAnalystStatus(analystId, status);
            } else if (dropType === 'team_status') {
                // ⚠️ Without this a team's status fell through to the department
                // branch, read an undefined data-dept-id, and did nothing at all.
                const teamId = parseInt(el.dataset.teamId, 10);
                if (teamId && status) selectTeamStatus(teamId, status);
            } else {
                const deptId = parseInt(el.dataset.deptId, 10);
                if (deptId && status) selectDeptStatus(deptId, status);
            }
        });
    });

    document.querySelectorAll('#folderList .drop-zone').forEach(el => {
        el.addEventListener('dragover', (e) => {
            if (!draggedTicketId) return;
            e.preventDefault();
            e.dataTransfer.dropEffect = 'move';
            el.classList.add('drop-target');

            // Hover-to-expand on collapsed group folders (works for both dept and analyst)
            const dt = el.dataset.dropType;
            if (dt === 'department' || dt === 'analyst' || dt === 'team' || dt === 'unassigned') {
                // ⚠️ Unassigned has no id, so it cannot go through the `${kind}_${id}`
                // key the others use — that would give 'dept_undefined' and the
                // hover would silently expand nothing.
                const groupId  = dt === 'unassigned' ? null
                               : dt === 'analyst' ? el.dataset.analystId
                               : dt === 'team'    ? el.dataset.teamId
                               : el.dataset.deptId;
                const folderId = dt === 'unassigned' ? 'unassigned'
                               : `${dt === 'analyst' ? 'analyst' : dt === 'team' ? 'team' : 'dept'}_${groupId}`;
                if (!expandedFolders[folderId]) {
                    if (dragHoverFolderId !== folderId) {
                        cancelDragHover();
                        dragHoverFolderId = folderId;
                        dragHoverTimer = setTimeout(() => {
                            toggleFolder(folderId, groupId, { selectAfter: false, forceExpand: true, kind: dt });
                            dragHoverTimer = null;
                        }, 600);
                    }
                }
            }
        });
        el.addEventListener('dragleave', (e) => {
            el.classList.remove('drop-target');
            const dt = el.dataset.dropType;
            // Only cancel hover timer if leaving the row that started it
            if (dt === 'department' && dragHoverFolderId === `dept_${el.dataset.deptId}`) {
                cancelDragHover();
            } else if (dt === 'analyst' && dragHoverFolderId === `analyst_${el.dataset.analystId}`) {
                cancelDragHover();
            } else if (dt === 'team' && dragHoverFolderId === `team_${el.dataset.teamId}`) {
                cancelDragHover();
            }
        });
        el.addEventListener('drop', (e) => {
            e.preventDefault();
            el.classList.remove('drop-target');
            cancelDragHover();
            if (!draggedTicketId) return;
            handleTicketDrop(el, draggedTicketId, draggedTicketNumber);
        });
    });
}

/** Cancels the pending hover-to-expand timer for a folder during a drag. */
function cancelDragHover() {
    if (dragHoverTimer) {
        clearTimeout(dragHoverTimer);
        dragHoverTimer = null;
    }
    dragHoverFolderId = null;
}

/**
 * Applies a ticket dropped onto a folder - department, analyst, team and/or status, or Trash.
 *
 * What Unassigned means depends on the current grouping. Trash soft-deletes (several at once go
 * through bulk delete without asking again); the rest updates the ticket and reloads the list.
 */
async function handleTicketDrop(targetEl, ticketId, ticketNumber) {
    const dropType = targetEl.dataset.dropType;

    // Dropping onto the Trash folder soft-deletes the ticket.
    if (dropType === 'trash') {
        if (draggedTicketIds.length > 1) {
            // Dragging to Trash is already a deliberate gesture and the delete is
            // soft, so this does NOT re-ask for confirmation the way the Delete
            // button does — Restore is the undo.
            await applyToSelection('bulk_delete_tickets.php',
                chunk => ({ ticket_ids: chunk }), t('tickets.bulk.label_delete'));
            clearSelectionToNone();
            return;
        }
        try {
            const res = await fetch(API_BASE + 'delete_ticket.php', {
                method: 'POST', headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ ticket_id: parseInt(ticketId, 10) })
            });
            const data = await res.json();
            if (!data.success) throw new Error(data.error || 'failed');
            showToast(`${ticketNumber || 'Ticket'} → Trash`, 'success');
            clearReadingPaneIfTicket(parseInt(ticketId, 10));
            await loadFolderCounts();
            loadEmails();
        } catch (e) { showToast('Move to trash failed: ' + e.message, 'error'); }
        return;
    }

    const payload = { ticket_id: parseInt(ticketId, 10) };
    let toastMsg = '';

    // Capture old values from the in-memory email row for audit logging
    const sourceEmail = emails.find(e => String(e.ticket_id) === String(ticketId));
    const oldDeptName = sourceEmail ? getDisplayName('department', sourceEmail.department_id) : null;
    const oldStatusName = sourceEmail ? sourceEmail.status : null;
    const oldAnalystName = sourceEmail ? getDisplayName('owner', sourceEmail.assigned_analyst_id) : null;
    // #1566 teams. From the row, which carries assigned_team_id for exactly this.
    const teamName = id => id ? ((ticketTeams.find(tm => String(tm.id) === String(id)) || {}).name || '') : '';
    const oldTeamName = sourceEmail ? teamName(sourceEmail.assigned_team_id) : '';

    let newDeptName = null;
    let newStatusName = null;
    let newAnalystName = null;
    let newTeamName = null;   // stays null unless this drop sets or clears the team

    // "Unassigned" target means different things depending on the active grouping.
    // 🔴 In TEAM grouping it means "no team". It used to fall into the department
    // branch, so dropping a ticket on Unassigned in Team view silently cleared its
    // DEPARTMENT and left the team exactly where it was.
    if (dropType === 'unassigned_status') {
        // Both halves of what the row means: unassigned in the sense the
        // current grouping uses, plus the status it sits under.
        if (folderGrouping === 'analyst') {
            payload.assigned_analyst_id = '';
        } else if (folderGrouping === 'team') {
            payload.assigned_team_id = null;
            newTeamName = '';
        } else {
            payload.department_id = '';
        }
        payload.status = targetEl.dataset.status;
        newStatusName = payload.status;
        newDeptName = folderGrouping === 'analyst' ? newDeptName : null;
        toastMsg = `${ticketNumber || 'Ticket'} → Unassigned / ${payload.status}`;
    } else if (dropType === 'unassigned') {
        if (folderGrouping === 'analyst') {
            payload.assigned_analyst_id = '';
            toastMsg = `${ticketNumber || 'Ticket'} → Unassigned (no analyst)`;
        } else if (folderGrouping === 'team') {
            payload.assigned_team_id = null;
            newTeamName = '';
            toastMsg = `${ticketNumber || 'Ticket'} → ${t('tickets.context.clear_team')}`;
        } else {
            payload.department_id = '';
            toastMsg = `${ticketNumber || 'Ticket'} → Unassigned`;
        }
    } else if (dropType === 'department') {
        payload.department_id = parseInt(targetEl.dataset.deptId, 10);
        const dept = folderCounts.departments.find(d => d.id == payload.department_id);
        newDeptName = dept ? dept.name : null;
        toastMsg = `${ticketNumber || 'Ticket'} → ${newDeptName || 'Department'}`;
    } else if (dropType === 'all_status') {
        // Only the status. Dropping onto a status under All Tickets says nothing
        // about department or owner, so it must not quietly change either.
        payload.status = targetEl.dataset.status;
        newStatusName = payload.status;
        toastMsg = `${ticketNumber || 'Ticket'} → ${payload.status}`;
    } else if (dropType === 'dept_status') {
        payload.department_id = parseInt(targetEl.dataset.deptId, 10);
        payload.status = targetEl.dataset.status;
        const dept = folderCounts.departments.find(d => d.id == payload.department_id);
        newDeptName = dept ? dept.name : null;
        newStatusName = payload.status;
        toastMsg = `${ticketNumber || 'Ticket'} → ${newDeptName || 'Department'} / ${payload.status}`;
    } else if (dropType === 'analyst') {
        payload.assigned_analyst_id = parseInt(targetEl.dataset.analystId, 10);
        const an = folderCounts.analysts?.find(a => a.id == payload.assigned_analyst_id);
        newAnalystName = an ? an.name : null;
        toastMsg = `${ticketNumber || 'Ticket'} → ${newAnalystName || 'Analyst'}`;
    } else if (dropType === 'analyst_status') {
        payload.assigned_analyst_id = parseInt(targetEl.dataset.analystId, 10);
        payload.status = targetEl.dataset.status;
        const an = folderCounts.analysts?.find(a => a.id == payload.assigned_analyst_id);
        newAnalystName = an ? an.name : null;
        newStatusName = payload.status;
        toastMsg = `${ticketNumber || 'Ticket'} → ${newAnalystName || 'Analyst'} / ${payload.status}`;
    } else if (dropType === 'team' || dropType === 'team_status') {
        // #1566. The team ONLY — the analyst is left alone, exactly as the
        // reading pane and the right-click menu do: team and analyst are separate
        // facts. These two drop types used to reach the `return` below, so a
        // ticket dragged onto a team highlighted the folder and then did nothing.
        payload.assigned_team_id = parseInt(targetEl.dataset.teamId, 10);
        newTeamName = teamName(payload.assigned_team_id);
        toastMsg = `${ticketNumber || 'Ticket'} → ${newTeamName || 'Team'}`;
        if (dropType === 'team_status') {
            payload.status = targetEl.dataset.status;
            newStatusName = payload.status;
            toastMsg += ` / ${payload.status}`;
        }
    } else {
        return;
    }

    // Multi-drag: the payload above already says what the drop MEANS; send it for
    // every dragged ticket through the same service the single drop uses. The
    // values are passed through byte-for-byte (including '' for "clear"), so a
    // dropped set is treated exactly as N dropped tickets would have been.
    if (draggedTicketIds.length > 1) {
        const fields = Object.assign({}, payload);
        delete fields.ticket_id;
        await bulkSetField(fields, t('tickets.bulk.label_move'));
        return;
    }

    // A drop onto a closed status closes the ticket, so it asks the same
    // mandatory-fields question as every other way of closing one.
    if (isClosedStatusName(payload.status)
            && !(await confirmCloseWithMandatoryFields([payload.ticket_id]))) {
        return;
    }

    try {
        const res = await fetch(API_BASE + 'assign_ticket.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        });
        const data = await res.json();
        if (!data.success) throw new Error(data.error || 'Update failed');

        // Audit log — only for fields that actually changed
        const ticketIdInt = parseInt(ticketId, 10);
        const auditCalls = [];
        if (newDeptName !== oldDeptName && (dropType === 'department' || dropType === 'dept_status' || ((dropType === 'unassigned' || dropType === 'unassigned_status') && folderGrouping === 'department'))) {
            auditCalls.push(logAudit(ticketIdInt, 'Department', oldDeptName, newDeptName));
        }
        if (newStatusName !== null && newStatusName !== oldStatusName) {
            auditCalls.push(logAudit(ticketIdInt, 'Status', oldStatusName, newStatusName));
        }
        if (dropType === 'analyst' || dropType === 'analyst_status' || ((dropType === 'unassigned' || dropType === 'unassigned_status') && folderGrouping === 'analyst')) {
            if (newAnalystName !== oldAnalystName) {
                auditCalls.push(logAudit(ticketIdInt, 'Owner', oldAnalystName, newAnalystName));
            }
        }
        if (newTeamName !== null && newTeamName !== oldTeamName) {
            auditCalls.push(logAudit(ticketIdInt, 'Team', oldTeamName, newTeamName));
        }
        await Promise.all(auditCalls);

        showToast(toastMsg, 'success');
        await loadFolderCounts();
        loadEmails();

        // If the dragged ticket is the one open in the reading pane, refresh it
        // so the Department/Status dropdowns show the new values.
        if (currentEmail && String(currentEmail.ticket_id) === String(ticketId)) {
            loadTicketById(currentEmail.ticket_id, {refresh: true});
        }
    } catch (err) {
        console.error('Drop assign error:', err);
        showToast('Failed to move ticket: ' + (err.message || err), 'error');
    }
}

// Load emails based on current filter
async function loadEmails() {
    if (window.TicketTable?.isActive()) return TicketTable.reload();
    try {
        let url = API_BASE + 'get_emails.php?';

        if (currentFilter.type === 'unassigned_status') {
            // Same rule as the plain Unassigned folder: which column is NULL
            // depends on how the folder list is grouped.
            const base = folderGrouping === 'analyst' ? 'assignee_id=unassigned'
                       : folderGrouping === 'team'    ? 'team_id=unassigned'
                       : 'department_id=unassigned';
            url += `${base}&status=${encodeURIComponent(currentFilter.status)}`;
        } else if (currentFilter.type === 'all_status') {
            // Status alone, with no department or assignee — get_emails.php already
            // supports exactly this, which is why GH #73 needed no backend work.
            url += `status=${encodeURIComponent(currentFilter.status)}`;
        } else if (currentFilter.type === 'unassigned') {
            // "Unassigned" semantics depend on the active grouping
            url += folderGrouping === 'analyst' ? 'assignee_id=unassigned'
                 : folderGrouping === 'team'    ? 'team_id=unassigned'
                 : 'department_id=unassigned';
        } else if (currentFilter.type === 'department') {
            url += `department_id=${currentFilter.id}`;
        } else if (currentFilter.type === 'dept_status') {
            url += `department_id=${currentFilter.dept_id}&status=${encodeURIComponent(currentFilter.status)}`;
        } else if (currentFilter.type === 'team') {
            url += `team_id=${currentFilter.id}`;
        } else if (currentFilter.type === 'team_status') {
            url += `team_id=${currentFilter.team_id}&status=${encodeURIComponent(currentFilter.status)}`;
        } else if (currentFilter.type === 'analyst') {
            url += `assignee_id=${currentFilter.id}`;
        } else if (currentFilter.type === 'analyst_status') {
            url += `assignee_id=${currentFilter.analyst_id}&status=${encodeURIComponent(currentFilter.status)}`;
        } else if (currentFilter.type === 'trash') {
            url += 'trashed=1';
        } else if (currentFilter.type === 'snoozed') {
            url += 'snoozed=1';
        }
        // The view filter (#149). Sent for Trash and Snoozed too; the server
        // ignores it there, matching their unfiltered counts.
        const vf = viewFilterParams();
        if (vf) url += '&' + vf;

        // 🔴 LAST RESPONSE WINS, NOT LAST CLICK. Two folder clicks in quick
        // succession start two fetches, and without this the SLOWER one paints
        // the list - so clicking All Tickets and then a status under it could
        // leave you looking at every ticket while the status sits highlighted.
        // Caught by driving the real page: the status list was replaced by the
        // 96-row All Tickets response that landed after it.
        const token = ++loadEmailsToken;
        const response = await fetch(url);
        const data = await response.json();
        if (token !== loadEmailsToken) return;   // a newer request has overtaken us

        if (data.success) {
            emails = data.emails;
            // The consolidated view (#1554). Taken from the RESPONSE, not guessed
            // from whether these particular rows span companies — a status folder
            // can easily hold one company's tickets while the view is still "all",
            // and the company chip must not disappear when it does.
            allCompaniesView = !!data.all_companies;
            renderEmailList();
        } else {
            showToast('Error loading emails: ' + data.error, 'error');
        }
    } catch (error) {
        console.error('Error:', error);
        showToast(window.t('tickets.inbox_ui.failed_to_load_emails'), 'error');
    }
}

/**
 * Which company a ticket belongs to, shown on the row in the consolidated view.
 *
 * ⚠️ ONLY in that view. In a single-company context every row would carry the
 * same chip, which is noise rather than information — and on a single-company
 * install there is nothing to say at all.
 *
 * A NULL tenant_id is an unrouted ticket (inbound email, the portal, a workflow)
 * that Default owns by convention. It reads as "Unrouted" rather than silently
 * wearing Default's name, because those are the ones somebody has to triage.
 */
function companyChip(email) {
    if (!allCompaniesView) return '';
    const name = email.company_name;
    if (name) {
        return `<span class="email-company-chip">${escapeHtml(name)}</span>`;
    }
    return `<span class="email-company-chip unrouted">${escapeHtml(t('tickets.list.company_unrouted'))}</span>`;
}

// Render email list
function renderEmailList() {
    if (window.TicketTable?.isActive()) { renderSelectionUi(); return; }
    const emailListEl = document.getElementById('emailList');

    if (emails.length === 0) {
        emailListEl.innerHTML = '<div class="reading-pane-empty">No tickets found</div>';
        return;
    }

    const inTrash = currentFilter.type === 'trash';
    emailListEl.innerHTML = emails.map(email => {
        const snoozePill = snoozeRowPill(email.snoozed_until, email.snooze_reason);
        const emailCount = email.email_count || 1;
        const countBadge = emailCount > 1 ? `<span class="email-count-badge">${emailCount}</span>` : '';
        const ticketId = email.ticket_id || email.id;
        const trashActions = inTrash ? `
                <div style="display:flex;gap:var(--space-2, 8px);margin-top:7px;">
                    <button onclick="event.stopPropagation(); restoreTicketFromTrash(${ticketId})" style="font-size:var(--font-size-xs, 11px);padding:3px 9px;border:1px solid #c8d6cf;background:#eefaf2;color:#1b7a43;border-radius:var(--radius-sm, 4px);cursor:pointer;">↩ Restore</button>
                    <button onclick="event.stopPropagation(); permanentlyDeleteFromTrash(${ticketId}, ${jsArg(email.ticket_number || '')})" style="font-size:var(--font-size-xs, 11px);padding:3px 9px;border:1px solid #e6c4c4;background:#fdeceb;color:#b71c1c;border-radius:var(--radius-sm, 4px);cursor:pointer;">✕ Delete forever</button>
                </div>` : '';
        // Reserve a slot for the SLA dot; populated asynchronously by loadInboxSlaIndicators()
        // once the batch endpoint responds. Stays empty (and invisible) for tickets without SLA.
        return `
            <div class="email-item ${email.id === selectedEmailId ? 'selected' : ''} ${!email.is_read ? 'unread' : ''}"
                 draggable="true" data-email-id="${email.id}" data-ticket-id="${ticketId}" data-ticket-number="${escapeHtml(email.ticket_number || '')}"
                 onclick="handleEmailRowClick(event, ${email.id})" ondblclick="selectEmailFullScreen(${email.id})"
                 oncontextmenu="openTicketContextMenu(event, ${ticketId}, ${jsArg(email.ticket_number || '')})">
                ${inboxRowStripes(email)}${inboxRowBlocks(email)}
                <div class="email-from">${escapeHtml(email.ticket_number || '')}${rowNameSuffix(email)} ${countBadge}</div>
                <div class="email-subject">${email.sensitivity === 'confidential' ? confidentialIcon() : ''}${escapeHtml(email.subject)}</div>
                <div class="email-preview">${escapeHtml(email.body_preview || '')}</div>
                <div class="email-footer-row">
                    <div class="email-time">${formatDateTime(email.received_datetime)}</div>
                    ${companyChip(email)}
                    ${inboxRowChips(email)}
                    ${snoozePill}
                    <div class="email-sla-slot" data-sla-slot="${ticketId}"></div>
                </div>${trashActions}
            </div>
        `;
    }).join('');

    // Wire drag handlers on freshly rendered email rows
    attachEmailDragHandlers();

    // The rows are new DOM, so the selection highlight has to be repainted. Rows
    // that scrolled out of the result set drop out of the selection here too —
    // acting on a ticket you can no longer see is worse than losing it from the set.
    if (selectedEmailIds && selectedEmailIds.size) {
        const present = new Set(visibleEmailIds());
        Array.from(selectedEmailIds).forEach(id => { if (!present.has(id)) selectedEmailIds.delete(id); });
        renderSelectionUi();
    }

    // Fire-and-forget batch SLA fetch to colour the dots in
    loadInboxSlaIndicators();
}

/**
 * Populate the SLA dot in each email row via the batch endpoint.
 *
 * One request per render covers every visible row (cap = 200 server-side).
 * Tickets without SLA simply don't come back in the response, so their slot
 * stays empty. Re-rendering the list (e.g. on filter change) re-runs this.
 */
async function loadInboxSlaIndicators() {
    const slots = document.querySelectorAll((window.TicketTable?.isActive() ? '#ticketTableContainer' : '#emailList') + ' [data-sla-slot]');
    if (!slots.length) return;
    const ids = Array.from(slots).map(el => el.getAttribute('data-sla-slot')).filter(Boolean);
    if (!ids.length) return;
    try {
        const res = await fetch(API_BASE + 'get_tickets_sla_batch.php?ticket_ids=' + encodeURIComponent(ids.join(',')));
        const data = await res.json();
        if (!data.success || !data.sla) return;
        slots.forEach(slot => {
            const id = slot.getAttribute('data-sla-slot');
            const row = data.sla[id];
            if (!row) return;
            slot.innerHTML = renderInboxSlaIndicator(row);
        });
    } catch (e) {
        console.error('Batch SLA load failed:', e);
    }
}

/**
 * Build the inline dot + label for one email row.
 *
 * Surfaces the *more urgent* of response / resolution — if response is still
 * outstanding it wins (analysts care about the first thing on the clock).
 * Once response is achieved, we follow the resolution target until it lands.
 */
function renderInboxSlaIndicator(row) {
    /** Picks the SLA target to show - an outstanding response first, then resolution. */
    const pickTarget = () => {
        const r = row.response;
        const f = row.resolution;
        if (r && r.achieved_at === null) return { t: r, label: 'R' };
        if (f && f.achieved_at === null) return { t: f, label: 'F' };
        if (f) return { t: f, label: 'F' };
        if (r) return { t: r, label: 'R' };
        return null;
    };
    const pick = pickTarget();
    if (!pick) return '';
    const { t, label } = pick;
    let cls = 'sla-ok';
    if (t.achieved_at !== null) {
        cls = t.breached ? 'sla-breached' : 'sla-achieved';
    } else if (t.breached) {
        cls = 'sla-breached';
    } else if (t.percent >= 80) {
        cls = 'sla-warning';
    }
    /** Formats a number of minutes as a short duration such as 45m, 2h or 1h30m. */
    const fmt = (mins) => {
        if (mins === null || mins === undefined) return '';
        const n = Math.abs(mins);
        const sign = mins < 0 ? '-' : '';
        if (n < 60) return sign + n + 'm';
        const h = Math.floor(n / 60), r = n % 60;
        return sign + (r ? `${h}h${r}m` : `${h}h`);
    };
    const text = t.achieved_at !== null
        ? (t.breached ? 'breached' : 'met')
        : (t.breached ? `+${fmt(Math.abs(t.remaining_minutes))}` : fmt(t.remaining_minutes));
    const priorityName = row.priority ? row.priority.name : '';
    const title = `${priorityName} SLA · ${label === 'R' ? 'Response' : 'Resolution'} · ${text}`;
    return `<span class="email-sla-pill ${cls}" title="${escapeHtml(title)}">
                <span class="email-sla-dot"></span>${escapeHtml(label)} ${escapeHtml(text)}
            </span>`;
}

// Move the "selected" highlight to one row without rebuilding the whole list.
// Rebuilding (renderEmailList) on every click also re-fired the batch SLA fetch,
// which made the SLA pills flash off and back on — this just toggles a class.
function setSelectedEmailRow(emailId) {
    // With a block selected, the multi-select painter owns the highlight — this
    // function would otherwise strip `.selected` off the other rows and leave the
    // list looking like one ticket is selected while an action hits several.
    if (selectedEmailIds && selectedEmailIds.size > 1) { renderSelectionUi(); return; }
    document.querySelectorAll(ticketRowSelector('.selected'))
        .forEach(el => el.classList.remove('selected'));
    const row = document.querySelector(ticketRowSelector(`[data-email-id="${emailId}"]`));
    if (row) row.classList.add('selected');
}

// ===========================================================================
// Multi-select (#910)
// ===========================================================================
//
// The Explorer/Outlook model, because that is the one every analyst already has
// in their fingers:
//
//   click              select just this one, and open it
//   Ctrl+click         toggle this one in or out, leaving the rest alone
//   Shift+click        select the block from the ANCHOR to here
//   Ctrl+Shift+click   extend the block without discarding what is already picked
//
// Deliberately NO checkboxes. A checkbox column costs horizontal space on every
// row forever to serve the rare case, and it trains people to reach for the mouse
// when the keyboard is faster.
//
// THE ANCHOR IS THE PART PEOPLE GET WRONG. Shift+click extends from the last
// PLAIN click (the anchor), not from the last row touched. That is what makes
// "click row 3, shift+click row 9, shift+click row 6" narrow the block to 3-6
// instead of leaving 3-9 stuck. Ctrl+click moves the anchor to itself, so a
// Ctrl+click followed by a Shift+click ranges from the Ctrl+clicked row.
//
// `selectedEmailIds` is the truth. `selectedEmailId` (singular, pre-existing)
// stays as "what the reading pane is showing" so every existing caller keeps
// working untouched.

let selectedEmailIds   = new Set();   // every row in the selection
let selectionAnchorId  = null;        // where a Shift range measures from
let selectionFocusId   = null;        // the keyboard cursor

/** Selection belongs to the displayed list, never hidden previous rows. */
function ticketRowSelector(suffix = '') {
    return (window.TicketTable?.isActive() ? '#ticketTableContainer' : '#emailList') + ' .email-item' + suffix;
}

/** Email ids in the order they are on screen — range selection follows what you SEE. */
function visibleEmailIds() {
    return Array.from(document.querySelectorAll(ticketRowSelector('')))
        .map(el => Number(el.dataset.emailId));
}

/** The ticket id behind a row (actions work on tickets; rows are keyed by email). */
function ticketIdForEmail(emailId) {
    const row = document.querySelector(ticketRowSelector(`[data-email-id="${emailId}"]`));
    if (row && row.dataset.ticketId) return Number(row.dataset.ticketId);
    const rec = emails.find(e => e.id == emailId);
    return rec ? Number(rec.ticket_id) : null;
}

/** Returns the ticket ids behind every selected row. */
function selectedTicketIds() {
    return Array.from(selectedEmailIds).map(ticketIdForEmail).filter(id => id);
}

/** Returns how many rows are selected. */
/** The selected rows' records, for what depends on their companies. */
function selectedEmails() {
    return Array.from(selectedEmailIds).map(id => emails.find(e => e.id == id)).filter(Boolean);
}

function selectionCount() {
    return selectedEmailIds.size;
}

/** Paint the list: `.selected` on every chosen row, `.kb-focus` on the cursor. */
function renderSelectionUi() {
    document.querySelectorAll(ticketRowSelector('')).forEach(el => {
        const id = Number(el.dataset.emailId);
        el.classList.toggle('selected', selectedEmailIds.has(id));
        el.classList.toggle('kb-focus', selectionFocusId === id);
    });
    // Suppress the browser's blue text-drag highlight while a block is selected —
    // Shift+click across rows would otherwise smear text selection over the list.
    // NOTE: this class alone cannot prevent the FIRST shift-click's smear, because
    // the browser starts selecting on mousedown and this runs on click. The
    // mousedown handler further down is what actually prevents it; this stays for
    // the drag case.
    const list = document.getElementById(window.TicketTable?.isActive() ? 'ticketTableContainer' : 'emailList');
    if (list) list.classList.toggle('multi-selecting', selectedEmailIds.size > 1);
    // If a selection did start anyway, clear it rather than leave it smeared.
    const sel = window.getSelection && window.getSelection();
    if (sel && !sel.isCollapsed && selectedEmailIds.size > 1) sel.removeAllRanges();
    updateSelectionSurfaces();
}

/** Shrinks the selection back to the ticket open in the reading pane, optionally repainting the list. */
function clearMultiSelection({ repaint = true } = {}) {
    selectedEmailIds.clear();
    if (selectedEmailId) selectedEmailIds.add(selectedEmailId);
    selectionAnchorId = selectedEmailId;
    selectionFocusId  = selectedEmailId;
    if (repaint) renderSelectionUi();
}

/**
 * The one entry point for a click on a row. Every modifier combination lands here
 * so the rules live in one readable place rather than spread across handlers.
 */
async function handleEmailRowClick(event, emailId) {
    const ctrl  = event.ctrlKey || event.metaKey;   // ⌘ on a Mac does the same job
    const shift = event.shiftKey;
    // Work out the new selection BEFORE applying it (PR #211): if it would take an
    // open workspace off screen, the analyst may still say no to discarding a draft,
    // and then nothing must have changed.
    let next = new Set(selectedEmailIds);

    if (shift) {
        // Shift, with or without Ctrl: take the block from the anchor to here.
        // Plain Shift replaces the selection; Ctrl+Shift adds the block to it.
        const ids  = visibleEmailIds();
        const from = ids.indexOf(selectionAnchorId !== null ? selectionAnchorId : emailId);
        const to   = ids.indexOf(emailId);
        if (from === -1 || to === -1) return;
        if (!ctrl) next.clear();
        ids.slice(Math.min(from, to), Math.max(from, to) + 1).forEach(id => next.add(id));
    } else if (ctrl) {
        // Toggle this one. Ctrl+clicking the only selected row leaves nothing
        // selected, which is legitimate — the reading pane empties.
        if (next.has(emailId)) next.delete(emailId);
        else                   next.add(emailId);
    } else {
        // Plain click — collapse to this one and open it, exactly as before.
        next = new Set([emailId]);
    }

    // Keep/bar selection does not leave the open editor. A summary, an empty
    // selection or another single ticket does, and must protect its drafts.
    const retainsEditor = (next.size === 1 && next.has(selectedEmailId))
        || (next.size > 1 && multiSelectPaneMode !== 'summary' && currentEmail);
    if (!retainsEditor && window.TicketWorkspace?.isActive() && !await TicketWorkspace.canLeave()) return;

    selectedEmailIds = next;
    // The anchor deliberately STAYS PUT on Shift so a second Shift+click
    // re-measures from the same origin and can shrink the block as well as grow
    // it. Plain and Ctrl clicks set a new anchor.
    if (!shift) selectionAnchorId = emailId;
    selectionFocusId = emailId;
    renderSelectionUi();
    if (shift || ctrl) onSelectionChanged({clickedId: emailId});
    else return selectEmail(emailId);
}

// ---------------------------------------------------------------------------
// What the screen does when more than one is selected — the analyst's choice.
// ---------------------------------------------------------------------------
//
// There is no single right answer here, so it is a per-analyst preference
// (`tickets_multiselect_pane`, set in the account menu → Preferences):
//
//   summary  the reading pane becomes a "5 tickets selected" panel with the
//            actions on it. The default: what you are about to act on is on
//            screen, and the actions are discoverable without right-clicking.
//   keep     the reading pane carries on showing the ticket you opened, with a
//            warning strip — because the pane showing ONE while an action hits
//            FIVE is exactly the mistake worth warning about.
//   bar      a compact strip above the list instead, keeping the actions beside
//            the rows they affect.
//
// All three share the same actions and the same code path; only the container
// differs. Nothing below decides what an action DOES.

let multiSelectPaneMode = 'summary';

/** Loads the analyst's choice of what the screen shows when several tickets are selected (summary, keep or bar). */
async function loadMultiSelectPanePreference() {
    try {
        const res  = await fetch(sharedApiBase() + 'system/get_user_preference.php?key=tickets_multiselect_pane');
        const data = await res.json();
        if (data.success && data.value && ['summary', 'keep', 'bar'].includes(data.value)) {
            multiSelectPaneMode = data.value;
        }
    } catch (e) { /* default stands */ }
}

/** Called whenever the selection changes. Routes to whichever surface is chosen. */
/**
 * Is the ticket table showing on its own, with no ticket beside it? Then keys
 * only move the highlight: opening a ticket there shrinks the table to make room,
 * so doing it on every arrow made the layout jump and loaded a ticket per row
 * passed. A click or Enter opens it. Once one is open, the keys follow again,
 * so the ticket shown is always the one highlighted.
 */
function tableShownAlone() {
    return !!window.TicketTable?.isActive() && !document.body.classList.contains('ticket-table-detail');
}

async function onSelectionChanged({ clickedId = null, fromKeys = false } = {}) {
    const n = selectionCount();
    // Keys on the table shown alone change the selection, not the screen.
    if (fromKeys && n > 0 && tableShownAlone()) {
        hideSelectionBar();
        hideKeepModeWarning();
        if (n > 1 && multiSelectPaneMode === 'bar') renderSelectionBar();
        return;
    }
    // Keyboard/select-all callers also arrive here. Protect the live editor
    // before the native empty/summary pane replaces it, just as row clicks do.
    const replacesEditor = n === 0 || (n > 1 && multiSelectPaneMode === 'summary');
    if (replacesEditor && window.TicketWorkspace?.isActive() && !await TicketWorkspace.canLeave()) {
        selectedEmailIds = new Set(selectedEmailId === null ? [] : [selectedEmailId]);
        selectionAnchorId = selectionFocusId = selectedEmailId;
        renderSelectionUi();
        return;
    }

    if (n === 0) {
        window.TicketWorkspace?.dispose();
        hideSelectionBar();
        hideKeepModeWarning();
        selectedEmailId = null;
        currentEmail = null;
        const pane = document.getElementById('readingPane');
        if (pane) pane.innerHTML = `<div class="reading-pane-empty">${escapeHtml(t('tickets.reading_pane.select_ticket'))}</div>`;
        window.TicketTable?.showDetail(false);
        return;
    }

    if (n === 1) {
        // Back to ordinary single-ticket behaviour, whatever the mode.
        hideSelectionBar();
        hideKeepModeWarning();
        const only = Array.from(selectedEmailIds)[0];
        if (only !== selectedEmailId || ticketPopoutPaused || tableShownAlone()) selectEmail(only);
        else window.TicketTable?.showDetail();
        return;
    }

    // n > 1
    if (multiSelectPaneMode === 'summary') {
        hideSelectionBar();
        hideKeepModeWarning();
        return renderSelectionSummaryPane();
    } else if (multiSelectPaneMode === 'bar') {
        hideKeepModeWarning();
        renderSelectionBar();
        // If nothing has ever been opened, the pane would sit empty and confusing;
        // open whatever was clicked so there is context beside the bar.
        if (!currentEmail && clickedId) selectEmail(clickedId);
    } else { // 'keep'
        hideSelectionBar();
        if (!currentEmail && clickedId) selectEmail(clickedId);
        renderKeepModeWarning();
    }
}

/**
 * Re-run the surface rendering without recomputing the selection.
 *
 * The n <= 1 branch is NOT optional tidying. A plain click already collapses the
 * selection correctly, but without this the bar (or the "keep" warning strip) was
 * left on screen still reading "5 tickets selected" while exactly one was held —
 * a surface lying about what an action would hit. Every path that changes the
 * selection funnels through renderSelectionUi() into here, so hiding belongs at
 * this one choke point rather than at each of the callers.
 */
function updateSelectionSurfaces() {
    const n = selectionCount();
    if (n <= 1) { hideSelectionBar(); hideKeepModeWarning(); return; }
    // The summary IS a pane: on the table shown alone it waits for a click (the
    // mouse path calls renderSelectionSummaryPane() itself), as a ticket does.
    if (multiSelectPaneMode === 'summary')    { if (!tableShownAlone()) renderSelectionSummaryPane(); }
    else if (multiSelectPaneMode === 'bar')   renderSelectionBar();
    else                                      renderKeepModeWarning();
}

/** The shared action buttons, used by both the summary pane and the bar. */
function selectionActionsHtml(compact) {
    const cls = compact ? 'btn btn-secondary sel-act-btn' : 'btn btn-secondary';
    return `
        <button type="button" class="${cls}" onclick="openSelectionMenu(event, 'assignee')">${escapeHtml(t('tickets.bulk.assign'))} ▾</button>
        <button type="button" class="${cls}" onclick="openSelectionMenu(event, 'status')">${escapeHtml(t('tickets.bulk.status'))} ▾</button>
        <button type="button" class="${cls}" onclick="openSelectionMenu(event, 'priority')">${escapeHtml(t('tickets.bulk.priority'))} ▾</button>
        ${deptShownAnywhere() ? `<button type="button" class="${cls}" onclick="openSelectionMenu(event, 'department')">${escapeHtml(t('tickets.bulk.department'))} ▾</button>` : ''}
        <button type="button" class="${cls} sel-act-danger" onclick="bulkDeleteSelection()">${escapeHtml(t('tickets.bulk.delete'))}</button>
    `;
}

/** Replaces the reading pane with a "N tickets selected" summary listing them with the bulk actions. */
async function renderSelectionSummaryPane() {
    const pane = document.getElementById('readingPane');
    if (!pane) return;
    if (window.TicketWorkspace?.isActive() && !await TicketWorkspace.canLeave()) return;
    window.TicketWorkspace?.dispose();
    const ids  = visibleEmailIds().filter(id => selectedEmailIds.has(id));   // keep list order
    const rows = ids.map(id => {
        const row = document.querySelector(ticketRowSelector(`[data-email-id="${id}"]`));
        const ref = row ? (row.dataset.ticketNumber || '') : '';
        const rec = emails.find(e => e.id == id);
        return `<div class="sel-summary-row">
                    <span class="sel-summary-ref">${escapeHtml(ref)}</span>
                    <span class="sel-summary-subj">${escapeHtml(rec ? (rec.subject || '') : '')}</span>
                </div>`;
    }).join('');

    window.TicketTable?.showDetail();
    pane.innerHTML = `
        <div class="sel-summary">
            <div class="sel-summary-count">${escapeHtml(t('tickets.bulk.n_selected').replace('%d', ids.length))}</div>
            <div class="sel-summary-list">${rows}</div>
            ${bulkProgressHtml()}
            <div class="sel-summary-actions">${selectionActionsHtml(false)}</div>
            <button type="button" class="sel-summary-clear" onclick="clearSelectionToNone()">${escapeHtml(t('tickets.bulk.clear'))}</button>
            <div class="sel-summary-hint">${escapeHtml(t('tickets.bulk.right_click_hint'))}</div>
        </div>`;
}

/** Shows the compact selection bar above the list with the count and the bulk actions. */
function renderSelectionBar() {
    const bar = document.getElementById('selectionBar');
    if (!bar) return;
    // Count + actions wrap together inside sel-bar-main; the ✕ stays pinned to the
    // right of the bar rather than wrapping onto a line of its own.
    bar.innerHTML = `
        <span class="sel-bar-main">
            <span class="sel-bar-count">${escapeHtml(t('tickets.bulk.n_selected').replace('%d', String(selectionCount())))}</span>
            ${bulkProgressHtml()}
            <span class="sel-bar-actions">${selectionActionsHtml(true)}</span>
        </span>
        <button type="button" class="sel-bar-close" onclick="clearSelectionToNone()" title="${escapeHtml(t('tickets.bulk.clear'))}">✕</button>
    `;
    bar.style.display = 'flex';
}

/** Hides and empties the selection bar. */
function hideSelectionBar() {
    const bar = document.getElementById('selectionBar');
    if (bar) { bar.style.display = 'none'; bar.innerHTML = ''; }
}

// The strip is CREATED here rather than living in the page markup, because
// selectEmail() replaces the whole reading pane's innerHTML — a static element
// would be destroyed the moment the ticket it warns about finished loading.
// Re-prepending is self-healing and needs no change to the pane's layout.
function renderKeepModeWarning() {
    const pane = document.getElementById('readingPane');
    if (!pane) return;
    let strip = document.getElementById('keepModeWarning');
    if (!strip) {
        strip = document.createElement('div');
        strip.className = 'keep-mode-warning';
        strip.id = 'keepModeWarning';
    }
    strip.innerHTML = `<span>⚠ ${escapeHtml(t('tickets.bulk.keep_warning').replace('%d', String(selectionCount())))}</span>
        ${bulkProgressHtml()}
        <span class="sel-keep-actions">${selectionActionsHtml(true)}</span>
        <button type="button" class="sel-keep-clear" onclick="clearSelectionToNone()">${escapeHtml(t('tickets.bulk.clear'))}</button>`;
    if (strip.parentElement !== pane || pane.firstChild !== strip) {
        pane.insertBefore(strip, pane.firstChild);
    }
    strip.style.display = 'flex';
}

/** Removes the "several selected" warning strip from the reading pane. */
function hideKeepModeWarning() {
    const strip = document.getElementById('keepModeWarning');
    if (strip) strip.remove();
}

/** Clear right down to nothing selected (the ✕ / Escape route). */
async function clearSelectionToNone() {
    if (window.TicketWorkspace?.isActive() && !await TicketWorkspace.canLeave()) return;
    window.TicketWorkspace?.dispose();
    selectedEmailIds.clear();
    selectionAnchorId = null;
    selectionFocusId  = null;
    selectedEmailId   = null;
    renderSelectionUi();
    onSelectionChanged({});
}

/** Select every row currently listed (Ctrl+A). */
function selectAllVisible() {
    const ids = visibleEmailIds();
    if (!ids.length) return;
    selectedEmailIds = new Set(ids);
    if (selectionAnchorId === null) selectionAnchorId = ids[0];
    selectionFocusId = ids[ids.length - 1];
    renderSelectionUi();
    onSelectionChanged({ fromKeys: true });
}

// ---------------------------------------------------------------------------
// Keyboard
// ---------------------------------------------------------------------------
//
//   ↑ / ↓              move the cursor and select just that row (and open it)
//   Shift + ↑ / ↓      extend the block from the anchor
//   Ctrl + ↑ / ↓       move the cursor WITHOUT changing the selection
//   Space              toggle the row under the cursor (pairs with Ctrl+arrows)
//   Ctrl + A           select everything listed
//   Escape             clear the selection
//
// Ctrl+arrows + Space is the pair that makes a keyboard-only analyst able to
// build a scattered selection — the keyboard equivalent of Ctrl+click, and the
// reason the cursor is tracked separately from the selection at all.

/**
 * Moves the keyboard cursor up or down the list.
 *
 * Plain arrows select and open the row, Shift extends the block from the anchor, and Ctrl moves
 * the cursor only, leaving the selection alone.
 */
function moveSelectionCursor(delta, { extend = false, keepSelection = false }) {
    const ids = visibleEmailIds();
    if (!ids.length) return;

    const from = selectionFocusId !== null ? ids.indexOf(selectionFocusId) : -1;
    let next = from === -1 ? (delta > 0 ? 0 : ids.length - 1) : from + delta;
    next = Math.max(0, Math.min(ids.length - 1, next));
    const nextId = ids[next];

    if (keepSelection) {                 // Ctrl+arrow — cursor only
        selectionFocusId = nextId;
        renderSelectionUi();
        scrollRowIntoView(nextId);
        return;
    }

    if (extend) {                        // Shift+arrow — range from the anchor
        if (selectionAnchorId === null) selectionAnchorId = selectionFocusId !== null ? selectionFocusId : nextId;
        const a = ids.indexOf(selectionAnchorId);
        const block = ids.slice(Math.min(a, next), Math.max(a, next) + 1);
        selectedEmailIds = new Set(block);
        selectionFocusId = nextId;
        renderSelectionUi();
        scrollRowIntoView(nextId);
        onSelectionChanged({ clickedId: nextId, fromKeys: true });
        return;
    }

    // Plain arrow — behave like a plain click.
    selectedEmailIds  = new Set([nextId]);
    selectionAnchorId = nextId;
    selectionFocusId  = nextId;
    renderSelectionUi();
    scrollRowIntoView(nextId);
    if (tableShownAlone()) return;   // the highlight moves; Enter or a click opens it
    selectEmail(nextId);
}

/** Scrolls the list's own scroll container so the row is visible, never the page itself. */
function scrollRowIntoView(emailId) {
    const row = document.querySelector(ticketRowSelector(`[data-email-id="${emailId}"]`));
    if (!row) return;

    // The table's rows take focus (tabIndex 0). If one has it, it must follow the
    // arrows - otherwise focus stays on the row first clicked, and keys aimed at
    // the highlighted row (Enter) land on that one instead.
    const f = document.activeElement;
    if (f && f !== row && f.classList && f.classList.contains('email-item') && row.tabIndex >= 0) row.focus({ preventScroll: true });

    // Scroll ONLY the list's own scroll container, never the page. Element.scrollIntoView()
    // can't be scoped — it scrolls every scrollable ancestor up to the document, so at the
    // end of the list it scrolls the whole window and drags the fixed header off the top
    // (the bug this replaces). Nudge the container's scrollTop by hand instead, and stop
    // short of <body>/<html> so nothing outside the pane ever moves.
    let box = row.parentElement;
    while (box && box !== document.body && box !== document.documentElement) {
        const oy = getComputedStyle(box).overflowY;
        if ((oy === 'auto' || oy === 'scroll') && box.scrollHeight > box.clientHeight) break;
        box = box.parentElement;
    }
    if (!box || box === document.body || box === document.documentElement) return;

    const rowRect = row.getBoundingClientRect();
    const boxRect = box.getBoundingClientRect();
    if (rowRect.top < boxRect.top) {
        box.scrollTop -= (boxRect.top - rowRect.top);
    } else if (rowRect.bottom > boxRect.bottom) {
        box.scrollTop += (rowRect.bottom - boxRect.bottom);
    }
}

/** Space — toggle the row under the cursor, the keyboard's Ctrl+click. */
function toggleFocusedRow() {
    if (selectionFocusId === null) return;
    if (selectedEmailIds.has(selectionFocusId)) selectedEmailIds.delete(selectionFocusId);
    else                                        selectedEmailIds.add(selectionFocusId);
    selectionAnchorId = selectionFocusId;
    renderSelectionUi();
    onSelectionChanged({ clickedId: selectionFocusId, fromKeys: true });
}

document.addEventListener('keydown', function (e) {
    // Never steal keys from a field, an editor, or an open modal — the inbox
    // shares this page with TinyMCE, the search box and a dozen dialogs.
    const el = document.activeElement;
    if (el && (el.tagName === 'INPUT' || el.tagName === 'TEXTAREA' || el.tagName === 'SELECT' || el.isContentEditable)) return;
    if (document.querySelector('.modal.active')) return;
    if (typeof tinymce !== 'undefined' && tinymce.activeEditor && tinymce.activeEditor.hasFocus && tinymce.activeEditor.hasFocus()) return;

    // TRAP: these are the LIST's keys, and the list is not always what the person
    // is looking at. In full screen it is hidden (CSS only - #emailList still
    // exists), and a floating window (the file viewer) has focus of its own. Taking
    // the arrows there moved between tickets nobody could see, and stopped a PDF
    // or the ticket itself from scrolling. Whatever has focus owns the keys.
    if (document.body.classList.contains('ticket-popout')) {
        // Nothing focused (a window over it has just closed, say): hand the key to
        // the ticket, so it scrolls rather than nothing at all.
        if ((!el || el === document.body) && /^(ArrowUp|ArrowDown|PageUp|PageDown|Home|End| )$/.test(e.key)) focusTicketScroller();
        return;
    }
    if (el && el.closest && el.closest('.fw-layer, .reading-pane, .ticket-table-splitter')) return;

    const ctrl = e.ctrlKey || e.metaKey;

    if (ctrl && (e.key === 'a' || e.key === 'A')) {
        if (!document.getElementById('emailList')) return;
        e.preventDefault();
        selectAllVisible();
        return;
    }
    if (e.key === 'Escape' && selectionCount() > 1) {
        e.preventDefault();
        clearSelectionToNone();
        return;
    }
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        if (!document.getElementById('emailList')) return;
        e.preventDefault();
        moveSelectionCursor(e.key === 'ArrowDown' ? 1 : -1, { extend: e.shiftKey, keepSelection: ctrl && !e.shiftKey });
        return;
    }
    if (e.key === ' ' && selectionFocusId !== null) {
        e.preventDefault();
        toggleFocusedRow();
        return;
    }
    if (e.key === 'Enter' && !e.defaultPrevented && !ctrl && !e.shiftKey && !e.altKey
        && selectionFocusId !== null && selectionCount() <= 1 && document.getElementById('emailList')) {
        e.preventDefault();
        enterRow(selectionFocusId);
    }
});

// ---------------------------------------------------------------------------
// Applying an action to the whole selection
// ---------------------------------------------------------------------------
//
// 🔑 A bulk action is deliberately "do the SINGLE action, N times" — the very
// same endpoint the one-ticket path uses, not a new bulk endpoint with its own
// SQL. Tickets is the busiest and most side-effect-laden module in the product
// (audit rows, SLA clocks, workflow triggers, notifications): a second write
// path would eventually drift from the first, and the symptom would be an
// action that silently skips an audit entry only when done in bulk.
//
// The cost is N requests. That is paid for with a small concurrency window so
// fifty tickets do not open fifty sockets, and a progress toast so a long run
// does not look like a hang.

// Chunk size. The server caps a single request at 100; chunking below that keeps
// each request short enough to stay well inside PHP's execution limit (each ticket
// runs the full service: audit, workflow dispatch, possibly a template email) and
// gives the progress counter something honest to count.
const BULK_CHUNK = 25;

// Live progress goes in OUR OWN surface, not the toast. `showToast(msg, type)`
// is a fire-and-forget shared component that auto-dismisses after four seconds
// and returns nothing — there is no handle to update. Teaching it to be sticky
// and updatable would change a component every module in the app depends on, for
// the benefit of one screen. The summary pane and the bar are both ours, so the
// counter lives there and the toast just reports the outcome.
let bulkBusy = null;   // { done, total, label } while a run is in flight

/**
 * Apply one change to every selected ticket.
 *
 * @param endpoint 'bulk_update_tickets.php' | 'bulk_delete_tickets.php'
 * @param payloadFor  (idsChunk) => body object
 * @param label       human label for the progress line and the result toast
 */
async function applyToSelection(endpoint, payloadFor, label) {
    const ids = selectedTicketIds();
    if (!ids.length) return;
    if (bulkBusy) return;                     // one run at a time

    const total = ids.length;
    let ok = 0;
    const failures = [];

    bulkBusy = { done: 0, total, label };
    updateSelectionSurfaces();

    for (let i = 0; i < ids.length; i += BULK_CHUNK) {
        const chunk = ids.slice(i, i + BULK_CHUNK);
        try {
            const res = await fetch(API_BASE + endpoint, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payloadFor(chunk))
            });
            const data = await res.json();
            if (data.success) {
                ok += (data.updated ?? data.deleted ?? 0);
                (data.failed || []).forEach(f => failures.push(f));
            } else {
                chunk.forEach(id => failures.push({ id, error: data.error || 'unknown' }));
            }
        } catch (err) {
            chunk.forEach(id => failures.push({ id, error: String(err) }));
        }
        bulkBusy.done = Math.min(total, i + chunk.length);
        updateSelectionSurfaces();
    }

    bulkBusy = null;

    if (!failures.length) {
        showToast(t('tickets.bulk.done').replace('%d', String(ok)).replace('%s', label), 'success');
    } else {
        // Never report a partial run as a success — say exactly how many failed.
        showToast(t('tickets.bulk.partial').replace('%d', String(ok)).replace('%f', String(failures.length)), 'error');
        console.warn('Bulk action failures:', failures);
    }

    await loadEmails();
    if (typeof loadFolderCounts === 'function') loadFolderCounts();
    renderSelectionUi();
}

/** Set one field across the selection. */
async function bulkSetField(fields, label) {
    // Closing several at once asks the mandatory-fields question first, the
    // same as closing one (see confirmCloseWithMandatoryFields()).
    if (fields && isClosedStatusName(fields.status) && !bulkBusy
            && !(await confirmCloseWithMandatoryFields(selectedTicketIds()))) {
        return;
    }
    return applyToSelection('bulk_update_tickets.php',
        chunk => ({ ticket_ids: chunk, fields: fields }), label);
}

// ---------------------------------------------------------------------------
// The action dropdown on the summary pane / bar
// ---------------------------------------------------------------------------
// Built from the SAME lookups the right-click submenus use, so a status added in
// settings appears in both without a second registration.

/**
 * Opens the drop-down of choices (status, priority, department or assignee) for a bulk action button.
 *
 * Picking an item applies it to every selected ticket through bulkSetField().
 */
function openSelectionMenu(event, kind) {
    event.stopPropagation();
    closeSelectionMenu();

    let items = [];
    if (kind === 'status') {
        items = ticketStatuses.map(s => ({
            label: s.name,
            colour: s.colour,
            run: () => bulkSetField({ status: s.name }, t('tickets.bulk.label_status'))
        }));
    } else if (kind === 'priority') {
        items = [{ label: t('tickets.context.clear_priority'), italic: true,
                   run: () => bulkSetField({ priority_id: null }, t('tickets.bulk.label_priority')) }]
            .concat(prioritiesForTickets(selectedEmails()).map(p => ({
                label: p.name,
                colour: p.colour,
                run: () => bulkSetField({ priority_id: p.id }, t('tickets.bulk.label_priority'))
            })));
    } else if (kind === 'department') {
        items = [{ label: t('tickets.context.clear_department'), italic: true,
                   run: () => bulkSetField({ department_id: null }, t('tickets.bulk.label_department')) }]
            .concat(departments.map(d => ({
                label: d.name,
                run: () => bulkSetField({ department_id: d.id }, t('tickets.bulk.label_department'))
            })));
    } else if (kind === 'assignee') {
        items = [{ label: t('tickets.context.clear_assignee'), italic: true,
                   run: () => bulkSetField({ assigned_analyst_id: null }, t('tickets.bulk.label_assignee')) }]
            .concat(assignableAnalysts(Array.from(selectedEmailIds).map(id => emails.find(e => e.id == id)).filter(Boolean)).map(a => ({
                label: a.full_name || a.username,
                run: () => bulkSetField({ assigned_analyst_id: a.id }, t('tickets.bulk.label_assignee'))
            })));
    }

    if (!items.length) return;

    const menu = document.createElement('div');
    menu.className = 'sel-dropdown';
    menu.id = 'selectionDropdown';
    menu.innerHTML = items.map((it, i) => `
        <button type="button" class="sel-dropdown-item" data-i="${i}">
            ${it.colour ? `<span class="ctx-status-swatch" style="background:${escapeHtml(it.colour)};"></span>` : ''}
            <span${it.italic ? ' style="font-style:italic;color:var(--text-muted,#888);"' : ''}>${escapeHtml(it.label)}</span>
        </button>`).join('');
    document.body.appendChild(menu);

    menu.querySelectorAll('.sel-dropdown-item').forEach(btn => {
        btn.addEventListener('click', () => {
            const it = items[Number(btn.dataset.i)];
            closeSelectionMenu();
            it.run();
        });
    });

    // Position under the button that opened it, flipped if it would overflow.
    const r = event.currentTarget.getBoundingClientRect();
    const mr = menu.getBoundingClientRect();
    let x = r.left, y = r.bottom + 4;
    if (x + mr.width  > window.innerWidth)  x = window.innerWidth  - mr.width  - 8;
    if (y + mr.height > window.innerHeight) y = Math.max(8, r.top - mr.height - 4);
    menu.style.left = x + 'px';
    menu.style.top  = y + 'px';
}

/** Removes the bulk action drop-down. */
function closeSelectionMenu() {
    const m = document.getElementById('selectionDropdown');
    if (m) m.remove();
}
document.addEventListener('click', function (e) {
    const m = document.getElementById('selectionDropdown');
    if (m && !m.contains(e.target)) closeSelectionMenu();
});
window.addEventListener('scroll', closeSelectionMenu, true);

/** Asks for confirmation, then moves every selected ticket to Trash and clears the selection. */
async function bulkDeleteSelection() {
    const n = selectionCount();
    if (!n) return;
    const okToGo = await showConfirm({
        title: t('tickets.bulk.delete_title'),
        message: t('tickets.bulk.delete_message').replace('%d', String(n)),
        okLabel: t('tickets.bulk.delete'),
        okClass: 'danger'
    });
    if (!okToGo) return;

    await applyToSelection('bulk_delete_tickets.php',
        chunk => ({ ticket_ids: chunk }), t('tickets.bulk.label_delete'));
    clearSelectionToNone();
}

/** The progress line both surfaces show mid-run. */
function bulkProgressHtml() {
    if (!bulkBusy) return '';
    return `<div class="sel-progress">
                <span class="spinner-inline"></span>
                ${escapeHtml(bulkBusy.label)} — ${bulkBusy.done}/${bulkBusy.total}
            </div>`;
}

// Select and display email by email ID. Mutation callbacks pass refresh:true
// so a delayed response updates the retained ticket without navigating to it.
async function selectEmail(emailId, {refresh = false} = {}) {
    if (window.TicketWorkspace?.isActive() && selectedEmailId !== emailId && !await TicketWorkspace.canLeave()) return;
    const sameTicket = currentEmail && (currentEmail.id === emailId || (emailId < 0 && Number(currentEmail.ticket_id) === -emailId));
    const retained = !refresh && sameTicket && (ticketPopoutPaused || tableShownAlone());
    if (!refresh) {
        ticketPopoutPaused = false;
        window.TicketTable?.showDetail();
    }
    // Back keeps the editor in the DOM. Reopening it must not fetch and replace
    // that DOM, which would lose its drafts; invalidate any older read instead.
    if (retained) {
        ticketSelectionGeneration++;
        selectedEmailId = selectionAnchorId = selectionFocusId = emailId;
        selectedEmailIds = new Set([emailId]);
        setSelectedEmailRow(emailId);
        syncPopoutToTicketState(true);
        return;
    }
    // 🔑 A NEGATIVE ID IS A TICKET WITH NO EMAIL. get_emails.php sends
    // COALESCE(le.id, -t.id), so the sign says which kind of thing the row is.
    // Selection, drag and the highlight all work off this id unchanged; only
    // the way the reading pane is loaded differs.
    if (emailId < 0) {
        selectedEmailIds  = new Set([emailId]);
        selectionAnchorId = emailId;
        selectionFocusId  = emailId;
        setSelectedEmailRow(emailId);
        return loadTicketById(-emailId, {refresh});
    }
    selectedEmailId = emailId;
    const selectionGeneration = ++ticketSelectionGeneration;
    // Opening a single ticket collapses the selection to it, so the highlight,
    // the reading pane and what an action would hit can never disagree. Callers
    // that want a multi-selection never route through here.
    if (!(selectedEmailIds.size > 1 && selectedEmailIds.has(emailId))) {
        selectedEmailIds  = new Set([emailId]);
        selectionAnchorId = emailId;
        selectionFocusId  = emailId;
    }
    setSelectedEmailRow(emailId);

    const readingPane = document.getElementById('readingPane');

    // Avoid the blank-pane flicker when switching between tickets: keep the
    // current ticket on screen during the (usually instant) fetch and swap
    // straight to the new one. Only blank to a spinner when the pane is empty
    // (first open), or if the fetch is actually slow — a delayed timer covers
    // that so a slow network still gives feedback.
    const hadTicket = !!currentEmail;
    let spinnerTimer = null;
    if (!hadTicket) {
        readingPane.innerHTML = '<div class="loading"><div class="spinner"></div></div>';
    } else {
        spinnerTimer = setTimeout(() => {
            if (selectionGeneration !== ticketSelectionGeneration || (window.TicketWorkspace?.isActive() && Number(currentEmail?.id) === Number(emailId))) return;
            readingPane.innerHTML = '<div class="loading"><div class="spinner"></div></div>';
        }, 250);
    }

    try {
        const response = await fetch(`${API_BASE}get_email_detail.php?id=${emailId}`);
        const data = await response.json();
        if (spinnerTimer) clearTimeout(spinnerTimer);
        if (selectionGeneration !== ticketSelectionGeneration) return;

        if (data.success) {
            displayEmail(data.email, data.recordings || []);
        } else {
            readingPane.innerHTML = '<div class="reading-pane-empty">Error loading email</div>';
            syncPopoutToTicketState(false);
        }
    } catch (error) {
        if (spinnerTimer) clearTimeout(spinnerTimer);
        if (selectionGeneration !== ticketSelectionGeneration) return;
        console.error('Error:', error);
        readingPane.innerHTML = '<div class="reading-pane-empty">Failed to load email</div>';
        syncPopoutToTicketState(false);
    }
}

// Load and display ticket by ticket ID (from URL parameter)
async function loadTicketById(ticketId, {refresh = false} = {}) {
    if (window.TicketWorkspace?.isActive() && Number(currentEmail?.ticket_id) !== Number(ticketId) && !await TicketWorkspace.canLeave()) return;
    if (!refresh) {
        ticketPopoutPaused = false;
        window.TicketTable?.showDetail();
    }
    const selectionGeneration = ++ticketSelectionGeneration;
    const readingPane = document.getElementById('readingPane');
    if (!(window.TicketWorkspace?.isActive() && Number(currentEmail?.ticket_id) === Number(ticketId)))
    readingPane.innerHTML = '<div class="loading"><div class="spinner"></div></div>';

    try {
        const response = await fetch(`${API_BASE}get_email_detail.php?ticket_id=${ticketId}`);
        const data = await response.json();
        if (selectionGeneration !== ticketSelectionGeneration) return;
        if (data.success) {
            // For a ticket with no email the row id is the negative ticket id,
            // so keep using that or the highlight would clear itself.
            selectedEmailId = data.email.id !== null ? data.email.id : -ticketId;
            renderEmailList();
            displayEmail(data.email, data.recordings || []);
        } else {
            readingPane.innerHTML = '<div class="reading-pane-empty">Ticket not found</div>';
            syncPopoutToTicketState(false);
        }
    } catch (error) {
        if (selectionGeneration !== ticketSelectionGeneration) return;
        console.error('Error:', error);
        readingPane.innerHTML = '<div class="reading-pane-empty">Failed to load ticket</div>';
        syncPopoutToTicketState(false);
    }
}

/** The flag belongs to the ticket, even when this analyst chooses the reading pane. */
function buildWorkspaceBadge(email) {
    return window.TICKET_WORKSPACE?.mode === 'selected' && Number(email.is_workspace) === 1
        ? '<span class="tw-workspace-badge">' + escapeHtml(t('tickets.workspace.badge')) + '</span>' : '';
}

function buildWorkspaceAction(email) {
    const config = window.TICKET_WORKSPACE;
    if (!email || email.deleted_datetime || config?.mode !== 'selected' || !config.ready || !config.can_write) return '';
    const on = Number(email.is_workspace) === 1;
    // Same shape as the items togglePaneMoreMenu() copies from the toolbar: an
    // icon span, then the label, so it lines up with Audit, Export and the rest.
    return `<button type="button" onclick="setTicketWorkspace(${!on})">
                <span class="action-btn-icon">${on ? '↩️' : '🗂️'}</span>
                <span>${escapeHtml(t('tickets.workspace.' + (on ? 'back_to_pane' : 'make_workspace')))}</span>
            </button>`;
}

async function setTicketWorkspace(value) {
    if (!currentEmail || !await TicketWorkspace.canLeave()) return;
    const id = Number(currentEmail.ticket_id);
    ticketPendingWrites++;
    try {
        const response = await fetch(API_BASE + 'assign_ticket.php', {
            method: 'POST', headers: {'Content-Type':'application/json'},
            body: JSON.stringify({ticket_id:id, workspace:value})
        });
        const result = await response.json();
        if (!response.ok || !result.success) throw new Error(result.error || t('tickets.workspace.save_failed'));
        if (Number(currentEmail?.ticket_id) === id) {
            TicketWorkspace.releaseTask();
            currentEmail.is_workspace = value ? 1 : 0;
        }
    } catch (error) {
        showToast(error.message || t('tickets.workspace.save_failed'), 'error');
    } finally {
        ticketPendingWrites--;
        // Read after the save rather than trusting a poll with the old flag.
        if (Number(currentEmail?.ticket_id) === id) loadTicketById(id, {refresh: true});
    }
}

// Display email in reading pane
/**
 * The buttons that arrive AFTER the reading pane is drawn - Checklist, Watch and
 * Forms - each from its own script, once its own request for the new ticket
 * answers. Each used to be inserted at the front of the toolbar when it arrived,
 * so on every ticket switch the row was rebuilt without them and every other
 * button jumped left, then right, then right again, in whatever order the answers
 * came back. Ed noticed it as "jarring".
 *
 * Now the rebuild keeps them: takeLateToolbarButtons() lifts the previous ticket's
 * buttons out before the pane is replaced, keepLateToolbarButtons() puts the same
 * elements back in the same place, dimmed and disabled ("pending"), and each
 * script's own render updates its button in place and clears the pending state
 * (lateToolbarButtonReady). Nothing moves unless the new ticket really has a
 * different set of buttons - then only that button comes or goes.
 *
 * TRAP: these are the SAME elements, so anything a script fixed at creation time
 * goes with them. Each script must set its click handler for the CURRENT ticket on
 * every render, not only when it creates the button (the Checklist button used to
 * open the ticket it was created for). And a script that decides there is no button
 * for this ticket must REMOVE it, or it would stay dimmed - backed up by a timeout
 * here that removes anything still pending after 15 seconds.
 */
const LATE_TOOLBAR_BUTTONS = ['btnSopChecklists', 'btnTicketWatch', 'btnTicketForms'];

/** Lifts the late buttons out of the current toolbar, in order, before the pane is redrawn. */
function takeLateToolbarButtons(pane) {
    const toolbar = pane && pane.querySelector('.action-toolbar');
    // Desktop only. On a phone, mobile.js folds the toolbar into its own More menu
    // when the row is built (buildToolbarOverflow), counting the buttons present then;
    // carrying these over would change which buttons a phone shows. The phone keeps
    // its own behaviour, untouched.
    if (!toolbar || window.matchMedia('(max-width: 768px)').matches) return [];
    return LATE_TOOLBAR_BUTTONS.map(id => document.getElementById(id))
        .filter(btn => btn && toolbar.contains(btn))
        .map(btn => { btn.remove(); return btn; });
}

/** Puts the previous ticket's late buttons back at the front of the new toolbar, pending until their scripts answer. */
function keepLateToolbarButtons(pane, buttons, ticketId) {
    const toolbar = pane && pane.querySelector('.action-toolbar');
    if (!toolbar || !buttons.length) return;
    const anchor = toolbar.firstChild;
    const token = String(++lateToolbarSeq) + ':' + ticketId;   // this switch only - a later switch re-tags
    buttons.forEach(btn => {
        btn.disabled = true;
        btn.classList.add('action-btn-pending');
        btn.setAttribute('aria-busy', 'true');
        btn.dataset.pending = token;
        toolbar.insertBefore(btn, anchor);
    });
    setTimeout(() => {
        buttons.forEach(btn => { if (btn.isConnected && btn.dataset.pending === token) btn.remove(); });
    }, 15000);
}
let lateToolbarSeq = 0;

/** Called by a late button's own script once it has drawn the button for the current ticket. */
function lateToolbarButtonReady(btn) {
    if (!btn) return;
    btn.disabled = false;
    btn.classList.remove('action-btn-pending');
    btn.removeAttribute('aria-busy');
    delete btn.dataset.pending;
}

function displayEmail(email, recordings) {
    if (window.TicketWorkspace?.holdRender(email, recordings)) return;
    ticketRenderGeneration++;
    currentEmail = email;
    currentRecordings = recordings || [];

    // The recent trail (#124). Here rather than in loadTicketById() because
    // EVERY way of putting a ticket in the reading pane ends up in this
    // function — the list, a deep link, a search result, the previous/next
    // keys — and a hook per entry point would have missed one.
    if (window.trailVisit) window.trailVisit('ticket', email.ticket_id);
    const readingPane = document.getElementById('readingPane');

    // Build department dropdown
    const departmentOptions = departments.map(dept =>
        `<option value="${dept.id}" ${email.department_id == dept.id ? 'selected' : ''}>${escapeHtml(dept.name)}</option>`
    ).join('');

    // Multi-company only: a Company picker (move the ticket) + a soft wrong-company
    // warning. Both stay empty on a single-company install, so nothing changes at N=1.
    let companyField = '';
    let companyWarningBanner = '';
    if (isMultiCompany) {
        const defaultCo = moveCompanies.find(c => c.is_default) || {};
        const currentTid = (email.tenant_id != null) ? email.tenant_id : defaultCo.id;
        const companyOptions = moveCompanies.map(c =>
            `<option value="${c.id}" ${String(currentTid) === String(c.id) ? 'selected' : ''}>${escapeHtml(c.name)}</option>`
        ).join('');
        companyField = `
            <div class="toolbar-field">
                <label class="toolbar-label">${escapeHtml(t('tickets.reading_pane.field_company'))}</label>
                <select class="toolbar-select" id="companySelect" onchange="moveTicketCompany()">
                    ${companyOptions}
                </select>
            </div>`;
        if (email.company_warning) {
            const w = email.company_warning;
            // GH #228: translated (it was English-only), and Dismiss is remembered
            // on the ticket - see dismissCompanyWarning().
            const wcText = t('tickets.reading_pane.wrong_company_text', {
                filed: '<strong>' + escapeHtml(email.company_name || '') + '</strong>',
                requester: escapeHtml(w.requester),
                suggested: '<strong>' + escapeHtml(w.suggested_name) + '</strong>'
            });
            companyWarningBanner = `
                <div class="wrong-company-banner">
                    <span class="wrong-company-text">⚠ ${wcText}</span>
                    <span class="wrong-company-actions">
                        <button class="action-btn action-btn-primary" onclick="moveTicketCompany(${w.suggested_id})">${escapeHtml(t('tickets.reading_pane.wrong_company_move', { name: w.suggested_name }))}</button>
                        <button class="action-btn" onclick="dismissCompanyWarning(this, ${w.suggested_id})">${escapeHtml(t('tickets.reading_pane.wrong_company_dismiss'))}</button>
                    </span>
                </div>`;
        }
    }

    // Build ticket type dropdown.
    // ⚠️ From the TICKET's company, not the page's (#1554) — see listForTicket().
    const typesForThis = listForTicket(ticketTypesByCompany, ticketTypes, email);
    const ticketTypeOptions = typesForThis.map(type =>
        `<option value="${type.id}" ${email.ticket_type_id == type.id ? 'selected' : ''}>${escapeHtml(type.name)}</option>`
    ).join('');

    // Build status dropdown from the active ticket_statuses lookup
    const statusOptions = ticketStatuses.map(s =>
        `<option value="${escapeHtml(s.name)}" ${email.status === s.name ? 'selected' : ''}>${escapeHtml(s.name)}</option>`
    ).join('');

    // Build priority dropdown from the active ticket_priorities lookup.
    // A blank option lets the user clear the priority — useful since priority
    // is nullable and not every ticket needs an SLA-driving priority assigned.
    // The ticket's company's list; a current priority it no longer offers still shows, so opening the ticket changes nothing.
    const prioritiesForThis = prioritiesForTicket(email);
    const keepCurrent = email.priority_id != null && !prioritiesForThis.some(p => p.id == email.priority_id)
        ? `<option value="${email.priority_id}" selected>${escapeHtml(email.priority || '')}</option>` : '';
    const priorityOptions = keepCurrent + prioritiesForThis.map(p =>
        `<option value="${p.id}" ${email.priority_id == p.id ? 'selected' : ''}>${escapeHtml(p.name)}</option>`
    ).join('');

    // Which team owns the ticket (#1566).
    //
    // ⚠️ Rendered ONLY when the install actually has teams. A fresh install has
    // none, so this is the default rather than an edge case — nothing appears,
    // nothing to turn off, nothing new to learn. The blank option is how a
    // ticket is taken back out of a queue, and it never touches the analyst.
    const teamField = ticketTeams.length ? `
                    <div class="toolbar-field">
                        <label class="toolbar-label">${escapeHtml(t('tickets.reading_pane.field_team'))}</label>
                        <select class="toolbar-select" id="teamSelect" onchange="assignTeam()">
                            <option value=""></option>
                            ${ticketTeams.map(tm =>
                                `<option value="${tm.id}" ${email.assigned_team_id == tm.id ? 'selected' : ''}>${escapeHtml(tm.name)}</option>`
                            ).join('')}
                        </select>
                    </div>` : '';

    // Build ticket origin dropdown — the TICKET's company (#1554).
    const originOptions = listForTicket(ticketOriginsByCompany, ticketOrigins, email).map(origin =>
        `<option value="${origin.id}" ${email.origin_id == origin.id ? 'selected' : ''}>${escapeHtml(origin.name)}</option>`
    ).join('');

    // Classification fields (#1540). Each renders only if its switch is on for
    // this company — three independent answers, so "category off, category at
    // close on" is a real and supported setup and nothing here couples them.
    //
    // The two category pickers share one tree and are filtered by the ticket's
    // CURRENT type; changing the type re-filters both (see assignTicketType).
    // ⚠️ Both the LISTS and the SWITCHES come from the ticket's company (#1554).
    // Whether the category field appears at all is a per-company answer, so a
    // consolidated board can legitimately show it on one school's ticket and not
    // on the next one down the list.
    const clsFor = (allCompaniesView && classificationByCompany)
        ? (classificationByCompany[ticketCompanyId(email)]
           || classificationByCompany[String(ticketCompanyId(email))]
           || ticketClassification)
        : ticketClassification;

    const classificationFields = [
        clsFor.category ? `
                    <div class="toolbar-field">
                        <label class="toolbar-label">${escapeHtml(t('tickets.reading_pane.field_category'))}</label>
                        <select class="toolbar-select" id="categorySelect" onchange="assignCategory()"${ticketCategoryPicker === 'levels' ? ' data-cat-cascade' : ''}>
                            <option value=""></option>
                            ${categoryOptionsFor(email.ticket_type_id, email.category_id, email)}
                        </select>
                    </div>` : '',
        clsFor.closure_category ? `
                    <div class="toolbar-field">
                        <label class="toolbar-label">${escapeHtml(t('tickets.reading_pane.field_closure_category'))}</label>
                        <select class="toolbar-select" id="closureCategorySelect" onchange="assignClosureCategory()"${ticketCategoryPicker === 'levels' ? ' data-cat-cascade' : ''}>
                            <option value=""></option>
                            ${categoryOptionsFor(email.ticket_type_id, email.closure_category_id, email)}
                        </select>
                    </div>` : '',
        clsFor.resolution_code ? `
                    <div class="toolbar-field">
                        <label class="toolbar-label">${escapeHtml(t('tickets.reading_pane.field_resolution_code'))}</label>
                        <select class="toolbar-select" id="resolutionCodeSelect" onchange="assignResolutionCode()">
                            <option value=""></option>
                            ${listForTicket(ticketCodesByCompany, ticketResolutionCodes, email).map(c =>
                                `<option value="${c.id}" ${email.resolution_code_id == c.id ? 'selected' : ''}>${escapeHtml(c.name)}</option>`
                            ).join('')}
                        </select>
                    </div>` : ''
    ].join('');

    // Build first time fix dropdown
    const firstTimeFixOptions = `
        <option value="" ${email.first_time_fix === null ? 'selected' : ''}>--</option>
        <option value="1" ${email.first_time_fix === true || email.first_time_fix === 1 ? 'selected' : ''}>${escapeHtml(t('tickets.reading_pane.opt_yes'))}</option>
        <option value="0" ${email.first_time_fix === false || email.first_time_fix === 0 ? 'selected' : ''}>${escapeHtml(t('tickets.reading_pane.opt_no'))}</option>
    `;

    // Build IT training provided dropdown
    const itTrainingOptions = `
        <option value="" ${email.it_training_provided === null ? 'selected' : ''}>--</option>
        <option value="1" ${email.it_training_provided === true || email.it_training_provided === 1 ? 'selected' : ''}>${escapeHtml(t('tickets.reading_pane.opt_yes'))}</option>
        <option value="0" ${email.it_training_provided === false || email.it_training_provided === 0 ? 'selected' : ''}>${escapeHtml(t('tickets.reading_pane.opt_no'))}</option>
    `;

    // Build owner/analyst dropdown
    const ownerOptions = assignableAnalysts([email], email.owner_id).map(analyst =>
        `<option value="${analyst.id}" ${email.owner_id == analyst.id ? 'selected' : ''}>${escapeHtml(analyst.full_name)}</option>`
    ).join('');

    // Build summary values for collapsed view
    const summaryDept = getDisplayName('department', email.department_id) || t('tickets.reading_pane.summary_none');
    // A ticket with no status reads as "none". It used to claim "Open", which is
    // why #79 looked self-contradictory: the header said Open while the list row
    // and the Status dropdown correctly showed nothing.
    const summaryStatus = email.status || t('tickets.reading_pane.summary_none');
    const summaryOwner = getDisplayName('owner', email.owner_id) || t('tickets.reading_pane.summary_unassigned');

    // When the open ticket is in the trash, lead with a banner offering Restore /
    // Delete forever instead of the usual workflow actions.
    const isTrashed = !!email.deleted_datetime;
    const trashBanner = isTrashed ? `
        <div style="background:#fdeceb;border:1px solid #e6c4c4;border-radius:var(--radius-lg, 8px);padding:var(--space-3, 12px) var(--space-4, 16px);margin:0 0 14px;display:flex;align-items:center;gap:14px;flex-wrap:wrap;">
            <span style="font-size:var(--font-size-2xl, 18px);">🗑️</span>
            <span style="color:#b71c1c;font-weight:600;flex:1;min-width:180px;">This ticket is in the trash — its actions are disabled until you restore it.</span>
            <button onclick="restoreTicketFromTrash(${email.ticket_id})" style="font-size:var(--font-size-md, 13px);padding:6px 14px;border:1px solid #c8d6cf;background:#eefaf2;color:#1b7a43;border-radius:5px;cursor:pointer;font-weight:600;">↩ Restore</button>
            <button onclick="permanentlyDeleteFromTrash(${email.ticket_id}, ${jsArg(email.ticket_number || '')})" style="font-size:var(--font-size-md, 13px);padding:6px 14px;border:1px solid #e6c4c4;background:#fff;color:#b71c1c;border-radius:5px;cursor:pointer;font-weight:600;">✕ Delete forever</button>
        </div>` : '';

    const workspace = !!window.TicketWorkspace?.enabled(email);
    // TRAP: define controls once and choose their destinations while rendering.
    // Relocating a rendered classic pane would quietly lose future controls.
    const propertyFields = {
        // GH #218: '' when this ticket's company hides Department - in the classic pane
        // and the workspace alike, since both are filled from this one list.
        department: !deptShownFor(email) ? '' : `<div class="toolbar-field">
                        <label class="toolbar-label">${escapeHtml(t('tickets.reading_pane.field_department'))}</label>
                        <select class="toolbar-select" id="departmentSelect" onchange="assignDepartment()">
                            <option value=""></option>
                            ${departmentOptions}
                        </select>
                    </div>`,
        type: `<div class="toolbar-field">
                        <label class="toolbar-label">${escapeHtml(t('tickets.reading_pane.field_type'))}</label>
                        <select class="toolbar-select" id="ticketTypeSelect" onchange="assignTicketType()">
                            <option value=""></option>
                            ${ticketTypeOptions}
                        </select>
                    </div>`,
        classification: `${classificationFields}`,
        status: `<div class="toolbar-field">
                        <label class="toolbar-label">${escapeHtml(t('tickets.reading_pane.field_status'))}</label>
                        <select class="toolbar-select" id="statusSelect" onchange="assignStatus()">
                            ${statusOptions}
                        </select>
                    </div>`,
        priority: `<div class="toolbar-field">
                        <label class="toolbar-label">${escapeHtml(t('tickets.reading_pane.field_priority'))}</label>
                        <select class="toolbar-select" id="prioritySelect" onchange="assignPriority()">
                            <option value=""></option>
                            ${priorityOptions}
                        </select>
                    </div>`,
        sensitivity: `<div class="toolbar-field" title="${escapeHtml(t('tickets.reading_pane.sensitivity_help'))}">
                        <label class="toolbar-label">${escapeHtml(t('tickets.reading_pane.field_sensitivity'))}</label>
                        <select class="toolbar-select${email.sensitivity === 'confidential' ? ' is-confidential' : ''}" id="sensitivitySelect" onchange="assignSensitivity()">
                            <option value="normal" ${email.sensitivity !== 'confidential' ? 'selected' : ''}>${escapeHtml(t('tickets.reading_pane.sensitivity_normal'))}</option>
                            <option value="confidential" ${email.sensitivity === 'confidential' ? 'selected' : ''}>${escapeHtml(t('tickets.reading_pane.sensitivity_confidential'))}</option>
                        </select>
                    </div>`,
        origin: `<div class="toolbar-field">
                        <label class="toolbar-label">${escapeHtml(t('tickets.reading_pane.field_origin'))}</label>
                        <select class="toolbar-select" id="originSelect" onchange="assignOrigin()">
                            <option value=""></option>
                            ${originOptions}
                        </select>
                    </div>`,
        // GH #311: where the ticket is about - the company's own locations or a
        // shared one. Drawn with just the current one; loadTicketLocationOptions()
        // fills the rest after the pane is drawn.
        location: `<div class="toolbar-field">
                        <label class="toolbar-label">${escapeHtml(t('tickets.reading_pane.field_location'))}</label>
                        <select class="toolbar-select" id="locationSelect" onchange="assignLocation()">
                            <option value=""></option>
                            ${email.location_id ? `<option value="${Number(email.location_id)}" selected>${escapeHtml(email.location_path || '')}</option>` : ''}
                        </select>
                    </div>`,
        firstTimeFix: `<div class="toolbar-field">
                        <label class="toolbar-label">${escapeHtml(t('tickets.reading_pane.field_first_time_fix'))}</label>
                        <select class="toolbar-select" id="firstTimeFixSelect" onchange="assignFirstTimeFix()">
                            ${firstTimeFixOptions}
                        </select>
                    </div>`,
        training: `<div class="toolbar-field">
                        <label class="toolbar-label">${escapeHtml(t('tickets.reading_pane.field_it_training'))}</label>
                        <select class="toolbar-select" id="itTrainingSelect" onchange="assignItTraining()">
                            ${itTrainingOptions}
                        </select>
                    </div>`,
        team: `${teamField}`,
        owner: `<div class="toolbar-field">
                        <label class="toolbar-label">${escapeHtml(t('tickets.reading_pane.field_owner'))}</label>
                        <select class="toolbar-select" id="ownerSelect" onchange="assignOwner()">
                            <option value=""></option>
                            ${ownerOptions}
                        </select>
                    </div>`,
        company: `${companyField}`,
        custom: `<div class="tf-panel-fields" id="ticketCustomFields"></div>`,
    };
    const propertyFieldsHtml = workspace
        ? TicketWorkspace.fieldGroup('classification', [propertyFields.department,propertyFields.type,propertyFields.classification,propertyFields.status,propertyFields.priority].join('')) +
          TicketWorkspace.fieldGroup('responsibility', [propertyFields.team,propertyFields.owner,propertyFields.company,propertyFields.sensitivity].join('')) +
          TicketWorkspace.fieldGroup('other', [propertyFields.origin,propertyFields.location,propertyFields.firstTimeFix,propertyFields.training,propertyFields.custom].join(''))
        : Object.values(propertyFields).join('');
    const summaryHtml = `                <div class="ticket-properties-summary">
                    ${buildWorkspaceBadge(email)}
                    <!-- Discussion #62: shown with the panel collapsed too, so nobody works a
                         confidential ticket without seeing that it is one. -->
                    <span class="summary-confidential" id="summaryConfidential" ${email.sensitivity === 'confidential' ? '' : 'hidden'} title="${escapeHtml(t('tickets.reading_pane.sensitivity_help'))}">${confidentialIcon()}${escapeHtml(t('tickets.reading_pane.sensitivity_confidential'))}</span>
                    ${deptShownFor(email) ? `<span class="ticket-properties-summary-item">
                        <span class="ticket-properties-summary-label">${escapeHtml(t('tickets.reading_pane.summary_dept'))}</span>
                        <span class="ticket-properties-summary-value" id="summaryDept">${escapeHtml(summaryDept)}</span>
                    </span>` : ''}
                    <span class="ticket-properties-summary-item">
                        <span class="ticket-properties-summary-label">${escapeHtml(t('tickets.reading_pane.summary_status'))}</span>
                        <span class="ticket-properties-summary-value" id="summaryStatus">${escapeHtml(summaryStatus)}</span>
                    </span>
                    <span class="ticket-properties-summary-item">
                        <span class="ticket-properties-summary-label">${escapeHtml(t('tickets.reading_pane.summary_owner'))}</span>
                        <span class="ticket-properties-summary-value" id="summaryOwner">${escapeHtml(summaryOwner)}</span>
                    </span>
                </div>
`;
    const propertiesHtml = `
        <div class="ticket-properties-container" id="ticketPropertiesContainer">
            <div class="ticket-properties-header" onclick="toggleTicketProperties(event)">
                <div class="ticket-properties-title">
                    <span class="ticket-properties-chevron">&#9660;</span>
                    ${escapeHtml(t('tickets.reading_pane.properties_title'))}
                </div>
                ${workspace ? '' : summaryHtml}
            </div>
            <div class="ticket-properties-panel">
                <div class="ticket-toolbar">
                    ${propertyFieldsHtml}
                </div>
            </div>
        </div>
`;
    const headerHtml = `        <div class="email-header">
            <div class="email-subject-line">
                <span class="email-subject-text">${escapeHtml(t('tickets.reading_pane.ticket_label'))} ${escapeHtml(email.ticket_number || '')} - ${escapeHtml(email.subject)}</span>
                <button class="icon-btn ticket-popout-toggle" onclick="toggleTicketPopout()" title="${escapeHtml(t('tickets.reading_pane.toggle_fullscreen'))}" aria-label="${escapeHtml(t('tickets.reading_pane.toggle_fullscreen'))}">
                    <svg class="popout-icon-expand" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 3 21 3 21 9"/><polyline points="9 21 3 21 3 15"/><line x1="21" y1="3" x2="14" y2="10"/><line x1="3" y1="21" x2="10" y2="14"/></svg>
                    <svg class="popout-icon-contract" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="4 14 10 14 10 20"/><polyline points="20 10 14 10 14 4"/><line x1="14" y1="10" x2="21" y2="3"/><line x1="3" y1="21" x2="10" y2="14"/></svg>
                </button>
            </div>
            ${/* The header says who the TICKET is for - requester, participants, when it was
                  opened. Never one message's From / To / Cc / Date: it used to show whichever
                  message was open (usually our own acknowledgement), so "From" was the service
                  desk, Change requester sat beside someone who was not the requester, and the
                  first email's Cc was nowhere to be seen. Each message in the thread now says
                  who it went to (threadRecipientsHtml). Ed, 28 Nov 2026. */''}
            <div class="email-meta">
                <div class="email-meta-row">
                    <div class="email-meta-label">${escapeHtml(t('tickets.change_requester.requester'))}</div>
                    <div class="email-meta-value">${email.requester_email || email.requester_name
                        ? requesterPhotoHtml(email) + linkPerson(senderLabel(email.requester_name, email.requester_email, true), email.requester_email, email.user_id) + requesterDialHtml(email)
                        : '<span class="participant-none">' + escapeHtml(t('tickets.reading_pane.requester_none')) + '</span>'}
                        <a href="#" class="req-change-link" onclick="event.preventDefault();openChangeRequester();">${escapeHtml(t('tickets.change_requester.link'))}</a></div>
                </div>
                ${/* GH #432: participants - filled by ticket-participants.js, hidden until it says to show. */''}
                <div class="email-meta-row" id="ticketParticipantsRow" style="display:none">
                    <div class="email-meta-label">${escapeHtml(t('tickets.participants.label'))}</div>
                    <div class="email-meta-value"></div>
                </div>
                ${email.ticket_created ? `
                <div class="email-meta-row">
                    <div class="email-meta-label">${escapeHtml(t('tickets.reading_pane.meta_opened'))}</div>
                    <div class="email-meta-value">${formatFullDateTime(email.ticket_created)}</div>
                </div>` : ''}
            </div>
        </div>
`;
    const attachmentHtml = `        <div class="attachment-info-bar" id="attachmentInfoBar" onclick="showAttachmentList()" style="display: none;">
            <span>${escapeHtml(t('tickets.actions.loading_attachments'))}</span>
        </div>
`;
    const bannersHtml = `        ${buildSnoozeBanner(email)}
        ${buildMergeBanner(email)}
        ${buildKnownErrorBanners(email)}
        <!-- Collision detection (#934). Left empty by the render and filled by the
             presence poll, so a re-render never flashes a stale set of faces. -->
        <div class="presence-strip" id="presenceStrip" hidden></div>
`;
    const actionsHtml = `        <div class="action-toolbar">
            <button class="action-btn" onclick="openNoteModal()">
                <span class="action-btn-icon">📝</span>
                <span>${escapeHtml(t('tickets.actions.add_note'))}</span>
            </button>
            <button class="action-btn" onclick="openReplyModal()">
                <span class="action-btn-icon">↩️</span>
                <span>${escapeHtml(t('tickets.actions.reply'))}</span>
            </button>
            <button class="action-btn" onclick="openForwardModal()">
                <span class="action-btn-icon">➡️</span>
                <span>${escapeHtml(t('tickets.actions.forward'))}</span>
            </button>
            <button class="action-btn" onclick="openScheduleModal()">
                <span class="action-btn-icon">📅</span>
                <span>${escapeHtml(t('tickets.actions.schedule'))}</span>
            </button>
            ${buildQuickCloseButton(email)}
            ${ticketModuleOn('knowledge') && window.TICKET_ASK_AI ? `<button class="action-btn" onclick="openTicketAiChat()">
                <span class="action-btn-icon">🤖</span>
                <span>${escapeHtml(t('tickets.actions.ask_ai'))}</span>
            </button>` : ''}
            ${buildReadForMeButton()}
            ${workspace ? '' : `<button class="action-btn pane-secondary" onclick="showAuditHistory()">
                <span class="action-btn-icon">📋</span>
                <span>${escapeHtml(t('tickets.actions.audit'))}</span>
            </button>`}
            <button class="action-btn pane-secondary" onclick="openCaseReport()" title="${escapeHtml(tf('tickets.actions.export_tip', 'Export this ticket and its tasks as a case report'))}">
                <span class="action-btn-icon">📄</span>
                <span>${escapeHtml(tf('tickets.actions.export', 'Export'))}</span>
            </button>
            ${buildWriteUpButton(email)}
            ${typeof buildMajorIncidentButton === "function" ? buildMajorIncidentButton(email) : ""}
            ${ticketModuleOn('csat') ? `<button class="action-btn pane-secondary" onclick="requestCsatSurvey()" title="Send a satisfaction survey to the requester">
                <span class="action-btn-icon">⭐</span>
                <span>${escapeHtml(t('tickets.actions.request_feedback'))}</span>
            </button>` : ''}
            <button class="action-btn action-btn-danger pane-secondary" onclick="deleteTicket()">
                <span class="action-btn-icon">🗑️</span>
                <span>${escapeHtml(t('tickets.actions.delete'))}</span>
            </button>
            ${workspace ? buildLinkActions() : ''}
            <div class="pane-more-wrap">
                <button type="button" class="action-btn pane-more-btn" onclick="togglePaneMoreMenu(event)" aria-haspopup="true">
                    <span class="action-btn-icon">⋯</span>
                    <span>${escapeHtml(tf('tickets.actions.more', 'More'))} ▾</span>
                </button>
                <div class="pane-more-menu" id="paneMoreMenu" hidden></div>
            </div>
        </div>
`;
    const threadHtml = `<div id="threadContainer">${emailBodyHost(email.body_content, 'email-body-content', email.body_type)}</div>`;
    const checklistHtml = '<div id="ticketChecklistContainer"></div>';
    const notesHtml = '<div id="notesContainer"></div>';
    // GH #653: Service interruption sits between the SLA clocks and the time entries.
    const timeHtml = '<div id="slaContainer"></div><div id="serviceInterruptionContainer"></div><div id="timeEntriesContainer"></div>';
    const linksHtml = buildLinksSection(email, workspace);
    const aiHtml = buildAiSummarySlot();
    const recordingsHtml = buildRecordingsStrip(currentRecordings);
    const contentHtml = workspace ? TicketWorkspace.render({
        header: headerHtml + summaryHtml + companyWarningBanner + bannersHtml + actionsHtml,
        properties: propertiesHtml,
        conversation: attachmentHtml + aiHtml + recordingsHtml + threadHtml + notesHtml,
        work: checklistHtml + '<div id="twTicketForms" hidden></div><div class="tw-task-list" id="twTaskList"></div><div class="tw-tasks" id="twTaskArea"></div>',
        links: linksHtml,
        time: timeHtml,
        serviceOn: !!(email.service_interruption && (email.service_interruption.enabled || email.service_interruption.count)),   // GH #653
    }) : propertiesHtml + companyWarningBanner + headerHtml + attachmentHtml + bannersHtml
        + '<div class="pane-strips">' + linksHtml + aiHtml + '</div>' + recordingsHtml + actionsHtml
        + '<div class="email-body">' + checklistHtml + threadHtml + timeHtml + notesHtml + '</div>';
    // Keep the native trash guard around both layouts, not just individual actions.
    const carriedButtons = takeLateToolbarButtons(readingPane);
    readingPane.innerHTML = trashBanner + (isTrashed ? '<div inert style="opacity:0.55;">' : '')
        + contentHtml + (isTrashed ? '</div>' : '');
    keepLateToolbarButtons(readingPane, carriedButtons, email.ticket_id);
    window.TicketWorkspace?.prepare(readingPane, {ticketId: email.ticket_id, enabled: workspace});
    // Isolate the just-rendered email body in a shadow root (see emailBodyHost).
    hydrateEmailBodies(readingPane);
    watchPaneCompact(readingPane);
    watchLinksStrip(readingPane);
    window.TicketLinksGroups?.mount(readingPane, email, workspace);   // GH #650: the Links tab, grouped
    window.TicketWorkTodo?.mount(readingPane, email, workspace);      // GH #654: the Work tab, "Everything to do"

    loadAiSummary(email.ticket_id);
    if (typeof loadTicketChecklists === "function") loadTicketChecklists(email.ticket_id);
    if (typeof loadTicketWatchers === "function") loadTicketWatchers(email.ticket_id);   // GH #277: the Watch button
    if (typeof loadTicketParticipants === "function") loadTicketParticipants(email.ticket_id);   // GH #432: the Participants row
    if (typeof loadTicketForms === "function") loadTicketForms(email.ticket_id);         // GH #272: the Forms button
    liveWatchOpenTicket(email.ticket_id);                                                // GH #267: live updates
    // Load full correspondence thread, notes, attachments and linked CMDB objects after rendering
    loadCorrespondenceThread(email.ticket_id);
    loadNotes(email.ticket_id);
    loadTicketAttachments(email.ticket_id);
    loadCmdbObjects(email.ticket_id);
    loadTicketDomains(email.ticket_id);
    loadTicketPurchaseOrders(email.ticket_id);   // 7.0.0
    loadTicketShipments(email.ticket_id);   // Logistics #554
    if (typeof loadTicketMajorIncident === "function") loadTicketMajorIncident(email.ticket_id);   // Major incidents: the banner (major-incident-ticket.js)
    loadTicketArticles(email.ticket_id);   // GH #467: the Knowledge articles it used
    loadTicketProjects(email.ticket_id);
    loadTicketAssets(email.ticket_id);
    loadTicketConsumables(email.ticket_id);   // Consumables (5.8.0)
    loadTicketTasks(email.ticket_id);
    loadTimeEntries(email.ticket_id);
    loadSlaState(email.ticket_id);
    window.TicketServiceInterruption?.load(email);   // GH #653: only when the type records it, or it holds some
    loadTicketCustomFields(email.ticket_id);
    loadTicketLocationOptions(email);

    // Announce ourselves on this ticket, and start listening for anyone else
    // (#934). Moving between tickets stops the old announcement first, so a
    // colleague never sees us lingering on a ticket we have left.
    startPresence(email.ticket_id);

    // A ticket is now displayed — apply popout class if the saved pref says so.
    syncPopoutToTicketState(true);

    // Rendering the ticket has just replaced the pane's contents, which takes the
    // "keep" mode's warning strip with it. Put the selection surfaces back.
    updateSelectionSurfaces();
}

// Render the recordings strip that sits between the email header and the action
// toolbar. Returns the empty string when the ticket has no recordings, so the
// gap collapses cleanly. Stream URL is the same endpoint the self-service portal
// uses — auth check inside accepts either a session analyst or the ticket owner.
// The linked-items section (problems + changes + tickets combined) is rendered
// by buildLinksSection() further down; the link/unlink + modal helpers below are
// shared by it and the right-click context menu.

// Right-click "Link to problem…" — targets whichever ticket was right-clicked,
// even if a different one is open in the reading pane.
function openContextLinkProblem() {
    closeTicketContextMenu();
    if (!ctxTargetTicketId) return;
    const subj = (currentEmail && currentEmail.ticket_id == ctxTargetTicketId) ? (currentEmail.subject || '') : '';
    openLinkProblemModal(ctxTargetTicketId, ctxTargetTicketRef, subj);
}

let linkProblemTicketId = null;
let linkProblemTicketRef = '';
let linkProblemTicketSubject = '';
let linkProblemSearchTimer = null;

/** Opens the Link to problem dialog for a ticket and loads the open problems. */
function openLinkProblemModal(ticketId, ticketRef, subject) {
    linkProblemTicketId = ticketId;
    linkProblemTicketRef = ticketRef || ('Ticket ' + ticketId);
    linkProblemTicketSubject = subject || '';
    document.getElementById('linkProblemTicketRef').textContent = linkProblemTicketRef;
    const s = document.getElementById('linkProblemSearch'); if (s) s.value = '';
    document.getElementById('linkProblemModal').classList.add('active');
    loadLinkProblemList();
}
/** Closes the Link to problem dialog. */
function closeLinkProblemModal() { document.getElementById('linkProblemModal').classList.remove('active'); }
/** Reloads the problem list 250ms after the last keystroke in its search box. */
function linkProblemSearchDebounced() { clearTimeout(linkProblemSearchTimer); linkProblemSearchTimer = setTimeout(loadLinkProblemList, 250); }

/** Lists open problems matching the search, with a "create a new problem" row at the top. */
async function loadLinkProblemList() {
    const list = document.getElementById('linkProblemList');
    const q = (document.getElementById('linkProblemSearch') || {}).value || '';
    list.innerHTML = '<div class="lp-empty">Loading…</div>';
    try {
        const data = await fetch('../api/problem-management/list.php?q=' + encodeURIComponent(q.trim())).then(r => r.json());
        if (!data.success) { list.innerHTML = '<div class="lp-empty">' + escapeHtml(data.error || window.t('tickets.inbox_ui.load_failed')) + '</div>'; return; }
        const createRow = `<div class="lp-row lp-create" onclick="createProblemFromIncident()">
            <span class="lp-plus">＋</span><span>${escapeHtml(window.t('tickets.inbox_ui.new_problem'))}</span></div>`;
        const open = (data.problems || []).filter(p => p.is_closed != 1);
        const rows = open.map(p => `<div class="lp-row" onclick="pickProblem(${p.id})">
            <span class="lp-num">${escapeHtml(p.problem_number || ('#' + p.id))}</span>
            <span class="lp-title">${escapeHtml(p.title || '')}</span>
            <span class="lp-status">${escapeHtml(p.status_name || '')}</span></div>`).join('');
        list.innerHTML = createRow + (rows || '<div class="lp-empty">' + (q.trim() ? escapeHtml(window.t('tickets.inbox_ui.no_match_problem')) : escapeHtml(window.t('tickets.inbox_ui.empty_problem'))) + '</div>');
    } catch (e) { list.innerHTML = '<div class="lp-empty">' + escapeHtml(window.t('tickets.inbox_ui.load_problem_failed')) + '</div>'; }
}
/** Links the ticket to the problem that was clicked. */
function pickProblem(problemId) { doLinkTicketProblem({ problem_id: problemId }); }
/** Creates a new problem titled from the ticket's subject and links the ticket to it. */
async function createProblemFromIncident() {
    try {
        const title = linkProblemTicketSubject || ('Problem from ' + linkProblemTicketRef);
        const cr = await fetch('../api/problem-management/save.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ title: title, description: '' })
        }).then(r => r.json());
        if (!cr.success) { showToast(window.t('tickets.inbox_ui.could_not_create_problem', { error: cr.error || '' }), 'error'); return; }
        doLinkTicketProblem({ problem_id: cr.id });
    } catch (e) { showToast(window.t('tickets.inbox_ui.failed_to_create_problem'), 'error'); }
}
/** Links the dialog's ticket to a problem, closes the dialog and reloads the ticket if it is open. */
async function doLinkTicketProblem(target) {
    try {
        const res = await fetch('../api/problem-management/link_ticket.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(Object.assign({ ticket_id: linkProblemTicketId }, target))
        });
        const data = await res.json();
        if (data.success) {
            showToast(window.t('tickets.inbox_ui.linked_to_problem'), 'success');
            closeLinkProblemModal();
            if (currentEmail && currentEmail.ticket_id == linkProblemTicketId) selectEmail(currentEmail.id, {refresh: true});
        } else showToast(window.t('tickets.inbox_ui.could_not_link', { error: data.error || window.t('tickets.inbox_ui.unknown_error') }), 'error');
    } catch (e) { showToast(window.t('tickets.inbox_ui.failed_to_link_problem'), 'error'); }
}
/** Removes the link between the open ticket and a problem, then reloads the ticket. */
async function unlinkTicketFromProblem(problemId) {
    if (!currentEmail) return;
    try {
        const res = await fetch('../api/problem-management/unlink_ticket.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ problem_id: problemId, ticket_id: currentEmail.ticket_id })
        });
        const data = await res.json();
        if (data.success) { showToast(window.t('tickets.inbox_ui.unlinked'), 'success'); selectEmail(currentEmail.id, {refresh: true}); }
        else showToast(data.error || window.t('tickets.inbox_ui.failed'), 'error');
    } catch (e) { showToast(window.t('tickets.inbox_ui.failed'), 'error'); }
}

// Right-click "Link to change…" — targets whichever ticket was right-clicked,
// even if a different one is open in the reading pane.
function openContextLinkChange() {
    closeTicketContextMenu();
    if (!ctxTargetTicketId) return;
    const subj = (currentEmail && currentEmail.ticket_id == ctxTargetTicketId) ? (currentEmail.subject || '') : '';
    openLinkChangeModal(ctxTargetTicketId, ctxTargetTicketRef, subj);
}

let linkChangeTicketId = null;
let linkChangeTicketRef = '';
let linkChangeTicketSubject = '';
let linkChangeSearchTimer = null;

/** Opens the Link to change dialog for a ticket and loads the changes. */
function openLinkChangeModal(ticketId, ticketRef, subject) {
    linkChangeTicketId = ticketId;
    linkChangeTicketRef = ticketRef || ('Ticket ' + ticketId);
    linkChangeTicketSubject = subject || '';
    document.getElementById('linkChangeTicketRef').textContent = linkChangeTicketRef;
    const s = document.getElementById('linkChangeSearch'); if (s) s.value = '';
    document.getElementById('linkChangeModal').classList.add('active');
    loadLinkChangeList();
}
/** Closes the Link to change dialog. */
function closeLinkChangeModal() { document.getElementById('linkChangeModal').classList.remove('active'); }
/** Reloads the change list 250ms after the last keystroke in its search box. */
function linkChangeSearchDebounced() { clearTimeout(linkChangeSearchTimer); linkChangeSearchTimer = setTimeout(loadLinkChangeList, 250); }

/** Lists changes matching the search, with a "create a new change" row at the top. */
async function loadLinkChangeList() {
    const list = document.getElementById('linkChangeList');
    const q = (document.getElementById('linkChangeSearch') || {}).value || '';
    list.innerHTML = '<div class="lp-empty">Loading…</div>';
    try {
        const data = await fetch('../api/change-management/list.php?for_ticket=' + encodeURIComponent(linkChangeTicketId || '') + '&search=' + encodeURIComponent(q.trim())).then(r => r.json());
        if (!data.success) { list.innerHTML = '<div class="lp-empty">' + escapeHtml(data.error || window.t('tickets.inbox_ui.load_failed')) + '</div>'; return; }
        const createRow = `<div class="lp-row lp-create" onclick="createChangeFromIncident()">
            <span class="lp-plus">＋</span><span>${escapeHtml(window.t('tickets.inbox_ui.new_change'))}</span></div>`;
        const rows = (data.changes || []).map(c => {
            const ref = 'CHG-' + String(c.id).padStart(4, '0');
            return `<div class="lp-row" onclick="pickChange(${c.id})">
            <span class="lp-num">${escapeHtml(ref)}</span>
            <span class="lp-title">${escapeHtml(c.title || '')}</span>
            <span class="lp-status">${escapeHtml(c.status || '')}</span></div>`;
        }).join('');
        list.innerHTML = createRow + (rows || '<div class="lp-empty">' + (q.trim() ? escapeHtml(window.t('tickets.inbox_ui.no_match_change')) : escapeHtml(window.t('tickets.inbox_ui.empty_change'))) + '</div>');
    } catch (e) { list.innerHTML = '<div class="lp-empty">' + escapeHtml(window.t('tickets.inbox_ui.load_change_failed')) + '</div>'; }
}
/** Links the ticket to the change that was clicked. */
function pickChange(changeId) { doLinkTicketChange(changeId); }
/** Creates a new change titled from the ticket's subject and links the ticket to it. */
async function createChangeFromIncident() {
    try {
        const title = linkChangeTicketSubject || ('Change from ' + linkChangeTicketRef);
        const cr = await fetch('../api/change-management/save.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ title: title })
        }).then(r => r.json());
        if (!cr.success) { showToast(window.t('tickets.inbox_ui.could_not_create_change', { error: cr.error || '' }), 'error'); return; }
        doLinkTicketChange(cr.change_id);
    } catch (e) { showToast(window.t('tickets.inbox_ui.failed_to_create_change'), 'error'); }
}
/** Links the dialog's ticket to a change, closes the dialog and reloads the ticket if it is open. */
async function doLinkTicketChange(changeId) {
    try {
        const res = await fetch('../api/change-management/link_ticket.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ change_id: changeId, ticket_id: linkChangeTicketId })
        });
        const data = await res.json();
        if (data.success) {
            showToast(window.t('tickets.inbox_ui.linked_to_change'), 'success');
            closeLinkChangeModal();
            if (currentEmail && currentEmail.ticket_id == linkChangeTicketId) selectEmail(currentEmail.id, {refresh: true});
        } else showToast(window.t('tickets.inbox_ui.could_not_link', { error: data.error || window.t('tickets.inbox_ui.unknown_error') }), 'error');
    } catch (e) { showToast(window.t('tickets.inbox_ui.failed_to_link_change'), 'error'); }
}
/** Removes the link between the open ticket and a change, then reloads the ticket. */
async function unlinkTicketFromChange(changeId) {
    if (!currentEmail) return;
    try {
        const res = await fetch('../api/change-management/unlink_ticket.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ change_id: changeId, ticket_id: currentEmail.ticket_id })
        });
        const data = await res.json();
        if (data.success) { showToast(window.t('tickets.inbox_ui.unlinked'), 'success'); selectEmail(currentEmail.id, {refresh: true}); }
        else showToast(data.error || window.t('tickets.inbox_ui.failed'), 'error');
    } catch (e) { showToast(window.t('tickets.inbox_ui.failed'), 'error'); }
}

// ============================================================
// Unified "Links" section (#38): one strip with pills for every linked
// problem / change / ticket, plus a single "Link to…" menu. Replaces the three
// separate strips — far better use of space on a wide reading pane.
// ============================================================
/**
 * One banner per linked problem that is a known error with a workaround, so whoever works
 * the ticket can apply the workaround without opening the problem. Shown to the same people
 * as the problem pills in the Links strip: none while Problems is switched off or not granted.
 */
function buildKnownErrorBanners(email) {
    if (!ticketModuleOn('problems')) return '';
    return (email.problems || []).filter(p => Number(p.is_known_error) === 1 && String(p.workaround || '').trim()).map(p => `
        <div class="merge-banner merge-banner-known-error">
            <span class="merge-banner-icon">⚠</span>
            <div class="merge-banner-text">
                <strong>${escapeHtml(t('tickets.known_error.title', { problem: p.problem_number || ('#' + p.id) }))}</strong> ${escapeHtml(p.title || '')}
                <div class="known-error-workaround"><strong>${escapeHtml(t('tickets.known_error.workaround'))}</strong> ${escapeHtml(String(p.workaround).trim())}</div>
            </div>
            <a class="btn btn-secondary merge-banner-btn" href="../problem-management/index.php?id=${encodeURIComponent(p.id)}" target="_blank" rel="noopener">${escapeHtml(t('tickets.known_error.open'))}</a>
        </div>`).join('');
}

/**
 * The merge banner, in both directions.
 *
 * On a MERGED-AWAY ticket this is the most important thing on the screen: the
 * conversation has moved, this ticket is a redirect, and an analyst who starts
 * typing a reply here is talking into a closed ticket nobody is watching. It says
 * so first, before anything else in the pane.
 *
 * On a SURVIVING ticket it is quieter — a note of which references now resolve
 * here, so an analyst asked about ABC can see at a glance that they are already
 * looking at the right conversation.
 */
function buildMergeBanner(email) {
    if (email.merged_away && email.merged_away.merged_into_id) {
        const ref = email.merged_away.ticket_number || ('#' + email.merged_away.merged_into_id);
        // Undo is offered only when the merge recorded what it moved. Merges made
        // before that recording existed cannot be reversed, and a button that always
        // fails is worse than no button.
        const undoBtn = (email.merged_away.merge_id && Number(email.merged_away.can_undo))
            ? `<button type="button" class="btn btn-secondary merge-banner-btn"
                       onclick="undoMerge(${email.merged_away.merge_id})">${escapeHtml(t('tickets.merge.undo'))}</button>`
            : '';
        return `
        <div class="merge-banner merge-banner-away">
            <span class="merge-banner-icon">⤵</span>
            <div class="merge-banner-text">
                <strong>${escapeHtml(t('tickets.merge.banner_away_title'))}</strong>
                <div>${escapeHtml(t('tickets.merge.banner_away_body'))}</div>
            </div>
            ${undoBtn}
            <button type="button" class="btn btn-secondary merge-banner-btn"
                    onclick="openTicketByNumber(${jsArg(ref)})">
                ${escapeHtml(t('tickets.merge.banner_go').replace('%s', ref))}
            </button>
        </div>`;
    }

    // Split banners. Quieter than the merged-away one: nothing here is a redirect,
    // both tickets are live, and this is context rather than a warning.
    if (email.split_from && email.split_from.source_ticket_number) {
        const ref = email.split_from.source_ticket_number;
        return `
        <div class="merge-banner merge-banner-in">
            <span class="merge-banner-icon">⑂</span>
            <div class="merge-banner-text">
                ${escapeHtml(splitPlural(email.split_from.message_count || 0, 'tickets.split.banner_from'))}
                <span class="merge-banner-refs">${escapeHtml(ref)}</span>
            </div>
            <button type="button" class="btn btn-secondary merge-banner-btn"
                    onclick="openTicketByNumber(${jsArg(ref)})">
                ${escapeHtml(t('tickets.merge.banner_go').replace('%s', ref))}
            </button>
        </div>`;
    }

    if (Array.isArray(email.split_out) && email.split_out.length) {
        const refs = email.split_out.map(s => escapeHtml(s.new_ticket_number || ('#' + s.new_ticket_id))).join(', ');
        // Undo is offered only for the MOST RECENT split, and only when there is
        // exactly one — "undo" with several candidates is a menu, not a button, and
        // the engine will refuse anything that has been worked on anyway.
        const undoBtn = email.split_out.length === 1
            ? `<button type="button" class="btn btn-secondary merge-banner-btn"
                       onclick="undoSplit(${email.split_out[0].id})">${escapeHtml(t('tickets.split.undo'))}</button>`
            : '';
        return `
        <div class="merge-banner merge-banner-in">
            <span class="merge-banner-icon">⑂</span>
            <div class="merge-banner-text">
                ${escapeHtml(splitPlural(email.split_out.length, 'tickets.split.banner_out'))}
                <span class="merge-banner-refs">${refs}</span>
            </div>
            ${undoBtn}
        </div>`;
    }

    if (Array.isArray(email.merged_in) && email.merged_in.length) {
        const refs = email.merged_in.map(m => escapeHtml(m.source_ticket_number || ('#' + m.source_ticket_id))).join(', ');
        return `
        <div class="merge-banner merge-banner-in">
            <span class="merge-banner-icon">⤴</span>
            <div class="merge-banner-text">
                ${escapeHtml(splitPlural(email.merged_in.length, 'tickets.merge.banner_in'))}
                <span class="merge-banner-refs">${refs}</span>
            </div>
        </div>`;
    }
    return '';
}

/**
 * Undo a merge — take the messages back and reopen this ticket.
 *
 * The confirm spells out what is NOT reversed: replies written on the surviving
 * ticket since the merge stay there. Somebody expecting a clean rewind should be
 * told before they press the button, not after.
 */
async function undoMerge(mergeId) {
    const ok = await showConfirm({
        title: t('tickets.merge.undo_title'),
        message: t('tickets.merge.undo_message'),
        okLabel: t('tickets.merge.undo'),
        okClass: 'danger'
    });
    if (!ok) return;

    try {
        const res = await fetch(API_BASE + 'undo_merge.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ merge_id: mergeId })
        });
        const data = await res.json();
        if (!data.success) {
            showToast(data.error || window.t('tickets.inbox_ui.could_not_undo_the_merge'), 'error');
            return;
        }
        showToast(t('tickets.merge.undo_done').replace('%s', data.source_ticket_number || ''), 'success');
        await loadEmails();
        if (typeof loadFolderCounts === 'function') loadFolderCounts();
        selectEmailByTicketId(data.source_ticket_id);
    } catch (e) {
        showToast(window.t('tickets.inbox_ui.could_not_undo_the_merge'), 'error');
    }
}

/** Jump to a ticket by its reference — used by the merge banner's button. */
async function openTicketByNumber(ticketNumber) {
    const row = Array.from(document.querySelectorAll(ticketRowSelector('')))
        .find(el => (el.dataset.ticketNumber || '') === ticketNumber);
    if (row) { handleEmailRowClick({ ctrlKey: false, shiftKey: false, metaKey: false }, Number(row.dataset.emailId)); return; }
    // Not in the current folder's list — search for it so the jump works from
    // anywhere, which is the whole point of a redirect.
    if (typeof openSearchModal === 'function') {
        openSearchModal();
        const box = document.getElementById('searchInput');
        if (box) { box.value = ticketNumber; box.dispatchEvent(new Event('input', { bubbles: true })); }
    } else {
        showToast(ticketNumber, 'info');
    }
}

/**
 * The ⓘ preview badge (#91), guarded.
 *
 * ⚠️ Guarded because the pills are built by this file whether or not
 * record-preview.js loaded. An unguarded call would throw inside the template
 * literal and take the WHOLE links strip with it — a missing preview would cost
 * you the links, which is much worse than no preview.
 */
function rpBadge(type, id) {
    return window.FreeITSMPreview ? window.FreeITSMPreview.badge(type, id) : '';
}

/**
 * Builds the HTML for the ticket's Links strip - problem, change, linked-ticket and tracker pills, plus the "Link to..." menu.
 *
 * Equipment, CMDB, domain, project and task pills are not on the ticket record, so the strip draws empty
 * holders for them and their own loaders fill them in afterwards.
 */
function buildLinksSection(email, workspace = false) {
    const pills = [];

    // Problems (⚠) — open in the Problem module.
    (ticketModuleOn('problems') ? email.problems || [] : []).forEach(p => {
        pills.push(`<a class="pm-ticket-badge" href="../problem-management/index.php?id=${p.id}" target="_blank" title="Problem: ${escapeHtml(p.title || '')}">
            ⚠ <span class="pill-text">${escapeHtml(p.problem_number || ('#' + p.id))}${p.status ? ' · ' + escapeHtml(p.status) : ''}</span>
            ${rpBadge('problem', p.id)}
            <span class="pm-ticket-unlink" onclick="event.preventDefault();event.stopPropagation();unlinkTicketFromProblem(${p.id});">✕</span>
        </a>`);
    });

    // Changes (🔁) — open in the Change module.
    (ticketModuleOn('changes') ? email.changes || [] : []).forEach(c => {
        const ref = 'CHG-' + String(c.id).padStart(4, '0');
        pills.push(`<a class="pm-ticket-badge" href="../change-management/index.php?id=${c.id}" target="_blank" title="Change: ${escapeHtml(c.title || '')}">
            🔁 <span class="pill-text">${escapeHtml(ref)}${c.status ? ' · ' + escapeHtml(c.status) : ''}</span>
            ${rpBadge('change', c.id)}
            <span class="pm-ticket-unlink" onclick="event.preventDefault();event.stopPropagation();unlinkTicketFromChange(${c.id});">✕</span>
        </a>`);
    });

    // Linked tickets (🔗) — grouped by relation, open in-place.
    const L = email.linked_tickets || {};
    /** Builds one linked-ticket pill with its relation prefix (Parent, Child, Duplicate...) and an unlink cross. */
    const tp = (item, prefix) => `<a class="pm-ticket-badge" href="#" onclick="event.preventDefault();loadTicketById(${item.ticket_id});" title="${escapeHtml(item.subject || '')}">
        🔗 <span class="pill-text">${escapeHtml(prefix)} ${escapeHtml(item.ticket_number || ('#' + item.ticket_id))}${item.status ? ' · ' + escapeHtml(item.status) : ''}</span>
        ${rpBadge('ticket', item.ticket_id)}
        <span class="pm-ticket-unlink" onclick="event.preventDefault();event.stopPropagation();unlinkTicketLink(${item.link_id});">✕</span>
    </a>`;
    if (L.parent) pills.push(tp(L.parent, 'Parent:'));
    (L.children || []).forEach(c => pills.push(tp(c, 'Child:')));
    if (L.duplicate_of) pills.push(tp(L.duplicate_of, 'Duplicate of:'));
    (L.duplicates || []).forEach(d => pills.push(tp(d, 'Duplicate:')));
    (L.related || []).forEach(r => pills.push(tp(r, 'Related:')));

    // GH #316: the Starters & leavers case that raised this ticket - who it is for, and the way back to the case.
    if (email.jml_case) {
        const jc = email.jml_case;
        pills.push(`<a class="pm-ticket-badge" href="../starters/view.php?id=${jc.id}" target="_blank" title="${escapeHtml(t('tickets.jml_case_tip'))}">
            🧳 <span class="pill-text">${escapeHtml(t('tickets.jml_case_' + jc.kind, { name: jc.person_name }))}</span>
        </a>`);
    }

    // GH #426: the request (form submission) that raised this ticket. A link only for
    // analysts with Forms (the server sends no url otherwise); plain text for the rest.
    if (email.source_request) {
        const sr = email.source_request;
        const text = t('tickets.source_request', { form: sr.form_title, n: sr.id });
        const tip = escapeHtml(text + ' - ' + t('tickets.source_request_tip'));   // the pill text is cut short; the tip is whole
        const label = `📝 <span class="pill-text">${escapeHtml(text)}</span>`;
        pills.push(sr.url
            ? `<a class="pm-ticket-badge" href="${escapeHtml(sr.url)}" target="_blank" title="${tip}">${label}</a>`
            : `<span class="pm-ticket-badge" title="${tip}">${label}</span>`);
    }

    // External issue trackers (#950). A Jira issue IS a link, so it belongs in
    // this strip rather than in a panel of its own — an analyst already looks
    // here for "what else is this connected to".
    //
    // The status shown is whatever the poll last cached; the pill never waits on
    // the tracker's API. The dot colours the four categories we normalise every
    // provider onto, so nothing here depends on Jira's vocabulary.
    (email.tracker_links || []).forEach(k => {
        const dot = { todo: '○', in_progress: '◐', done: '●', cancelled: '⊘' }[k.status_category] || '○';
        const ref = k.external_key || t('tickets.tracker.issue');
        const bits = [];
        if (k.status_name)   bits.push(k.status_name);
        if (k.assignee_name) bits.push(k.assignee_name);
        const title = [k.connection_name, bits.join(' · ')].filter(Boolean).join(' — ');
        pills.push(`<a class="pm-ticket-badge tracker-badge tracker-${escapeHtml(k.status_category || 'unknown')}"
            href="${escapeHtml(k.external_url || '#')}" target="_blank" rel="noopener"
            title="${escapeHtml(title)}">
            ${dot} <span class="pill-text">${escapeHtml(ref)}${bits.length ? ' · ' + escapeHtml(bits.join(' · ')) : ''}</span>
        </a>`);
    });

    // Equipment and CMDB pills can't be built here: unlike the rest of this
    // strip they aren't on `email`, they need their own fetches. So the strip
    // renders empty holders and loadTicketAssets/loadCmdbObjects fill them in.
    //
    // That is also why the "nothing yet" note carries an id — those loaders may
    // arrive with pills a moment after it has already been drawn, and it has to
    // get out of the way when they do.
    const body = pills.length
        ? pills.join('')
        : `<span class="links-strip-empty" id="linksStripEmpty">${escapeHtml(window.t('tickets.inbox_ui.empty'))}</span>`;

    return `<div class="problem-strip links-strip">
        <span class="problem-strip-label">Links</span>
        <span class="links-strip-pills">
            ${body}
            <span class="strip-pill-group" id="stripAssetPills"></span>
            <span class="strip-pill-group" id="stripConsumablePills"></span>
            <span class="strip-pill-group" id="stripCmdbPills"></span>
            <span class="strip-pill-group" id="stripDomainPills"></span>
            <span class="strip-pill-group" id="stripArticlePills"></span>
            <span class="strip-pill-group" id="stripProjectPills"></span>
            <span class="strip-pill-group" id="stripTaskPills"></span>
            <span class="strip-pill-group" id="stripPurchaseOrderPills"></span>
            <span class="strip-pill-group" id="stripShipmentPills"></span>
        </span>
        ${workspace ? '' : '<button type="button" class="links-strip-more" hidden onclick="toggleLinksStripMore(this)"></button>'}
        ${workspace ? '' : buildLinkActions()}
        <div class="strip-picker-host" id="stripPickerHost" hidden></div>
    </div>`;
}

/**
 * May this pane offer that module's part? False when the analyst has no access OR
 * the module is switched off for the install (GH #217) - tickets/index.php works it
 * out once as window.TICKETS_MODULE_ON. A module it does not list is offered.
 *
 * @param {string} key  a module key, e.g. 'tasks'
 */
function ticketModuleOn(key) {
    return (window.TICKETS_MODULE_ON || {})[key] !== false;
}

/** Shared by the reading pane's Links strip and the workspace action row. */
function buildLinkActions() {
    return `        <div class="link-add-wrap">
            <button class="problem-link-btn" onclick="toggleLinkAddMenu(event)">${escapeHtml(window.t('tickets.inbox_ui.menu'))} ▾</button>
            <div class="link-add-menu" id="linkAddMenu">
                ${ticketModuleOn('problems') ? `<button type="button" onclick="linkAddChoose('problem')">Problem</button>` : ''}
                ${ticketModuleOn('changes') ? `<button type="button" onclick="linkAddChoose('change')">Change</button>` : ''}
                <button type="button" onclick="linkAddChoose('ticket')">Ticket</button>
                ${ticketModuleOn('assets') ? `<button type="button" onclick="linkAddChoose('equipment')">${escapeHtml(t('tickets.assets.menu_item'))}</button>` : ''}
                ${ticketModuleOn('assets') ? `<button type="button" onclick="linkAddChoose('consumables')">${escapeHtml(t('tickets.consumables.menu_item'))}</button>` : ''}
                ${ticketModuleOn('cmdb') ? `<button type="button" onclick="linkAddChoose('cmdb')">${escapeHtml(t('tickets.cmdb.menu_item'))}</button>` : ''}
                ${window.TICKETS_SHOW_DOMAINS ? `<button type="button" onclick="linkAddChoose('domain')">${escapeHtml(t('tickets.domains.menu_item'))}</button>` : ''}
                ${ticketModuleOn('knowledge') ? `<button type="button" onclick="linkAddChoose('article')">${escapeHtml(t('tickets.kb_articles.menu_item'))}</button>` : ''}
                ${window.TICKETS_SHOW_PROJECTS ? `<button type="button" onclick="linkAddChoose('project')">${escapeHtml(t('tickets.projects.menu_item'))}</button>` : ''}
                <button type="button" onclick="linkAddChoose('tracker')">${escapeHtml(t('tickets.tracker.menu_item'))}</button>
                ${ticketModuleOn('tasks') ? `<button type="button" onclick="linkAddChoose('task')">${escapeHtml(t('tickets.tasks.menu_item'))}</button>` : ''}
            </div>
        </div>
`;
}

/**
 * Hide the strip's "Not linked to anything yet" note once anything at all has
 * been linked — including the pills that arrive after the strip was drawn.
 * Called by both async loaders; safe to call when the note isn't there.
 */
function syncLinksStripEmpty() {
    const note = document.getElementById('linksStripEmpty');
    if (!note) return;
    const a = document.getElementById('stripAssetPills');
    const c = document.getElementById('stripCmdbPills');
    const dm = document.getElementById('stripDomainPills');
    const pj = document.getElementById('stripProjectPills');
    const cs = document.getElementById('stripConsumablePills');
    const ka = document.getElementById('stripArticlePills');   // GH #467
    const po = document.getElementById('stripPurchaseOrderPills');   // 7.0.0
    const sh = document.getElementById('stripShipmentPills');   // Logistics #554
    const has = (a && a.children.length) || (c && c.children.length) || (dm && dm.children.length) || (pj && pj.children.length) || (cs && cs.children.length) || (ka && ka.children.length) || (po && po.children.length) || (sh && sh.children.length);
    note.hidden = !!has;
}

/**
 * Shared picker chrome for the Links strip.
 *
 * Equipment and CMDB objects are searched rather than chosen from a modal like
 * problems and changes are, so they get an inline box under the strip instead.
 * One host, reused — two pickers can never be open at once, which is the point:
 * the strip is a single row and so is the thing hanging off it.
 *
 * ⚠️ The host lives INSIDE `.problem-strip`, not after it, and that is not a
 * layout preference. On a phone, mobile.js relocates the whole strip into a
 * full-screen "Links" sheet by selector. A sibling would be left behind in the
 * reading pane, so opening the picker would render it somewhere the user cannot
 * see. It wraps onto its own line because the strip is flex-wrap with a
 * full-width basis on this child.
 */
function openStripPicker(placeholder) {
    if (window.TicketWorkspace?.isActive()) TicketWorkspace.activate('links');
    const host = document.getElementById('stripPickerHost');
    if (!host) return null;
    host.hidden = false;
    host.innerHTML = `
        <div class="strip-picker">
            <input type="text" id="stripPickerInput" placeholder="${escapeHtml(placeholder)}" autocomplete="off">
            <div class="strip-picker-results" id="stripPickerResults"></div>
        </div>`;
    const input   = document.getElementById('stripPickerInput');
    const results = document.getElementById('stripPickerResults');
    /** Hides the strip picker and empties it. */
    const close   = () => { host.hidden = true; host.innerHTML = ''; };
    setTimeout(() => input.focus(), 0);
    return { input, results, close };
}

// "Link to…" popover: pick Problem / Change / Ticket, then open its picker for
// the open ticket. Closes on the next click anywhere.
function toggleLinkAddMenu(e) {
    e.stopPropagation();
    const m = document.getElementById('linkAddMenu');
    if (!m) return;
    const open = m.classList.toggle('open');
    if (open) setTimeout(() => document.addEventListener('click', closeLinkAddMenu, { once: true }), 0);
}
/** Closes the "Link to..." popover menu. */
function closeLinkAddMenu() {
    const m = document.getElementById('linkAddMenu');
    if (m) m.classList.remove('open');
}
/**
 * Closes the "Link to..." menu and opens the modal or strip picker for the chosen kind of link on the open ticket.
 */
function linkAddChoose(kind) {
    closeLinkAddMenu();
    if (!currentEmail) return;
    const id = currentEmail.ticket_id, ref = currentEmail.ticket_number, subj = currentEmail.subject || '';
    if (kind === 'problem') openLinkProblemModal(id, ref, subj);
    else if (kind === 'change') openLinkChangeModal(id, ref, subj);
    else if (kind === 'tracker') openEscalateTrackerModal(id, ref);
    else if (kind === 'equipment') openLinkAssetPicker(id);
    // Consumables (5.8.0): issue stock against this ticket - its own screen, filled in with the ticket and requester.
    else if (kind === 'consumables') window.open('../asset-management/consumables/?ticket=' + encodeURIComponent(id), '_blank');
    else if (kind === 'cmdb') openLinkCmdbPicker(id);
    else if (kind === 'domain') openLinkDomainPicker(id);
    else if (kind === 'article') openLinkArticlePicker(id);   // GH #467
    else if (kind === 'project') openLinkProjectPicker(id);
    else if (kind === 'task') openLinkTaskPicker(id);
    else openLinkTicketModal(id, ref, subj);
}

// ============================================================
// Tasks on a ticket (discussion #83).
//
// Deliberately no new button: tasks are a seventh entry in the "Link to…" menu
// that already existed, and task pills sit in the same strip as problems,
// changes, equipment and Jira issues. The ticket screen is busy enough, and
// this is the place an analyst already looks to answer "what else is this
// connected to".
// ============================================================

let tasksForTicket = [];

/**
 * Fetches the tasks linked to a ticket into tasksForTicket and draws them as pills in the Links strip.
 *
 * TRAP: the list is cleared before the fetch, so a failed fetch cannot leave the previous ticket's tasks
 * behind for the close warning in assignStatus() to count.
 */
async function loadTicketTasks(ticketId) {
    const isCurrent = ticketReadGuard(ticketId);
    if (!taskPillHosts().length) return;
    // Clear FIRST. Otherwise a failed fetch leaves the previous ticket's tasks in
    // place, and the close warning then reports a count belonging to a ticket the
    // analyst is no longer looking at.
    tasksForTicket = [];
    if (!ticketModuleOn('tasks')) return;   // GH #217
    try {
        const res = await fetch('../api/tickets/get_ticket_tasks.php?ticket_id=' + ticketId);
        const data = await res.json();
        if (!isCurrent()) return;
        if (!data.success) throw new Error('Task lookup failed');
        window.TicketWorkspace?.setSectionState(ticketId, 'work', 'ready', null, 'tasks');
        tasksForTicket = data.tasks || [];
        window.TicketWorkspace?.tasksLoaded(ticketId, tasksForTicket);
        renderTicketTasks(ticketId);
    } catch (e) {
        if (!isCurrent()) return;
        window.TicketWorkspace?.setSectionState(ticketId, 'work', 'error', null, 'tasks');
    }
}

/**
 * Where task pills go: the Links strip always, and in the workspace also the Work
 * tab's list (where a click opens the task beside the ticket).
 *
 * TRAP: GH #354 - the workspace once drew them ONLY in the Work tab, so its Links
 * tab showed a Jira issue but not the ticket's tasks, and the ticket looked
 * unlinked. A task is a link; it belongs in Links in both layouts.
 */
function taskPillHosts() {
    return ['twTaskList', 'stripTaskPills'].map(id => document.getElementById(id)).filter(Boolean);
}

/**
 * Draws tasksForTicket as task pills (done box, subtask progress, unlink cross) and hides the strip's empty note when there are any.
 */
/**
 * GH #556: a task pill opens the task without leaving the ticket - in the workspace's
 * Work tab when the workspace is on (as before), otherwise in the shared task panel
 * (assets/js/task-side-panel.js), whose saves redraw the pills (status, 3/7).
 * A modified click still opens a new tab (the pill's href).
 */
function openTicketTaskInPlace(ticketId, taskId) {
    if (window.TicketWorkspace?.isActive()) { TicketWorkspace.openTask(ticketId, taskId); return; }
    if (window.TaskSidePanel) {
        const reload = () => { if (currentTicketIdForTasks() === ticketId) loadTicketTasks(ticketId); };
        TaskSidePanel.open(taskId, { onChanged: reload, onClosed: (id, changed) => { if (changed) reload(); } });
        return;
    }
    window.open('../tasks/index.php?task=' + taskId, '_blank');
}

/**
 * The ticket on screen, if any. TRAP: loadTicketTasks() empties the pills before it
 * fetches, so it must only run for the ticket still open - a panel saved after the
 * analyst moved to another ticket would otherwise blank that ticket's pills.
 */
function currentTicketIdForTasks() {
    return currentEmail && currentEmail.ticket_id ? Number(currentEmail.ticket_id) : null;
}

function renderTicketTasks(ticketId) {
    const hosts = taskPillHosts();
    if (!hosts.length) return;

    const html = (tasksForTicket || []).map(tk => {
        // ☑ / ☐ carries the state at a glance; the fraction is the subtask
        // progress #83 asked for, and is omitted entirely when there are no
        // subtasks rather than showing a meaningless 0/0.
        const box  = tk.status_is_closed ? '&#9745;' : '&#9744;';
        const prog = tk.subtasks_total > 0 ? ` ${tk.subtasks_done}/${tk.subtasks_total}` : '';
        const bits = [];
        if (tk.status) bits.push(tk.status);
        if (tk.analyst_name) bits.push(tk.analyst_name);
        const cls = tk.status_is_closed ? 'pm-ticket-badge task-badge task-done' : 'pm-ticket-badge task-badge';
        // ⚠️ `?task=`, not `?id=`. assets/js/tasks.js reads exactly that one
        // parameter, so the wrong name opens the Tasks board and quietly does
        // nothing — a link that looks like it worked. Same trap the notification
        // deep-links document for `?ticket_id=`.
        return `<a class="${cls}" href="../tasks/index.php?task=${tk.id}" target="_blank"
                   title="${escapeHtml(bits.join(' · '))}"
                   ${window.TicketWorkspace?.isActive() || window.TaskSidePanel ? `onclick="if (!event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey) { event.preventDefault(); openTicketTaskInPlace(${ticketId}, ${tk.id}); }"` : ''}>
            ${box} <span class="pill-text">${escapeHtml(tk.title)}${prog}</span>
            ${rpBadge('task', tk.id)}
            <span class="pm-ticket-unlink" title="${escapeHtml(t('tickets.tasks.unlink_title'))}"
                  onclick="event.preventDefault();event.stopPropagation();unlinkTicketTask(event, ${tk.id}, ${ticketId});">&#10005;</span>
        </a>`;
    }).join('');
    hosts.forEach(host => { host.innerHTML = html; });

    // The strip's "nothing yet" note is drawn before these arrive, so it has to
    // get out of the way once there is something to show.
    if (tasksForTicket.length) {
        const empty = document.getElementById('linksStripEmpty');
        if (empty) empty.style.display = 'none';
    }
}

/**
 * One picker, both verbs. Typing searches existing tasks; if what you typed
 * matches nothing (or nothing quite right) the first row creates a task with
 * that title. That is why linking and creating are not two menu entries: you
 * see the near-matches as you type, so you link the task that already exists
 * instead of quietly making a second one.
 */
function openLinkTaskPicker(ticketId) {
    const ui = openStripPicker(t('tickets.tasks.search_placeholder'));
    if (!ui) return;
    const { input, results, close } = ui;
    let timer = null;

    // One flat list so the rows are index-addressable: the "create" row is just
    // the first entry rather than a special case, which is what lets creating
    // and linking be the same gesture all the way down to the click handler.
    let current = [];

    /** Draws the task picker rows - the "create" row first, then existing tasks - and binds a mousedown to each. */
    const render = () => {
        if (!current.length) {
            results.innerHTML = `<div class="asset-picker-empty">${escapeHtml(
                input.value.trim() === '' ? t('tickets.tasks.type_to_search') : t('tickets.tasks.no_matches')
            )}</div>`;
            results.classList.add('active');
            return;
        }

        let lastKind = null;
        results.innerHTML = current.map((r, i) => {
            const heading = r.kind !== lastKind
                ? `<div class="asset-picker-group">${escapeHtml(
                    r.kind === 'create' ? t('tickets.tasks.group_create') : t('tickets.tasks.group_existing'))}</div>`
                : '';
            lastKind = r.kind;

            if (r.kind === 'create') {
                return heading + `<div class="asset-picker-result" data-idx="${i}">
                    <span>&#10010; ${escapeHtml(t('tickets.tasks.create_named', { title: r.title }))}</span>
                </div>`;
            }
            const box    = r.status_is_closed ? '&#9745;' : '&#9744;';
            const detail = r.linked_elsewhere
                ? t('tickets.tasks.moves_from', { ticket: r.linked_ticket_number || '' })
                : (r.status || '');
            return heading + `<div class="asset-picker-result" data-idx="${i}">
                <span>${box} ${escapeHtml(r.title)}</span>
                <span class="asset-picker-detail">${escapeHtml(detail)}</span>
            </div>`;
        }).join('');

        // ⚠️ Without this the rows are written into a container that CSS keeps at
        // display:none, so the picker looks completely dead while working
        // perfectly. That is exactly how this shipped the first time.
        results.classList.add('active');

        // Bound rather than inlined: a task title carrying an apostrophe or a
        // quote would break an onclick attribute built by string concatenation.
        results.querySelectorAll('.asset-picker-result').forEach(el => {
            el.addEventListener('mousedown', e => {
                e.preventDefault();
                pick(current[parseInt(el.dataset.idx, 10)]);
            });
        });
    };

    /**
     * Creates a task from the typed title, or links the chosen existing task after asking first when it would move off another ticket.
     */
    const pick = async (r) => {
        if (!r) return;
        if (r.kind === 'create') { createTaskForTicket(ticketId, r.title); return; }

        // ⚠️ A task belongs to ONE ticket — `tasks.ticket_id` is a single
        // column — so linking one that is already attached MOVES it off the
        // other ticket. The picker labelled the row "moves from TICKET-x", but a
        // label you may have read is not consent, and the other ticket loses a
        // task without anybody being asked. (Ed)
        //
        // The task side asks before replacing a link; this is the same event
        // approached from the other end, so it asks in the same way.
        if (r.linked_elsewhere) {
            const ok = await showConfirm({
                title:   t('tickets.tasks.move_title'),
                message: t('tickets.tasks.move_confirm', {
                    title:  r.title || '',
                    ticket: r.linked_ticket_number || t('tickets.tasks.another_ticket')
                }),
                okLabel: t('tickets.tasks.move_ok'),
                okClass: 'primary'
            });
            if (!ok) return;
        }
        linkTaskToTicket(ticketId, r.id);
    };

    /**
     * Searches linkable tasks for the typed text and rebuilds the list with a "create" row at the top, even when the search fails.
     */
    const search = async (typed) => {
        let rows = [];
        try {
            const res = await fetch('../api/tickets/search_linkable_tasks.php?ticket_id=' + ticketId
                + '&q=' + encodeURIComponent(typed));
            const data = await res.json();
            if (data.success) rows = data.results || [];
        } catch (e) { /* still offer to create what they typed */ }

        current = [{ kind: 'create', title: typed }]
            .concat(rows.map(r => Object.assign({ kind: 'task' }, r)));
        render();
    };

    input.oninput = () => {
        clearTimeout(timer);
        const typed = input.value.trim();
        if (typed === '') { current = []; render(); return; }
        timer = setTimeout(() => search(typed), 200);
    };

    input.onkeydown = e => { if (e.key === 'Escape') close(); };

    render();   // "type to search" straight away, so the box never looks broken
}

/** Creates a new task with the given title, linked to the ticket. */
async function createTaskForTicket(ticketId, title) {
    await postTaskLink(ticketId, { ticket_id: ticketId, title: title },
        t('tickets.tasks.created_toast', { title: title }));
}

/** Links an existing task to the ticket (moving it off any other ticket it was on). */
async function linkTaskToTicket(ticketId, taskId) {
    await postTaskLink(ticketId, { ticket_id: ticketId, task_id: taskId },
        t('tickets.tasks.linked_toast'));
}

/**
 * Posts a create-or-link request to save_ticket_task.php, closes the strip picker and shows a toast.
 *
 * Reloads the task pills only when the ticket is the one open, since the request may come from a modal for another ticket.
 */
async function postTaskLink(ticketId, body, okMessage) {
    try {
        const res = await fetch('../api/tickets/save_ticket_task.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(body)
        });
        const data = await res.json();
        if (!data.success) {
            showToast(data.error || t('tickets.tasks.link_failed'), 'error');
            return;
        }
        const host = document.getElementById('stripPickerHost');
        if (host) { host.hidden = true; host.innerHTML = ''; }
        showToast(okMessage, 'success');
        // From the phone modal the ticket may not be the open one; the open
        // one's strip is the only one there is to refresh.
        if (!currentEmail || currentEmail.ticket_id == ticketId) await loadTicketTasks(ticketId);
    } catch (e) {
        showToast(t('tickets.tasks.link_failed'), 'error');
    }
}

/** Asks, then unlinks a task from the ticket (the task itself is kept) and reloads the task pills. */
async function unlinkTicketTask(event, taskId, ticketId) {
    event.preventDefault();
    event.stopPropagation();
    // Unlink, not delete — say so, because a ✕ on a pill could reasonably be
    // read either way and one of those readings destroys somebody's work.
    if (!(await showConfirm({
        title: t('tickets.tasks.unlink_title'),
        message: t('tickets.tasks.unlink_confirm'),
        okLabel: 'OK', okClass: 'primary'
    }))) return;
    try {
        const res = await fetch('../api/tickets/delete_ticket_task.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ ticket_id: ticketId, task_id: taskId })
        });
        const data = await res.json();
        if (!data.success) { showToast(data.error || t('tickets.tasks.link_failed'), 'error'); return; }
        showToast(t('tickets.tasks.unlinked_toast'), 'success');
        await loadTicketTasks(ticketId);
    } catch (e) {
        showToast(t('tickets.tasks.link_failed'), 'error');
    }
}

// ============================================================
// Escalate to an external issue tracker (#950).
//
// The MANUAL entry point. It calls the same service the workflow action does —
// api/integrations/escalate_ticket.php → integrationsEscalate() — so every
// guard, including the company check, has exactly one implementation.
//
// ⚠️ The preview is the point. This is a one-way door into a system we do not
// control: once the issue exists we cannot unsend it, and everyone with access
// to that tracker can read it. So the analyst sees the exact text FIRST, and
// the modal opens with the escalate button disabled until they have.
// ============================================================
let escalateTicketId = null;

/**
 * Opens the "escalate to an external tracker" modal for a ticket.
 *
 * Loads the tracker connections the ticket's company may use, then asks escalate_ticket.php for a preview
 * (summary, body, attachments, confidential flag) so the analyst sees exactly what will be sent before anything is.
 */
async function openEscalateTrackerModal(ticketId, ref) {
    escalateTicketId = ticketId;
    const modal = document.getElementById('escalateTrackerModal');
    if (!modal) return;

    document.getElementById('escTicketRef').textContent = ref || ('#' + ticketId);
    document.getElementById('escProject').value = '';
    document.getElementById('escIssueType').value = 'Bug';
    document.getElementById('escPreview').textContent = t('tickets.tracker.loading_preview');
    document.getElementById('escSummary').value = '';
    // ⚠️ classList.add('active'), NOT style.display. `.modal` is already
    // `display: flex` and is hidden with visibility/opacity, so setting display
    // achieves precisely nothing — the modal stays invisible and the click looks
    // like it did nothing at all.
    modal.classList.add('active');

    // Only connections this ticket's company may actually use — the endpoint
    // filters by the same rule the service enforces, so the analyst is never
    // offered a tracker that would then refuse them.
    const sel = document.getElementById('escConnection');
    sel.innerHTML = `<option>${escapeHtml(t('common.loading'))}</option>`;
    try {
        const r = await fetch(`../api/integrations/connections_for_ticket.php?ticket_id=${ticketId}`);
        const j = await r.json();
        const list = (j && j.connections) || [];
        sel.innerHTML = list.length
            ? list.map(c => `<option value="${c.id}">${escapeHtml(c.name)}</option>`).join('')
            : `<option value="">${escapeHtml(t('tickets.tracker.no_connections'))}</option>`;
        document.getElementById('escalateGoBtn').disabled = !list.length;
    } catch (e) {
        sel.innerHTML = `<option value="">${escapeHtml(t('tickets.tracker.no_connections'))}</option>`;
        document.getElementById('escalateGoBtn').disabled = true;
    }

    // Build the description server-side and show it verbatim. Preview mode never
    // touches the tracker.
    try {
        const r = await fetch('../api/integrations/escalate_ticket.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({ticket_id: ticketId, preview: 1})
        });
        const j = await r.json();
        if (j.success) {
            document.getElementById('escSummary').value = j.summary || '';
            document.getElementById('escPreview').textContent = j.body || '';
            renderEscalateAttachments(j.attachments || []);
            renderEscalateConfidential(!!j.confidential);
        } else {
            document.getElementById('escPreview').textContent = j.error || '';
            renderEscalateAttachments([]);
            renderEscalateConfidential(false);
        }
    } catch (e) {
        document.getElementById('escPreview').textContent = t('tickets.tracker.preview_failed');
    }
}

/**
 * The files that will travel with the issue.
 *
 * ⚠️ Shown BEFORE anything is sent, for the same reason the description is: an
 * attachment cannot be unsent, and a screenshot can carry far more than the
 * person attaching it intended. A file that will NOT be sent (too large, or
 * missing on disk) is still listed, struck through — "it silently did not go"
 * is exactly the surprise this is here to prevent.
 */
function renderEscalateAttachments(files) {
    const box = document.getElementById('escAttachments');
    if (!box) return;
    if (!files.length) { box.style.display = 'none'; box.innerHTML = ''; return; }

    const rows = files.map(f => {
        const skipped = !!f.skip_reason;
        const name = escapeHtml(f.filename) + ' <span style="opacity:.65">(' + escapeHtml(f.size_human) + ')</span>';
        return '<li style="margin:2px 0;' + (skipped ? 'opacity:.55;text-decoration:line-through;' : '') + '">'
             + name
             + (skipped ? ' <span style="text-decoration:none;font-style:italic">— '
                          + escapeHtml(t('tickets.tracker.attach_skipped')) + '</span>' : '')
             + '</li>';
    }).join('');

    const sending = files.filter(f => !f.skip_reason).length;
    box.innerHTML =
        '<div style="font-size:var(--font-size-sm, 12px);font-weight:600;color:var(--text);margin-bottom:var(--space-1, 4px);">'
        + escapeHtml(t('tickets.tracker.attach_heading').replace('{count}', sending)) + '</div>'
        + '<ul style="margin:0;padding-left:18px;font-size:var(--font-size-sm, 12px);color:var(--text-muted);">' + rows + '</ul>';
    box.style.display = '';
}

/**
 * A confidential ticket (discussion #62) can still be escalated, but only on
 * purpose: a warning and a box to tick, above the attachments. The server
 * refuses the escalation without it, so this is the explanation, not the guard.
 */
function renderEscalateConfidential(isConfidential) {
    let box = document.getElementById('escConfidential');
    const anchor = document.getElementById('escAttachments');
    if (!box && anchor) {
        box = document.createElement('div');
        box.id = 'escConfidential';
        anchor.parentNode.insertBefore(box, anchor);
    }
    if (!box) return;
    if (!isConfidential) { box.style.display = 'none'; box.innerHTML = ''; return; }
    box.style.cssText = 'margin:10px 0;padding:10px var(--space-3, 12px);border-radius:var(--radius-md, 6px);font-size:var(--font-size-md, 13px);line-height:1.45;'
        + 'background:var(--warning-bg,#fff4ce);border:1px solid var(--warning-border,#f0d78c);color:var(--warning-text,#6b5900);';
    box.innerHTML = '<strong>' + escapeHtml(t('tickets.tracker.confidential_title')) + '</strong><br>'
        + escapeHtml(t('tickets.tracker.confidential_body'))
        + '<label style="display:flex;gap:var(--space-2, 8px);align-items:center;margin-top:var(--space-2, 8px);font-weight:600;">'
        + '<input type="checkbox" id="escConfidentialOk"> ' + escapeHtml(t('tickets.tracker.confidential_confirm')) + '</label>';
}

/** Closes the escalate-to-tracker modal and forgets which ticket it was for. */
function closeEscalateTrackerModal() {
    const m = document.getElementById('escalateTrackerModal');
    if (m) m.classList.remove('active');
    escalateTicketId = null;
}

/**
 * Raises the issue in the chosen tracker from the escalate modal, toasts the new issue key and reloads the ticket.
 *
 * Requires a project; passes the confidential tick through and leaves the server to decide whether it is needed.
 */
async function submitEscalateTracker() {
    if (!escalateTicketId) return;
    const btn = document.getElementById('escalateGoBtn');
    const project = document.getElementById('escProject').value.trim();
    if (!project) { showToast(t('tickets.tracker.project_required'), 'error'); return; }

    btn.disabled = true;
    try {
        const r = await fetch('../api/integrations/escalate_ticket.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({
                ticket_id:     escalateTicketId,
                connection_id: document.getElementById('escConnection').value,
                project:       project,
                issue_type:    document.getElementById('escIssueType').value.trim() || 'Bug',
                summary:       document.getElementById('escSummary').value.trim(),
                // Only meaningful for a confidential ticket; the server decides.
                confirm_confidential: !!(document.getElementById('escConfidentialOk') || {}).checked
            })
        });
        const j = await r.json();
        if (j.success) {
            // The tracker's key is the useful bit of feedback — it is what the
            // analyst will quote to the dev team.
            const key = (j.link && j.link.external_key) ? j.link.external_key : '';
            showToast(key ? t('tickets.tracker.raised').replace('{key}', key)
                          : t('tickets.tracker.raised_generic'), 'success');
            // Capture the id BEFORE closing — closing nulls it, and reloading
            // ticket 0 would blank the pane just as the analyst wants to see the
            // new pill appear.
            const reloadId = escalateTicketId;
            closeEscalateTrackerModal();
            loadTicketById(reloadId, {refresh: true});
        } else {
            // Pass the real reason through: "Epic Link is required", or the
            // company guard's refusal. A generic failure teaches nobody anything.
            showToast(j.error || t('tickets.tracker.failed'), 'error');
        }
    } catch (e) {
        showToast(t('tickets.tracker.failed'), 'error');
    } finally {
        btn.disabled = false;
    }
}

// Right-click "Link to ticket…" — targets whichever ticket was right-clicked.
function openContextLinkTicket() {
    closeTicketContextMenu();
    if (!ctxTargetTicketId) return;
    openLinkTicketModal(ctxTargetTicketId, ctxTargetTicketRef, '');
}

let linkTicketSourceId = null;
let linkTicketSourceRef = '';
let linkTicketSearchTimer = null;

/**
 * Opens the link-ticket modal for a source ticket with "Related" preselected, and loads the list of tickets to link to.
 */
function openLinkTicketModal(ticketId, ticketRef, subject) {
    linkTicketSourceId = ticketId;
    linkTicketSourceRef = ticketRef || ('Ticket ' + ticketId);
    document.getElementById('linkTicketRef').textContent = linkTicketSourceRef;
    const rel = document.querySelector('input[name="ticketLinkRelation"][value="related"]');
    if (rel) rel.checked = true;
    const s = document.getElementById('linkTicketSearch'); if (s) s.value = '';
    document.getElementById('linkTicketModal').classList.add('active');
    loadLinkTicketList();
}
/** Closes the link-ticket modal. */
function closeLinkTicketModal() { document.getElementById('linkTicketModal').classList.remove('active'); }
/** Reloads the link-ticket list 250ms after the last keystroke in its search box. */
function linkTicketSearchDebounced() { clearTimeout(linkTicketSearchTimer); linkTicketSearchTimer = setTimeout(loadLinkTicketList, 250); }

/**
 * Fills the link-ticket modal with the tickets that may be linked to the source ticket, filtered by the search box.
 */
async function loadLinkTicketList() {
    const list = document.getElementById('linkTicketList');
    const q = (document.getElementById('linkTicketSearch') || {}).value || '';
    list.innerHTML = '<div class="lp-empty">Loading…</div>';
    try {
        const data = await fetch('../api/tickets/list_linkable_tickets.php?source_ticket_id=' + encodeURIComponent(linkTicketSourceId) + '&q=' + encodeURIComponent(q.trim())).then(r => r.json());
        if (!data.success) { list.innerHTML = '<div class="lp-empty">' + escapeHtml(data.error || 'Failed to load') + '</div>'; return; }
        const rows = (data.tickets || []).map(tk => `<div class="lp-row" onclick="pickLinkTicket(${tk.id})">
            <span class="lp-num">${escapeHtml(tk.ticket_number || ('#' + tk.id))}</span>
            <span class="lp-title">${escapeHtml(tk.subject || '')}</span>
            <span class="lp-status">${escapeHtml(tk.status || '')}</span></div>`).join('');
        list.innerHTML = rows || '<div class="lp-empty">' + (q.trim() ? 'No matching tickets.' : 'No other tickets found.') + '</div>';
    } catch (e) { list.innerHTML = '<div class="lp-empty">Failed to load tickets</div>'; }
}

/**
 * Links the source ticket to the chosen ticket with the selected relation, then refreshes the open ticket if it is the source.
 */
async function pickLinkTicket(targetId) {
    const relEl = document.querySelector('input[name="ticketLinkRelation"]:checked');
    const relation = relEl ? relEl.value : 'related';
    try {
        const res = await fetch('../api/tickets/create_ticket_link.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ source_ticket_id: linkTicketSourceId, target_ticket_id: targetId, relation: relation })
        });
        const data = await res.json();
        if (data.success) {
            showToast(window.t('tickets.inbox_ui.tickets_linked'), 'success');
            closeLinkTicketModal();
            if (currentEmail && currentEmail.ticket_id == linkTicketSourceId) selectEmail(currentEmail.id, {refresh: true});
        } else showToast(data.error || 'Could not link', 'error');
    } catch (e) { showToast(window.t('tickets.inbox_ui.failed_to_link_tickets'), 'error'); }
}

/** Removes a ticket-to-ticket link and refreshes the open ticket. */
async function unlinkTicketLink(linkId) {
    try {
        const res = await fetch('../api/tickets/delete_ticket_link.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ link_id: linkId })
        });
        const data = await res.json();
        if (data.success) { showToast(window.t('tickets.inbox_ui.unlinked'), 'success'); if (currentEmail) selectEmail(currentEmail.id, {refresh: true}); }
        else showToast(data.error || window.t('tickets.inbox_ui.failed'), 'error');
    } catch (e) { showToast(window.t('tickets.inbox_ui.failed'), 'error'); }
}

/**
 * Builds the HTML strip of screen recordings on a ticket - a video player and file name, size and duration for each - or an empty string when there are none.
 */
function buildRecordingsStrip(recordings) {
    if (!recordings || !recordings.length) return '';
    const cards = recordings.map(r => {
        const url = `../api/self-service/get_recording.php?id=${r.id}`;
        const sizeMb = (r.file_size / 1048576).toFixed(1);
        const durLabel = r.duration_seconds ? formatRecordingDuration(r.duration_seconds) : '';
        const audioLabel = r.has_audio ? ' &middot; with audio' : '';
        return `
            <div class="recording-card">
                <video controls preload="metadata" src="${url}"></video>
                <div class="recording-meta">
                    ${escapeHtml(r.original_filename || 'recording')}
                    &middot; ${sizeMb} MB
                    ${durLabel ? '&middot; ' + durLabel : ''}
                    ${audioLabel}
                </div>
            </div>`;
    }).join('');
    return `
        <div class="recordings-strip">
            <div class="recordings-strip-header">🎥 Screen recordings (${recordings.length})</div>
            ${cards}
        </div>`;
}

/** Formats a number of seconds as m:ss. */
function formatRecordingDuration(seconds) {
    const m = Math.floor(seconds / 60);
    const s = seconds % 60;
    return m + ':' + (s < 10 ? '0' : '') + s;
}

// Load and display all correspondence for a ticket. isAuto=true marks a 15s
// background refresh (channel tickets) so we don't disturb the analyst's draft.
async function loadCorrespondenceThread(ticketId, isAuto = false) {
    const isCurrent = ticketReadGuard(ticketId);
    const container = document.getElementById('threadContainer');
    if (!container) { if (isAuto) stopChannelAutoRefresh(); return; }

    try {
        const response = await fetch(`${API_BASE}get_ticket_thread.php?ticket_id=${ticketId}`);
        const data = await response.json();
        if (!isCurrent()) return;
        if (!data.success) throw new Error('Ticket section lookup failed');
        window.TicketWorkspace?.setSectionState(ticketId, 'conversation', 'ready', null, 'thread');

        // Remember the channel so Reply composes over WhatsApp etc. rather than email.
        currentTicketChannel = data.channel || 'email';
        currentChannelWindowOpen = !!data.window_open;
        currentChannelProvider = data.channel_provider || '';
        convPhotosThread = !!data.photos;

        // Render the composer on a fresh open, or when the 24h-window state flips —
        // but NOT on every auto-refresh, so an in-progress draft/template isn't wiped.
        if (currentTicketChannel === 'email' || !isAuto || currentChannelWindowOpen !== lastComposerWindowOpen) {
            renderChannelComposer(ticketId);
        }
        lastComposerWindowOpen = currentChannelWindowOpen;

        if (data.success && data.emails && data.emails.length > 0) {
            // Reverse so most recent email is at the top
            const emails = [...data.emails].reverse();
            window.__threadEmails = emails.map(x => ({ id: x.id, subject: x.subject || '', direction: x.direction, from_address: x.from_address || '',
                                                        to_recipients: x.to_recipients || '', cc_recipients: x.cc_recipients || '' }));
            container.innerHTML = emails.map((e, index) => {
                const isOutbound = e.direction === 'Outbound';
                return `
                    ${index > 0 ? '<div class="thread-separator"></div>' : ''}
                    ${/* Right-click on the message HEADER opens split too — that is what
                          an analyst reaches for, and it was the first thing Ed tried.
                          Deliberately NOT on the message body: analysts copy text out of
                          messages constantly, and stealing the browser's own context menu
                          to save one click would be a bad trade. */''}
                    <div class="thread-meta" oncontextmenu="event.preventDefault(); openSplitModal(${ticketId}, ${e.id}); return false;">
                        <span class="thread-direction-badge ${isOutbound ? 'outbound' : 'inbound'}">${escapeHtml(isOutbound ? t('tickets.reading_pane.badge_sent') : t('tickets.reading_pane.badge_received'))}</span>
                        ${convPhotosThread ? convAvatarHtml(e.sender_photo, (isOutbound && e.sent_by_name) || e.from_name || e.from_address) : ''}<strong>${senderLabel(e.from_name, e.from_address, false)}</strong>
                        ${e.from_address && (addressWorthShowing(e.from_address) || !e.from_name) ? '&lt;' + escapeHtml(e.from_address) + '&gt; ' : ''}&mdash; ${formatFullDateTime(e.received_datetime)}
                        ${/* GH #452: who sent it - the mailbox or the bot is only how it went. */''}
                        ${isOutbound && e.sent_by_name ? `<span class="thread-sent-by">${escapeHtml(t('tickets.reading_pane.sent_by', { name: e.sent_by_name }))}</span>` : ''}
                        ${entryEditedHtml(e)}
                        ${/* Split starts FROM a message, so the control belongs on the
                              message — not in the toolbar, where you would first have to
                              say which one. Revealed on hover: it is an occasional action
                              and eleven of them would shout over the conversation. */''}
                        ${/* GH #306: Reply / Forward FROM this message - starts from its subject, so a
                              provider's own number ("#TCK89633 - FW: ...") carries into the follow-up. */''}
                        ${(e.channel || 'email') === 'email' && !e.deleted_at ? `
                        <button type="button" class="thread-split-btn" title="${escapeHtml(t('tickets.thread.reply_this_title'))}" onclick="replyFromThread(${e.id}, 'reply')">
                            <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 17 4 12 9 7"/><path d="M20 18v-2a4 4 0 0 0-4-4H4"/></svg>
                            <span>${escapeHtml(t('tickets.thread.reply'))}</span>
                        </button>
                        <button type="button" class="thread-split-btn" title="${escapeHtml(t('tickets.thread.forward_this_title'))}" onclick="replyFromThread(${e.id}, 'forward')">
                            <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 17 20 12 15 7"/><path d="M4 18v-2a4 4 0 0 1 4-4h12"/></svg>
                            <span>${escapeHtml(t('tickets.thread.forward'))}</span>
                        </button>` : ''}
                        ${/* Translate this message (Enterprise readiness roadmap item 3) - only when
                              an administrator has switched it on (Tickets -> Settings -> General). */''}
                        ${(window.TICKET_AI && window.TICKET_AI.translate_enabled) && !e.deleted_at ? `
                        <button type="button" class="thread-split-btn" title="${escapeHtml(t('tickets.thread.translate_title'))}" onclick="translateThreadMessage(${ticketId}, ${e.id}, this)">
                            <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 8l6 6"/><path d="M4 14l6-6 2-3"/><path d="M2 5h12"/><path d="M7 2h1"/><path d="M22 22l-5-10-5 10"/><path d="M14 18h6"/></svg>
                            <span>${escapeHtml(t('tickets.thread.translate'))}</span>
                        </button>` : ''}
                        <button type="button" class="thread-split-btn" title="${escapeHtml(t('tickets.split.from_here_title'))}"
                                onclick="openSplitModal(${ticketId}, ${e.id})">
                            <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 3v6a3 3 0 0 0 3 3h6"/><path d="M6 21v-6"/><circle cx="6" cy="18" r="3"/><circle cx="18" cy="12" r="3"/></svg>
                            <span>${escapeHtml(t('tickets.split.from_here'))}</span>
                        </button>
                        ${/* GH #626: a reply sent from the ticket - edit or delete the record of it. */''}
                        ${e.can_change ? `
                        <button type="button" class="thread-split-btn" onclick="editTicketEntry('reply', ${Number(e.id)})"><span>${escapeHtml(t('tickets.entries.edit'))}</span></button>
                        <button type="button" class="thread-split-btn" onclick="deleteTicketEntry('reply', ${Number(e.id)})"><span>${escapeHtml(t('tickets.entries.delete'))}</span></button>` : ''}
                    </div>
                    ${(e.channel || 'email') === 'email' ? threadRecipientsHtml(e) : ''}
                    ${e.subject && (e.channel || 'email') === 'email' ? `<div class="thread-subject">${escapeHtml(e.subject)}</div>` : ''}
                    ${e.same_kind && MC.flag_duplicates ? `<div class="dup-note">${escapeHtml(
                        e.same_kind === 'identical'
                            ? t('tickets.reading.same_as_identical').replace('{time}', formatFullDateTime(e.same_as_time))
                            : t('tickets.reading.same_as_near').replace('{time}', formatFullDateTime(e.same_as_time)))}</div>` : ''}
                    ${+e.is_auto_reply ? `<div class="dup-note">${escapeHtml(t('tickets.reading.auto_reply'))}</div>` : ''}
                    ${e.deleted_at ? entryDeletedHtml(e) : emailBodyHost(e.body_content, 'thread-message-body' + ((e.same_kind && MC.flag_duplicates) || +e.is_auto_reply ? ' mc-force' : ''), e.body_type)}
                    <div class="thread-translation" id="thread-tr-${e.id}" hidden></div>
                `;
            }).join('');
            if (typeof window.syncParticipantCcButtons === 'function') window.syncParticipantCcButtons();
            // Isolate each thread body in a shadow root (see emailBodyHost).
            hydrateEmailBodies(container);
            tgGroupOlder(container);
        }
    } catch (error) {
        if (!isCurrent()) return;
        if (window.TicketWorkspace?.isActive()) {
            TicketWorkspace.setSectionState(ticketId, 'conversation', 'error', null, 'thread');
            return;
        }
        console.error('Error loading thread:', error);
    }

    // Manage the 15s live refresh for channel tickets. Only (re)arm on a fresh open;
    // the timer itself calls back with isAuto=true.
    if (!isAuto) {
        stopChannelAutoRefresh();
        // GH #267: with live updates on, the page's heartbeat refreshes the thread when a
        // message arrives (liveOpenTicketChanged); this timer is the fallback when they are off.
        if (currentTicketChannel !== 'email' && !window.LivePulse?.enabled()) {
            channelRefreshTimer = setInterval(() => {
                // Stop if the analyst is no longer viewing this ticket's thread.
                if (!document.getElementById('threadContainer')) { stopChannelAutoRefresh(); return; }
                loadCorrespondenceThread(ticketId, true);
                loadTicketAttachments(ticketId); // keep the "N attachments" bar current
            }, 15000);
        }
    }
}

/** Stops the 15-second thread refresh used for channel (WhatsApp, Telegram...) tickets, if it is running. */
function stopChannelAutoRefresh() {
    if (channelRefreshTimer) {
        clearInterval(channelRefreshTimer);
        channelRefreshTimer = null;
    }
}

// Shared translation helper for every channel-composer string (WhatsApp/
// Telegram/Slack reply box, its templates, and its AI actions), falling back
// to the key itself — same convention as the other per-module t() wrappers in
// this file (e.g. the search modal's T() above) — so a missing key is visible
// rather than silently blank.
function Tc(key, params) {
    return window.t ? window.t('tickets.channel_composer.' + key, params) : key;
}

// A human label for a channel, used in the composer header and toasts.
function channelDisplayLabel(channelType) {
    const labels = { whatsapp: 'WhatsApp', telegram: 'Telegram', slack: 'Slack', webchat: Tc('label_webchat') };
    return labels[channelType] || channelType;
}

// Render (or remove) the inline channel reply composer for WhatsApp-style tickets.
// Email tickets use the existing email modal and get no composer here.
function renderChannelComposer(ticketId) {
    const existing = document.getElementById('channelComposer');
    if (currentTicketChannel === 'email') {
        if (existing) existing.remove();
        return;
    }

    const label = channelDisplayLabel(currentTicketChannel);

    // Attaching a file is only offered where MessagingProvider::sendMedia() is
    // actually implemented (Telegram, and WhatsApp via Twilio or Meta).
    // Slack and web chat still hit the base class's "not supported for this
    // channel yet" — showing the button there would just be a guaranteed
    // error, so it's gated on the channel rather than shown always and left
    // to fail. Widen this list as more providers gain sendMedia().
    const canAttach = (currentTicketChannel === 'telegram' || currentTicketChannel === 'whatsapp');

    let inner;
    if (currentChannelWindowOpen) {
        // Inside the 24h window (or always, for a channel with no such window).
        inner = `
            <textarea id="channelComposerText" class="channel-composer-text" rows="3" placeholder="${escapeHtml(Tc('placeholder'))}"></textarea>
            ${canAttach ? `<input type="file" id="channelAttachFile" style="display:none;" onchange="sendChannelAttachment(${ticketId})">` : ''}
            <div class="channel-composer-actions">
                ${canAttach ? `<button class="action-btn" id="channelAttachBtn" onclick="document.getElementById('channelAttachFile').click()" title="${escapeHtml(Tc('attach_title'))}">
                    <span class="action-btn-icon">📎</span><span>${escapeHtml(Tc('attach'))}</span>
                </button>` : ''}
                <button class="action-btn" onclick="aiSuggestChannelReply(${ticketId})" title="${escapeHtml(Tc('suggest_title'))}">
                    <span class="action-btn-icon">🤖</span><span>${escapeHtml(Tc('suggest'))}</span>
                </button>
                <button class="action-btn" onclick="aiSummariseChannel(${ticketId})" title="${escapeHtml(Tc('summarise_title'))}">
                    <span class="action-btn-icon">📝</span><span>${escapeHtml(Tc('summarise'))}</span>
                </button>
                ${window.SEND_AND_WAIT ? `<button class="action-btn" id="channelSendWaitBtn" onclick="sendChannelMessage(${ticketId}, true)">
                    <span class="action-btn-icon">⏳</span><span>${escapeHtml(t('tickets.reply_modal.send_and_set', { status: window.SEND_AND_WAIT.name }))}</span>
                </button>` : ''}
                <button class="action-btn action-btn-primary" id="channelSendBtn" onclick="sendChannelMessage(${ticketId})">
                    <span class="action-btn-icon">📤</span><span>${escapeHtml(Tc('send'))}</span>
                </button>
            </div>`;
    } else {
        // Window closed: only a pre-approved template can re-open the conversation.
        // Only WhatsApp providers (Twilio/Meta) have this rule — this branch is
        // unreachable for every other channel (see get_ticket_thread.php), so the
        // wording can safely name WhatsApp specifically rather than say "the provider".
        inner = `
            <div class="channel-window-closed">${escapeHtml(Tc('window_closed'))}</div>
            <label class="channel-tpl-label">${escapeHtml(Tc('template_label'))}</label>
            <select id="channelTemplateSelect" class="channel-composer-text" onchange="onChannelTemplatePick(${ticketId})">
                <option value="">${escapeHtml(Tc('loading_templates'))}</option>
            </select>
            <div id="channelTemplateVars"></div>
            <div class="channel-composer-actions">
                <button class="action-btn" onclick="aiSummariseChannel(${ticketId})" title="${escapeHtml(Tc('summarise_title'))}">
                    <span class="action-btn-icon">📝</span><span>${escapeHtml(Tc('summarise'))}</span>
                </button>
                <button class="action-btn action-btn-primary" id="channelSendTplBtn" onclick="sendChannelTemplate(${ticketId})" disabled>
                    <span class="action-btn-icon">📤</span><span>${escapeHtml(Tc('send_template'))}</span>
                </button>
            </div>`;
    }

    const html = `
        <div id="channelComposer" class="channel-composer">
            <div class="channel-composer-head">
                <span class="thread-direction-badge outbound">${escapeHtml(label)}</span>
                <span class="channel-composer-title">${escapeHtml(Tc('reply_title', { channel: label }))}</span>
            </div>
            ${inner}
        </div>`;

    const body = document.querySelector('.email-body');
    if (!body) return;
    if (existing) {
        existing.outerHTML = html;
    } else {
        body.insertAdjacentHTML('afterbegin', html);
    }

    if (!currentChannelWindowOpen) {
        loadChannelTemplates();
    }
}

// Load the templates matching this channel's provider into the picker.
async function loadChannelTemplates() {
    const sel = document.getElementById('channelTemplateSelect');
    if (!sel) return;
    try {
        const q = currentChannelProvider ? ('?provider=' + encodeURIComponent(currentChannelProvider)) : '';
        const res = await fetch(API_BASE.replace('tickets/', 'messaging/') + 'get_templates.php' + q, { credentials: 'same-origin' });
        const data = await res.json();
        channelTemplates = (data.success && data.templates) ? data.templates : [];
        if (!channelTemplates.length) {
            sel.innerHTML = `<option value="">${escapeHtml(Tc('no_templates'))}</option>`;
            return;
        }
        sel.innerHTML = `<option value="">${escapeHtml(Tc('choose_template'))}</option>` +
            channelTemplates.map(t => `<option value="${t.id}">${escapeHtml(t.name)}</option>`).join('');
    } catch (e) {
        sel.innerHTML = `<option value="">${escapeHtml(Tc('templates_load_failed'))}</option>`;
    }
}

// When a template is chosen, render an input per {{n}} variable + a live preview.
function onChannelTemplatePick(ticketId) {
    const sel = document.getElementById('channelTemplateSelect');
    const varsEl = document.getElementById('channelTemplateVars');
    const sendBtn = document.getElementById('channelSendTplBtn');
    const tpl = channelTemplates.find(t => String(t.id) === String(sel.value));
    if (!tpl) { varsEl.innerHTML = ''; if (sendBtn) sendBtn.disabled = true; return; }

    let fields = '';
    for (let i = 1; i <= (tpl.var_count || 0); i++) {
        fields += `<input type="text" class="channel-composer-text channel-tpl-var" data-idx="${i}" placeholder="${escapeHtml(Tc('template_var_placeholder', { n: i }))}" oninput="updateChannelTemplatePreview()" style="margin-top:6px;">`;
    }
    varsEl.innerHTML = `
        ${fields}
        <div class="channel-tpl-preview" id="channelTemplatePreview"></div>`;
    if (sendBtn) sendBtn.disabled = false;
    updateChannelTemplatePreview();
}

// Live preview of the rendered template (placeholders filled in).
function updateChannelTemplatePreview() {
    const sel = document.getElementById('channelTemplateSelect');
    const tpl = channelTemplates.find(t => String(t.id) === String(sel && sel.value));
    const prev = document.getElementById('channelTemplatePreview');
    if (!tpl || !prev) return;
    const vals = Array.from(document.querySelectorAll('.channel-tpl-var')).map(i => i.value);
    let body = tpl.body.replace(/\{\{\s*(\d+)\s*\}\}/g, (m, n) => vals[parseInt(n, 10) - 1] || m);
    prev.textContent = body;
}

// Send the chosen template.
async function sendChannelTemplate(ticketId) {
    const sel = document.getElementById('channelTemplateSelect');
    const btn = document.getElementById('channelSendTplBtn');
    if (!sel || !sel.value) { showToast(Tc('choose_template_first'), 'error'); return; }
    const vars = Array.from(document.querySelectorAll('.channel-tpl-var')).map(i => i.value.trim());
    if (vars.some(v => v === '')) { showToast(Tc('fill_all_template_values'), 'error'); return; }

    const original = btn ? btn.innerHTML : '';
    if (btn) { btn.disabled = true; btn.innerHTML = `<span>${escapeHtml(Tc('sending'))}</span>`; }
    try {
        const res = await fetch(API_BASE.replace('tickets/', 'messaging/') + 'send_template.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' }, credentials: 'same-origin',
            body: JSON.stringify({ ticket_id: ticketId, template_id: parseInt(sel.value, 10), vars })
        });
        const data = await res.json();
        if (data.success) {
            showToast(Tc('template_sent'), 'success');
            loadCorrespondenceThread(ticketId);
        } else {
            showToast(Tc('could_not_send', { error: data.error || Tc('unknown_error') }), 'error');
        }
    } catch (e) {
        showToast(Tc('template_send_failed'), 'error');
    } finally {
        if (btn) { btn.disabled = false; btn.innerHTML = original; }
    }
}

// Send the analyst's reply out over the ticket's channel.
async function sendChannelMessage(ticketId, andWait = false) {
    return trackTicketWrite(() => sendChannelMessageNow(ticketId, andWait === true));
}

/** Send the analyst's reply out over the ticket's channel. The body of sendChannelMessage(), counted as one write by trackTicketWrite(). */
async function sendChannelMessageNow(ticketId, andWait = false) {
    const ta = document.getElementById('channelComposerText');
    const btn = document.getElementById(andWait ? 'channelSendWaitBtn' : 'channelSendBtn');
    if (!ta) return;
    const body = ta.value.trim();
    if (!body) { showToast(Tc('type_message_first'), 'error'); return; }

    const original = btn ? btn.innerHTML : '';
    if (btn) { btn.disabled = true; btn.innerHTML = `<span>${escapeHtml(Tc('sending'))}</span>`; }
    try {
        const res = await fetch(API_BASE.replace('tickets/', 'messaging/') + 'send_message.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify({ ticket_id: ticketId, body, send_and_wait: andWait ? 1 : 0 })   // GH #560
        });
        const data = await res.json();
        if (data.success) {
            ta.value = '';
            showToast(Tc('message_sent'), 'success');
            loadCorrespondenceThread(ticketId);
            // GH #560: the status (or owner) may have changed - refresh the ticket.
            if (data.after && (data.after.status_set || data.after.owner_set) && typeof selectEmail === 'function' && selectedEmailId) {
                selectEmail(selectedEmailId, {refresh: true});
            }
        } else {
            showToast(Tc('could_not_send', { error: data.error || Tc('unknown_error') }), 'error');
        }
    } catch (e) {
        showToast(Tc('message_send_failed'), 'error');
    } finally {
        if (btn) { btn.disabled = false; btn.innerHTML = original; }
    }
}

// Send a file (image, document, …) picked via the composer's Attach button.
// The composer's text box, if anything is typed in it, becomes the caption —
// Telegram shows a caption under the photo/document, same as a person would
// type one there directly, so reusing the textarea needs no separate field.
async function sendChannelAttachment(ticketId) {
    const input = document.getElementById('channelAttachFile');
    const attachBtn = document.getElementById('channelAttachBtn');
    const ta = document.getElementById('channelComposerText');
    if (!input || !input.files || !input.files[0]) return;
    ticketPendingWrites++;
    const file = input.files[0];
    const caption = ta ? ta.value.trim() : '';

    const original = attachBtn ? attachBtn.innerHTML : '';
    if (attachBtn) { attachBtn.disabled = true; attachBtn.innerHTML = `<span>${escapeHtml(Tc('sending'))}</span>`; }
    try {
        const form = new FormData();
        form.append('ticket_id', ticketId);
        form.append('caption', caption);
        form.append('file', file);
        const res = await fetch(API_BASE.replace('tickets/', 'messaging/') + 'send_attachment.php', {
            method: 'POST',
            credentials: 'same-origin',
            body: form
        });
        const data = await res.json();
        if (data.success) {
            if (ta) ta.value = '';
            showToast(Tc('attachment_sent'), 'success');
            loadCorrespondenceThread(ticketId);
        } else {
            showToast(Tc('could_not_send', { error: data.error || Tc('unknown_error') }), 'error');
        }
    } catch (e) {
        showToast(Tc('attachment_send_failed'), 'error');
    } finally {
        if (attachBtn) { attachBtn.disabled = false; attachBtn.innerHTML = original; }
        ticketPendingWrites--;
        window.TicketWorkspace?.flushRender();
        input.value = ''; // let the same file be picked again if the send failed
    }
}

// AI: draft a suggested reply into the composer (analyst reviews before sending).
async function aiSuggestChannelReply(ticketId) {
    const ta = document.getElementById('channelComposerText');
    if (!ta || ta.disabled) return;
    showToast(Tc('drafting_reply'), 'info');
    try {
        const res = await fetch(API_BASE.replace('tickets/', 'messaging/') + 'ai_suggest_reply.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify({ ticket_id: ticketId })
        });
        const data = await res.json();
        if (data.success && data.reply) {
            ta.value = data.reply;
            ta.focus();
        } else {
            showToast(data.error || Tc('draft_failed'), 'error');
        }
    } catch (e) {
        showToast(Tc('draft_failed'), 'error');
    }
}

// AI: summarise the conversation and save it as an internal note on the ticket.
async function aiSummariseChannel(ticketId) {
    showToast(Tc('summarising'), 'info');
    try {
        const res = await fetch(API_BASE.replace('tickets/', 'messaging/') + 'ai_summary.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify({ ticket_id: ticketId })
        });
        const data = await res.json();
        if (data.success) {
            showToast(Tc('summary_added'), 'success');
            if (typeof loadNotes === 'function') loadNotes(ticketId);
        } else {
            showToast(data.error || Tc('summarise_failed'), 'error');
        }
    } catch (e) {
        showToast(Tc('summarise_failed'), 'error');
    }
}

// Assign department
async function assignDepartment() {
    const departmentId = document.getElementById('departmentSelect').value;
    const oldValue = getDisplayName('department', currentEmail.department_id);
    const newValue = getDisplayName('department', departmentId);

    try {
        const response = await fetch(API_BASE + 'assign_ticket.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                ticket_id: currentEmail.ticket_id,
                department_id: departmentId || null
            })
        });
        const data = await response.json();

        if (data.success) {
            await logAudit(currentEmail.ticket_id, 'Department', oldValue, newValue);
            currentEmail.department_id = departmentId || null;
            // Moving into a confidential department makes the ticket confidential on
            // the server (discussion #62) - show it now, not on the next open.
            if (data.sensitivity && data.sensitivity !== currentEmail.sensitivity) {
                currentEmail.sensitivity = data.sensitivity;
                const sensSel = document.getElementById('sensitivitySelect');
                if (sensSel) {
                    sensSel.value = data.sensitivity;
                    sensSel.classList.toggle('is-confidential', data.sensitivity === 'confidential');
                }
                // GH #432: becoming confidential removed the participants server-side.
                if (typeof loadTicketParticipants === 'function') loadTicketParticipants(currentEmail.ticket_id);
            }
            updatePropertiesSummary();
            loadFolderCounts();
            loadEmails();
        } else {
            showToast('Error assigning department: ' + data.error, 'error');
        }
    } catch (error) {
        console.error('Error:', error);
        showToast(window.t('tickets.inbox_ui.failed_to_assign_department'), 'error');
    }
}

// Assign ticket type
async function assignTicketType() {
    const ticketTypeId = document.getElementById('ticketTypeSelect').value;
    const oldValue = getDisplayName('ticket_type', currentEmail.ticket_type_id);
    const newValue = getDisplayName('ticket_type', ticketTypeId);

    try {
        const response = await fetch(API_BASE + 'assign_ticket.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                ticket_id: currentEmail.ticket_id,
                ticket_type_id: ticketTypeId || null
            })
        });
        const data = await response.json();

        if (data.success) {
            await logAudit(currentEmail.ticket_id, 'Ticket Type', oldValue, newValue);
            currentEmail.ticket_type_id = ticketTypeId || null;
            // Custom fields follow the type (#179): the new type's appear, and
            // answers to fields it does not have are hidden, never deleted.
            loadTicketCustomFields(currentEmail.ticket_id);
            // #1540. A category can be tied to one ticket type, so changing the
            // type can leave the ticket wearing a category that no longer belongs
            // to it. The server CLEARS such a category rather than keeping a pair
            // that disagrees; the pickers have to be re-filtered to match, or the
            // screen would keep showing a value the database no longer holds.
            refilterCategoriesForType();
        } else {
            showToast('Error assigning ticket type: ' + data.error, 'error');
        }
    } catch (error) {
        console.error('Error:', error);
        showToast(window.t('tickets.inbox_ui.failed_to_assign_ticket_type'), 'error');
    }
}

/**
 * Hand the ticket to a team, or take it out of one (#1566).
 *
 * 🔑 Deliberately does NOT touch the analyst. Team and analyst answer different
 * questions — which queue owns it, and who is doing it — and the moment one
 * writes the other as a side effect they start drifting apart. That is exactly
 * how `owner_id` came to disagree with `assigned_analyst_id` on most rows.
 *
 * The server enforces the same rule; this is just the UI honouring it.
 */
async function assignTeam() {
    const sel = document.getElementById('teamSelect');
    if (!sel || !currentEmail) return;
    const newId = sel.value || null;

    /** Returns the name of a team id from ticketTeams, or an empty string, for the audit line. */
    const nameFor = id => {
        if (!id) return '';
        const tm = ticketTeams.find(x => String(x.id) === String(id));
        return tm ? tm.name : '';
    };
    const oldValue = nameFor(currentEmail.assigned_team_id);
    const newValue = nameFor(newId);

    try {
        const response = await fetch(API_BASE + 'assign_ticket.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ ticket_id: currentEmail.ticket_id, assigned_team_id: newId })
        });
        const data = await response.json();
        if (data.success) {
            await logAudit(currentEmail.ticket_id, 'Team', oldValue, newValue);
            currentEmail.assigned_team_id = newId;
            // The folder counts move when a ticket changes queue, and in team
            // grouping the folders themselves are teams.
            loadFolderCounts();
        } else {
            showToast(data.error || window.t('tickets.inbox_ui.failed'), 'error');
            // Put the picker back to what the ticket actually holds rather than
            // leaving the screen showing a value the save refused.
            sel.value = currentEmail.assigned_team_id || '';
        }
    } catch (error) {
        console.error('Error:', error);
        showToast(window.t('tickets.inbox_ui.failed'), 'error');
        sel.value = currentEmail.assigned_team_id || '';
    }
}

// Re-render both category pickers against the ticket's current type, dropping any
// selection the new type does not allow — matching what the server just did.
// Says so out loud: a value disappearing with no explanation reads as a bug.
function refilterCategoriesForType() {
    if (!currentEmail) return;
    const typeId = currentEmail.ticket_type_id;
    let cleared = false;

    [['categorySelect', 'category_id'], ['closureCategorySelect', 'closure_category_id']].forEach(([elId, field]) => {
        const sel = document.getElementById(elId);
        if (!sel) return;
        const currentId = currentEmail[field] ? Number(currentEmail[field]) : null;
        const stillOffered = currentId === null
            || categoriesForType(typeId, currentEmail).some(c => c.id === currentId);
        if (!stillOffered) {
            currentEmail[field] = null;
            cleared = true;
        }
        sel.innerHTML = '<option value=""></option>' + categoryOptionsFor(typeId, currentEmail[field], currentEmail);
    });

    if (cleared) {
        showToast(t('tickets.reading_pane.category_cleared'), 'info');
    }
}

// Assign the "reported as" category.
async function assignCategory() {
    await assignClassificationField('categorySelect', 'category_id', 'Category');
}

// Assign the "turned out to be" category — the same tree, asked again at close.
async function assignClosureCategory() {
    await assignClassificationField('closureCategorySelect', 'closure_category_id', 'Category at Close');
}

// Assign the resolution code — how it ended, not what it was about.
async function assignResolutionCode() {
    await assignClassificationField('resolutionCodeSelect', 'resolution_code_id', 'Resolution Code');
}

// The three share one path: read the select, send just that field, audit the
// change with the readable label rather than the id.
async function assignClassificationField(selectId, field, auditLabel) {
    const sel = document.getElementById(selectId);
    if (!sel || !currentEmail) return;
    const newId = sel.value || null;

    /**
     * Returns the readable label for an id of this field - the resolution code name, or the category's full path - for the audit line.
     */
    const labelFor = id => {
        if (!id) return '';
        if (field === 'resolution_code_id') {
            const c = listForTicket(ticketCodesByCompany, ticketResolutionCodes, currentEmail).find(x => x.id === Number(id));
            return c ? c.name : '';
        }
        const c = listForTicket(ticketCategoriesByCompany, ticketCategories, currentEmail).find(x => x.id === Number(id));
        // The full path, not the leaf: "Printer" alone is ambiguous once two
        // roots both have one, and an audit line has to stand on its own.
        return c ? c.path_label : '';
    };
    const oldValue = labelFor(currentEmail[field]);
    const newValue = labelFor(newId);

    try {
        const response = await fetch(API_BASE + 'assign_ticket.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ ticket_id: currentEmail.ticket_id, [field]: newId })
        });
        const data = await response.json();
        if (data.success) {
            await logAudit(currentEmail.ticket_id, auditLabel, oldValue, newValue);
            currentEmail[field] = newId;
        } else {
            showToast(data.error || window.t('tickets.inbox_ui.failed'), 'error');
            // Put the picker back to what the ticket actually holds, rather than
            // leaving the screen showing a value the save refused.
            sel.value = currentEmail[field] || '';
        }
    } catch (error) {
        console.error('Error:', error);
        showToast(window.t('tickets.inbox_ui.failed'), 'error');
        sel.value = currentEmail[field] || '';
    }
}

// Assign status
async function assignStatus() {
    const select = document.getElementById('statusSelect');
    const status = select.value;
    const oldValue = currentEmail.status;

    // #83: closing a ticket that still has unfinished tasks WARNS, it never
    // blocks — the same line collision detection draws. The analyst may well
    // know the remaining task is somebody else's problem now.
    //
    // No request: the strip has already loaded this ticket's tasks. If that
    // fetch failed, tasksForTicket is empty and this simply says nothing, which
    // is the right way round — a warning that cannot be shown must not become a
    // block that cannot be cleared.
    const closing = ticketStatuses.some(s => s.name === status && s.is_closed);

    // Answered once per page load, not once per close: an operator does not
    // edit the email template between two closes, and asking again on every
    // Mandatory fields (Tickets → Settings → Mandatory fields).
    if (closing && currentEmail && currentEmail.ticket_id
            && !(await confirmCloseWithMandatoryFields([currentEmail.ticket_id]))) {
        select.value = oldValue;   // or the dropdown shows a status never applied
        return;
    }

    // Checklists, part one: closing a ticket with NO checklist attached at all.
    // Off by default — an install that has not asked for this never sees it.
    //
    // ⚠️ This is the browser being helpful, not the rule. The rule is in
    // ChecklistsService::assertClosureAllowed(), which the save goes through
    // whatever happens here; skipping this dialogue cannot get a close past it.
    if (closing && typeof getTicketChecklistEmptyClosureMode === "function") {
        const emptyMode = getTicketChecklistEmptyClosureMode();
        const attached  = (typeof getAttachedChecklistsCount === "function")
            ? getAttachedChecklistsCount() : 0;

        if (attached === 0 && emptyMode !== 'off') {
            const ticketId = currentEmail ? (currentEmail.ticket_id || currentEmail.id) : null;
            /** Opens the attach-checklist modal for the ticket, when the Checklists script is loaded. */
            const openAttach = () => {
                if (typeof openAttachChecklistModal === "function" && ticketId) {
                    openAttachChecklistModal(ticketId);
                }
            };

            if (emptyMode === 'block') {
                // Both buttons mean something: the close is refused either way,
                // and OK is a shortcut to the thing that would unblock it.
                const attachNow = await showConfirm({
                    title: t('tickets.checklists.no_checklist_blocked_title'),
                    message: t('tickets.checklists.no_checklist_blocked_msg'),
                    okLabel: t('tickets.checklists.attach_checklist'), okClass: 'primary'
                });
                select.value = oldValue;   // or the dropdown shows a status never applied
                if (attachNow) openAttach();
                return;
            }

            const closeAnyway = await showConfirm({
                title: t('tickets.checklists.no_checklist_warn_title'),
                message: t('tickets.checklists.no_checklist_warn_msg'),
                okLabel: t('tickets.checklists.close_without_checklist'), okClass: 'danger'
            });
            if (!closeAnyway) {
                select.value = oldValue;   // or the dropdown shows a status never applied
                openAttach();
                return;
            }
        }
    }

    // Checklists, part two: outstanding mandatory steps.
    //
    // A Standard checklist WARNS and is recorded — the same line the tasks check
    // above draws, and for the same reason. As originally contributed this was a
    // hard block with an alert(), which trapped any ticket whose remaining step
    // had become impossible, and which the API ignored entirely.
    //
    // A Critical checklist does block, because some procedures really are the
    // sort where skipping a step is a compliance breach rather than a nuisance.
    // Which one applies is decided per template by whoever wrote the procedure,
    // and resolved server-side into effective_closure_mode — the browser is told
    // the answer, it does not work it out, or it would be a second copy of the
    // rule free to disagree with the one that counts.
    if (closing && typeof getIncompleteMandatorySteps === "function") {
        const pendingMandatory = getIncompleteMandatorySteps();
        if (pendingMandatory.length > 0) {
            /** Opens the ticket's checklist modal, when the Checklists script is loaded. */
            const openChecklist = () => {
                if (typeof openChecklistModal === "function") {
                    openChecklistModal(currentEmail ? currentEmail.ticket_id : null);
                }
            };
            /**
             * Formats outstanding mandatory steps as text, grouped under the name of their checklist, for the confirm dialogue.
             */
            const listOf = (steps) => {
                const grouped = {};
                steps.forEach(m => {
                    const cName = m.checklist || t('tickets.checklists.default_name');
                    (grouped[cName] = grouped[cName] || []).push(m.step);
                });
                return Object.entries(grouped)
                    .map(([cName, s]) => cName + "\n" + s.map(x => "    • " + x).join("\n"))
                    .join("\n\n");
            };

            const blocking = pendingMandatory.filter(m => m.closure_mode === 'block');
            if (blocking.length > 0) {
                // Refused either way; OK is a shortcut to the steps that would
                // clear it, so both buttons do something distinct.
                const viewNow = await showConfirm({
                    title: t('tickets.checklists.blocked_title'),
                    message: t('tickets.checklists.blocked_message') + "\n\n" + listOf(blocking),
                    okLabel: t('tickets.checklists.view_checklist'), okClass: 'primary'
                });
                select.value = oldValue;   // or the dropdown shows a status never applied
                if (viewNow) openChecklist();
                return;
            }

            const stepList = listOf(pendingMandatory);

            const ok = await showConfirm({
                title: t('tickets.checklists.close_with_mandatory_title'),
                message: t('tickets.checklists.close_with_mandatory', { count: pendingMandatory.length })
                         + "\n\n" + stepList,
                okLabel: t('tickets.checklists.close_anyway'), okClass: 'danger'
            });
            if (!ok) {
                select.value = oldValue;   // or the dropdown shows a status never applied
                openChecklist();
                return;
            }
        }
    }

    // GH #272 follow-up: required forms with no submission. The server refuses "block" and
    // records "warn" (Checklists::assertClosureAllowed) - but "warn" closed without a word,
    // though the help says it asks. So ask here, as the checklist check above does.
    if (closing && currentEmail && typeof getOutstandingTicketForms === "function") {
        const missing = getOutstandingTicketForms(currentEmail.ticket_id);
        if (missing.length > 0) {
            const tf = (k) => t('tickets.forms.' + k);
            const blocking = missing.filter(f => f.mode === 'block');
            const listOf = (fs) => fs.map(f => "    • " + f.title).join("\n");
            if (blocking.length > 0) {
                const viewNow = await showConfirm({
                    title: tf('close_block_title'),
                    message: tf('close_block_message') + "\n\n" + listOf(blocking),
                    okLabel: tf('view'), okClass: 'primary'
                });
                select.value = oldValue;   // or the dropdown shows a status never applied
                if (viewNow && typeof openTicketFormsPanel === "function") openTicketFormsPanel();
                return;
            }
            const ok = await showConfirm({
                title: tf('close_warn_title'),
                message: tf('close_warn_message') + "\n\n" + listOf(missing) + "\n\n" + tf('close_warn_recorded'),
                okLabel: tf('close_anyway'), okClass: 'danger'
            });
            if (!ok) {
                select.value = oldValue;
                return;
            }
        }
    }

    const openTasks = (tasksForTicket || []).filter(tk => !tk.status_is_closed).length;
    if (closing && openTasks > 0) {
        const ok = await showConfirm({
            title: 'Confirm',
            message: t('tickets.tasks.close_with_open', { count: openTasks }),
            okLabel: 'OK', okClass: 'primary'
        });
        if (!ok) {
            select.value = oldValue;   // or the dropdown shows a status never applied
            return;
        }
    }

    // A one-off note for the closing email (#142). Offered ONLY when an active
    // "Ticket closed" template actually contains [ticket_closed_message] — see
    // api/tickets/get_close_message_config.php for why. Without that check
    // every install would gain a click on every close, and anything typed
    // against a template lacking the code would be silently discarded.
    let closedMessage = '';
    if (closing && await closeMessageEnabled()) {
        let cancelled = false;
        await showConfirm({
            title: t('tickets.close_message.title'),
            message: t('tickets.close_message.intro'),
            okLabel: t('tickets.close_message.ok'),
            textarea: { placeholder: t('tickets.close_message.placeholder'),
                        label: t('tickets.close_message.title') },
            onConfirm: state => { closedMessage = state.text; },
            onCancel:  () => { cancelled = true; }
        });
        if (cancelled) {
            select.value = oldValue;   // or the dropdown shows a status never applied
            return;
        }
    }

    try {
        const response = await fetch(API_BASE + 'assign_ticket.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                ticket_id: currentEmail.ticket_id,
                status: status,
                closed_message: closedMessage
            })
        });
        const data = await response.json();

        if (data.success) {
            await logAudit(currentEmail.ticket_id, 'Status', oldValue, status);
            currentEmail.status = status;
            updatePropertiesSummary();
            loadFolderCounts();
            loadEmails();
        } else {
            showToast('Error assigning status: ' + data.error, 'error');
            // A refused close must not leave the dropdown showing a status the
            // ticket does not have.
            select.value = oldValue;
        }
    } catch (error) {
        console.error('Error:', error);
        showToast(window.t('tickets.inbox_ui.failed_to_assign_status'), 'error');
        select.value = oldValue;
    }
}

// ---------------------------------------------------------------------------
// Mandatory fields at closure - the ONE question every way of closing asks.
// ---------------------------------------------------------------------------
// The status dropdown, the right-click menu, a drag onto a closed status and the
// bulk actions all close tickets, and all of them call this first. It began
// wired to the dropdown alone, so a right-click close went through with no
// warning at all.
//
// Asked of the server rather than worked out here: the rule, each company's
// switches and which fields exist all live there, and the server enforces it
// again on the close itself. So if the question cannot be answered, say nothing
// and let the close go to the server - a check that cannot run must not become
// a refusal that cannot be cleared.

/** Is this status name one that closes a ticket? */
function isClosedStatusName(name) {
    return !!name && (ticketStatuses || []).some(s => s.name === name && s.is_closed);
}

/* --- The Close button (GH #596) -------------------------------------------
 * Tickets -> Settings -> General names the status it sets (window.TICKET_CLOSE_BUTTON,
 * from includes/ticket_close_button.php); no setting = no button. One click sets that
 * status through assignStatus() - the dropdown's own path - so every close rule
 * (mandatory fields, checklists, unfinished tasks) applies unchanged. What it adds:
 * the mandatory fields still empty are asked for first, in one window. Each is a copy
 * of its control in the properties panel and is saved through that control's own
 * save function, so a field filled in here is saved, audited and announced exactly
 * as one changed in the panel.
 */

/** Mandatory field key -> [properties panel control id, its save function]. */
const QUICK_CLOSE_CONTROLS = {
    priority:         ['prioritySelect',        () => assignPriority()],
    ticket_type:      ['ticketTypeSelect',      () => assignTicketType()],
    department:       ['departmentSelect',      () => assignDepartment()],
    category:         ['categorySelect',        () => assignCategory()],
    closure_category: ['closureCategorySelect', () => assignClosureCategory()],
    resolution_code:  ['resolutionCodeSelect',  () => assignResolutionCode()],
    team:             ['teamSelect',            () => assignTeam()],
    owner:            ['ownerSelect',           () => assignOwner()],
    origin:           ['originSelect',          () => assignOrigin()],
    first_time_fix:   ['firstTimeFixSelect',    () => assignFirstTimeFix()],
    it_training:      ['itTrainingSelect',      () => assignItTraining()],
};
let quickCloseItems = [];

/** The toolbar button, or '' when the setting is off or the ticket already has that status. */
function buildQuickCloseButton(email) {
    const cb = window.TICKET_CLOSE_BUTTON;
    if (!cb || !email || !email.ticket_id || email.status === cb.name) return '';
    const label = cb.is_closed ? t('tickets.actions.close') : cb.name;
    return `<button class="action-btn" id="btnQuickClose" onclick="openQuickClose()" title="${escapeHtml(tf('tickets.actions.close_tip', 'Set the status to {status}', { status: cb.name }))}">
                <span class="action-btn-icon">✔️</span>
                <span>${escapeHtml(label)}</span>
            </button>`;
}

/** The panel control a mandatory field is filled in with, and how it is saved; null when it has none here. */
function quickCloseSource(key) {
    if (key.startsWith('cf:')) {
        const el = document.querySelector('#ticketCustomFields [data-tf-key="' + CSS.escape(key.slice(3)) + '"]');
        return el ? { el, save: () => saveTicketCustomField(el) } : null;
    }
    const m = QUICK_CLOSE_CONTROLS[key];
    const el = m ? document.getElementById(m[0]) : null;
    return el ? { el, save: m[1] } : null;
}

async function openQuickClose() {
    const cb = window.TICKET_CLOSE_BUTTON;
    const tid = currentEmail && currentEmail.ticket_id;
    if (!cb || !tid) return;
    // Only a closed status has mandatory fields; an open one (Resolved) just applies.
    let missing = [];
    if (cb.is_closed) {
        const found = await mandatoryFieldsCheck([tid]);
        missing = found && found[0] ? found[0].missing : [];
    }
    if (!missing.length) return applyQuickCloseStatus();

    const ref = currentEmail.ticket_number || '';
    document.getElementById('quickCloseTitle').textContent = tf('tickets.actions.close_title', 'Close ticket {ref}', { ref });
    document.getElementById('quickCloseIntro').textContent = tf('tickets.actions.close_intro', 'These fields must be filled in before the ticket is set to {status}.', { status: cb.name });
    document.getElementById('quickCloseGo').textContent = cb.is_closed ? t('tickets.actions.close') : cb.name;
    const box = document.getElementById('quickCloseFields');
    box.innerHTML = '';
    quickCloseItems = [];
    missing.forEach((m, i) => {
        const row = document.createElement('div');
        row.className = 'form-group';
        const label = document.createElement('label');
        label.className = 'form-label';
        label.textContent = m.label;
        row.appendChild(label);
        const src = quickCloseSource(m.key);
        if (src && /^(SELECT|INPUT|TEXTAREA)$/.test(src.el.tagName)) {
            // A copy, not the control itself: the panel keeps its own, and nothing is
            // saved until Close is pressed.
            const copy = src.el.cloneNode(true);
            copy.removeAttribute('id');
            copy.removeAttribute('onchange');
            copy.removeAttribute('style');
            copy.className = src.el.tagName === 'SELECT' ? 'form-select' : 'form-input';
            copy.id = 'quickCloseField' + i;
            label.htmlFor = copy.id;
            copy.value = src.el.value;
            row.appendChild(copy);
            quickCloseItems.push({ label: m.label, copy, src });
        } else {
            // Requester, scheduled work: not a single box - filled in on the ticket.
            const note = document.createElement('div');
            note.className = 'qc-note';
            note.textContent = tf('tickets.actions.close_on_ticket', 'Fill this in on the ticket');
            row.appendChild(note);
        }
        box.appendChild(row);
    });
    document.getElementById('quickCloseModal').classList.add('active');
    const first = quickCloseItems[0];
    if (first) setTimeout(() => first.copy.focus(), 50);
}

function closeQuickClose() {
    document.getElementById('quickCloseModal').classList.remove('active');
    quickCloseItems = [];
}

/** Saves each field through its panel control, then sets the status. */
async function submitQuickClose() {
    const empty = quickCloseItems.find(it => String(it.copy.value || '').trim() === '');
    if (empty) {
        showToast(tf('tickets.actions.close_still_missing', 'Fill in {name} first.', { name: empty.label }), 'error');
        empty.copy.focus();
        return;
    }
    const btn = document.getElementById('quickCloseGo');
    btn.disabled = true;
    try {
        for (const it of quickCloseItems) {
            if (it.src.el.value === it.copy.value) continue;
            it.src.el.value = it.copy.value;
            await it.src.save();
        }
        closeQuickClose();
        await applyQuickCloseStatus();
    } finally {
        btn.disabled = false;
    }
}

/** Sets the Close button's status through the status dropdown's own path. */
async function applyQuickCloseStatus() {
    const cb = window.TICKET_CLOSE_BUTTON;
    const sel = document.getElementById('statusSelect');
    if (!cb || !sel) return;
    if (![...sel.options].some(o => o.value === cb.name)) {
        showToast(tf('tickets.actions.close_unavailable', 'The status {status} cannot be set on this ticket.', { status: cb.name }), 'error');
        return;
    }
    sel.value = cb.name;
    await assignStatus();
    // A refused or cancelled close leaves the old status; the button stays for another try.
    const btn = document.getElementById('btnQuickClose');
    if (btn && currentEmail && currentEmail.status === cb.name) btn.remove();
}

/**
 * Tickets that would close with mandatory fields empty, or null when the
 * question could not be answered. Asked in chunks for a large selection.
 */
async function mandatoryFieldsCheck(ticketIds) {
    const found = [];
    try {
        for (let i = 0; i < ticketIds.length; i += 100) {
            const chunk = ticketIds.slice(i, i + 100);
            const q = chunk.length === 1
                ? 'ticket_id=' + encodeURIComponent(chunk[0])
                : 'ticket_ids=' + chunk.map(encodeURIComponent).join(',');
            const r = await fetch(API_BASE + 'get_mandatory_fields_check.php?' + q);
            const d = await r.json();
            if (!d || !d.success) return null;
            (d.tickets || []).forEach(tk => { if (tk.missing && tk.missing.length) found.push(tk); });
        }
    } catch (e) {
        return null;
    }
    return found;
}

/**
 * Ask, then say. Resolves true when the close may go ahead: nothing is missing,
 * the analyst chose to close anyway, or the question could not be answered.
 * Resolves false when nothing should be sent.
 *
 * With several tickets and some of them refused, the analyst may still close the
 * rest: the server refuses the others and the bulk result names them.
 */
async function confirmCloseWithMandatoryFields(ticketIds) {
    const ids = (ticketIds || []).filter(Boolean);
    if (!ids.length) return true;
    const found = await mandatoryFieldsCheck(ids);
    if (!found || !found.length) return true;

    /** Returns a ticket's missing mandatory fields as a comma-separated list of labels. */
    const fieldsOf = tk => tk.missing.map(m => m.label).join(', ');
    const blocked  = found.filter(tk => tk.mode === 'block');
    const warned   = found.filter(tk => tk.mode !== 'block');

    // One ticket: the fields on their own lines.
    if (ids.length === 1) {
        const tk = found[0];
        const fieldList = tk.missing.map(m => '    • ' + m.label).join('\n');
        if (tk.mode === 'block') {
            await showConfirm({
                title: t('tickets.mandatory_close.block_title'),
                message: t('tickets.mandatory_close.block_message') + '\n\n' + fieldList,
                okLabel: t('tickets.mandatory_close.block_ok'), okClass: 'primary'
            });
            window.TicketWorkspace?.revealMissing(tk.ticket_id, tk.missing);
            return false;
        }
        const after = [];
        if (tk.record) after.push(t('tickets.mandatory_close.warn_recorded'));
        if (tk.mode === 'notify') after.push(t('tickets.mandatory_close.warn_notified'));
        return await showConfirm({
            title: t('tickets.mandatory_close.warn_title'),
            message: t('tickets.mandatory_close.warn_message') + '\n\n' + fieldList
                     + (after.length ? '\n\n' + after.join(' ') : ''),
            okLabel: t('tickets.mandatory_close.close_anyway'), okClass: 'danger'
        });
    }

    // Several: one line per ticket, capped so a big selection stays readable.
    const lines = list => {
        const shown = list.slice(0, 10).map(tk => '    • ' + (tk.ticket_number || ('#' + tk.ticket_id)) + ': ' + fieldsOf(tk));
        if (list.length > 10) shown.push('    ' + t('tickets.mandatory_close.and_more', { count: list.length - 10 }));
        return shown.join('\n');
    };
    let message = '';
    if (blocked.length) message += t('tickets.mandatory_close.multi_block_message') + '\n\n' + lines(blocked);
    if (warned.length)  message += (message ? '\n\n' : '') + t('tickets.mandatory_close.multi_warn_message') + '\n\n' + lines(warned);

    // Every selected ticket refused: there is nothing to close.
    if (blocked.length === ids.length) {
        await showConfirm({
            title: t('tickets.mandatory_close.block_title'),
            message: message,
            okLabel: t('tickets.mandatory_close.block_ok'), okClass: 'primary'
        });
        return false;
    }
    return await showConfirm({
        title: blocked.length ? t('tickets.mandatory_close.block_title') : t('tickets.mandatory_close.warn_title'),
        message: message,
        okLabel: blocked.length ? t('tickets.mandatory_close.close_rest') : t('tickets.mandatory_close.close_anyway'),
        okClass: 'danger'
    });
}

// Assign priority. Sends priority_id (or null for the "no priority" blank
// option) to assign_ticket.php; the SLA engine recomputes lazily on next
// read, so we don't need a separate recompute call here.
async function assignPriority() {
    const priorityId = document.getElementById('prioritySelect').value;
    const newPriority = prioritiesForTicket(currentEmail).find(p => p.id == priorityId);
    const oldLabel = currentEmail.priority || '';
    const newLabel = newPriority ? newPriority.name : '';

    try {
        const response = await fetch(API_BASE + 'assign_ticket.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                ticket_id: currentEmail.ticket_id,
                priority_id: priorityId === '' ? null : priorityId,
            })
        });
        const data = await response.json();

        if (data.success) {
            await logAudit(currentEmail.ticket_id, 'Priority', oldLabel, newLabel);
            currentEmail.priority_id = priorityId === '' ? null : Number(priorityId);
            currentEmail.priority    = newLabel;
            updatePropertiesSummary();
            loadEmails();
        } else {
            showToast('Error assigning priority: ' + data.error, 'error');
        }
    } catch (error) {
        console.error('Error:', error);
        showToast(window.t('tickets.inbox_ui.failed_to_assign_priority'), 'error');
    }
}

// Normal / Confidential (discussion #62). Confidential keeps a ticket from the
// requester's managers; the service desk is unaffected. Lowering it back to
// Normal is only ever done here, by a person - nothing automatic does.
function confidentialIcon() {
    return `<span class="row-confidential-icon" title="${escapeHtml(t('tickets.reading_pane.sensitivity_confidential'))}"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg></span>`;
}

/**
 * Saves the ticket's sensitivity (Normal or Confidential) from the reading pane, audits the change and refreshes the list.
 *
 * Puts the picker back to the old value if the save fails.
 */
async function assignSensitivity() {
    const select = document.getElementById('sensitivitySelect');
    const value  = select.value;
    /** Returns the translated label for a sensitivity value, for the audit line. */
    const label  = v => t(v === 'confidential' ? 'tickets.reading_pane.sensitivity_confidential' : 'tickets.reading_pane.sensitivity_normal');
    const old    = currentEmail.sensitivity === 'confidential' ? 'confidential' : 'normal';
    // GH #432: a confidential ticket has no participants - say so before they are removed.
    const copied = (window.currentTicketParticipants || []).length;
    if (value === 'confidential' && old !== 'confidential' && copied > 0) {
        const ok = await showConfirm({
            title: t('tickets.participants.confirm_confidential_title'),
            message: t('tickets.participants.confirm_confidential', { n: copied }),
            okLabel: t('tickets.reading_pane.sensitivity_confidential'),
        });
        if (!ok) { select.value = old; return; }
    }
    try {
        const response = await fetch(API_BASE + 'assign_ticket.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ ticket_id: currentEmail.ticket_id, sensitivity: value })
        });
        const data = await response.json();
        if (data.success) {
            await logAudit(currentEmail.ticket_id, 'Sensitivity', label(old), label(value));
            currentEmail.sensitivity = value;
            select.classList.toggle('is-confidential', value === 'confidential');
            updatePropertiesSummary();
            if (typeof loadTicketParticipants === 'function') loadTicketParticipants(currentEmail.ticket_id);   // GH #432
            loadEmails();
        } else {
            select.value = old;
            showToast(t('tickets.reading_pane.sensitivity_failed') + ': ' + data.error, 'error');
        }
    } catch (error) {
        console.error('Error:', error);
        select.value = old;
        showToast(t('tickets.reading_pane.sensitivity_failed'), 'error');
    }
}

// Assign origin
async function assignOrigin() {
    const originId = document.getElementById('originSelect').value;
    const oldValue = getDisplayName('origin', currentEmail.origin_id);
    const newValue = getDisplayName('origin', originId);

    try {
        const response = await fetch(API_BASE + 'assign_ticket.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                ticket_id: currentEmail.ticket_id,
                origin_id: originId || null
            })
        });
        const data = await response.json();

        if (data.success) {
            await logAudit(currentEmail.ticket_id, 'Origin', oldValue, newValue);
            currentEmail.origin_id = originId || null;
        } else {
            showToast('Error assigning origin: ' + data.error, 'error');
        }
    } catch (error) {
        console.error('Error:', error);
        showToast(window.t('tickets.inbox_ui.failed_to_assign_origin'), 'error');
    }
}

/**
 * GH #311: fill the Location dropdown with the ticket's company's locations and
 * the shared ones. The current one stays selectable even if the list no longer
 * offers it (LocationPicker), so opening a ticket never changes it.
 */
function loadTicketLocationOptions(email) {
    const select = document.getElementById('locationSelect');
    if (!select || !window.LocationPicker) return;
    LocationPicker.fill(select, email.tenant_id ? Number(email.tenant_id) : null, email.location_id, email.location_path, '../');
}

/** GH #311: save the ticket's location, then record it in the history as the other properties are. */
async function assignLocation() {
    const select = document.getElementById('locationSelect');
    if (!select || !currentEmail) return;
    const locationId = select.value;
    const oldValue = currentEmail.location_path || null;
    const newValue = locationId ? (select.options[select.selectedIndex]?.text || null) : null;
    try {
        const response = await fetch(API_BASE + 'assign_ticket.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ ticket_id: currentEmail.ticket_id, location_id: locationId || null })
        });
        const data = await response.json();
        if (data.success) {
            await logAudit(currentEmail.ticket_id, 'Location', oldValue, newValue);
            currentEmail.location_id = locationId ? Number(locationId) : null;
            currentEmail.location_path = newValue;
        } else {
            select.value = currentEmail.location_id || '';
            showToast(t('tickets.reading_pane.location_failed', { error: data.error || '' }), 'error');
        }
    } catch (error) {
        console.error('Error:', error);
        select.value = currentEmail.location_id || '';
        showToast(t('tickets.reading_pane.location_failed', { error: '' }), 'error');
    }
}

// Assign first time fix
async function assignFirstTimeFix() {
    const value = document.getElementById('firstTimeFixSelect').value;
    const oldValue = currentEmail.first_time_fix === null ? null : (currentEmail.first_time_fix ? 'Yes' : 'No');
    const newValue = value === '' ? null : (value === '1' ? 'Yes' : 'No');

    try {
        const response = await fetch(API_BASE + 'assign_ticket.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                ticket_id: currentEmail.ticket_id,
                first_time_fix: value === '' ? null : (value === '1' ? 1 : 0)
            })
        });
        const data = await response.json();

        if (data.success) {
            await logAudit(currentEmail.ticket_id, 'First Time Fix', oldValue, newValue);
            currentEmail.first_time_fix = value === '' ? null : (value === '1');
        } else {
            showToast('Error assigning first time fix: ' + data.error, 'error');
        }
    } catch (error) {
        console.error('Error:', error);
        showToast(window.t('tickets.inbox_ui.failed_to_assign_first_time_fix'), 'error');
    }
}

// Assign IT training provided
async function assignItTraining() {
    const value = document.getElementById('itTrainingSelect').value;
    const oldValue = currentEmail.it_training_provided === null ? null : (currentEmail.it_training_provided ? 'Yes' : 'No');
    const newValue = value === '' ? null : (value === '1' ? 'Yes' : 'No');

    try {
        const response = await fetch(API_BASE + 'assign_ticket.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                ticket_id: currentEmail.ticket_id,
                it_training_provided: value === '' ? null : (value === '1' ? 1 : 0)
            })
        });
        const data = await response.json();

        if (data.success) {
            await logAudit(currentEmail.ticket_id, 'IT Training', oldValue, newValue);
            currentEmail.it_training_provided = value === '' ? null : (value === '1');
        } else {
            showToast('Error assigning IT training: ' + data.error, 'error');
        }
    } catch (error) {
        console.error('Error:', error);
        showToast(window.t('tickets.inbox_ui.failed_to_assign_it_training'), 'error');
    }
}

// Assign owner (analyst)
async function assignOwner() {
    const ownerId = document.getElementById('ownerSelect').value;
    const oldValue = getDisplayName('owner', currentEmail.owner_id);
    const newValue = getDisplayName('owner', ownerId);

    try {
        const response = await fetch(API_BASE + 'update_ticket_owner.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                ticket_id: currentEmail.ticket_id,
                owner_id: ownerId || null
            })
        });
        const data = await response.json();

        if (data.success) {
            await logAudit(currentEmail.ticket_id, 'Owner', oldValue, newValue);
            currentEmail.owner_id = ownerId || null;
            updatePropertiesSummary();
        } else {
            showToast('Error assigning owner: ' + data.error, 'error');
        }
    } catch (error) {
        console.error('Error:', error);
        showToast(window.t('tickets.inbox_ui.failed_to_assign_owner'), 'error');
    }
}

// Delete ticket
async function requestCsatSurvey() {
    if (!currentEmail || !currentEmail.ticket_id) {
        showToast(window.t('tickets.inbox_ui.no_ticket_selected'), 'error');
        return;
    }
    if (!(await showConfirm({ title: 'Confirm', message: 'Send a satisfaction survey email to the requester?', okLabel: 'OK', okClass: 'primary' }))) return;
    try {
        const res = await fetch(`${API_BASE}request_csat.php`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ ticket_id: currentEmail.ticket_id })
        });
        const data = await res.json();
        if (data.success) {
            showToast(window.t('tickets.inbox_ui.survey_email_sent'), 'error');
        } else {
            showToast('Could not send survey: ' + (data.error || 'unknown error'), 'error');
        }
    } catch (err) {
        showToast('Failed: ' + err.message, 'error');
    }
}

/**
 * Asks, then moves the open ticket to the trash, clears the reading pane and refreshes the folder counts and list.
 */
async function deleteTicket() {
    if (!currentEmail || !currentEmail.ticket_id) {
        showToast(window.t('tickets.inbox_ui.no_ticket_selected'), 'error');
        return;
    }

    if (!(await showConfirm({ title: 'Move to trash', message: 'Move this ticket to the trash? You can restore it from the Trash folder.', okLabel: 'Move to trash', okClass: 'danger' }))) return;

    try {
        const response = await fetch(API_BASE + 'delete_ticket.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                ticket_id: currentEmail.ticket_id
            })
        });
        const data = await response.json();

        if (data.success) {
            // Clear current selection
            currentEmail = null;
            selectedEmailId = null;

            // Clear reading pane
            document.getElementById('readingPane').innerHTML = '<div class="reading-pane-empty">Select an email to read</div>';

            showToast(window.t('tickets.inbox_ui.moved_to_trash'), 'success');
            // Refresh folder counts and email list
            loadFolderCounts();
            loadEmails();
        } else {
            showToast('Error moving ticket to trash: ' + data.error, 'error');
        }
    } catch (error) {
        console.error('Error:', error);
        showToast(window.t('tickets.inbox_ui.failed_to_delete_ticket'), 'error');
    }
}

// Restore a ticket from the Trash folder.
async function restoreTicketFromTrash(ticketId) {
    try {
        const res = await fetch(API_BASE + 'restore_ticket.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ ticket_id: ticketId })
        });
        const data = await res.json();
        if (data.success) {
            showToast(window.t('tickets.inbox_ui.ticket_restored'), 'success');
            clearReadingPaneIfTicket(ticketId);
            loadFolderCounts();
            loadEmails();
        } else {
            showToast('Restore failed: ' + data.error, 'error');
        }
    } catch (e) { showToast(window.t('tickets.inbox_ui.restore_failed'), 'error'); }
}

// Clear the reading pane if it's showing the given ticket (it just left the trash).
function clearReadingPaneIfTicket(ticketId) {
    if (currentEmail && currentEmail.ticket_id == ticketId) {
        window.TicketWorkspace?.dispose();
        currentEmail = null;
        selectedEmailId = null;
        document.getElementById('readingPane').innerHTML = '<div class="reading-pane-empty">Select an email to read</div>';
        stopPresence();   // nothing is open, so stop announcing (#934)
    }
}

// Permanently delete a ticket from the Trash folder (irreversible).
async function permanentlyDeleteFromTrash(ticketId, ticketNumber) {
    if (!(await showConfirm({
        title: 'Delete permanently',
        message: `Permanently delete ticket ${ticketNumber || ''} and all its emails, attachments and notes? This cannot be undone.`,
        okLabel: 'Delete permanently', okClass: 'danger'
    }))) return;
    try {
        const res = await fetch(API_BASE + 'permanently_delete_ticket.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ ticket_id: ticketId })
        });
        const data = await res.json();
        if (data.success) {
            showToast(window.t('tickets.inbox_ui.ticket_permanently_deleted'), 'success');
            clearReadingPaneIfTicket(ticketId);
            loadFolderCounts();
            loadEmails();
        } else {
            showToast('Delete failed: ' + data.error, 'error');
        }
    } catch (e) { showToast(window.t('tickets.inbox_ui.delete_failed'), 'error'); }
}

// Who made a history entry. The endpoint says WHICH case it is (analyst /
// system / former) rather than leaving a blank name to be guessed at; this
// turns that into the words, which is where the translations live.
//
// It used to read `entry.analyst_name || 'Unknown'`. "Unknown" says *we do not
// know* when the truth is *we did not look* — and it hid the two cases worth
// telling apart: an entry written by a workflow (GH #120) and one written by
// somebody who has since left. Same three-way split, and the same two locale
// keys, that the notes list already uses.
function auditAuthor(entry) {
    if (entry.analyst_name) return entry.analyst_name;
    return entry.author_kind === 'system'
        ? t('tickets.note_author.system')
        : t('tickets.note_author.former');
}

// Show audit history modal
async function showAuditHistory(inline = false) {
    if (!currentEmail || !currentEmail.ticket_id) {
        showToast(t('tickets.audit.no_ticket'), 'error');
        return;
    }

    const ticketId = currentEmail.ticket_id;
    const isCurrent = ticketReadGuard(ticketId);
    try {
        const response = await fetch(`${API_BASE}get_ticket_audit.php?ticket_id=${ticketId}`);
        const data = await response.json();
        if (!isCurrent()) return;

        if (data.success) {
            // GH #430: the shared timeline - filter by kind, notes and time read in.
            const entries = data.audit.map(e => ({
                at: e.created_datetime, who: auditAuthor(e), text: ticketAuditText(e),
                category: e.category || 'classification', categoryLabel: t('tickets.audit.cat_' + (e.category || 'classification')),
                note: (e.detail && e.detail.as_now) ? t('common.history.as_now') : '',
            }));
            if (inline) {
                HistoryTimeline.render(document.getElementById('twAuditBody'), { entries });
                window.TicketWorkspace?.setSectionState(ticketId, 'history', 'ready');
                return;
            }
            HistoryTimeline.open({ title: t('tickets.audit.title', { number: currentEmail.ticket_number }), entries });
        } else {
            if (inline) window.TicketWorkspace?.setSectionState(ticketId, 'history', 'error');
            showToast(t('tickets.audit.load_error', { message: data.error || '' }), 'error');
        }
    } catch (error) {
        if (!isCurrent()) return;
        if (inline) window.TicketWorkspace?.setSectionState(ticketId, 'history', 'error');
        console.error('Error:', error);
        showToast(t('tickets.audit.load_failed'), 'error');
    }
}

/** "1 h 30 m" from minutes (GH #430). */
function auditMinutes(m) {
    m = Number(m) || 0;
    const h = Math.floor(m / 60), r = m % 60;
    return h ? (r ? t('tickets.audit.hm', { h, m: r }) : t('tickets.audit.h', { h })) : t('tickets.audit.m', { m: r });
}

/** One audit line in words. The stored English field names are the keys (GH #430). */
function ticketAuditText(e) {
    const d = e.detail || {};
    const date = s => s ? (window.fmtDate ? window.fmtDate(s) : s) : '-';
    switch (e.field_name) {
        case 'Time logged':  return t('tickets.audit.time_logged', { time: auditMinutes(d.minutes), date: date(d.work_date) });
        case 'Time removed': return t('tickets.audit.time_removed', { time: auditMinutes(d.minutes), date: date(d.work_date) });
        case 'Time changed':
            if (d.only_note) return t('tickets.audit.time_note_changed', { date: date(d.work_date) });
            return t('tickets.audit.time_changed', { from: auditMinutes(d.from_minutes) + ', ' + date(d.from_work_date),
                                                     to: auditMinutes(d.minutes) + ', ' + date(d.work_date) })
                   + (d.note_changed ? ' ' + t('tickets.audit.and_note') : '');
        case 'Note added':   return t(d.internal ? 'tickets.audit.note_internal' : 'tickets.audit.note_shared');
        case 'Reply sent':   return t('tickets.audit.reply_sent', { via: e.new_value || '' });
        // GH #626: who and when only - the earlier wording is never kept.
        case 'Note edited': {
            if (d.attachment_id) return t('tickets.audit.note_attachment_added', { id: d.attachment_id });
            const parts = [t('tickets.audit.note_edited')];
            if (d.pictures_added) parts.push(t('tickets.audit.pictures_added', { n: d.pictures_added.length }));
            if (d.pictures_unembedded) parts.push(t('tickets.audit.pictures_unembedded', { n: d.pictures_unembedded.length }));
            return parts.join(' · ');
        }
        case 'Note deleted':  return t('tickets.audit.note_deleted');
        case 'Reply edited':  return t('tickets.audit.reply_edited');
        case 'Reply deleted': return t('tickets.audit.reply_deleted');
        case 'Viewed':       return t('tickets.audit.viewed', { what: e.new_value || '' });
        // GH #653: a service interruption milestone; the values are UTC, shown in the reader's zone.
        case 'Service interruption': {
            const when = v => v ? (window.fmtDateTime ? window.fmtDateTime(v) : v) : '-';
            const args = { n: d.interval || 1, milestone: t('tickets.service_interruption.' + (d.milestone || 'impact_started')),
                           from: when(e.old_value), to: when(e.new_value) };
            const line = t(!e.old_value ? 'tickets.audit.service_set' : !e.new_value ? 'tickets.audit.service_cleared' : 'tickets.audit.service_changed', args);
            return d.reason ? line + ' · ' + t('tickets.audit.service_reason', { reason: d.reason }) : line;
        }
    }
    return t('tickets.audit.changed', { field: e.field_name, from: e.old_value || '-', to: e.new_value || '-' });
}

// Close audit modal
function closeAuditModal() {
    const modal = document.getElementById('auditModal');
    if (modal) {
        modal.remove();
    }
}

// Refresh current view
function refreshCurrentView() {
    loadFolderCounts();
    if (currentFilter.type !== 'none') {
        loadEmails();
    }
}

// Utility: Escape HTML
/**
 * The requester's numbers with their Call buttons, for the From line - or ''.
 * get_email_detail.php only sends requester_dial when click-to-call is on
 * (System → Integrations → 3CX), and builds each link there, so the rules for
 * reading a phone field live in one place (includes/phone_dial.php).
 */
function requesterDialHtml(email) {
    return (email.requester_dial || []).map(d =>
        ` · ${escapeHtml(d.number)} <a class="phone-dial" style="margin-left:var(--space-1, 4px);font-size:var(--font-size-sm, 12px);font-weight:600;white-space:nowrap" href="${escapeHtml(d.href)}"`
        + (/^https:/i.test(d.href) ? ' target="_blank" rel="noopener"' : '')
        + ` title="${escapeHtml(t('common.phone_dial.call_title', { number: d.number }))}">${escapeHtml(t('common.phone_dial.call'))}</a>`
    ).join('');
}

function escapeHtml(text) {
    const div = document.createElement('div');
    div.textContent = text;
    return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
}

/**
 * How a message's sender is labelled, given that from_address may be NULL.
 *
 * A self-service requester who signs in through a directory may have no mailbox
 * at all (GitHub #47), so their messages carry a name and nothing else. Every
 * site that renders "Name <address>" has to cope, or it prints `Wendy <>`.
 *
 * Returns escaped HTML, ready to interpolate.
 *
 * @param {string} name
 * @param {string|null} address
 * @param {boolean} withAngles include " <address>" when there is one
 */
/**
 * The name beside the ticket number on an inbox row (#143).
 *
 * Which person that is comes from the analyst's row-display choice:
 *   requester   — who raised it (the default; see includes/inbox_display.php)
 *   last_sender — who spoke last, which is what the row always used to show
 *   off         — just the ticket number
 *
 * ⚠️ The requester falls back to the last sender, not to "unknown". A ticket
 * with no requester on record is rare but real (an import, or a channel that
 * never resolved one), and naming whoever last spoke is far better than a row
 * that reads "Unknown sender" — that would trade one unreadable row for another.
 */
/**
 * The name with its separator, or nothing at all when the name is off — so
 * "off" leaves "SD-1042" and not "SD-1042 - ", which is what appending an empty
 * name to a hardcoded " - " would have produced.
 */
function rowNameSuffix(email) {
    const label = inboxRowName(email);
    return label === '' ? '' : ' - ' + label;
}

/**
 * Returns the name shown on a ticket's list row - the requester, the last sender, or nothing - per the row display setting.
 */
function inboxRowName(email) {
    const mode = (window.INBOX_ROW_DISPLAY && window.INBOX_ROW_DISPLAY.row_name) || 'requester';
    if (mode === 'off') return '';
    if (mode === 'requester') {
        const n = (email.requester_name || '').trim();
        const a = (email.requester_address || '').trim();
        if (n || a) return senderLabel(n, a, false);
        // fall through to the last sender
    }
    return senderLabel(email.from_name, email.from_address, false);
}

/**
 * Returns an escaped label for a person - the name, or the address when there is no name, or "Unknown sender" when there is neither.
 *
 * @param withAngles  true to show "Name <address>" when both are known
 */
/**
 * GH #397: the people in a message's header open on Tickets -> Users, in a new tab so
 * the inbox keeps its place. By id when we know who it is (the requester), else by
 * address (users.php?email= finds them). Returns escaped HTML.
 *
 * @param {string} labelHtml  already-escaped text to wrap (senderLabel()'s output)
 * @param {string|null} address
 * @param {number|null} userId
 */
/**
 * Discussion #545: the requester's photo before their name - get_email_detail.php sends
 * requester_photo (app-root relative) only when photos are shown and this analyst may see it.
 */
function requesterPhotoHtml(email) {
    if (!email.requester_photo) return '';
    return `<img class="req-photo" src="../${escapeHtml(email.requester_photo)}" alt="">`;
}

function linkPerson(labelHtml, address, userId) {
    const a = (address || '').trim();
    if (!userId && !a) return labelHtml;
    const href = 'users.php?' + (userId ? 'user_id=' + encodeURIComponent(userId) : 'email=' + encodeURIComponent(a));
    return `<a class="email-person-link" href="${href}" target="_blank" rel="noopener" title="${escapeHtml(t('tickets.reading_pane.open_person'))}">${labelHtml}</a>`;
}

/**
 * One message's To and Cc, as a single small line under its sender - folded to one
 * line, a click opens it out. Each Cc'd address carries a "+ Participant" button
 * (GH #432), shown by ticket-participants.js (syncParticipantCcButtons) only when that
 * person could be added. Being in Cc NEVER adds anyone by itself - the agreed #432 rule.
 *
 * @param {object} e  a thread message: to_recipients, cc_recipients
 */
function threadRecipientsHtml(e) {
    const to = String(e.to_recipients || '').trim();
    const cc = String(e.cc_recipients || '').trim();
    if (!to && !cc) return '';
    const label = (k) => `<span class="thread-recipients-label">${escapeHtml(t('tickets.thread.' + k))}</span>`;
    // The Cc list as linkAddresses() draws it, with the + button after each address.
    const ccHtml = (() => {
        const out = [], re = /[A-Z0-9._%+'-]+@[A-Z0-9.-]+\.[A-Z]{2,}/gi;
        let last = 0, m;
        while ((m = re.exec(cc)) !== null) {
            const addr = m[0].toLowerCase();
            out.push(escapeHtml(cc.slice(last, m.index)), linkPerson(escapeHtml(m[0]), m[0], null));
            // "Sam <sam@x.com>": the button goes after the closing bracket, not inside it.
            if (cc[re.lastIndex] === '>') { out.push('&gt;'); re.lastIndex++; }
            out.push(
                `<button type="button" class="thread-cc-add" data-cc-add="${escapeHtml(addr)}" hidden title="${escapeHtml(t('tickets.participants.add_from_cc_title', { email: addr }))}">${escapeHtml(t('tickets.participants.add_from_cc'))}</button>`);
            last = re.lastIndex;   // past the '>' too, when there was one
        }
        out.push(escapeHtml(cc.slice(last)));
        return out.join('');
    })();
    return `<div class="thread-recipients" onclick="if (!event.target.closest('a, button')) this.classList.toggle('open')" title="${escapeHtml(t('tickets.thread.recipients_title'))}">`
        + (to ? `${label('to')} ${linkAddresses(to)}` : '')
        + (cc ? `${to ? ' <span class="thread-recipients-sep">·</span> ' : ''}${label('cc')} ${ccHtml}` : '')
        + '</div>';
}

/** Every address in a To / CC list as a link (linkPerson), the rest of the text escaped. */
function linkAddresses(text) {
    const out = [];
    const re = /[A-Z0-9._%+'-]+@[A-Z0-9.-]+\.[A-Z]{2,}/gi;
    const s = String(text || '');
    let last = 0, m;
    while ((m = re.exec(s)) !== null) {
        out.push(escapeHtml(s.slice(last, m.index)), linkPerson(escapeHtml(m[0]), m[0], null));
        last = m.index + m[0].length;
    }
    out.push(escapeHtml(s.slice(last)));
    return out.join('');
}

function sameAddress(a, b) {
    return !!a && !!b && String(a).trim().toLowerCase() === String(b).trim().toLowerCase();
}

function senderLabel(name, address, withAngles) {
    const n = (name || '').trim();
    const a = (address || '').trim();

    // Neither recorded — say so rather than rendering a blank where a person
    // should be, which reads as a broken row.
    if (!n && !a) return escapeHtml(t('tickets.reading_pane.unknown_sender'));
    if (!a) return escapeHtml(n);
    if (!n) return escapeHtml(a);   // no name: the raw id is better than nothing

    return withAngles && addressWorthShowing(a)
        ? `${escapeHtml(n)} &lt;${escapeHtml(a)}&gt;`
        : escapeHtml(n);
}

/**
 * Is this address something a person can read and use - an email address or a phone
 * number? A chat platform's own id is not: a Teams conversation id ("a:1K_..."), a Slack
 * or Mattermost user id, a Telegram chat id, or the placeholder email FreeITSM makes for
 * a chat contact ("...@teams.local"). Next to a name those only add noise, so they are
 * left out; with no name, the id is still shown (senderLabel) so a contact is never blank.
 * GH #444.
 *
 * @param {string} a  the address or id
 */
function addressWorthShowing(a) {
    a = String(a || '').trim();
    if (/@(whatsapp|telegram|teams|slack|mattermost|webchat|freeitsm)\.local$/i.test(a)) return false;
    if (/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(a)) return true;           // an email address
    // A phone number, as FreeITSM stores them: always with the leading + (WhatsApp, SMS).
    // Without the +, a bare number is a Telegram chat id, not something anyone can dial.
    return /^\+[0-9][0-9 ()-]{5,}$/.test(a);
}

// parseUTCDate / tzOpts / ymdInZone used to be defined here — inbox.js predates
// assets/js/tz.js, which was written by lifting these very functions out of it.
// tickets/index.php was then the one page still not loading tz.js, so the copies
// had to stay. It loads it now, and the copies are gone: two identical
// implementations of a date helper is exactly how the 'en-GB' drift behind
// GH #105 spread in the first place.

/**
 * Formats a UTC date for the ticket list - just the time today, "Yesterday" and the time, otherwise day, month and time.
 */
function formatDateTime(dateStr) {
    if (!dateStr) return '';
    const date = parseUTCDate(dateStr);
    const now = new Date();
    // ymdInZone is a MACHINE format (always ISO) — it is a bucket key compared
    // against another bucket key, never shown. It must not follow the analyst's
    // chosen date format or Today/Yesterday would stop matching.
    const todayStr = ymdInZone(now);
    const yesterdayStr = ymdInZone(new Date(now.getTime() - 86400000));
    const dateYmd = ymdInZone(date);

    if (dateYmd === todayStr) {
        return fmtTime(date);
    } else if (dateYmd === yesterdayStr) {
        return 'Yesterday ' + fmtTime(date);
    } else {
        return fmtDayMonth(date) + ' ' + fmtTime(date);
    }
}

// Utility: Format full date/time (always shows date and time)
function formatFullDateTime(dateStr) {
    if (!dateStr) return '';
    const date = parseUTCDate(dateStr);
    return fmtWeekday(date, true) + ' ' + fmtDate(date) + ' ' + fmtTime(date);
}

// Format a NAIVE wall-clock datetime (a user-entered scheduling value stored
// WITHOUT a zone, e.g. a ticket's scheduled work-start) exactly as typed — no
// timezone conversion, so "2pm" reads 2pm for every analyst. Scheduling times
// are naive; only server-stamped UTC timestamps (received/created/…) convert.
function formatNaiveFullDateTime(dateStr) {
    if (!dateStr) return '';
    const d = parseNaiveDate(dateStr);
    if (!d || isNaN(d.getTime())) return dateStr;
    return fmtNaiveWeekday(d, true) + ' ' + fmtNaiveDate(d) + ' ' + fmtNaiveTime(d);
}

// Toggle ticket properties panel
function toggleTicketProperties(event) {
    event.stopPropagation();
    const container = document.getElementById('ticketPropertiesContainer');
    if (container) {
        container.classList.toggle('expanded');
    }
}

// Close ticket properties panel when clicking outside
document.addEventListener('click', function(event) {
    const container = document.getElementById('ticketPropertiesContainer');
    if (container && container.classList.contains('expanded')) {
        // Check if click is outside the properties container
        if (!container.contains(event.target)) {
            container.classList.remove('expanded');
        }
    }
});

// Update summary values when properties change
function updatePropertiesSummary() {
    const summaryDept = document.getElementById('summaryDept');
    const summaryStatus = document.getElementById('summaryStatus');
    const summaryOwner = document.getElementById('summaryOwner');

    // Same strings the initial render uses, via t() — these were hardcoded English
    // and overwrote the localised values as soon as any property changed (#79).
    if (summaryDept && currentEmail) {
        summaryDept.textContent = getDisplayName('department', currentEmail.department_id) || t('tickets.reading_pane.summary_none');
    }
    if (summaryStatus && currentEmail) {
        // No status is "none", not "Open" — claiming Open is what hid #79.
        summaryStatus.textContent = currentEmail.status || t('tickets.reading_pane.summary_none');
    }
    if (summaryOwner && currentEmail) {
        summaryOwner.textContent = getDisplayName('owner', currentEmail.owner_id) || t('tickets.reading_pane.summary_unassigned');
    }
    const summaryConfidential = document.getElementById('summaryConfidential');
    if (summaryConfidential && currentEmail) {
        summaryConfidential.hidden = currentEmail.sensitivity !== 'confidential';
    }
}

// ===== Linked CMDB objects on a ticket =====
// Renders an "Affected CMDB" section in the reading pane below the email
// thread. Click + Link to add (autocomplete searches every CMDB object);
// X on a card removes the link.

let cmdbObjectsForTicket = [];
let cmdbAcTimer = null;
let cmdbAcHighlightedIdx = -1;

/** Fetches the CMDB objects linked to a ticket and draws them as pills in the Links strip. */
async function loadCmdbObjects(ticketId) {
    const isCurrent = ticketReadGuard(ticketId);
    const host = document.getElementById('stripCmdbPills');
    if (!host || !ticketModuleOn('cmdb')) return;   // GH #217
    try {
        const res = await fetch('../api/tickets/get_ticket_cmdb_objects.php?ticket_id=' + ticketId);
        const data = await res.json();
        if (!isCurrent()) return;
        if (!data.success) throw new Error('Ticket section lookup failed');
        window.TicketWorkspace?.setSectionState(ticketId, 'links', 'ready', null, 'cmdb');
        cmdbObjectsForTicket = data.links || [];
        renderCmdbObjects(ticketId);
    } catch (e) {
        // The reading pane stays silent — the strip simply shows no CI pills. The
        // workspace says so on its Links tab (PR #211), where an empty tab would
        // otherwise look like a ticket with no links.
        if (!isCurrent()) return;
        window.TicketWorkspace?.setSectionState(ticketId, 'links', 'error', null, 'cmdb');
    }
}

/** Draws cmdbObjectsForTicket as CMDB pills, with class and parent in the tooltip and an unlink cross. */
function renderCmdbObjects(ticketId) {
    const host = document.getElementById('stripCmdbPills');
    if (!host) return;
    host.innerHTML = cmdbObjectsForTicket.map(link => {
        const where = link.parent_name
            ? `in ${link.parent_name}${link.parent_class_name ? ' (' + link.parent_class_name + ')' : ''}`
            : '';
        const title = [link.class_name, where].filter(Boolean).join(' · ');
        return `<a class="pm-ticket-badge" href="../cmdb/object.php?id=${link.object_id}" title="${escapeHtml(title)}">
            🗄️ <span class="pill-text">${escapeHtml(link.name)}</span>
            <span class="pm-ticket-unlink" title="${escapeHtml(t('tickets.cmdb.unlink_title'))}" onclick="event.preventDefault();event.stopPropagation();removeCmdbObject(event, ${link.link_id}, ${ticketId});">✕</span>
        </a>`;
    }).join('');
    syncLinksStripEmpty();
}

/**
 * Opens the strip picker to search every CMDB object and link the chosen one to the ticket, with arrow-key and Enter support.
 */
function openLinkCmdbPicker(ticketId) {
    const ui = openStripPicker(t('tickets.cmdb.search_placeholder'));
    if (!ui) return;
    const { input, results, close } = ui;

    let current = [];
    cmdbAcHighlightedIdx = -1;

    /** Draws the CMDB search results with the highlighted row and binds a mousedown to each. */
    const renderResults = () => {
        if (current.length === 0) {
            results.innerHTML = `<div class="cmdb-picker-empty">${escapeHtml(t('tickets.cmdb.no_matches'))}</div>`;
            results.classList.add('active');
            return;
        }
        results.innerHTML = current.map((r, i) => `
            <div class="cmdb-picker-result ${i === cmdbAcHighlightedIdx ? 'highlighted' : ''}" data-idx="${i}">
                <span>${escapeHtml(r.name)}</span>
                <span class="cmdb-picker-class">${escapeHtml(r.class_name)}</span>
            </div>`).join('');
        results.classList.add('active');
        results.querySelectorAll('.cmdb-picker-result').forEach(el => {
            el.addEventListener('mousedown', e => {
                e.preventDefault();
                pick(current[parseInt(el.dataset.idx, 10)]);
            });
        });
    };

    /** Links the chosen CMDB object to the ticket, closes the picker and reloads the CMDB pills. */
    const pick = async (r) => {
        try {
            const res = await fetch('../api/tickets/save_ticket_cmdb_object.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ ticket_id: ticketId, cmdb_object_id: r.id })
            });
            const data = await res.json();
            if (!data.success) throw new Error(data.error || 'Link failed');
            if (data.already_linked) {
                showToast(t('tickets.cmdb.already_linked', { name: r.name }), 'error');
            } else {
                showToast(t('tickets.cmdb.linked_toast', { name: r.name }), 'success');
            }
            close();
            await loadCmdbObjects(ticketId);
        } catch (err) {
            showToast('Error: ' + err.message, 'error');
        }
    };

    input.oninput = () => {
        const q = input.value.trim();
        if (cmdbAcTimer) clearTimeout(cmdbAcTimer);
        if (q === '') { results.classList.remove('active'); return; }
        cmdbAcTimer = setTimeout(async () => {
            try {
                const url = '../api/cmdb/search_objects.php?q=' + encodeURIComponent(q);
                const res = await fetch(url);
                const data = await res.json();
                current = data.success ? (data.results || []) : [];
                cmdbAcHighlightedIdx = -1;
                renderResults();
            } catch (e) { /* silent */ }
        }, 200);
    };

    input.onkeydown = e => {
        if (!results.classList.contains('active')) return;
        if (e.key === 'ArrowDown') { e.preventDefault(); cmdbAcHighlightedIdx = Math.min(current.length - 1, cmdbAcHighlightedIdx + 1); renderResults(); }
        else if (e.key === 'ArrowUp') { e.preventDefault(); cmdbAcHighlightedIdx = Math.max(0, cmdbAcHighlightedIdx - 1); renderResults(); }
        else if (e.key === 'Enter' && cmdbAcHighlightedIdx >= 0) { e.preventDefault(); pick(current[cmdbAcHighlightedIdx]); }
        else if (e.key === 'Escape') { close(); }
    };
}

// ============================================================
// Domains on a ticket (3.0.0) - pills in the Links strip, the same shape as
// CMDB objects. Every rule (Domains access, same company, the ticket itself)
// is server-side in includes/domains/links.php; for an analyst who cannot open
// Domains none of this is drawn at all.
// ============================================================
// ============================================================
// Knowledge articles on a ticket (GH #467) - the articles a reply or a note linked
// (recorded by the server from what was sent) and any linked by hand, as pills in
// the Links strip, with "Knowledge article" in the Link to... menu. The rules are in
// includes/knowledge/ticket_articles.php; without Knowledge none of this is drawn.
// ============================================================
let articlesForTicket = [];
let articleAcTimer = null;

/** Fetches the ticket's articles and draws them. Cleared first, so a failed fetch never shows the last ticket's. */
async function loadTicketArticles(ticketId) {
    const isCurrent = ticketReadGuard(ticketId);
    const host = document.getElementById('stripArticlePills');
    if (!host || !ticketModuleOn('knowledge')) return;
    articlesForTicket = [];
    try {
        const data = await (await fetch(API_BASE + 'ticket_articles.php?ticket_id=' + encodeURIComponent(ticketId))).json();
        if (!isCurrent()) return;
        articlesForTicket = data.success ? (data.articles || []) : [];
    } catch (e) { if (!isCurrent()) return; }
    renderTicketArticles(ticketId);
}

/** Draws articlesForTicket as pills; one the analyst cannot read shows without its title or link. */
function renderTicketArticles(ticketId) {
    const host = document.getElementById('stripArticlePills');
    if (!host) return;
    host.innerHTML = articlesForTicket.map(a => {
        const title = a.readable ? a.title : t('tickets.kb_articles.restricted');
        const tip = t('tickets.kb_articles.source_' + (a.source || 'manual'));
        const inner = `📘 <span class="pill-text">${escapeHtml(title)}</span>
            <span class="pm-ticket-unlink" title="${escapeHtml(t('tickets.kb_articles.unlink_title'))}" onclick="event.preventDefault();event.stopPropagation();removeTicketArticle(event, ${Number(a.id)}, ${Number(ticketId)});">✕</span>`;
        return a.readable
            ? `<a class="pm-ticket-badge" href="../knowledge/?article=${Number(a.id)}" target="_blank" rel="noopener" title="${escapeHtml(tip)}">${inner}</a>`
            : `<span class="pm-ticket-badge" title="${escapeHtml(tip)}">${inner}</span>`;
    }).join('');
    syncLinksStripEmpty();
}

/** Link to... -> Knowledge article: search what this analyst may read and link one by hand ("Solved with"). */
function openLinkArticlePicker(ticketId) {
    const ui = openStripPicker(t('tickets.kb_articles.search_placeholder'));
    if (!ui) return;
    const { input, results, close } = ui;
    let current = [], hi = -1;
    const renderResults = () => {
        if (!current.length) {
            results.innerHTML = `<div class="cmdb-picker-empty">${escapeHtml(t('tickets.kb_articles.no_matches'))}</div>`;
            results.classList.add('active');
            return;
        }
        results.innerHTML = current.map((r, i) => `
            <div class="cmdb-picker-result ${i === hi ? 'highlighted' : ''}" data-idx="${i}"><span>${escapeHtml(r.title)}</span></div>`).join('');
        results.classList.add('active');
        results.querySelectorAll('.cmdb-picker-result').forEach(el => {
            el.addEventListener('mousedown', e => { e.preventDefault(); pick(current[parseInt(el.dataset.idx, 10)]); });
        });
    };
    const pick = async (r) => {
        try {
            const data = await (await fetch(API_BASE + 'ticket_articles.php', {
                method: 'POST', headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'link', ticket_id: ticketId, article_id: r.id })
            })).json();
            if (!data.success) throw new Error(data.error || 'Link failed');
            showToast(t('tickets.kb_articles.linked_toast', { title: r.title }), 'success');
            close();
            articlesForTicket = data.articles || [];
            renderTicketArticles(ticketId);
        } catch (err) { showToast('Error: ' + err.message, 'error'); }
    };
    const search = async () => {
        try {
            const data = await (await fetch(API_BASE + 'ticket_articles.php?pick=1&for=analyst&ticket_id=' + encodeURIComponent(ticketId) + '&q=' + encodeURIComponent(input.value.trim()))).json();
            current = data.success ? (data.articles || []) : [];
            hi = -1;
            renderResults();
        } catch (e) { /* silent */ }
    };
    input.oninput = () => { if (articleAcTimer) clearTimeout(articleAcTimer); articleAcTimer = setTimeout(search, 200); };
    input.onkeydown = e => {
        if (!results.classList.contains('active')) return;
        if (e.key === 'ArrowDown') { e.preventDefault(); hi = Math.min(current.length - 1, hi + 1); renderResults(); }
        else if (e.key === 'ArrowUp') { e.preventDefault(); hi = Math.max(0, hi - 1); renderResults(); }
        else if (e.key === 'Enter' && hi >= 0) { e.preventDefault(); pick(current[hi]); }
        else if (e.key === 'Escape') { close(); }
    };
    search();
}

/** Asks, then takes an article off the ticket. The article itself is untouched. */
async function removeTicketArticle(ev, articleId, ticketId) {
    ev.preventDefault();
    ev.stopPropagation();
    if (!(await showConfirm({ title: 'Confirm', message: t('tickets.kb_articles.unlink_confirm'), okLabel: 'OK', okClass: 'primary' }))) return;
    try {
        const data = await (await fetch(API_BASE + 'ticket_articles.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'unlink', ticket_id: ticketId, article_id: articleId })
        })).json();
        if (!data.success) throw new Error(data.error || 'Unlink failed');
        articlesForTicket = data.articles || [];
        renderTicketArticles(ticketId);
    } catch (err) { showToast('Error: ' + err.message, 'error'); }
}

/**
 * The purchase orders linked to a ticket (7.0.0, discussion #559) as pills - number and status,
 * with the hover preview. List only: a PO is linked from its own page, where Register is
 * checked. Only for analysts who can open Purchase orders (TICKETS_SHOW_POS); the endpoint
 * applies the module's own company rule, so a PO in a company they cannot reach never shows.
 */
async function loadTicketPurchaseOrders(ticketId) {
    const isCurrent = ticketReadGuard(ticketId);
    const host = document.getElementById('stripPurchaseOrderPills');
    if (!host || !window.TICKETS_SHOW_POS) return;
    let items = [];
    try {
        const res = await fetch('../api/purchase-orders/po.php?action=linked&type=ticket&entity_id=' + ticketId);
        const data = await res.json();
        if (!isCurrent()) return;
        items = data.success ? (data.items || []) : [];
    } catch (e) {
        if (!isCurrent()) return;   // silent: the strip simply shows no PO pills
    }
    const live = document.getElementById('stripPurchaseOrderPills');
    if (!live) return;
    live.innerHTML = items.map(po => `<a class="pm-ticket-badge" href="../purchase-orders/view.php?id=${po.id}" target="_blank" title="${escapeHtml(window.tf ? window.tf('common.po_panel.pill_tip', 'Purchase order: {title}', { title: po.title }) : po.title)}">
        🧾 <span class="pill-text">${escapeHtml(po.number)}${po.status ? ' · ' + escapeHtml(po.status) : ''}</span>
        ${rpBadge('purchase_order', po.id)}
    </a>`).join('');
    syncLinksStripEmpty();
}

/**
 * The Logistics shipments linked to a ticket (#554) as pills - reference and state, with the hover
 * preview. List only: a shipment is linked from its own page (Logistics -> a shipment -> Linked
 * records), where the Ship permission is checked. Only for analysts who can open Logistics
 * (TICKETS_SHOW_SHIPMENTS); the endpoint applies the module's company rule.
 */
async function loadTicketShipments(ticketId) {
    const isCurrent = ticketReadGuard(ticketId);
    const host = document.getElementById('stripShipmentPills');
    if (!host || !window.TICKETS_SHOW_SHIPMENTS) return;
    let items = [];
    try {
        const res = await fetch('../api/logistics/shipments.php?action=involving&kind=ticket&id=' + ticketId);
        const data = await res.json();
        if (!isCurrent()) return;
        items = data.success ? (data.shipments || []) : [];
    } catch (e) {
        if (!isCurrent()) return;   // silent: the strip simply shows no shipment pills
    }
    const live = document.getElementById('stripShipmentPills');
    if (!live) return;
    live.innerHTML = items.map(s => `<a class="pm-ticket-badge" href="../logistics/view.php?id=${s.id}" target="_blank" title="${escapeHtml(window.tf ? window.tf('common.shipment_panel.pill_tip', 'Shipment: {title}', { title: s.title || s.reference }) : (s.title || s.reference))}">
        📦 <span class="pill-text">${escapeHtml(s.reference)}${s.state_name ? ' · ' + escapeHtml(s.state_name) : ''}</span>
        ${rpBadge('shipment', s.id)}
    </a>`).join('');
    syncLinksStripEmpty();
}

let domainsForTicket = [];
let domainAcTimer = null;

/** Fetches the domains linked to a ticket and draws them as pills, when the analyst may see Domains. */
async function loadTicketDomains(ticketId) {
    const isCurrent = ticketReadGuard(ticketId);
    const host = document.getElementById('stripDomainPills');
    if (!host || !window.TICKETS_SHOW_DOMAINS) return;
    domainsForTicket = [];
    try {
        const res = await fetch('../api/domains/links.php?for=ticket&id=' + ticketId);
        const data = await res.json();
        if (!isCurrent()) return;
        if (!data.success) throw new Error('Ticket section lookup failed');
        window.TicketWorkspace?.setSectionState(ticketId, 'links', 'ready', null, 'domains');
        domainsForTicket = data.domains || [];
    } catch (e) {
        // Silent in the reading pane - the strip simply shows no domain pills. The
        // workspace reports it on its Links tab, and draws nothing over the error.
        if (!isCurrent()) return;
        if (window.TicketWorkspace?.isActive()) {
            TicketWorkspace.setSectionState(ticketId, 'links', 'error', null, 'domains');
            return;
        }
    }
    renderTicketDomains(ticketId);
}

/** Draws domainsForTicket as domain pills, with the expiry date in the tooltip and an unlink cross. */
function renderTicketDomains(ticketId) {
    const host = document.getElementById('stripDomainPills');
    if (!host) return;
    host.innerHTML = domainsForTicket.map(dm => {
        // A calendar date, so the naive formatter (never fmtDate, which shifts it).
        const when = dm.expiry_date ? (window.fmtNaiveDate ? fmtNaiveDate(String(dm.expiry_date).slice(0, 10) + 'T00:00:00') : dm.expiry_date) : '';
        const title = when ? t('tickets.domains.expires', { date: when }) : '';
        return `<a class="pm-ticket-badge" href="../${escapeHtml(dm.url)}" title="${escapeHtml(title)}">
            🌐 <span class="pill-text">${escapeHtml(dm.name)}</span>
            <span class="pm-ticket-unlink" title="${escapeHtml(t('tickets.domains.unlink_title'))}" onclick="event.preventDefault();event.stopPropagation();removeTicketDomain(event, ${dm.id}, ${ticketId});">✕</span>
        </a>`;
    }).join('');
    syncLinksStripEmpty();
}

/** Opens the strip picker listing the domains that can be linked to the ticket, filtered as the analyst types. */
function openLinkDomainPicker(ticketId) {
    const ui = openStripPicker(t('tickets.domains.search_placeholder'));
    if (!ui) return;
    const { input, results, close } = ui;
    let current = [], hi = -1;

    /** Draws the domain results with the highlighted row and binds a mousedown to each. */
    const renderResults = () => {
        if (!current.length) {
            results.innerHTML = `<div class="cmdb-picker-empty">${escapeHtml(t('tickets.domains.no_matches'))}</div>`;
            results.classList.add('active');
            return;
        }
        results.innerHTML = current.map((r, i) => `
            <div class="cmdb-picker-result ${i === hi ? 'highlighted' : ''}" data-idx="${i}">
                <span>${escapeHtml(r.name)}</span>
                <span class="cmdb-picker-class">${escapeHtml(r.status || '')}</span>
            </div>`).join('');
        results.classList.add('active');
        results.querySelectorAll('.cmdb-picker-result').forEach(el => {
            el.addEventListener('mousedown', e => { e.preventDefault(); pick(current[parseInt(el.dataset.idx, 10)]); });
        });
    };

    /** Links the chosen domain to the ticket, closes the picker and reloads the domain pills. */
    const pick = async (r) => {
        try {
            const res = await fetch('../api/domains/links.php', {
                method: 'POST', headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'add', domain_id: r.id, kind: 'ticket', target_id: ticketId })
            });
            const data = await res.json();
            if (!data.success) throw new Error(data.error || 'Link failed');
            showToast(t('tickets.domains.linked_toast', { name: r.name }), 'success');
            close();
            await loadTicketDomains(ticketId);
        } catch (err) { showToast('Error: ' + err.message, 'error'); }
    };

    /** Fetches the linkable domains matching the search box. */
    const search = async () => {
        try {
            const res = await fetch('../api/domains/links.php?for=ticket&id=' + ticketId + '&pick=1&q=' + encodeURIComponent(input.value.trim()));
            const data = await res.json();
            current = data.success ? (data.domains || []) : [];
            hi = -1;
            renderResults();
        } catch (e) { /* silent */ }
    };
    input.oninput = () => { if (domainAcTimer) clearTimeout(domainAcTimer); domainAcTimer = setTimeout(search, 200); };
    input.onkeydown = e => {
        if (!results.classList.contains('active')) return;
        if (e.key === 'ArrowDown') { e.preventDefault(); hi = Math.min(current.length - 1, hi + 1); renderResults(); }
        else if (e.key === 'ArrowUp') { e.preventDefault(); hi = Math.max(0, hi - 1); renderResults(); }
        else if (e.key === 'Enter' && hi >= 0) { e.preventDefault(); pick(current[hi]); }
        else if (e.key === 'Escape') { close(); }
    };
    // Domains are a short list: show it straight away, before any typing.
    search();
}

/** Asks, then unlinks a domain from the ticket and reloads the domain pills. */
async function removeTicketDomain(ev, domainId, ticketId) {
    ev.preventDefault();
    ev.stopPropagation();
    if (!(await showConfirm({ title: 'Confirm', message: t('tickets.domains.unlink_confirm'), okLabel: 'OK', okClass: 'primary' }))) return;
    try {
        const res = await fetch('../api/domains/links.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'remove', domain_id: domainId, kind: 'ticket', target_id: ticketId })
        });
        const data = await res.json();
        if (!data.success) throw new Error(data.error || 'Unlink failed');
        showToast(t('tickets.domains.unlinked_toast'), 'success');
        await loadTicketDomains(ticketId);
    } catch (err) { showToast('Error: ' + err.message, 'error'); }
}

// ============================================================
// Projects on a ticket (3.2.0) - the projects this ticket is part of, as pills
// in the Links strip, with "Project" in the Link to... menu. Every rule
// (Projects access, same company, who may change the project) is server-side in
// includes/projects/links.php; for an analyst who cannot open Projects none of
// this is drawn.
// ============================================================
let projectsForTicket = [];
let projectAcTimer = null;

/** Fetches the projects a ticket is part of and draws them as coloured pills, when the analyst may see Projects. */
async function loadTicketProjects(ticketId) {
    const isCurrent = ticketReadGuard(ticketId);
    const host = document.getElementById('stripProjectPills');
    if (!host || !window.TICKETS_SHOW_PROJECTS) return;
    projectsForTicket = [];
    try {
        const res = await fetch('../api/projects/links.php?for=ticket&id=' + ticketId);
        const data = await res.json();
        if (!isCurrent()) return;
        if (!data.success) throw new Error('Ticket section lookup failed');
        window.TicketWorkspace?.setSectionState(ticketId, 'links', 'ready', null, 'projects');
        projectsForTicket = data.projects || [];
    } catch (e) {
        // Silent in the reading pane - the strip simply shows no project pills. The
        // workspace reports it on its Links tab, and draws nothing over the error.
        if (!isCurrent()) return;
        if (window.TicketWorkspace?.isActive()) {
            TicketWorkspace.setSectionState(ticketId, 'links', 'error', null, 'projects');
            return;
        }
    }
    host.innerHTML = projectsForTicket.map(p => `<a class="pm-ticket-badge" href="../${escapeHtml(p.url)}" title="${escapeHtml(p.code + ' - ' + (p.status || ''))}">
            <span style="display:inline-block;width:8px;height:8px;border-radius:2px;background:${escapeHtml(p.colour)};margin-right:5px"></span><span class="pill-text">${escapeHtml(p.name)}</span>
            <span class="pm-ticket-unlink" title="${escapeHtml(t('tickets.projects.unlink_title'))}" onclick="event.preventDefault();event.stopPropagation();removeTicketProject(event, ${p.id}, ${ticketId});">&#10005;</span>
        </a>`).join('');
    if (typeof syncLinksStripEmpty === 'function') syncLinksStripEmpty();
}

/** Opens the strip picker listing the projects the ticket can be added to, filtered as the analyst types. */
function openLinkProjectPicker(ticketId) {
    const ui = openStripPicker(t('tickets.projects.search_placeholder'));
    if (!ui) return;
    const { input, results, close } = ui;
    let current = [], hi = -1;
    /** Draws the project results with colour, code and the highlighted row, and binds a mousedown to each. */
    const renderResults = () => {
        if (!current.length) {
            results.innerHTML = `<div class="cmdb-picker-empty">${escapeHtml(t('tickets.projects.no_matches'))}</div>`;
            results.classList.add('active');
            return;
        }
        results.innerHTML = current.map((r, i) => `
            <div class="cmdb-picker-result ${i === hi ? 'highlighted' : ''}" data-idx="${i}">
                <span><span style="display:inline-block;width:8px;height:8px;border-radius:2px;background:${escapeHtml(r.colour)};margin-right:6px"></span>${escapeHtml(r.name)}</span>
                <span class="cmdb-picker-class">${escapeHtml(r.code)}</span>
            </div>`).join('');
        results.classList.add('active');
        results.querySelectorAll('.cmdb-picker-result').forEach(el => {
            el.addEventListener('mousedown', e => { e.preventDefault(); pick(current[parseInt(el.dataset.idx, 10)]); });
        });
    };
    /** Links the ticket to the chosen project, closes the picker and reloads the project pills. */
    const pick = async (r) => {
        try {
            const res = await fetch('../api/projects/links.php', {
                method: 'POST', headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'add', project_id: r.id, kind: 'ticket', target_id: ticketId })
            });
            const data = await res.json();
            if (!data.success) throw new Error(data.error || 'Link failed');
            showToast(t('tickets.projects.linked_toast', { name: r.name }), 'success');
            close();
            await loadTicketProjects(ticketId);
        } catch (err) { showToast('Error: ' + err.message, 'error'); }
    };
    /** Fetches the linkable projects matching the search box. */
    const search = async () => {
        try {
            const res = await fetch('../api/projects/links.php?for=ticket&id=' + ticketId + '&pick=1&q=' + encodeURIComponent(input.value.trim()));
            const data = await res.json();
            current = data.success ? (data.projects || []) : [];
            hi = -1;
            renderResults();
        } catch (e) { /* silent */ }
    };
    input.oninput = () => { if (projectAcTimer) clearTimeout(projectAcTimer); projectAcTimer = setTimeout(search, 200); };
    input.onkeydown = e => {
        if (!results.classList.contains('active')) return;
        if (e.key === 'ArrowDown') { e.preventDefault(); hi = Math.min(current.length - 1, hi + 1); renderResults(); }
        else if (e.key === 'ArrowUp') { e.preventDefault(); hi = Math.max(0, hi - 1); renderResults(); }
        else if (e.key === 'Enter' && hi >= 0) { e.preventDefault(); pick(current[hi]); }
        else if (e.key === 'Escape') { close(); }
    };
    // Live projects are a short list: show them straight away.
    search();
}

/** Asks, then takes the ticket out of a project and reloads the project pills. */
async function removeTicketProject(ev, projectId, ticketId) {
    ev.preventDefault();
    ev.stopPropagation();
    if (!(await showConfirm({ title: 'Confirm', message: t('tickets.projects.unlink_confirm'), okLabel: 'OK', okClass: 'primary' }))) return;
    try {
        const res = await fetch('../api/projects/links.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'remove', project_id: projectId, kind: 'ticket', target_id: ticketId })
        });
        const data = await res.json();
        if (!data.success) throw new Error(data.error || 'Unlink failed');
        showToast(t('tickets.projects.unlinked_toast'), 'success');
        await loadTicketProjects(ticketId);
    } catch (err) { showToast('Error: ' + err.message, 'error'); }
}

/** Asks, then unlinks a CMDB object from the ticket and reloads the CMDB pills. */
async function removeCmdbObject(ev, linkId, ticketId) {
    ev.preventDefault();
    ev.stopPropagation();
    if (!(await showConfirm({ title: 'Confirm', message: t('tickets.cmdb.unlink_confirm'), okLabel: 'OK', okClass: 'primary' }))) return;
    try {
        const res = await fetch('../api/tickets/delete_ticket_cmdb_object.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ link_id: linkId })
        });
        const data = await res.json();
        if (!data.success) throw new Error(data.error || 'Unlink failed');
        showToast(t('tickets.cmdb.unlinked_toast'), 'success');
        await loadCmdbObjects(ticketId);
    } catch (err) {
        showToast('Error: ' + err.message, 'error');
    }
}

// ─── Use a consumable (Assets -> Consumables, 5.8.0) ──────────────────────────
// Ed: "right click and choose Use a consumable... the sub menu would list say 10
// items and have an inline search". One ticket at a time: an issue is to ONE
// requester. Picking an item issues one of it against the ticket, to its requester
// (ConsumablesService::issueToTicket() - from the ticket's own company's stock,
// never below zero, recorded in the ledger and the ticket's history). The ticket's
// Links strip then shows it, with a cross to undo it.
const CONSUMABLES_API = '../api/assets/consumables.php';
// #594: with several stores, the store the flyout listed - the ticket's own (its location,
// Assets -> Settings -> Consumables) - so the issue comes from the store that was shown.
let ctxConsumableStore = 0;

/** Fills the "Use a consumable" flyout for the right-clicked ticket: the first 10 and a search. */
async function populateContextConsumablesSubmenu() {
    const item = document.getElementById('ctxConsumablesItem');
    const sub = document.getElementById('ctxConsumablesSubmenu');
    if (!item || !sub) return;
    item.style.display = ctxActsOnSelection ? 'none' : '';
    if (ctxActsOnSelection || !ctxTargetTicketId) return;
    const forTicket = ctxTargetTicketId;
    sub.innerHTML = '<div class="ticket-context-submenu-item" style="cursor:default;color:var(--text-muted, #888);">' + escapeHtml(t('tickets.consumables.loading')) + '</div>';
    let d = null;
    try { d = await (await fetch(CONSUMABLES_API + '?action=ticket_items&id=' + encodeURIComponent(forTicket))).json(); } catch (e) { d = null; }
    if (ctxTargetTicketId !== forTicket) return;   // the menu moved on to another ticket
    if (!d || !d.success) {
        // No consumables yet (or tables not made): the item would lead nowhere.
        item.style.display = 'none';
        return;
    }
    if (!d.items.length) {
        sub.innerHTML = '<div class="ticket-context-submenu-item" style="cursor:default;font-style:italic;color:var(--text-muted, #888);">' + escapeHtml(t('tickets.consumables.none')) + '</div>';
        return;
    }
    ctxConsumableStore = d.store || 0;
    const storeName = (d.stores || []).length > 1 ? ((d.stores.find(s => s.id === d.store) || {}).name || '') : '';
    sub.innerHTML = (storeName ? '<div class="ticket-context-submenu-item" style="cursor:default;color:var(--text-muted, #888);">' + escapeHtml(t('tickets.consumables.from_store', { name: storeName })) + '</div>' : '')
      + d.items.map(i => {
        const out = i.on_hand <= 0;
        const stock = out ? t('tickets.consumables.out') : t('tickets.consumables.in_stock', { n: i.on_hand });
        return `<div class="ticket-context-submenu-item${out ? ' ctx-disabled' : ''}" ${out ? 'aria-disabled="true"' : `onclick="useConsumableFromContext(${i.id})"`}
                     title="${escapeHtml(i.part_number || '')}">
            <span class="ctx-status-name">${escapeHtml(i.name)}</span>
            <span class="ctx-sub-note${out ? ' ctx-sub-out' : ''}">${escapeHtml(stock)}</span>
        </div>`;
    }).join('');
    // The search box: assets/js/select-search.js, which only multi-company pages load -
    // so fetched here the first time it is needed (a page that never uses this menu is unchanged).
    await ensureSelectSearch();
    if (ctxTargetTicketId !== forTicket) return;
    if (window.FreeitsmSelectSearch) FreeitsmSelectSearch.filterList(sub, '.ticket-context-submenu-item', { cap: 10, always: true });
}

/** Loads assets/js/select-search.js once, if the page has not already. */
function ensureSelectSearch() {
    if (window.FreeitsmSelectSearch) return Promise.resolve();
    if (ensureSelectSearch.p) return ensureSelectSearch.p;
    ensureSelectSearch.p = new Promise(done => {
        const s = document.createElement('script');
        s.src = '../assets/js/select-search.js?v=' + Date.now().toString().slice(0, 7);
        s.onload = s.onerror = () => done();
        document.head.appendChild(s);
    });
    return ensureSelectSearch.p;
}

/** Uses one of an item on the right-clicked ticket. */
async function useConsumableFromContext(itemId) {
    closeTicketContextMenu();
    if (!ctxTargetTicketId) return;
    await useConsumableOnTicket(ctxTargetTicketId, itemId, 1, ctxConsumableStore);
}

/** Issues `qty` of an item against a ticket, to its requester; says so, and refreshes its pills. */
async function useConsumableOnTicket(ticketId, itemId, qty, storeId) {
    try {
        const d = await (await fetch(CONSUMABLES_API, { method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'issue_to_ticket', ticket_id: ticketId, item_id: itemId, quantity: qty, store_id: storeId || 0 }) })).json();
        if (!d.success) { showToast(d.error || t('tickets.consumables.failed'), 'error'); return; }
        showToast(t('tickets.consumables.used', { n: qty, name: d.name, left: d.on_hand }), 'success');
        if (currentEmail && currentEmail.ticket_id == ticketId) loadTicketConsumables(ticketId);
    } catch (e) {
        showToast(t('tickets.consumables.failed'), 'error');
    }
}

/**
 * The ticket's consumables as pills in the Links strip: each one used (with a cross to
 * undo it - a reason is asked for, as everywhere in Consumables), and each one its form
 * asked for that has not been used yet (click to use one).
 */
async function loadTicketConsumables(ticketId) {
    const host = document.getElementById('stripConsumablePills');
    if (!host || !ticketModuleOn('assets')) return;
    let d = null;
    try { d = await (await fetch(CONSUMABLES_API + '?action=ticket&id=' + encodeURIComponent(ticketId))).json(); } catch (e) { d = null; }
    if (!currentEmail || currentEmail.ticket_id != ticketId) return;
    if (!d || !d.success) { host.innerHTML = ''; syncLinksStripEmpty(); return; }
    const undone = new Set(d.issued.filter(m => m.kind === 'reverse').map(m => m.reverses_id));
    const used = d.issued.filter(m => m.kind === 'issue' && !undone.has(m.id));
    const asked = d.requested.filter(r => r.issued_here === 0);
    host.innerHTML = used.map(m => `<a class="pm-ticket-badge" href="../asset-management/consumables/?item=${m.item_id}" title="${escapeHtml(t('tickets.consumables.used_title', { who: m.analyst_name || '' }))}">
            📦 <span class="pill-text">${escapeHtml(t('tickets.consumables.pill', { n: -m.quantity, name: m.item_name }))}</span>
            <span class="pm-ticket-unlink" title="${escapeHtml(t('tickets.consumables.undo_title'))}" onclick="event.preventDefault();event.stopPropagation();undoTicketConsumable(${m.id}, ${ticketId});">✕</span>
        </a>`).join('')
        + asked.map(r => `<span class="pm-ticket-badge pm-badge-asked" role="button" tabindex="0" title="${escapeHtml(t('tickets.consumables.asked_title', { form: r.form, n: r.on_hand }))}"
                onclick="useConsumableOnTicket(${ticketId}, ${r.item_id}, 1)">
            📦 <span class="pill-text">${escapeHtml(t('tickets.consumables.asked', { name: r.name }))}</span>
        </span>`).join('');
    syncLinksStripEmpty();
}

/** Undo one use of a consumable on the ticket - with a reason, kept in the ledger beside it. */
function undoTicketConsumable(movementId, ticketId) {
    showConfirm({
        title: t('tickets.consumables.undo_title'),
        message: t('tickets.consumables.undo_message'),
        okLabel: t('tickets.consumables.undo'),
        textarea: { placeholder: t('tickets.consumables.undo_reason'), label: t('tickets.consumables.undo_reason'), focus: true },
        onConfirm: async ({ text }) => {
            if (!text || !text.trim()) { showToast(t('tickets.consumables.undo_reason'), 'error'); return; }
            try {
                const d = await (await fetch(CONSUMABLES_API, { method: 'POST', headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ action: 'reverse', movement_id: movementId, reason: text.trim() }) })).json();
                if (!d.success) { showToast(d.error || t('tickets.consumables.failed'), 'error'); return; }
                showToast(t('tickets.consumables.undone'), 'success');
                loadTicketConsumables(ticketId);
            } catch (e) { showToast(t('tickets.consumables.failed'), 'error'); }
        }
    });
}

// ─── Linked assets (discussion #57) ──────────────────────────────────────────
// Deliberately the same shape as the CMDB section above, with one difference in
// the picker: it opens showing the REQUESTER'S own equipment before a single
// key is pressed, because "my monitor is flickering" is nearly always their own
// monitor. Typing then searches the whole estate, because sometimes it is the
// TV in a meeting room that nobody owns.
let assetsForTicket = [];
let assetAcTimer = null;
let assetAcHighlightedIdx = -1;

/** Fetches the equipment linked to a ticket and draws it as pills in the Links strip. */
async function loadTicketAssets(ticketId) {
    const isCurrent = ticketReadGuard(ticketId);
    const host = document.getElementById('stripAssetPills');
    if (!host || !ticketModuleOn('assets')) return;   // GH #217
    try {
        const res = await fetch('../api/tickets/get_ticket_assets.php?ticket_id=' + ticketId);
        const data = await res.json();
        if (!isCurrent()) return;
        if (!data.success) throw new Error('Ticket section lookup failed');
        window.TicketWorkspace?.setSectionState(ticketId, 'links', 'ready', null, 'assets');
        assetsForTicket = data.links || [];
        renderTicketAssets(ticketId);
    } catch (e) {
        // Silent in the reading pane — the strip simply shows no equipment pills.
        // The workspace reports it on its Links tab.
        if (!isCurrent()) return;
        window.TicketWorkspace?.setSectionState(ticketId, 'links', 'error', null, 'assets');
    }
}

/** The one-line name for an asset: hostname if it has one, else the tag. */
function assetDisplayName(a) {
    return a.hostname || a.asset_tag || t('tickets.assets.unnamed');
}

/**
 * Draws assetsForTicket as equipment pills, with type, make, serial and location in the tooltip and an unlink cross.
 */
function renderTicketAssets(ticketId) {
    const host = document.getElementById('stripAssetPills');
    if (!host) return;

    host.innerHTML = assetsForTicket.map(link => {
        // Everything except the name goes in the tooltip. The strip is one line;
        // the make, model, serial and location belong on the asset's own page,
        // which is one click away on the pill itself.
        const makeModel = [link.manufacturer, link.model].filter(Boolean).join(' ');
        const bits = [];
        if (link.type_name)     bits.push(link.type_name);
        if (makeModel)          bits.push(makeModel);
        if (link.service_tag)   bits.push(t('tickets.assets.serial', { serial: link.service_tag }));
        if (link.location_name) bits.push(link.location_name);
        return `<a class="pm-ticket-badge" href="../asset-management/index.php?asset_id=${link.asset_id}" title="${escapeHtml(bits.join(' · '))}">
            🖥️ <span class="pill-text">${escapeHtml(assetDisplayName(link))}</span>
            ${rpBadge('asset', link.asset_id)}
            <span class="pm-ticket-unlink" title="${escapeHtml(t('tickets.assets.unlink_title'))}" onclick="event.preventDefault();event.stopPropagation();removeTicketAsset(event, ${link.link_id}, ${ticketId});">✕</span>
        </a>`;
    }).join('');
    syncLinksStripEmpty();
}

/**
 * Opens the strip picker for linking equipment to the ticket.
 *
 * Shows the requester's own equipment before anything is typed; typing searches the whole estate, listed under a second heading.
 */
function openLinkAssetPicker(ticketId) {
    const ui = openStripPicker(t('tickets.assets.search_placeholder'));
    if (!ui) return;
    const { input, results, close } = ui;

    // `current` is the flat, keyboard-navigable list. `firstOtherIdx` only decides
    // where the headings are drawn, so arrow keys never land on a heading.
    let current = [];
    let firstOtherIdx = -1;
    assetAcHighlightedIdx = -1;

    /**
     * Draws the equipment results under "requester" and "all" headings with the highlighted row, and binds a mousedown to each.
     */
    const renderResults = () => {
        if (current.length === 0) {
            results.innerHTML = `<div class="asset-picker-empty">${escapeHtml(
                input.value.trim() === '' ? t('tickets.assets.type_to_search') : t('tickets.assets.no_matches')
            )}</div>`;
            results.classList.add('active');
            return;
        }
        const rows = current.map((r, i) => {
            const makeModel = [r.manufacturer, r.model].filter(Boolean).join(' ');
            const detail = [makeModel, r.service_tag, r.location_name].filter(Boolean).join(' &middot; ');
            const heading =
                i === 0 && firstOtherIdx !== 0
                    ? `<div class="asset-picker-group">${escapeHtml(t('tickets.assets.group_requester'))}</div>`
                    : (i === firstOtherIdx
                        ? `<div class="asset-picker-group">${escapeHtml(t('tickets.assets.group_all'))}</div>`
                        : '');
            return heading + `
                <div class="asset-picker-result ${i === assetAcHighlightedIdx ? 'highlighted' : ''}" data-idx="${i}">
                    <span>${escapeHtml(assetDisplayName(r))}</span>
                    <span class="asset-picker-detail">${detail}</span>
                </div>`;
        }).join('');
        results.innerHTML = rows;
        results.classList.add('active');
        results.querySelectorAll('.asset-picker-result').forEach(el => {
            el.addEventListener('mousedown', e => {
                e.preventDefault();
                pick(current[parseInt(el.dataset.idx, 10)]);
            });
        });
    };

    /**
     * Fetches linkable equipment for the text and joins the requester's own and everything else into one keyboard-navigable list.
     */
    const search = async (q) => {
        try {
            const url = '../api/tickets/search_linkable_assets.php?ticket_id=' + ticketId +
                        '&q=' + encodeURIComponent(q);
            const res  = await fetch(url);
            const data = await res.json();
            if (!data.success) { current = []; firstOtherIdx = -1; renderResults(); return; }
            const mine   = data.requester || [];
            const others = data.others || [];
            current       = mine.concat(others);
            firstOtherIdx = others.length ? mine.length : -1;
            assetAcHighlightedIdx = -1;
            renderResults();
        } catch (e) { /* silent */ }
    };

    /** Links the chosen asset to the ticket, closes the picker and reloads the equipment pills. */
    const pick = async (r) => {
        try {
            const res = await fetch('../api/tickets/save_ticket_asset.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ ticket_id: ticketId, asset_id: r.asset_id })
            });
            const data = await res.json();
            if (!data.success) throw new Error(data.error || 'Link failed');
            const name = assetDisplayName(r);
            if (data.already_linked) {
                showToast(t('tickets.assets.already_linked', { name }), 'error');
            } else {
                showToast(t('tickets.assets.linked_toast', { name }), 'success');
            }
            close();
            await loadTicketAssets(ticketId);
        } catch (err) {
            showToast('Error: ' + err.message, 'error');
        }
    };

    input.oninput = () => {
        if (assetAcTimer) clearTimeout(assetAcTimer);
        assetAcTimer = setTimeout(() => search(input.value.trim()), 200);
    };

    input.onkeydown = e => {
        if (!results.classList.contains('active')) return;
        if (e.key === 'ArrowDown') { e.preventDefault(); assetAcHighlightedIdx = Math.min(current.length - 1, assetAcHighlightedIdx + 1); renderResults(); }
        else if (e.key === 'ArrowUp') { e.preventDefault(); assetAcHighlightedIdx = Math.max(0, assetAcHighlightedIdx - 1); renderResults(); }
        else if (e.key === 'Enter' && assetAcHighlightedIdx >= 0) { e.preventDefault(); pick(current[assetAcHighlightedIdx]); }
        else if (e.key === 'Escape') { close(); }
    };

    // Show the requester's own equipment straight away, before anything is typed.
    search('');
}

/** Asks, then unlinks an asset from the ticket and reloads the equipment pills. */
async function removeTicketAsset(ev, linkId, ticketId) {
    ev.preventDefault();
    ev.stopPropagation();
    if (!(await showConfirm({ title: 'Confirm', message: t('tickets.assets.unlink_confirm'), okLabel: 'OK', okClass: 'primary' }))) return;
    try {
        const res = await fetch('../api/tickets/delete_ticket_asset.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ link_id: linkId })
        });
        const data = await res.json();
        if (!data.success) throw new Error(data.error || 'Unlink failed');
        showToast(t('tickets.assets.unlinked_toast'), 'success');
        await loadTicketAssets(ticketId);
    } catch (err) {
        showToast('Error: ' + err.message, 'error');
    }
}

// Load notes for a ticket
async function loadNotes(ticketId) {
    const isCurrent = ticketReadGuard(ticketId);
    try {
        const response = await fetch(`${API_BASE}get_notes.php?ticket_id=${ticketId}`);
        const data = await response.json();
        if (!isCurrent()) return;

        if (!data.success) throw new Error('Note lookup failed');
        window.TicketWorkspace?.setSectionState(ticketId, 'conversation', 'ready', null, 'notes');
        if (data.success) {
            currentNotes = data.notes;
            convPhotosNotes = !!data.photos;
            renderNotes();
        }
    } catch (error) {
        if (!isCurrent()) return;
        console.error('Error loading notes:', error);
        window.TicketWorkspace?.setSectionState(ticketId, 'conversation', 'error', null, 'notes');
    }
}

// Load attachments for a ticket
async function loadTicketAttachments(ticketId) {
    const isCurrent = ticketReadGuard(ticketId);
    try {
        const response = await fetch(`${API_BASE}get_ticket_attachments.php?ticket_id=${ticketId}`);
        const data = await response.json();
        if (!isCurrent()) return;
        if (!data.success) throw new Error('Ticket section lookup failed');
        window.TicketWorkspace?.setSectionState(ticketId, 'conversation', 'ready', null, 'attachments');

        if (data.success) {
            ticketAttachments = data.attachments;
            renderAttachmentInfoBar();
        }
    } catch (error) {
        if (!isCurrent()) return;
        if (window.TicketWorkspace?.isActive()) {
            TicketWorkspace.setSectionState(ticketId, 'conversation', 'error', null, 'attachments');
            return;
        }
        console.error('Error loading attachments:', error);
    }
}

// Render the attachment info bar
function renderAttachmentInfoBar() {
    const infoBar = document.getElementById('attachmentInfoBar');
    if (!infoBar) return;

    if (ticketAttachments.length > 0) {
        const regularCount = ticketAttachments.filter(a => !a.is_inline).length;
        const inlineCount = ticketAttachments.filter(a => a.is_inline).length;

        const regularPhrase = t(regularCount === 1 ? 'tickets.reading_pane.attach_one' : 'tickets.reading_pane.attach_many', { count: regularCount });
        let message = '';
        if (regularCount > 0 && inlineCount > 0) {
            message = `${regularPhrase} ${t('tickets.reading_pane.attach_inline_suffix', { count: inlineCount })}`;
        } else if (regularCount > 0) {
            message = regularPhrase;
        } else {
            message = t(inlineCount === 1 ? 'tickets.reading_pane.attach_inline_one' : 'tickets.reading_pane.attach_inline_many', { count: inlineCount });
        }

        infoBar.style.display = 'block';
        infoBar.innerHTML = `
            <span>${escapeHtml(t('tickets.reading_pane.attach_bar', { message: message }))}</span>
        `;
    } else {
        infoBar.style.display = 'none';
    }
}

// A stored UTC timestamp in the analyst's zone and chosen format.
//
// This used to hardcode DD/MM/YYYY HH:MM (hence the name). That was one of the
// 67 places behind GH #105 — the whole point of the setting is that DD/MM/YYYY
// is a preference, not a fact, so it now renders like every other date.
function formatDateDMY(dateStr) {
    if (!dateStr) return '';
    const date = parseUTCDate(dateStr);
    if (!date) return '';
    return fmtDateTime(date);
}

// Show attachment list modal
function showAttachmentList() {
    if (ticketAttachments.length === 0) return;

    // A "send to the issue" action, but only when this ticket actually has a
    // linked issue — otherwise the column is a promise the ticket cannot keep.
    // Inline images are excluded for the same reason they are excluded from
    // escalation: they are signatures and tracking pixels, not evidence.
    const trackerLink = (currentEmail && (currentEmail.tracker_links || [])[0]) || null;
    const canSend = !!trackerLink;
    // GH #303: Save to Files on each attachment (not inline images - signatures and pixels)
    const canSave = !!window.TICKET_SAVE_TO_FILES && !!window.SaveToFiles;

    const tableHtml = `
        <table class="attachment-modal-table">
            <thead>
                <tr>
                    <th>${escapeHtml(t('tickets.reading_pane.attach_col_from'))}</th>
                    <th>${escapeHtml(t('tickets.reading_pane.attach_col_datetime'))}</th>
                    <th>${escapeHtml(t('tickets.reading_pane.attach_col_filename'))}</th>
                    <th>${escapeHtml(t('tickets.reading_pane.attach_col_size'))}</th>
                    <th>${escapeHtml(t('tickets.reading_pane.attach_col_type'))}</th>
                    ${canSend ? `<th></th>` : ''}
                    ${canSave ? `<th></th>` : ''}
                </tr>
            </thead>
            <tbody>
                ${ticketAttachments.map(att => `
                    <tr class="attachment-row">
                        <td onclick="openAttachment(${att.id})" title="${escapeHtml(t('tickets.reading_pane.attach_click_download'))}">${escapeHtml(att.from_name || att.from_address || '')}</td>
                        <td onclick="openAttachment(${att.id})">${formatDateDMY(att.received_datetime)}</td>
                        <td onclick="openAttachment(${att.id})">
                            <span class="attachment-icon">${getFileIcon(att.filename)}</span>
                            ${escapeHtml(att.filename)}
                        </td>
                        <td onclick="openAttachment(${att.id})">${formatFileSize(att.file_size || 0)}</td>
                        <td onclick="openAttachment(${att.id})">${att.is_inline ? `<span class="inline-badge">${escapeHtml(t('tickets.reading_pane.attach_inline_badge'))}</span>` : ''}</td>
                        ${canSend ? `<td style="text-align:right;white-space:nowrap;">${
                            att.is_inline ? '' :
                            `<button class="att-send-btn" data-att="${att.id}" data-link="${trackerLink.id}"
                                     data-name="${escapeHtml(att.filename)}" data-issue="${escapeHtml(trackerLink.external_key || '')}"
                                     onclick="sendAttachmentToTracker(this)">${
                                escapeHtml(t('tickets.tracker.attach_send_btn').replace('{issue}', trackerLink.external_key || ''))
                            }</button>`
                        }</td>` : ''}
                        ${canSave ? `<td style="text-align:right;white-space:nowrap;">${att.is_inline ? '' :
                            `<button type="button" class="stf-save-btn" onclick="event.stopPropagation(); window.SaveToFiles.open({ source: 'email_attachment', id: ${att.id}, name: ${jsArg(att.filename)}, ticket: true })">${escapeHtml(t('tickets.reading_pane.attach_save_to_files'))}</button>`
                        }</td>` : ''}
                    </tr>
                `).join('')}
            </tbody>
        </table>
    `;

    // Inline previews for media that browsers can render directly (images, audio,
    // video) — so the analyst doesn't have to download then open. Everything still
    // appears in the table below for download.
    const previewable = ticketAttachments.filter(a => /^(image|audio|video)\//i.test(a.content_type || ''));
    const previewsHtml = previewable.length ? `
        <div class="attachment-previews">
            ${previewable.map(att => {
                const url = `${API_BASE}get_attachment.php?id=${att.id}`;
                const ct = (att.content_type || '').toLowerCase();
                let media;
                if (ct.startsWith('image/')) {
                    media = `<img src="${url}" alt="${escapeHtml(att.filename)}" class="att-preview-media" loading="lazy" onclick="openAttachment(${att.id})" title="${escapeHtml(t('tickets.reading_pane.attach_click_fullsize'))}">`;
                } else if (ct.startsWith('audio/')) {
                    media = `<audio controls preload="none" src="${url}" class="att-preview-audio"></audio>`;
                } else {
                    media = `<video controls preload="metadata" src="${url}" class="att-preview-media"></video>`;
                }
                return `<figure class="att-preview-card">${media}<figcaption>${escapeHtml(att.filename)}</figcaption></figure>`;
            }).join('')}
        </div>` : '';

    // Create modal
    const modal = document.createElement('div');
    modal.className = 'modal-overlay';
    modal.id = 'attachmentListModal';
    modal.innerHTML = `
        <div class="modal-content attachment-list-modal">
            <button class="modal-close-top" onclick="closeAttachmentListModal()">&times;</button>
            <div class="modal-header">
                ${ticketMenuIsSheet()
                    // Phone: word and ticket number on two lines (reuses the
                    // reply modal's already-translated "Attachments").
                    ? `<h3>${escapeHtml(t('tickets.reply_modal.attachments'))}<span class="att-modal-ref">${escapeHtml(currentEmail.ticket_number || '')}</span></h3>`
                    : `<h3>${escapeHtml(t('tickets.reading_pane.attach_modal_title', { ref: currentEmail.ticket_number }))}</h3>`}
            </div>
            <div class="modal-body">
                ${ticketMenuIsSheet() ? attachmentCardsHtml(trackerLink) : previewsHtml + tableHtml}
            </div>
        </div>
    `;

    document.body.appendChild(modal);
}

// Phone-only body for the attachment list: no table (six columns cannot fit a
// phone), one full-width card per attachment instead - the preview when the
// browser can show one, then the filename and every column the table had as
// label/value lines. Tapping the details downloads, as a table row does.
// Desktop never calls this (showAttachmentList gates on ticketMenuIsSheet).
function attachmentCardsHtml(trackerLink) {
    /** Returns one label/value line for an attachment card, or nothing when the value is empty. */
    const line = (label, value) => value ? `<div class="att-card-line">
        <span class="att-card-k">${escapeHtml(label)}</span><span class="att-card-v">${value}</span></div>` : '';
    return `<div class="att-cards">${ticketAttachments.map(att => {
        const url = `${API_BASE}get_attachment.php?id=${att.id}`;
        const ct = (att.content_type || '').toLowerCase();
        let media = '';
        if (ct.startsWith('image/')) {
            media = `<img src="${url}" alt="${escapeHtml(att.filename)}" class="att-card-media" loading="lazy" onclick="openAttachment(${att.id})" title="${escapeHtml(t('tickets.reading_pane.attach_click_fullsize'))}">`;
        } else if (ct.startsWith('audio/')) {
            media = `<audio controls preload="none" src="${url}" class="att-card-audio"></audio>`;
        } else if (ct.startsWith('video/')) {
            media = `<video controls preload="metadata" src="${url}" class="att-card-media"></video>`;
        }
        const send = (trackerLink && !att.is_inline)
            ? `<button class="att-send-btn" data-att="${att.id}" data-link="${trackerLink.id}"
                       data-name="${escapeHtml(att.filename)}" data-issue="${escapeHtml(trackerLink.external_key || '')}"
                       onclick="sendAttachmentToTracker(this)">${
                    escapeHtml(t('tickets.tracker.attach_send_btn').replace('{issue}', trackerLink.external_key || ''))
                }</button>`
            : '';
        return `<div class="att-card">
            ${media}
            <div class="att-card-info" onclick="openAttachment(${att.id})" title="${escapeHtml(t('tickets.reading_pane.attach_click_download'))}">
                <div class="att-card-name"><span class="attachment-icon">${getFileIcon(att.filename)}</span>${escapeHtml(att.filename)}${
                    att.is_inline ? ` <span class="inline-badge">${escapeHtml(t('tickets.reading_pane.attach_inline_badge'))}</span>` : ''}</div>
                ${line(t('tickets.reading_pane.attach_col_from'), escapeHtml(att.from_name || att.from_address || ''))}
                ${line(t('tickets.reading_pane.attach_col_datetime'), escapeHtml(formatDateDMY(att.received_datetime)))}
                ${line(t('tickets.reading_pane.attach_col_size'), escapeHtml(formatFileSize(att.file_size || 0)))}
            </div>
            ${send}
        </div>`;
    }).join('')}</div>`;
}

// Close attachment list modal
function closeAttachmentListModal() {
    const modal = document.getElementById('attachmentListModal');
    if (modal) {
        modal.remove();
    }
}

/**
 * Send one attachment up to the issue this ticket is linked to.
 *
 * ⚠️ Confirms first. This is a one-way door into a system we do not control —
 * the file cannot be unsent and anyone with access to that project can read it.
 * The same reason the escalate modal previews the description before raising.
 */
async function sendAttachmentToTracker(btn) {
    const name  = btn.getAttribute('data-name');
    const issue = btn.getAttribute('data-issue');

    // 🔴 Same bug as System → Authentication's delete, found in the same sweep:
    // showConfirm() takes an OPTIONS OBJECT, and passing (message, title)
    // positionally meant `opts.message` was undefined — so this dialogue asked
    // you to send a file to an external tracker and told you neither which file
    // nor which issue. Nobody reported it, which is what an empty dialogue with
    // a working OK button gets you.
    const ok = await showConfirm({
        title:   t('tickets.tracker.attach_send_title'),
        message: t('tickets.tracker.attach_send_confirm').replace('{file}', name).replace('{issue}', issue)
    });
    if (!ok) return;

    btn.disabled = true;
    const original = btn.textContent;
    btn.textContent = t('tickets.tracker.attach_sending');

    try {
        const r = await fetch('../api/integrations/send_attachment.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({
                attachment_id: parseInt(btn.getAttribute('data-att'), 10),
                link_id:       parseInt(btn.getAttribute('data-link'), 10)
            })
        });
        const j = await r.json();
        if (j.success) {
            // Left visibly done rather than reset: it stops a second analyst
            // sending the same file again, and the note on the ticket says so too.
            btn.textContent = t('tickets.tracker.attach_sent');
            showToast(t('tickets.tracker.attach_sent_toast').replace('{file}', name).replace('{issue}', j.issue || issue), 'success');
            loadNotes(currentEmail.id);
        } else {
            btn.disabled = false;
            btn.textContent = original;
            showToast(j.error || t('tickets.tracker.attach_send_failed'), 'error');
        }
    } catch (e) {
        btn.disabled = false;
        btn.textContent = original;
        showToast(t('tickets.tracker.attach_send_failed'), 'error');
    }
}

// Open an attachment. Anything the Files viewer can show - pictures, PDFs, Word,
// spreadsheets and CSV, text and code (as text, never as markup), audio and video -
// opens in it, in a floating window over the ticket (GH #303, from pappas81: "a
// window appears inside the browser with the preview and the ability to download");
// anything else opens in a new tab, which downloads it. Not zip files: the viewer's
// zip browser reports each entry to Files' audit, which an email attachment is not
// part of. The address is get_attachment.php, so the ticket's access check is unchanged.
const ATTACHMENT_NO_VIEWER_RE = /\.(zip|svg)$/i;
function openAttachment(attachmentId) {
    const url = `${API_BASE}get_attachment.php?id=${attachmentId}`;
    const att = (ticketAttachments || []).find(a => Number(a.id) === Number(attachmentId));
    if (att && !ATTACHMENT_NO_VIEWER_RE.test(att.filename || '') && window.FilesViewer && window.FilesViewer.openUrl) {
        // openUrl decides by the file NAME (and never shows SVG); null = not a kind it shows.
        if (window.FilesViewer.openUrl({ name: att.filename, src: url, downloadUrl: url, size: att.file_size || 0 })) return;
    }
    window.open(url, '_blank');
}

// Render notes
function renderNotes() {
    const container = document.getElementById('notesContainer');

    if (!currentNotes || currentNotes.length === 0) {
        container.innerHTML = '';
        return;
    }

    let html = '<div class="notes-section"><div class="notes-header">Notes</div>';

    currentNotes.forEach(note => {
        // A note imported from an external issue tracker has no analyst author.
        // The API attributes it to the connection ("Jira") and sets `source`; the
        // note text itself names the issue and the person who wrote it there.
        const external = note.source ? ' note-item-external' : '';
        // ⚠️ Never show a note with no author at all, and never hide one. Deleting
        // an analyst reassigns nothing, so their notes outlive them — saying
        // "Former analyst" keeps the ticket's history readable and honest.
        let author = note.analyst_name;
        if (!author) {
            author = note.author_kind === 'system'
                ? t('tickets.note_author.system')
                : t('tickets.note_author.former');
        }
        // GH #626: a deleted note keeps its place - who removed it and when, nothing more.
        if (note.deleted_at) {
            html += `
            <div class="note-item note-item-deleted">
                <div class="note-header">
                    <span class="note-author">${convPhotosNotes ? convAvatarHtml(note.author_photo, author) : ''}${escapeHtml(author)}</span>
                    <span>${formatDateTime(note.created_datetime)}</span>
                </div>
                ${entryDeletedHtml(note)}
            </div>`;
            return;
        }
        // Files attached to this note (discussion #69). A file is a download
        // link; a DMS entry is a link out. Both go through the documents block's
        // own endpoints, so the permission check happens server-side on every
        // click rather than being implied by the row being on screen.
        // A picture pasted into the note is drawn where it sits (GH #224), opens
        // in the same viewer window as the note's files, and is left out of the
        // file list below so it is not shown twice.
        const body = window.NoteImages.render(note.note_text, note.documents || [], {
            url: d => '../api/documents/download.php?id=' + encodeURIComponent(d.id),
            attrs: (d, name) => `data-view-file="${escapeHtml(name)}" data-size="${Number(d.size_bytes) || 0}"`
        });
        const listed = (note.documents || []).filter(d => !body.used[String(d.id)]);
        let files = '';
        if (listed.length) {
            files = '<div class="note-file-list">' + listed.map(d => {
                // GH #303: a file in Files - no link and no name for someone who cannot open its
                // folder; for anyone else it opens through Files (download.php sends it to files/?item=).
                if (d.kind === 'files' && !d.files_access) {
                    return `<span class="note-file note-file-noaccess">${escapeHtml(t(d.files_gone ? 'tickets.notes.files_gone' : 'tickets.notes.files_no_access'))}</span>`;
                }
                const href = d.kind === 'link'
                    ? safeExternalUrl(d.external_url)
                    : '../api/documents/download.php?id=' + encodeURIComponent(d.id);
                if (!href) return '';
                const name = d.original_name || d.title || '';
                // GH #303: Save to Files on a stored file (not a web link, not a Files link)
                const saveBtn = d.kind === 'file' && window.TICKET_SAVE_TO_FILES && window.SaveToFiles
                    ? `<button type="button" class="stf-save-btn" onclick="event.preventDefault(); event.stopPropagation(); window.SaveToFiles.open({ source: 'document', id: ${Number(d.id)}, name: ${jsArg(name)}, ticket: true })">${escapeHtml(t('tickets.reading_pane.attach_save_to_files'))}</button>`
                    : '';
                const size = d.kind === 'file' ? noteFileSize(d.size_bytes) : '';
                // GH #226: a picture or PDF opens in a floating window over the ticket
                // (the Files viewer) - followed as a plain link a picture REPLACED the
                // Tickets page, with no way back but Back, which left the ticket too.
                // GH #333: the same rule as the ticket's attachments (ATTACHMENT_NO_VIEWER_RE) - a
                // note's Word file, spreadsheet or text file previews too; the viewer still decides
                // by name, and anything it cannot show downloads as before.
                const inViewer = d.kind === 'file' && !ATTACHMENT_NO_VIEWER_RE.test(name);
                return `<span class="note-file-wrap"><a class="note-file" href="${escapeHtml(href)}" ${d.kind === 'files' && d.files_item_id_open ? `data-open-files="${Number(d.files_item_id_open)}"` : ''}
                           ${d.kind === 'link' || d.kind === 'files' ? 'target="_blank" rel="noopener noreferrer"' : ''}
                           ${inViewer ? `data-view-file="${escapeHtml(name)}" data-size="${Number(d.size_bytes) || 0}"` : ''}
                           title="${escapeHtml(name)}">
                            <span class="note-file-name">${escapeHtml(name)}</span>
                            <span class="note-file-size">${escapeHtml(d.kind === 'files' ? t('tickets.notes.in_files') : size)}</span>
                        </a>${saveBtn}</span>`;
            }).join('') + '</div>';
        }

        // Who can see this note (discussion #103). Until now a ticket's history
        // gave no way to tell an internal remark from something the requester
        // can read, which makes a mixed thread impossible to audit after the
        // fact. BOTH states carry a label: if only shared notes were marked,
        // "no label" would have to mean internal, and any note kind added later
        // would silently inherit that meaning.
        //
        // A note imported from a tracker is neither — it is not ours to describe
        // as internal or shared — so it gets no visibility label at all.
        const isShared = note.is_internal === false;
        const visClass = note.source ? '' : (isShared ? ' note-item-shared' : ' note-item-internal');
        const visBadge = note.source ? '' : `
                    <span class="note-visibility ${isShared ? 'is-shared' : 'is-internal'}"
                          title="${escapeHtml(t(isShared ? 'tickets.note_visibility.shared_title'
                                                        : 'tickets.note_visibility.internal_title'))}">
                        ${escapeHtml(t(isShared ? 'tickets.note_visibility.shared'
                                                : 'tickets.note_visibility.internal'))}
                    </span>`;

        html += `
            <div class="note-item${external}${visClass}">
                <div class="note-header">
                    <span class="note-author">${convPhotosNotes ? convAvatarHtml(note.author_photo, author) : ''}${escapeHtml(author)}${visBadge}</span>
                    <span>${entryEditedHtml(note)}${formatDateTime(note.created_datetime)}</span>
                </div>
                <div class="note-text">${body.html}</div>
                ${files}
                ${entryActionsHtml('note', note)}
            </div>
        `;
    });

    html += '</div>';
    container.innerHTML = html;
    if (!container.dataset.imageViewer) {
        container.dataset.imageViewer = '1';
        container.addEventListener('click', openNoteFile);
    }
    if (typeof styleSopResponsesInNotes === 'function') styleSopResponsesInNotes();
}

// TRAP: a note's files and the ticket's attachments must open by the SAME rule. Notes
// stayed on pictures and PDFs (GH #226) after #303 widened attachments to everything the
// viewer shows, so a CSV attached to a note downloaded while the same CSV as an attachment
// previewed (GH #333). Both use ATTACHMENT_NO_VIEWER_RE now (not zip, not svg - SVG can
// carry script).

// A click on a note's file (GH #226, #333): open it in a floating window - drag
// it, resize it, close it with Close or Escape - instead of following the link. The
// link stays a real link, so Ctrl/middle-click still opens it in a new tab, and
// the address is the same download.php, so the permission check is unchanged.
function openNoteFile(ev) {
    // GH #303: a file in Files opens in the page, through view.php (its permissions, View only, watermark)
    const fl = ev.target.closest('a.note-file[data-open-files]');
    if (fl && ev.button === 0 && !(ev.ctrlKey || ev.metaKey || ev.shiftKey || ev.altKey) && window.FilesViewer && window.FilesViewer.openItem) {
        ev.preventDefault();
        const href = fl.getAttribute('href');
        window.FilesViewer.openItem(Number(fl.dataset.openFiles)).catch(() => window.open(href, '_blank'));
        return;
    }
    const a = ev.target.closest('a.note-file[data-view-file], a.note-inline-image[data-view-file]');
    if (!a || ev.button !== 0 || ev.ctrlKey || ev.metaKey || ev.shiftKey || ev.altKey) return;
    if (!window.FilesViewer || !window.FilesViewer.openUrl) return;
    const href = a.getAttribute('href');
    const w = window.FilesViewer.openUrl({
        name: a.dataset.viewFile, src: href, downloadUrl: href, size: Number(a.dataset.size) || 0
    });
    if (w) ev.preventDefault();
}

// ===== Files chosen for the note being written (discussion #69) =============
// Held in the browser, never uploaded, until the note exists. A note has no id
// until it is saved, and uploading first would leave a file on disk every time
// somebody attached one and then closed the box. Cleared whenever the modal
// opens, so a file abandoned last time cannot ride along on the next note.
let pendingNoteFiles = [];

// A DMS entry's URL is typed by an analyst, so it reaches here as data and must
// never become an href on trust — `javascript:` in that box would otherwise run
// on every colleague who opens the ticket. Same allowlist rule as safeHref() in
// documents.js, restated rather than shared because it is one regex and the
// alternative is a cross-module util contract for two lines.
function safeExternalUrl(url) {
    return /^https?:\/\//i.test(String(url || '')) ? String(url) : '';
}

// ⚠️ formatFileSize() already exists at the top of this file and is used for
// email attachments. Reused deliberately — a second one here would mean the same
// file reported a different size in two places on the same screen. It returns
// 'NaN undefined' for a null size, so callers guard rather than it being changed
// under the code that already depends on it.
function noteFileSize(bytes) {
    return (bytes === null || bytes === undefined) ? '' : formatFileSize(bytes);
}

// Paint the chosen-files list in the modal. Rebuilt wholesale rather than
// patched: the list is tiny and an index-based remove has to stay in step with
// the array it indexes into.
function renderPendingNoteFiles() {
    const list = document.getElementById('noteFileList');
    if (!list) return;
    list.innerHTML = pendingNoteFiles.map((f, i) => `
        <span class="note-file">
            <span class="note-file-name">${escapeHtml(f.name)}</span>
            <span class="note-file-size">${escapeHtml(noteFileSize(f.size))}</span>
            <button type="button" class="note-file-remove" data-idx="${i}"
                    title="${escapeHtml(t('tickets.note_modal.remove_file'))}"
                    aria-label="${escapeHtml(t('tickets.note_modal.remove_file'))}">&times;</button>
        </span>
    `).join('') + pendingNoteFromFiles.map((f, i) => `
        <span class="note-file">
            <span class="note-file-name">${escapeHtml(f.name)}</span>
            <span class="note-file-size">${escapeHtml(t(f.how === 'copy' ? 'tickets.note_modal.from_files_as_copy' : 'tickets.note_modal.from_files_as_link'))}</span>
            <button type="button" class="note-file-remove" data-fidx="${i}"
                    title="${escapeHtml(t('tickets.note_modal.remove_file'))}"
                    aria-label="${escapeHtml(t('tickets.note_modal.remove_file'))}">&times;</button>
        </span>
    `).join('');
}

// ===== From Files on a note (GH #303) =======================================
// A file already in Files, attached to the note once it is saved - as a link (opened
// through Files, under its folder's permissions, never shown in the portal) or a copy,
// as Files -> Settings -> Sharing allows. Searched with the Documents panel's own
// find.php (which only returns files in folders the person can open); attached with
// its attach.php, which checks everything again.
let pendingNoteFromFiles = [];
let noteFromFilesTimer = null;

/**
 * From Files: a draggable window like a file dialog - folders on the left, files on the
 * right, a search, Link / Copy (assets/js/files-picker.js). The pick joins the note's files
 * and is attached when the note is saved.
 */
// GH #467: an article in a note. The caret is remembered when the box opens (typing in
// the search box moves the focus away) and the article goes back in at that spot.
let noteArticleRange = null;
let noteArticleTimer = null;

/** Opens or closes the note's article search. */
function toggleNoteArticlePicker() {
    const box = document.getElementById('noteArticlePicker');
    if (!box || !currentEmail) return;
    if (!box.hidden) { box.hidden = true; return; }
    const ed = document.getElementById('noteText');
    const sel = window.getSelection();
    noteArticleRange = sel && sel.rangeCount && ed && ed.contains(sel.getRangeAt(0).commonAncestorContainer) ? sel.getRangeAt(0).cloneRange() : null;
    box.hidden = false;
    const input = document.getElementById('noteArticleSearch');
    if (!input.dataset.wired) {
        input.dataset.wired = '1';
        input.addEventListener('input', () => { clearTimeout(noteArticleTimer); noteArticleTimer = setTimeout(searchNoteArticles, 200); });
        input.addEventListener('keydown', e => { if (e.key === 'Escape') { e.stopPropagation(); box.hidden = true; } });
    }
    input.focus();
    searchNoteArticles();
}

/** A shared note goes to the requester, so it offers what they can read, with the portal address. */
async function searchNoteArticles() {
    const out = document.getElementById('noteArticleResults');
    if (!out || !currentEmail) return;
    const forWho = document.getElementById('noteShared')?.checked ? 'requester' : 'analyst';
    const q = document.getElementById('noteArticleSearch').value.trim();
    try {
        const data = await (await fetch(API_BASE + 'ticket_articles.php?pick=1&for=' + forWho + '&ticket_id=' + encodeURIComponent(currentEmail.ticket_id) + '&q=' + encodeURIComponent(q))).json();
        const list = data.success ? (data.articles || []) : [];
        out.innerHTML = list.length
            ? list.map((a, i) => `<div class="cmdb-picker-result" data-idx="${i}"><span>${escapeHtml(a.title)}</span></div>`).join('')
            : `<div class="cmdb-picker-empty">${escapeHtml(t('tickets.kb_articles.no_matches'))}</div>`;
        out.classList.add('active');
        out.querySelectorAll('.cmdb-picker-result').forEach(el => {
            el.addEventListener('mousedown', e => { e.preventDefault(); insertNoteArticle(list[parseInt(el.dataset.idx, 10)]); });
        });
    } catch (e) { out.innerHTML = ''; }
}

/** Puts "Title - address" into the note where the caret was; saving the note records the article. */
function insertNoteArticle(a) {
    if (!a) return;
    const ed = document.getElementById('noteText');
    document.getElementById('noteArticlePicker').hidden = true;
    ed.focus();
    const sel = window.getSelection();
    if (noteArticleRange) { sel.removeAllRanges(); sel.addRange(noteArticleRange); }
    else { const r = document.createRange(); r.selectNodeContents(ed); r.collapse(false); sel.removeAllRanges(); sel.addRange(r); }
    const text = a.title + ' - ' + a.url + ' ';
    if (!document.execCommand('insertText', false, text)) ed.appendChild(document.createTextNode(text));
    ed.dispatchEvent(new Event('input', { bubbles: true }));
}

/* The note dialog's Attach menu (Ed, 30 Dec 2026): From Computer and From Files in
   one button on the toolbar. With only From Computer available (no Files access)
   the button opens the file chooser straight away - one click, as before. */
function toggleNoteAttachMenu(e) {
    if (e) e.stopPropagation();
    const menu = document.getElementById('noteAttachMenu');
    const btn = document.getElementById('noteAttachMenuBtn');
    const fromFiles = document.getElementById('noteFromFilesBtn');
    if (!menu || !btn) return;
    if (!fromFiles || fromFiles.hidden) { document.getElementById('noteFileInput').click(); return; }
    const open = menu.hidden;
    menu.hidden = !open;
    btn.setAttribute('aria-expanded', open ? 'true' : 'false');
}
function closeNoteAttachMenu() {
    const menu = document.getElementById('noteAttachMenu');
    if (menu) menu.hidden = true;
    const btn = document.getElementById('noteAttachMenuBtn');
    if (btn) btn.setAttribute('aria-expanded', 'false');
}
/** The (i) beside Share with the requester shows or hides what sharing means. */
function toggleNoteShareInfo() {
    const hint = document.getElementById('noteSharedHint');
    const btn = document.getElementById('noteShareInfo');
    if (!hint || !btn) return;
    const open = !hint.classList.contains('is-open');
    hint.classList.toggle('is-open', open);
    btn.setAttribute('aria-expanded', open ? 'true' : 'false');
}
document.addEventListener('click', function (e) {
    if (!e.target.closest || e.target.closest('.note-attach')) return;
    closeNoteAttachMenu();
});

function toggleNoteFromFiles() {
    if (!window.FilesPicker || !currentEmail) return;
    window.FilesPicker.open({
        mode: window.TICKET_FILES_ATTACH_MODE || 'link',
        parentType: 'ticket', parentId: Number(currentEmail.ticket_id),
        onPick: (itemId, how, name) => addNoteFromFiles(itemId, how, name)
    });
}

/** Searches Files for the From Files box (two letters or more). */
function searchNoteFromFiles(q) {
    const out = document.getElementById('noteFromFilesResults');
    if (!out || !currentEmail) return;
    if (q.trim().length < 2) { out.innerHTML = ''; return; }
    fetch(`../api/documents/find.php?q=${encodeURIComponent(q)}&parent_type=ticket&parent_id=${Number(currentEmail.ticket_id)}`, { credentials: 'same-origin' })
        .then(r => r.json())
        .then(d => {
            const files = (d && d.files) || [];
            if (!files.length) { out.innerHTML = `<div class="note-from-files-none">${escapeHtml(t('tickets.note_modal.from_files_none'))}</div>`; return; }
            out.innerHTML = files.map(f => `
                <div class="note-from-files-row">
                    <span class="note-from-files-name">${escapeHtml(f.name)}</span>
                    <span class="note-from-files-path">${escapeHtml(f.path)}</span>
                    ${f.can_link ? `<button type="button" class="stf-save-btn" onclick="addNoteFromFiles(${Number(f.item_id)}, 'link', ${jsArg(f.name)})">${escapeHtml(t('tickets.note_modal.from_files_link'))}</button>` : ''}
                    ${f.can_copy ? `<button type="button" class="stf-save-btn" onclick="addNoteFromFiles(${Number(f.item_id)}, 'copy', ${jsArg(f.name)})">${escapeHtml(t('tickets.note_modal.from_files_copy'))}</button>` : ''}
                </div>`).join('');
        })
        .catch(() => { out.innerHTML = ''; });
}

/** Adds a Files pick to the note's files - attached when the note is saved. */
function addNoteFromFiles(itemId, how, name) {
    if (!pendingNoteFromFiles.some(f => f.item_id === itemId && f.how === how)) pendingNoteFromFiles.push({ item_id: itemId, how: how, name: name });
    renderPendingNoteFiles();
}

// Files on a note work whether or not the note is shared. They did NOT before
// discussion #103: the portal had no way to hand a document back, so the Attach
// button hid itself when Share was ticked and saveNote() asked before discarding
// anything already chosen. api/self-service/get_document.php removed that
// limitation, and syncNoteAttachVisibility() went with it - there is no longer a
// rule for it to enforce.

// Both editor modes pin the ticket they opened on until the save finishes.
let noteDraft = null;

function openNoteModal(edit = null) {
    if (noteDraft || !currentEmail) return;
    noteDraft = { ticketId: currentEmail.ticket_id, id: edit ? edit.id : null, saving: false };
    document.getElementById('noteModalTitle').textContent = t(edit ? 'tickets.entries.edit_note_title' : 'tickets.note_modal.title');
    const existing = document.getElementById('noteExistingFiles');
    existing.textContent = '';
    if (edit) {
        noteEditor().load(edit.text, edit.documents, d => '../api/documents/download.php?id=' + encodeURIComponent(d.id));
        // Removing a picture from the text leaves it attached. Show every
        // existing file, including those currently embedded, without a delete action.
        for (const doc of edit.documents) {
            const item = document.createElement('span');
            item.className = 'note-file';
            item.textContent = doc.kind === 'files' && !doc.files_access
                ? t(doc.files_gone ? 'tickets.notes.files_gone' : 'tickets.notes.files_no_access')
                : (doc.original_name || doc.title || '');
            existing.appendChild(item);
        }
    } else {
        noteEditor().clear();
    }
    existing.hidden = !existing.childElementCount;
    pendingNoteFiles = [];
    pendingNoteFromFiles = [];   // GH #303
    renderPendingNoteFiles();
    const fromBtn = document.getElementById('noteFromFilesBtn');
    if (fromBtn) fromBtn.hidden = !window.TICKET_SAVE_TO_FILES;
    const fromBox = document.getElementById('noteFromFiles');
    if (fromBox) { fromBox.hidden = true; document.getElementById('noteFromFilesQ').value = ''; document.getElementById('noteFromFilesResults').innerHTML = ''; }
    const fileInput = document.getElementById('noteFileInput');
    if (fileInput) fileInput.value = '';
    const fromQ = document.getElementById('noteFromFilesQ');
    if (fromQ && !fromQ.dataset.wired) {   // GH #303: wired once, the first time the window opens
        fromQ.dataset.wired = '1';
        fromQ.addEventListener('input', () => { clearTimeout(noteFromFilesTimer); noteFromFilesTimer = setTimeout(() => searchNoteFromFiles(fromQ.value), 250); });
    }

    // Always reset to INTERNAL. Leaving it ticked from a previous note is how
    // somebody shares an internal remark with a customer by accident.
    const shared = document.getElementById('noteShared');
    shared.checked = !!edit && !edit.internal;
    shared.disabled = !!edit;

    // GH #467: the Article button, for analysts with Knowledge; its box starts closed.
    const artBtn = document.getElementById('noteArticleBtn');
    if (artBtn) artBtn.hidden = !ticketModuleOn('knowledge');
    const artBox = document.getElementById('noteArticlePicker');
    if (artBox) { artBox.hidden = true; document.getElementById('noteArticleSearch').value = ''; document.getElementById('noteArticleResults').innerHTML = ''; }

    // If the requester has no mailbox, a shared note is the only way to reach
    // them at all — so say so here rather than leaving them to work it out.
    const hint = document.getElementById('noteSharedHint');
    if (hint) {
        // Same trap as Reply: on a message WE sent, from_address is our own
        // mailbox and is always populated — so testing it directly would say
        // "they can be emailed" about a requester who has no address at all.
        const noMailbox = currentEmail && !correspondentAddress(currentEmail);
        hint.textContent = noMailbox
            ? t('tickets.note_modal.share_hint_no_mailbox')
            : t('tickets.note_modal.share_hint');
        hint.style.color = noMailbox && !edit ? 'var(--warning-text)' : 'var(--text-muted)';
        if (edit) hint.textContent = t(edit.internal ? 'tickets.entries.edit_internal' : 'tickets.entries.edit_shared');
        // TRAP: the hint lives behind the (i) - EXCEPT the no-mailbox warning,
        // which must stay on show: for that requester a shared note is the only
        // way to reach them, and a hidden warning is no warning (30 Dec 2026).
        hint.classList.toggle('is-warning', !!(noMailbox && !edit));
        hint.classList.remove('is-open');
        const info = document.getElementById('noteShareInfo');
        if (info) info.setAttribute('aria-expanded', 'false');
    }
    closeNoteAttachMenu();


    document.getElementById('noteModal').classList.add('active');
    // Ready to type (or paste) straight away (Ed). A frame later, so the modal
    // is displayed - focus on an element still display:none does nothing.
    requestAnimationFrame(() => noteEditor().focus());
    // A note counts as writing too — a colleague should know before they type
    // the same thing (#934).
    setPresenceComposing(true);
}

// ===== Editing and deleting a note or a sent reply (GH #626) =================
// Shown only where the server says can_change (the two Tickets permissions, and only a
// message sent FROM the ticket); the server checks again on every call
// (includes/ticket_entries.php). The text is fetched as stored, never taken from the
// screen: the conversation shows a reply with its quoted history stripped.

/** "Edited by Sam Rivera" on an entry changed since it was saved, or nothing. */
function entryEditedHtml(x) {
    if (!x || !x.edited_at || x.deleted_at) return '';
    return `<span class="entry-edited" title="${escapeHtml(formatDateTime(x.edited_at))}">${escapeHtml(t('tickets.entries.edited', { name: x.edited_by || t('tickets.note_author.former') }))}</span>`;
}

/** The line a deleted entry leaves: who removed it and when. */
function entryDeletedHtml(x) {
    return `<div class="entry-deleted">${escapeHtml(t('tickets.entries.deleted', { name: x.deleted_by || t('tickets.note_author.former'), when: formatDateTime(x.deleted_at) }))}</div>`;
}

/** Edit and Delete under a note the analyst may change. */
function entryActionsHtml(kind, x) {
    if (!x || !x.can_change) return '';
    return `<div class="entry-actions">
        <button type="button" class="entry-action-btn" onclick="editTicketEntry(${jsArg(kind)}, ${Number(x.id)})">${escapeHtml(t('tickets.entries.edit'))}</button>
        <button type="button" class="entry-action-btn" onclick="deleteTicketEntry(${jsArg(kind)}, ${Number(x.id)})">${escapeHtml(t('tickets.entries.delete'))}</button>
    </div>`;
}

let entryEditing = null;   // {kind, id, html}

async function ticketEntryCall(body) {
    const r = await fetch(API_BASE + 'ticket_entry.php', {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(Object.assign({ ticket_id: currentEmail && currentEmail.ticket_id }, body))
    });
    return r.json();
}

/** Open the edit box with the entry's stored text. */
async function editTicketEntry(kind, id) {
    const ticketId = currentEmail && currentEmail.ticket_id;
    let j;
    try { j = await ticketEntryCall({ action: 'get', kind, id }); } catch (e) { j = null; }
    if (!j || !j.success) { showToast((j && j.error) || t('tickets.entries.failed'), 'error'); return; }
    if (!currentEmail || ticketId !== currentEmail.ticket_id) return;
    if (kind === 'note') {
        const note = currentNotes.find(n => Number(n.id) === Number(id));
        if (!note || typeof j.is_internal !== 'boolean') {
            showToast(t('tickets.entries.failed'), 'error');
            return;
        }
        openNoteModal({ id, text: j.text, internal: j.is_internal, documents: note.documents || [] });
        return;
    }
    entryEditing = { kind, id, html: !!j.html };
    document.getElementById('entryEditTitle').textContent = t('tickets.entries.edit_reply_title');
    document.getElementById('entryEditHint').textContent = t('tickets.entries.reply_hint');
    const ta = document.getElementById('entryEditText');
    const wrap = document.getElementById('entryEditHtmlWrap');
    ta.hidden = entryEditing.html;
    wrap.hidden = !entryEditing.html;
    document.getElementById('entryEditModal').classList.add('active');
    if (entryEditing.html) {
        const isDark = (document.documentElement.getAttribute('data-theme-mode') || 'light') === 'dark';
        if (window.tinymce && tinymce.get('entryEditHtml')) tinymce.get('entryEditHtml').remove();
        document.getElementById('entryEditHtml').value = j.text;
        tinymce.init({
            cache_suffix: '?v=' + tinymce.majorVersion + '.' + tinymce.minorVersion,
            selector: '#entryEditHtml', license_key: 'gpl', height: 360, menubar: false,
            skin: isDark ? 'oxide-dark' : 'oxide', content_css: isDark ? 'dark' : 'default',
            plugins: ['lists', 'link', 'table', 'code'],
            toolbar: 'undo redo | bold italic | bullist numlist | link | removeformat | code',
            content_style: 'body { font-family: Segoe UI, Tahoma, Geneva, Verdana, sans-serif; font-size: 14px; } @media (pointer: coarse) { body { font-size: 16px; } }'
        });
    } else {
        ta.value = j.text;
        requestAnimationFrame(() => ta.focus());
    }
}

function closeEntryEdit() {
    document.getElementById('entryEditModal').classList.remove('active');
    if (window.tinymce && tinymce.get('entryEditHtml')) tinymce.get('entryEditHtml').remove();
    entryEditing = null;
}

async function saveEntryEdit() {
    if (!entryEditing) return;
    const { kind, id, html } = entryEditing;
    const text = html ? (tinymce.get('entryEditHtml') ? tinymce.get('entryEditHtml').getContent() : '') : document.getElementById('entryEditText').value;
    const btn = document.getElementById('entryEditSave');
    btn.disabled = true;
    let j;
    try { j = await ticketEntryCall({ action: 'edit', kind, id, text }); } catch (e) { j = null; }
    btn.disabled = false;
    if (!j || !j.success) { showToast((j && j.error) || t('tickets.entries.failed'), 'error'); return; }
    closeEntryEdit();
    showToast(t('tickets.entries.saved'), 'success');
    entryRefresh(kind);
}

/** Delete, once the analyst has confirmed. */
async function deleteTicketEntry(kind, id) {
    const ok = await showConfirm({
        title:   t(kind === 'note' ? 'tickets.entries.delete_note_title' : 'tickets.entries.delete_reply_title'),
        message: t(kind === 'note' ? 'tickets.entries.delete_note_confirm' : 'tickets.entries.delete_reply_confirm'),
        okLabel: t('tickets.entries.delete'), okClass: 'danger'
    });
    if (!ok) return;
    let j;
    try { j = await ticketEntryCall({ action: 'delete', kind, id }); } catch (e) { j = null; }
    if (!j || !j.success) { showToast((j && j.error) || t('tickets.entries.failed'), 'error'); return; }
    showToast(t('tickets.entries.deleted_toast'), 'success');
    entryRefresh(kind);
}

function entryRefresh(kind) {
    if (!currentEmail) return;
    if (kind === 'note') loadNotes(currentEmail.ticket_id);
    else loadCorrespondenceThread(currentEmail.ticket_id);
}

// The note box (GH #224): a screenshot pasted into it lands at the cursor, and
// travels with the note when it is saved. Built once, on first use.
let noteEditorInstance = null;
/** The note box's editor (assets/js/note-images.js), created the first time it is needed. */
function noteEditor() {
    if (!noteEditorInstance) {
        noteEditorInstance = window.NoteImages.attachEditor(document.getElementById('noteText'));
    }
    return noteEditorInstance;
}

// Wire the modal's file controls once, on the elements themselves rather than
// per open — openNoteModal() runs on every note, and re-binding there would add
// a listener each time.
document.addEventListener('DOMContentLoaded', function () {
    const fileInput = document.getElementById('noteFileInput');
    if (fileInput) {
        fileInput.addEventListener('change', function () {
            // Appended, not replaced: picking a second time should add to what
            // you have, which is what "Attach" reads as. Clearing the input
            // afterwards is what lets the same file be re-picked after removal —
            // without it the change event never fires for an unchanged value.
            pendingNoteFiles = pendingNoteFiles.concat(Array.prototype.slice.call(fileInput.files));
            fileInput.value = '';
            renderPendingNoteFiles();
        });
    }
    const list = document.getElementById('noteFileList');
    if (list) {
        list.addEventListener('click', function (e) {
            const btn = e.target.closest('.note-file-remove');
            if (!btn) return;
            if (btn.dataset.fidx !== undefined) pendingNoteFromFiles.splice(parseInt(btn.dataset.fidx, 10), 1);   // GH #303
            else pendingNoteFiles.splice(parseInt(btn.dataset.idx, 10), 1);
            renderPendingNoteFiles();
        });
    }
});

// Close note modal
function closeNoteModal() {
    if (noteDraft && noteDraft.saving) return;
    noteDraft = null;
    noteEditor().clear();
    pendingNoteFiles = [];
    pendingNoteFromFiles = [];
    document.getElementById('noteModal').classList.remove('active');
    setPresenceComposing(false);
}

// Save note
async function saveNote() {
    const draft = noteDraft;
    if (!draft || draft.saving || !currentEmail || currentEmail.ticket_id !== draft.ticketId) return;
    const modal = document.getElementById('noteModal');
    draft.saving = true;
    modal.inert = true;
    try {
        await trackTicketWrite(() => saveNoteNow(draft));
    } finally {
        modal.inert = false;
        draft.saving = false;
    }
}

/** Count the text, pictures and follow-up attachments as one write for the ticket workspace. */
async function saveNoteNow(draft) {
    const box = noteEditor().serialize();
    const noteText = box.text.trim();

    if (!noteText) {
        showToast(window.t('tickets.inbox_ui.please_enter_a_note'), 'error');
        return;
    }

    const isShared = document.getElementById('noteShared').checked;

    // A shared note used to have to DROP its files, and this asked before doing
    // so. The portal can serve them now (discussion #103), so there is nothing
    // to ask and nothing to discard — a shared note's files go to the requester
    // like any other.
    const filesToAttach = pendingNoteFiles;
    const filesFromPicker = pendingNoteFromFiles;

    // Pasted pictures go up WITH the note, in one request (GH #224): the server
    // stores them first, so a refused picture refuses the whole save and the
    // text stays in the box. Without any, the long-standing JSON request.
    // Only a new note sends a visibility choice. Edits cannot change it.
    const fields = draft.id
        ? { ticket_id: draft.ticketId, action: 'edit', kind: 'note', id: draft.id, text: noteText }
        : { ticket_id: draft.ticketId, note_text: noteText, is_internal: !isShared };
    let body;
    const headers = {};
    if (box.images.length) {
        body = new FormData();
        for (const [key, value] of Object.entries(fields)) body.append(key, value);
        box.images.forEach(im => {
            body.append('images[]', im.file, im.file.name);
            body.append('image_keys[]', im.key);
        });
    } else {
        headers['Content-Type'] = 'application/json';
        body = JSON.stringify(fields);
    }

    try {
        const response = await fetch(API_BASE + (draft.id ? 'ticket_entry.php' : 'save_note.php'), { method: 'POST', headers, body });
        const data = await response.json();
        const noteId = draft.id || data.note_id;

        if (data.success) {
            // The note exists now, so its files finally have something to attach
            // to. Uploaded through the documents block's own helper rather than
            // a second copy of the endpoint contract here.
            if (filesToAttach.length && noteId && window.FreeITSMDocuments) {
                const res = await window.FreeITSMDocuments.upload(
                    'ticket_note', noteId, filesToAttach, '../api/documents/'
                );
                // ⚠️ SAY SO WHEN SOME FAILED. The note is already saved and cannot
                // be un-saved, so silence here would leave somebody believing a
                // file was filed when it was not — the one outcome worth more
                // than a toast. Names the files, because "1 of 3 failed" without
                // saying which is not actionable.
                if (res.failed.length) {
                    // ⚠️ Say WHY, not just which. uploadFiles() already collects the
                    // server's reason per file — "That file's contents do not match
                    // its txt extension" — and this used to map to f.name alone and
                    // throw the reason away. The result was a message naming a file
                    // and giving no clue what was wrong with it, for a refusal the
                    // person can usually act on once they know: rename it, convert
                    // it, or send it another way. The note cannot be un-saved and a
                    // note has no per-note file controls, so this toast is the ONLY
                    // chance to explain.
                    showToast(t('tickets.note_modal.files_failed', {
                        n:     res.failed.length,
                        total: filesToAttach.length,
                        // The server's reasons are whole sentences ending in a full
                        // stop, and the string adds one after {names} — so trim
                        // theirs rather than showing "…extension.. The note…".
                        names: res.failed
                            .map(f => f.name + ' — ' + String(f.error || '').replace(/\s*\.\s*$/, ''))
                            .join('; ')
                    }), 'error');
                }
            }
            // GH #303: the From Files picks, now the note has an id. Say which failed and why.
            if (filesFromPicker.length && noteId) {
                const failed = [];
                for (const f of filesFromPicker) {
                    try {
                        const r = await fetch('../api/documents/attach.php', {
                            method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
                            body: JSON.stringify({ files_item_id: f.item_id, how: f.how, parent_type: 'ticket_note', parent_id: noteId })
                        }).then(x => x.json());
                        if (!r.success) failed.push(f.name + ' - ' + String(r.error || '').replace(/\s*\.\s*$/, ''));
                    } catch (e) { failed.push(f.name); }
                }
                if (failed.length) showToast(t('tickets.note_modal.from_files_failed', { names: failed.join('; ') }), 'error');
            }
            draft.saving = false;
            closeNoteModal();
            if (draft.id && !filesToAttach.length && !filesFromPicker.length) showToast(t('tickets.entries.saved'), 'success');
            if (currentEmail && currentEmail.ticket_id === draft.ticketId) loadNotes(draft.ticketId);
        } else {
            showToast(t('tickets.note_modal.save_failed', { error: data.error }), 'error');
        }
    } catch (error) {
        console.error('Error:', error);
        showToast(window.t('tickets.inbox_ui.failed_to_save_note'), 'error');
    }
}

// Open reply modal
/**
 * The address of the PERSON on a message — never our own service desk.
 *
 * ⚠️ from_address is not "the requester". It is whoever sent the message you
 * are looking at, and currentEmail is simply whatever the reading pane happens
 * to be showing. On a message WE sent, from_address is our own mailbox.
 *
 * Reply used to take from_address unconditionally. That is right for a message
 * somebody sent us and exactly wrong for one we sent — so the moment a ticket
 * had an auto-reply or a workflow reply on it, which is the first thing that
 * happens to an emailed ticket, clicking Reply addressed the reply to
 * support@… . Because that mailbox is monitored, the reply came straight back
 * in as new inbound mail and the ticket talked to itself. Reported by Ed.
 *
 * The direction says which end of the message the human is on:
 *
 *   Inbound   from = them,  to = us     -> from
 *   Portal    from = them,  to = them   -> from
 *   Manual    from = them,  to = them   -> from
 *   Outbound  from = US,    to = them   -> to
 *
 * Only 'Outbound' is ours, so only it is special-cased; a direction added later
 * falls through to the long-standing behaviour rather than to a guess.
 *
 * NOTE the deliberate absence of a from_address fallback on the outbound
 * branch. Falling back to it IS the bug, so an outbound message with no
 * recorded recipient must come back empty and be refused, not quietly
 * addressed to the service desk.
 */
function correspondentAddress(email) {
    if (!email) return '';
    const isOutbound = String(email.direction || '').toLowerCase() === 'outbound';
    if (isOutbound && outboundToStaffOnly(email.to_recipients)) {
        // GH #244: an outbound message to our OWN analysts - the "this ticket is now
        // yours" email, which earlier releases stored in the conversation - is not
        // the conversation. Replying goes to the requester, never to a colleague.
        return email.requester_email || '';
    }
    return (isOutbound
                ? (email.to_recipients || email.requester_email)
                : (email.from_address  || email.requester_email)
           ) || '';
}

/**
 * Who Reply addresses, by Tickets -> Settings -> General -> "Reply goes to" (GH #120).
 *
 *   'requester' - the ticket's requester, whichever message is open (as TopDesk
 *                 does); anybody else is added by hand in To or Cc.
 *   anything else ('message', the default) - correspondentAddress(): the person on
 *                 the message you are reading, what Reply has always done.
 *
 * TRAP: a requester with no address falls back to correspondentAddress(), so the
 * box is never left empty when the message has somebody to answer - and that
 * function already refuses our own mailbox, so neither path can address the
 * service desk to itself.
 */
function replyAddress(email, mode) {
    if (!email) return '';
    if (mode === 'requester' && email.requester_email) return email.requester_email;
    return correspondentAddress(email);
}

/** Is every address in a recipient list one of our analysts (GH #244)? Empty is no. */
function outboundToStaffOnly(recipients) {
    const list = String(recipients || '').split(/[;,]/).map(s => {
        const m = s.match(/<([^>]+)>/);
        return (m ? m[1] : s).trim().toLowerCase();
    }).filter(Boolean);
    return list.length > 0 && list.every(a => analystEmails.has(a));
}

let replyMailboxLoadSeq = 0;

/** Hide and clear the GH #677 From picker and invalidate any response still in flight. */
function resetReplyMailbox() {
    replyMailboxLoadSeq++;
    const row = document.getElementById('replyMailboxRow');
    const select = document.getElementById('emailMailbox');
    const hint = document.getElementById('replyMailboxHint');
    if (row) row.hidden = true;
    if (select) { select.innerHTML = ''; select.disabled = false; }
    if (hint) hint.textContent = '';
}

/**
 * Load the senders authorized for the OPEN TICKET (GH #677). An original mailbox
 * always wins, so the picker is shown only when the endpoint reports none. The
 * server repeats this check on send; a failed list load never widens the choice.
 */
async function loadReplyMailboxes() {
    resetReplyMailbox();
    const loadSeq = replyMailboxLoadSeq;
    const ticketId = currentEmail && Number(currentEmail.ticket_id);
    const row = document.getElementById('replyMailboxRow');
    const select = document.getElementById('emailMailbox');
    const hint = document.getElementById('replyMailboxHint');
    if (!ticketId || !row || !select) return;
    const stillCurrent = () => loadSeq === replyMailboxLoadSeq
        && currentEmail && Number(currentEmail.ticket_id) === ticketId
        && document.getElementById('emailModal').classList.contains('active');
    try {
        const response = await fetch(API_BASE + 'get_sendable_mailboxes.php?ticket_id=' + encodeURIComponent(ticketId), { credentials: 'same-origin' });
        const data = await response.json();
        if (!stillCurrent()) return;
        if (!data.success) throw new Error(data.error || 'failed');
        if (data.original_mailbox_id) { resetReplyMailbox(); return; }

        const mailboxes = Array.isArray(data.mailboxes) ? data.mailboxes : [];
        row.hidden = false;
        if (!mailboxes.length) {
            select.innerHTML = '<option value="">(no sendable mailbox)</option>';
            select.disabled = true;
            if (hint) hint.textContent = 'No active, signed-in mailbox is available for this company. Configure one in Tickets → Settings → Mailboxes.';
            return;
        }
        select.disabled = false;
        select.innerHTML = mailboxes.map(m =>
            `<option value="${Number(m.id)}">${escapeHtml(m.name)}${m.pinned ? '' : ' (shared)'}</option>`
        ).join('');
        if (hint) hint.textContent = 'No mailbox is attached to this ticket. Choose the sender for the first reply; later replies keep it.';
    } catch (e) {
        if (!stillCurrent()) return;
        row.hidden = false;
        select.innerHTML = '<option value="">(could not load mailboxes)</option>';
        select.disabled = true;
        if (hint) hint.textContent = 'The sender list could not be loaded. The server will still validate the mailbox when you send.';
    }
}

/** The optional From choice posted with a reply; null preserves the original/server fallback. */
function replyMailboxId() {
    const row = document.getElementById('replyMailboxRow');
    const select = document.getElementById('emailMailbox');
    if (!row || row.hidden || !select || select.disabled || !select.value) return null;
    return Number(select.value);
}

/**
 * Opens the email composer as a reply to the open ticket, addressed to the correspondent with an RE: subject carrying the [SDREF:] reference.
 *
 * Channel tickets (WhatsApp and the like) are sent to the inline channel composer instead. Also applies the default signature, shows the AI Cleanup button and marks the analyst as composing for the collision warning.
 */
function openReplyModal(fromEmail) {
    // Channel tickets (WhatsApp etc.) reply via the inline composer, not email.
    if (currentTicketChannel && currentTicketChannel !== 'email') {
        window.TicketWorkspace?.activate('conversation');
        // Channel ticket: jump to the inline composer (free-text box if the window is
        // open, otherwise the template picker).
        const composer = document.getElementById('channelComposer');
        const focusEl = document.getElementById('channelComposerText') || document.getElementById('channelTemplateSelect');
        if (composer) composer.scrollIntoView({ behavior: 'smooth', block: 'center' });
        if (focusEl) focusEl.focus();
        return;
    }
    composeMode = 'reply';
    // The sender may have NO address: a self-service requester who signs in
    // through a directory and was never given a mailbox (GitHub #47). Assigning
    // null straight into .value stringifies it to the literal text "null" —
    // which is truthy, passes every emptiness check on the way out, and gets
    // handed to Graph/Gmail/SMTP as a recipient. Fall back to the requester's
    // address if the payload has one, else leave it empty so the send is
    // refused rather than sent somewhere meaningless.
    // GH #306: Reply on a message in the thread answers its sender, when they wrote to us.
    const fromInbound = fromEmail && fromEmail.direction !== 'Outbound' && fromEmail.from_address;
    const replyTo = fromInbound ? fromEmail.from_address : replyAddress(currentEmail, window.TICKET_REPLY_TO);
    document.getElementById('emailTo').value = replyTo;
    // GH #432: the ticket's participants start in Cc (and the requester, when this reply
    // goes to someone else). Nobody when the ticket has none - as it always was.
    document.getElementById('emailCc').value = typeof participantReplyCc === 'function'
        ? participantReplyCc(replyTo, currentEmail && currentEmail.requester_email) : '';
    // Who was Cc'd on the email being answered and will not get this reply: the message
    // replied from, else the newest one that came in (the thread is newest first).
    // Only said, with a + Participant button - never added by itself (GH #432).
    if (typeof replyCcNote === 'function') {
        const answered = fromInbound ? fromEmail : (window.__threadEmails || []).find(x => x.direction !== 'Outbound');
        replyCcNote(answered ? answered.cc_recipients : '');
    }
    if (!replyTo) {
        // Say why, rather than letting them write a reply that cannot be sent.
        // A note is how you reach someone with no mailbox — they read it in the
        // portal.
        showToast('This person has no email address on file — add a recipient, or share a note on the ticket instead.', 'warning');
    }
    document.getElementById('emailSubject').value = composeSubject('RE', (fromEmail && fromEmail.subject) || currentEmail.subject, currentEmail.ticket_number);

    // Empty editor - server will assemble the full thread when sending
    if (emailEditor) {
        emailEditor.setContent('<p><br></p>');
    }

    replyDraftBegin('reply');   // GH #563 - before the signature, so a restored draft keeps its own
    applyDefaultSignature();
    setReplyCleanupVisibility('reply');
    syncReplyFromFiles();   // GH #397
    syncSendAndWaitButton();   // GH #560
    document.getElementById('emailModal').classList.add('active');
    // Tell colleagues we're writing, and show their warning if they already are.
    setPresenceComposing(true);
    renderComposerCollisionWarning();
    restoreReplyDraft();       // GH #563
    loadReplyMailboxes();      // GH #677: only when this ticket has no original sender
}

/**
 * The subject Reply or Forward starts with (GH #306): RE: / FW: and the subject, with the
 * ticket's [SDREF:...] - the prefix not doubled when the subject already starts with one
 * ("RE: RE: ..."). Shown, and editable, in the dialog; the server keeps the reference
 * whatever is typed (ticketOutboundSubject()).
 *
 * @param {string} prefix  'RE' or 'FW'
 * @param {string} base  the subject to start from - the ticket's, or a message's in the thread
 * @param {string} ticketNumber  the ticket's number, for [SDREF:...]
 */
function composeSubject(prefix, base, ticketNumber) {
    let s = String(base || '').trim();
    const ref = `[SDREF:${ticketNumber}]`;
    if (!new RegExp('^' + prefix + '\\s*:', 'i').test(s)) s = `${prefix}: ${s}`;
    if (!s.toLowerCase().includes(ref.toLowerCase())) s = `${s} ${ref}`;
    return s;
}

/** Reply / Forward from one message in the thread (GH #306) - starts from that message's subject. */
/**
 * Translate one message into the analyst's language (Enterprise readiness roadmap item 3,
 * api/tickets/ai_translate.php). The translation is shown UNDER the original, which never
 * changes; the button then hides and shows it. A stored translation comes back at once.
 */
async function translateThreadMessage(ticketId, emailId, btn) {
    const box = document.getElementById('thread-tr-' + emailId);
    if (!box) return;
    const label = btn ? btn.querySelector('span') : null;
    if (box.dataset.loaded === '1') {   // already here: the button only hides and shows it
        box.hidden = !box.hidden;
        if (label) label.textContent = t(box.hidden ? 'tickets.thread.translate' : 'tickets.thread.show_original');
        return;
    }
    if (btn) btn.disabled = true;
    if (label) label.textContent = t('tickets.thread.translating');
    let d = null;
    try {
        const r = await fetch('../api/tickets/ai_translate.php', { method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ ticket_id: ticketId, email_id: emailId }) });
        d = await r.json();
    } catch (e) { d = null; }
    if (btn) btn.disabled = false;
    box.innerHTML = '';
    const head = document.createElement('div');
    head.className = 'thread-translation-head';
    const body = document.createElement('div');
    body.className = 'thread-translation-body';
    if (d && d.success && !d.same) {
        head.textContent = d.lang_name ? t('tickets.thread.translated_from', { lang: d.lang_name }) : t('tickets.thread.translated');
        body.textContent = d.text || '';   // plain text, never HTML from a stranger's email
        box.append(head, body);
        box.dataset.loaded = '1';
        if (label) label.textContent = t('tickets.thread.show_original');
    } else {
        head.textContent = d && d.success && d.same ? t('tickets.thread.translate_same')
            : d && d.confidential ? t('tickets.thread.translate_confidential')
            : d && d.error === 'not_configured' ? t('tickets.thread.translate_not_configured')
            : t('tickets.thread.translate_failed');
        box.append(head);
        if (label) label.textContent = t('tickets.thread.translate');
    }
    box.hidden = false;
}

function replyFromThread(emailId, mode) {
    const e = (window.__threadEmails || []).find(x => x.id === emailId);
    if (!e) return;
    mode === 'forward' ? openForwardModal(e) : openReplyModal(e);
}

// Open forward modal
/**
 * GH #307: suggestions as you type in To and Cc - supplier service desks, supplier contacts,
 * people of the ticket's company and addresses recently emailed from its tickets.
 * Attached once; each lookup asks about the ticket open at that moment.
 */
(function initAddressSuggest() {
    if (!window.AddressSuggest) return;
    const lookup = q => {
        const id = currentEmail && currentEmail.ticket_id;
        if (!id) return Promise.resolve([]);
        return fetch(API_BASE + 'address_suggest.php?ticket_id=' + encodeURIComponent(id) + '&q=' + encodeURIComponent(q), { credentials: 'same-origin' })
            .then(r => r.json()).then(j => (j && j.success ? j.suggestions : []));
    };
    ['emailTo', 'emailCc'].forEach(id => window.AddressSuggest.attach(document.getElementById(id), { fetch: lookup }));
})();

function openForwardModal(fromEmail) {
    composeMode = 'forward';
    if (typeof replyCcNote === 'function') replyCcNote('');
    document.getElementById('emailTo').value = '';
    document.getElementById('emailCc').value = '';
    document.getElementById('emailSubject').value = composeSubject('FW', (fromEmail && fromEmail.subject) || currentEmail.subject, currentEmail.ticket_number);

    // Empty editor - server will assemble the full thread when sending
    if (emailEditor) {
        emailEditor.setContent('<p><br></p>');
    }

    replyDraftBegin('forward');   // GH #563
    applyDefaultSignature();
    setReplyCleanupVisibility('forward');
    syncReplyFromFiles();   // GH #397
    syncSendAndWaitButton();   // GH #560
    document.getElementById('emailModal').classList.add('active');
    setPresenceComposing(true);
    renderComposerCollisionWarning();
    restoreReplyDraft();          // GH #563
    loadReplyMailboxes();         // GH #677: only when this ticket has no original sender
}

// ===========================================================================
// Reply drafts (GH #563)
// ===========================================================================
//
// What an analyst writes in Reply or Forward is kept as a draft while they type
// (two seconds after they stop) and when they close the window, so they can go
// and check something and carry on. Reply / Forward on the same ticket brings it
// back. One draft per analyst, ticket and mode; only its author reads it; sending
// deletes it (server side, send_email.php). Attachments are not kept.
// Server: api/tickets/reply_draft.php, includes/ticket_reply_drafts.php.
//
// TRAP: only USER actions mark the reply dirty (input, paste, a toolbar command -
// see the editor setup). setContent() does not, so opening the window, the
// signature and a restored draft never save a draft by themselves. And a reply
// with no words of its own (only the signature) is never kept - closing an
// untouched reply must not leave a "draft" behind.

const replyDraft = {
    ticketId: null, mode: null, dirty: false, saved: false, restored: false,
    sending: false, sent: false, timer: null, orig: null, seq: 0,
};

/** Is the install keeping drafts (Tickets -> Settings), and is this a reply or forward on a ticket? */
function replyDraftsActive() {
    return window.TICKET_REPLY_DRAFTS !== false
        && replyDraft.ticketId
        && (replyDraft.mode === 'reply' || replyDraft.mode === 'forward');
}

/** The reply window was just filled for a reply or forward: start a fresh draft state. */
function replyDraftBegin(mode) {
    clearTimeout(replyDraft.timer);
    Object.assign(replyDraft, {
        ticketId: currentEmail ? currentEmail.ticket_id : null, mode: mode,
        dirty: false, saved: false, restored: false, sending: false, sent: false, timer: null,
        orig: {
            to: document.getElementById('emailTo').value,
            cc: document.getElementById('emailCc').value,
            subject: document.getElementById('emailSubject').value,
        },
        seq: replyDraft.seq + 1,
    });
    showReplyDraftBar('', false);
}

/** Shows (or, with no text, hides) the draft line in the reply window. */
function showReplyDraftBar(text, withDiscard) {
    const bar = document.getElementById('replyDraftBar');
    if (!bar) return;
    document.getElementById('replyDraftText').textContent = text;
    document.getElementById('replyDraftDiscard').hidden = !withDiscard;
    bar.hidden = !text;
}

/** A UTC 'Y-m-d H:i:s' as the analyst's own time - "14:32", or the day too when it was not today. */
function replyDraftWhen(utc, key) {
    const d = parseUTCDate(utc);
    const sameDay = ymdInZone(d) === ymdInZone(new Date());
    return sameDay
        ? t('tickets.reply_modal.' + key, { time: fmtTime(d) })
        : t('tickets.reply_modal.' + key + '_day', { date: fmtDayMonth(d), time: fmtTime(d) });
}

/** Brings back this analyst's draft for the ticket and mode, if there is one. */
async function restoreReplyDraft() {
    if (!replyDraftsActive()) return;
    const seq = replyDraft.seq, tid = replyDraft.ticketId, mode = replyDraft.mode;
    let d = null;
    try {
        const r = await fetch(API_BASE + 'reply_draft.php?ticket_id=' + encodeURIComponent(tid) + '&mode=' + mode, { credentials: 'same-origin' });
        d = await r.json();
    } catch (e) { return; }   // no draft shown is the safe failure - the reply still works
    // The window may have closed, moved on, or been typed in while this was loading.
    if (seq !== replyDraft.seq || replyDraft.dirty || !d || !d.success || !d.draft) return;
    if (!document.getElementById('emailModal').classList.contains('active')) return;
    document.getElementById('emailTo').value = d.draft.to;
    document.getElementById('emailCc').value = d.draft.cc;
    if (d.draft.subject) document.getElementById('emailSubject').value = d.draft.subject;
    if (emailEditor) emailEditor.setContent(d.draft.body || '<p><br></p>');
    replyDraft.restored = true;
    replyDraft.saved = true;
    showReplyDraftBar(replyDraftWhen(d.draft.updated, 'draft_restored') + ' ' + t('tickets.reply_modal.draft_no_files'), true);
}

/** Something was typed: keep it two seconds after the analyst stops. */
function markReplyDraftDirty() {
    if (!replyDraftsActive() || replyDraft.sending || replyDraft.sent) return;
    if (!document.getElementById('emailModal').classList.contains('active')) return;
    replyDraft.dirty = true;
    clearTimeout(replyDraft.timer);
    replyDraft.timer = setTimeout(() => saveReplyDraft(false), 2000);
}

/** True when the reply holds words of the analyst's own - not only the signature. */
function replyDraftHasWords() {
    if (!emailEditor) return false;
    const body = emailEditor.getBody().cloneNode(true);
    body.querySelectorAll('[data-signature], [data-reply-marker]').forEach(n => n.remove());
    return body.textContent.replace(/\s|\u00a0/g, '') !== '' || !!body.querySelector('img, table');
}

/**
 * Keeps the reply as a draft. Reads everything at once, synchronously, so it can be
 * called as the window closes and the editor is cleared straight after.
 *
 * @param {boolean} closing  the window is closing - send with keepalive, say so in a toast
 */
function saveReplyDraft(closing) {
    clearTimeout(replyDraft.timer);
    if (!replyDraftsActive() || !replyDraft.dirty || replyDraft.sending || replyDraft.sent) return;
    replyDraft.dirty = false;
    const tid = replyDraft.ticketId, mode = replyDraft.mode;
    if (!replyDraftHasWords()) {
        // Everything was deleted: a draft kept earlier goes too.
        if (replyDraft.saved) {
            replyDraft.saved = false;
            fetch(API_BASE + 'reply_draft.php', { method: 'POST', credentials: 'same-origin', keepalive: closing,
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ ticket_id: tid, mode: mode, discard: true }) }).catch(() => {});
        }
        return;
    }
    const payload = {
        ticket_id: tid, mode: mode,
        to: document.getElementById('emailTo').value,
        cc: document.getElementById('emailCc').value,
        subject: document.getElementById('emailSubject').value,
        body: emailEditor.getContent(),
    };
    // keepalive bodies are capped at 64 KB by the browser - a bigger draft on close goes as a normal request.
    const keep = closing && JSON.stringify(payload).length < 60000;
    const seq = replyDraft.seq;
    replyDraft.saved = true;
    fetch(API_BASE + 'reply_draft.php', { method: 'POST', credentials: 'same-origin', keepalive: keep,
        headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) })
        .then(r => r.json())
        .then(d => {
            if (!d || !d.success) {
                if (d && d.code === 'too_big') showToast(t('tickets.reply_modal.draft_too_big'), 'warning');
                return;
            }
            if (!closing && seq === replyDraft.seq) showReplyDraftBar(replyDraftWhen(d.saved_at, 'draft_saved'), true);
        })
        .catch(() => {});
    if (closing) showToast(t(mode === 'forward' ? 'tickets.reply_modal.draft_kept_forward' : 'tickets.reply_modal.draft_kept'), 'info');
}

/** The window is closing: keep what was written (unless it was just sent). */
function replyDraftEnd() {
    if (replyDraftsActive() && replyDraft.dirty) saveReplyDraft(true);
    else if (replyDraftsActive() && replyDraft.saved && !replyDraft.sent) {
        showToast(t(replyDraft.mode === 'forward' ? 'tickets.reply_modal.draft_kept_forward' : 'tickets.reply_modal.draft_kept'), 'info');
    }
    clearTimeout(replyDraft.timer);
    replyDraft.seq++;            // anything still loading for this window is ignored
    replyDraft.ticketId = null;
    showReplyDraftBar('', false);
}

/** Discard: forget the draft and start the reply again as it would have opened. */
function discardReplyDraft() {
    if (!replyDraft.ticketId) return;
    fetch(API_BASE + 'reply_draft.php', { method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ ticket_id: replyDraft.ticketId, mode: replyDraft.mode, discard: true }) }).catch(() => {});
    clearTimeout(replyDraft.timer);
    Object.assign(replyDraft, { dirty: false, saved: false, restored: false });
    if (replyDraft.orig) {
        document.getElementById('emailTo').value = replyDraft.orig.to;
        document.getElementById('emailCc').value = replyDraft.orig.cc;
        document.getElementById('emailSubject').value = replyDraft.orig.subject;
    }
    if (emailEditor) emailEditor.setContent('<p><br></p>');
    applyDefaultSignature();
    showReplyDraftBar('', false);
    showToast(t('tickets.reply_modal.draft_discarded'), 'info');
}

// The address and subject boxes count as typing too.
['emailTo', 'emailCc', 'emailSubject'].forEach(id => {
    const el = document.getElementById(id);
    if (el) el.addEventListener('input', markReplyDraftDirty);
});

// Close email modal
function closeEmailModal() {
    replyDraftEnd();   // GH #563: keep what was written - BEFORE the editor is cleared below
    document.getElementById('emailModal').classList.remove('active');
    resetReplyMailbox();   // GH #677: no sender choice leaks into the next ticket
    if (typeof replyCcNote === 'function') replyCcNote('');
    setPresenceComposing(false);   // we've stopped writing (#934)
    composeMode = 'new';
    // Clear the TinyMCE content
    if (emailEditor) {
        emailEditor.setContent('');
    }
    // Clear attachments
    emailAttachments = [];
    renderAttachments();
    hideReplyCleanupUndoBar();
    closeReplyTemplateMenu();
    closeSignatureMenu();
}

// ===========================================================================
// Splitting a ticket (#914)
// ===========================================================================
//
// Reached from a message in the thread, because a split starts FROM a message —
// putting it in the toolbar would mean asking "which one?" first.
//
// ⚠️ THE THREAD IS RENDERED NEWEST-FIRST. "Everything after" in the data sense
// means LATER IN TIME, which appears ABOVE the chosen message on screen. Every
// user-facing string here says "newer" rather than "after" for that reason —
// "after" would point the analyst's eye the wrong way down the page.

let splitTicketId  = null;
let splitAnchorId  = null;          // the message the dialog was opened from
let splitMessages  = [];            // every movable message on the ticket, oldest-first
let splitSelected  = new Set();     // ids the analyst has ticked to move

/**
 * Pick the singular or plural translation for a count.
 *
 * "1 message(s)" reads as a bug to anyone who sees it, and these counts are shown
 * at the exact moment an analyst is deciding whether to commit. Convention: the
 * base key is the plural and `<key>_one` is the singular.
 */
function splitPlural(n, baseKey) {
    const count = Number(n) || 0;
    if (count === 1) {
        const one = t(baseKey + '_one');
        // t() echoes the key back when it is missing; fall through rather than
        // printing "tickets.split.done_one" at somebody.
        if (one && one !== baseKey + '_one') return one;
    }
    return t(baseKey).replace('%d', String(count));
}

/**
 * Opens the Split ticket dialog for a ticket, reset to empty, then loads its movable messages with the opened-from message pre-ticked.
 */
async function openSplitModal(ticketId, emailId) {
    splitTicketId = ticketId;
    splitAnchorId = Number(emailId) || null;
    splitMessages = [];
    splitSelected = new Set();

    document.getElementById('splitSubject').value = '';
    document.getElementById('splitWarning').style.display = 'none';
    document.getElementById('splitConfirmBtn').disabled = true;
    document.getElementById('splitSelCount').textContent = '';
    document.getElementById('splitPreviewList').innerHTML =
        '<div class="split-preview-empty">' + escapeHtml(t('tickets.split.loading')) + '</div>';
    document.getElementById('splitModal').classList.add('active');

    await loadSplitMessages();
}

/** Closes the Split ticket dialog. */
function closeSplitModal() {
    document.getElementById('splitModal').classList.remove('active');
}

/**
 * Fetch every movable message on the ticket and paint the checklist. The whole set
 * comes from the server (markers already excluded) so the dialog offers exactly what
 * the split will accept — the same reason the anchor preview was never counted in JS.
 */
async function loadSplitMessages() {
    if (!splitTicketId) return;
    const list = document.getElementById('splitPreviewList');
    try {
        const res = await fetch(API_BASE + 'split_ticket_preview.php?ticket_id=' + splitTicketId + '&list_all=1');
        const data = await res.json();
        if (!data.success) {
            list.innerHTML = '<div class="split-preview-empty">' + escapeHtml(data.error || 'Could not load') + '</div>';
            return;
        }
        splitMessages = data.messages || [];

        // Pre-tick the message the analyst opened the dialog from — the common case is
        // "split this one (and maybe more) off". If it isn't movable, start with none.
        splitSelected = new Set();
        if (splitAnchorId && splitMessages.some(m => Number(m.id) === splitAnchorId)) {
            splitSelected.add(splitAnchorId);
        }
        renderSplitList();
        splitUpdateState();
    } catch (e) {
        list.innerHTML = '<div class="split-preview-empty">Could not load</div>';
    }
}

/** Paint the checklist newest-first (matching the reading pane) from splitSelected. */
function renderSplitList() {
    const list = document.getElementById('splitPreviewList');
    if (!splitMessages.length) {
        list.innerHTML = '<div class="split-preview-empty">' + escapeHtml(t('tickets.split.none')) + '</div>';
        return;
    }
    // splitMessages is oldest-first; the thread shows newest-first, so reverse to match.
    list.innerHTML = splitMessages.slice().reverse().map(m => {
        const id  = Number(m.id);
        const dir = String(m.direction).toLowerCase() === 'outbound' ? 'outbound' : 'inbound';
        const subj = (m.subject || '').trim();
        return `<label class="split-preview-row split-pick-row">
            <input type="checkbox" class="split-pick-cb" ${splitSelected.has(id) ? 'checked' : ''} onchange="splitToggle(${id}, this.checked)">
            <span class="split-preview-dir ${dir}">${escapeHtml(m.direction || '')}</span>
            <span class="split-preview-who">${escapeHtml(m.from_name || m.from_address || '')}</span>
            ${subj ? `<span class="split-preview-subj">${escapeHtml(subj)}</span>` : ''}
            <span class="split-preview-when">${escapeHtml(formatFullDateTime(m.received_datetime))}</span>
        </label>`;
    }).join('');
}

/** Ticks or unticks one message in the split checklist and refreshes the count, subject and warning. */
function splitToggle(id, on) {
    id = Number(id);
    if (on) splitSelected.add(id); else splitSelected.delete(id);
    splitUpdateState();
}

/**
 * Tick the opened-from message and everything newer than it — the old contiguous
 * default, now a one-click helper rather than the only option. "Newer" means later in
 * time, which is ABOVE the anchor in the newest-first list.
 */
function splitSelectNewer(ev) {
    if (ev) ev.preventDefault();
    const anchor = splitMessages.find(m => Number(m.id) === splitAnchorId) || splitMessages[0];
    if (!anchor) return;
    splitSelected = new Set();
    splitMessages.forEach(m => {
        const newer = m.received_datetime > anchor.received_datetime
            || (m.received_datetime === anchor.received_datetime && Number(m.id) >= Number(anchor.id));
        if (newer) splitSelected.add(Number(m.id));
    });
    renderSplitList();
    splitUpdateState();
}

/**
 * Ticks every message in the split checklist (the Split button then stays disabled, as moving them all would empty the ticket).
 */
function splitSelectAll(ev) {
    if (ev) ev.preventDefault();
    splitSelected = new Set(splitMessages.map(m => Number(m.id)));
    renderSplitList();
    splitUpdateState();
}

/** Unticks every message in the split checklist. */
function splitClearSel(ev) {
    if (ev) ev.preventDefault();
    splitSelected = new Set();
    renderSplitList();
    splitUpdateState();
}

/** Recompute the count, subject default, warning and the Split button's state. */
function splitUpdateState() {
    const n = splitSelected.size;
    document.getElementById('splitSelCount').textContent = splitPlural(n, 'tickets.split.selected');

    // Default the subject from the OLDEST ticked message — usually the customer saying
    // what the new problem is. splitMessages is oldest-first, so the first ticked one.
    const subjBox = document.getElementById('splitSubject');
    if (!subjBox.value) {
        const oldest = splitMessages.find(m => splitSelected.has(Number(m.id)));
        if (oldest) subjBox.value = oldest.subject || '';
    }

    // Refusing to move EVERY message is a server rule too; mirroring it here just means
    // the analyst learns before they click rather than after.
    const warn = document.getElementById('splitWarning');
    const wouldEmpty = n > 0 && n >= splitMessages.length;
    if (n === 0) {
        warn.textContent = t('tickets.split.pick_none');
        warn.style.display = '';
        document.getElementById('splitConfirmBtn').disabled = true;
    } else if (wouldEmpty) {
        warn.textContent = t('tickets.split.would_empty');
        warn.style.display = '';
        document.getElementById('splitConfirmBtn').disabled = true;
    } else {
        warn.style.display = 'none';
        document.getElementById('splitConfirmBtn').disabled = false;
    }
}

/**
 * Undo a split — send the messages back and bin the ticket that was created.
 *
 * Confirms first: it is reversing something deliberate, and the new ticket may
 * already have been mentioned to somebody.
 */
async function undoSplit(splitId) {
    const ok = await showConfirm({
        title: t('tickets.split.undo_title'),
        message: t('tickets.split.undo_message'),
        okLabel: t('tickets.split.undo'),
        okClass: 'danger'
    });
    if (!ok) return;

    try {
        const res = await fetch(API_BASE + 'undo_split.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ split_id: splitId })
        });
        const data = await res.json();
        if (!data.success) {
            // These refusals explain themselves ("3 newer messages on X…"), so show
            // the server's wording rather than a generic failure.
            showToast(data.error || window.t('tickets.inbox_ui.could_not_undo_the_split'), 'error');
            return;
        }
        showToast(splitPlural(data.returned, 'tickets.split.undo_done').replace('%s', data.new_ticket_number), 'success');
        await loadEmails();
        if (typeof loadFolderCounts === 'function') loadFolderCounts();
        selectEmailByTicketId(data.source_ticket_id);
    } catch (e) {
        showToast(window.t('tickets.inbox_ui.could_not_undo_the_split'), 'error');
    }
}

/**
 * Sends the ticked messages and the new subject to split_ticket.php, then reloads the list and opens the newly created ticket.
 */
async function confirmSplit() {
    if (!splitSelected.size) return;
    const btn = document.getElementById('splitConfirmBtn');
    btn.disabled = true;
    try {
        const res = await fetch(API_BASE + 'split_ticket.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                ticket_id: splitTicketId,
                email_ids: Array.from(splitSelected),
                subject: document.getElementById('splitSubject').value
            })
        });
        const data = await res.json();
        if (!data.success) {
            showToast(data.error || window.t('tickets.inbox_ui.split_failed'), 'error');
            btn.disabled = false;
            return;
        }
        showToast(splitPlural(data.moved, 'tickets.split.done').replace('%s', data.new_ticket_number), 'success');
        closeSplitModal();

        await loadEmails();
        if (typeof loadFolderCounts === 'function') loadFolderCounts();
        // Land on the NEW ticket: it is the thing that did not exist a moment ago and
        // the one that now needs triage.
        selectEmailByTicketId(data.new_ticket_id);
    } catch (e) {
        showToast(window.t('tickets.inbox_ui.split_failed'), 'error');
        btn.disabled = false;
    }
}

// ===========================================================================
// Changing a ticket's subject (#930)
// ===========================================================================
//
// Reached from the right-click menu, targeting whichever ticket was clicked
// (ctxTargetTicketId) — not necessarily the one open in the reading pane.

let subjectTicketId = null;

/**
 * Opens the Change subject dialog for the right-clicked ticket, prefilled with its current subject from the loaded list.
 */
function openSubjectModal() {
    closeTicketContextMenu();
    if (!ctxTargetTicketId) return;
    subjectTicketId = ctxTargetTicketId;

    // Prefill with the current subject. Read from the loaded list (t.subject), or the
    // open ticket if it's the target — no round-trip needed just to show what's there.
    const rec = emails.find(e => e.ticket_id == ctxTargetTicketId)
        || (currentEmail && currentEmail.ticket_id == ctxTargetTicketId ? currentEmail : null);
    const input = document.getElementById('subjectInput');
    input.value = rec ? (rec.subject || '') : '';

    document.getElementById('subjectSaveBtn').disabled = false;
    document.getElementById('subjectModal').classList.add('active');
    setTimeout(() => { input.focus(); input.select(); }, 50);
}

/** Closes the Change subject dialog and forgets which ticket it was for. */
function closeSubjectModal() {
    document.getElementById('subjectModal').classList.remove('active');
    subjectTicketId = null;
}

/**
 * Saves the new subject through save_ticket_subject.php, reloads the list and repaints the reading pane if that ticket is open.
 */
async function saveSubject() {
    if (!subjectTicketId) return;
    const input = document.getElementById('subjectInput');
    const subject = input.value.trim();
    if (!subject) { showToast(t('tickets.subject.empty'), 'error'); return; }

    const btn = document.getElementById('subjectSaveBtn');
    btn.disabled = true;
    try {
        const res = await fetch(API_BASE + 'save_ticket_subject.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ ticket_id: subjectTicketId, subject: subject })
        });
        const data = await res.json();
        if (!data.success) {
            showToast(data.error || t('tickets.subject.failed'), 'error');
            btn.disabled = false;
            return;
        }
        const openId = (currentEmail && currentEmail.ticket_id == subjectTicketId) ? currentEmail.id : null;
        showToast(t('tickets.subject.saved'), 'success');
        closeSubjectModal();
        await loadEmails();
        // Repaint the reading pane if the renamed ticket is the one on screen.
        if (openId) selectEmail(openId, {refresh: true});
    } catch (e) {
        showToast(t('tickets.subject.failed'), 'error');
        btn.disabled = false;
    }
}

// ===========================================================================
// Merging tickets (#912)
// ===========================================================================
//
// Reached from the multi-select right-click menu, which is the natural home for
// it: you have already gathered the tickets that are the same thing, so merging
// them is the next thought. Two or more selected, right-click, Merge.
//
// The dialog does NOT decide policy — the install does (Tickets → Settings →
// Merge behaviour). It reads that policy so it can say plainly what is about to
// happen, because "merge" means two quite different things depending on the
// reference mode and an analyst should not have to remember which is configured.

let mergeSettingsCache = null;
let mergeCandidateList = [];
let mergeResultTicketId = null;

/**
 * Returns the install's merge policy (reference mode, originals mode, AI summary), fetched once and cached.
 *
 * Falls back to survivor / thread / AI summary on when the settings cannot be loaded.
 */
async function loadMergeSettings() {
    if (mergeSettingsCache) return mergeSettingsCache;
    try {
        const res  = await fetch(API_BASE + 'get_merge_settings.php');
        const data = await res.json();
        mergeSettingsCache = data.success ? data.settings
                                          : { reference_mode: 'survivor', originals_mode: 'thread', ai_summary: '1' };
    } catch (e) {
        mergeSettingsCache = { reference_mode: 'survivor', originals_mode: 'thread', ai_summary: '1' };
    }
    return mergeSettingsCache;
}

/**
 * Opens the Merge dialog for the selected tickets (two or more): lists them as radio choices and spells out what the configured policy will do.
 *
 * Resets the dialog to its first stage, as the same modal is reused for every merge.
 */
async function openMergeModal() {
    closeTicketContextMenu();

    const ids = visibleEmailIds().filter(id => selectedEmailIds.has(id));
    if (ids.length < 2) {
        showToast(t('tickets.merge.need_two'), 'error');
        return;
    }

    const s = await loadMergeSettings();

    mergeCandidateList = ids.map(id => {
        const row = document.querySelector(ticketRowSelector(`[data-email-id="${id}"]`));
        const rec = emails.find(e => e.id == id);
        return {
            emailId:  id,
            ticketId: row ? Number(row.dataset.ticketId) : null,
            ref:      row ? (row.dataset.ticketNumber || '') : '',
            subject:  rec ? (rec.subject || '') : ''
        };
    }).filter(c => c.ticketId);

    // In 'new' mode nothing survives, so asking "which one lives?" would be a lie.
    // The choice still matters — the picked ticket donates its department, priority
    // and so on to the new one — so the question is reworded rather than removed.
    const isNew = (s.reference_mode === 'new');
    document.getElementById('mergePickLabel').textContent = isNew
        ? t('tickets.merge.pick_model')
        : t('tickets.merge.pick_survivor');
    document.getElementById('mergeIntro').textContent =
        t('tickets.merge.intro').replace('%d', String(mergeCandidateList.length));

    document.getElementById('mergeCandidates').innerHTML = mergeCandidateList.map((c, i) => `
        <label class="merge-candidate">
            <input type="radio" name="mergeTarget" value="${c.ticketId}" ${i === 0 ? 'checked' : ''}>
            <span class="merge-candidate-ref">${escapeHtml(c.ref)}</span>
            <span class="merge-candidate-subj">${escapeHtml(c.subject)}</span>
        </label>`).join('');

    document.getElementById('mergeEffect').innerHTML = mergeEffectText(s, mergeCandidateList.length);

    // Reset to stage one — the modal is reused across merges.
    document.getElementById('mergeStageChoose').style.display  = '';
    document.getElementById('mergeStageSummary').style.display = 'none';
    document.getElementById('mergeFooterChoose').style.display  = '';
    document.getElementById('mergeFooterSummary').style.display = 'none';
    document.getElementById('mergeSummaryText').value = '';
    document.getElementById('mergeConfirmBtn').disabled = false;
    mergeResultTicketId = null;

    document.getElementById('mergeModal').classList.add('active');
}

/** Spell out what the configured policy will actually do, in plain words. */
function mergeEffectText(s, count) {
    const parts = [];
    parts.push(s.reference_mode === 'new'
        ? t('tickets.merge.effect_ref_new')
        : t('tickets.merge.effect_ref_survivor'));
    if (s.originals_mode === 'thread')           parts.push(t('tickets.merge.effect_orig_thread'));
    else if (s.originals_mode === 'thread_html') parts.push(t('tickets.merge.effect_orig_thread_html'));
    else                                         parts.push(t('tickets.merge.effect_orig_html'));
    parts.push(t('tickets.merge.effect_kept'));
    return parts.map(p => '• ' + escapeHtml(p)).join('<br>');
}

/** Closes the Merge dialog. */
function closeMergeModal() {
    document.getElementById('mergeModal').classList.remove('active');
}

/**
 * Merges the other selected tickets into the chosen one through merge_tickets.php and reloads the list.
 *
 * When the install has the AI summary on, moves the dialog to its second stage and streams a briefing; otherwise closes it and opens the merged ticket.
 */
async function confirmMerge() {
    const chosen = document.querySelector('input[name="mergeTarget"]:checked');
    if (!chosen) return;
    const targetId  = Number(chosen.value);
    const sourceIds = mergeCandidateList.map(c => c.ticketId).filter(id => id !== targetId);

    const btn = document.getElementById('mergeConfirmBtn');
    btn.disabled = true;

    try {
        const res = await fetch(API_BASE + 'merge_tickets.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ source_ids: sourceIds, target_id: targetId })
        });
        const data = await res.json();
        if (!data.success) {
            showToast(data.error || window.t('tickets.inbox_ui.merge_failed'), 'error');
            btn.disabled = false;
            return;
        }

        mergeResultTicketId = data.target_id;
        showToast(t('tickets.merge.done').replace('%d', String(data.merged.length)).replace('%s', data.target_number), 'success');

        clearSelectionToNone();
        await loadEmails();
        if (typeof loadFolderCounts === 'function') loadFolderCounts();

        // Stage two: the AI briefing, if the install wants one.
        const s = mergeSettingsCache || {};
        if (String(s.ai_summary) === '1') {
            showMergeSummaryStage(data);
            streamMergeSummary(data.target_id);
        } else {
            closeMergeModal();
            selectEmailByTicketId(data.target_id);
        }
    } catch (e) {
        showToast(window.t('tickets.inbox_ui.merge_failed'), 'error');
        btn.disabled = false;
    }
}

/**
 * Switches the Merge dialog to its AI briefing stage, showing the merge result line with Save disabled until text arrives.
 */
function showMergeSummaryStage(data) {
    document.getElementById('mergeStageChoose').style.display  = 'none';
    document.getElementById('mergeStageSummary').style.display = '';
    document.getElementById('mergeFooterChoose').style.display  = 'none';
    document.getElementById('mergeFooterSummary').style.display = '';
    document.getElementById('mergeModalTitle').textContent = t('tickets.merge.summary_title');
    document.getElementById('mergeResultLine').textContent =
        t('tickets.merge.done').replace('%d', String(data.merged.length)).replace('%s', data.target_number);
    document.getElementById('mergeSaveSummaryBtn').disabled = true;
}

/**
 * Stream the briefing into the textarea as it is written.
 *
 * Streaming rather than a spinner because this call takes many seconds on a long
 * merged thread, and watching it appear is the difference between "it's working"
 * and "it's hung" — the same reason reply cleanup streams.
 */
/**
 * Progress for the AI briefing.
 *
 * 🔑 ONLY ANTHROPIC STREAMS TOKEN BY TOKEN. OpenAI and OpenRouter go through the
 * shared one-shot client, which returns the whole answer at the end and is emitted
 * as a single chunk — so on those providers the textarea sits empty for the entire
 * call. On a long merged thread that is ~30 seconds of a blank box, which reads as
 * "it has crashed" and gets X-ed out (Ed hit exactly this).
 *
 * So the liveness signal must NOT depend on tokens arriving. This runs a spinner and
 * an elapsed-seconds counter from the moment the request starts, and says out loud
 * that it can take up to a minute. Tokens, when a provider does stream them, are a
 * bonus on top rather than the only evidence anything is happening.
 */
let mergeSummaryTimer = null;

/** Shows a spinner with an elapsed-seconds counter, ticking every second, while the AI briefing is written. */
function startMergeSummaryProgress() {
    const el = document.getElementById('mergeSummaryProgress');
    if (!el) return;
    const started = Date.now();
    el.style.display = 'flex';
    /** Redraws the spinner and the seconds elapsed since the request started. */
    const paint = () => {
        const secs = Math.floor((Date.now() - started) / 1000);
        el.innerHTML = '<span class="spinner-inline"></span><span>'
            + escapeHtml(t('tickets.merge.ai_progress').replace('%d', String(secs))) + '</span>';
    };
    paint();
    mergeSummaryTimer = setInterval(paint, 1000);
}

/** Stops the elapsed-seconds timer and hides the AI briefing progress line. */
function stopMergeSummaryProgress() {
    if (mergeSummaryTimer) { clearInterval(mergeSummaryTimer); mergeSummaryTimer = null; }
    const el = document.getElementById('mergeSummaryProgress');
    if (el) { el.style.display = 'none'; el.innerHTML = ''; }
}

/**
 * Streams the AI briefing for a merged ticket from ai_merge_summary.php (server-sent events) into the summary textarea.
 *
 * Handles the text, unconfigured (no AI provider - not a failure) and error events, and enables Save only once some text has arrived.
 */
function streamMergeSummary(ticketId) {
    const box  = document.getElementById('mergeSummaryText');
    const save = document.getElementById('mergeSaveSummaryBtn');
    box.value = '';
    box.placeholder = t('tickets.merge.ai_thinking');
    startMergeSummaryProgress();

    fetch(API_BASE + 'ai_merge_summary.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ ticket_id: ticketId })
    }).then(response => {
        if (!response.body) throw new Error('No stream');
        const reader  = response.body.getReader();
        const decoder = new TextDecoder();
        let buffer = '';

        /**
         * Reads the next chunk of the stream, splits it into SSE frames and applies each one, until the stream ends.
         */
        function pump() {
            return reader.read().then(({ done, value }) => {
                if (done) { stopMergeSummaryProgress(); save.disabled = (box.value.trim() === ''); return; }
                buffer += decoder.decode(value, { stream: true });

                // SSE frames are separated by a blank line.
                const frames = buffer.split('\n\n');
                buffer = frames.pop();
                frames.forEach(frame => {
                    const evMatch = frame.match(/^event: (.+)$/m);
                    const dtMatch = frame.match(/^data: (.+)$/m);
                    if (!evMatch || !dtMatch) return;
                    let payload;
                    try { payload = JSON.parse(dtMatch[1]); } catch (e) { return; }

                    if (evMatch[1] === 'text') {
                        box.value += (payload.delta || '');
                        box.scrollTop = box.scrollHeight;
                    } else if (evMatch[1] === 'unconfigured') {
                        // No AI provider: not a failure. Say so and let the analyst
                        // write their own note, or just close.
                        stopMergeSummaryProgress();
                        box.placeholder = t('tickets.merge.ai_unconfigured');
                    } else if (evMatch[1] === 'error') {
                        stopMergeSummaryProgress();
                        showToast(payload.message || 'AI summary failed', 'error');
                    }
                });
                return pump();
            });
        }
        return pump();
    }).catch(() => {
        stopMergeSummaryProgress();
        showToast(t('tickets.merge.ai_failed'), 'error');
        save.disabled = (box.value.trim() === '');
    });
}

/**
 * Saves the briefing text on the merged ticket through save_merge_summary.php, then closes the dialog and opens that ticket.
 *
 * An empty box just closes the dialog.
 */
async function saveMergeSummary() {
    const text = document.getElementById('mergeSummaryText').value.trim();
    if (!text || !mergeResultTicketId) { closeMergeModal(); return; }
    try {
        const res = await fetch(API_BASE + 'save_merge_summary.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ ticket_id: mergeResultTicketId, summary: text })
        });
        const data = await res.json();
        showToast(data.success ? t('tickets.merge.summary_saved') : (data.error || 'Could not save'), data.success ? 'success' : 'error');
    } catch (e) {
        showToast(window.t('tickets.inbox_ui.could_not_save_the_summary'), 'error');
    }
    closeMergeModal();
    selectEmailByTicketId(mergeResultTicketId);
}

/** Closes the Merge dialog without saving the briefing and opens the merged ticket - the merge itself stands. */
function discardMergeSummary() {
    // The merge itself already happened and stands; only the briefing is discarded.
    closeMergeModal();
    if (mergeResultTicketId) selectEmailByTicketId(mergeResultTicketId);
}

/** Open whichever list row belongs to a ticket id (after a merge, the survivor). */
function selectEmailByTicketId(ticketId) {
    const row = document.querySelector(ticketRowSelector(`[data-ticket-id="${ticketId}"]`));
    if (row) handleEmailRowClick({ ctrlKey: false, shiftKey: false, metaKey: false }, Number(row.dataset.emailId));
}

// ===== Reply templates (canned responses) =====
//
// Two lists in one menu: the team's SHARED templates (curated in Tickets →
// Settings → Reply templates, behind a capability) and the analyst's OWN, which
// are saved from right here and need no permission at all. The server decides
// which is which; this file only renders what it is handed.
//
// Merge codes are resolved SERVER-side (render_reply_template.php), not here.
// The values substituted in — a requester's name, ultimately from the From header
// of a stranger's email — have to be escaped before they are dropped into an HTML
// editor, and that rule lives once, in includes/reply_templates.php.

let replyTemplateCache = null;
let saveReplyTemplateMode = { mode: 'new', id: null };
// GH #565 / #564: what came with the list - the departments, the open ticket's own
// department, and whether suggestions are switched on (Database Verification done).
let replyTemplateMeta = { departments: [], ticket_department_id: null, suggestions_ready: false };
// The folded "Other departments" group - stays as the analyst left it while the page is open.
let replyTplOthersOpen = false;
let suggestReplyTemplateId = null;

/**
 * Returns the analyst's reply templates (shared and personal) from get_reply_templates.php, cached unless `force` is true.
 *
 * @param boolean force  true to re-fetch even when a cached list exists
 * @return Promise<Array>  the templates, or an empty list on failure
 */
async function loadReplyTemplatesForPicker(force = false) {
    if (replyTemplateCache && !force) return replyTemplateCache;
    try {
        // GH #565: the open ticket, so the server can say which department it is in.
        const tid = currentEmail && currentEmail.ticket_id ? '?ticket_id=' + encodeURIComponent(currentEmail.ticket_id) : '';
        const res = await fetch(API_BASE + 'get_reply_templates.php' + tid);
        const data = await res.json();
        replyTemplateCache = data.success ? data.templates : [];
        replyTemplateMeta = {
            departments: (data.success && data.departments) || [],
            ticket_department_id: data.success ? (data.ticket_department_id ?? null) : null,
            suggestions_ready: !!(data.success && data.suggestions_ready),
        };
    } catch (e) {
        replyTemplateCache = [];
    }
    return replyTemplateCache;
}

/**
 * Opens or closes the reply templates menu in the composer footer, closing the signature menu and re-fetching the templates on every open.
 */
async function toggleReplyTemplateMenu(event) {
    if (event) event.stopPropagation();
    const menu = document.getElementById('replyTemplateMenu');
    if (!menu) return;

    if (menu.style.display === 'block') {
        menu.style.display = 'none';
        return;
    }
    // Opening one menu closes the other: side by side in the footer, two open
    // menus overlap each other.
    closeSignatureMenu();

    // Always re-fetch on open: a colleague may have added a shared template since
    // this page was loaded, and the inbox stays open for a whole shift.
    await loadReplyTemplatesForPicker(true);
    renderReplyTemplateMenu();
    menu.style.display = 'block';
}

/** Hides the reply templates menu. */
function closeReplyTemplateMenu() {
    const menu = document.getElementById('replyTemplateMenu');
    if (menu) menu.style.display = 'none';
}

// Any click outside the menu dismisses it — the button itself stops propagation.
document.addEventListener('click', function(e) {
    const menu = document.getElementById('replyTemplateMenu');
    if (menu && menu.style.display === 'block' && !menu.contains(e.target)) {
        closeReplyTemplateMenu();
    }
});

/**
 * Builds the reply templates menu: the team's shared templates, the analyst's own (with edit and delete buttons), and a Save draft as template action.
 */
function renderReplyTemplateMenu() {
    const menu = document.getElementById('replyTemplateMenu');
    if (!menu) return;

    const shared = (replyTemplateCache || []).filter(t => t.scope === 'shared');
    const mine   = (replyTemplateCache || []).filter(t => t.scope === 'mine');

    // GH #565: a shared template for every ticket, or for this ticket's department,
    // comes first; the rest are folded under "Other departments" - never hidden
    // (decided with @bigtrodat: still reachable when a ticket is in the wrong place).
    const ticketDept = replyTemplateMeta.ticket_department_id;
    const forHere = tpl => !(tpl.department_ids || []).length || (ticketDept !== null && tpl.department_ids.includes(Number(ticketDept)));
    const sharedHere  = shared.filter(forHere);
    const sharedOther = shared.filter(tpl => !forHere(tpl));
    const deptName = id => { const d = (replyTemplateMeta.departments || []).find(x => Number(x.id) === Number(id)); return d ? d.name : ''; };
    const sharedRow = tpl => `
            <div class="reply-tpl-menu-row">
                <button type="button" class="reply-tpl-insert" onclick="insertReplyTemplate(${tpl.id})" title="${escapeHtml(tpl.name)}">${escapeHtml(tpl.name)}</button>
            </div>`;
    const otherRow = tpl => `
            <div class="reply-tpl-menu-row">
                <button type="button" class="reply-tpl-insert" onclick="insertReplyTemplate(${tpl.id})" title="${escapeHtml(tpl.name)}">${escapeHtml(tpl.name)}<span class="reply-tpl-dept">${escapeHtml((tpl.department_ids || []).map(deptName).filter(Boolean).join(', '))}</span></button>
            </div>`;

    const editIcon = '<svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>';
    const binIcon  = '<svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>';
    // GH #564: "share with everyone" - people arrow, for Suggest.
    const shareIcon = '<svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M19 8v6M22 11h-6"/></svg>';

    let html = '';

    html += '<div class="reply-tpl-menu-heading">' + escapeHtml(t('tickets.reply_modal.templates_team')) + '</div>';
    if (shared.length === 0) {
        html += '<div class="reply-tpl-menu-empty">' + escapeHtml(t('tickets.reply_modal.templates_none_team')) + '</div>';
    } else {
        html += sharedHere.map(sharedRow).join('');
        if (sharedOther.length) {
            html += `<button type="button" class="reply-tpl-others-toggle" aria-expanded="${replyTplOthersOpen ? 'true' : 'false'}" onclick="event.stopPropagation(); toggleReplyTplOthers()">
                        <span class="reply-tpl-chevron">${replyTplOthersOpen ? '&#9662;' : '&#9656;'}</span> ${escapeHtml(t('tickets.reply_modal.templates_other_departments').replace('%d', sharedOther.length))}
                     </button>`;
            if (replyTplOthersOpen) html += '<div class="reply-tpl-others">' + sharedOther.map(otherRow).join('') + '</div>';
        }
    }

    html += '<div class="reply-tpl-menu-sep"></div>';
    html += '<div class="reply-tpl-menu-heading">' + escapeHtml(t('tickets.reply_modal.templates_mine')) + '</div>';
    if (mine.length === 0) {
        html += '<div class="reply-tpl-menu-empty">' + escapeHtml(t('tickets.reply_modal.templates_none_mine')) + '</div>';
    } else {
        html += mine.map(tpl => `
            <div class="reply-tpl-menu-row">
                <button type="button" class="reply-tpl-insert" onclick="insertReplyTemplate(${tpl.id})" title="${escapeHtml(tpl.name)}">${escapeHtml(tpl.name)}</button>
                ${!replyTemplateMeta.suggestions_ready ? '' : (tpl.suggested
                    ? `<span class="reply-tpl-suggested" title="${escapeHtml(t('tickets.reply_modal.template_suggested_title'))}">${escapeHtml(t('tickets.reply_modal.template_suggested'))}</span>`
                    : `<button type="button" class="reply-tpl-mini" onclick="event.stopPropagation(); openSuggestReplyTemplateModal(${tpl.id})" title="${escapeHtml(t('tickets.reply_modal.template_suggest'))}">${shareIcon}</button>`)}
                <button type="button" class="reply-tpl-mini" onclick="event.stopPropagation(); openSaveReplyTemplateModal('update', ${tpl.id})" title="${escapeHtml(t('tickets.reply_modal.template_update'))}">${editIcon}</button>
                <button type="button" class="reply-tpl-mini danger" onclick="event.stopPropagation(); deleteMyReplyTemplate(${tpl.id})" title="${escapeHtml(t('common.delete'))}">${binIcon}</button>
            </div>`).join('');
    }

    html += '<div class="reply-tpl-menu-sep"></div>';
    html += `<button type="button" class="reply-tpl-menu-action" onclick="event.stopPropagation(); openSaveReplyTemplateModal('new', null)">
                <span style="font-size:var(--font-size-xl, 16px);line-height:1;">+</span> ${escapeHtml(t('tickets.reply_modal.save_draft_as_template'))}
             </button>`;

    menu.innerHTML = html;
}

/** GH #565: opens or folds the "Other departments" group in the Templates menu. */
function toggleReplyTplOthers() {
    replyTplOthersOpen = !replyTplOthersOpen;
    renderReplyTemplateMenu();
}

/**
 * GH #564: opens the Suggest for everyone window for one of the analyst's own templates.
 *
 * @param number id  the private template
 */
function openSuggestReplyTemplateModal(id) {
    closeReplyTemplateMenu();
    suggestReplyTemplateId = id;
    const tpl = (replyTemplateCache || []).find(x => Number(x.id) === Number(id));
    document.getElementById('suggestReplyTemplateName').textContent = tpl ? tpl.name : '';
    document.getElementById('suggestReplyTemplateNote').value = '';
    document.getElementById('suggestShownEvery').checked = true;
    const list = document.getElementById('suggestReplyTemplateDepts');
    list.innerHTML = (replyTemplateMeta.departments || []).filter(d => Number(d.is_active) === 1).map(d => `
        <label class="reply-tpl-dept-choice"><input type="checkbox" value="${Number(d.id)}" onchange="document.getElementById('suggestShownDepts').checked = true"> ${escapeHtml(d.name)}</label>`).join('');
    document.getElementById('suggestReplyTemplateModal').classList.add('active');
}

/** Closes the Suggest for everyone window. */
function closeSuggestReplyTemplateModal() {
    document.getElementById('suggestReplyTemplateModal').classList.remove('active');
    suggestReplyTemplateId = null;
}

/** Sends the suggestion (reply_template_suggestions.php, action suggest). */
async function submitSuggestReplyTemplate() {
    const depts = document.getElementById('suggestShownDepts').checked
        ? [...document.querySelectorAll('#suggestReplyTemplateDepts input:checked')].map(i => Number(i.value))
        : [];
    if (document.getElementById('suggestShownDepts').checked && depts.length === 0) {
        showToast(t('tickets.reply_modal.suggest_departments_required'), 'error');
        return;
    }
    try {
        const res = await fetch(API_BASE + 'reply_template_suggestions.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                action: 'suggest',
                template_id: suggestReplyTemplateId,
                department_ids: depts,
                note: document.getElementById('suggestReplyTemplateNote').value,
            }),
        });
        const data = await res.json();
        if (data.success) {
            closeSuggestReplyTemplateModal();
            showToast(t('tickets.reply_modal.suggest_sent'), 'success');
            await loadReplyTemplatesForPicker(true);
        } else {
            showToast(data.error || window.t('tickets.inbox_ui.error'), 'error');
        }
    } catch (e) {
        showToast(window.t('tickets.inbox_ui.error'), 'error');
    }
}

/**
 * Inserts a reply template at the cursor in the composer, with its merge codes filled in by the server for the open ticket (render_reply_template.php).
 *
 * Inserts rather than replaces, so nothing the analyst has already typed is lost.
 */
async function insertReplyTemplate(templateId) {
    closeReplyTemplateMenu();
    if (!emailEditor) return;

    if (!currentEmail || !currentEmail.ticket_id) {
        showToast(t('tickets.reply_modal.template_no_ticket'), 'error');
        return;
    }

    try {
        const res = await fetch(API_BASE + 'render_reply_template.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ template_id: templateId, ticket_id: currentEmail.ticket_id })
        });
        const data = await res.json();
        if (!data.success) {
            showToast(data.error || window.t('tickets.inbox_ui.could_not_load_template'), 'error');
            return;
        }
        // Inserted at the cursor, NOT replacing the draft: a canned response is
        // usually the middle of a reply, and silently discarding something the
        // analyst had already typed would be unforgivable.
        emailEditor.insertContent(data.body);
        emailEditor.focus();
    } catch (e) {
        showToast(window.t('tickets.inbox_ui.could_not_load_template'), 'error');
    }
}

/**
 * Opens the Save as template dialog for the current draft, as a new personal template or an update of an existing one.
 *
 * @param string mode  'new' or 'update'
 * @param ?number id   the personal template being updated, or null
 */
function openSaveReplyTemplateModal(mode, id) {
    closeReplyTemplateMenu();

    const draft = emailEditor ? emailEditor.getContent() : '';
    if (!draft.replace(/<[^>]*>/g, '').trim()) {
        showToast(t('tickets.reply_modal.template_empty_draft'), 'error');
        return;
    }

    saveReplyTemplateMode = { mode: mode, id: id };
    const existing = (replyTemplateCache || []).find(x => x.id == id);

    document.getElementById('saveReplyTemplateName').value = existing ? existing.name : '';
    const modal = document.getElementById('saveReplyTemplateModal');
    modal.querySelector('.modal-header').textContent = (mode === 'update')
        ? t('tickets.reply_modal.save_template_update_title')
        : t('tickets.reply_modal.save_template_title');
    modal.classList.add('active');
    document.getElementById('saveReplyTemplateName').focus();
}

/** Closes the Save as template dialog. */
function closeSaveReplyTemplateModal() {
    document.getElementById('saveReplyTemplateModal').classList.remove('active');
}

/**
 * Saves the composer's draft as one of the analyst's own reply templates (scope 'mine'), new or updated, then refreshes the cached list.
 */
async function savePersonalReplyTemplate() {
    const name = document.getElementById('saveReplyTemplateName').value.trim();
    if (name === '') {
        showToast(t('tickets.reply_modal.template_name_required'), 'error');
        return;
    }
    const body = emailEditor ? emailEditor.getContent() : '';

    try {
        const res = await fetch(API_BASE + 'save_reply_template.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            // scope 'mine' is what makes this need no permission. The server does not
            // take the client's word for it — it re-checks ownership before writing.
            body: JSON.stringify({
                id: saveReplyTemplateMode.mode === 'update' ? saveReplyTemplateMode.id : null,
                name: name,
                body: body,
                scope: 'mine'
            })
        });
        const data = await res.json();
        if (data.success) {
            showToast(t('tickets.reply_modal.template_saved'), 'success');
            closeSaveReplyTemplateModal();
            await loadReplyTemplatesForPicker(true);
        } else {
            showToast(data.error || window.t('tickets.inbox_ui.could_not_save_template'), 'error');
        }
    } catch (e) {
        showToast(window.t('tickets.inbox_ui.could_not_save_template'), 'error');
    }
}

/** Deletes one of the analyst's own reply templates after a confirmation, then refreshes and redraws the menu. */
async function deleteMyReplyTemplate(id) {
    const tpl = (replyTemplateCache || []).find(x => x.id == id);
    const ok = await showConfirm({
        title: t('tickets.reply_modal.template_delete_title'),
        message: t('tickets.reply_modal.template_delete_message').replace('%s', tpl ? tpl.name : ''),
        okLabel: t('common.delete'),
        okClass: 'danger'
    });
    if (!ok) { return; }

    try {
        const res = await fetch(API_BASE + 'delete_reply_template.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ id: id })
        });
        const data = await res.json();
        if (data.success) {
            showToast(t('tickets.reply_modal.template_deleted'), 'success');
            await loadReplyTemplatesForPicker(true);
            renderReplyTemplateMenu();
        } else {
            showToast(data.error || window.t('tickets.inbox_ui.could_not_delete_template'), 'error');
        }
    } catch (e) {
        showToast(window.t('tickets.inbox_ui.could_not_delete_template'), 'error');
    }
}

// ===== Reply Cleanup AI =====

let replyCleanupOriginalDraft = null;
let replyCleanupUndoTimer = null;
let replyCleanupCountdownTimer = null;

/**
 * Shows the AI Cleanup button only when composing a reply (not a forward) and hides any leftover undo bar.
 *
 * @param string mode  the compose mode - 'reply' shows the button
 */
function setReplyCleanupVisibility(mode) {
    const btn = document.getElementById('replyCleanupBtn');
    if (btn) btn.style.display = (mode === 'reply') ? '' : 'none';
    hideReplyCleanupUndoBar();
}

// Convert plain-text-with-blank-lines (Claude's output) to TinyMCE-friendly HTML
function replyCleanupTextToHtml(text) {
    if (!text) return '<p><br></p>';
    // Normalise newlines, split on 2+ newlines for paragraphs, single newlines become <br>
    const normalised = text.replace(/\r\n/g, '\n');
    const paragraphs = normalised.split(/\n{2,}/);
    return paragraphs.map(p => {
        const safe = escapeHtml(p).replace(/\n/g, '<br>');
        return `<p>${safe}</p>`;
    }).join('');
}

/**
 * Sends the draft reply to ai_cleanup_reply.php and streams the AI's tidied version back into the editor.
 *
 * Keeps the original HTML for the 30-second Undo bar, and puts it back in the editor if the stream fails so no typing is lost.
 */
async function cleanupReplyDraft() {
    if (!emailEditor) return;
    if (!currentEmail || !currentEmail.ticket_id) {
        showToast(window.t('tickets.inbox_ui.no_ticket_loaded'), 'error');
        return;
    }

    const editorContent = emailEditor.getContent({ format: 'text' }).trim();
    if (editorContent === '') {
        showToast(window.t('tickets.inbox_ui.type_something_first_then_click_cleanup'), 'error');
        return;
    }

    // Stash original HTML so the undo link can restore it verbatim
    replyCleanupOriginalDraft = emailEditor.getContent();

    const cleanupBtn = document.getElementById('replyCleanupBtn');
    const sendBtn = document.getElementById('replySendBtn');
    cleanupBtn.disabled = true;
    sendBtn.disabled = true;
    cleanupBtn.classList.add('is-loading');
    cleanupBtn.innerHTML = '<span class="spinner-inline"></span> Cleaning up…';
    hideReplyCleanupUndoBar();

    // Clear the editor — we'll stream into it.
    emailEditor.setContent('<p><em style="color:#999;">Cleaning up…</em></p>');

    let buffer = '';
    let firstChunk = true;
    let streamFailed = false;

    try {
        const res = await fetch(API_BASE + 'ai_cleanup_reply.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                ticket_id: currentEmail.ticket_id,
                draft_text: editorContent,
            }),
        });

        if (!res.ok || !res.body) {
            throw new Error('HTTP ' + res.status);
        }

        const reader = res.body.getReader();
        const decoder = new TextDecoder();
        let sseBuffer = '';

        while (true) {
            const { value, done } = await reader.read();
            if (done) break;
            sseBuffer += decoder.decode(value, { stream: true });

            // Split on SSE event boundaries (\n\n)
            let idx;
            while ((idx = sseBuffer.indexOf('\n\n')) !== -1) {
                const block = sseBuffer.slice(0, idx);
                sseBuffer = sseBuffer.slice(idx + 2);

                let eventName = '';
                let dataLine = '';
                for (const line of block.split('\n')) {
                    if (line.startsWith('event: ')) eventName = line.slice(7).trim();
                    else if (line.startsWith('data: ')) dataLine += line.slice(6);
                }
                if (!dataLine) continue;
                let payload;
                try { payload = JSON.parse(dataLine); } catch { continue; }

                if (eventName === 'text') {
                    if (firstChunk) {
                        emailEditor.setContent('');
                        firstChunk = false;
                    }
                    buffer += payload.delta || '';
                    emailEditor.setContent(replyCleanupTextToHtml(buffer));
                } else if (eventName === 'error') {
                    streamFailed = true;
                    showToast(payload.message || 'Cleanup failed', 'error');
                    break;
                }
                // 'usage' / 'done' events are ignored for this UI
            }

            if (streamFailed) break;
        }
    } catch (err) {
        streamFailed = true;
        console.error('Cleanup error:', err);
        showToast('Cleanup failed: ' + err.message, 'error');
    }

    cleanupBtn.disabled = false;
    sendBtn.disabled = false;
    cleanupBtn.classList.remove('is-loading');
    cleanupBtn.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align: -2px; margin-right: var(--space-1, 4px);"><path d="M12 3l1.9 5.8L20 10l-5 4.5L16.5 21 12 17.8 7.5 21 9 14.5 4 10l6.1-1.2z"/></svg> Cleanup';

    if (streamFailed) {
        // Restore the user's original draft so they don't lose their typing
        if (replyCleanupOriginalDraft !== null) {
            emailEditor.setContent(replyCleanupOriginalDraft);
        }
        return;
    }

    showReplyCleanupUndoBar();
}

/** Shows the Undo bar after an AI cleanup with a 30-second countdown, then hides it. */
function showReplyCleanupUndoBar() {
    const bar = document.getElementById('replyCleanupUndoBar');
    const timer = document.getElementById('replyCleanupUndoTimer');
    if (!bar) return;
    bar.style.display = 'block';

    let secondsLeft = 30;
    timer.textContent = `(${secondsLeft}s)`;

    if (replyCleanupCountdownTimer) clearInterval(replyCleanupCountdownTimer);
    replyCleanupCountdownTimer = setInterval(() => {
        secondsLeft--;
        if (secondsLeft <= 0) {
            hideReplyCleanupUndoBar();
        } else {
            timer.textContent = `(${secondsLeft}s)`;
        }
    }, 1000);

    if (replyCleanupUndoTimer) clearTimeout(replyCleanupUndoTimer);
    replyCleanupUndoTimer = setTimeout(hideReplyCleanupUndoBar, 30000);
}

/** Hides the AI cleanup Undo bar and stops its countdown timers. */
function hideReplyCleanupUndoBar() {
    const bar = document.getElementById('replyCleanupUndoBar');
    if (bar) bar.style.display = 'none';
    if (replyCleanupUndoTimer) {
        clearTimeout(replyCleanupUndoTimer);
        replyCleanupUndoTimer = null;
    }
    if (replyCleanupCountdownTimer) {
        clearInterval(replyCleanupCountdownTimer);
        replyCleanupCountdownTimer = null;
    }
}

// Wire the Undo link once on first inbox.js load
document.addEventListener('DOMContentLoaded', function() {
    const undoLink = document.getElementById('replyCleanupUndoLink');
    if (undoLink) {
        undoLink.addEventListener('click', function(e) {
            e.preventDefault();
            if (replyCleanupOriginalDraft !== null && emailEditor) {
                emailEditor.setContent(replyCleanupOriginalDraft);
                showToast(window.t('tickets.inbox_ui.restored_your_original_draft'), 'success');
            }
            hideReplyCleanupUndoBar();
        });
    }
});

/**
 * GH #560: show "Send and set to <status>" beside Send for a reply or forward on a ticket,
 * when Tickets -> Settings names a status for it (window.SEND_AND_WAIT).
 */
function syncSendAndWaitButton() {
    const btn = document.getElementById('replySendWaitBtn');
    if (!btn) return;
    const on = !!(window.SEND_AND_WAIT && currentEmail && currentEmail.ticket_id && (composeMode === 'reply' || composeMode === 'forward'));
    btn.style.display = on ? '' : 'none';
    if (on) btn.textContent = t('tickets.reply_modal.send_and_set', { status: window.SEND_AND_WAIT.name });
}

// Send email via Microsoft Graph API
/**
 * @param boolean andWait  true for "Send and set to <status>" (GH #560)
 */
async function sendEmail(andWait = false) {
    return trackTicketWrite(() => sendEmailNow(andWait === true));
}

/** Send the reply / forward in the email modal. The body of sendEmail(), counted as one write by trackTicketWrite(). */
async function sendEmailNow(andWait = false) {
    // Get values from form
    const to = document.getElementById('emailTo').value.trim();
    const cc = document.getElementById('emailCc').value.trim();
    const subject = document.getElementById('emailSubject').value;
    const body = emailEditor ? emailEditor.getContent() : '';

    // Basic validation
    if (!to) {
        showToast(window.t('tickets.inbox_ui.please_enter_a_recipient_email_address'), 'error');
        return;
    }
    if (!subject) {
        showToast(window.t('tickets.inbox_ui.please_enter_a_subject'), 'error');
        return;
    }

    // GH #563: no autosave while sending - the server deletes the draft once it has gone.
    replyDraft.sending = true;
    clearTimeout(replyDraft.timer);

    // Get send button and show loading state
    // GH #560: the button that was pressed - Send, or Send and set to <status>.
    const sendBtn = document.getElementById(andWait ? 'replySendWaitBtn' : 'replySendBtn') || document.querySelector('#emailModal .btn-primary');
    const originalText = sendBtn.textContent;
    sendBtn.disabled = true;
    sendBtn.textContent = 'Sending...';

    try {
        // Convert attachments to base64
        const attachmentData = await prepareAttachments();

        // Send the email
        const response = await fetch(API_BASE + 'send_email.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                to: to,
                cc: cc,
                subject: subject,
                body: body,
                ticket_id: currentEmail ? currentEmail.ticket_id : null,
                mailbox_id: replyMailboxId(),   // GH #677: null keeps the original/server fallback
                type: composeMode,
                attachments: attachmentData,
                send_and_wait: andWait ? 1 : 0   // GH #560: the server takes the status from Tickets -> Settings
            })
        });

        // Get raw response text first to handle non-JSON errors
        const responseText = await response.text();
        let data;
        try {
            data = JSON.parse(responseText);
        } catch (parseError) {
            console.error('Raw response:', responseText);
            showToast('Server error: ' + responseText.substring(0, 200), 'error');
            return;
        }

        if (data.success) {
            showToast(window.t('tickets.inbox_ui.email_sent_successfully'), 'success');
            replyDraft.sent = true;   // GH #563: gone, so closing must not keep it again
            closeEmailModal();
            // Refresh the current view to show the sent email
            if (currentEmail) {
                selectEmail(selectedEmailId, {refresh: true});
            }
        } else {
            showToast('Failed to send email: ' + data.error, 'error');
        }
    } catch (error) {
        console.error('Error sending email:', error);
        showToast('Error sending email: ' + error.message, 'error');
    } finally {
        // Restore button state
        sendBtn.disabled = false;
        sendBtn.textContent = originalText;
        // GH #563: a send that failed leaves the reply open - keep saving it.
        replyDraft.sending = false;
    }
}

// Prepare attachments by converting to base64
async function prepareAttachments() {
    const attachments = [];

    for (const file of emailAttachments) {
        const base64 = await fileToBase64(file);
        attachments.push({
            name: file.name,
            type: file.type || 'application/octet-stream',
            content: base64
        });
    }

    return attachments;
}

// Convert file to base64
function fileToBase64(file) {
    return new Promise((resolve, reject) => {
        const reader = new FileReader();
        reader.onload = () => {
            // Remove the data URL prefix (e.g., "data:application/pdf;base64,")
            const base64 = reader.result.split(',')[1];
            resolve(base64);
        };
        reader.onerror = reject;
        reader.readAsDataURL(file);
    });
}

// Logout
function logout() {
    showConfirm({
        title: 'Logout',
        message: 'Are you sure you want to logout?',
        okLabel: 'Logout',
        okClass: 'primary',
        onConfirm: () => { window.location.href = 'analyst_logout.php'; }
    });
}

// New Ticket Modal Functions
/**
 * The ticket's custom fields (#179), drawn into the properties panel beside
 * the built-in ones. Each saves as it changes, through updateTicket() - so the
 * history row is written by the server, not here.
 */
async function loadTicketCustomFields(ticketId) {
    const isCurrent = ticketReadGuard(ticketId);
    const box = document.getElementById('ticketCustomFields');
    if (!box || !window.TicketFields) return;
    try {
        const r = await fetch(API_BASE + 'get_ticket_custom_fields.php?ticket_id=' + encodeURIComponent(ticketId));
        const d = await r.json();
        if (!isCurrent()) return;
        if (!d.success) throw new Error(d.error);
        // Drawn only if the ticket is still the one on screen.
        if (!currentEmail || String(currentEmail.ticket_id) !== String(ticketId)) return;
        box.innerHTML = TicketFields.render(d.fields || [], { variant: 'toolbar', onchange: 'saveTicketCustomField(this)' });
    } catch (e) {
        if (!isCurrent()) return;
        box.innerHTML = window.TicketWorkspace?.isActive()
            ? '<div role="alert">' + escapeHtml(t('tickets.workspace.unavailable')) + '</div>' : '';
    }
}

async function saveTicketCustomField(el) {
    const ticketId = currentEmail && currentEmail.ticket_id;
    if (!ticketId) return;
    try {
        const r = await fetch(API_BASE + 'save_ticket_custom_fields.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ ticket_id: ticketId, values: { [el.dataset.tfKey]: el.value } })
        });
        const d = await r.json();
        if (!d.success) throw new Error(d.error);
        window.TicketWorkspace?.propertySaved(el);
        showToast(tf('common.ticket_fields.saved', 'Saved'), 'success');
    } catch (e) {
        showToast(e.message || 'Error', 'error');
        // Put the stored value back, so the screen never shows a value the
        // database does not hold.
        loadTicketCustomFields(ticketId);
    }
}

/**
 * Shrink the reading pane's header to the subject alone once the thread is
 * scrolled, and bring it back in full at the top - the header never scrolls, so
 * on a long thread it was a third of the pane spent on lines already read.
 * Two thresholds, so a scroll resting near the boundary does not flicker.
 * Desktop only: the phone has its own collapsed header.
 */
function watchPaneCompact(pane) {
    if (pane?.classList.contains('ticket-workspace')) return;
    const body = pane && pane.querySelector('.email-body');
    pane && pane.classList.remove('pane-compact');
    if (!body || !window.matchMedia('(min-width: 769px)').matches) return;
    // TRAP: folding the header gives the thread its height. On a thread only a
    // little taller than the pane, that leaves nothing to scroll, the browser
    // snaps scrollTop to 0, the header unfolds and the thread scrolls again - a
    // loop, and an animated one since the fold is animated. So only fold when the
    // thread would still scroll past the lower threshold afterwards.
    const folds = () => ['.email-meta', '.pane-strips']
        .reduce((h, sel) => h + (pane.querySelector(sel)?.offsetHeight || 0), 0) + 30;
    body.addEventListener('scroll', () => {
        const compact = pane.classList.contains('pane-compact');
        if (!compact && body.scrollTop > 60 && body.scrollHeight - body.clientHeight - folds() > 10) pane.classList.add('pane-compact');
        else if (compact && body.scrollTop < 10) pane.classList.remove('pane-compact');
    }, { passive: true });
}

/**
 * The reading pane's Links strip on a desktop is ONE row (reading-pane.css):
 * "Links", then the pills in a box that takes whatever width is left, then
 * Link to… - so the button never wraps onto a line of its own. Each pill's name
 * truncates as the box narrows; once a name would be squeezed below a few
 * characters, the last pills fold away into a "+N" chip that unfolds the strip
 * (and "Less" folds it again).
 *
 * Measured, not breakpointed: it re-fits whenever the strip is resized (window,
 * column drags, the AI summary opening) and whenever a loader adds pills - the
 * equipment, CMDB, domain, project and task pills all arrive after the strip.
 * Only the chip and classes change here, never the box's children, so the
 * MutationObserver cannot set itself off.
 *
 * The phone (the strip moves into the Links sheet) and the workspace's Links tab
 * keep wrapping: there the pill box is display: contents and this returns early.
 */
let linksStripWatch = null;
function watchLinksStrip(pane) {
    linksStripWatch?.disconnect();
    linksStripWatch = null;
    const strip = pane?.querySelector('.pane-strips > .links-strip');
    const box = strip?.querySelector('.links-strip-pills');
    if (!box || typeof ResizeObserver === 'undefined') return;
    let queued = false;
    const refit = () => {
        if (queued) return;
        queued = true;
        requestAnimationFrame(() => { queued = false; fitLinksStrip(strip); });
    };
    const ro = new ResizeObserver(refit);
    const mo = new MutationObserver(refit);
    ro.observe(strip);
    mo.observe(box, { childList: true, subtree: true });
    linksStripWatch = { disconnect() { ro.disconnect(); mo.disconnect(); } };
    refit();
}

/** A name squeezed to a stub: truncated AND under ~4 characters wide. */
const LINK_PILL_MIN_TEXT = 48;

/** Folds the strip's last pills into the "+N" chip until the rest fit, and titles the truncated names. */
function fitLinksStrip(strip) {
    const box = strip.querySelector('.links-strip-pills');
    const more = strip.querySelector('.links-strip-more');
    if (!box || !more) return;
    const pills = [...box.querySelectorAll('.pm-ticket-badge')];
    pills.forEach(p => p.classList.remove('pill-folded'));
    more.hidden = true;
    if (getComputedStyle(box).display !== 'flex' || !box.clientWidth) return;

    if (strip.classList.contains('links-unfolded')) {
        more.hidden = false;
        more.textContent = t('tickets.links.less');
        more.removeAttribute('aria-label');
    } else if (pills.length > 1) {
        const squeezed = () => box.scrollWidth > box.clientWidth + 1 || pills.some(p => {
            const name = p.querySelector('.pill-text');
            return !p.classList.contains('pill-folded') && name
                && name.scrollWidth > name.clientWidth && name.clientWidth < LINK_PILL_MIN_TEXT;
        });
        if (squeezed()) {
            let folded = 0;
            more.hidden = false;
            more.textContent = '+' + pills.length;   // room for the widest count before measuring
            for (let i = pills.length - 1; i > 0 && (folded === 0 || squeezed()); i--) {
                pills[i].classList.add('pill-folded');
                folded++;
                more.textContent = '+' + folded;
            }
            more.setAttribute('aria-label', t('tickets.links.more_label', { count: folded }));
        }
    }

    // A truncated name is still readable on hover. The pill's own title (the
    // status, the class, the expiry...) follows it, as it would on the pill.
    pills.forEach(p => {
        const name = p.querySelector('.pill-text');
        if (!name) return;
        if (name.scrollWidth > name.clientWidth) {
            name.title = name.textContent.trim() + (p.title ? ' - ' + p.title : '');
        } else {
            name.removeAttribute('title');
        }
    });
}

/** The "+N" / "Less" chip: unfolds the whole strip onto as many lines as it needs, or folds it back to one. */
function toggleLinksStripMore(btn) {
    const strip = btn.closest('.links-strip');
    strip.classList.toggle('links-unfolded');
    fitLinksStrip(strip);
}

/**
 * The toolbar's More menu (desktop). Built from the toolbar's own secondary
 * buttons each time it opens, so it can never offer something the toolbar does
 * not - the Write up button only exists on a closed ticket, for one.
 */
function togglePaneMoreMenu(event) {
    event.stopPropagation();
    const menu = document.getElementById('paneMoreMenu');
    if (!menu) return;
    if (!menu.hidden) { menu.hidden = true; return; }
    const toolbar = menu.closest('.action-toolbar');
    menu.innerHTML = '';
    toolbar.querySelectorAll('.pane-secondary').forEach(btn => {
        const item = document.createElement('button');
        item.type = 'button';
        item.innerHTML = btn.innerHTML;
        if (btn.classList.contains('action-btn-danger')) item.classList.add('is-danger');
        item.addEventListener('click', () => { menu.hidden = true; btn.click(); });
        menu.appendChild(item);
    });
    menu.insertAdjacentHTML('beforeend', buildWorkspaceAction(currentEmail));
    menu.hidden = false;
    // The menu hangs leftwards from More (right: 0 in reading-pane.css). When the
    // toolbar wraps and More starts a new line, that runs past the pane's left
    // edge and the pane clips it - so open it rightwards instead when it would.
    menu.style.left = '';
    menu.style.right = '';
    const pane = menu.closest('.reading-pane') || document.body;
    if (menu.getBoundingClientRect().left < pane.getBoundingClientRect().left) {
        menu.style.left = '0';
        menu.style.right = 'auto';
    }
    const close = e => { if (!menu.contains(e.target)) { menu.hidden = true; document.removeEventListener('click', close); } };
    setTimeout(() => document.addEventListener('click', close), 0);
}

function openNewTicketModal() {
    // Clear form. The requester picker owns the name/email fields now, so it
    // resets them — clearing them here as well would fight it.
    initRequesterPicker();
    reqReset();
    document.getElementById('newTicketSubject').value = '';
    document.getElementById('newTicketBody').value = '';
    if (newTicketEditor) newTicketEditor.setContent('');
    const sensEl = document.getElementById('newTicketSensitivity');
    if (sensEl) sensEl.value = 'normal';

    // Populate department dropdown
    const deptSelect = document.getElementById('newTicketDepartment');
    deptSelect.innerHTML = '<option value="">-- Select --</option>' +
        departments.map(d => `<option value="${d.id}">${escapeHtml(d.name)}</option>`).join('');

    // Populate ticket type dropdown
    const typeSelect = document.getElementById('newTicketType');
    typeSelect.innerHTML = '<option value="">-- Select --</option>' +
        ticketTypes.map(t => `<option value="${t.id}">${escapeHtml(t.name)}</option>`).join('');

    fillNewTicketPriorities(ticketPriorities);

    // The consolidated view (#1554): ask which company, because the board holds
    // several and a new ticket has to land in exactly one of them.
    const coRow = document.getElementById('newTicketCompanyRow');
    const coSel = document.getElementById('newTicketCompany');
    if (coRow && coSel) {
        if (allCompaniesView && moveCompanies.length > 1) {
            coSel.innerHTML = '<option value="">' + escapeHtml(t('tickets.new_ticket_modal.select_company')) + '</option>' +
                moveCompanies.map(c => `<option value="${c.id}">${escapeHtml(c.name)}</option>`).join('');
            coSel.value = '';
            coRow.hidden = false;
            // The type list depends on the company, so it cannot be filled in
            // until one is chosen — see the change handler below.
            typeSelect.innerHTML = '<option value="">' + escapeHtml(t('tickets.new_ticket_modal.select_company_first')) + '</option>';
            typeSelect.disabled = true;
            fillNewTicketPriorities(null);
            preselectNewTicketCompany(coSel);
        } else {
            coRow.hidden = true;
            typeSelect.disabled = false;
        }
    }

    // Populate the "Send replies from" mailbox dropdown for the active company.
    loadNewTicketMailboxes();
    loadNewTicketCustomFields();
    syncNewTicketDepartment();   // GH #218

    document.getElementById('newTicketModal').classList.add('active');
    initNewTicketEditor();
    // TRAP: do not focus the Requester box here - focusing it opens the list of
    // people, which then covers the subject and the editor's toolbar (Ed, #595).
}

/*
 * GH #595: the New ticket description as a rich editor that takes pasted and
 * dropped pictures. Made once, the first time the view opens, and emptied on every
 * opening after that. The toolbar offers only what the server keeps
 * (includes/html_sanitise.php: paragraphs, emphasis, lists, links, tables,
 * headings) - a colour or font picked here would vanish on save. If TinyMCE is not
 * there the textarea stays a textarea and the form sends plain text as before.
 */
let newTicketEditor = null;
const NT_IMAGE_MAX_SIDE = 1600;            // px - a full-screen screenshot stays readable
const NT_IMAGE_MAX_BYTES = 6 * 1024 * 1024; // after scaling; the server's own limit is 10 MB

function initNewTicketEditor() {
    if (newTicketEditor || typeof tinymce === 'undefined' || initNewTicketEditor.busy) return;
    initNewTicketEditor.busy = true;
    const isDark = (document.documentElement.getAttribute('data-theme-mode') || 'light') === 'dark';
    tinymce.init({
        cache_suffix: '?v=' + tinymce.majorVersion + '.' + tinymce.minorVersion,
        selector: '#newTicketBody',
        license_key: 'gpl',
        height: 360,
        menubar: false,
        branding: false,
        promotion: false,
        skin: isDark ? 'oxide-dark' : 'oxide',
        content_css: isDark ? 'dark' : 'default',
        plugins: ['autolink', 'lists', 'link', 'image', 'table'],
        toolbar: 'undo redo | blocks | bold italic underline strikethrough | bullist numlist | link image table | removeformat',
        block_formats: 'Paragraph=p; Heading 1=h1; Heading 2=h2; Heading 3=h3',
        placeholder: document.getElementById('newTicketBody').getAttribute('placeholder') || '',
        // Pasted, dropped and uploaded pictures all come through here and go into
        // the HTML as data: images; the server stores them as the ticket's
        // inline pictures (includes/ticket_inline_images.php).
        paste_data_images: true,
        automatic_uploads: true,
        images_file_types: 'png,jpg,jpeg,gif,webp',
        image_dimensions: false,
        images_upload_handler: blobInfo => newTicketImageDataUrl(blobInfo.blob()),
        content_style: 'body { font-family: Segoe UI, Tahoma, Geneva, Verdana, sans-serif; font-size: 14px; } img { max-width: 100%; height: auto; } @media (pointer: coarse) { body { font-size: 16px; } }',
        setup: editor => {
            editor.on('init', () => { newTicketEditor = editor; initNewTicketEditor.busy = false; });
        }
    }).catch(() => { initNewTicketEditor.busy = false; });
}

/**
 * A pasted picture as a data URL, scaled so its longest side is at most
 * NT_IMAGE_MAX_SIDE. A PNG stays PNG (a screenshot of a window may be transparent
 * and is sharper lossless); a photo becomes a JPEG. A GIF is kept as it is so an
 * animation survives. The same approach as the Knowledge editor (kbEmbedImage).
 */
function newTicketImageDataUrl(blob) {
    const msg = (k, fallback) => tf('tickets.new_ticket_modal.' + k, fallback);
    const read = b => new Promise((ok, bad) => { const r = new FileReader(); r.onload = () => ok(r.result); r.onerror = () => bad(msg('picture_unreadable', 'That picture could not be read.')); r.readAsDataURL(b); });
    const fits = url => url.length <= NT_IMAGE_MAX_BYTES * 4 / 3 ? url : Promise.reject(msg('picture_too_big', 'That picture is too large to add, even scaled down. Try a smaller one.'));
    if (!/^image\/(png|jpe?g|gif|webp)$/.test(blob.type)) {
        return Promise.reject(msg('picture_type', 'Choose a PNG, JPEG, GIF or WebP picture.'));
    }
    if (blob.type === 'image/gif') return read(blob).then(fits);
    return read(blob).then(url => new Promise((ok, bad) => {
        const img = new Image();
        img.onload = () => {
            const scale = Math.min(1, NT_IMAGE_MAX_SIDE / Math.max(img.naturalWidth, img.naturalHeight));
            if (scale === 1) { ok(url); return; }
            const c = document.createElement('canvas');
            c.width = Math.round(img.naturalWidth * scale);
            c.height = Math.round(img.naturalHeight * scale);
            c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
            ok(blob.type === 'image/png' ? c.toDataURL('image/png') : c.toDataURL('image/jpeg', 0.85));
        };
        img.onerror = () => bad(msg('picture_unreadable', 'That picture could not be read.'));
        img.src = url;
    })).then(fits);
}

/**
 * The custom fields (#179) a new ticket of the chosen type asks for, drawn
 * under the department / type / priority row. Fields on every type show before
 * a type is picked; choosing a type adds its own. Answers already typed are
 * kept when the type changes, for the fields the new type still has.
 */
let newTicketCustomFieldDefs = [];
async function loadNewTicketCustomFields() {
    const box = document.getElementById('newTicketCustomFields');
    if (!box || !window.TicketFields) return;
    const kept = TicketFields.collect(box);
    const typeId = document.getElementById('newTicketType').value;
    const coRow = document.getElementById('newTicketCompanyRow');
    const coId = coRow && !coRow.hidden ? (document.getElementById('newTicketCompany').value || '') : '';
    try {
        const r = await fetch(API_BASE + 'get_ticket_custom_fields.php?type_id=' + encodeURIComponent(typeId) + '&tenant_id=' + encodeURIComponent(coId));
        const d = await r.json();
        if (!d.success) throw new Error(d.error);
        newTicketCustomFieldDefs = (d.fields || []).map(f => Object.assign({}, f, { value: kept[f.key] !== undefined && kept[f.key] !== '' ? kept[f.key] : null }));
        box.innerHTML = TicketFields.render(newTicketCustomFieldDefs, { variant: 'form', required: true, inputClass: 'form-input', selectClass: 'form-select', labelClass: 'form-label' });
        // A boolean or dropdown kept across a type change is a string here;
        // put it back into the control the renderer just drew.
        box.querySelectorAll('[data-tf-key]').forEach(el => { if (kept[el.dataset.tfKey] !== undefined) el.value = kept[el.dataset.tfKey]; });
    } catch (e) {
        newTicketCustomFieldDefs = [];
        box.innerHTML = '';
    }
}

/**
 * GH #218: the New ticket Department box follows the company the ticket is for - the
 * one chosen on the form in the all-companies view (any company showing it, before
 * one is chosen), otherwise the active one. Hidden, its value is cleared so nothing is
 * sent and the company's default department applies on the server. The row's grid is
 * re-counted so a hidden box leaves no empty slot.
 */
function syncNewTicketDepartment() {
    const sel = document.getElementById('newTicketDepartment');
    if (!sel) return;
    const group = sel.closest('.form-group');
    const row = group && group.parentElement;
    const coRow = document.getElementById('newTicketCompanyRow');
    const asked = !!(coRow && !coRow.hidden);
    const coId = asked ? (document.getElementById('newTicketCompany').value || '') : '';
    let shown;
    if (asked && !coId) shown = deptShownAnywhere();
    else {
        const s = (coId && classificationByCompany) ? (classificationByCompany[coId] || classificationByCompany[String(coId)] || ticketClassification) : ticketClassification;
        shown = !s || s.department !== false;
    }
    group.style.display = shown ? '' : 'none';
    if (!shown) sel.value = '';
    if (row) row.style.gridTemplateColumns = 'repeat(' + Math.max(1, [...row.children].filter(c => c.style.display !== 'none').length) + ', 1fr)';
}

/**
 * GH #218: "My company for new tickets" (System -> Preferences) pre-selects a company
 * in the all-companies view. A convenience, not an authority: used only while that
 * company is still one this analyst can reach (moveCompanies is the reachable list,
 * fetched fresh), otherwise nothing is chosen and the analyst picks. The row stays on
 * show either way, and the server checks the company it is sent as it always does.
 * Read on every opening, so a change in Preferences applies without a reload.
 */
async function preselectNewTicketCompany(coSel) {
    try {
        const d = await (await fetch(sharedApiBase() + 'system/get_user_preference.php?key=tickets_new_ticket_company')).json();
        const id = d && d.success ? String(d.value || '') : '';
        if (!id || coSel.value || !moveCompanies.some(c => String(c.id) === id)) return;
        coSel.value = id;
        onNewTicketCompanyChange();
    } catch (e) { /* nothing pre-selected - the analyst chooses */ }
}

/**
 * The New Ticket priority list, on its company's default.
 * The value is the priority NAME — createTicket resolves it among that company's priorities.
 *
 * @param {Array|null} list  the company's priorities; null while the form still asks which company
 */
function fillNewTicketPriorities(list) {
    const prioSelect = document.getElementById('newTicketPriority');
    if (list === null) {
        prioSelect.innerHTML = '<option value="">' + escapeHtml(t('tickets.new_ticket_modal.select_company_first')) + '</option>';
        prioSelect.disabled = true;
        return;
    }
    prioSelect.disabled = false;
    if (!list.length) {
        // Priorities not loaded yet: leave it to the server, which gives the company's default.
        prioSelect.innerHTML = '<option value=""></option>';
        return;
    }
    prioSelect.innerHTML = list.map(p => `<option value="${escapeHtml(p.name)}">${escapeHtml(p.name)}</option>`).join('');
    const def = defaultPriorityOf(list);
    if (def) prioSelect.value = def.name;
}

/**
 * Refill the New Ticket type list once a company is chosen (#1554).
 *
 * ⚠️ The types have to follow the CHOSEN company, not the active one. Offering
 * the active company's list and then filing the ticket under a different one is
 * how you end up with a type that company has hidden — or does not have at all.
 */
function onNewTicketCompanyChange() {
    const coSel = document.getElementById('newTicketCompany');
    const typeSelect = document.getElementById('newTicketType');
    if (!coSel || !typeSelect) return;
    const id = coSel.value ? Number(coSel.value) : null;
    if (id == null) {
        typeSelect.innerHTML = '<option value="">' + escapeHtml(t('tickets.new_ticket_modal.select_company_first')) + '</option>';
        typeSelect.disabled = true;
        fillNewTicketPriorities(null);
        syncNewTicketDepartment();
        return;
    }
    fillNewTicketPriorities(prioritiesForTicket({ tenant_id: id }));
    const list = (ticketTypesByCompany && (ticketTypesByCompany[id] || ticketTypesByCompany[String(id)])) || ticketTypes;
    typeSelect.innerHTML = '<option value="">' + escapeHtml(t('tickets.new_ticket_modal.select_placeholder')) + '</option>' +
        list.map(ty => `<option value="${ty.id}">${escapeHtml(ty.name)}</option>`).join('');
    typeSelect.disabled = false;
    loadNewTicketCustomFields();
    loadNewTicketMailboxes();   // GH #218: the mailboxes follow the chosen company too
    syncNewTicketDepartment();   // ...and whether Department is asked
}

// Load the mailboxes this ticket can be sent from - the company chosen on the form
// in the all-companies view (GH #218), otherwise the active one - and populate the
// New Ticket modal's mailbox picker. Fires async; the modal can open before it returns.
async function loadNewTicketMailboxes() {
    const sel = document.getElementById('newTicketMailbox');
    const label = document.getElementById('newTicketCompanyLabel');
    const hint = document.getElementById('newTicketMailboxHint');
    if (!sel) return;
    const coRow = document.getElementById('newTicketCompanyRow');
    const coId = coRow && !coRow.hidden ? (document.getElementById('newTicketCompany').value || '') : '';
    sel.innerHTML = '<option value="">Loading…</option>';
    if (label) label.textContent = '';
    if (hint) hint.textContent = '';
    try {
        const r = await fetch(API_BASE + 'get_sendable_mailboxes.php' + (coId ? '?tenant_id=' + encodeURIComponent(coId) : ''), { credentials: 'same-origin' });
        if (coRow && !coRow.hidden && (document.getElementById('newTicketCompany').value || '') !== coId) return;   // the choice moved on meanwhile
        const d = await r.json();
        if (!d.success) throw new Error(d.error || 'failed');

        // Show which company these mailboxes belong to (multi-company installs only).
        if (label && d.multi_tenant && d.tenant_name) label.textContent = ' — ' + d.tenant_name;

        if (!d.mailboxes || !d.mailboxes.length) {
            sel.innerHTML = '<option value="">(no sendable mailbox)</option>';
            if (hint) hint.textContent = d.multi_tenant
                ? "No active, signed-in mailbox for this company — you can still create the ticket, but replies can't be emailed until one is set up."
                : "No active, signed-in mailbox — you can still create the ticket, but replies can't be emailed until one is set up.";
            return;
        }
        // Server orders pinned-to-company first, so the first option is the sensible default.
        sel.innerHTML = d.mailboxes.map(m =>
            `<option value="${m.id}">${escapeHtml(m.name)}${m.pinned ? '' : ' (shared)'}</option>`
        ).join('');
    } catch (e) {
        sel.innerHTML = '<option value="">(could not load mailboxes)</option>';
    }
}

/** Closes the New ticket dialog. */
function closeNewTicketModal() {
    document.getElementById('newTicketModal').classList.remove('active');
}

/**
 * Creates a ticket from the New ticket dialog through create_ticket.php, then refreshes the folder counts and list.
 *
 * Sends either the chosen requester's user_id or a typed name and address for someone new, never both. On the consolidated all-companies view a company must be picked too.
 */
async function createNewTicket() {
    const fromName = document.getElementById('newTicketFromName').value.trim();
    const fromEmail = document.getElementById('newTicketFromEmail').value.trim();
    const subject = document.getElementById('newTicketSubject').value.trim();
    // GH #595: from the editor, its HTML (pictures included) plus a plain-text copy;
    // without one, the textarea's text as before.
    let body = document.getElementById('newTicketBody').value.trim();
    let bodyHtml = '';
    if (newTicketEditor) {
        try { await newTicketEditor.uploadImages(); } catch (e) { /* a picture that failed was already reported by the editor */ }
        body = newTicketEditor.getContent({ format: 'text' }).trim();
        const html = newTicketEditor.getContent();
        bodyHtml = (body !== '' || /<img\b/i.test(html)) ? html : '';
    }
    const departmentId = document.getElementById('newTicketDepartment').value;
    const ticketTypeId = document.getElementById('newTicketType').value;
    const priority = document.getElementById('newTicketPriority').value;
    const mailboxId = document.getElementById('newTicketMailbox').value;

    // Validate required fields. Two valid shapes now: a requester chosen from
    // the picker, or a name and address typed for somebody genuinely new.
    if (!reqChosenUser) {
        if (!fromName || !fromEmail) {
            showToast(t('tickets.new_ticket_modal.requester_required'), 'error');
            document.getElementById('reqSearch').focus();
            return;
        }
    }
    if (!subject) {
        showToast(window.t('tickets.inbox_ui.please_enter_a_subject'), 'error');
        return;
    }

    // The consolidated view (#1554): a company is REQUIRED here and nowhere else.
    // The board holds several, so there is no active one to fall back on that
    // would not be a guess — and the company decides the ticket number, the
    // mailbox and the SLA, none of which can be quietly re-decided afterwards.
    const newTicketCompanyRow = document.getElementById('newTicketCompanyRow');
    const newTicketCompanyEl  = document.getElementById('newTicketCompany');
    const companyAsked = !!(newTicketCompanyRow && !newTicketCompanyRow.hidden);
    const newTicketCompanyId = companyAsked && newTicketCompanyEl ? newTicketCompanyEl.value : '';
    if (companyAsked && !newTicketCompanyId) {
        showToast(t('tickets.new_ticket_modal.company_required'), 'error');
        return;
    }
    // Custom fields required when logging (#179). The server refuses too; this
    // only saves a round trip and points at the field.
    const cfBox = document.getElementById('newTicketCustomFields');
    const cfMissing = window.TicketFields ? TicketFields.firstMissing(cfBox, newTicketCustomFieldDefs) : null;
    if (cfMissing) {
        showToast(tf('common.ticket_fields.required', 'Fill in {name}', { name: cfMissing }), 'error');
        return;
    }

    // Get the create button and show loading state
    const createBtn = document.querySelector('#newTicketModal .btn-primary');
    const originalText = createBtn.textContent;
    createBtn.disabled = true;
    createBtn.textContent = 'Creating...';

    try {
        const response = await fetch(API_BASE + 'create_ticket.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                // The id when one was chosen, the typed pair when it was not.
                // Never both: a stale name beside a chosen person is exactly the
                // ambiguity this replaced.
                user_id: reqChosenUser ? reqChosenUser.id : null,
                from_name: reqChosenUser ? '' : fromName,
                from_email: reqChosenUser ? '' : fromEmail,
                subject: subject,
                body: body,
                body_html: bodyHtml,
                department_id: departmentId || null,
                ticket_type_id: ticketTypeId || null,
                priority: priority,
                mailbox_id: mailboxId || null,
                // Normal / Confidential (discussion #62).
                sensitivity: (document.getElementById('newTicketSensitivity') || {}).value || 'normal',
                // #1554: only sent from the consolidated view, where it was asked for.
                tenant_id: newTicketCompanyId || null,
                // Custom fields (#179): always sent from this form, so the ones
                // required when logging are enforced; '' leaves one unanswered.
                custom_fields: window.TicketFields ? TicketFields.collect(cfBox) : {}
            })
        });

        const data = await response.json();

        if (data.success) {
            closeNewTicketModal();
            // Refresh the view
            loadFolderCounts();
            loadEmails();
            showToast('Ticket created successfully: ' + data.ticket_number, 'success');
            // GH #595: a picture the server could not keep is said, never lost silently.
            const skipped = data.pictures ? Number(data.pictures.skipped || 0) : 0;
            if (skipped > 0) {
                showToast(tf('tickets.new_ticket_modal.pictures_skipped', 'The ticket was created, but {count} picture(s) could not be added.', { count: skipped }), 'error');
            }
        } else {
            showToast('Error creating ticket: ' + data.error, 'error');
        }
    } catch (error) {
        console.error('Error:', error);
        showToast(window.t('tickets.inbox_ui.failed_to_create_ticket'), 'error');
    } finally {
        createBtn.disabled = false;
        createBtn.textContent = originalText;
    }
}

// ============================================
// Requester picker (discussion #54)
//
// One field replacing the old name + email pair. The email was already the
// identity — TicketsService looks the requester up by address — so the name box
// was doing nothing whenever the person existed, and a typo in the address
// silently created a second, ghost requester. Both of those are what this fixes.
//
// Shape, and why:
//   · Typeahead inline, NOT a modal. Raising a ticket on someone's behalf is a
//     tens-of-times-a-day action; a second surface to open and close is friction
//     paid every time to help a rare case. The modal still exists, behind the
//     magnifier, for when you want to browse rather than search.
//   · "+ Add someone new" is ALWAYS the last row, not a zero-results state. If
//     you are adding a Dan and a Dan already exists, a no-matches trigger would
//     never appear — the one time you most need it.
//   · Choosing sends user_id. The server re-checks it with analystCanAccessUser:
//     the list being scoped governs what is easy to pick, not what can be sent.
// ============================================

let reqChosenUser = null;      // {id, name, email, company} or null
let reqSearchTimer = null;
let reqActiveIndex = -1;       // keyboard cursor into reqLastResults
let reqLastResults = [];

/**
 * Returns the requester picker's elements (search box, results list, chosen chip, new-person fields) in one object.
 */
function reqEls() {
    return {
        picker:  document.getElementById('reqPicker'),
        input:   document.getElementById('reqSearch'),
        results: document.getElementById('reqResults'),
        chosen:  document.getElementById('reqChosen'),
        newBox:  document.getElementById('reqNew'),
        name:    document.getElementById('newTicketFromName'),
        email:   document.getElementById('newTicketFromEmail')
    };
}

/** Back to the empty state: nothing chosen, nothing typed, no new-person form. */
function reqReset() {
    const e = reqEls();
    if (!e.input) return;
    reqChosenUser = null;
    reqLastResults = [];
    reqActiveIndex = -1;
    e.input.value = '';
    e.results.hidden = true;
    e.results.innerHTML = '';
    e.input.setAttribute('aria-expanded', 'false');
    e.chosen.hidden = true;
    e.picker.hidden = false;
    e.newBox.hidden = true;
    if (e.name) e.name.value = '';
    if (e.email) e.email.value = '';
}

/** Hides the requester results list and resets the keyboard cursor. */
function reqCloseList() {
    const e = reqEls();
    if (!e.results) return;
    e.results.hidden = true;
    e.input.setAttribute('aria-expanded', 'false');
    reqActiveIndex = -1;
}

/** Commit a chosen requester and swap the input for the chip. */
function reqChoose(user) {
    const e = reqEls();
    reqChosenUser = user;
    document.getElementById('reqChosenAvatar').textContent = inboxInitials(user.name || user.email || '?');
    document.getElementById('reqChosenName').textContent = user.name || '(no name)';
    document.getElementById('reqChosenEmail').textContent = user.email || '';
    const comp = document.getElementById('reqChosenCompany');
    // The company is the confirmation that you picked the right Daniel, so it
    // shows only when there is more than one to confuse.
    if (user.company) { comp.textContent = user.company; comp.hidden = false; }
    else { comp.hidden = true; }
    e.picker.hidden = true;
    e.newBox.hidden = true;
    e.chosen.hidden = false;
    reqCloseList();
}

/** Reveal the new-person fields, pre-filled from whatever was typed. */
function reqShowNew(term) {
    const e = reqEls();
    const looksLikeEmail = term.indexOf('@') !== -1;
    e.newBox.hidden = false;
    // Put what they typed where it belongs, then land focus on the empty one —
    // retyping a name you have already typed is the thing that makes a fallback
    // feel like a punishment.
    if (looksLikeEmail) {
        e.email.value = term;
        e.name.value = '';
        e.name.focus();
    } else {
        e.name.value = term;
        e.email.value = '';
        e.email.focus();
    }
    reqCloseList();
}

/**
 * Draws the requester typeahead results, always ending with an "Add someone new" row, and remembers them for keyboard selection.
 *
 * @param Array users   people returned by get_users.php
 * @param string term   what was typed, used in the add row's label
 */
function reqRenderResults(users, term) {
    const e = reqEls();
    reqLastResults = users;
    reqActiveIndex = -1;

    const rows = users.map((u, i) => {
        const name  = u.display_name || u.preferred_name || u.username || '(no name)';
        const email = u.email || u.username || '';
        const comp  = u.tenant_name ? `<span class="req-opt-company">${escapeHtml(u.tenant_name)}</span>` : '';
        return `<div class="req-opt" role="option" data-i="${i}" aria-selected="false">
                    <span class="req-opt-avatar">${escapeHtml(inboxInitials(name))}</span>
                    <span class="req-opt-text">
                        <span class="req-opt-name">${escapeHtml(name)}</span>
                        <span class="req-opt-email">${escapeHtml(email)}</span>
                    </span>${comp}
                </div>`;
    }).join('');

    // Always last, never conditional on emptiness — see the header note.
    const addLabel = term
        ? t('tickets.new_ticket_modal.requester_add_named').replace('%s', term)
        : t('tickets.new_ticket_modal.requester_add');
    const addRow = `<div class="req-opt req-opt-add" role="option" data-add="1" aria-selected="false">
                        <span class="req-opt-avatar req-opt-avatar-add">+</span>
                        <span class="req-opt-text"><span class="req-opt-name">${escapeHtml(addLabel)}</span></span>
                    </div>`;

    const empty = users.length ? '' :
        `<div class="req-empty">${escapeHtml(t('tickets.new_ticket_modal.requester_none'))}</div>`;

    e.results.innerHTML = empty + rows + addRow;
    e.results.hidden = false;
    e.input.setAttribute('aria-expanded', 'true');
}

/** Searches people (up to 8) for the requester picker through get_users.php and draws the results. */
async function reqSearch() {
    const e = reqEls();
    const term = e.input.value.trim();
    try {
        const res = await fetch(API_BASE + 'get_users.php?limit=8&search=' + encodeURIComponent(term));
        const data = await res.json();
        reqRenderResults((data.success && data.users) ? data.users : [], term);
    } catch (err) {
        reqRenderResults([], term);
    }
}

/** Move the keyboard cursor. Rows include the trailing "add" row. */
function reqMove(delta) {
    const e = reqEls();
    const opts = e.results.querySelectorAll('.req-opt');
    if (!opts.length) return;
    reqActiveIndex += delta;
    if (reqActiveIndex < 0) reqActiveIndex = opts.length - 1;
    if (reqActiveIndex >= opts.length) reqActiveIndex = 0;
    opts.forEach((o, i) => {
        const on = i === reqActiveIndex;
        o.classList.toggle('is-active', on);
        o.setAttribute('aria-selected', on ? 'true' : 'false');
        if (on) o.scrollIntoView({ block: 'nearest' });
    });
}

/**
 * Activates the requester row under the keyboard cursor.
 *
 * @return boolean  true when a row was activated (so Enter should not submit the form)
 */
function reqCommitActive() {
    const e = reqEls();
    const opts = e.results.querySelectorAll('.req-opt');
    const el = opts[reqActiveIndex];
    if (!el) return false;
    reqActivateOption(el);
    return true;
}

/** Acts on a requester row: the add row opens the new-person fields, any other row chooses that person. */
function reqActivateOption(el) {
    const e = reqEls();
    if (el.hasAttribute('data-add')) {
        reqShowNew(e.input.value.trim());
        return;
    }
    const u = reqLastResults[parseInt(el.getAttribute('data-i'), 10)];
    if (!u) return;
    reqChoose({
        id: u.id,
        name: u.display_name || u.preferred_name || u.username || '',
        email: u.email || '',
        company: u.tenant_name || ''
    });
}

/**
 * Wires the requester picker once: debounced search as you type, arrow keys, Enter and Escape, mouse picks, clear, cancel and the Browse button.
 */
function initRequesterPicker() {
    const e = reqEls();
    if (!e.input || e.input.getAttribute('data-req-ready')) return;
    e.input.setAttribute('data-req-ready', '1');

    e.input.addEventListener('input', () => {
        clearTimeout(reqSearchTimer);
        reqSearchTimer = setTimeout(reqSearch, 200);   // one request per pause
    });
    e.input.addEventListener('focus', () => { if (e.results.hidden) reqSearch(); });

    e.input.addEventListener('keydown', (ev) => {
        if (ev.key === 'ArrowDown')      { ev.preventDefault(); reqMove(1); }
        else if (ev.key === 'ArrowUp')   { ev.preventDefault(); reqMove(-1); }
        else if (ev.key === 'Enter')     { if (!e.results.hidden && reqCommitActive()) ev.preventDefault(); }
        else if (ev.key === 'Escape')    { if (!e.results.hidden) { ev.stopPropagation(); reqCloseList(); } }
    });

    e.results.addEventListener('mousedown', (ev) => {
        // mousedown, not click: blur would close the list before click landed.
        const opt = ev.target.closest('.req-opt');
        if (opt) { ev.preventDefault(); reqActivateOption(opt); }
    });

    document.addEventListener('click', (ev) => {
        if (e.picker && !e.picker.contains(ev.target)) reqCloseList();
    });
    // GH #595 (Ed): the list closes when the box loses focus - Tab, or a click into
    // the description, whose editor is an iframe, so the document click above never
    // hears it. A click on a name does not blur the box (its mousedown is
    // prevented above), so choosing someone still works.
    e.input.addEventListener('blur', () => {
        setTimeout(() => { if (!e.picker || !e.picker.contains(document.activeElement)) reqCloseList(); }, 0);
    });

    document.getElementById('reqChosenClear').addEventListener('click', () => {
        reqReset();
        e.input.focus();
    });
    document.getElementById('reqNewCancel').addEventListener('click', () => {
        e.newBox.hidden = true;
        e.name.value = '';
        e.email.value = '';
        e.input.focus();
    });
    document.getElementById('reqBrowse').addEventListener('click', openReqBrowse);
}

// ─── Browse modal: the escape hatch ──────────────────────────────────────────

/**
 * Opens the Browse people dialog, carrying across the term typed in the picker, and wires its debounced search the first time.
 */
function openReqBrowse() {
    const m = document.getElementById('reqBrowseModal');
    m.classList.add('active');
    const s = document.getElementById('reqBrowseSearch');
    s.value = document.getElementById('reqSearch').value.trim();   // carry the term across
    reqBrowseLoad();
    setTimeout(() => s.focus(), 30);
    if (!s.getAttribute('data-ready')) {
        s.setAttribute('data-ready', '1');
        let tmr = null;
        s.addEventListener('input', () => { clearTimeout(tmr); tmr = setTimeout(reqBrowseLoad, 200); });
    }
}

/** Closes the Browse people dialog. */
function closeReqBrowse() {
    document.getElementById('reqBrowseModal').classList.remove('active');
}

/** Loads up to 100 people matching the browse search through get_users.php and lists them as clickable rows. */
async function reqBrowseLoad() {
    const list = document.getElementById('reqBrowseList');
    const term = document.getElementById('reqBrowseSearch').value.trim();
    list.innerHTML = '<div class="req-empty">' + escapeHtml(t('common.loading')) + '</div>';
    try {
        const res = await fetch(API_BASE + 'get_users.php?limit=100&search=' + encodeURIComponent(term));
        const data = await res.json();
        const users = (data.success && data.users) ? data.users : [];
        if (!users.length) {
            list.innerHTML = '<div class="req-empty">' + escapeHtml(t('tickets.new_ticket_modal.requester_none')) + '</div>';
            return;
        }
        list.innerHTML = users.map(u => {
            const name = u.display_name || u.preferred_name || u.username || '(no name)';
            return `<div class="req-browse-row" data-id="${u.id}"
                         data-name="${escapeHtml(name)}"
                         data-email="${escapeHtml(u.email || '')}"
                         data-company="${escapeHtml(u.tenant_name || '')}">
                        <span class="req-opt-avatar">${escapeHtml(inboxInitials(name))}</span>
                        <span class="req-browse-name">${escapeHtml(name)}</span>
                        <span class="req-browse-email">${escapeHtml(u.email || '')}</span>
                        <span class="req-browse-company">${escapeHtml(u.tenant_name || '')}</span>
                    </div>`;
        }).join('');
    } catch (err) {
        list.innerHTML = '<div class="req-empty">' + escapeHtml(t('tickets.new_ticket_modal.requester_none')) + '</div>';
    }
}

document.addEventListener('click', function (ev) {
    const row = ev.target.closest ? ev.target.closest('.req-browse-row') : null;
    if (!row) return;
    reqChoose({
        id: parseInt(row.getAttribute('data-id'), 10),
        name: row.getAttribute('data-name'),
        email: row.getAttribute('data-email'),
        company: row.getAttribute('data-company')
    });
    closeReqBrowse();
});

// ============================================
// Search Modal Functions
// ============================================

let searchModalDragging = false;
let searchModalOffsetX = 0;
let searchModalOffsetY = 0;

/**
 * Opens the floating ticket search panel, lined up under the refresh button, makes it draggable and focuses the ticket number box.
 */
function openSearchModal() {
    const modal = document.getElementById('searchModal');
    modal.classList.add('active');

    // Position modal so right edge aligns with refresh button's right edge
    const refreshBtn = document.querySelector('.refresh-btn');
    if (refreshBtn) {
        const btnRect = refreshBtn.getBoundingClientRect();
        const modalWidth = 500; // matches CSS width
        const rightEdge = btnRect.right;
        const leftPos = rightEdge - modalWidth;

        modal.style.left = Math.max(10, leftPos) + 'px';
        modal.style.top = (btnRect.bottom + 10) + 'px';
        modal.style.transform = 'none';
    } else {
        // Fallback to center
        modal.style.left = '50%';
        modal.style.top = '100px';
        modal.style.transform = 'translateX(-50%)';
    }

    // Initialize dragging
    initSearchModalDrag();

    // Focus the first input
    document.getElementById('searchTicketNumber').focus();
}

/** Hides the ticket search panel, keeping its fields and results for when it is reopened. */
function closeSearchModal() {
    document.getElementById('searchModal').classList.remove('active');
    // Don't clear search - user can reopen to see previous results
    // Use the Clear button to reset if needed
}

// Escape always closes the panel; clicking away closes it only if the analyst
// turned that on (System > Preferences > Display). #144.
//
// The reading pane counts as INSIDE: clicking a result loads the ticket there
// rather than navigating, so a click in the pane — or in the ticket properties
// it contains — means "I am working on what the search found", not "dismiss it".
// That keeps the panel from vanishing the instant you touch the ticket you were
// looking for, which is what a literal "anything outside" rule would do.
document.addEventListener('DOMContentLoaded', function () {
    if (window.initSearchPanelDismiss && document.getElementById('searchModal')) {
        window.initSearchPanelDismiss({
            panelId: 'searchModal',
            close: closeSearchModal,
            inside: ['#readingPane']
        });
    }
});

/** Makes the ticket search panel draggable by its header, kept inside the window. */
function initSearchModalDrag() {
    const modal = document.getElementById('searchModal');
    const header = document.getElementById('searchModalHeader');

    /** Starts a drag of the search panel from its header (not from the close button). */
    header.onmousedown = function(e) {
        if (e.target.classList.contains('search-modal-close')) return;

        searchModalDragging = true;

        // Remove the transform so we can use left/top directly
        const rect = modal.getBoundingClientRect();
        modal.style.transform = 'none';
        modal.style.left = rect.left + 'px';
        modal.style.top = rect.top + 'px';

        searchModalOffsetX = e.clientX - rect.left;
        searchModalOffsetY = e.clientY - rect.top;

        /** Moves the search panel with the mouse, clamped to the viewport. */
        document.onmousemove = function(e) {
            if (!searchModalDragging) return;

            let newX = e.clientX - searchModalOffsetX;
            let newY = e.clientY - searchModalOffsetY;

            // Keep within viewport bounds
            newX = Math.max(0, Math.min(newX, window.innerWidth - modal.offsetWidth));
            newY = Math.max(0, Math.min(newY, window.innerHeight - modal.offsetHeight));

            modal.style.left = newX + 'px';
            modal.style.top = newY + 'px';
        };

        /** Ends the search panel drag and removes the move and up handlers. */
        document.onmouseup = function() {
            searchModalDragging = false;
            document.onmousemove = null;
            document.onmouseup = null;
        };
    };
}

/**
 * Runs the ticket search: by ticket number, email address and subject through search_tickets.php, or a content search when the content box is filled (that wins).
 */
async function performSearch() {
    const ticketNumber = document.getElementById('searchTicketNumber').value.trim();
    const email = document.getElementById('searchEmail').value.trim();
    const subject = document.getElementById('searchSubject').value.trim();
    const contentEl = document.getElementById('searchContent');
    const content = contentEl ? contentEl.value.trim() : '';

    // Content search is a different question — "which tickets mention this?" rather
    // than "which ticket is this?" — so it goes to its own endpoint and renders its
    // own result shape. It wins when both are filled, because it is the more
    // specific thing the analyst asked for.
    if (content) { return performContentSearch(content); }

    // Validate at least one field
    if (!ticketNumber && !email && !subject) {
        showToast(window.t('tickets.inbox_ui.please_enter_at_least_one_search_criterion'), 'error');
        return;
    }

    const resultsContainer = document.getElementById('searchResults');
    resultsContainer.innerHTML = '<div class="search-loading"><div class="spinner"></div></div>';

    try {
        const response = await fetch(API_BASE + 'search_tickets.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                ticket_number: ticketNumber,
                email: email,
                subject: subject,
                include_closed: searchIncludeClosed()   // #149
            })
        });

        const data = await response.json();

        if (data.success) {
            renderSearchResults(data.results);
        } else {
            resultsContainer.innerHTML = `<div class="search-results-empty">Error: ${escapeHtml(data.error || '')}</div>`;
        }
    } catch (error) {
        console.error('Search error:', error);
        resultsContainer.innerHTML = '<div class="search-results-empty">Search failed. Please try again.</div>';
    }
}

/** Draws the ticket search results (reference, subject, sender, status, date) in the search panel. */
function renderSearchResults(results) {
    const container = document.getElementById('searchResults');

    if (!results || results.length === 0) {
        container.innerHTML = '<div class="search-results-empty">No tickets found matching your criteria</div>';
        return;
    }

    let html = `<div class="search-results-count">${results.length} ticket${results.length === 1 ? '' : 's'} found</div>`;

    results.forEach(ticket => {
        html += `
            <div class="search-result-item" onclick="selectSearchResult(${ticket.email_id})">
                <div class="search-result-ticket">${escapeHtml(ticket.ticket_number)}</div>
                <div class="search-result-subject">${escapeHtml(ticket.subject)}</div>
                <div class="search-result-meta">
                    <span>${senderLabel(ticket.from_name, ticket.from_address, false)}</span>
                    <span>${escapeHtml(ticket.status || '')}</span>
                    <span>${formatDateTime(ticket.received_datetime)}</span>
                </div>
            </div>
        `;
    });

    container.innerHTML = html;
}

// --- Searching INSIDE tickets (message bodies and notes) --------------------
// Its own function because the results answer a different question and so carry
// a different shape: a snippet, and which parts of the ticket matched.
async function performContentSearch(query) {
    const container = document.getElementById('searchResults');
    container.innerHTML = '<div class="search-loading"><div class="spinner"></div></div>';

    try {
        const response = await fetch(API_BASE + 'search_content.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ query: query, include_closed: searchIncludeClosed() })   // #149
        });
        const data = await response.json();

        if (!data.success) {
            container.innerHTML = `<div class="search-results-empty">${escapeHtml(data.error || 'Search failed')}</div>`;
            return;
        }
        renderContentSearchResults(data);
    } catch (error) {
        console.error('Content search error:', error);
        container.innerHTML = '<div class="search-results-empty">Search failed. Please try again.</div>';
    }
}

/**
 * Draws content search results with a snippet and which parts of the ticket matched.
 *
 * Says why nothing could be searched (terms too short, index not built yet) rather than just "no tickets found", and lists any terms that were ignored.
 */
function renderContentSearchResults(data) {
    const container = document.getElementById('searchResults');
    /** Translates a tickets.search_modal key, or returns the key when translations are not loaded. */
    const T = (k, p) => window.t ? window.t('tickets.search_modal.' + k, p) : k;

    // "We could not search that" is not the same as "it is not in your tickets",
    // and saying so is the difference between a useful answer and a dead end.
    if (data.reason === 'no_usable_terms') {
        container.innerHTML = `<div class="search-results-empty">${escapeHtml(T('too_short', { n: data.min_length || 3 }))}</div>`;
        return;
    }
    if (data.reason === 'not_ready') {
        container.innerHTML = `<div class="search-results-empty">${escapeHtml(T('not_indexed'))}</div>`;
        return;
    }
    if (!data.results || data.results.length === 0) {
        let msg = 'No tickets found matching your criteria';
        if (data.dropped && data.dropped.length) {
            msg += ' — ' + T('ignored_terms', { terms: data.dropped.join(', ') });
        }
        container.innerHTML = `<div class="search-results-empty">${escapeHtml(msg)}</div>`;
        return;
    }

    /** Returns the translated name of a matched ticket part, falling back to the raw part key. */
    const partName = (t) => T('part_' + t) || t;
    let html = `<div class="search-results-count">${data.total} ticket${data.total === 1 ? '' : 's'} found</div>`;
    if (data.dropped && data.dropped.length) {
        html += `<div class="search-results-note">${escapeHtml(T('ignored_terms', { terms: data.dropped.join(', ') }))}</div>`;
    }

    data.results.forEach(r => {
        const where = (r.matched || []).map(partName).join(', ');
        const more  = r.hit_count > 1 ? ` ${escapeHtml(T('more_hits', { n: r.hit_count - 1 }))}` : '';
        html += `
            <div class="search-result-item" onclick="selectSearchResult(${r.email_id})">
                <div class="search-result-ticket">${escapeHtml(r.ticket_number)}</div>
                <div class="search-result-subject">${escapeHtml(r.subject)}</div>
                ${r.snippet ? `<div class="search-result-snippet">${escapeHtml(r.snippet)}</div>` : ''}
                <div class="search-result-meta">
                    <span>${escapeHtml(T('found_in'))}: ${escapeHtml(where)}${more}</span>
                    <span>${escapeHtml(r.status || '')}</span>
                </div>
            </div>
        `;
    });

    container.innerHTML = html;
}

/** Opens a search result in the reading pane, leaving the search panel open. */
function selectSearchResult(emailId) {
    // Keep the modal open so user can try another result if needed
    // Select the email in the reading pane
    selectEmail(emailId);
}

/** Empties every search field and the results in the search panel. */
function clearSearch() {
    document.getElementById('searchTicketNumber').value = '';
    document.getElementById('searchEmail').value = '';
    document.getElementById('searchSubject').value = '';
    const c = document.getElementById('searchContent');
    if (c) c.value = '';
    document.getElementById('searchResults').innerHTML = '<div class="search-results-empty">Enter search criteria above</div>';
}

// Allow Enter key to trigger search
document.addEventListener('DOMContentLoaded', function() {
    const searchInputs = ['searchTicketNumber', 'searchEmail', 'searchSubject', 'searchContent'];
    searchInputs.forEach(id => {
        const input = document.getElementById(id);
        if (input) {
            input.addEventListener('keypress', function(e) {
                if (e.key === 'Enter') {
                    performSearch();
                }
            });
        }
    });
});

// ============================================
// Schedule Modal Functions
// ============================================

// Scheduling maths lives in assets/js/schedule.js, shared with the tickets
// calendar (which can now reschedule too) — one statement of what a duration
// means, what all-day is stored as, and how a naive value is parsed. See the
// header there for why toISOString() must never touch these.
const SCHEDULE_DEFAULT_MINUTES = FreeITSMSchedule.DEFAULT_MINUTES;
const parseNaiveDateTime = FreeITSMSchedule.parseNaive;

/**
 * Put `minutes` in the duration select.
 *
 * A value the list cannot express — 90 minutes set through the REST API, say —
 * gets an option of its own rather than being snapped to the nearest listed one.
 * Snapping would silently rewrite somebody's duration the next time they opened
 * the box to change the date, which is a data change nobody asked for.
 */
function setScheduleDuration(minutes) {
    const sel = document.getElementById('scheduleDuration');
    if (!sel) return;
    const custom = sel.querySelector('option[data-custom]');
    if (custom) custom.remove();
    if (![...sel.options].some(o => parseInt(o.value, 10) === minutes)) {
        const opt = document.createElement('option');
        opt.value = String(minutes);
        opt.dataset.custom = '1';
        opt.textContent = t('tickets.schedule_modal.dur_custom', { n: minutes });
        sel.appendChild(opt);
    }
    sel.value = String(minutes);
}

/** All-day means no start time and no duration, so both fields go away. */
function syncScheduleAllDay() {
    const allDay = document.getElementById('scheduleAllDay').checked;
    document.getElementById('scheduleTimeGroup').style.display     = allDay ? 'none' : '';
    document.getElementById('scheduleDurationGroup').style.display = allDay ? 'none' : '';
}

// Which ticket the schedule modal is editing. NOT always the one in the reading
// pane: the inbox context menu can target a row that is not open, or act when
// nothing is open at all, so the modal must carry its own subject.
let scheduleTargetId = null;

/**
 * Open Schedule work.
 *
 * With no arguments it targets the reading pane, which is what the ticket's own
 * Schedule button wants. The context menu passes a row from `emails` instead —
 * that row carries the schedule columns (see api/tickets/get_emails.php), so
 * right-clicking a ticket that is not open still prefills what it is set to.
 */
function openScheduleModal(ticketId, ticketRef, sched) {
    if (ticketId === undefined) {
        if (!currentEmail || !currentEmail.ticket_id) {
            showToast(window.t('tickets.inbox_ui.no_ticket_selected'), 'error');
            return;
        }
        ticketId  = currentEmail.ticket_id;
        ticketRef = `${currentEmail.ticket_number} - ${currentEmail.subject}`;
        sched     = currentEmail;
    }
    if (!ticketId) return;
    scheduleTargetId = ticketId;
    sched = sched || {};

    // Set ticket info
    document.getElementById('scheduleTicketInfo').textContent = ticketRef || '';

    // Default: today, on the next hour, for an hour, not all day.
    const now = new Date();
    /** Pads a number to two digits for the date and time inputs. */
    const p = n => String(n).padStart(2, '0');
    document.getElementById('scheduleDate').value =
        `${now.getFullYear()}-${p(now.getMonth() + 1)}-${p(now.getDate())}`;
    now.setHours(now.getHours() + 1, 0, 0, 0);
    document.getElementById('scheduleTime').value = `${p(now.getHours())}:${p(now.getMinutes())}`;
    document.getElementById('scheduleAllDay').checked = false;
    setScheduleDuration(SCHEDULE_DEFAULT_MINUTES);

    // Check if already scheduled
    const existing = parseNaiveDateTime(sched.work_start_datetime);
    if (existing) {
        document.getElementById('currentSchedule').textContent = formatNaiveFullDateTime(sched.work_start_datetime);
        document.getElementById('scheduleCurrent').style.display = 'block';

        // Pre-fill with existing schedule
        document.getElementById('scheduleDate').value = existing.date;
        document.getElementById('scheduleTime').value = existing.time;
        document.getElementById('scheduleAllDay').checked = !!sched.work_all_day;

        // A ticket scheduled before the end column existed has none, and gets the
        // default rather than reading as "zero minutes".
        setScheduleDuration(
            FreeITSMSchedule.durationMinutes(sched.work_start_datetime, sched.work_end_datetime)
        );
    } else {
        document.getElementById('scheduleCurrent').style.display = 'none';
    }

    syncScheduleAllDay();
    document.getElementById('scheduleModal').classList.add('active');
}

/** Closes the Schedule work dialog. */
function closeScheduleModal() {
    document.getElementById('scheduleModal').classList.remove('active');
}

/**
 * Reflect a saved schedule in whatever the page is already holding.
 *
 * TWO places, because the modal can be opened on a ticket that is not the one in
 * the reading pane: the inbox row in `emails` (so re-opening the context menu
 * prefills what was just set) and `currentEmail` — but the latter ONLY when it
 * is actually this ticket, or scheduling from the context menu would rewrite the
 * open ticket's schedule with another ticket's times.
 */
function applyScheduleLocally(ticketId, start, end, allDay) {
    const row = emails.find(e => e.ticket_id == ticketId);
    [row, (currentEmail && currentEmail.ticket_id == ticketId) ? currentEmail : null]
        .filter(Boolean)
        .forEach(o => {
            o.work_start_datetime = start;
            o.work_end_datetime   = end;
            o.work_all_day        = allDay;
        });
}

/**
 * Saves the scheduled work start, end and all-day flag for the target ticket through schedule_ticket.php and updates the page's copies of it.
 */
async function saveSchedule() {
    const date   = document.getElementById('scheduleDate').value;
    const time   = document.getElementById('scheduleTime').value;
    const allDay = document.getElementById('scheduleAllDay').checked;

    if (!date || (!allDay && !time)) {
        showToast(window.t('tickets.inbox_ui.please_select_both_date_and_time'), 'error');
        return;
    }

    const range = FreeITSMSchedule.toStoredRange(
        date, time, document.getElementById('scheduleDuration').value, allDay
    );
    const workStart = range.start;
    const workEnd   = range.end;

    try {
        const response = await fetch(API_BASE + 'schedule_ticket.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                ticket_id: scheduleTargetId,
                work_start_datetime: workStart,
                work_end_datetime: workEnd,
                all_day: allDay ? 1 : 0
            })
        });

        const data = await response.json();

        if (data.success) {
            applyScheduleLocally(scheduleTargetId, workStart, workEnd, allDay ? 1 : 0);
            closeScheduleModal();
            showToast(window.t('tickets.inbox_ui.work_scheduled_successfully'), 'success');
        } else {
            showToast('Error scheduling: ' + data.error, 'error');
        }
    } catch (error) {
        console.error('Error:', error);
        showToast(window.t('tickets.inbox_ui.failed_to_schedule_work'), 'error');
    }
}

/**
 * After a confirmation, clears the target ticket's scheduled work through schedule_ticket.php and wipes it from the page's copies too.
 */
async function clearSchedule() {
    if (!(await showConfirm({ title: 'Confirm', message: 'Are you sure you want to clear the scheduled work time?', okLabel: 'OK', okClass: 'primary' }))) return;

    try {
        const response = await fetch(API_BASE + 'schedule_ticket.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                ticket_id: scheduleTargetId,
                work_start_datetime: null
            })
        });

        const data = await response.json();

        if (data.success) {
            // Clear the whole schedule locally, exactly as the service does on the
            // server — leaving a stale end behind would have the modal reopen
            // offering a duration for work that is no longer scheduled.
            applyScheduleLocally(scheduleTargetId, null, null, 0);
            closeScheduleModal();
            showToast(window.t('tickets.inbox_ui.schedule_cleared'), 'error');
        } else {
            showToast('Error clearing schedule: ' + data.error, 'error');
        }
    } catch (error) {
        console.error('Error:', error);
        showToast(window.t('tickets.inbox_ui.failed_to_clear_schedule'), 'error');
    }
}

// ===== AI Chat Functions (Ask AI) =====

let _ticketAiContextId = null; // Track which ticket has been auto-queried

/**
 * Opens the Ask AI side panel for the open ticket.
 *
 * On a ticket the panel has not seen yet, resets the chat and automatically asks for knowledge articles that match the subject and the first 1,500 characters of the body.
 */
function openTicketAiChat() {
    if (!currentEmail) return;

    const panel = document.getElementById('ticketAiPanel');
    const overlay = document.getElementById('ticketAiOverlay');
    panel.classList.add('active');
    overlay.classList.add('active');

    // If ticket changed, reset chat
    if (_ticketAiContextId !== currentEmail.ticket_id) {
        _ticketAiContextId = currentEmail.ticket_id;
        const messagesContainer = document.getElementById('ticketAiMessages');
        messagesContainer.innerHTML = '<div class="ai-chat-welcome">Ask a question about this ticket and the AI will search the knowledge base for relevant articles.</div>';

        // Auto-send initial context question
        const subject = currentEmail.subject || '';
        const bodyText = (currentEmail.body_content || '').replace(/<[^>]*>/g, '').substring(0, 1500);
        const autoQuestion = `I'm looking at ticket ${currentEmail.ticket_number || ''}: ${subject}.\n\nHere's the initial email:\n\n${bodyText}\n\nAre there any knowledge articles that might help resolve this?`;
        _sendTicketAiMessage(autoQuestion, true);
    }

    document.getElementById('ticketAiInput').focus();
}

/** Closes the Ask AI side panel and its overlay. */
function closeTicketAiChat() {
    document.getElementById('ticketAiPanel').classList.remove('active');
    document.getElementById('ticketAiOverlay').classList.remove('active');
}

/** Sends the question typed in the Ask AI box and clears the box. */
function askTicketAi() {
    const input = document.getElementById('ticketAiInput');
    const question = input.value.trim();
    if (!question) return;
    input.value = '';
    _sendTicketAiMessage(question, false);
}

/**
 * Posts a question to the knowledge base AI chat (api/knowledge/ai_chat.php) and adds the question and the answer as chat bubbles.
 *
 * The ticket id goes too, so the server can keep a confidential ticket's text away from the AI provider. An automatic first question is shown as a short summary rather than in full.
 *
 * @param string question       the text sent to the AI
 * @param boolean isAutoContext  true for the automatic opening question
 */
async function _sendTicketAiMessage(question, isAutoContext) {
    const messagesContainer = document.getElementById('ticketAiMessages');
    const input = document.getElementById('ticketAiInput');
    const sendBtn = document.getElementById('ticketAiSendBtn');

    // Clear welcome message
    const welcome = messagesContainer.querySelector('.ai-chat-welcome');
    if (welcome) welcome.remove();

    // Add user message bubble (show a shorter version for auto-context)
    const userMsg = document.createElement('div');
    userMsg.className = 'ai-chat-message user';
    const displayText = isAutoContext
        ? `Find knowledge articles relevant to: ${currentEmail.subject || 'this ticket'}`
        : question;
    userMsg.innerHTML = '<div class="ai-chat-bubble">' + escapeHtml(displayText) + '</div>';
    messagesContainer.appendChild(userMsg);

    // Disable input
    input.disabled = true;
    sendBtn.disabled = true;

    // Add thinking indicator
    const thinking = document.createElement('div');
    thinking.className = 'ai-chat-thinking';
    thinking.innerHTML = '<div class="dots"><span></span><span></span><span></span></div> Searching knowledge base...';
    messagesContainer.appendChild(thinking);
    messagesContainer.scrollTop = messagesContainer.scrollHeight;

    try {
        const response = await fetch('../api/knowledge/ai_chat.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            // The ticket goes too, so the server can keep a confidential one's
            // text away from the AI provider (#62).
            body: JSON.stringify({ question: question, include_archived: false, ticket_id: currentEmail ? currentEmail.ticket_id : null })
        });
        const data = await response.json();

        thinking.remove();

        if (data.success) {
            const assistantMsg = document.createElement('div');
            assistantMsg.className = 'ai-chat-message assistant';
            assistantMsg.innerHTML = '<div class="ai-chat-bubble">' + formatTicketAiResponse(data.answer, data.articles || []) + '</div>' +
                '<div class="ai-chat-meta">Searched ' + data.articles_searched + ' articles</div>';
            messagesContainer.appendChild(assistantMsg);
        } else {
            const errorMsg = document.createElement('div');
            errorMsg.className = 'ai-chat-error';
            errorMsg.textContent = data.error || 'Failed to get a response. Please check the AI API key in Knowledge Settings.';
            messagesContainer.appendChild(errorMsg);
        }
    } catch (error) {
        thinking.remove();
        const errorMsg = document.createElement('div');
        errorMsg.className = 'ai-chat-error';
        errorMsg.textContent = 'Network error: ' + error.message;
        messagesContainer.appendChild(errorMsg);
    }

    input.disabled = false;
    sendBtn.disabled = false;
    input.focus();
    messagesContainer.scrollTop = messagesContainer.scrollHeight;
}

/**
 * Turns the AI's answer into HTML: quoted article titles become links to the article, and simple Markdown (bold, italics, code, lists, paragraphs) is rendered.
 *
 * TRAP: only the article titles are escaped - any HTML in the rest of the answer reaches the page as markup.
 */
function formatTicketAiResponse(text, articlesList) {
    // TRAP: escape the WHOLE answer first, then add markup. The answer is model
    // output, and the model reads the ticket - text a customer wrote - so it can be
    // steered into replying with HTML. Formatting raw text and handing it to
    // innerHTML ran that HTML in the analyst's browser. Only the tags added below
    // (links, strong, em, code, lists) may appear.
    text = escapeHtml(String(text == null ? '' : text));
    // Replace quoted article titles with hyperlinks
    if (articlesList && articlesList.length > 0) {
        const sorted = [...articlesList].sort((a, b) => b.title.length - a.title.length);
        sorted.forEach(article => {
            // matched against the escaped answer, so escape the title the same way
            const escapedTitle = escapeHtml(article.title).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
            const regex = new RegExp('["\u201c]' + escapedTitle + '(\\s*\\(ID:\\s*\\d+\\))?["\u201d]', 'gi');
            const link = '<a href="../knowledge/?id=' + article.id + '" target="_blank" class="ai-article-link">\u201c' + escapeHtml(article.title) + '\u201d</a>';
            text = text.replace(regex, link);
        });
    }

    // Markdown-like formatting
    text = text.replace(/\*\*(.*?)\*\*/g, '<strong>$1</strong>');
    text = text.replace(/__(.*?)__/g, '<strong>$1</strong>');
    text = text.replace(/\*([^*]+)\*/g, '<em>$1</em>');
    text = text.replace(/(?<!\w)_([^_]+)_(?!\w)/g, '<em>$1</em>');
    text = text.replace(/`([^`]+)`/g, '<code>$1</code>');

    // Paragraphs and lists
    const paragraphs = text.split(/\n\n+/);
    if (paragraphs.length > 1) {
        text = paragraphs.map(p => {
            p = p.trim();
            if (!p) return '';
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
        const panel = document.getElementById('ticketAiPanel');
        if (panel && panel.classList.contains('active')) {
            e.preventDefault();   // that Escape was the panel's - full screen must not take it too
            closeTicketAiChat();
        }
    }
});

/* --- Pop-out (full-screen) ticket view ---
 * Toggles a body class that hides the folder list + email list and floats the
 * ticket properties container as a right-hand panel. Pure CSS — no DOM
 * restructuring. Preference persists in localStorage so the analyst's choice
 * sticks across reloads / ticket selections.
 */
let ticketPopoutPaused = false; // Back shows the queue until an explicit ticket open, even if its data refreshes.
function toggleTicketPopout() {
    ticketPopoutPaused = false;
    const on = document.body.classList.toggle('ticket-popout');
    try { localStorage.setItem('tickets_popout', on ? '1' : '0'); } catch (e) {}
    applyPopoutChrome(on);
}

/** Return to the queue in one step; the shrink icon remains a separate layout choice. */
function backToTicketList() {
    if (window.TicketTable?.isActive()) return TicketTable.backToList();
    leaveTicketPopout();
}

/** A navigation exit, not a preference change. Keep the ticket and its drafts for reopening. */
function leaveTicketPopout() {
    ticketPopoutPaused = true;
    syncPopoutToTicketState(false);
}

/* GH #225. The action row above a full-screen ticket names the ticket and offers
 * Back, and the Messages / Table choice is hidden by CSS - it switches a list
 * that is not on screen. Going in also puts focus on the ticket's scrolling
 * area, so the arrow keys and Page Up/Down scroll it straight away. */
let inboxActionTitle = null;
function applyPopoutChrome(entered) {
    const on = document.body.classList.contains('ticket-popout');
    const title = document.getElementById('inboxActionTitle');
    if (title) {
        if (inboxActionTitle === null) inboxActionTitle = title.textContent;
        title.textContent = on && currentEmail && currentEmail.ticket_number ? currentEmail.ticket_number : inboxActionTitle;
    }
    const back = document.getElementById('popoutBackBtn');
    if (back) back.hidden = !on;
    if (!on) { focusTicketList(); return; }
    const idle = () => { const f = document.activeElement; return !f || f === document.body; };
    if (entered || idle()) focusTicketScroller();
    // The conversation may still be filling in, with nothing to scroll yet - try
    // once more when it has, unless the person has clicked somewhere meanwhile.
    if (entered) setTimeout(() => { if (idle() && document.body.classList.contains('ticket-popout')) focusTicketScroller(); }, 400);
}

/** Focuses the biggest scrolling area in the reading pane - the conversation in
 *  the classic layout, the open panel in the workspace - without moving it. */
function focusTicketScroller() {
    const pane = document.querySelector('.reading-pane');
    if (!pane) return;
    let best = null, bestH = 0;
    for (const n of [pane, ...pane.querySelectorAll('*')]) {
        const oy = getComputedStyle(n).overflowY;
        if ((oy !== 'auto' && oy !== 'scroll') || n.scrollHeight <= n.clientHeight) continue;
        if (n.closest('.ticket-properties-container')) continue;
        if (n.clientHeight > bestH) { best = n; bestH = n.clientHeight; }
    }
    if (!best) return;
    makePaneScrollerFocusable(best);
    best.focus({ preventScroll: true });
}

/** Leaving full screen goes back to the LIST - Escape, Back or the shrink icon -
 *  so the next arrow moves between tickets and Enter opens one, without a click
 *  first. The table's rows take focus, so the highlighted one gets it; the
 *  message list's rows do not, and there the list's keys work with focus on
 *  nothing, so focus just leaves the ticket. */
function focusTicketList() {
    const row = selectionFocusId !== null ? document.querySelector(ticketRowSelector(`[data-email-id="${selectionFocusId}"]`)) : null;
    if (row && row.tabIndex >= 0) { row.focus({ preventScroll: true }); return; }
    const f = document.activeElement;
    if (f && f !== document.body && f.closest && f.closest('.reading-pane')) f.blur();
}

/** Lets a scrolling area take focus (by script or by a click) without joining the Tab order. */
function makePaneScrollerFocusable(n) {
    if (!n.hasAttribute('tabindex')) { n.setAttribute('tabindex', '-1'); n.classList.add('pane-scroller'); }
}

/* A click in the ticket hands it the keys, in the three-pane view too: the
 * scrolling area under the pointer is made focusable before the click's own
 * focusing runs, so the click focuses it and the list's keys stand aside (the
 * keydown handler above). Clicking a list row focuses nothing in the pane, so
 * the arrows go back to moving between tickets. */
document.addEventListener('pointerdown', function (e) {
    const pane = e.target.closest && e.target.closest('.reading-pane');
    if (!pane) return;
    for (let n = e.target; n && n !== pane.parentElement; n = n.parentElement) {
        if (n.nodeType !== 1) continue;
        const oy = getComputedStyle(n).overflowY;
        if ((oy === 'auto' || oy === 'scroll') && n.scrollHeight > n.clientHeight) { makePaneScrollerFocusable(n); return; }
    }
}, true);

/* Escape returns to the queue in one step, like Back, after anything nearer has
 * had it: a dialog, a floating window (FloatWin closes the focused one first),
 * the AI panel, a field or the reply editor. */
document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape' || e.defaultPrevented) return;
    const popout = document.body.classList.contains('ticket-popout');
    const tableDetail = window.TicketTable?.isActive() && document.body.classList.contains('ticket-table-detail');
    if (!popout && !tableDetail) return;
    const el = document.activeElement;
    if (el && (el.tagName === 'INPUT' || el.tagName === 'TEXTAREA' || el.tagName === 'SELECT' || el.isContentEditable)) return;
    if (el && el.closest && el.closest('.fw-layer')) return;
    if (document.querySelector('.modal.active, #ticketContextMenu.active, #trashContextMenu.active')) return;
    // A window still open over the page takes this Escape (FloatWin closes it). Asked
    // of the manager, not the DOM: a closing window keeps its element while it fades.
    if (window.FloatWin && document.querySelector('.fw-layer') && FloatWin.page().active()) return;
    if (typeof tinymce !== 'undefined' && tinymce.activeEditor && tinymce.activeEditor.hasFocus && tinymce.activeEditor.hasFocus()) return;
    e.preventDefault();
    backToTicketList();
});

/* Double-click on an email row: open it AND pop out. Sets the popout pref
 * so the syncPopoutToTicketState call inside displayEmail applies the class
 * once the ticket renders. Goes through the same storage path as the toggle
 * button so the state is consistent (an F5 mid-popout will land you in 3-col
 * view, but as soon as you pick a ticket again you're back in popout). */
function selectEmailFullScreen(emailId) {
    try { localStorage.setItem('tickets_popout', '1'); } catch (e) {}
    selectEmail(emailId);
}

/**
 * Enter on the list opens the ticket using the saved layout; Enter on the ticket
 * already showing makes it full screen. A ticket the table's Back closed is
 * shown again as it was - its draft is still in the pane.
 */
function enterRow(emailId) {
    const showing = currentEmail && currentEmail.id === emailId;
    if (tableShownAlone()) {
        return selectEmail(emailId);
    }
    if (showing) openRowFullScreen(emailId);
    else selectEmail(emailId);
}

/** Double-click: the ticket, straight to full screen. One already open just
 *  goes full screen - reopening it would throw away a half-written reply. */
function openRowFullScreen(emailId) {
    if (currentEmail && currentEmail.id === emailId && !ticketPopoutPaused && !tableShownAlone()) {
        if (!document.body.classList.contains('ticket-popout')) toggleTicketPopout();
        return;
    }
    selectEmailFullScreen(emailId);
}

/* --- Time entries ----------------------------------------------------------
 * Per-ticket time logging. List + inline add form, soft-delete on own rows.
 * API lives at api/tickets/{get,save,delete}_time_entry.php.
 */
let currentTimeEntries = [];

/**
 * Loads a ticket's time entries from get_time_entries.php and draws them with the running total.
 *
 * When time tracking is switched off for the ticket's company the server says so and the section is left empty - nothing is deleted.
 */
async function loadTimeEntries(ticketId) {
    const isCurrent = ticketReadGuard(ticketId);
    try {
        const response = await fetch(`${API_BASE}get_time_entries.php?ticket_id=${ticketId}`);
        const data = await response.json();
        if (!isCurrent()) return;
        if (!data.success) throw new Error('Ticket section lookup failed');
        window.TicketWorkspace?.setSectionState(ticketId, 'time', 'ready', null, 'entries');

        // Time tracking switched off for this ticket's company (discussion #72).
        // The SERVER decides, per ticket, because the answer is per company and a
        // ticket always belongs to one — so an analyst working across two clients
        // sees it on one ticket and not the next, which is correct rather than odd.
        // Nothing is deleted; the entries are simply not shown.
        if (data.disabled) {
            const container = document.getElementById('timeEntriesContainer');
            if (container) container.innerHTML = '';
            currentTimeEntries = [];
            return;
        }

        currentTimeEntries = data.success ? data.entries : [];
        renderTimeEntries(data.success ? data.total_minutes : 0);
    } catch (e) {
        if (!isCurrent()) return;
        if (window.TicketWorkspace?.isActive()) {
            TicketWorkspace.setSectionState(ticketId, 'time', 'error', null, 'entries');
            return;
        }
        console.error('Time entries load failed:', e);
        currentTimeEntries = [];
        renderTimeEntries(0);
    }
}

// Convert minutes int to a short display string: 45 → "45m", 90 → "1h 30m".
function formatMinutes(mins) {
    mins = Math.max(0, parseInt(mins, 10) || 0);
    if (mins < 60) return mins + 'm';
    const h = Math.floor(mins / 60);
    const m = mins % 60;
    return m ? `${h}h ${m}m` : `${h}h`;
}

/**
 * Draws the Time entries section: the total, an add form (minutes and notes), and the entries, with a delete button only on the analyst's own.
 */
function renderTimeEntries(totalMinutes) {
    const container = document.getElementById('timeEntriesContainer');
    if (!container) return;

    const myAnalystId = window.CURRENT_ANALYST_ID || 0;
    const deleteTitle = t('tickets.time_entries.delete_title');
    const totalLabel = totalMinutes > 0
        ? ' &middot; ' + escapeHtml(t('tickets.time_entries.total_prefix', { amount: formatMinutes(totalMinutes) }))
        : '';

    let rowsHtml = '';
    if (currentTimeEntries.length === 0) {
        rowsHtml = `<div class="time-entry-empty">${escapeHtml(t('tickets.time_entries.empty'))}</div>`;
    } else {
        rowsHtml = currentTimeEntries.map(e => {
            const canDelete = parseInt(e.analyst_id, 10) === parseInt(myAnalystId, 10);
            const deleteBtn = canDelete
                ? `<button class="time-entry-delete" onclick="deleteTimeEntry(${e.id})" title="${escapeHtml(deleteTitle)}" aria-label="${escapeHtml(deleteTitle)}">&times;</button>`
                : '';
            const notesHtml = e.notes
                ? `<div class="time-entry-notes">${escapeHtml(e.notes)}</div>`
                : '';
            return `
                <div class="time-entry-item">
                    <div class="time-entry-row">
                        <span class="time-entry-spent">${escapeHtml(formatMinutes(e.time_spent_minutes))}</span>
                        <span class="time-entry-analyst">${escapeHtml(e.analyst_name)}</span>
                        <span class="time-entry-date">${formatDateTime(e.entry_datetime)}</span>
                        ${deleteBtn}
                    </div>
                    ${notesHtml}
                </div>
            `;
        }).join('');
    }

    container.innerHTML = `
        <div class="time-entries-section">
            <div class="time-entries-header">${escapeHtml(t('tickets.time_entries.section_title'))}${totalLabel}</div>
            <form class="time-entry-form" onsubmit="event.preventDefault(); saveTimeEntry();">
                <input type="number" id="timeEntryMinutes" class="time-entry-input-minutes"
                       min="1" step="1" placeholder="${escapeHtml(t('tickets.time_entries.minutes_placeholder'))}" required>
                <input type="text" id="timeEntryNotes" class="time-entry-input-notes"
                       placeholder="${escapeHtml(t('tickets.time_entries.notes_placeholder'))}">
                <button type="submit" class="time-entry-add-btn">${escapeHtml(t('tickets.time_entries.add_btn'))}</button>
            </form>
            <div class="time-entry-list">${rowsHtml}</div>
        </div>
    `;
}

/** Logs time against the open ticket through save_time_entry.php, then reloads the entries. */
async function saveTimeEntry() {
    if (!currentEmail) return;
    const minutes = parseInt(document.getElementById('timeEntryMinutes').value, 10);
    const notes   = document.getElementById('timeEntryNotes').value.trim();

    if (!minutes || minutes <= 0) {
        showToast(t('tickets.time_entries.minutes_required'), 'error');
        return;
    }

    try {
        const response = await fetch(API_BASE + 'save_time_entry.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                ticket_id: currentEmail.ticket_id,
                time_spent_minutes: minutes,
                notes: notes
            })
        });
        const data = await response.json();
        if (data.success) {
            loadTimeEntries(currentEmail.ticket_id);
        } else {
            showToast(t('tickets.time_entries.save_failed', { error: data.error || 'unknown error' }), 'error');
        }
    } catch (e) {
        console.error('Save time entry failed:', e);
        showToast(t('tickets.time_entries.save_failed', { error: 'network error' }), 'error');
    }
}

/**
 * After a confirmation, deletes one of the analyst's time entries through delete_time_entry.php and reloads the list.
 */
async function deleteTimeEntry(id) {
    if (!(await showConfirm({ title: 'Confirm', message: t('tickets.time_entries.delete_confirm'), okLabel: 'OK', okClass: 'primary' }))) return;
    try {
        const response = await fetch(API_BASE + 'delete_time_entry.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ id: id })
        });
        const data = await response.json();
        if (data.success) {
            if (currentEmail) loadTimeEntries(currentEmail.ticket_id);
        } else {
            showToast(t('tickets.time_entries.delete_failed', { error: data.error || 'unknown error' }), 'error');
        }
    } catch (e) {
        console.error('Delete time entry failed:', e);
        showToast(t('tickets.time_entries.delete_failed', { error: 'network error' }), 'error');
    }
}

// Sync body.ticket-popout to the actual reading-pane state. Called by the
// ticket-render path (hasTicket=true: apply class if pref says so) and by
// every empty / loading / error state in the reading pane (hasTicket=false:
// always strip the class). Tying popout to a rendered ticket avoids the
// trap where an F5 with the pref saved leaves the user with folder + list
// hidden and the empty "select a ticket" message in the reading pane.
// After Back, even a successful refresh stays beside/behind the queue until
// the analyst explicitly opens a ticket again.
function syncPopoutToTicketState(hasTicket) {
    const was = document.body.classList.contains('ticket-popout');
    if (!hasTicket || ticketPopoutPaused) {
        document.body.classList.remove('ticket-popout');
        if (was) applyPopoutChrome(false);
        return;
    }
    let prefersPopout = false;
    try { prefersPopout = localStorage.getItem('tickets_popout') === '1'; } catch (e) {}
    if (prefersPopout) document.body.classList.add('ticket-popout');
    if (was || prefersPopout) applyPopoutChrome(!was && prefersPopout);
}

/* --- Right-click context menu for email rows -------------------------------
 * Two actions to start: link CMDB object(s), and record time. Both operate
 * on the right-clicked ticket without changing the current reading-pane
 * selection — handy when you're reading ticket A but need to log time
 * against ticket B without losing your place.
 */
let ctxTargetTicketId = null;
// Set when the menu opens: does this menu act on the whole selection or one row?
// Read by the setXFromContext handlers below, which fan out to the bulk path
// instead of their single-ticket path when it is true.
let ctxActsOnSelection = false;
let ctxTargetTicketRef = '';
let ctxCmdbAcTimer = null;
let ctxCmdbSessionCount = 0;

/**
 * Opens the ticket right-click menu for a row, or the full-screen sheet on a phone.
 *
 * Right-clicking inside the multi-selection acts on the whole selection; outside it, the selection
 * is replaced by that one row. Shows or hides the selection-dependent items (Merge, Change subject,
 * Schedule, Wake), rebuilds every submenu from its lookup, then places the menu at the cursor.
 * @param event     the contextmenu event, or a synthetic one from the long-press handler
 * @param ticketId  the ticket the menu acts on
 * @param ticketRef the ticket number shown in the menu header
 */
function openTicketContextMenu(event, ticketId, ticketRef) {
    event.preventDefault();
    // Android fires a native contextmenu on a long press as well as the
    // long-press timer below firing, so the sheet would open twice and the
    // second open would throw away a level somebody had already tapped into.
    if (ticketMenuSheetOpenedAt && Date.now() - ticketMenuSheetOpenedAt < 900) return;
    ctxTargetTicketId = ticketId;
    ctxTargetTicketRef = ticketRef || ('Ticket ' + ticketId);
    const menu = document.getElementById('ticketContextMenu');
    if (!menu) return;

    // Outlook's rule, and the one people expect without being able to name it:
    // right-clicking a row INSIDE the selection acts on the whole selection;
    // right-clicking a row OUTSIDE it throws the selection away and targets just
    // that row. Getting this backwards is how a bulk action hits the wrong set.
    const rowEl   = event.target.closest ? event.target.closest('.email-item') : null;
    const rowMail = rowEl ? Number(rowEl.dataset.emailId) : null;
    if (rowMail !== null && !selectedEmailIds.has(rowMail)) {
        selectedEmailIds  = new Set([rowMail]);
        selectionAnchorId = rowMail;
        selectionFocusId  = rowMail;
        renderSelectionUi();
    }
    ctxActsOnSelection = selectionCount() > 1;

    // Merge only makes sense for two or more, so the item appears only then.
    const mergeItem = document.getElementById('ctxMergeItem');
    if (mergeItem) {
        mergeItem.style.display = ctxActsOnSelection ? '' : 'none';
        const lbl = document.getElementById('ctxMergeLabel');
        if (lbl) lbl.textContent = t('tickets.context.merge').replace('%d', String(selectionCount()));
    }

    // Change subject is single-ticket only — the inverse of Merge.
    const subjItem = document.getElementById('ctxSubjectItem');
    if (subjItem) subjItem.style.display = ctxActsOnSelection ? 'none' : '';

    // Schedule likewise. One start time across a selection would put every ticket
    // in it at the same minute — N overlapping blocks on the calendar, which is
    // not what anyone means by "schedule these".
    const schedItem = document.getElementById('ctxScheduleItem');
    if (schedItem) schedItem.style.display = ctxActsOnSelection ? 'none' : '';


    // Wake appears only when there is something to wake. On a selection that is
    // any sleeping ticket in it — Wake is harmless on the ones already awake, and
    // hiding it because the first row happens to be awake would be worse.
    const wakeItem = document.getElementById('ctxWakeItem');
    if (wakeItem) {
        const anyAsleep = ctxActsOnSelection
            ? selectedTicketIds().some(id => (emails.find(e => e.ticket_id == id) || {}).snoozed_until)
            : ctxTargetIsSnoozed();
        wakeItem.style.display = anyAsleep ? '' : 'none';
    }

    document.getElementById('ticketContextMenuHeader').textContent = ctxActsOnSelection
        ? t('tickets.bulk.n_selected').replace('%d', String(selectionCount()))
        : ctxTargetTicketRef;

    // Populate the Set-status / Set-priority / Assign-to submenus from
    // their lookups. Rebuilt each time so newly-added entries appear
    // without a page refresh, and so the current value gets a tick when
    // right-clicking the ticket that's already open in the reading pane.
    populateContextSnoozeSubmenu();
    populateContextStatusSubmenu();
    populateContextPrioritySubmenu();
    populateContextDepartmentSubmenu();
    populateContextTypeSubmenu();
    populateContextAssigneeSubmenu();
    populateContextTeamSubmenu();
    populateContextCompanySubmenu();
    populateContextChecklistSubmenu();
    if (typeof populateContextWatchItem === 'function') populateContextWatchItem();   // GH #277
    if (typeof populateContextFormsSubmenu === 'function') populateContextFormsSubmenu(ctxActsOnSelection ? selectedTicketIds() : [ctxTargetTicketId]);   // GH #272
    populateContextConsumablesSubmenu();   // Consumables (5.8.0)

    // On a phone the menu is a full-screen sheet, not a popup at the finger:
    // a 220px flyout menu with hover submenus cannot be used with a thumb.
    if (ticketMenuIsSheet()) {
        openTicketMenuSheet(menu);
        return;
    }

    // Position at cursor — flip if it would overflow the viewport
    menu.classList.add('active');
    // Taller than the window (Ed, 2026-11-20: Trash, the last item, was below the bottom
    // edge and could not be reached). First tighten the rows; if it still does not fit,
    // cap it at the window and let it scroll - and then fitTicketContextSubmenu() pins
    // each flyout to the window, because a scrolling box clips anything outside it.
    const MENU_MARGIN = 6;
    const roomY = window.innerHeight - 2 * MENU_MARGIN;
    menu.classList.remove('ctx-compact', 'ctx-scroll');
    menu.style.maxHeight = '';
    menu.scrollTop = 0;
    if (menu.getBoundingClientRect().height > roomY) menu.classList.add('ctx-compact');
    if (menu.getBoundingClientRect().height > roomY) {
        menu.classList.add('ctx-scroll');
        menu.style.maxHeight = roomY + 'px';
    }
    const rect = menu.getBoundingClientRect();
    let x = event.clientX;
    let y = event.clientY;
    if (x + rect.width  > window.innerWidth)  x = window.innerWidth  - rect.width  - 4;
    if (y + rect.height > window.innerHeight - MENU_MARGIN) y = Math.max(MENU_MARGIN, window.innerHeight - rect.height - MENU_MARGIN);
    menu.style.left = x + 'px';
    menu.style.top  = y + 'px';

    // Submenu position — flip leftward when the parent menu lives close to
    // the right edge of the viewport and the submenu wouldn't fit on the right.
    const SUBMENU_W = 220;
    menu.classList.toggle('flip-sub', x + rect.width + SUBMENU_W > window.innerWidth);
}

// Build the Set-status submenu HTML from the active ticket_statuses lookup.
// Tick mark on the row matching the currently-open ticket's status (only
// shows when right-clicking the ticket that's in the reading pane, since
// context actions can target any ticket regardless of selection).
function populateContextStatusSubmenu() {
    const sub = document.getElementById('ctxStatusSubmenu');
    if (!sub) return;
    if (!ticketStatuses.length) {
        sub.innerHTML = '<div class="ticket-context-submenu-item" style="color:#999; font-style: italic; cursor: default;">' + escapeHtml(t('tickets.context.no_statuses')) + '</div>';
        return;
    }
    const currentStatus = (currentEmail && currentEmail.ticket_id == ctxTargetTicketId)
        ? (currentEmail.status || '')
        : '';
    sub.innerHTML = ticketStatuses.map(s => {
        const isCurrent = (s.name === currentStatus);
        const swatch = s.colour
            ? `<span class="ctx-status-swatch" style="background: ${escapeHtml(s.colour)};"></span>`
            : '<span class="ctx-status-swatch" style="background:#ddd;"></span>';
        return `<div class="ticket-context-submenu-item" data-status-name="${escapeHtml(s.name)}" onclick="setStatusFromContext(${jsArg(s.name)})">
            ${swatch}<span class="ctx-status-name">${escapeHtml(s.name)}</span>${isCurrent ? '<span class="ctx-status-check">&#10003;</span>' : ''}
        </div>`;
    }).join('');
}

// Build the Set-priority submenu HTML from the active ticket_priorities
// lookup. Priority is nullable on tickets, so the first row is a "no priority"
// option that clears the assignment. Same chip + tick pattern as the status
// submenu — colour swatch from the priority's stored colour.
/** The priorities the right-click menu offers: the selection's, or the clicked ticket's company's. */
function ctxPriorityList() {
    if (ctxActsOnSelection) return prioritiesForTickets(selectedEmails());
    return prioritiesForTicket(emails.find(e => e.ticket_id == ctxTargetTicketId) || currentEmail);
}

function populateContextPrioritySubmenu() {
    const sub = document.getElementById('ctxPrioritySubmenu');
    if (!sub) return;
    const list = ctxPriorityList();
    if (!list.length) {
        sub.innerHTML = '<div class="ticket-context-submenu-item" style="color:#999; font-style: italic; cursor: default;">' + escapeHtml(t('tickets.context.no_priorities')) + '</div>';
        return;
    }
    const currentPriorityId = (currentEmail && currentEmail.ticket_id == ctxTargetTicketId)
        ? (currentEmail.priority_id ?? null)
        : undefined;
    // "No priority" row that clears the assignment (priority_id is nullable).
    const clearRow = `<div class="ticket-context-submenu-item" data-priority-id="" onclick="setPriorityFromContext('')">
        <span class="ctx-status-swatch" style="background: transparent; border-style: dashed;"></span>
        <span class="ctx-status-name" style="color:#888; font-style: italic;">${escapeHtml(t('tickets.context.clear_priority'))}</span>
        ${(currentPriorityId === null || currentPriorityId === undefined) && currentEmail && currentEmail.ticket_id == ctxTargetTicketId ? '<span class="ctx-status-check">&#10003;</span>' : ''}
    </div>`;
    sub.innerHTML = clearRow + list.map(p => {
        const isCurrent = (currentPriorityId != null && p.id == currentPriorityId);
        const swatch = p.colour
            ? `<span class="ctx-status-swatch" style="background: ${escapeHtml(p.colour)};"></span>`
            : '<span class="ctx-status-swatch" style="background:#ddd;"></span>';
        return `<div class="ticket-context-submenu-item" data-priority-id="${p.id}" onclick="setPriorityFromContext(${p.id})">
            ${swatch}<span class="ctx-status-name">${escapeHtml(p.name)}</span>${isCurrent ? '<span class="ctx-status-check">&#10003;</span>' : ''}
        </div>`;
    }).join('');
}

// Set a ticket's priority from the right-click menu. Empty string clears the
// priority (priority_id is nullable on tickets). SLA recomputes lazily on
// the next ticket fetch — no explicit recompute call needed.
async function setPriorityFromContext(priorityId) {
    closeTicketContextMenu();
    // Fan out to the whole selection when the menu was opened on one. The
    // single-ticket path below is left EXACTLY as it was — this module is the
    // busiest in the product and a bulk feature is no reason to rewrite the
    // one-ticket flow every analyst uses all day.
    if (ctxActsOnSelection) return bulkSetField({ priority_id: priorityId === '' ? null : priorityId }, t('tickets.bulk.label_priority'));
    if (!ctxTargetTicketId) return;
    const targetId = ctxTargetTicketId;
    const newRow   = priorityId !== '' ? ctxPriorityList().find(p => p.id == priorityId) : null;
    const newLabel = newRow ? newRow.name : '';
    try {
        const response = await fetch(API_BASE + 'assign_ticket.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                ticket_id: targetId,
                priority_id: priorityId === '' ? null : priorityId
            })
        });
        const data = await response.json();
        if (!data.success) {
            showToast('Error setting priority: ' + (data.error || 'unknown'), 'error');
            return;
        }
        try {
            const target   = emails.find(e => e.ticket_id == targetId);
            const oldLabel = (target && target.priority) || '';
            await logAudit(targetId, 'Priority', oldLabel, newLabel);
        } catch (e) { /* audit is best-effort */ }
        // Keep the open ticket's toolbar in sync when the same ticket is in the reading pane.
        if (currentEmail && currentEmail.ticket_id == targetId) {
            currentEmail.priority_id = priorityId === '' ? null : Number(priorityId);
            currentEmail.priority    = newLabel;
            const sel = document.getElementById('prioritySelect');
            if (sel) sel.value = priorityId === '' ? '' : String(priorityId);
            updatePropertiesSummary();
        }
        loadEmails();
    } catch (error) {
        console.error('Error setting priority from context:', error);
        showToast(window.t('tickets.inbox_ui.failed_to_set_priority'), 'error');
    }
}

// Build the Set-department submenu HTML from the analyst's team departments
// (same `departments` lookup as the in-panel Department dropdown). department_id
// is nullable, so the first row is a "(no department)" option that clears it.
function populateContextDepartmentSubmenu() {
    const sub = document.getElementById('ctxDepartmentSubmenu');
    if (!sub) return;
    // GH #218: the whole "Set department" item goes when Department is hidden - for
    // the right-clicked ticket's company, or for every company on a selection.
    const target = !ctxActsOnSelection && Array.isArray(emails) ? emails.find(e => e.ticket_id == ctxTargetTicketId) : null;
    const shown = target ? deptShownFor(target) : deptShownAnywhere();
    const parentItem = sub.closest('.ticket-context-menu-item');
    if (parentItem) parentItem.style.display = shown ? '' : 'none';
    if (!shown) return;
    if (!departments.length) {
        sub.innerHTML = '<div class="ticket-context-submenu-item" style="color:#999; font-style: italic; cursor: default;">' + escapeHtml(t('tickets.context.no_departments')) + '</div>';
        return;
    }
    const currentDeptId = (currentEmail && currentEmail.ticket_id == ctxTargetTicketId)
        ? (currentEmail.department_id ?? null)
        : undefined;
    const onOpenTicket = currentEmail && currentEmail.ticket_id == ctxTargetTicketId;
    const clearRow = `<div class="ticket-context-submenu-item" data-department-id="" onclick="setDepartmentFromContext('')">
        <span class="ctx-status-swatch" style="background: transparent; border-style: dashed;"></span>
        <span class="ctx-status-name" style="color:#888; font-style: italic;">${escapeHtml(t('tickets.context.clear_department'))}</span>
        ${(currentDeptId === null || currentDeptId === undefined) && onOpenTicket ? '<span class="ctx-status-check">&#10003;</span>' : ''}
    </div>`;
    sub.innerHTML = clearRow + departments.map(d => {
        const isCurrent = (currentDeptId != null && d.id == currentDeptId);
        return `<div class="ticket-context-submenu-item" data-department-id="${d.id}" onclick="setDepartmentFromContext(${d.id})">
            <span class="ctx-status-swatch" style="background:#e5e7eb; border:none;"></span><span class="ctx-status-name">${escapeHtml(d.name)}</span>${isCurrent ? '<span class="ctx-status-check">&#10003;</span>' : ''}
        </div>`;
    }).join('');
}

// Set a ticket's department from the right-click menu. Empty string clears it
// (department_id is nullable). Refreshes folder counts + the list because the
// inbox can be grouped by department.
async function setDepartmentFromContext(departmentId) {
    closeTicketContextMenu();
    if (ctxActsOnSelection) return bulkSetField({ department_id: departmentId === '' ? null : departmentId }, t('tickets.bulk.label_department'));
    if (!ctxTargetTicketId) return;
    const targetId = ctxTargetTicketId;
    const newRow   = departmentId !== '' ? departments.find(d => d.id == departmentId) : null;
    const newLabel = newRow ? newRow.name : '';
    try {
        const response = await fetch(API_BASE + 'assign_ticket.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                ticket_id: targetId,
                department_id: departmentId === '' ? null : departmentId
            })
        });
        const data = await response.json();
        if (!data.success) {
            showToast('Error setting department: ' + (data.error || 'unknown'), 'error');
            return;
        }
        try {
            const oldLabel = (currentEmail && currentEmail.ticket_id == targetId)
                ? (getDisplayName('department', currentEmail.department_id) || '')
                : '';
            await logAudit(targetId, 'Department', oldLabel, newLabel);
        } catch (e) { /* audit is best-effort */ }
        // Keep the open ticket's toolbar in sync when it's the same one.
        if (currentEmail && currentEmail.ticket_id == targetId) {
            currentEmail.department_id = departmentId === '' ? null : Number(departmentId);
            const sel = document.getElementById('departmentSelect');
            if (sel) sel.value = departmentId === '' ? '' : String(departmentId);
            updatePropertiesSummary();
        }
        loadFolderCounts();
        loadEmails();
    } catch (error) {
        console.error('Error setting department from context:', error);
        showToast(window.t('tickets.inbox_ui.failed_to_set_department'), 'error');
    }
}

// Build the Move-to-company submenu (multi-company installs only; hidden at N=1).
// Lists the companies this analyst can access; the current one is ticked when
// right-clicking the ticket open in the reading pane.
function populateContextCompanySubmenu() {
    const parent = document.getElementById('ctxCompanyParent');
    const sub = document.getElementById('ctxCompanySubmenu');
    if (!parent || !sub) return;
    if (!isMultiCompany || !moveCompanies.length) {
        parent.style.display = 'none';
        return;
    }
    parent.style.display = '';
    const currentTid = (currentEmail && currentEmail.ticket_id == ctxTargetTicketId)
        ? (currentEmail.tenant_id ?? (moveCompanies.find(c => c.is_default) || {}).id)
        : undefined;
    sub.innerHTML = moveCompanies.map(c => {
        const isCurrent = (currentTid != null && String(c.id) === String(currentTid));
        return `<div class="ticket-context-submenu-item" data-tenant-id="${c.id}" onclick="moveToCompanyFromContext(${c.id})">
            <span class="ctx-status-swatch" style="background:#ede7f6; border:none;"></span><span class="ctx-status-name">${escapeHtml(c.name)}</span>${isCurrent ? '<span class="ctx-status-check">&#10003;</span>' : ''}
        </div>`;
    }).join('');
    // GH #358: with many companies, a search box and the first 10 (assets/js/select-search.js).
    if (window.FreeitsmSelectSearch) FreeitsmSelectSearch.filterList(sub, '.ticket-context-submenu-item', { cap: 10 });
}

// Move a ticket to another company from the right-click menu. The endpoint writes
// the audit entry server-side, so (unlike the other context actions) there's no
// client-side logAudit here.
async function moveToCompanyFromContext(tenantId) {
    closeTicketContextMenu();
    if (!ctxTargetTicketId) return;
    const targetId = ctxTargetTicketId;
    try {
        const res = await fetch(API_BASE + 'move_ticket_to_company.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ ticket_id: targetId, tenant_id: tenantId })
        });
        const data = await res.json();
        if (!data.success) {
            showToast('Could not move ticket: ' + (data.error || 'unknown error'), 'error');
            return;
        }
        showToast(data.message || 'Ticket moved', 'success');
        if (currentEmail && currentEmail.ticket_id == targetId) {
            currentEmail.tenant_id = tenantId;
            selectEmail(currentEmail.id, {refresh: true}); // refresh the open ticket's company field + banner
        }
        loadFolderCounts();
        loadEmails();
    } catch (e) {
        showToast(window.t('tickets.inbox_ui.failed_to_move_ticket'), 'error');
    }
}

// Build the Set-type submenu HTML from the active ticket_types lookup (same
// `ticketTypes` source as the in-panel Type dropdown). ticket_type_id is
// nullable, so the first row is a "(no type)" option that clears it.
function populateContextTypeSubmenu() {
    const sub = document.getElementById('ctxTypeSubmenu');
    if (!sub) return;
    if (!ticketTypes.length) {
        sub.innerHTML = '<div class="ticket-context-submenu-item" style="color:#999; font-style: italic; cursor: default;">' + escapeHtml(t('tickets.context.no_types')) + '</div>';
        return;
    }
    const currentTypeId = (currentEmail && currentEmail.ticket_id == ctxTargetTicketId)
        ? (currentEmail.ticket_type_id ?? null)
        : undefined;
    const onOpenTicket = currentEmail && currentEmail.ticket_id == ctxTargetTicketId;
    const clearRow = `<div class="ticket-context-submenu-item" data-type-id="" onclick="setTypeFromContext('')">
        <span class="ctx-status-swatch" style="background: transparent; border-style: dashed;"></span>
        <span class="ctx-status-name" style="color:#888; font-style: italic;">${escapeHtml(t('tickets.context.clear_type'))}</span>
        ${(currentTypeId === null || currentTypeId === undefined) && onOpenTicket ? '<span class="ctx-status-check">&#10003;</span>' : ''}
    </div>`;
    sub.innerHTML = clearRow + ticketTypes.map(tt => {
        const isCurrent = (currentTypeId != null && tt.id == currentTypeId);
        return `<div class="ticket-context-submenu-item" data-type-id="${tt.id}" onclick="setTypeFromContext(${tt.id})">
            <span class="ctx-status-swatch" style="background:#e5e7eb; border:none;"></span><span class="ctx-status-name">${escapeHtml(tt.name)}</span>${isCurrent ? '<span class="ctx-status-check">&#10003;</span>' : ''}
        </div>`;
    }).join('');
}

// Set a ticket's type from the right-click menu. Empty string clears it
// (ticket_type_id is nullable).
async function setTypeFromContext(typeId) {
    closeTicketContextMenu();
    if (ctxActsOnSelection) return bulkSetField({ ticket_type_id: typeId === '' ? null : typeId }, t('tickets.bulk.label_type'));
    if (!ctxTargetTicketId) return;
    const targetId = ctxTargetTicketId;
    const newRow   = typeId !== '' ? ticketTypes.find(t => t.id == typeId) : null;
    const newLabel = newRow ? newRow.name : '';
    try {
        const response = await fetch(API_BASE + 'assign_ticket.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                ticket_id: targetId,
                ticket_type_id: typeId === '' ? null : typeId
            })
        });
        const data = await response.json();
        if (!data.success) {
            showToast('Error setting type: ' + (data.error || 'unknown'), 'error');
            return;
        }
        try {
            const oldLabel = (currentEmail && currentEmail.ticket_id == targetId)
                ? (getDisplayName('ticket_type', currentEmail.ticket_type_id) || '')
                : '';
            await logAudit(targetId, 'Ticket Type', oldLabel, newLabel);
        } catch (e) { /* audit is best-effort */ }
        // Keep the open ticket's toolbar in sync when it's the same one.
        if (currentEmail && currentEmail.ticket_id == targetId) {
            currentEmail.ticket_type_id = typeId === '' ? null : Number(typeId);
            const sel = document.getElementById('ticketTypeSelect');
            if (sel) sel.value = typeId === '' ? '' : String(typeId);
            updatePropertiesSummary();
        }
        loadEmails();
    } catch (error) {
        console.error('Error setting type from context:', error);
        showToast(window.t('tickets.inbox_ui.failed_to_set_type'), 'error');
    }
}

// Build the Assign-to submenu HTML from the loaded analysts list. Picking
// an analyst sets both assigned_analyst_id and owner_id (mirrors the
// drag-to-analyst-folder behaviour in assign_ticket.php). The first row
// is an "Unassigned" option that clears both fields.
function populateContextAssigneeSubmenu() {
    const sub = document.getElementById('ctxAssigneeSubmenu');
    if (!sub) return;
    if (!analysts.length) {
        sub.innerHTML = '<div class="ticket-context-submenu-item" style="color:#999; font-style: italic; cursor: default;">' + escapeHtml(t('tickets.context.no_analysts')) + '</div>';
        return;
    }
    // Use owner_id as the "currently assigned" indicator since drag-to-folder
    // keeps owner_id and assigned_analyst_id in sync; the in-panel Owner
    // dropdown is also the canonical assignment view.
    const currentOwnerId = (currentEmail && currentEmail.ticket_id == ctxTargetTicketId)
        ? (currentEmail.owner_id ?? null)
        : undefined;
    const clearRow = `<div class="ticket-context-submenu-item" data-analyst-id="" onclick="setAssigneeFromContext('')">
        <span class="ctx-status-swatch" style="background: transparent; border-style: dashed;"></span>
        <span class="ctx-status-name" style="color:#888; font-style: italic;">${escapeHtml(t('tickets.context.clear_assignee'))}</span>
        ${(currentOwnerId === null) ? '<span class="ctx-status-check">&#10003;</span>' : ''}
    </div>`;
    // GH #176: only people who can work in this ticket's company (plus its owner).
    const ctxRow = (currentEmail && currentEmail.ticket_id == ctxTargetTicketId)
        ? currentEmail : emails.find(e => e.ticket_id == ctxTargetTicketId);
    sub.innerHTML = clearRow + assignableAnalysts(ctxRow ? [ctxRow] : [], currentOwnerId).map(a => {
        const isCurrent = (currentOwnerId != null && a.id == currentOwnerId);
        // Use the first letter of the name as a colourless initial chip — keeps
        // the row visually aligned with status / priority swatches without
        // inventing a colour per analyst.
        const initial = (a.full_name || '').charAt(0).toUpperCase() || '?';
        const initialChip = `<span class="ctx-status-swatch" style="background:#e5e7eb; color:#374151; font-size:var(--font-size-xs, 11px); font-weight:600; display:inline-flex; align-items:center; justify-content:center; border:none;">${escapeHtml(initial)}</span>`;
        return `<div class="ticket-context-submenu-item" data-analyst-id="${a.id}" onclick="setAssigneeFromContext(${a.id})">
            ${initialChip}<span class="ctx-status-name">${escapeHtml(a.full_name)}</span>${isCurrent ? '<span class="ctx-status-check">&#10003;</span>' : ''}
        </div>`;
    }).join('');
}

/**
 * The Assign-to-team submenu (#1566).
 *
 * ⚠️ Hidden outright when the install has no teams, which is every fresh one.
 * A parent item opening onto an empty submenu is worse than no item at all.
 */
function populateContextTeamSubmenu() {
    const parent = document.getElementById('ctxTeamParent');
    const sub = document.getElementById('ctxTeamSubmenu');
    if (!parent || !sub) return;
    if (!ticketTeams.length) {
        parent.style.display = 'none';
        return;
    }
    parent.style.display = '';

    // The tick only means anything for the ticket actually open in the reading
    // pane; on any other row we do not know its team without another fetch, and
    // a tick against the wrong row would be worse than none.
    const currentTeamId = (currentEmail && currentEmail.ticket_id == ctxTargetTicketId)
        ? (currentEmail.assigned_team_id ?? null)
        : undefined;

    const clearRow = `<div class="ticket-context-submenu-item" data-team-id="" onclick="setTeamFromContext('')">
        <span class="ctx-status-swatch" style="background: transparent; border-style: dashed;"></span>
        <span class="ctx-status-name" style="color:#888; font-style: italic;">${escapeHtml(t('tickets.context.clear_team'))}</span>
        ${(currentTeamId === null) ? '<span class="ctx-status-check">&#10003;</span>' : ''}
    </div>`;

    sub.innerHTML = clearRow + ticketTeams.map(tm => {
        const isCurrent = (currentTeamId != null && tm.id == currentTeamId);
        const initial = (tm.name || '').charAt(0).toUpperCase() || '?';
        const chip = `<span class="ctx-status-swatch" style="background:#e0e7ff; color:#3730a3; font-size:var(--font-size-xs, 11px); font-weight:600; display:inline-flex; align-items:center; justify-content:center; border:none;">${escapeHtml(initial)}</span>`;
        return `<div class="ticket-context-submenu-item" data-team-id="${tm.id}" onclick="setTeamFromContext(${tm.id})">
            ${chip}<span class="ctx-status-name">${escapeHtml(tm.name)}</span>${isCurrent ? '<span class="ctx-status-check">&#10003;</span>' : ''}
        </div>`;
    }).join('');
}

/**
 * Hand a ticket (or the whole selection) to a team. Empty string takes it out
 * of every queue.
 *
 * 🔑 Sends assigned_team_id and NOTHING ELSE. The analyst is deliberately left
 * where it is — team and analyst are separate facts, and the service enforces
 * the same rule server-side.
 */
async function setTeamFromContext(teamId) {
    closeTicketContextMenu();
    if (ctxActsOnSelection) {
        return bulkSetField({ assigned_team_id: teamId === '' ? null : teamId }, t('tickets.context.assign_team'));
    }
    if (!ctxTargetTicketId) return;
    const targetId = ctxTargetTicketId;
    const newRow   = teamId !== '' ? ticketTeams.find(tm => tm.id == teamId) : null;
    const newLabel = newRow ? newRow.name : '';
    // Only known when the target is the ticket in the reading pane; otherwise the
    // audit "from" is left blank rather than guessed.
    const oldLabel = (currentEmail && currentEmail.ticket_id == targetId)
        ? ((ticketTeams.find(tm => tm.id == currentEmail.assigned_team_id) || {}).name || '')
        : '';
    try {
        const response = await fetch(API_BASE + 'assign_ticket.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                ticket_id: targetId,
                assigned_team_id: teamId === '' ? null : teamId
            })
        });
        const data = await response.json();
        if (!data.success) {
            showToast(data.error || window.t('tickets.inbox_ui.failed'), 'error');
            return;
        }
        await logAudit(targetId, 'Team', oldLabel, newLabel);
        showToast(`${ctxTargetTicketRef} → ${newLabel || t('tickets.context.clear_team')}`, 'success');
        if (currentEmail && currentEmail.ticket_id == targetId) {
            currentEmail.assigned_team_id = teamId === '' ? null : teamId;
            const sel = document.getElementById('teamSelect');
            if (sel) sel.value = currentEmail.assigned_team_id || '';
        }
        // The queue a ticket sits in has changed, and in team grouping the
        // folders ARE the queues.
        loadFolderCounts();
        loadEmails();
    } catch (e) {
        showToast(window.t('tickets.inbox_ui.failed'), 'error');
    }
}

// Set a ticket's assignee from the right-click menu. Empty string = unassign.
// Sends assigned_analyst_id to assign_ticket.php, which sets both
// assigned_analyst_id and owner_id (same behaviour as drag-to-folder).
async function setAssigneeFromContext(analystId) {
    closeTicketContextMenu();
    if (ctxActsOnSelection) return bulkSetField({ assigned_analyst_id: analystId === '' ? null : analystId }, t('tickets.bulk.label_assignee'));
    if (!ctxTargetTicketId) return;
    const targetId = ctxTargetTicketId;
    const newRow   = analystId !== '' ? analysts.find(a => a.id == analystId) : null;
    const newLabel = newRow ? newRow.full_name : '';
    try {
        const response = await fetch(API_BASE + 'assign_ticket.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                ticket_id: targetId,
                assigned_analyst_id: analystId === '' ? null : analystId
            })
        });
        const data = await response.json();
        if (!data.success) {
            showToast('Error assigning ticket: ' + (data.error || 'unknown'), 'error');
            return;
        }
        try {
            const oldRow   = (currentEmail && currentEmail.ticket_id == targetId)
                ? analysts.find(a => a.id == currentEmail.owner_id)
                : null;
            const oldLabel = oldRow ? oldRow.full_name : '';
            await logAudit(targetId, 'Owner', oldLabel, newLabel);
        } catch (e) { /* audit best-effort */ }
        // Keep the open ticket's toolbar in sync when it's the same one.
        if (currentEmail && currentEmail.ticket_id == targetId) {
            currentEmail.owner_id = analystId === '' ? null : Number(analystId);
            currentEmail.assigned_analyst_id = analystId === '' ? null : Number(analystId);
            const sel = document.getElementById('ownerSelect');
            if (sel) sel.value = analystId === '' ? '' : String(analystId);
            updatePropertiesSummary();
        }
        loadFolderCounts();
        loadEmails();
    } catch (error) {
        console.error('Error assigning ticket from context:', error);
        showToast(window.t('tickets.inbox_ui.failed_to_assign_ticket'), 'error');
    }
}

// Set a ticket's status from the right-click menu — works on whichever ticket
// was right-clicked, even if a different ticket is open in the reading pane.
async function setStatusFromContext(statusName) {
    closeTicketContextMenu();
    if (ctxActsOnSelection) return bulkSetField({ status: statusName }, t('tickets.bulk.label_status'));
    if (!ctxTargetTicketId) return;
    const targetId = ctxTargetTicketId;
    if (isClosedStatusName(statusName) && !(await confirmCloseWithMandatoryFields([targetId]))) return;
    try {
        const response = await fetch(API_BASE + 'assign_ticket.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                ticket_id: targetId,
                status: statusName
            })
        });
        const data = await response.json();
        if (!data.success) {
            showToast('Error setting status: ' + (data.error || 'unknown'), 'error');
            return;
        }
        // Audit-trail entry mirrors the in-panel assignStatus() flow.
        try {
            const oldStatus = (currentEmail && currentEmail.ticket_id == targetId) ? (currentEmail.status || '') : '';
            await logAudit(targetId, 'Status', oldStatus, statusName);
        } catch (e) { /* audit is best-effort */ }
        // If the same ticket is open in the reading pane, keep its toolbar in sync.
        if (currentEmail && currentEmail.ticket_id == targetId) {
            currentEmail.status = statusName;
            const sel = document.getElementById('statusSelect');
            if (sel) sel.value = statusName;
            updatePropertiesSummary();
        }
        loadFolderCounts();
        loadEmails();
    } catch (error) {
        console.error('Error setting status from context:', error);
        showToast(window.t('tickets.inbox_ui.failed_to_set_status'), 'error');
    }
}

/** Closes the ticket context menu (popup or phone sheet) and empties the sheet's second level. */
function closeTicketContextMenu() {
    const menu = document.getElementById('ticketContextMenu');
    if (menu) {
        menu.classList.remove('active', 'ctx-sheet', 'ctx-drilled');
        const level2 = menu.querySelector('.ctx-sheet-level2');
        if (level2) level2.innerHTML = '';
    }
    ticketMenuSheetOpenedAt = 0;
}

// ── The ticket menu on a phone: long press, full-screen sheet, drill-down ────
//
// Ed's design: a long press on a ticket opens the SAME menu the desktop gets on
// a right-click, as a full-screen panel. A row that leads to a further level
// (Set priority, Assign to...) slides the first level off to the left and its
// options slide in, with a Back button to return.
//
// The sheet IS the desktop menu - the same element, the same items, the same
// handlers - restyled by .ctx-sheet in mobile.css. The second level is a copy of
// the submenu the desktop shows on hover; its items call the same functions by
// inline onclick, so a copy behaves exactly like the original. Nothing here runs
// above 768px.
let ticketMenuSheetOpenedAt = 0;

/** True when the screen is 768px wide or less, so the ticket menu shows as a full-screen sheet. */
function ticketMenuIsSheet() {
    return window.matchMedia('(max-width: 768px)').matches;
}

/**
 * Shows the ticket menu as a full-screen phone sheet.
 *
 * The first call adds the close button, the second-level panel and a delegated click handler that
 * drills into a submenu; every call resets the sheet to its first level.
 */
function openTicketMenuSheet(menu) {
    // Built once: the close button, and the panel the second level slides into.
    if (!menu.querySelector('.ctx-sheet-close')) {
        const x = document.createElement('button');
        x.type = 'button';
        x.className = 'ctx-sheet-close';
        x.setAttribute('aria-label', t('common.close'));
        x.innerHTML = '&times;';
        x.onclick = closeTicketContextMenu;
        menu.appendChild(x);

        const level2 = document.createElement('div');
        level2.className = 'ctx-sheet-level2';
        level2.setAttribute('role', 'menu');
        menu.appendChild(level2);

        // A tap on a row with a further level drills into it. Delegated, and
        // inert outside sheet mode, so the desktop's hover flyouts are untouched.
        menu.addEventListener('click', function (e) {
            if (!menu.classList.contains('ctx-sheet')) return;
            const parent = e.target.closest('.ticket-context-menu-parent');
            if (!parent || !menu.contains(parent) || e.target.closest('.ctx-sheet-level2')) return;
            const sub = parent.querySelector('.ticket-context-submenu');
            if (!sub) return;
            const label = parent.querySelector('span') ? parent.querySelector('span').textContent : '';
            openTicketMenuLevel(menu, label, sub);
        });
    }
    menu.style.left = '';
    menu.style.top  = '';
    menu.classList.remove('ctx-drilled', 'flip-sub');
    menu.querySelector('.ctx-sheet-level2').innerHTML = '';
    menu.classList.add('active', 'ctx-sheet');
    menu.scrollTop = 0;
    ticketMenuSheetOpenedAt = Date.now();
}

/**
 * Slides a submenu into the phone sheet as its second level, with a Back button and the parent's label.
 *
 * The items are a copy of the desktop submenu, so their inline onclick handlers work unchanged.
 */
function openTicketMenuLevel(menu, label, sub) {
    const level2 = menu.querySelector('.ctx-sheet-level2');
    level2.innerHTML =
        '<div class="ctx-sheet-level2-head">'
      +   '<button type="button" class="ctx-sheet-back">'
      +     '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 18 9 12 15 6"/></svg>'
      +     '<span>' + escapeHtml(t('common.back')) + '</span>'
      +   '</button>'
      +   '<span class="ctx-sheet-level2-title">' + escapeHtml(label) + '</span>'
      + '</div>'
      + '<div class="ctx-sheet-level2-list">' + sub.innerHTML + '</div>';
    level2.querySelector('.ctx-sheet-back').onclick = function () {
        menu.classList.remove('ctx-drilled');
    };
    level2.scrollTop = 0;
    // Read a layout value first, so the panel is laid out off-screen before
    // the class moves it - otherwise the browser skips the slide.
    void level2.offsetWidth;
    menu.classList.add('ctx-drilled');
}

// The long press itself. Touch only: a mouse has a right button.
(function wireTicketLongPress() {
    const HOLD_MS = 500;
    const SLOP_PX = 10;          // a finger that moves this far is scrolling, not holding
    let timer = null, startX = 0, startY = 0, fired = false;

    /** Stops a pending long-press timer. */
    function cancel() { if (timer) { clearTimeout(timer); timer = null; } }

    document.addEventListener('touchstart', function (e) {
        fired = false;
        if (!ticketMenuIsSheet() || e.touches.length !== 1) return;
        const row = e.target.closest && e.target.closest(ticketRowSelector(''));
        if (!row) return;
        startX = e.touches[0].clientX;
        startY = e.touches[0].clientY;
        cancel();
        timer = setTimeout(function () {
            timer = null;
            fired = true;
            try { if (navigator.vibrate) navigator.vibrate(12); } catch (err) { /* optional */ }
            openTicketContextMenu({
                /**
                 * No-op stand-in, so the synthetic long-press event can be passed where a real event is expected.
                 */
                preventDefault: function () {}, target: row, clientX: startX, clientY: startY
            }, Number(row.dataset.ticketId), row.dataset.ticketNumber || '');
        }, HOLD_MS);
    }, { passive: true });

    document.addEventListener('touchmove', function (e) {
        if (!timer) return;
        const p = e.touches[0];
        if (Math.abs(p.clientX - startX) > SLOP_PX || Math.abs(p.clientY - startY) > SLOP_PX) cancel();
    }, { passive: true });

    // Lifting the finger after the menu opened must not ALSO open the ticket:
    // preventing the touchend stops the browser making a click out of it.
    document.addEventListener('touchend', function (e) {
        cancel();
        if (fired) { fired = false; if (e.cancelable) e.preventDefault(); }
    }, { passive: false });
    document.addEventListener('touchcancel', cancel, { passive: true });
})();

// Right-click a ticket -> Move to trash (soft-delete the context-menu target).
async function contextMoveToTrash() {
    const id = ctxTargetTicketId;
    const ref = ctxTargetTicketRef;
    closeTicketContextMenu();
    if (!id) return;
    try {
        const res = await fetch(API_BASE + 'delete_ticket.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ ticket_id: id })
        });
        const data = await res.json();
        if (!data.success) throw new Error(data.error || 'failed');
        showToast(`${ref || 'Ticket'} → Trash`, 'success');
        clearReadingPaneIfTicket(id);
        loadFolderCounts();
        loadEmails();
    } catch (e) { showToast('Move to trash failed: ' + e.message, 'error'); }
}

// ===========================================================================
// Snoozing tickets (#933)
// ===========================================================================
//
// "I can't do anything with this until Thursday." Snoozing takes the ticket out
// of every folder and puts it in Snoozed until its time comes, so the morning
// queue is work rather than a list of things to re-decide you can't touch.
//
// The wake time is computed SERVER-SIDE from a preset key — the labels here are
// only labels. That keeps one definition of what "tomorrow morning" means (the
// analyst's zone, the install's wake hour) instead of two that drift, and means
// a stale page can't snooze a ticket to yesterday.
//
// Waking is the clock: a ticket is asleep while snoozed_until is in the future
// and awake the moment it isn't. Nothing has to run for it to come back.

// The presets, in the order they appear. `key` is what the server understands;
// `at` computes the same instant locally so the row can show what it means.
//
// `available` drops a preset whose name would stop being true. "This evening"
// after 18:00 can only mean tomorrow evening, and a row reading "This evening —
// Tomorrow 18:00" is a menu arguing with itself. Gmail hides its presets the
// same way, and "In 3 hours" already covers the rest of the night.
const SNOOZE_PRESETS = [
    { key: 'three_hours', label: 'tickets.snooze.three_hours', at: () => new Date(Date.now() + 3 * 3600 * 1000) },
    { key: 'tonight',     label: 'tickets.snooze.tonight',     at: () => atHourLocal(18, 0),
      available: () => new Date().getHours() < 18 },
    { key: 'tomorrow',    label: 'tickets.snooze.tomorrow',    at: () => atHourLocal(snoozeWakeHour(), 1) },
    { key: 'next_week',   label: 'tickets.snooze.next_week',   at: () => nextMondayLocal(snoozeWakeHour()) },
];

/** Returns the snooze presets whose name is still true right now ("This evening" drops out after 18:00). */
function availableSnoozePresets() {
    return SNOOZE_PRESETS.filter(p => !p.available || p.available());
}

/** The install's snooze wake hour from window.SNOOZE_WAKE_HOUR, or 9 when it is missing or invalid. */
function snoozeWakeHour() {
    const h = Number(window.SNOOZE_WAKE_HOUR);
    return (Number.isInteger(h) && h >= 0 && h <= 23) ? h : 9;
}

// A Date at `hour` today plus `addDays`. Mirrors the server's "tonight"/"tomorrow"
// arithmetic; "tonight" rolls forward a day when 18:00 has already gone.
function atHourLocal(hour, addDays) {
    const d = new Date();
    d.setDate(d.getDate() + (addDays || 0));
    d.setHours(hour, 0, 0, 0);
    if (!addDays && d <= new Date()) d.setDate(d.getDate() + 1);
    return d;
}

/** Returns the next Monday (1 to 7 days ahead, never today) at the given hour, local time. */
function nextMondayLocal(hour) {
    const d = new Date();
    // 1..7 days forward — never today, so "next week" can't mean "in ten minutes".
    const delta = ((8 - d.getDay()) % 7) || 7;
    d.setDate(d.getDate() + delta);
    d.setHours(hour, 0, 0, 0);
    return d;
}

// "Today 15:00" / "Tomorrow 09:00" / "Mon 4 Aug, 09:00" — in the analyst's zone.
// Deliberately always carries the time: "Thursday" alone leaves them wondering
// whether the ticket is back first thing or at the end of the day.
function formatWakeTime(value) {
    if (!value) return '';
    const d = (value instanceof Date) ? value : parseUTCDate(value);
    if (!d || isNaN(d.getTime())) return '';
    const time = fmtTime(d);
    const ymd = ymdInZone(d);
    const now = new Date();
    if (ymd === ymdInZone(now)) return t('tickets.snooze.today_at').replace('%s', time);
    if (ymd === ymdInZone(new Date(now.getTime() + 86400000))) return t('tickets.snooze.tomorrow_at').replace('%s', time);
    const day = fmtWeekday(d, true) + ' ' + fmtDayMonth(d);
    return `${day}, ${time}`;
}

// The small moon pill on a list row. Only rendered for a snooze still in the
// future — the endpoint already nulls expired ones, and this is the second belt.
/* ─────────────────────────────────────────────────────────────────────────────
 * Row display chips (discussion #61)
 *
 * What appears on each ticket row is per-analyst, resolved server-side and handed
 * to us as INBOX_ROW_DISPLAY — see includes/inbox_display.php. Every value has
 * already been validated against the registry there, but these functions still
 * whitelist before building a class name, because a renderer that trusts its
 * input is one stored value away from markup injection.
 *
 * ⚠️ Three placements, and the reason there are three:
 *   stripe → a bar on the LEFT EDGE. Costs no horizontal space, reads instantly
 *            down a queue, and cannot be confused with the SLA dot.
 *   block  → a small square top-RIGHT. Quiet; deliberately not top-left, where it
 *            would fight the unread marker.
 *   pill/dot → in the footer row beside the date, next to the SLA pill. The
 *            noisiest, and the only one that carries the actual word.
 *
 * The SLA indicator in that footer is ALREADY a red/amber/green dot. A priority
 * dot is therefore available but not the default: two traffic lights in one row,
 * meaning different things, is worse than one.
 * ───────────────────────────────────────────────────────────────────────────── */

const INBOX_STYLE_WHITELIST = ['off', 'stripe', 'pill', 'block', 'dot', 'name', 'initials'];

/**
 * Returns the analyst's display style for a row field (priority, status, agent) from INBOX_ROW_DISPLAY.
 *
 * Anything outside the whitelist comes back as 'off', because the value is used to build markup.
 */
function inboxRowStyle(field) {
    const cfg = (typeof INBOX_ROW_DISPLAY === 'object' && INBOX_ROW_DISPLAY) ? INBOX_ROW_DISPLAY : {};
    const v = cfg[field];
    return INBOX_STYLE_WHITELIST.includes(v) ? v : 'off';
}

/** Is any field currently asking for this placement? Lets us skip empty containers. */
function inboxAnyStyleIs(placement) {
    return ['priority', 'status'].some(f => inboxRowStyle(f) === placement);
}

/**
 * "Ed Mozley" → "EM". Falls back to the first two characters of a single word,
 * so a mononym or a service account still renders something rather than a blank
 * chip that looks like a bug.
 */
function inboxInitials(name) {
    const parts = String(name || '').trim().split(/\s+/).filter(Boolean);
    if (!parts.length) return '';
    if (parts.length === 1) return parts[0].substring(0, 2).toUpperCase();
    return (parts[0][0] + parts[parts.length - 1][0]).toUpperCase();
}

/** A safe CSS colour, or null. Anything unrecognised is dropped rather than emitted. */
function inboxSafeColour(value) {
    const v = String(value || '').trim();
    return /^#[0-9a-fA-F]{3,8}$/.test(v) ? v : null;
}

/** The left-edge stripes. Both priority and status may ask for one; they stack. */
function inboxRowStripes(email) {
    if (!inboxAnyStyleIs('stripe')) return '';
    const bars = [];
    if (inboxRowStyle('priority') === 'stripe') {
        const c = inboxSafeColour(email.priority_colour);
        if (c && email.priority) {
            bars.push(`<span class="email-stripe" style="background:${c}" title="${escapeHtml(email.priority)}"></span>`);
        }
    }
    if (inboxRowStyle('status') === 'stripe') {
        const c = inboxSafeColour(email.status_colour);
        if (c && email.status) {
            bars.push(`<span class="email-stripe" style="background:${c}" title="${escapeHtml(email.status)}"></span>`);
        }
    }
    return bars.length ? `<span class="email-stripes">${bars.join('')}</span>` : '';
}

/** The top-right blocks. Same stacking rule as stripes. */
function inboxRowBlocks(email) {
    if (!inboxAnyStyleIs('block')) return '';
    const blocks = [];
    if (inboxRowStyle('priority') === 'block') {
        const c = inboxSafeColour(email.priority_colour);
        if (c && email.priority) {
            blocks.push(`<span class="email-block" style="background:${c}" title="${escapeHtml(email.priority)}"></span>`);
        }
    }
    if (inboxRowStyle('status') === 'block') {
        const c = inboxSafeColour(email.status_colour);
        if (c && email.status) {
            blocks.push(`<span class="email-block" style="background:${c}" title="${escapeHtml(email.status)}"></span>`);
        }
    }
    return blocks.length ? `<span class="email-blocks">${blocks.join('')}</span>` : '';
}

/** Pills and dots for the footer row, plus the agent chip. */
function inboxRowChips(email) {
    const out = [];

    /** Adds a pill or dot for one field to the footer chips when that field is set to pill or dot. */
    const colourField = (field, value, colour) => {
        const style = inboxRowStyle(field);
        if (style !== 'pill' && style !== 'dot') return;
        if (!value) return;
        const c = inboxSafeColour(colour);
        if (style === 'dot') {
            out.push(`<span class="email-chip-dot" style="background:${c || '#999'}" title="${escapeHtml(value)}"></span>`);
        } else {
            // Tint the pill from the same colour rather than inventing a palette.
            // The border carries the hue; the text stays readable on any theme.
            // ⚠️ The label is its own element so a narrow screen can hide it and
            // leave the dot — a pill degrades to its quietest form rather than
            // wrapping or being dropped entirely. See mobile.css.
            const border = c ? ` style="border-color:${c}"` : '';
            out.push(`<span class="email-chip-pill"${border} title="${escapeHtml(value)}">`
                   + (c ? `<span class="email-chip-dot" style="background:${c}"></span>` : '')
                   + `<span class="email-chip-label">${escapeHtml(value)}</span></span>`);
        }
    };

    colourField('priority', email.priority, email.priority_colour);
    colourField('status',   email.status,   email.status_colour);

    const agentStyle = inboxRowStyle('agent');
    if (agentStyle === 'name' || agentStyle === 'initials') {
        const name = email.assignee_name || '';
        if (name) {
            const label = agentStyle === 'initials' ? inboxInitials(name) : name;
            out.push(`<span class="email-chip-agent ${agentStyle === 'initials' ? 'is-initials' : ''}" `
                   + `title="${escapeHtml(name)}">${escapeHtml(label)}</span>`);
        }
    }

    return out.join('');
}

/**
 * The moon pill showing when a snoozed ticket wakes, for its list row.
 *
 * Returns '' unless the snooze is still in the future; the reason, if any, goes in the tooltip.
 */
function snoozeRowPill(snoozedUntil, reason) {
    if (!snoozedUntil) return '';
    const d = parseUTCDate(snoozedUntil);
    if (!d || isNaN(d.getTime()) || d <= new Date()) return '';
    const when = formatWakeTime(d);
    const title = reason
        ? `${t('tickets.snooze.until').replace('%s', when)} — ${reason}`
        : t('tickets.snooze.until').replace('%s', when);
    return `<span class="email-snooze-pill" title="${escapeHtml(title)}">🌙 ${escapeHtml(when)}</span>`;
}

// Build the Snooze flyout. Rebuilt on every open so the labels carry live times —
// a menu built at page load would still be offering "Tomorrow · Wed 09:00" on
// Thursday, and an analyst reads the label, not the key behind it.
function populateContextSnoozeSubmenu() {
    const sub = document.getElementById('ctxSnoozeSubmenu');
    if (!sub) return;
    const rows = availableSnoozePresets().map(p => {
        const when = formatWakeTime(p.at());
        return `<div class="ticket-context-submenu-item" onclick="snoozeFromContext('${p.key}')">
            <span class="ctx-status-name">${escapeHtml(t(p.label))}</span>
            <span class="ctx-snooze-when">${escapeHtml(when)}</span>
        </div>`;
    }).join('');
    sub.innerHTML = rows +
        `<div class="ticket-context-submenu-item" onclick="openSnoozeModal()">
            <span class="ctx-status-name" style="font-style: italic;">${escapeHtml(t('tickets.snooze.pick'))}</span>
        </div>`;
}

// Is the context-menu target asleep? Read from the loaded list row, or from the
// open ticket when the menu was raised on the one in the reading pane.
function ctxTargetIsSnoozed() {
    const rec = emails.find(e => e.ticket_id == ctxTargetTicketId);
    if (rec && rec.snoozed_until) return true;
    return !!(currentEmail && currentEmail.ticket_id == ctxTargetTicketId && currentEmail.snooze);
}

// Which tickets does a snooze/wake act on? Same rule as every other context
// action: the whole selection when the menu was raised inside it, else the one row.
function ctxSnoozeTargets() {
    return ctxActsOnSelection ? selectedTicketIds() : (ctxTargetTicketId ? [ctxTargetTicketId] : []);
}

/**
 * Snoozes the context-menu target (or the whole selection) via snooze_ticket.php.
 *
 * The server works out the wake time from the preset key; 'custom' sends untilLocal instead. On
 * success it toasts the wake time, clears the reading pane of any snoozed ticket and reloads the list.
 * @param preset      a SNOOZE_PRESETS key, or 'custom'
 * @param untilLocal  'YYYY-MM-DD HH:MM' for a custom snooze
 * @param reason      optional note shown on the snoozed ticket
 */
async function snoozeFromContext(preset, untilLocal, reason) {
    const ids = ctxSnoozeTargets();
    closeTicketContextMenu();
    if (!ids.length) return;
    try {
        const res = await fetch(API_BASE + 'snooze_ticket.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                ticket_ids: ids,
                preset: preset,
                until_local: untilLocal || null,
                reason: reason || ''
            })
        });
        const data = await res.json();
        if (!data.success) throw new Error(data.error || 'failed');

        const when = formatWakeTime(data.snoozed_until);
        showToast(
            data.snoozed > 1
                ? t('tickets.snooze.toast_many').replace('%d', String(data.snoozed)).replace('%s', when)
                : t('tickets.snooze.toast_one').replace('%s', when),
            'success'
        );
        // The ticket has left the current folder, so the reading pane would be
        // showing something the list no longer holds.
        ids.forEach(id => clearReadingPaneIfTicket(id));
        clearMultiSelection({ repaint: false });
        loadFolderCounts();
        loadEmails();
    } catch (e) {
        showToast(t('tickets.snooze.failed') + ': ' + e.message, 'error');
    }
}

/** Wakes the context-menu target, or the whole selection, from the right-click menu. */
async function wakeFromContext() {
    const ids = ctxSnoozeTargets();
    closeTicketContextMenu();
    await wakeTickets(ids);
}

// Shared by the context menu and the reading-pane banner button.
async function wakeTickets(ids) {
    if (!ids || !ids.length) return;
    try {
        const res = await fetch(API_BASE + 'wake_ticket.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ ticket_ids: ids })
        });
        const data = await res.json();
        if (!data.success) throw new Error(data.error || 'failed');
        // Report what actually happened. "Woke 0 tickets" is a real outcome when
        // the snooze expired a second earlier, and claiming otherwise is a lie.
        if (!data.woken) { showToast(t('tickets.snooze.wake_none'), 'info'); }
        else {
            showToast(
                data.woken > 1
                    ? t('tickets.snooze.wake_many').replace('%d', String(data.woken))
                    : t('tickets.snooze.wake_one'),
                'success'
            );
        }
        const openId = (currentEmail && ids.includes(Number(currentEmail.ticket_id))) ? currentEmail.id : null;
        loadFolderCounts();
        await loadEmails();
        if (openId) selectEmail(openId, {refresh: true});
    } catch (e) {
        showToast(t('tickets.snooze.wake_failed') + ': ' + e.message, 'error');
    }
}

// --- Snooze until a specific time -----------------------------------------
let snoozeModalTargets = [];

/** Opens the "snooze until" dialog for the context-menu targets, defaulting to tomorrow at the wake hour. */
function openSnoozeModal() {
    snoozeModalTargets = ctxSnoozeTargets();
    closeTicketContextMenu();
    if (!snoozeModalTargets.length) return;

    document.getElementById('snoozeTicketRef').textContent = snoozeModalTargets.length > 1
        ? t('tickets.bulk.n_selected').replace('%d', String(snoozeModalTargets.length))
        : ctxTargetTicketRef;

    // Default to tomorrow at the install's wake hour — the most likely answer,
    // and it means the dialog opens on a valid future time rather than on today
    // at 00:00, which the server would (correctly) refuse.
    const d = atHourLocal(snoozeWakeHour(), 1);
    document.getElementById('snoozeDate').value = ymdInZone(d);
    document.getElementById('snoozeTime').value =
        String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0');
    document.getElementById('snoozeReason').value = '';
    document.getElementById('snoozeSaveBtn').disabled = false;
    document.getElementById('snoozeModal').classList.add('active');
    setTimeout(() => document.getElementById('snoozeDate').focus(), 50);
}

/** Closes the "snooze until" dialog and forgets its targets. */
function closeSnoozeModal() {
    document.getElementById('snoozeModal').classList.remove('active');
    snoozeModalTargets = [];
}

/** Snoozes the dialog's tickets until the picked date and time, through the same path as the presets. */
async function saveCustomSnooze() {
    const date = document.getElementById('snoozeDate').value;
    const time = document.getElementById('snoozeTime').value;
    const reason = document.getElementById('snoozeReason').value.trim();
    if (!date || !time) { showToast(t('tickets.snooze.need_datetime'), 'error'); return; }

    const ids = snoozeModalTargets.slice();
    const btn = document.getElementById('snoozeSaveBtn');
    btn.disabled = true;
    closeSnoozeModal();
    // Reuse the one write path. The ids are passed through ctxSnoozeTargets() by
    // way of the module-level context, which the modal has not disturbed.
    ctxTargetTicketId = ids.length === 1 ? ids[0] : ctxTargetTicketId;
    await snoozeFromContext('custom', `${date} ${time}`, reason);
    btn.disabled = false;
}

// Reading-pane banner on a sleeping ticket. Quiet like the split banners rather
// than loud like merged-away: nothing is wrong here, the ticket is just resting,
// and the one thing an analyst wants is the way out of it.
function buildSnoozeBanner(email) {
    const s = email && email.snooze;
    if (!s || !s.snoozed_until) return '';
    const when = formatWakeTime(s.snoozed_until);
    const who = s.snoozed_by_name ? t('tickets.snooze.by').replace('%s', s.snoozed_by_name) : '';
    const why = s.reason ? ` — ${escapeHtml(s.reason)}` : '';
    return `
        <div class="merge-banner merge-banner-snooze">
            <span class="merge-banner-icon">🌙</span>
            <div class="merge-banner-text">
                <strong>${escapeHtml(t('tickets.snooze.until').replace('%s', when))}</strong>${why}
                <div>${escapeHtml(who)} ${escapeHtml(t('tickets.snooze.banner_hint'))}</div>
            </div>
            <button type="button" class="btn btn-secondary merge-banner-btn"
                    onclick="wakeTickets([${Number(email.ticket_id)}])">${escapeHtml(t('tickets.context.wake'))}</button>
        </div>`;
}

// ===========================================================================
// Collision detection — who else is in this ticket (#934)
// ===========================================================================
//
// Two analysts answering the same customer is the oldest service-desk annoyance
// there is, and until now nothing said a word about it. The open ticket sends a
// heartbeat; the same request comes back with everyone else who is here.
//
// Presence is a HEARTBEAT, not a session: a row counts only while it is fresh,
// so a closed tab, a crashed browser or a dead network clears itself after one
// stale window with nothing having to run. The explicit leave below is only an
// optimisation to make that instant.
//
// It WARNS, it never blocks. Two people may legitimately both need to write.

const PRESENCE_BEAT_MS = 10000;   // three beats inside the server's 30s stale window
let presenceTicketId = null;      // the ticket we are currently announcing on
// ── Live updates (GH #267) ──────────────────────────────────────────────────
// The open ticket follows what everybody else does to it, through the page's one
// heartbeat (assets/js/live-pulse.js). Nothing on screen is ever thrown away: the
// conversation (append-only) always catches up; the rest redraws only when nothing is
// being typed, saved or chosen - otherwise a small "Updated just now · Refresh" prompt.
let liveTicketId = 0, liveTicketStop = null;

/** Follow this ticket (0 = none). Safe to call on every draw. */
function liveWatchOpenTicket(ticketId) {
    ticketId = Number(ticketId) || 0;
    if (ticketId === liveTicketId) return;
    if (liveTicketStop) liveTicketStop();
    liveTicketStop = null;
    liveTicketId = ticketId;
    if (ticketId && window.LivePulse) {
        liveTicketStop = LivePulse.watch('ticket:' + ticketId, (topic, info) => liveOpenTicketChanged(ticketId, info));
    }
}

/** Is somebody in the middle of something on the open ticket? */
function liveTicketBusy() {
    if (typeof ticketHasUnsavedInput === 'function' && ticketHasUnsavedInput()) return true;
    if (ticketPendingWrites > 0) return true;
    if (window.TicketWorkspace?.isActive() && TicketWorkspace.hasUnsavedWork?.()) return true;
    if (document.querySelector('.modal.active, #ticketContextMenu.active')) return true;
    const a = document.activeElement;
    const pane = document.getElementById('readingPane');
    return !!(a && pane && pane.contains(a) && (a.matches('input, textarea, select') || a.isContentEditable));
}

async function liveOpenTicketChanged(ticketId, info) {
    if (Number(currentEmail?.ticket_id) !== ticketId) return;
    const busy = liveTicketBusy();
    if (info.mine || busy) {
        // Messages and replies can arrive while you write - show them; they never
        // touch what you are typing.
        if (document.getElementById('threadContainer')) {
            loadCorrespondenceThread(ticketId, true);
            loadTicketAttachments(ticketId);
        }
        if (busy && !info.mine) LivePulse.busyChip(document.getElementById('readingPane'), () => liveReloadTicket(ticketId));
        return;
    }
    liveReloadTicket(ticketId);
}

/** Redraw the open ticket quietly - no spinner, and the reading pane keeps its place. */
async function liveReloadTicket(ticketId) {
    try {
        const d = await (await fetch(`${API_BASE}get_email_detail.php?ticket_id=${ticketId}`)).json();
        if (!d.success || Number(currentEmail?.ticket_id) !== ticketId || liveTicketBusy()) return;
        const pane = document.getElementById('readingPane');
        const scrollers = [pane, ...pane.querySelectorAll('.tw-main, .tw-properties')];
        const tops = scrollers.map(el => el.scrollTop);
        displayEmail(d.email, d.recordings || []);
        const after = [pane, ...pane.querySelectorAll('.tw-main, .tw-properties')];
        after.forEach((el, i) => { if (tops[i]) el.scrollTop = tops[i]; });
    } catch (e) { /* the next change tries again */ }
}

let presenceTimer    = null;
let presenceOthers   = [];        // last known others, for the composer warning
let presenceComposing = false;    // is OUR reply/forward/note composer open?

/** Start (or move) the heartbeat to a ticket. Safe to call repeatedly. */
function startPresence(ticketId) {
    ticketId = Number(ticketId) || 0;
    if (!ticketId) return;
    if (presenceTicketId === ticketId) return;      // already announcing there

    // Moving between tickets: stop announcing on the old one straight away, so a
    // colleague doesn't see us lingering on a ticket we have left.
    if (presenceTicketId) leavePresence(presenceTicketId);

    presenceTicketId = ticketId;
    presenceOthers = [];
    presenceComposing = false;
    renderPresenceStrip();

    beatPresence();
    if (presenceTimer) clearInterval(presenceTimer);
    presenceTimer = setInterval(beatPresence, PRESENCE_BEAT_MS);
}

/** Stop announcing entirely (the reading pane emptied). */
function stopPresence() {
    liveWatchOpenTicket(0);   // GH #267: nothing open, nothing to keep current
    if (presenceTimer) { clearInterval(presenceTimer); presenceTimer = null; }
    if (presenceTicketId) leavePresence(presenceTicketId);
    presenceTicketId = null;
    presenceOthers = [];
    presenceComposing = false;
    renderPresenceStrip();
}

/**
 * Sends one presence heartbeat for the open ticket and repaints who else is in it.
 *
 * Skipped while the tab is hidden, and a reply that arrives after the analyst has moved to another
 * ticket is ignored.
 */
async function beatPresence() {
    const id = presenceTicketId;
    if (!id) return;
    // A hidden tab is not "here" — a background tab left open all afternoon
    // would otherwise keep announcing a colleague who walked away hours ago.
    // Skipping the beat lets them go stale naturally, and the next visible beat
    // brings them straight back.
    if (document.hidden) return;
    try {
        const res = await fetch(API_BASE + 'ticket_presence.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ ticket_id: id, composing: presenceComposing })
        });
        const data = await res.json();
        // The reply may land after the analyst has moved on; painting it would
        // put the previous ticket's faces on the current one.
        if (!data.success || presenceTicketId !== id) return;
        presenceOthers = data.others || [];
        renderPresenceStrip();
        renderComposerCollisionWarning();
    } catch (e) {
        // A failed heartbeat is not worth a toast. The strip simply keeps its
        // last state and the next beat corrects it.
    }
}

/** Fire-and-forget leave. Uses sendBeacon during teardown, when fetch is unreliable. */
function leavePresence(ticketId) {
    const body = JSON.stringify({ ticket_id: Number(ticketId) || 0, leave: true });
    try {
        if (navigator.sendBeacon) {
            navigator.sendBeacon(API_BASE + 'ticket_presence.php', new Blob([body], { type: 'application/json' }));
            return;
        }
    } catch (e) { /* fall through to fetch */ }
    try {
        fetch(API_BASE + 'ticket_presence.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: body, keepalive: true
        });
    } catch (e) { /* nothing depends on this arriving */ }
}

/**
 * Tell the server whether our composer is open.
 *
 * Beats immediately rather than waiting for the next tick: "is writing a reply"
 * is only useful if it appears while they are still writing it.
 */
function setPresenceComposing(on) {
    const next = !!on;
    if (next === presenceComposing) return;
    presenceComposing = next;
    beatPresence();
}

/**
 * Join names the way a person would: "A", "A and B", "A, B and C".
 * The conjunction is translated — t() returns the KEY when a string is missing,
 * so it must be a real one rather than a `|| 'and'` fallback that would render
 * the literal text "common.and" on screen.
 */
function joinNames(names) {
    const and = t('tickets.presence.and');
    if (names.length <= 1) return names[0] || '';
    if (names.length === 2) return `${names[0]} ${and} ${names[1]}`;
    return `${names.slice(0, -1).join(', ')} ${and} ${names[names.length - 1]}`;
}

/**
 * Paint the strip. Two states, because they deserve different weight: someone
 * merely having the ticket open is information, someone WRITING is the moment
 * your work becomes duplicated effort.
 */
function renderPresenceStrip() {
    const el = document.getElementById('presenceStrip');
    if (!el) return;
    if (!presenceOthers.length) { el.hidden = true; el.innerHTML = ''; return; }

    const composing = presenceOthers.filter(p => p.composing);
    const viewing   = presenceOthers.filter(p => !p.composing);

    const faces = presenceOthers.map(p => `
        <span class="presence-face ${p.composing ? 'is-composing' : ''}" title="${escapeHtml(p.name)}">
            ${escapeHtml(p.initials)}
        </span>`).join('');

    let message;
    if (composing.length) {
        const names = joinNames(composing.map(p => p.name));
        message = `<strong>${escapeHtml(
            composing.length > 1
                ? t('tickets.presence.are_replying').replace('%s', names)
                : t('tickets.presence.is_replying').replace('%s', names)
        )}</strong>`;
        if (viewing.length) {
            message += ' ' + escapeHtml(
                viewing.length > 1
                    ? t('tickets.presence.also_viewing_many').replace('%s', joinNames(viewing.map(p => p.name)))
                    : t('tickets.presence.also_viewing').replace('%s', viewing[0].name)
            );
        }
    } else {
        const names = joinNames(viewing.map(p => p.name));
        message = escapeHtml(
            viewing.length > 1
                ? t('tickets.presence.also_viewing_many').replace('%s', names)
                : t('tickets.presence.also_viewing').replace('%s', names)
        );
    }

    el.className = 'presence-strip' + (composing.length ? ' presence-strip-composing' : '');
    el.innerHTML = `<span class="presence-faces">${faces}</span><span class="presence-text">${message}</span>`;
    el.hidden = false;
}

/**
 * The warning inside our own composer.
 *
 * Deliberately a line of text above the editor and NOT a block: two analysts may
 * genuinely both need to write (an escalation and a holding reply), so this is a
 * "did you know" and never a refusal. It appears and disappears live, because
 * the person you would collide with may start or stop typing while you draft.
 */
function renderComposerCollisionWarning() {
    const slot = document.getElementById('composerCollisionWarning');
    if (!slot) return;
    const composing = presenceOthers.filter(p => p.composing);
    if (!composing.length) { slot.hidden = true; slot.innerHTML = ''; return; }
    const names = joinNames(composing.map(p => p.name));
    slot.innerHTML = `⚠️ ${escapeHtml(
        composing.length > 1
            ? t('tickets.presence.warn_many').replace('%s', names)
            : t('tickets.presence.warn_one').replace('%s', names)
    )}`;
    slot.hidden = false;
}

// Leave properly when the page goes away. `pagehide` fires where `unload`
// doesn't (bfcache, mobile Safari), and `visibilitychange` covers the tab being
// hidden — the beat already skips hidden tabs, this just makes it immediate.
window.addEventListener('pagehide', () => { if (presenceTicketId) leavePresence(presenceTicketId); });
document.addEventListener('visibilitychange', () => {
    if (document.hidden) { if (presenceTicketId) leavePresence(presenceTicketId); }
    else { beatPresence(); }
});

// ===== Trash folder context menu (Empty trash) =====
/** Opens the Trash folder's right-click menu (Empty trash) at the cursor, kept inside the viewport. */
function openTrashContextMenu(event) {
    event.preventDefault();
    const menu = document.getElementById('trashContextMenu');
    if (!menu) return;
    menu.classList.add('active');
    const rect = menu.getBoundingClientRect();
    let x = event.clientX, y = event.clientY;
    if (x + rect.width  > window.innerWidth)  x = window.innerWidth  - rect.width  - 4;
    if (y + rect.height > window.innerHeight) y = window.innerHeight - rect.height - 4;
    menu.style.left = x + 'px';
    menu.style.top = y + 'px';
}
/** Closes the Trash folder's right-click menu. */
function closeTrashContextMenu() {
    const m = document.getElementById('trashContextMenu');
    if (m) m.classList.remove('active');
}
/**
 * Permanently deletes every ticket in the trash after a confirm, via empty_trash.php.
 *
 * Clears the reading pane and refreshes the folder counts, and the list when Trash is open.
 */
async function emptyTrash() {
    closeTrashContextMenu();
    const n = folderCounts.trash_count || 0;
    if (n === 0) { showToast(window.t('tickets.inbox_ui.trash_is_already_empty'), 'info'); return; }
    if (!(await showConfirm({
        title: 'Empty trash',
        message: `Permanently delete all ${n} ticket(s) in the trash, including their emails, attachments and notes? This cannot be undone.`,
        okLabel: 'Empty trash', okClass: 'danger'
    }))) return;
    try {
        const res = await fetch(API_BASE + 'empty_trash.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' }, body: '{}'
        });
        const data = await res.json();
        if (!data.success) throw new Error(data.error || 'failed');
        showToast(`Trash emptied — ${data.deleted} ticket(s) permanently deleted`, 'success');
        currentEmail = null;
        selectedEmailId = null;
        document.getElementById('readingPane').innerHTML = '<div class="reading-pane-empty">Select an email to read</div>';
        loadFolderCounts();
        if (currentFilter.type === 'trash') loadEmails();
    } catch (e) { showToast('Empty trash failed: ' + e.message, 'error'); }
}

/**
 * Shift+click in the ticket list must not smear the browser's text selection
 * across the rows — and in Edge that selection also pops the "mini menu"
 * toolbar, so the two symptoms share one cause. The selection begins on
 * MOUSEDOWN, which is why the `.multi-selecting` class (applied on click) can't
 * prevent the first one; cancelling the default here does. Reported by Ed
 * against the assets list, fixed in both.
 */
document.addEventListener('mousedown', function (e) {
    if (!e.shiftKey) return;
    if (e.target.closest && e.target.closest('#emailList, #ticketTableContainer')) e.preventDefault();
});

// Outside click + Escape close the menus
document.addEventListener('mousedown', function (e) {
    const menu = document.getElementById('ticketContextMenu');
    if (menu && menu.classList.contains('active') && !menu.contains(e.target)) closeTicketContextMenu();
    const tmenu = document.getElementById('trashContextMenu');
    if (tmenu && tmenu.classList.contains('active') && !tmenu.contains(e.target)) closeTrashContextMenu();
});
document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') { closeTicketContextMenu(); closeTrashContextMenu(); }
});

/**
 * Keeps a right-click flyout (Set status, Assign to, Move to company...) inside the window.
 *
 * A flyout opens beside its row and runs downward, so on a row near the bottom of the
 * window its lower entries went off the page and could not be reached - Move to company,
 * the last flyout, first. When it would run off, it slides up until it fits, and it is
 * never taller than the window (it scrolls instead). Measured each time it opens, because
 * the menu's own position and the flyout's length change from one right-click to the next.
 * @param parent the .ticket-context-menu-parent row being opened
 */
function fitTicketContextSubmenu(parent) {
    const sub = parent.querySelector(':scope > .ticket-context-submenu');
    if (!sub) return;
    const MARGIN = 6;
    sub.style.top = '';
    sub.style.maxHeight = '';
    sub.style.position = sub.style.left = sub.style.right = '';
    if (ticketMenuIsSheet()) return;   // the phone sheet shows a second level instead

    // The menu itself scrolls (taller than the window): a scrolling box clips anything
    // outside it, so the flyout is placed against the WINDOW instead - beside the row,
    // overlapping the menu's edge by a couple of pixels so the pointer never crosses a
    // gap on its way in (the menu's scrollbar is hidden for the same reason).
    const menu = parent.closest('.ticket-context-menu');
    if (menu && menu.classList.contains('ctx-scroll')) {
        const mr = menu.getBoundingClientRect(), pr = parent.getBoundingClientRect();
        sub.style.position = 'fixed';
        sub.style.right = 'auto';
        sub.style.maxHeight = Math.min(parseFloat(getComputedStyle(sub).maxHeight) || Infinity, window.innerHeight - 2 * MARGIN) + 'px';
        const w = sub.offsetWidth, h = sub.offsetHeight;
        sub.style.left = (menu.classList.contains('flip-sub') ? mr.left - w + 2 : mr.right - 2) + 'px';
        sub.style.top = Math.max(MARGIN, Math.min(pr.top - 5, window.innerHeight - MARGIN - h)) + 'px';
        return;
    }
    const cssMax = parseFloat(getComputedStyle(sub).maxHeight) || Infinity;
    sub.style.maxHeight = Math.min(cssMax, window.innerHeight - 2 * MARGIN) + 'px';
    const r = sub.getBoundingClientRect();
    const over = r.bottom - (window.innerHeight - MARGIN);
    if (over > 0) {
        const top = Math.max(MARGIN, r.top - over);
        sub.style.top = (top - parent.getBoundingClientRect().top) + 'px';
    }
}
// Once per entry into a row (hover or keyboard focus), not on every move inside it.
['mouseover', 'focusin'].forEach(function (type) {
    document.addEventListener(type, function (e) {
        const parent = e.target.closest ? e.target.closest('.ticket-context-menu .ticket-context-menu-parent') : null;
        if (!parent || (e.relatedTarget instanceof Node && parent.contains(e.relatedTarget))) return;
        fitTicketContextSubmenu(parent);
    });
});
// A scrolling menu moves its rows under an open flyout: put the flyout back beside its row.
document.addEventListener('scroll', function (e) {
    const menu = e.target;
    if (!(menu instanceof Element) || !menu.classList.contains('ctx-scroll')) return;
    menu.querySelectorAll('.ticket-context-menu-parent:hover, .ticket-context-menu-parent:focus-within').forEach(fitTicketContextSubmenu);
}, true);
// Right-clicking a different row should reopen, not stack
window.addEventListener('blur', closeTicketContextMenu);
window.addEventListener('scroll', function (e) {
    // The phone sheet scrolls itself; only a scroll somewhere else closes it.
    const menu = document.getElementById('ticketContextMenu');
    if (menu && e.target instanceof Node && menu.contains(e.target)) return;
    closeTicketContextMenu();
}, true);

/* --- Context menu action: Link CMDB object --- */
/**
 * Right-click → Link to task (discussion #83).
 *
 * The other link items open a modal of their own. This one deliberately does
 * not: the task picker already exists on the reading pane's Links strip, and a
 * second copy of it in a modal is the "same question answered in two places"
 * that GH #77 was made of. So it opens the ticket you right-clicked — the one
 * you are about to work on anyway — and puts you in front of the real picker.
 */
async function openContextLinkTask() {
    closeTicketContextMenu();
    if (!ctxTargetTicketId) return;
    const id = ctxTargetTicketId;
    // TRAP: on a phone the strip picker opens inside the Links sheet, which
    // mobile.js has moved out of the reading pane and keeps hidden - the menu
    // item looked like it glitched and did nothing. Phones get a modal list
    // instead, built like Link to change; desktop keeps the strip picker.
    if (ticketMenuIsSheet()) { openLinkTaskModal(id, ctxTargetTicketRef); return; }
    await loadTicketById(id);
    openLinkTaskPicker(id);
}

// Phone Link to task modal: the change modal's shape (search box, a create row,
// then the list) over the same endpoint and link/create calls as the strip
// picker. An empty search lists the most recently updated tasks.
let linkTaskTicketId = null;
let linkTaskSearchTimer = null;
let linkTaskRows = [];

/** Opens the phone "Link to task" dialog for a ticket and loads the task list. */
function openLinkTaskModal(ticketId, ticketRef) {
    linkTaskTicketId = ticketId;
    document.getElementById('linkTaskTitle').textContent =
        t('tickets.tasks.modal_title', { ticket: ticketRef || ('#' + ticketId) });
    const s = document.getElementById('linkTaskSearch'); if (s) s.value = '';
    document.getElementById('linkTaskModal').classList.add('active');
    loadLinkTaskList();
}
/** Closes the phone "Link to task" dialog. */
function closeLinkTaskModal() { document.getElementById('linkTaskModal').classList.remove('active'); }
/** Reloads the "Link to task" list 250ms after the analyst stops typing. */
function linkTaskSearchDebounced() { clearTimeout(linkTaskSearchTimer); linkTaskSearchTimer = setTimeout(loadLinkTaskList, 250); }

/**
 * Fills the phone "Link to task" list from search_linkable_tasks.php for the typed search.
 *
 * Typed text also gets a "create" row; tasks already on another ticket say which one they move from.
 */
async function loadLinkTaskList() {
    const list = document.getElementById('linkTaskList');
    const typed = ((document.getElementById('linkTaskSearch') || {}).value || '').trim();
    list.innerHTML = '<div class="lp-empty">…</div>';
    let rows = [];
    try {
        const data = await fetch('../api/tickets/search_linkable_tasks.php?ticket_id=' + linkTaskTicketId
            + '&q=' + encodeURIComponent(typed)).then(r => r.json());
        if (!data.success) { list.innerHTML = '<div class="lp-empty">' + escapeHtml(data.error || t('tickets.tasks.link_failed')) + '</div>'; return; }
        rows = data.results || [];
    } catch (e) { /* still offer to create what they typed */ }
    linkTaskRows = rows;

    const createRow = typed
        ? `<div class="lp-row lp-create" onclick="pickLinkTask(-1)">
            <span class="lp-plus">＋</span><span>${escapeHtml(t('tickets.tasks.create_named', { title: typed }))}</span></div>`
        : '';
    // Indexed rather than inlined: a title with a quote would break an onclick
    // built by string concatenation (same reason the strip picker binds).
    const body = rows.map((r, i) => {
        const box = r.status_is_closed ? '&#9745;' : '&#9744;';
        const detail = r.linked_elsewhere
            ? t('tickets.tasks.moves_from', { ticket: r.linked_ticket_number || '' })
            : (r.status || '');
        return `<div class="lp-row" onclick="pickLinkTask(${i})">
            <span class="lp-num">${box}</span>
            <span class="lp-title">${escapeHtml(r.title || '')}</span>
            <span class="lp-status">${escapeHtml(detail)}</span></div>`;
    }).join('');
    const empty = typed ? t('tickets.tasks.no_matches') : t('tickets.tasks.none_yet');
    list.innerHTML = createRow + (body || '<div class="lp-empty">' + escapeHtml(empty) + '</div>');
}

/**
 * Links the picked task to the ticket, or creates a task from the typed text when idx is -1.
 *
 * A task already linked to another ticket asks first, because a task belongs to one ticket only.
 */
async function pickLinkTask(idx) {
    const ticketId = linkTaskTicketId;
    if (idx < 0) {
        const typed = ((document.getElementById('linkTaskSearch') || {}).value || '').trim();
        if (!typed) return;
        closeLinkTaskModal();
        await createTaskForTicket(ticketId, typed);
        return;
    }
    const r = linkTaskRows[idx];
    if (!r) return;
    // Same consent as the strip picker: a task belongs to ONE ticket, so this
    // takes it off the other one.
    if (r.linked_elsewhere) {
        const ok = await showConfirm({
            title:   t('tickets.tasks.move_title'),
            message: t('tickets.tasks.move_confirm', {
                title:  r.title || '',
                ticket: r.linked_ticket_number || t('tickets.tasks.another_ticket')
            }),
            okLabel: t('tickets.tasks.move_ok'),
            okClass: 'primary'
        });
        if (!ok) return;
    }
    closeLinkTaskModal();
    await linkTaskToTicket(ticketId, r.id);
}

/** Opens the "Link CMDB object" dialog for the right-clicked ticket, with an empty search and log. */
function openContextLinkCmdb() {
    closeTicketContextMenu();
    if (!ctxTargetTicketId) return;
    document.getElementById('ctxCmdbTicketRef').textContent = ctxTargetTicketRef;
    document.getElementById('ctxCmdbSearchInput').value = '';
    document.getElementById('ctxCmdbResults').innerHTML = '';
    ctxCmdbSessionCount = 0;
    document.getElementById('ctxCmdbSessionLog').textContent = 'None yet — pick from the search results above.';
    document.getElementById('ctxCmdbModal').classList.add('active');
    setTimeout(() => document.getElementById('ctxCmdbSearchInput').focus(), 50);
}

/** Closes the "Link CMDB object" dialog, refreshing the open ticket's CMDB list if it gained a link. */
function closeContextCmdbModal() {
    document.getElementById('ctxCmdbModal').classList.remove('active');
    // If we linked anything and the affected ticket is the one currently open
    // in the reading pane, refresh its CMDB-objects list so the UI matches.
    if (ctxCmdbSessionCount > 0 && currentEmail && parseInt(currentEmail.ticket_id, 10) === parseInt(ctxTargetTicketId, 10)) {
        loadCmdbObjects(currentEmail.ticket_id);
    }
}

// Wire search-as-you-type once
document.addEventListener('DOMContentLoaded', function () {
    const input = document.getElementById('ctxCmdbSearchInput');
    if (!input) return;
    input.addEventListener('input', function () {
        const q = input.value.trim();
        const results = document.getElementById('ctxCmdbResults');
        if (ctxCmdbAcTimer) clearTimeout(ctxCmdbAcTimer);
        if (q === '') { results.innerHTML = ''; return; }
        ctxCmdbAcTimer = setTimeout(async () => {
            try {
                const res = await fetch('../api/cmdb/search_objects.php?q=' + encodeURIComponent(q));
                const data = await res.json();
                const rows = data.success ? (data.results || []) : [];
                if (rows.length === 0) {
                    results.innerHTML = '<div class="ctx-cmdb-result" style="cursor:default;color:#999;font-style:italic;">No matches.</div>';
                    return;
                }
                results.innerHTML = rows.map(r => `
                    <div class="ctx-cmdb-result" data-id="${r.id}" data-name="${escapeHtml(r.name)}">
                        <span class="ctx-cmdb-result-name">${escapeHtml(r.name)}</span>
                        <span class="ctx-cmdb-result-class">${escapeHtml(r.class_name)}</span>
                    </div>
                `).join('');
                results.querySelectorAll('.ctx-cmdb-result[data-id]').forEach(el => {
                    el.addEventListener('click', () => linkContextCmdbObject(parseInt(el.dataset.id, 10), el.dataset.name));
                });
            } catch (e) {
                results.innerHTML = '<div class="ctx-cmdb-result" style="cursor:default;color:#c62828;">Search failed.</div>';
            }
        }, 200);
    });
});

/**
 * Links a CMDB object to the right-clicked ticket and adds it to the dialog's log.
 *
 * The dialog stays open with a cleared search, so several objects can be linked in one go.
 */
async function linkContextCmdbObject(objectId, objectName) {
    if (!ctxTargetTicketId) return;
    try {
        const res = await fetch('../api/tickets/save_ticket_cmdb_object.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ ticket_id: ctxTargetTicketId, cmdb_object_id: objectId })
        });
        const data = await res.json();
        if (!data.success) throw new Error(data.error || 'Link failed');

        ctxCmdbSessionCount++;
        const logEl = document.getElementById('ctxCmdbSessionLog');
        if (data.already_linked) {
            showToast(objectName + ' is already linked', 'error');
        } else {
            showToast('Linked ' + objectName, 'success');
            const line = document.createElement('div');
            line.textContent = '✓ ' + objectName;
            line.style.color = '#16a34a';
            if (ctxCmdbSessionCount === 1) logEl.innerHTML = '';
            logEl.appendChild(line);
        }
        // Clear input for the next pick — keeps the modal open for multi-link
        const input = document.getElementById('ctxCmdbSearchInput');
        input.value = '';
        input.focus();
        document.getElementById('ctxCmdbResults').innerHTML = '';
    } catch (err) {
        showToast('Error: ' + err.message, 'error');
    }
}

/* --- Context menu action: Record time --- */
// Schedule work on the right-clicked ticket, which may not be the one open in
// the reading pane. The row in `emails` carries the schedule columns, so the
// modal prefills what this ticket is already set to rather than the open one's.
function openContextSchedule() {
    closeTicketContextMenu();
    if (!ctxTargetTicketId) return;
    openScheduleModal(
        ctxTargetTicketId,
        ctxTargetTicketRef,
        emails.find(e => e.ticket_id == ctxTargetTicketId) || {}
    );
}

/** Opens the "Record time" dialog for the right-clicked ticket, set to now in the display zone. */
/** How many checklists the right-click submenu lists before "Search all checklists…". */
const CTX_CHECKLIST_SHOWN = 12;

/**
 * Right-click -> Attach checklist ▸ : the templates a ticket may use, like Set type.
 * One ticket: best matches first (the suggestion box's scoring); a selection: by name.
 * A checklist already on the ticket - on EVERY selected ticket - is ticked and inert.
 * Critical ones carry the padlock. "Search all checklists…" opens the full picker for
 * one ticket. Fetched each time the menu opens (the attached state changes), so it
 * shows "Loading…" for a moment; the phone sheet copies it when tapped into.
 */
async function populateContextChecklistSubmenu() {
    const sub = document.getElementById('ctxChecklistSubmenu');
    if (!sub) return;
    const ids = ctxActsOnSelection ? selectedTicketIds() : [ctxTargetTicketId];
    const asked = ids.join(',');
    sub.dataset.for = asked;
    sub.innerHTML = '<div class="ticket-context-submenu-item" style="color:#999; font-style: italic; cursor: default;">' + escapeHtml(t('common.loading')) + '</div>';
    let list = [];
    try {
        const res = await fetch(API_BASE + 'ticket_checklists.php?action=context_templates&ticket_ids=' + encodeURIComponent(asked));
        const data = await res.json();
        if (sub.dataset.for !== asked) return;   // the menu was reopened on another ticket meanwhile
        if (!data.success) throw new Error(data.error || '');
        list = data.templates || [];
    } catch (e) {
        if (sub.dataset.for === asked) sub.innerHTML = '<div class="ticket-context-submenu-item" style="color:#999; font-style: italic; cursor: default;">' + escapeHtml(t('tickets.context.checklists_failed')) + '</div>';
        return;
    }
    if (!list.length) {
        sub.innerHTML = '<div class="ticket-context-submenu-item" style="color:#999; font-style: italic; cursor: default;">' + escapeHtml(t('tickets.context.no_checklists')) + '</div>';
        return;
    }
    const lock = '<svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="#dc2626" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="margin-left:var(--space-1, 4px);flex-shrink:0"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>';
    const rows = list.slice(0, CTX_CHECKLIST_SHOWN).map(tpl => {
        const crit = tpl.effective_closure_mode === 'block' ? lock : '';
        if (tpl.attached_all) {
            return `<div class="ticket-context-submenu-item" style="cursor: default; opacity: .6;" title="${escapeHtml(t('tickets.context.checklist_attached'))}">
                <span class="ctx-status-name">${escapeHtml(tpl.title)}</span>${crit}<span class="ctx-status-check">&#10003;</span></div>`;
        }
        return `<div class="ticket-context-submenu-item" onclick="attachChecklistFromContext(${Number(tpl.id)})">
            <span class="ctx-status-name">${escapeHtml(tpl.title)}</span>${crit}</div>`;
    }).join('');
    // The full picker is for one ticket: search, categories, descriptions.
    const more = !ctxActsOnSelection
        ?`<div class="ticket-context-submenu-item" style="border-top: 1px solid var(--border, #e5e7eb);" onclick="openContextChecklistPicker()">
               <span class="ctx-status-name" style="font-style: italic;">${escapeHtml(t('tickets.context.search_checklists'))}</span></div>`
        : '';
    sub.innerHTML = rows + more;
}

/** "Search all checklists…": the full picker (checklists/ticket_view.js) for the right-clicked ticket. */
function openContextChecklistPicker() {
    closeTicketContextMenu();
    if (!ctxTargetTicketId || typeof openAttachChecklistModal !== 'function') return;
    openAttachChecklistModal(ctxTargetTicketId);
}

/**
 * Attach the chosen checklist to the right-clicked ticket, or to every selected one -
 * skipping any that already has it. Refreshes the reading pane's checklist card only
 * when the ticket open there was one of them.
 *
 * @param templateId  the checklist_templates id
 */
async function attachChecklistFromContext(templateId) {
    closeTicketContextMenu();
    const ids = ctxActsOnSelection ? selectedTicketIds() : [ctxTargetTicketId];
    let done = 0, already = 0, failed = 0;
    for (const id of ids) {
        try {
            const res = await fetch(API_BASE + 'ticket_checklists.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'attach_template', ticket_id: id, template_id: templateId, skip_if_attached: true })
            });
            const data = await res.json();
            if (!data.success) failed++;
            else if (data.skipped) already++;
            else done++;
        } catch (e) { failed++; }
    }
    const openId = currentEmail ? Number(currentEmail.ticket_id) : null;
    if (openId && ids.map(Number).includes(openId) && typeof loadTicketChecklists === 'function') loadTicketChecklists(openId);
    let msg = ids.length === 1
        ? (done ? t('tickets.context.checklist_attached_one') : '')
        : t('tickets.context.checklist_attached_many').replace('%d', String(done));
    if (already) msg += (msg ? ' ' : '') + t('tickets.context.checklist_already').replace('%d', String(already));
    if (failed)  msg += ' ' + t('tickets.context.checklist_failed').replace('%d', String(failed));
    showToast(msg, failed ? 'error' : 'success');
}

function openContextRecordTime() {
    closeTicketContextMenu();
    if (!ctxTargetTicketId) return;
    document.getElementById('ctxTimeTicketRef').textContent = ctxTargetTicketRef;
    document.getElementById('ctxTimeMinutes').value = '';
    document.getElementById('ctxTimeNotes').value = '';
    // Default the datetime-local field to "now" in the analyst's DISPLAY zone,
    // not the browser's (GH #116). The list of entries right below this modal
    // renders in USER_TIMEZONE, so an analyst in London set to Europe/Vienna
    // must be offered 19:03, not their laptop's 18:03 — otherwise the row they
    // are about to create disagrees with the time they were shown when typing.
    document.getElementById('ctxTimeWhen').value = nowForInput();
    document.getElementById('ctxTimeModal').classList.add('active');
    setTimeout(() => document.getElementById('ctxTimeMinutes').focus(), 50);
}

/** Closes the "Record time" dialog. */
function closeContextTimeModal() {
    document.getElementById('ctxTimeModal').classList.remove('active');
}

/**
 * Saves a time entry on the right-clicked ticket via save_time_entry.php, sending the time as UTC.
 *
 * Refreshes the time entries when that ticket is the one open in the reading pane.
 */
async function saveContextTimeEntry() {
    if (!ctxTargetTicketId) return;
    const minutes = parseInt(document.getElementById('ctxTimeMinutes').value, 10);
    const notes   = document.getElementById('ctxTimeNotes').value.trim();
    const when    = document.getElementById('ctxTimeWhen').value;

    if (!minutes || minutes <= 0) {
        showToast(window.t('tickets.inbox_ui.enter_the_number_of_minutes_spent'), 'error');
        return;
    }

    try {
        const res = await fetch('../api/tickets/save_time_entry.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                ticket_id: ctxTargetTicketId,
                time_spent_minutes: minutes,
                notes: notes,
                // Convert the picked wall clock to a UTC instant before sending
                // (GH #116). `entry_datetime` is stored UTC and read back
                // through parseUTCDate; posting the raw input value hands the
                // server a zone-less string it can only read as UTC, landing
                // the entry a whole UTC offset out.
                entry_datetime: inputToUTC(when)
            })
        });
        const data = await res.json();
        if (!data.success) throw new Error(data.error || 'Save failed');
        showToast('Logged ' + minutes + 'm on ' + ctxTargetTicketRef, 'success');
        closeContextTimeModal();
        // If the affected ticket is currently open in the reading pane,
        // refresh its time-entries list so the new row appears.
        if (currentEmail && parseInt(currentEmail.ticket_id, 10) === parseInt(ctxTargetTicketId, 10)) {
            loadTimeEntries(currentEmail.ticket_id);
        }
    } catch (err) {
        showToast('Error: ' + err.message, 'error');
    }
}

/* --- SLA panel in the reading pane ---------------------------------------
 * Fetches /api/tickets/get_ticket_sla.php and renders a small status panel
 * showing response + resolution targets, elapsed / remaining / percent, and
 * a green/amber/red colour-coded badge per target. Hides itself silently if
 * SLA is disabled for the ticket (no priority, no target set, ticket pre-dates
 * cutoff, SLA disabled globally) — so the section just doesn't appear and
 * doesn't bother the analyst with "SLA disabled for this ticket" noise.
 */
async function loadSlaState(ticketId) {
    const isCurrent = ticketReadGuard(ticketId);
    const container = document.getElementById('slaContainer');
    if (!container) return;
    container.innerHTML = '';
    try {
        const res = await fetch(API_BASE + 'get_ticket_sla.php?ticket_id=' + ticketId);
        const data = await res.json();
        if (!isCurrent()) return;
        if (!data.success || !data.sla) throw new Error('SLA lookup failed');
        window.TicketWorkspace?.setSectionState(ticketId, 'time', 'ready', null, 'sla');
        window.TicketWorkspace?.updateSla(ticketId, data.sla);
        if (!data.sla.enabled) return;
        renderSlaPanel(data.sla);
    } catch (e) {
        if (!isCurrent()) return;
        console.error('SLA load failed:', e);
        window.TicketWorkspace?.updateSla(ticketId, null);
        window.TicketWorkspace?.setSectionState(ticketId, 'time', 'error', null, 'sla');
    }
}

/** Renders the SLA panel in the reading pane - a row with a progress bar for response and for resolution. */
function renderSlaPanel(sla) {
    const container = document.getElementById('slaContainer');
    if (!container) return;
    if (!sla.response && !sla.resolution) return;

    /** Formats minutes as "45m", "2h" or "2h 15m" (negative keeps its sign, null shows a dash). */
    const fmt = (mins) => {
        if (mins === null || mins === undefined) return '—';
        const n = Math.abs(mins);
        const sign = mins < 0 ? '-' : '';
        if (n < 60) return sign + n + 'm';
        const h = Math.floor(n / 60), r = n % 60;
        return sign + (r ? `${h}h ${r}m` : `${h}h`);
    };

    /** Builds one SLA target row - green when achieved or under 80%, amber from 80%, red once breached. */
    const renderRow = (label, target) => {
        if (!target) return '';
        const achieved = target.achieved_at !== null;
        // Colour: green if achieved (clock stopped) or < 80%; amber 80-100%; red > 100%
        let cls = 'sla-ok';
        let badge = 'On track';
        if (achieved) {
            cls = target.breached ? 'sla-breached' : 'sla-achieved';
            badge = target.breached ? 'Breached on response' : 'Achieved';
        } else if (target.breached) {
            cls = 'sla-breached';
            badge = 'Breached';
        } else if (target.percent >= 80) {
            cls = 'sla-warning';
            badge = 'Approaching breach';
        }
        const remainingLabel = achieved
            ? `Achieved in ${fmt(target.achieved_minutes)}`
            : (target.breached
                ? `Over by ${fmt(Math.abs(target.remaining_minutes))}`
                : `${fmt(target.remaining_minutes)} remaining`);
        return `
            <div class="sla-row ${cls}">
                <div class="sla-row-head">
                    <span class="sla-row-label">${escapeHtml(label)}</span>
                    <span class="sla-row-badge">${escapeHtml(badge)}</span>
                </div>
                <div class="sla-bar"><div class="sla-bar-fill" style="width: ${Math.min(100, target.percent)}%;"></div></div>
                <div class="sla-row-meta">
                    Target ${fmt(target.target_minutes)} &middot; Elapsed ${fmt(target.elapsed_minutes)} &middot; ${remainingLabel}
                </div>
            </div>
        `;
    };

    container.innerHTML = `
        <div class="sla-section">
            <div class="sla-section-header">SLA</div>
            ${renderRow('Response', sla.response)}
            ${renderRow('Resolution', sla.resolution)}
        </div>
    `;
}

/* ====================================================================== *
 * Write this up — the Knowledge assistant, from the ticket side
 *
 * The Tickets module owns the MOMENT (an analyst has just solved something and
 * it is fresh in their head); the Knowledge module owns the JUDGEMENT (is there
 * an article here, and is it worth having). Everything below is a thin client
 * for api/knowledge/writeup_stream.php — no prompt, no policy and no opinion
 * about what makes a good article lives on this side.
 *
 * ⚠️ The button deliberately only appears on a CLOSED ticket. Offering it
 * mid-conversation invites a write-up of a problem nobody has finished solving,
 * which is exactly the kind of half-true article that teaches people to stop
 * trusting the knowledge base.
 * ====================================================================== */

/** Is this ticket in a status the admin has marked as closed? */
function ticketIsClosed(email) {
    if (!email || !email.status) return false;
    const s = ticketStatuses.find(x => x.name === email.status);
    return !!(s && s.is_closed);
}

/** The "Write up" toolbar button, only when the Knowledge write-up is turned on and the ticket is closed. */
/**
 * Opens the case report for the open ticket in a new tab (GH #204): the ticket, its
 * conversation and its tasks as one printable record. The choices and the Print button
 * are on that page.
 */
function openCaseReport() {
    if (!currentEmail) return;
    const id = currentEmail.ticket_id || currentEmail.id;
    if (!id) return;
    window.open((window.CASE_REPORT_URL || 'case-report.php') + '?id=' + encodeURIComponent(id), '_blank', 'noopener');
}

function buildWriteUpButton(email) {
    if (!window.KB_WRITEUP_ENABLED || !ticketIsClosed(email)) return '';
    return `
            <button class="action-btn pane-secondary" onclick="openWriteUpModal()" title="Turn this into a knowledge base article">
                <span class="action-btn-icon">📖</span>
                <span>Write up</span>
            </button>`;
}

let wuDraftHtml = '';
let wuTicketId = 0;

/** Opens the "Write this up" dialog for the open ticket (building it on first use) and starts the stream. */
function openWriteUpModal() {
    if (!currentEmail) return;
    wuTicketId = currentEmail.ticket_id || currentEmail.id;
    wuDraftHtml = '';

    let modal = document.getElementById('writeUpModal');
    if (!modal) {
        modal = document.createElement('div');
        modal.id = 'writeUpModal';
        modal.className = 'modal-overlay';
        modal.innerHTML = `
            <div class="modal-content" style="max-width:820px;">
                <div class="modal-header">
                    <h2>Write this up</h2>
                    <button class="modal-close" onclick="closeWriteUpModal()">&times;</button>
                </div>
                <div class="modal-body" id="wuBody" style="max-height:60vh;overflow-y:auto;">
                    <div id="wuStatus" style="font-size:var(--font-size-md, 13px);color:var(--text-muted);margin-bottom:var(--space-3, 12px);">Reading the ticket…</div>
                    <div id="wuContent"></div>
                </div>
                <div class="modal-footer" id="wuFoot"></div>
            </div>`;
        document.body.appendChild(modal);
    }
    document.getElementById('wuStatus').textContent = 'Reading the ticket…';
    document.getElementById('wuContent').innerHTML = '';
    document.getElementById('wuFoot').innerHTML = '';
    modal.style.display = 'flex';

    wuStream({ ticket_id: wuTicketId });
}

/** Hides the "Write this up" dialog. */
function closeWriteUpModal() {
    const m = document.getElementById('writeUpModal');
    if (m) m.style.display = 'none';
}

/** Sends the analyst's answers to the assistant's questions back with the ticket and streams a new attempt. */
function wuRetryWithAnswers() {
    const answers = Array.from(document.querySelectorAll('#wuContent .wu-q')).map(q => {
        const label = q.querySelector('label').textContent;
        const val = q.querySelector('textarea').value.trim();
        return val ? ('Q: ' + label + '\nA: ' + val) : '';
    }).filter(Boolean).join('\n\n');

    if (!answers) { showToast(window.t('tickets.inbox_ui.answer_at_least_one_question_first'), 'error'); return; }

    document.getElementById('wuStatus').textContent = 'Writing it up…';
    document.getElementById('wuContent').innerHTML = '';
    document.getElementById('wuFoot').innerHTML = '';
    wuStream({ ticket_id: wuTicketId, answers });
}

/**
 * Stream the write-up. The server sends the verdict as its own event before any
 * prose, so nothing is rendered until we know whether this is an article or a
 * refusal — otherwise the words "VERDICT: ARTICLE" land in the analyst's draft.
 */
async function wuStream(payload) {
    wuDraftHtml = '';
    /** The write-up dialog's status line. */
    const statusEl = () => document.getElementById('wuStatus');
    /** The write-up dialog's content area. */
    const contentEl = () => document.getElementById('wuContent');
    let verdict = null;
    let buffer = '';

    let res;
    try {
        res = await fetch((window.KB_BASE || '../api/knowledge/') + 'writeup_stream.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        });
    } catch (e) {
        statusEl().textContent = 'Could not reach the assistant.';
        return;
    }

    /**
     * Handles one streamed event (error, verdict, text, done) from writeup_stream.php.
     *
     * Text is sanitised into the preview for an article, or shown as plain text for a refusal.
     */
    const handle = (event, data) => {
        if (event === 'error') { statusEl().textContent = data.message || 'Something went wrong.'; return; }
        if (event === 'verdict') {
            verdict = data.verdict;
            statusEl().textContent = verdict === 'article' ? 'Writing it up…' : 'There is not enough in this ticket yet.';
            contentEl().innerHTML = verdict === 'article'
                ? '<div id="wuPreview" style="border:1px solid var(--border);border-radius:var(--radius-lg, 8px);padding:var(--space-4, 16px) 18px;line-height:1.6;"></div>'
                : '<div id="wuRefusal" style="border-left:3px solid var(--accent);padding:2px 0 2px 14px;margin-bottom:var(--space-4, 16px);line-height:1.55;"></div>';
            return;
        }
        if (event === 'text') {
            buffer += (data.delta || '');
            if (verdict === 'article') {
                wuDraftHtml = buffer;
                const p = document.getElementById('wuPreview');
                // Model output still goes through the one shared sanitiser
                // before it touches innerHTML — same rule as every message body.
                if (p) p.innerHTML = safeHtmlFragment(buffer);
            } else {
                const r = document.getElementById('wuRefusal');
                if (r) r.textContent = buffer;
            }
            return;
        }
        if (event === 'done') wuFinish(data);
    };

    const reader = res.body.getReader();
    const decoder = new TextDecoder();
    let sseBuf = '';
    for (;;) {
        const { done, value } = await reader.read();
        if (done) break;
        sseBuf += decoder.decode(value, { stream: true });
        const chunks = sseBuf.split('\n\n');
        sseBuf = chunks.pop();
        chunks.forEach(chunk => {
            const ev = (chunk.match(/^event: (.+)$/m) || [])[1];
            const dm = (chunk.match(/^data: (.+)$/m) || [])[1];
            if (!ev || !dm) return;
            try { handle(ev, JSON.parse(dm)); } catch (e) { /* partial frame */ }
        });
    }
}

/**
 * Finishes the write-up dialog once the stream is done.
 *
 * An article gets Cancel and Save; a refusal shows its explanation and, when the assistant asked
 * questions, a box for each one and a Retry button.
 */
function wuFinish(data) {
    const statusEl = document.getElementById('wuStatus');
    const contentEl = document.getElementById('wuContent');
    const footEl = document.getElementById('wuFoot');

    if (data.verdict === 'article') {
        statusEl.textContent = 'Draft ready — read it before publishing.';
        contentEl.insertAdjacentHTML('beforeend',
            '<div style="font-size:var(--font-size-sm, 12px);color:var(--text-muted);margin-top:var(--space-3, 12px);">' +
            'Saving puts this in the knowledge base as an unpublished draft. Nobody can read it until you publish it.</div>');
        footEl.innerHTML =
            '<button class="btn btn-secondary" onclick="closeWriteUpModal()">Cancel</button>' +
            '<button class="btn btn-primary" id="wuSaveBtn" onclick="wuSaveDraft()">Save</button>';
        return;
    }

    statusEl.textContent = 'Not enough to write from yet.';
    const refusal = document.getElementById('wuRefusal');
    if (refusal) {
        refusal.textContent = data.explanation || 'This ticket does not say what caused the problem or how it was fixed.';
    }
    if ((data.questions || []).length) {
        contentEl.insertAdjacentHTML('beforeend',
            '<p style="font-size:var(--font-size-md, 13px);color:var(--text-muted);margin:0 0 14px;">Answer what you can and it will try again.</p>' +
            data.questions.map(q =>
                '<div class="wu-q" style="margin-bottom:14px;">' +
                '<label style="display:block;font-size:var(--font-size-md, 13px);margin-bottom:5px;line-height:1.45;">' + escapeHtml(q) + '</label>' +
                '<textarea class="form-textarea" style="width:100%;box-sizing:border-box;min-height:58px;"></textarea></div>').join(''));
        footEl.innerHTML =
            '<button class="btn btn-secondary" onclick="closeWriteUpModal()">Close</button>' +
            '<button class="btn btn-primary" onclick="wuRetryWithAnswers()">Retry</button>';
    } else {
        footEl.innerHTML = '<button class="btn btn-secondary" onclick="closeWriteUpModal()">Close</button>';
    }
}

/**
 * Saves the write-up to Knowledge as an unpublished draft via writeup_save.php.
 *
 * The first <h1> becomes the title (else the ticket subject) and the rest is the body.
 */
async function wuSaveDraft() {
    const btn = document.getElementById('wuSaveBtn');
    if (btn) { btn.disabled = true; btn.textContent = 'Saving…'; }

    // The <h1> the model opened with is the title; everything after it is body.
    const tmp = document.createElement('div');
    tmp.innerHTML = safeHtmlFragment(wuDraftHtml);
    const h1 = tmp.querySelector('h1');
    const title = h1 ? h1.textContent.trim() : (currentEmail ? currentEmail.subject : 'Untitled');
    if (h1) h1.remove();

    try {
        const res = await fetch((window.KB_BASE || '../api/knowledge/') + 'writeup_save.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ title, body_html: tmp.innerHTML, ticket_id: wuTicketId })
        });
        const data = await res.json();
        if (!data.success) {
            if (btn) { btn.disabled = false; btn.textContent = 'Save'; }
            showToast(data.error || window.t('tickets.inbox_ui.could_not_save'), 'error');
            return;
        }
        closeWriteUpModal();
        showToast(window.t('tickets.inbox_ui.saved_as_a_draft_in_knowledge'), 'success');
    } catch (e) {
        if (btn) { btn.disabled = false; btn.textContent = 'Save'; }
        showToast(window.t('tickets.inbox_ui.could_not_save'), 'error');
    }
}

// ==================== Signatures in the composer (#80) ====================
//
// The signature is put INTO THE EDITOR, visibly, when a reply or forward is
// opened — not stapled on at send time. The analyst can read it, change it or
// delete it before sending, which is the whole point: what they see is what the
// customer gets. A signature appended invisibly on send is how somebody ends up
// with two sign-offs, or with the wrong one, and never knows.
//
// The wrapper carries data-signature so the picker can replace it. That attribute
// only survives because it is declared in extended_valid_elements on the editor —
// TinyMCE drops attributes its schema does not know about, silently.

let mySignatureCache = null;

/**
 * Loads the analyst's email signatures, cached unless force is set.
 *
 * @return the signatures, [] when there are none, or null when the request failed
 */
async function loadMySignatures(force) {
    if (mySignatureCache && !force) return mySignatureCache;
    try {
        const base = window.MYACCOUNT_API || '../api/myaccount/';
        const resp = await fetch(base + 'get_signatures.php');
        const data = await resp.json();
        // null, not [], when the request failed: "you have none" and "we could not
        // find out" must not look the same, or a failed load silently composes a
        // reply with no signature and nobody knows why.
        mySignatureCache = data.success ? (data.signatures || []) : null;
    } catch (e) {
        mySignatureCache = null;
    }
    return mySignatureCache;
}

/** Wraps a rendered signature in the data-signature div that lets the picker find and replace it. */
function signatureWrap(sig) {
    return '<div data-signature="' + sig.id + '">' + (sig.rendered || '') + '</div>';
}

/** Drop the analyst's default signature into a freshly opened composer. */
function applyDefaultSignature() {
    loadMySignatures().then(function (sigs) {
        if (!emailEditor || !sigs || !sigs.length) return;
        // The editor may have been closed again while this was in flight.
        const modal = document.getElementById('emailModal');
        if (!modal || !modal.classList.contains('active')) return;
        // Never overwrite something already typed — the analyst may have been
        // quicker than the fetch.
        if (emailEditor.getBody().querySelector('[data-signature]')) return;
        // GH #563: a restored draft is the analyst's own text - if they took the
        // signature out of it, it stays out.
        if (replyDraft.restored) return;
        let def = null;
        for (let i = 0; i < sigs.length; i++) {
            if (Number(sigs[i].is_default) === 1) { def = sigs[i]; break; }
        }
        setSignatureInEditor(def || sigs[0]);
    });
}

/** Put this signature in, replacing whichever one is already there. */
function setSignatureInEditor(sig) {
    if (!emailEditor) return;
    const existing = emailEditor.getBody().querySelector('[data-signature]');
    if (existing && existing.parentNode) existing.parentNode.removeChild(existing);

    // ⚠️ An empty editor returns '' from getContent() — TinyMCE does not hand back
    // the <p><br></p> that is sitting in it. Concatenating onto that would leave the
    // signature as the FIRST thing in the body, and the cursor would land inside it:
    // the analyst starts typing in the middle of their own sign-off. So the blank
    // paragraph to write in is put there explicitly.
    let current = emailEditor.getContent();
    if (current.replace(/<[^>]*>|&nbsp;|\s/g, '') === '') {
        current = '<p><br></p>';
    }
    emailEditor.setContent(current + signatureWrap(sig));

    // Cursor above the signature, the way every mail client does it — otherwise
    // the analyst starts typing underneath their own sign-off.
    try {
        const first = emailEditor.getBody().firstChild;
        if (first) {
            emailEditor.selection.select(first, true);
            emailEditor.selection.collapse(true);
        }
        emailEditor.focus();
    } catch (e) { /* cursor placement is a nicety, never a reason to fail */ }
}

/** Opens or closes the composer's signature menu, re-fetching the signatures each time it opens. */
async function toggleSignatureMenu(event) {
    if (event) event.stopPropagation();
    const menu = document.getElementById('signatureMenu');
    if (!menu) return;
    if (menu.style.display === 'block') { menu.style.display = 'none'; return; }
    closeReplyTemplateMenu();   // one menu open at a time - see toggleReplyTemplateMenu()
    // Re-fetch on open: the analyst may have just added one in another tab.
    await loadMySignatures(true);
    renderSignatureMenu();
    menu.style.display = 'block';
}

/** Closes the composer's signature menu. */
function closeSignatureMenu() {
    const menu = document.getElementById('signatureMenu');
    if (menu) menu.style.display = 'none';
}

document.addEventListener('click', function (e) {
    const menu = document.getElementById('signatureMenu');
    if (menu && menu.style.display === 'block' && !menu.contains(e.target)) {
        closeSignatureMenu();
    }
});

/**
 * Builds the signature menu: one row per signature (default marked), Remove, and a link to manage them.
 *
 * Says so when the signatures failed to load or there are none.
 */
function renderSignatureMenu() {
    const menu = document.getElementById('signatureMenu');
    if (!menu) return;

    const manage = '<div class="reply-tpl-menu-empty"><a href="' + (window.PREFS_URL || '../system/preferences/') + '#details">'
                 + escapeHtml(t('tickets.reply_modal.signature_manage')) + '</a></div>';

    if (mySignatureCache === null) {
        menu.innerHTML = '<div class="reply-tpl-menu-empty">'
                       + escapeHtml(t('tickets.reply_modal.signature_failed')) + '</div>';
        return;
    }
    if (!mySignatureCache.length) {
        menu.innerHTML = '<div class="reply-tpl-menu-empty">'
                       + escapeHtml(t('tickets.reply_modal.signature_none')) + '</div>' + manage;
        return;
    }

    menu.innerHTML = mySignatureCache.map(function (s) {
        const def = Number(s.is_default) === 1
            ? ' <span class="sig-menu-default">' + escapeHtml(t('tickets.reply_modal.signature_default')) + '</span>' : '';
        return '<div class="reply-tpl-menu-row">'
             +   '<button type="button" class="reply-tpl-insert" onclick="pickSignature(' + s.id + ')">'
             +     escapeHtml(s.name) + def
             +   '</button>'
             + '</div>';
    }).join('')
    + '<div class="reply-tpl-menu-row">'
    +   '<button type="button" class="reply-tpl-insert" onclick="pickSignature(0)">'
    +     escapeHtml(t('tickets.reply_modal.signature_remove'))
    +   '</button>'
    + '</div>'
    + manage;
}

/** Puts the chosen signature into the editor, or removes the current one when id is 0. */
function pickSignature(id) {
    closeSignatureMenu();
    if (!emailEditor) return;

    if (Number(id) === 0) {
        const existing = emailEditor.getBody().querySelector('[data-signature]');
        if (existing && existing.parentNode) existing.parentNode.removeChild(existing);
        // getContent() re-reads the body, so the removal is what gets kept.
        emailEditor.setContent(emailEditor.getContent());
        return;
    }
    const sig = (mySignatureCache || []).find(function (s) { return Number(s.id) === Number(id); });
    if (sig) setSignatureInEditor(sig);
}

/* =========================================================================
   THE AI READING AIDS  (discussion #104, ideas 7 and 12)

   Two separate things that happen to share a provider:

     • THE MAINTAINED SUMMARY — a standing few lines at the top of the ticket
       saying where it stands. Stored, versioned, and refreshed when the
       conversation has moved on.
     • READ THIS TICKET FOR ME — a briefing you ask for and read once. Stored
       nowhere.

   ⚠️ Both are OFF unless an administrator turned them on. window.TICKET_AI is
   emitted by the page rather than fetched, so on an install that wants none of
   this the buttons are never even built — there is nothing to click, nothing to
   fail, and nothing to explain.

   🔑 THE SUMMARY NEVER STANDS IN FOR THE TICKET. It carries the time it was
   written, what it read, and — the part that matters — how far the conversation
   has moved since. A summary that quietly describes a ticket as it was four
   messages ago is worse than no summary, because it reads exactly like one that
   is current.
   ========================================================================= */

let _aiSummaryTicketId = 0;
let _aiSummaryState = null;
let _aiSummaryBusy = false;

/** True when an administrator has turned on the AI ticket summary. */
function aiSummaryOn() { return !!(window.TICKET_AI && window.TICKET_AI.summary_enabled); }
/** True when an administrator has turned on "Read this ticket for me". */
function aiReadOn()    { return !!(window.TICKET_AI && window.TICKET_AI.read_enabled); }

/** The slot. Empty markup when the feature is off, so nothing reserves space. */
function buildAiSummarySlot() {
    if (!aiSummaryOn()) return '';
    return '<div class="ai-summary" id="aiSummarySlot" hidden></div>';
}

/** The "Read this ticket for me" toolbar button, or '' when the feature is off. */
function buildReadForMeButton() {
    if (!aiReadOn()) return '';
    return `            <button class="action-btn" onclick="openReadForMe()" title="${escapeHtml(t('tickets.ai.read_for_me_help'))}">
                <span class="action-btn-icon">📖</span>
                <span>${escapeHtml(t('tickets.ai.read_for_me'))}</span>
            </button>
`;
}

/* ── the standing summary ───────────────────────────────────────────────── */

/**
 * Loads the stored AI summary for a ticket from ai_summary.php and renders it.
 *
 * A confidential ticket shows the reason instead, and a reply for a ticket no longer open is dropped.
 * Asks for an automatic refresh when the server says one is due.
 */
async function loadAiSummary(ticketId) {
    const isCurrent = ticketReadGuard(ticketId);
    if (!aiSummaryOn() || !ticketId) return;
    _aiSummaryTicketId = ticketId;
    _aiSummaryState = null;
    try {
        const r = await fetch(`../api/tickets/ai_summary.php?ticket_id=${encodeURIComponent(ticketId)}`);
        const d = await r.json();
        if (!isCurrent()) return;
        // The ticket may have changed underneath a slow request. Landing an old
        // ticket's summary on a new ticket would be a quiet, confident lie.
        // Confidential and not sent to AI (#62): say so where the summary would
        // be, rather than leave the analyst wondering where it went.
        if (d.confidential && _aiSummaryTicketId === ticketId) {
            const slot = document.getElementById('aiSummarySlot');
            if (slot) slot.innerHTML = '<div class="ai-summary-confidential" style="font-size:var(--font-size-sm, 12px);color:var(--text-muted,#666);padding:6px 0;">' + escapeHtml(d.error || '') + '</div>';
            return;
        }
        if (!d.success || d.disabled || _aiSummaryTicketId !== ticketId) return;
        _aiSummaryState = d;
        renderAiSummary();

        /* An automatic refresh, if the administrator asked for one and the
           conversation has moved far enough. The SERVER decides — this only
           asks, and asking twice cannot bill twice. */
        if (d.auto_due && d.configured) refreshAiSummary(true);
    } catch (e) {
        if (!isCurrent()) return;
        // A summary that cannot load leaves the ticket exactly as it was.
    }
}

/**
 * Paints the AI summary slot: not configured, none yet, or the summary with its meta line and actions.
 *
 * Warns when the summary was cut off or when messages have arrived since it was written, and
 * remembers whether the analyst collapsed it.
 */
function renderAiSummary() {
    const slot = document.getElementById('aiSummarySlot');
    if (!slot || !_aiSummaryState) return;
    const st = _aiSummaryState;
    const s = st.summary;

    if (!s && !st.configured) {
        // Turned on but never given a key. Say so where somebody can act on it,
        // rather than showing an empty panel or nothing at all.
        slot.hidden = false;
        slot.innerHTML = `<div class="ai-summary-head">
            <span class="ai-summary-badge">${escapeHtml(t('tickets.ai.badge'))}</span>
            <span class="ai-summary-note">${escapeHtml(t('tickets.ai.not_configured'))}</span>
        </div>`;
        return;
    }

    slot.hidden = false;
    const collapsed = localStorage.getItem('aiSummaryCollapsed') === '1';

    if (!s) {
        slot.innerHTML = `<div class="ai-summary-head">
            <span class="ai-summary-badge">${escapeHtml(t('tickets.ai.badge'))}</span>
            <span class="ai-summary-note">${escapeHtml(t('tickets.ai.none_yet'))}</span>
            <button type="button" class="ai-summary-btn" onclick="refreshAiSummary(false)">${escapeHtml(t('tickets.ai.summarise'))}</button>
        </div>`;
        return;
    }

    /* "Written at, from N messages, and M have arrived since." All three, always.
       The staleness line is the one that stops this becoming the only thing
       anybody reads. */
    const meta = [
        t('tickets.ai.written_at').replace('{time}', formatFullDateTime(s.created_at)),
        t('tickets.ai.read_n').replace('{n}', s.message_count),
        'v' + s.version,
    ].join(' · ');

    /* Two different warnings, and the order matters: "this summary is
       incomplete" is about the words you are looking at, while "the ticket has
       moved on" is about everything below them. */
    const cut = s.truncated
        ? `<div class="ai-summary-stale">${escapeHtml(t('tickets.ai.cut_off'))}</div>`
        : '';
    const behind = st.behind > 0
        ? `<div class="ai-summary-stale">${escapeHtml(
              (st.behind === 1 ? t('tickets.ai.behind_one') : t('tickets.ai.behind_n')).replace('{n}', st.behind))}</div>`
        : '';

    slot.innerHTML = `
        <div class="ai-summary-head">
            <span class="ai-summary-badge">${escapeHtml(t('tickets.ai.badge'))}</span>
            <span class="ai-summary-meta">${escapeHtml(meta)}</span>
            <span class="ai-summary-actions">
                ${s.version > 1 ? `<button type="button" class="ai-summary-link" onclick="showAiSummaryHistory()">${escapeHtml(t('tickets.ai.history'))}</button>` : ''}
                <button type="button" class="ai-summary-btn" onclick="refreshAiSummary(false)">${escapeHtml(t('tickets.ai.refresh'))}</button>
                <button type="button" class="ai-summary-link" onclick="toggleAiSummary()">${escapeHtml(collapsed ? t('tickets.ai.show') : t('tickets.ai.hide'))}</button>
            </span>
        </div>
        ${cut}
        ${behind}
        <div class="ai-summary-body"${collapsed ? ' hidden' : ''}>${escapeHtml(s.text)}</div>`;
}

/** Shows or hides the AI summary text and remembers the choice in localStorage. */
function toggleAiSummary() {
    const body = document.querySelector('#aiSummarySlot .ai-summary-body');
    if (!body) return;
    body.hidden = !body.hidden;
    try { localStorage.setItem('aiSummaryCollapsed', body.hidden ? '1' : '0'); } catch (e) {}
    renderAiSummary();
}

/**
 * Asks ai_summary.php to write a new summary for the open ticket.
 *
 * A manual refresh shows a seconds counter and any error; an automatic one runs behind the summary
 * already on screen and stays quiet if the server refuses. Only one runs at a time.
 * @param auto  true for the automatic refresh, false when the analyst clicked
 */
async function refreshAiSummary(auto) {
    if (_aiSummaryBusy || !_aiSummaryTicketId) return;
    _aiSummaryBusy = true;
    const ticketId = _aiSummaryTicketId;
    const slot = document.getElementById('aiSummarySlot');
    if (slot && !auto) {
        slot.hidden = false;
        slot.innerHTML = `<div class="ai-summary-head">
            <span class="ai-summary-badge">${escapeHtml(t('tickets.ai.badge'))}</span>
            <span class="ai-summary-note" id="aiSummaryWait">${escapeHtml(t('tickets.ai.working'))}</span>
        </div>`;
    }
    /* Same counting wait as "read it for me": a reasoning model can take a
       minute, and a line that never changes reads as a broken feature rather
       than a slow one. An AUTOMATIC refresh gets none of this — it happens
       behind the summary already on screen and must not disturb it. */
    const startedAt = Date.now();
    const waitTick = (slot && !auto) ? setInterval(() => {
        const el = document.getElementById('aiSummaryWait');
        if (el) el.textContent = t('tickets.ai.working_secs').replace('{n}', Math.round((Date.now() - startedAt) / 1000));
    }, 1000) : null;
    try {
        const r = await fetch('../api/tickets/ai_summary.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ ticket_id: ticketId, auto: !!auto }),
        });
        const d = await r.json();
        if (_aiSummaryTicketId !== ticketId) return;
        if (d.success) {
            _aiSummaryState = { ...(_aiSummaryState || {}), summary: d.summary, behind: 0, configured: true };
            renderAiSummary();
        } else if (auto) {
            // A refused automatic refresh is not an error anybody needs to see —
            // it means the server decided it was not due, which is its job.
            renderAiSummary();
        } else {
            const slot2 = document.getElementById('aiSummarySlot');
            if (slot2) slot2.innerHTML = `<div class="ai-summary-head">
                <span class="ai-summary-badge">${escapeHtml(t('tickets.ai.badge'))}</span>
                <span class="ai-summary-note">${escapeHtml(aiErrorText(d.error))}</span>
                <button type="button" class="ai-summary-btn" onclick="refreshAiSummary(false)">${escapeHtml(t('tickets.ai.try_again'))}</button>
            </div>`;
        }
    } catch (e) {
        if (!auto) renderAiSummary();
    } finally {
        if (waitTick) clearInterval(waitTick);
        _aiSummaryBusy = false;
    }
}

/** Every version ever written, because nothing here is ever overwritten. */
async function showAiSummaryHistory() {
    if (!_aiSummaryTicketId) return;
    const r = await fetch(`../api/tickets/ai_summary.php?ticket_id=${encodeURIComponent(_aiSummaryTicketId)}&history=1`);
    const d = await r.json();
    if (!d.success) return;

    const rows = (d.versions || []).map(v => `
        <div class="ai-history-item">
            <div class="ai-history-meta">v${v.version} · ${escapeHtml(formatFullDateTime(v.created_at))}
                ${v.generated_by_name ? '· ' + escapeHtml(v.generated_by_name) : '· ' + escapeHtml(t('tickets.ai.automatic'))}
                · ${escapeHtml(t('tickets.ai.read_n').replace('{n}', v.message_count))}
                ${v.model ? '· ' + escapeHtml(v.model) : ''}</div>
            ${+v.truncated ? `<div class="ai-summary-stale">${escapeHtml(t('tickets.ai.cut_off'))}</div>` : ''}
            <div class="ai-history-body">${escapeHtml(v.summary)}</div>
        </div>`).join('');

    showAiPanel(t('tickets.ai.history_title'), `<div class="ai-history">${rows}</div>`);
}

/* ── read this ticket for me ────────────────────────────────────────────── */

let _aiReadBusy = false;
let _aiReadTicketId = 0;

/* Opening the panel READS what is already stored — from the database, never the
   provider — so a briefing you have seen comes back instantly and free. Only
   "Read again" spends anything, and only when there is nothing stored at all is
   one written without being asked for. */
async function openReadForMe() {
    if (!currentEmail) return;
    const ticketId = currentEmail.ticket_id || currentEmail.id;
    _aiReadTicketId = ticketId;
    showAiPanel(t('tickets.ai.read_for_me'),
        `<div class="ai-read-working">${escapeHtml(t('tickets.ai.loading'))}</div>`);
    try {
        const r = await fetch(`../api/tickets/ai_read.php?ticket_id=${encodeURIComponent(ticketId)}`);
        const d = await r.json();
        if (_aiReadTicketId !== ticketId) return;
        if (!d.success) { aiReadShowError(d.error); return; }
        if (d.briefing) { aiReadRender(d.briefing, (d.versions || []).length); return; }
        // Nothing written yet — this is the one case that goes straight to the model.
        runReadForMe();
    } catch (e) {
        aiReadShowError('provider_unreachable');
    }
}

/* ⚠️ A REASONING MODEL CAN TAKE A MINUTE, and every call here is PAID. The first
   version showed a motionless "Reading the ticket…" for the whole of it, which
   is precisely when somebody clicks again — so a slow answer billed twice and
   the second call overwrote the first. The guard is the part that matters; the
   counter only stops it LOOKING broken. */
async function runReadForMe() {
    if (_aiReadBusy || !_aiReadTicketId) return;
    _aiReadBusy = true;
    const ticketId = _aiReadTicketId;
    const box = document.querySelector('#aiPanelModal .ai-panel-body');
    if (box) box.innerHTML = `<div class="ai-read-working"><span id="aiReadWait">${escapeHtml(t('tickets.ai.working'))}</span></div>`;

    /* Counts up rather than animating: "38s" says it is still going AND roughly
       how long this model takes on this desk, which a spinner does not. Cleared
       in `finally` so it cannot outlive the request. */
    const started = Date.now();
    const tick = setInterval(() => {
        const el = document.getElementById('aiReadWait');
        if (el) el.textContent = t('tickets.ai.working_secs').replace('{n}', Math.round((Date.now() - started) / 1000));
    }, 1000);

    try {
        const r = await fetch('../api/tickets/ai_read.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ ticket_id: ticketId }),
        });
        const d = await r.json();
        if (_aiReadTicketId !== ticketId) return;
        if (!d.success) { aiReadShowError(d.error); return; }
        aiReadRender(d.briefing, d.briefing.version);
    } catch (e) {
        aiReadShowError('provider_unreachable');
    } finally {
        clearInterval(tick);
        _aiReadBusy = false;
    }
}

/* One renderer for a stored briefing and a freshly written one, so a re-read
   cannot come back looking different from what reopening shows. */
function aiReadRender(b, versionCount) {
    const box = document.querySelector('#aiPanelModal .ai-panel-body');
    if (!box) return;
    const meta = [
        t('tickets.ai.written_at').replace('{time}', formatFullDateTime(b.created_at)),
        t('tickets.ai.read_n').replace('{n}', b.message_count),
        'v' + b.version,
    ].join(' · ');
    box.innerHTML = `
        <div class="ai-summary-head" style="padding-left:0;padding-right:0">
            <span class="ai-summary-badge">${escapeHtml(t('tickets.ai.badge'))}</span>
            <span class="ai-summary-meta">${escapeHtml(meta)}</span>
            <span class="ai-summary-actions">
                ${versionCount > 1 ? `<button type="button" class="ai-summary-link" onclick="showAiReadHistory()">${escapeHtml(t('tickets.ai.history'))}</button>` : ''}
                <button type="button" class="ai-summary-btn" onclick="runReadForMe()">${escapeHtml(t('tickets.ai.read_again'))}</button>
            </span>
        </div>
        ${b.truncated ? `<div class="ai-summary-stale">${escapeHtml(t('tickets.ai.cut_off'))}</div>` : ''}
        ${b.behind > 0 ? `<div class="ai-summary-stale">${escapeHtml(
            (b.behind === 1 ? t('tickets.ai.behind_one') : t('tickets.ai.behind_n')).replace('{n}', b.behind))}</div>` : ''}
        <div class="ai-read-body">${escapeHtml(b.text)}</div>
        <div class="ai-read-foot">${escapeHtml(b.model || '')}</div>`;
}

/** Shows an AI error code, in words, in the AI panel body. */
function aiReadShowError(code) {
    const box = document.querySelector('#aiPanelModal .ai-panel-body');
    if (box) box.innerHTML = `<div class="ai-read-working">${escapeHtml(aiErrorText(code))}</div>`;
}

/** Every briefing ever written for this ticket — nothing is overwritten. */
async function showAiReadHistory() {
    if (!_aiReadTicketId) return;
    const r = await fetch(`../api/tickets/ai_read.php?ticket_id=${encodeURIComponent(_aiReadTicketId)}`);
    const d = await r.json();
    if (!d.success) return;
    const rows = (d.versions || []).map(v => `
        <div class="ai-history-item">
            <div class="ai-history-meta">v${v.version} · ${escapeHtml(formatFullDateTime(v.created_at))}
                ${v.generated_by_name ? '· ' + escapeHtml(v.generated_by_name) : ''}
                · ${escapeHtml(t('tickets.ai.read_n').replace('{n}', v.message_count))}
                ${v.model ? '· ' + escapeHtml(v.model) : ''}</div>
            ${+v.truncated ? `<div class="ai-summary-stale">${escapeHtml(t('tickets.ai.cut_off'))}</div>` : ''}
            <div class="ai-history-body">${escapeHtml(v.summary)}</div>
        </div>`).join('');
    showAiPanel(t('tickets.ai.read_history_title'), `<div class="ai-history">${rows}</div>`);
}

/* ── the shared panel ───────────────────────────────────────────────────── */

/** Opens the shared AI panel with a title and body HTML, building it on first use. */
function showAiPanel(title, html) {
    let m = document.getElementById('aiPanelModal');
    if (!m) {
        m = document.createElement('div');
        m.id = 'aiPanelModal';
        m.className = 'ai-panel-overlay';
        m.addEventListener('click', e => { if (e.target === m) closeAiPanel(); });
        document.body.appendChild(m);
    }
    m.innerHTML = `
        <div class="ai-panel" role="dialog" aria-modal="true" aria-label="${escapeHtml(title)}">
            <div class="ai-panel-head">
                <span>${escapeHtml(title)}</span>
                <button type="button" class="ai-panel-close" onclick="closeAiPanel()" aria-label="${escapeHtml(t('common.close'))}">&times;</button>
            </div>
            <div class="ai-panel-body">${html}</div>
        </div>`;
    m.classList.add('active');
}

/** Closes the shared AI panel. */
function closeAiPanel() {
    const m = document.getElementById('aiPanelModal');
    if (m) m.classList.remove('active');
}

/** Every failure this can have, said in words rather than as a code. */
function aiErrorText(code) {
    switch (code) {
        case 'not_configured':       return t('tickets.ai.not_configured');
        case 'provider_unreachable': return t('tickets.ai.unreachable');
        case 'reasoning_overran':   return t('tickets.ai.reasoning_overran');
        case 'nothing_to_summarise':
        case 'nothing_to_read':      return t('tickets.ai.nothing_to_read');
        case 'disabled':
        case 'auto_disabled':        return t('tickets.ai.turned_off');
        default:                     return t('tickets.ai.failed');
    }
}

// ── GH #308: Change requester ─────────────────────────────────────────────────
/**
 * Change the open ticket's requester: search people (get_users.php, which finds linked
 * addresses too), pick one, and - when the old requester looks like a duplicate of them -
 * offer to merge the old person in (their other tickets move, their address becomes one of
 * the new person's). api/tickets/change_requester.php does it and records it in the history.
 */
async function openChangeRequester() {
    if (!currentEmail || !currentEmail.ticket_id) return;
    const ticketId = currentEmail.ticket_id;
    const T = (k, p) => t('tickets.change_requester.' + k, p);
    const wrap = document.createElement('div');
    wrap.className = 'modal active';
    wrap.innerHTML = `<div class="modal-content" style="max-width:520px">
        <div class="modal-header">${escapeHtml(T('title'))}</div>
        <div class="modal-body">
            <input type="search" class="form-input" id="crqSearch" placeholder="${escapeHtml(T('search'))}" autocomplete="off">
            <div id="crqList" style="max-height:220px;overflow:auto;margin-top:var(--space-2, 8px)"></div>
            <div id="crqPicked" style="margin-top:10px" hidden></div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-crq="cancel">${escapeHtml(t('common.cancel'))}</button>
            <button type="button" class="btn btn-primary" data-crq="save" disabled>${escapeHtml(T('save'))}</button>
        </div></div>`;
    document.body.appendChild(wrap);
    const close = () => wrap.remove();
    const list = wrap.querySelector('#crqList'), picked = wrap.querySelector('#crqPicked'), save = wrap.querySelector('[data-crq="save"]');
    let chosen = null, preview = null, timer = null;
    const search = wrap.querySelector('#crqSearch');
    search.focus();
    search.addEventListener('input', () => {
        clearTimeout(timer);
        timer = setTimeout(async () => {
            const q = search.value.trim();
            if (q.length < 2) { list.innerHTML = ''; return; }
            const res = await fetch(API_BASE + 'get_users.php?limit=8&search=' + encodeURIComponent(q)).then(r => r.json()).catch(() => null);
            const users = (res && (res.users || res.data)) || [];
            list.innerHTML = users.length ? users.map(u => `<div class="crq-row" data-id="${u.id}" style="padding:6px var(--space-2, 8px);cursor:pointer;border-bottom:1px solid var(--border-soft)">
                <strong>${escapeHtml(u.display_name || u.email || '')}</strong> <span style="color:var(--text-muted)">${escapeHtml(u.email || '')}</span></div>`).join('')
                : `<div style="color:var(--text-muted);padding:6px">${escapeHtml(T('none'))}</div>`;
        }, 200);
    });
    list.addEventListener('click', async e => {
        const row = e.target.closest('.crq-row');
        if (!row) return;
        chosen = +row.dataset.id;
        list.querySelectorAll('.crq-row').forEach(r => r.style.background = r === row ? 'var(--accent-soft)' : '');
        preview = await fetch(API_BASE + 'change_requester.php?ticket_id=' + ticketId + '&user_id=' + chosen).then(r => r.json()).catch(() => null);
        const m = preview && preview.merge;
        picked.hidden = false;
        if (m && m.can) {
            const others = Math.max(0, (m.tickets || 0) - 1);
            picked.innerHTML = `<label style="display:flex;gap:var(--space-2, 8px);align-items:flex-start"><input type="checkbox" id="crqMerge" checked>
                <span>${escapeHtml(T(others ? 'merge' : 'merge_only', { name: m.from.name, email: m.from.email || '', into: m.to.name, n: others }))}
                <br><span style="color:var(--text-muted);font-size:var(--font-size-sm, 12px)">${escapeHtml(m.delete ? T('merge_delete') : T('merge_keep'))}</span></span></label>`;
        } else if (m && m.reason && m.reason !== 'same') {
            picked.innerHTML = `<div style="color:var(--text-muted);font-size:var(--font-size-sm, 12px)">${escapeHtml(T('no_merge_' + m.reason, { name: m.from.name || '' }))}</div>`;
        } else {
            picked.innerHTML = '';
        }
        save.disabled = !chosen;
    });
    wrap.querySelector('[data-crq="cancel"]').addEventListener('click', close);
    wrap.addEventListener('keydown', e => { if (e.key === 'Escape') close(); });
    save.addEventListener('click', async () => {
        save.disabled = true;
        const merge = !!(wrap.querySelector('#crqMerge') || {}).checked;
        const r = await fetch(API_BASE + 'change_requester.php', { method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ ticket_id: ticketId, user_id: chosen, merge_old: merge }) }).then(x => x.json()).catch(() => null);
        if (!r || !r.success) { showToast((r && r.error) || T('failed'), 'error'); save.disabled = false; return; }
        showToast(r.merged ? T('done_merged', { n: r.merged.moved }) : T('done'), 'success');
        close();
        loadTicketById(ticketId, { refresh: true });
    });
}
