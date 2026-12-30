/**
 * FreeITSM Watchtower — Popup Script
 */

document.addEventListener('DOMContentLoaded', async () => {
    const settings = await chrome.storage.sync.get(['serverUrl', 'apiKey', 'scope', 'hiddenCards']);
    POPUP.serverUrl = (settings.serverUrl || '').replace(/\/+$/, '');
    POPUP.hidden = Array.isArray(settings.hiddenCards) ? settings.hiddenCards : [];

    if (!settings.serverUrl || !settings.apiKey) {
        showNotConfigured();
        return;
    }

    // Load cached data immediately
    const local = await chrome.storage.local.get(['dashboardData', 'lastError', 'lastFetch']);

    if (local.lastError && !local.dashboardData) {
        showError(local.lastError);
        document.getElementById('content').innerHTML = '<div class="not-configured"><p>Unable to connect to your FreeITSM instance.</p></div>';
    } else if (local.dashboardData) {
        renderDashboard(local.dashboardData);
        if (local.lastError) showError(local.lastError);
    }

    if (local.lastFetch) {
        updateTimestamp(local.lastFetch);
    }

    // Bind refresh
    document.getElementById('refreshBtn').addEventListener('click', async () => {
        const btn = document.getElementById('refreshBtn');
        btn.classList.add('spinning');
        await chrome.runtime.sendMessage({ action: 'refresh' });
        const updated = await chrome.storage.local.get(['dashboardData', 'lastError', 'lastFetch']);
        if (updated.dashboardData) {
            renderDashboard(updated.dashboardData);
            hideError();
        }
        if (updated.lastError) showError(updated.lastError);
        if (updated.lastFetch) updateTimestamp(updated.lastFetch);
        btn.classList.remove('spinning');
    });

    // The icon bar (always at the bottom).
    document.getElementById('openDashboard').addEventListener('click', () => openInFreeITSM('watchtower/'));
    document.getElementById('openSettings').addEventListener('click', () => chrome.runtime.openOptionsPage());
    document.getElementById('openHelp').addEventListener('click', () => chrome.tabs.create({ url: HELP_URL }));
    document.getElementById('openAbout').addEventListener('click', toggleAbout);
    document.getElementById('openTalk').addEventListener('click', openTalk);
    document.getElementById('bellBtn').addEventListener('click', toggleBell);

    // Every number, line and card title FreeITSM sent with a link opens it in a new tab.
    document.getElementById('content').addEventListener('click', (e) => {
        const el = e.target.closest('[data-link]');
        if (el) openInFreeITSM(el.dataset.link);
    });
});

/** Replaces the popup content with the welcome message and a Setup button that opens the options page. */
function showNotConfigured() {
    document.getElementById('content').innerHTML = `
        <div class="not-configured">
            <p>Welcome to FreeITSM Watchtower.<br>Configure your server URL and API key to get started.</p>
            <button class="setup-btn" id="setupBtn">Setup</button>
        </div>
    `;
    document.getElementById('setupBtn').addEventListener('click', () => {
        chrome.runtime.openOptionsPage();
    });
}

/** Shows the error banner with a message. */
function showError(msg) {
    document.getElementById('errorBanner').style.display = 'flex';
    document.getElementById('errorText').textContent = msg;
}

// Status names now reach the popup and are written into innerHTML. They are
// free text an admin types on a server this extension is pointed at, so they
// are escaped rather than trusted.
function escapeHtml(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, c =>
        ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

/** Hides the error banner. */
function hideError() {
    document.getElementById('errorBanner').style.display = 'none';
}

/** Shows when the data was last fetched - "Just now", minutes ago, or a clock time in the browser's own locale. */
function updateTimestamp(iso) {
    const d = new Date(iso);
    const now = new Date();
    const diffMs = now - d;
    const diffMin = Math.floor(diffMs / 60000);

    let text;
    if (diffMin < 1) text = 'Just now';
    else if (diffMin < 60) text = diffMin + 'm ago';
    // DELIBERATE CARVE-OUT from the date-format work (GH #105): every other
    // date in FreeITSM now follows the analyst's chosen format, published by
    // Tz::scriptTag() and rendered by assets/js/tz.js. This popup is a browser
    // extension — no PHP, no session, no access to either — so it stays on the
    // browser's own locale. Not an oversight; there is nothing here to read the
    // setting from.
    else text = d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });

    document.getElementById('lastUpdated').textContent = text;
}

const HELP_URL = 'https://github.com/edmozley/freeitsm/wiki/Browser-Extension';

/**
 * Where this copy was installed from, by its extension id - each store gives its own. Used
 * for the "Rate it" line in About: a copy from the Chrome Web Store (Edge users included)
 * goes to Chrome's reviews, one from Edge Add-ons to Edge's. An unpacked copy has an id of
 * its own and gets no line. TRAP: add the Edge Add-ons id once Microsoft publishes it.
 */
const STORES = {
    okhdbabgfimeikcmfcnkhdoncifpinjl: { name: 'the Chrome Web Store', url: 'https://chromewebstore.google.com/detail/okhdbabgfimeikcmfcnkhdoncifpinjl/reviews' },
};
const POPUP = { serverUrl: '', hidden: [], data: null, bellOpen: false };

/**
 * Opens a page of the user's FreeITSM in a new tab. Links come from the server as paths
 * ("tickets/?status_id=3"); anything that is not a plain path is refused, so a link can
 * never take the user to another site.
 */
function openInFreeITSM(path) {
    path = String(path || '');
    if (!POPUP.serverUrl || /^[a-z][a-z0-9+.-]*:|^\/\/|\\/i.test(path)) return;
    chrome.tabs.create({ url: POPUP.serverUrl + '/' + path.replace(/^\/+/, '') });
}

/**
 * Talk: FreeITSM's own Talk page in a small window beside the browser - signed in as usual,
 * with the microphone permission FreeITSM already has. The window outlives the popup, so a
 * conversation (or hands-free) is not cut off when the popup closes. Offered only when
 * FreeITSM says Talk is on for this person (about.talk).
 */
function openTalk() {
    if (!POPUP.serverUrl) return;
    chrome.windows.create({ url: POPUP.serverUrl + '/talk/', type: 'popup', width: 440, height: 720 });
}

/** A time as "5m ago", "3h ago" or a date, in the browser's own locale. Server times are UTC. */
function agoText(utc, labels = {}) {
    const d = new Date(String(utc || '').replace(' ', 'T') + 'Z');
    if (isNaN(d)) return '';
    const min = Math.floor((Date.now() - d) / 60000);
    if (min < 1) return labels.now || 'Just now';
    if (min < 60) return (labels.minutes || '{n}m ago').replace('{n}', min);
    if (min < 24 * 60) return (labels.hours || '{n}h ago').replace('{n}', Math.floor(min / 60));
    return d.toLocaleDateString([], { day: 'numeric', month: 'short' });
}

/** The bell's list - what FreeITSM's own bell shows, newest first. Read-only. */
function renderBell(bell) {
    const items = bell.items || [];
    // Older servers have no labels. Treat translated labels just like item text.
    const labels = bell.labels || {};
    const unread = bell.unread ? (labels.unread || '{n} unread').replace('{n}', bell.unread) : (labels.all_read || 'All read');
    let h = '<div class="bell-list"><div class="bell-head"><strong>' + escapeHtml(labels.title || 'Notifications')
        + '</strong><span>' + escapeHtml(unread) + '</span></div>';
    if (!items.length) h += '<div class="sc-empty">' + escapeHtml(labels.empty || 'Nothing in your bell.') + '</div>';
    items.forEach(n => {
        h += '<div class="bell-item' + (n.unread ? ' unread' : '') + '"' + (n.link ? ' data-link="' + escapeHtml(n.link) + '"' : '') + '>'
            + '<div class="bell-title">' + escapeHtml(n.title) + (n.count > 1 ? ' <span class="bell-meta">(' + escapeHtml(n.count) + ')</span>' : '') + '</div>'
            + (n.body ? '<div class="bell-body">' + escapeHtml(n.body) + '</div>' : '')
            + '<div class="bell-meta">' + escapeHtml([n.ref, agoText(n.when, labels)].filter(Boolean).join(' · ')) + '</div></div>';
    });
    return h + '<div class="bell-note">' + escapeHtml(labels.note || 'Mark them read from the bell in FreeITSM.') + '</div></div>';
}

/** The bell button: swaps the cards for the notifications, and back. */
function toggleBell() {
    if (!POPUP.data || !POPUP.data.bell) return;
    POPUP.bellOpen = !POPUP.bellOpen;
    document.getElementById('bellBtn').classList.toggle('active', POPUP.bellOpen);
    if (POPUP.bellOpen) document.getElementById('content').innerHTML = renderBell(POPUP.data.bell);
    else renderDashboard(POPUP.data);
    document.getElementById('content').scrollTop = 0;
}

/** About: this extension, the FreeITSM it talks to, who it is connected as and what it shows. */
function toggleAbout() {
    const box = document.getElementById('about');
    const btn = document.getElementById('openAbout');
    if (box.style.display !== 'none') { box.style.display = 'none'; btn.classList.remove('active'); return; }
    const d = POPUP.data || {};
    const a = d.about || {};
    const scopes = { mine: 'Mine', team: 'My teams', all: 'Everything' };
    const rows = [
        ['Extension', 'FreeITSM Watchtower ' + chrome.runtime.getManifest().version],
        ['FreeITSM', a.freeitsm_version ? 'Version ' + a.freeitsm_version : 'An older version (before 6.1)'],
        ['Server', POPUP.serverUrl || '-'],
        ['Connected as', a.analyst || '-'],
        ['Connection', d.key_kind === 'personal' ? 'Your own (Connect)' : (d.key_kind === 'legacy' ? 'A shared key from Software settings' : '-')],
        ['Showing', scopes[a.scope || d.scope] || '-'],
        ['Talk', a.talk ? 'On for you' : 'Not switched on for you'],
    ];
    box.innerHTML = '<dl>' + rows.map(r => '<dt>' + escapeHtml(r[0]) + '</dt><dd>' + escapeHtml(r[1]) + '</dd>').join('') + '</dl>'
        + (STORES[chrome.runtime.id] ? '<div class="about-rate">Finding it useful? <a href="#" id="aboutRate">Rate it on ' + escapeHtml(STORES[chrome.runtime.id].name) + '</a></div>' : '')
        + '<div class="about-publisher">Published by FreeITSM Services Ltd &middot; <a href="#" id="aboutSite">freeitsm.co.uk</a></div>';
    const rate = document.getElementById('aboutRate');
    if (rate) rate.addEventListener('click', (e) => { e.preventDefault(); chrome.tabs.create({ url: STORES[chrome.runtime.id].url }); });
    document.getElementById('aboutSite').addEventListener('click', (e) => { e.preventDefault(); chrome.tabs.create({ url: 'https://freeitsm.co.uk/' }); });
    box.style.display = '';
    btn.classList.add('active');
}

/** Cards FreeITSM described itself (6.1+): any module, in its order, already in the user's language. */
function renderServerCards(cards) {
    const shown = cards.filter(c => !POPUP.hidden.includes(c.id));
    if (!shown.length) return '<div class="sc-empty">No cards to show. Choose cards in Settings.</div>';
    const link = l => l ? ' data-link="' + escapeHtml(l) + '"' : '';
    const tone = t => ['red', 'amber', 'green', 'blue', 'neutral', 'muted', 'plain'].includes(t) ? t : 'neutral';
    const colour = c => /^#[0-9a-fA-F]{3,8}$/.test(c || '') ? ' style="color:' + c + '"' : '';
    return '<div class="sc-cards">' + shown.map(c => {
        let h = '<div class="sc-card"><div class="sc-head"' + link(c.link) + '><span class="sc-dot ' + tone(c.dot) + '"></span><span class="sc-title">' + escapeHtml(c.title) + '</span></div>';
        if (c.metrics && c.metrics.length) {
            h += '<div class="sc-metrics">' + c.metrics.map(m => '<div class="sc-metric ' + tone(m.tone) + '"' + link(m.link) + ' title="' + escapeHtml(m.label) + '">'
                + '<span class="sc-value"' + colour(m.colour) + '>' + escapeHtml(m.value) + '</span><span class="sc-label">' + escapeHtml(m.label) + '</span></div>').join('') + '</div>';
        }
        (c.lines || []).forEach(l => {
            let time = '';
            if (l.all_day) time = l.all_day_label || 'All day';
            else if (l.time) { const d = new Date(String(l.time).replace(' ', 'T') + 'Z'); if (!isNaN(d)) time = d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }); }
            h += '<div class="sc-line ' + tone(l.tone) + '"' + link(l.link) + '>' + (time ? '<span class="sc-time">' + escapeHtml(time) + '</span>' : '') + '<span>' + escapeHtml(l.text) + '</span></div>';
        });
        return h + '</div>';
    }).join('') + '</div>';
}

/** Draws every Watchtower card into the popup from the stored dashboard data. */
function renderDashboard(data) {
    POPUP.data = data;
    document.getElementById('openTalk').style.display = data.about && data.about.talk ? '' : 'none';
    // The bell: only for a personal connection on FreeITSM 6.1+ (the server sends it or not).
    const bell = data.bell;
    const bellButton = document.getElementById('bellBtn');
    bellButton.style.display = bell ? '' : 'none';
    bellButton.title = bell?.labels?.title || 'Notifications';
    bellButton.setAttribute('aria-label', bellButton.title);
    const count = document.getElementById('bellCount');
    count.style.display = bell && bell.unread > 0 ? '' : 'none';
    count.textContent = bell && bell.unread > 99 ? '99+' : String(bell ? bell.unread : 0);
    if (POPUP.bellOpen && bell) { document.getElementById('content').innerHTML = renderBell(bell); return; }
    POPUP.bellOpen = false;
    document.getElementById('bellBtn').classList.remove('active');
    // An old shared key from Software -> Settings: FreeITSM says the last day it works.
    const legacyNote = data.legacy_key_until
        ? `<div class="legacy-note">This shared key stops working on ${escapeHtml(data.legacy_key_until)}. Open the settings and click Connect to use your own.</div>`
        : '';
    // FreeITSM 6.1+ describes its own cards; an older one sends the fixed payload below.
    if (Array.isArray(data.ext_cards)) {
        document.getElementById('content').innerHTML = legacyNote + renderServerCards(data.ext_cards);
        return;
    }
    const html = `
        ${legacyNote}
        <div class="cards">
            ${renderMorningChecks(data.morning_checks)}
            ${renderTickets(data.tickets)}
            ${renderChanges(data.changes)}
            ${renderServiceStatus(data.service_status)}
            ${renderCalendar(data.calendar)}
            ${renderContracts(data.contracts)}
            ${renderKnowledge(data.knowledge)}
            ${renderAssets(data.assets)}
            ${renderTasks(data.tasks)}
        </div>
    `;
    document.getElementById('content').innerHTML = html;
}

/** Returns the Checks card - done of total, with not started, needing attention, all completed or remaining. */
function renderMorningChecks(mc) {
    if (!mc) return '';
    const done = mc.completed_today || 0;
    const total = mc.total_checks || 0;
    // Was mc.statuses['Fail'] — a status name FreeITSM has never shipped, and one
    // an admin can rename anyway. The server now supplies a single count of
    // checks needing attention, shared with the dashboard and the badge.
    const fails = mc.attention_count || 0;
    let detail = '';
    if (mc.not_started) {
        detail = '<span class="warn">Not started</span>';
    } else if (fails > 0) {
        detail = `<span class="highlight">${fails} need attention</span>`;
    } else if (done === total && total > 0) {
        // "Completed", not "passed": nothing records which status is a pass.
        detail = '<span class="good">All completed</span>';
    } else {
        detail = `${total - done} remaining`;
    }

    return `
        <div class="card">
            <div class="card-header">
                <svg class="card-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
                    <polyline points="22 4 12 14.01 9 11.01"></polyline>
                </svg>
                <span class="card-title">Checks</span>
            </div>
            <div class="card-metric">${done}/${total}</div>
            <div class="card-detail">${detail}</div>
        </div>
    `;
}

/** Returns the Tickets card - total open, with high priority and unassigned counts, or the biggest open status. */
function renderTickets(tk) {
    if (!tk) return '';
    // Was open + in_progress + on_hold, three hardcoded English status names, so
    // a ticket in any other open status went uncounted. The server now sends the
    // real total across every open status.
    const total = tk.total_open || 0;
    let details = [];
    if (tk.urgent_high > 0) details.push(`<span class="highlight">${tk.urgent_high} high priority</span>`);
    if (tk.unassigned > 0) details.push(`<span class="warn">${tk.unassigned} unassigned</span>`);
    if (details.length === 0) {
        // Name the biggest open status rather than assuming one is called
        // "In Progress" — it may not exist, and it may not be the interesting one.
        const biggest = (tk.by_status || []).slice().sort((a, b) => b.count - a.count)[0];
        details.push(biggest ? `${biggest.count} ${escapeHtml(biggest.name)}` : `${total} open`);
    }

    return `
        <div class="card">
            <div class="card-header">
                <svg class="card-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M14.5 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7.5L14.5 2z"></path>
                    <polyline points="14 2 14 8 20 8"></polyline>
                </svg>
                <span class="card-title">Tickets</span>
            </div>
            <div class="card-metric">${total}</div>
            <div class="card-detail">${details.join(' &middot; ')}</div>
        </div>
    `;
}

/** Returns the Changes card - changes in the next 7 days, with unapproved and in-progress counts. */
function renderChanges(ch) {
    if (!ch) return '';
    let details = [];
    if (ch.unapproved > 0) details.push(`<span class="warn">${ch.unapproved} unapproved</span>`);
    if (ch.in_progress_today > 0) details.push(`${ch.in_progress_today} in progress`);
    if (details.length === 0) details.push('None pending');

    return `
        <div class="card">
            <div class="card-header">
                <svg class="card-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <polyline points="17 1 21 5 17 9"></polyline>
                    <path d="M3 11V9a4 4 0 0 1 4-4h14"></path>
                    <polyline points="7 23 3 19 7 15"></polyline>
                    <path d="M21 13v2a4 4 0 0 1-4 4H3"></path>
                </svg>
                <span class="card-title">Changes</span>
            </div>
            <div class="card-metric">${ch.upcoming_7d || 0}</div>
            <div class="card-detail">upcoming 7d &middot; ${details.join(' &middot; ')}</div>
        </div>
    `;
}

/** Returns the Services card - all operational, or the count of degraded services and active incidents. */
function renderServiceStatus(ss) {
    if (!ss) return '';
    if (ss.all_operational) {
        return `
            <div class="card">
                <div class="card-header">
                    <svg class="card-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M22 12h-4l-3 9L9 3l-3 9H2"></path>
                    </svg>
                    <span class="card-title">Services</span>
                </div>
                <div class="card-metric"><span class="badge-operational">All Operational</span></div>
                <div class="card-detail">No active incidents</div>
            </div>
        `;
    }

    const degradedCount = (ss.degraded_services || []).length;
    return `
        <div class="card">
            <div class="card-header">
                <svg class="card-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M22 12h-4l-3 9L9 3l-3 9H2"></path>
                </svg>
                <span class="card-title">Services</span>
            </div>
            <div class="card-metric"><span class="badge-degraded">${degradedCount} degraded</span></div>
            <div class="card-detail"><span class="highlight">${ss.active_incidents || 0} active incident${ss.active_incidents !== 1 ? 's' : ''}</span></div>
        </div>
    `;
}

/** Returns the Calendar card - events today and this week. */
function renderCalendar(cal) {
    if (!cal) return '';
    return `
        <div class="card">
            <div class="card-header">
                <svg class="card-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect>
                    <line x1="16" y1="2" x2="16" y2="6"></line>
                    <line x1="8" y1="2" x2="8" y2="6"></line>
                    <line x1="3" y1="10" x2="21" y2="10"></line>
                </svg>
                <span class="card-title">Calendar</span>
            </div>
            <div class="card-metric">${cal.today_count || 0}</div>
            <div class="card-detail">today &middot; ${cal.week_count || 0} this week</div>
        </div>
    `;
}

/** Returns the Contracts card - contracts expiring in 90 days, highlighting 30 days and notice periods. */
function renderContracts(ct) {
    if (!ct) return '';
    let detail = '';
    if (ct.expiring_30d > 0) {
        detail = `<span class="highlight">${ct.expiring_30d} in 30 days</span>`;
    } else if (ct.expiring_90d > 0) {
        detail = `<span class="warn">${ct.expiring_90d} in 90 days</span>`;
    } else {
        detail = '<span class="good">None expiring soon</span>';
    }

    const noticeDetail = ct.notice_periods_30d > 0
        ? ` &middot; ${ct.notice_periods_30d} notice period${ct.notice_periods_30d !== 1 ? 's' : ''}`
        : '';

    return `
        <div class="card">
            <div class="card-header">
                <svg class="card-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                    <polyline points="14 2 14 8 20 8"></polyline>
                    <line x1="16" y1="13" x2="8" y2="13"></line>
                    <line x1="16" y1="17" x2="8" y2="17"></line>
                </svg>
                <span class="card-title">Contracts</span>
            </div>
            <div class="card-metric">${ct.expiring_90d || 0}</div>
            <div class="card-detail">${detail}${noticeDetail}</div>
        </div>
    `;
}

/** Returns the Knowledge card - recent articles and any overdue reviews. */
function renderKnowledge(kb) {
    if (!kb) return '';
    let detail = '';
    if (kb.overdue_reviews > 0) {
        detail = `<span class="warn">${kb.overdue_reviews} overdue review${kb.overdue_reviews !== 1 ? 's' : ''}</span>`;
    } else {
        detail = '<span class="good">Reviews up to date</span>';
    }

    return `
        <div class="card">
            <div class="card-header">
                <svg class="card-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"></path>
                    <path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"></path>
                </svg>
                <span class="card-title">Knowledge</span>
            </div>
            <div class="card-metric">${(kb.recent_articles || []).length}</div>
            <div class="card-detail">recent articles &middot; ${detail}</div>
        </div>
    `;
}

/** Returns the Assets card - total assets and how many have not reported in 7 days. */
function renderAssets(as) {
    if (!as) return '';
    let detail = '';
    if (as.not_seen_7d > 0) {
        detail = `<span class="warn">${as.not_seen_7d} not seen 7d</span>`;
    } else {
        detail = '<span class="good">All reporting in</span>';
    }

    return `
        <div class="card">
            <div class="card-header">
                <svg class="card-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <rect x="2" y="3" width="20" height="14" rx="2" ry="2"></rect>
                    <line x1="8" y1="21" x2="16" y2="21"></line>
                    <line x1="12" y1="17" x2="12" y2="21"></line>
                </svg>
                <span class="card-title">Assets</span>
            </div>
            <div class="card-metric">${as.total || 0}</div>
            <div class="card-detail">${detail}</div>
        </div>
    `;
}

/** Returns the Tasks card - open tasks, with overdue or due-today counts. */
function renderTasks(tk) {
    if (!tk) return '';
    let detail = '';
    if (tk.overdue > 0) {
        detail = `<span class="highlight">${tk.overdue} overdue</span>`;
    } else if (tk.due_today > 0) {
        detail = `<span class="warn">${tk.due_today} due today</span>`;
    } else {
        detail = '<span class="good">No overdue tasks</span>';
    }

    // Was todo + in_progress by name, which left tasks in any other open status
    // (Blocked ships as standard) out of the figure entirely.
    const total = tk.total_open || 0;

    return `
        <div class="card">
            <div class="card-header">
                <svg class="card-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M9 11l3 3L22 4"></path>
                    <path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"></path>
                </svg>
                <span class="card-title">Tasks</span>
            </div>
            <div class="card-metric">${total}</div>
            <div class="card-detail">active &middot; ${detail}</div>
        </div>
    `;
}
