/* ============================================================================
   mobile.js  —  Mobile-only inbox master-detail behaviour (Outlook-style pane
   stack). Paired with mobile.css (LAYER 2).

   HARD RULE mirror of the CSS: every behaviour here is gated on
   matchMedia('(max-width: 768px)'), so on desktop it is inert — no pane
   switching, and the injected sub-bar is display:none. Desktop is untouched.

   Loaded AFTER inbox.js so it can wrap the global selectEmail / selectFolder
   handlers that the list rows and folder items already call.
   ========================================================================== */
(function () {
    'use strict';
    // TRAP: the MOBILE POLISH block at the end of this file is its OWN closure - it cannot
    // see mPolishPopup, and calling it by name threw and stopped that block before it built
    // the task bar (War Room, 2026-12-31: Ed saw no bar). Exported HERE, at the top: the
    // returns below (every page but Tickets leaves early) would skip a line further down.
    window.mPolishPopup = mPolishPopup;

    var mq = window.matchMedia('(max-width: 768px)');
    var mc = document.querySelector('.main-container');

    /**
     * The views hamburger (top-right) -> right-side slide-in drawer.
     *
     * Shared, because every module header is the same component: `.header` with
     * a `.header-nav` of sub-views. Assets needs it as much as Tickets does, so
     * it is a function rather than a copy.
     */
    function injectViewsHamburger() {
        var headerEl = document.querySelector('.header');
        if (!headerEl || !document.querySelector('.header-nav')) return;
        if (document.querySelector('.mobile-views-btn')) return;   // idempotent

        var vBtn = document.createElement('button');
        vBtn.type = 'button';
        vBtn.className = 'mobile-views-btn';
        vBtn.setAttribute('aria-label', 'Views');
        vBtn.textContent = '☰';
        headerEl.appendChild(vBtn);

        var vOverlay = document.createElement('div');
        vOverlay.className = 'mobile-views-overlay';
        document.body.appendChild(vOverlay);

        vBtn.addEventListener('click', function () { document.body.classList.toggle('mobile-views-open'); });
        vOverlay.addEventListener('click', function () { document.body.classList.remove('mobile-views-open'); });
    }

    /** Company switcher into the waffle drawer — also shared, also a no-op at N=1. */
    function moveTenantIntoWaffle() {
        if (!mq.matches) return;
        var wafflePanel = document.getElementById('wafflePanel');
        var tenant = document.querySelector('.tenant-switcher');
        if (!wafflePanel || !tenant) return;
        var wHead = wafflePanel.querySelector('.waffle-panel-header');
        if (wHead) wHead.insertAdjacentElement('afterend', tenant);
        else wafflePanel.insertBefore(tenant, wafflePanel.firstChild);
    }

    // ------------------------------------------------------------------
    // The shell every opted-in page gets (#937).
    //
    // Modules via the waffle on the left, the module's own views via an
    // injected hamburger on the right, company switcher tucked into the waffle
    // drawer. That is true of the inbox, of Assets, and of the flat pages
    // (table view / dashboard / settings / servers) alike, so it runs before
    // any page-specific branch rather than inside each one.
    // ------------------------------------------------------------------
    /**
     * The account menu into the waffle drawer on a phone (mobile polish round 2,
     * Ed: "the nav bar is crowded in mobile"). The header held the waffle, the
     * module's name, Talk, the mic, the bell, the avatar and the ☰ - and the
     * module's name lost ("Morni..."). The avatar's menu (Preferences, Change
     * password, MFA, devices, the portal, appearance, Sign out) is used now and
     * then, so it becomes one row at the TOP of the waffle drawer - your initial,
     * name and username - that opens the menu beneath it. Desktop keeps the
     * avatar: the menu is MOVED back to its placeholder when the width leaves
     * phone, and the class that hides the avatar only means anything in
     * mobile.css's phone block.
     */
    var acctMark = null;
    function syncAccountInWaffle() {
        var menu = document.getElementById('userMenu');
        var panel = document.getElementById('wafflePanel');
        if (!menu || !panel) return;
        var phone = mq.matches;
        if (phone && !acctMark) {
            acctMark = document.createComment('mobile-account');
            menu.parentNode.insertBefore(acctMark, menu);
            var head = panel.querySelector('.waffle-panel-header');
            if (head) head.insertAdjacentElement('afterend', menu);
            else panel.insertBefore(menu, panel.firstChild);
            menu.classList.add('m-acct-in-waffle');
            menu.classList.remove('active');
            var mh = menu.querySelector('.user-menu-header');
            var av = document.querySelector('.header .user-avatar');
            if (mh && av && !mh.querySelector('.m-acct-avatar')) {
                var a = document.createElement('span');
                a.className = 'm-acct-avatar';
                a.setAttribute('aria-hidden', 'true');
                a.innerHTML = av.innerHTML;
                mh.insertBefore(a, mh.firstChild);
                mh.setAttribute('role', 'button');
                mh.setAttribute('tabindex', '0');
                mh.setAttribute('aria-expanded', 'false');
                var flip = function () {
                    if (!menu.classList.contains('m-acct-in-waffle')) return;
                    var open = menu.classList.toggle('m-acct-open');
                    mh.setAttribute('aria-expanded', open ? 'true' : 'false');
                    if (open && typeof window.loadMfaBadge === 'function') window.loadMfaBadge();
                };
                mh.addEventListener('click', flip);
                mh.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); flip(); } });
            }
            document.body.classList.add('m-acct-moved');
        } else if (!phone && acctMark) {
            acctMark.parentNode.insertBefore(menu, acctMark);
            acctMark.parentNode.removeChild(acctMark);
            acctMark = null;
            menu.classList.remove('m-acct-in-waffle', 'm-acct-open');
            document.body.classList.remove('m-acct-moved');
        }
    }

    injectViewsHamburger();
    syncAccountInWaffle();
    moveTenantIntoWaffle();
    syncMorningChecksControls();

    /**
     * MORNING CHECKS (#1270): on a phone the date picker, Today, Save to PDF and
     * All / Mine used to move into the ☰ drawer, which holds the module's pages
     * and nothing else. Since mobile polish round 2 they are the shared task bar
     * and Filter sheet - a PAGES entry in the MOBILE POLISH block at the end of
     * this file, like every other module. This stays as a no-op because the shell
     * setup above calls it.
     */
    function syncMorningChecksControls() {}

    /**
     * Shows the views button only at phone width and closes the views drawer when leaving it, then
     * re-syncs the Morning Checks controls - the shared shell for every page.
     */
    function syncShell() {
        var vb = document.querySelector('.mobile-views-btn');
        if (vb) vb.style.display = mq.matches ? '' : 'none';
        if (!mq.matches) document.body.classList.remove('mobile-views-open');
        syncMorningChecksControls();
        syncAccountInWaffle();
    }
    syncShell();
    if (mq.addEventListener) { mq.addEventListener('change', syncShell); }
    else if (mq.addListener) { mq.addListener(syncShell); }

    // ------------------------------------------------------------------
    // ASSETS (#936) — the second module brought along.
    //
    // Two panes, not three, so the stack is list <-> detail with no folder
    // tree and no Folders button. Everything below the branch is inbox-only,
    // hence the early return: running the ticket wiring on this page would
    // wrap functions that don't exist and inject a Folders button that leads
    // nowhere.
    // ------------------------------------------------------------------
    if (document.querySelector('.assets-container')) { initAssetsMobile(); return; }

    // ------------------------------------------------------------------
    // CALENDAR (#998) — the third module.
    //
    // No pane stack at all: a calendar is one surface. The mobile job is to
    // get the sidebar off the screen (into a sheet), and to turn a tapped day
    // into an agenda, because LAYER 16b renders month events as dots with no
    // text. Guarded on #calendarGrid, not just .calendar-container, because
    // the module's other pages (table / settings) share the header but have
    // no grid to drive.
    // ------------------------------------------------------------------
    if (document.getElementById('calendarGrid')) { initCalendarMobile(); return; }

    // ------------------------------------------------------------------
    // KNOWLEDGE (#1000) — the fourth module.
    //
    // No pane stack either, and for a better reason than the calendar's:
    // `.knowledge-main` ALREADY shows one of three views at a time (list /
    // detail / editor), toggled by showView(). Nothing to slide. What that
    // state doesn't do is reach CSS, so the wrap below mirrors it onto
    // body[data-kb-view]. Guarded on .knowledge-container so the module's
    // other pages (review / assistant / settings / help) take the shell only.
    // ------------------------------------------------------------------
    if (document.querySelector('.knowledge-container')) { initKnowledgeMobile(); return; }

    // ------------------------------------------------------------------
    // SERVICE STATUS (#1003 shipped CSS-only; #1004 added this branch).
    //
    // The board needed no JS at first. Two of Ed's follow-ups do need it —
    // splitting Services and Incidents onto their own screens needs a
    // switcher that doesn't exist on desktop, and "tap anywhere on the card"
    // needs a delegated handler. Both are mq-gated, so desktop is untouched.
    // ------------------------------------------------------------------
    if (document.querySelector('.status-layout')) { initStatusMobile(); return; }

    // ------------------------------------------------------------------
    // PROBLEM MANAGEMENT (#1181).
    //
    // The module already swaps panes in place — pmOpenDetail hides #pmListView
    // and shows #pmDetailView — so it is master-detail before we touch it. The
    // only thing missing on a phone is that the sidebar (search, New, the
    // status chips) stays on screen while you are reading a problem, spending
    // ~140px of a 640px screen on controls for the list you just left.
    //
    // Wrapped rather than edited: both are top-level function declarations, so
    // they are properties of the global object and can be replaced from here.
    // A body attribute carries the state and mobile.css does the hiding — no
    // change to problem-management.js, and desktop never sees the attribute
    // because both wrappers check mq.matches before setting it.
    // ------------------------------------------------------------------
    if (document.querySelector('.pm-container')) { initProblemsMobile(); return; }

    // ------------------------------------------------------------------
    // CHANGE MANAGEMENT (#1184).
    //
    // Same need as Problem Management — the sidebar should step aside while
    // you read or edit a change — but a cleaner hook: showView('list' |
    // 'detail' | 'editor') is a single synchronous function, so one wrapper
    // covers every state and there is no promise to wait on.
    //
    // The approvals page has no view switching at all, so it falls through to
    // the shared shell with only CSS. Its own `.approvals-container` is caught
    // by the same test purely so the shell still initialises.
    // ------------------------------------------------------------------
    if (document.querySelector('.changes-container')) { initChangesMobile(); return; }
    if (document.querySelector('.approvals-container')) { return; }

    // Flat pages (Assets' table view, dashboard, settings, servers — #937) have
    // no pane stack: the shell above is the whole of their JS. The servers page
    // is the reason this test isn't just `!mc` — it DOES carry .main-container
    // (as .servers-container) but has no email list, and letting it fall into
    // the inbox wiring below would inject a Folders button onto a flat page.
    if (!mc || !document.querySelector('.email-list-container')) return;

    /** Only the asset and ticket panes inject these controls. Set both names as
     * text and leave the original markup in place on hosts without i18n. */
    function translateSubBar(container) {
        if (typeof window.t !== 'function') return;
        function label(selector, key, prefix) {
            var el = container.querySelector(selector);
            var text = window.t(key);
            if (!el || !text || text === key) return;
            el.setAttribute('aria-label', text);
            if (prefix) el.textContent = prefix + text;
        }
        label('.msb-back', 'common.back', '‹ ');
        label('.msb-folders', 'common.interface_labels.folders', '☰ ');
        label('.msb-ref', container.querySelector('.msb-folders')
            ? 'common.interface_labels.ticket_ref' : 'common.interface_labels.asset');
    }

    /**
     * Wires the Assets page for phones - a list/detail pane stack with a Back sub-bar showing the open
     * asset's name.
     */
    function initAssetsMobile() {
        /** Records the current Assets pane on body[data-mobile-pane] for the CSS to act on. */
        function setPane(p) { document.body.setAttribute('data-mobile-pane', p); }
        /** Returns the current Assets pane, defaulting to the list. */
        function currentPane() { return document.body.getAttribute('data-mobile-pane') || 'list'; }
        /**
         * Switches the Assets pane and, at phone width, pushes a history entry so the device Back button
         * returns to the list.
         */
        function pushPane(p) {
            setPane(p);
            if (mq.matches) history.pushState({ nmPane: p }, '');
        }
        setPane('list');

        window.addEventListener('popstate', function (e) {
            if (!mq.matches) return;
            setPane((e.state && e.state.nmPane) ? e.state.nmPane : 'list');
        });

        // Sub-bar: Back only. The asset's name goes on the right so you can see
        // what you're looking at once the list has slid away.
        var aBar = document.createElement('div');
        aBar.className = 'mobile-subbar';
        aBar.innerHTML =
            '<button type="button" class="msb-back" aria-label="Back">‹ Back</button>' +
            '<span class="msb-ref" aria-label="Asset"></span>';
        translateSubBar(aBar);
        mc.parentNode.insertBefore(aBar, mc);

        aBar.querySelector('.msb-back').addEventListener('click', function () {
            if (currentPane() === 'list') return;
            // Force the pane first so Back works even with nothing to pop.
            setPane('list');
            if (history.state && history.state.nmPane) history.back();
        });

        // Wrap selectAsset — never edit the module's own renderer.
        if (typeof window.selectAsset === 'function') {
            var _selectAsset = window.selectAsset;
            /**
             * Wraps the Assets module's selectAsset so opening an asset on a phone slides to the detail pane and
             * puts the asset's hostname in the sub-bar.
             */
            window.selectAsset = function (assetId) {
                var r = _selectAsset.apply(this, arguments);
                // Only when genuinely navigating list -> detail. selectAsset is
                // also called to re-render in place, and those must not stack
                // history entries.
                if (mq.matches && currentPane() !== 'detail') pushPane('detail');
                /** Copies the open asset's hostname into the Assets sub-bar. */
                var show = function () {
                    var name = document.querySelector('.asset-detail-hostname');
                    var ref  = aBar.querySelector('.msb-ref');
                    if (ref) ref.textContent = name ? name.textContent.trim() : '';
                };
                if (r && typeof r.then === 'function') r.then(show); else show();
                return r;
            };
        }

        /* POLISH (2026-12-31, Ed: "the reassign and remove are taking a huge amount of
           room and should be accessible in a small window from the task bar. Also
           let's move back down to task bar"). An open asset gets ONE bottom bar -
           Back, History, Custody, Label and Assignment - instead of the Back row at
           the top, the strip of emoji buttons over the pane, the two big Re-assign /
           Remove buttons and the list's own bar beneath them all. Each button presses
           the page's own (renderAssetDetail() redraws them), so nothing acts
           differently. Assignment opens the shared small popup (mPolishPopup) with
           whatever #assignButtons holds right now - Re-assign and Remove, or Assign.
           The CSS (mobile.css LAYER 14c) hides the old pieces only while
           body.m-asset-bar-on is set, which is only at phone width on the asset. */
        var dBar = document.createElement('div');
        dBar.setAttribute('role', 'toolbar');
        dBar.className = 'mobile-taskbar m-asset-detail-bar';   // not -shared: nothing else may adopt this bar
        dBar.hidden = true;
        document.body.appendChild(dBar);
        var dIcon = function (inner) {
            return '<svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + inner + '</svg>';
        };
        var dBtn = function (icon, label, onClick) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'mobile-taskbar-btn';
            b.setAttribute('aria-label', label);
            b.innerHTML = dIcon(icon) + '<span class="mobile-taskbar-label"></span>';
            b.querySelector('.mobile-taskbar-label').textContent = label;
            b.addEventListener('click', onClick);
            dBar.appendChild(b);
            return b;
        };
        var dWord = function (key, fallback) {
            var v = typeof window.t === 'function' ? window.t(key) : '';
            return (!v || v === key) ? fallback : v;
        };
        /** Presses the open asset's own button for action number i (History, Custody, Label). */
        var pressAct = function (i) {
            var b = document.querySelectorAll('.asset-detail-actions .btn')[i];
            if (b) b.click();
        };
        dBtn('<polyline points="15 18 9 12 15 6"/>', (aBar.querySelector('.msb-back').textContent || '').replace(/^[\s\u2039<]+/, '').trim() || 'Back', function () { aBar.querySelector('.msb-back').click(); });
        // Ed, 2026-12-31: "Key info, financial, devices etc should be accessible in small
        // window from task bar" - the tab strip is one Sections button, LABELLED with the tab
        // you are on (no new word to translate), its popup the page's own tabs.
        var tabWords = function (t) {
            return Array.prototype.filter.call(t.childNodes, function (n) { return n.nodeType === 3; })
                .map(function (n) { return n.textContent; }).join(' ').trim() || (t.textContent || '').trim();
        };
        var secBtn = dBtn('<polygon points="12 2 2 7 12 12 22 7 12 2"/><polyline points="2 17 12 22 22 17"/><polyline points="2 12 12 17 22 12"/>', '', function () {});
        var secLabel = function () {
            var cur = document.querySelector('#detailTabs .detail-tab.active');
            var w = cur ? tabWords(cur) : '';
            secBtn.querySelector('.mobile-taskbar-label').textContent = w;
            secBtn.setAttribute('aria-label', w);
        };
        mPolishPopup(dBar, secBtn, function () {
            return Array.prototype.map.call(document.querySelectorAll('#detailTabs .detail-tab'), function (t) {
                return { text: (t.textContent || '').replace(/\s+/g, ' ').trim(), current: t.classList.contains('active'),
                         pick: function () { t.click(); secLabel(); } };
            });
        });
        var assignBtn = dBtn('<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><line x1="19" y1="8" x2="19" y2="14"/><line x1="22" y1="11" x2="16" y2="11"/>', dWord('asset-management.detail.assign', 'Assign'), function () {});
        mPolishPopup(dBar, assignBtn, function () {
            return Array.prototype.map.call(document.querySelectorAll('#assignButtons button, #assignButtons a'), function (b) {
                return { text: (b.textContent || '').trim(), current: false, pick: function () { b.click(); } };
            });
        });
        // History, Custody and Print label: past the bar's room, so behind its ... (rule 3).
        var moreBtn = dBtn('<circle cx="5" cy="12" r="1"/><circle cx="12" cy="12" r="1"/><circle cx="19" cy="12" r="1"/>', dWord('common.action_row.more', 'More actions'), function () {});
        mPolishPopup(dBar, moreBtn, function () {
            return Array.prototype.map.call(document.querySelectorAll('.asset-detail-actions .btn'), function (b, i) {
                var w = b.querySelector('.asset-act-label');
                return { text: ((w || b).textContent || '').trim(), current: false, pick: function () { pressAct(i); } };
            });
        });
        var detailBox = document.getElementById('assetDetail');
        if (detailBox && window.MutationObserver) new MutationObserver(secLabel).observe(detailBox, { childList: true, subtree: true, attributes: true, attributeFilter: ['class'] });
        /** The bar shows only on a phone, on an asset (not the list). */
        function syncDetailBar() {
            var on = mq.matches && currentPane() === 'detail';
            dBar.hidden = !on;
            document.body.classList.toggle('m-asset-bar-on', on);
        }
        if (window.MutationObserver) new MutationObserver(syncDetailBar).observe(document.body, { attributes: true, attributeFilter: ['data-mobile-pane'] });

        /**
         * Shows the Assets sub-bar and views button only at phone width, and clears the pane state on desktop
         * so both panes show.
         */
        function syncAssetsBar() {
            var on = mq.matches;
            aBar.style.display = on ? 'flex' : 'none';
            syncDetailBar();
            var vb = document.querySelector('.mobile-views-btn');
            if (vb) vb.style.display = on ? '' : 'none';
            if (!on) {
                document.body.classList.remove('mobile-views-open');
                document.body.removeAttribute('data-mobile-pane');   // desktop shows both panes
            } else if (!document.body.getAttribute('data-mobile-pane')) {
                setPane('list');
            }
        }
        syncAssetsBar();
        if (mq.addEventListener) { mq.addEventListener('change', syncAssetsBar); }
        else if (mq.addListener) { mq.addListener(syncAssetsBar); }
    }

    /* ==================================================================
       CALENDAR (#998)

       Paired with mobile.css LAYER 16. Same wrap-don't-edit contract as the
       other two modules: itsm_calendar.js is never touched. It is a classic
       script, so its top-level `let`/`const` (currentView, events, MONTHS)
       are readable here as bare identifiers, and its `function` declarations
       (openEventModal, getEventsForDate, …) are window properties we can wrap.

       Three pieces:
         1. a sub-bar carrying the two actions the hidden sidebar owned;
         2. an OPTIONS sheet holding the relocated sidebar itself;
         3. an AGENDA sheet — the other half of the dots decision. A month
            cell shows coloured dots and no text, so tapping the day has to
            answer "what are they?". It replaces the desktop behaviour of
            tapping a day (which opens a blank New-event form) — that action
            moves to a button inside the agenda, pre-filled with the day.
       ================================================================== */
    /* ==================================================================
       BAR POPUP (mobile polish round 2, Ed): a small named list that opens
       above a task-bar button - Knowledge's View, the calendars' View and the
       Tickets calendar's Filter. One choice from a short set, so a small
       window rather than a full-screen sheet. getItems() is asked each time
       it opens, so the current choice is always the one marked. Phone-only:
       it lives inside a task bar that only exists at phone width.
       ================================================================== */
    function mPolishPopup(bar, btn, getItems) {
        var panel = document.createElement('div');
        panel.className = 'mobile-more-panel kb-view-panel m-pop-panel';
        panel.setAttribute('role', 'menu');
        panel.hidden = true;
        bar.appendChild(panel);
        btn.setAttribute('aria-haspopup', 'true');
        btn.setAttribute('aria-expanded', 'false');
        function close() { panel.hidden = true; btn.setAttribute('aria-expanded', 'false'); }
        btn.addEventListener('click', function (e) {
            e.stopPropagation();
            var wasOpen = !panel.hidden;
            // One popup open at a time.
            document.querySelectorAll('.m-pop-panel').forEach(function (p) { p.hidden = true; });
            document.querySelectorAll('[aria-haspopup="true"][aria-expanded="true"]').forEach(function (b) { b.setAttribute('aria-expanded', 'false'); });
            if (wasOpen) return;
            panel.innerHTML = '';
            getItems().forEach(function (it) {
                var b = document.createElement('button');
                b.type = 'button';
                b.setAttribute('role', 'menuitemradio');
                b.setAttribute('aria-checked', it.current ? 'true' : 'false');
                b.className = 'kb-view-item' + (it.current ? ' is-current' : '');
                if (it.glyph != null) {
                    var g = document.createElement('span');
                    g.className = 'kb-view-glyph';
                    g.setAttribute('aria-hidden', 'true');
                    g.textContent = it.glyph;
                    b.appendChild(g);
                }
                var s = document.createElement('span');
                s.textContent = it.text;
                b.appendChild(s);
                b.addEventListener('click', function () { close(); it.pick(); });
                panel.appendChild(b);
            });
            panel.hidden = false;
            btn.setAttribute('aria-expanded', 'true');
            // Sit above the button that opened it, kept inside the screen.
            var pw = panel.offsetWidth, bw = bar.clientWidth;
            var x = btn.offsetLeft + btn.offsetWidth / 2 - pw / 2;
            panel.style.left = Math.max(8, Math.min(x, bw - pw - 8)) + 'px';
            panel.style.right = 'auto';
        });
        document.addEventListener('click', function (e) {
            if (!panel.hidden && !e.target.closest('.m-pop-panel')) close();
        });
        return { close: close };
    }
    // TRAP: a function declaration, not a var - initCalendarMobile() and initKnowledgeMobile() are
    // called near the top of this IIFE, BEFORE a var here would be assigned (the View icon read "undefined").
    function mIconView() { return '<svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/></svg>'; }

    function initCalendarMobile() {
        var container = document.querySelector('.calendar-container');
        if (!container) return;

        /* Prefer the module's own translations; fall back only if a key is
           missing (i18n's lookup echoes the key back when it can't resolve). */
        function tr(key, fallback) {
            if (typeof window.t !== 'function') return fallback;
            var v = window.t(key);
            return (!v || v === key) ? fallback : v;
        }

        // ---- the Categories sheet behind a Filter icon on the shared task bar.
        // New event is in the action row above (#185), which stays on screen.
        // Mobile polish round 2 (2026-12-30): this was a "⚙ Categories" row of
        // its own across the top - a row holding one control (Style Guide rule
        // 1) and a filter not behind the Filter icon (rule 4). Same classes as
        // the POLISH layer's bar, so it looks and sits exactly like it. ----
        var optLabel = tr('calendar.sidebar.categories', 'Categories');
        var filterLabel = tr('common.filter', 'Filter');
        // TRAP: a div, never a nav - style.css has nav:not(.app-sidebar):not(.header-nav)
        // { display: flex }, which beats the hidden attribute and showed the bar on the
        // DESKTOP of every page that loads style.css (found by the pixel proof on Morning checks).
        var bar = document.createElement('div');
        bar.setAttribute('role', 'toolbar');
        bar.className = 'mobile-taskbar mobile-taskbar-shared';
        bar.hidden = true;                   // shown by syncCalendarBar() at phone width only
        bar.innerHTML =
            '<button type="button" class="mobile-taskbar-btn msb-calopts">' +
            '<svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"/></svg>' +
            '<span class="mobile-taskbar-label"></span></button>';
        bar.querySelector('.mobile-taskbar-label').textContent = filterLabel;
        bar.querySelector('.msb-calopts').setAttribute('aria-label', filterLabel);
        document.body.appendChild(bar);

        // ---- sheet chrome (LAYER 7's .mobile-sheet, built twice) ----
        /**
         * Builds one of the Calendar's full-screen phone sheets (options or day agenda) with a title and a
         * Close button.
         */
        function buildSheet(cls, title) {
            var s = document.createElement('div');
            s.className = 'mobile-sheet mobile-sheet-' + cls;
            s.style.display = 'none';        // as above — inline, not @media
            s.innerHTML =
                '<div class="ms-head"><span class="ms-title"></span>' +
                '<button type="button" class="ms-close"></button></div>' +
                '<div class="ms-body"></div>';
            s.querySelector('.ms-title').textContent = title;
            s.querySelector('.ms-close').textContent = tr('calendar.subscribe.close', 'Close');
            s.querySelector('.ms-close').addEventListener('click', closeSheet);
            document.body.appendChild(s);
            return s;
        }
        // Opened by Filter, so it says Filter (on Changes it holds Status, not categories).
        var optsSheet = buildSheet('calopts', filterLabel);
        var daySheet  = buildSheet('calday', '');

        /* Opening a sheet pushes a history entry so the DEVICE BACK BUTTON
           closes it, the same move that makes the ticket pane stack feel
           native rather than like a resized website. */
        function openSheet(el) {
            el.style.display = 'flex';
            history.pushState({ calSheet: true }, '');
        }
        /** Hides both Calendar phone sheets without touching history. */
        function hideSheets() {
            optsSheet.style.display = 'none';
            daySheet.style.display = 'none';
        }
        /**
         * Closes the open Calendar sheet, popping its history entry when there is one so the device Back
         * button stays in step.
         */
        function closeSheet() {
            if (history.state && history.state.calSheet) history.back();
            else hideSheets();
        }
        window.addEventListener('popstate', function () { hideSheets(); });

        // ---- 1. options sheet = the real sidebar, moved ----
        /* Relocated rather than rebuilt so `#categoryFilterList` keeps its id
           and renderCategoryFilters() still finds it, and so the subscribe
           block keeps its own wiring. Moved lazily on first open and moved
           BACK when the viewport leaves mobile, so resizing a desktop browser
           through the breakpoint can't strand the sidebar inside a hidden
           sheet (16a hides it in the container). */
        function sidebarIntoSheet() {
            var sb = container.querySelector('.calendar-sidebar');
            if (!sb) return;                                  // already moved
            optsSheet.querySelector('.ms-body').appendChild(sb);
        }
        /**
         * Moves the Calendar sidebar out of the options sheet and back into the page, for when the viewport
         * leaves phone width.
         */
        function sidebarBackToPage() {
            var sb = optsSheet.querySelector('.calendar-sidebar');
            if (sb) container.insertBefore(sb, container.firstChild);
        }
        /* Round 2 (Ed): what the Filter holds depends on the page. The Calendar
           and Change calendars have a sidebar of ticks -> the sheet. The Tickets
           calendar has no sidebar (it ran this code only because it has a
           #calendarGrid, and opened an EMPTY sheet); its filter is Mine /
           Everyone -> a small popup of the page's own buttons, clicked so
           setScope() runs as on desktop. Nothing to filter -> no Filter. */
        var calFilterBtn = bar.querySelector('.msb-calopts');
        var calScopeOnBar = false, calViewOnBar = false;
        var scopeBtns = Array.prototype.slice.call(container.querySelectorAll('.scope-toggle .view-btn[data-scope]'));
        if (container.querySelector('.calendar-sidebar')) {
            calFilterBtn.addEventListener('click', function () {
                sidebarIntoSheet();
                openSheet(optsSheet);
            });
        } else if (scopeBtns.length) {
            var badge = document.createElement('span');
            badge.className = 'mobile-taskbar-badge';
            badge.hidden = true;
            calFilterBtn.appendChild(badge);
            // As Morning checks' All / Mine: "Mine" narrows what is shown, so it
            // counts as one filter on.
            var syncScopeBadge = function () {
                var on = scopeBtns.some(function (b) { return b.dataset.scope === 'mine' && b.classList.contains('active'); });
                badge.textContent = on ? '1' : '';
                badge.hidden = !on;
            };
            mPolishPopup(bar, calFilterBtn, function () {
                return scopeBtns.map(function (b) {
                    return { text: b.textContent.trim(), current: b.classList.contains('active'),
                             pick: function () { b.click(); syncScopeBadge(); } };
                });
            });
            syncScopeBadge();
            calScopeOnBar = true;
        } else {
            calFilterBtn.remove();
        }

        /* View (round 2, Ed - rule 10's amendment): Month / Week / Day is how the
           calendar is shown, so it is a View button with a small named popup,
           not a row of three across the top. The page's buttons stay (hidden on
           a phone) and are clicked, so setView() runs as on desktop. */
        var viewBtns = Array.prototype.slice.call(container.querySelectorAll('.view-toggle:not(.scope-toggle) .view-btn[data-view]'));
        if (viewBtns.length) {
            var vLabel = tr('common.settings_view.view', 'View');
            var calViewBtn = document.createElement('button');
            calViewBtn.type = 'button';
            calViewBtn.className = 'mobile-taskbar-btn msb-calview';
            calViewBtn.setAttribute('aria-label', vLabel);
            calViewBtn.innerHTML = mIconView() + '<span class="mobile-taskbar-label"></span>';
            calViewBtn.querySelector('.mobile-taskbar-label').textContent = vLabel;
            bar.appendChild(calViewBtn);
            mPolishPopup(bar, calViewBtn, function () {
                return viewBtns.map(function (b) {
                    return { text: b.textContent.trim(), current: b.classList.contains('active'),
                             pick: function () { b.click(); } };
                });
            });
            calViewOnBar = true;
        }

        // ---- 3. agenda sheet for a tapped day ----
        var agendaDate = null;

        /**
         * Formats a YYYY-MM-DD date as the Calendar agenda heading (weekday plus day and month) in the
         * interface language, falling back to the raw string.
         */
        function localDateLabel(dateStr) {
            var d = new Date(dateStr + 'T00:00:00');
            if (isNaN(d.getTime())) return dateStr;
            /* Renders through the shared formatters (assets/js/tz.js), so the
               weekday and month names follow the interface language and the
               arrangement follows the analyst's chosen date format - rather
               than the module's hardcoded English DAYS/MONTHS arrays. The
               value is date-only, so it is formatted NAIVELY. */
            try {
                return fmtNaiveWeekday(d, true) + ' ' + fmtNaiveTemplate(d, 'D MONTH');
            } catch (e) {
                return dateStr;
            }
        }

        /**
         * Fills the Calendar day sheet with the tapped day's events, each opening the module's edit modal,
         * plus a New event button pre-filled with that day.
         */
        function renderAgenda() {
            if (!agendaDate) return;
            var body = daySheet.querySelector('.ms-body');
            body.innerHTML = '';
            daySheet.querySelector('.ms-title').textContent = localDateLabel(agendaDate);

            var list = (typeof window.getEventsForDate === 'function')
                ? window.getEventsForDate(agendaDate) : [];

            list.forEach(function (ev) {
                var row = document.createElement('button');
                row.type = 'button';
                row.className = 'mc-ag-item';

                var dot = document.createElement('span');
                dot.className = 'mc-ag-dot';
                dot.style.backgroundColor = ev.category_color || '#ef6c00';
                row.appendChild(dot);

                var main = document.createElement('div');
                main.className = 'mc-ag-main';
                /* textContent throughout — no escapeHtml/innerHTML round trip. */
                var title = document.createElement('div');
                title.className = 'mc-ag-title';
                title.textContent = ev.title || '';
                main.appendChild(title);

                if (typeof window.formatEventTime === 'function') {
                    var time = document.createElement('div');
                    time.className = 'mc-ag-time';
                    // The module's own formatter, so the agenda reads exactly
                    // like the rest of the calendar (one formatter, not two).
                    time.textContent = window.formatEventTime(ev);
                    main.appendChild(time);
                }
                if (ev.location) {
                    var loc = document.createElement('div');
                    loc.className = 'mc-ag-loc';
                    loc.textContent = ev.location;
                    main.appendChild(loc);
                }
                if (ev.category_name) {
                    var cat = document.createElement('div');
                    cat.className = 'mc-ag-cat';
                    cat.textContent = ev.category_name;
                    main.appendChild(cat);
                }
                row.appendChild(main);

                // Tapping a row opens the module's edit modal ON TOP of the
                // sheet (.modal is z-index 2000 vs the sheet's 1500), so
                // closing it drops you back into the agenda you came from.
                row.addEventListener('click', function () {
                    if (typeof _openEventModal === 'function') _openEventModal(ev.id);
                });
                body.appendChild(row);
            });

            /* No "no events" line: it would be a new string, and an EN-only
               key falls back silently in the other 23 locales. On an empty day
               the date heading plus this button say it well enough. */
            var add = document.createElement('button');
            add.type = 'button';
            add.className = 'mc-ag-new';
            add.textContent = '+ ' + newLabel;
            add.addEventListener('click', function () {
                if (typeof _openEventModal === 'function') _openEventModal(null, agendaDate);
            });
            body.appendChild(add);
        }

        /** Opens the Calendar agenda sheet for the given date. */
        function openDaySheet(dateStr) {
            agendaDate = dateStr;
            renderAgenda();
            openSheet(daySheet);
        }

        // ---- wrap the module's globals (never edit itsm_calendar.js) ----
        var _openEventModal = window.openEventModal;
        if (typeof _openEventModal === 'function') {
            /**
             * Wraps the Calendar's openEventModal so tapping a day in the month grid on a phone opens that day's
             * agenda instead of a blank New event form.
             */
            window.openEventModal = function (eventId, dateStr, hour) {
                /* Only the month grid's day-cell click is redirected: it is the
                   one call that means "I tapped a day", and on mobile that has
                   to answer the dots rather than open a blank form. Every other
                   caller passes an id (edit), an hour (a week/day time slot) or
                   nothing at all (New event) and goes straight through. */
                if (mq.matches && !eventId && dateStr &&
                    (hour === null || hour === undefined) &&
                    typeof currentView !== 'undefined' && currentView === 'month') {
                    openDaySheet(dateStr);
                    return;
                }
                return _openEventModal.apply(this, arguments);
            };
        }

        /* Week and day views are 24 rows of 60px and open at the top, so a
           phone lands on 12 AM — three screens above anything that happens in
           a working day. On a desktop pane you at least see through to ~10 AM;
           at 360px you see 12 AM to 6 AM and nothing else. Scroll to 7 AM after
           a render. Mobile only: the desktop start position is untouched. */
        function scrollToWorkingHours() {
            if (!mq.matches) return;
            var body = document.querySelector('.week-body, .day-body');
            if (body && body.scrollTop === 0) body.scrollTop = 7 * 60;
        }

        // Saving, deleting or filtering re-renders the calendar and reloads
        // `events`; if the agenda is open behind the modal it would still be
        // showing the old list, so refresh it off the same promise.
        if (typeof window.renderCalendar === 'function') {
            var _renderCalendar = window.renderCalendar;
            /**
             * Wraps the Calendar's renderCalendar so an open agenda sheet is refreshed after a re-render and
             * week/day views scroll to working hours on a phone.
             */
            window.renderCalendar = function () {
                var r = _renderCalendar.apply(this, arguments);
                /**
                 * Runs once the Calendar has re-rendered - refreshes the agenda sheet if it is open and scrolls to 7
                 * AM.
                 */
                var after = function () {
                    if (mq.matches && daySheet.style.display === 'flex') renderAgenda();
                    scrollToWorkingHours();
                };
                if (r && typeof r.then === 'function') r.then(after); else after();
                return r;
            };
        }

        /**
         * Shows the Calendar sub-bar only at phone width, and on desktop closes the sheets and puts the
         * sidebar back.
         */
        function syncCalendarBar() {
            var on = mq.matches;
            bar.hidden = !on;
            document.body.classList.toggle('has-polish-taskbar', on);
            // Which header toggles now live on the bar (mobile.css hides them).
            document.body.classList.toggle('m-cal-scope-on-bar', on && calScopeOnBar);
            document.body.classList.toggle('m-cal-view-on-bar', on && calViewOnBar);
            var vb = document.querySelector('.mobile-views-btn');
            if (vb) vb.style.display = on ? '' : 'none';
            if (!on) {
                bar.querySelectorAll('.m-pop-panel').forEach(function (p) { p.hidden = true; });
                document.body.classList.remove('mobile-views-open');
                hideSheets();
                sidebarBackToPage();
            }
        }
        syncCalendarBar();
        if (mq.addEventListener) { mq.addEventListener('change', syncCalendarBar); }
        else if (mq.addListener) { mq.addListener(syncCalendarBar); }
    }

    /* ==================================================================
       SERVICE STATUS (#1004)

       Two behaviours, both additive:
         1. a Services / Incidents switcher, because a board plus a feed on
            one scroll is a lot of thumb;
         2. the whole incident card opens the incident, not just its title.
       ================================================================== */
    function initChangesMobile() {
        /* Local, like every other module branch has: the sibling `tr`s are
           nested inside THEIR functions and are not in scope here. A missing
           one is a runtime ReferenceError that no parse check would catch. */
        function tr(key, fallback) {
            if (typeof window.t !== 'function') return fallback;
            var v = window.t(key);
            return (!v || v === key) ? fallback : v;
        }

        /** Records the Change Management view on body[data-cm-pane] at phone width, and clears it on desktop. */
        function setPane(name) {
            if (!mq.matches) { document.body.removeAttribute('data-cm-pane'); return; }
            document.body.setAttribute('data-cm-pane', name);
        }

        // Wrap, don't edit. showView is a top-level declaration, so it is a
        // property of the global object; the original does the real work and
        // this only records which pane won.
        var showView = window.showView;
        if (typeof showView === 'function') {
            /** Wraps Change Management's showView so the phone pane state follows the list, detail or editor view. */
            window.showView = function (view) {
                var out = showView.apply(this, arguments);
                setPane(view === 'detail' || view === 'editor' ? view : 'list');
                return out;
            };
        }

        /* =================================================================
           Rich text on a phone: CARDS, and ONE editor at a time  (#1189)
           =================================================================
           #1187 put the whole tabbed widget full screen. That fixed the
           typing but left six TinyMCE instances living in the form, and Ed
           came back with "the tinymce editor is still causing a bit of havoc
           with the screen layout" — which it was: six iframes, each with its
           own toolbar, sizing themselves independently inside a 312px column.

           So on a phone the widget becomes a list of read-only CARDS — field
           name, a plain-text excerpt, Edit — and TinyMCE is initialised for
           ONE field only, on demand, straight into the full-screen panel.
           Nothing rich-text renders in the form itself.

           🔴 THE TRAP, and the reason this needs care rather than a display
           rule. `saveChange()` reads all six through `getEditorContent(id)`,
           which returns '' when `tinymce.get(id)` finds nothing — and
           `editorsReady` is set but NEVER READ, so nothing guards it. Simply
           not initialising the editors would make Save silently blank all six
           fields. The textarea therefore becomes the source of truth on
           mobile, and the two accessors are wrapped to use it.

           Everything here is wrap-don't-edit: initEditors, destroyEditors,
           setEditorContent and getEditorContent are all top-level
           declarations, so they are properties of the global object.
           `editorIds` is a top-level `const` and is NOT — the field list is
           read from the DOM instead. */
        function wireRichTextCards() {
            if (!mq.matches) return;
            var widget = document.getElementById('cmRichTextWidget');
            if (!widget || widget.dataset.cmCards) return;
            widget.dataset.cmCards = '1';

            /* All three keys already exist — the detail view says exactly
               these words about exactly these fields, so a phone borrows them
               rather than adding three more strings to 24 locales. */
            var editLabel = tr('change-management.detail.edit', 'Edit');
            var emptyLabel = tr('change-management.detail.not_provided', 'Not provided');
            var closeLabel = tr('common.close', 'Close');

            /** Returns the rich-text panels in the Change Management form widget as an array. */
            function panels() {
                return [].slice.call(widget.querySelectorAll('.rich-text-panel'));
            }
            /** Returns the Change Management rich-text tab for a field key. */
            function tabFor(key) {
                return widget.querySelector('.rich-text-tab[data-field-key="' + key + '"]');
            }
            /** Returns the textarea behind a Change Management rich-text field key. */
            function areaFor(key) {
                var p = widget.querySelector('.rich-text-panel[data-field-key="' + key + '"]');
                return p && p.querySelector('textarea');
            }
            /** Returns the live TinyMCE editor for an id, or null when none is initialised. */
            function liveEditor(id) {
                return (id && window.tinymce && window.tinymce.get(id)) || null;
            }

            /* The card shows an EXCERPT, never the stored markup. Assigning it
               through textContent means no author-written HTML is ever parsed
               into this page, so the card needs no sanitiser — see the
               safe-html rule. The browser does the entity decoding and tag
               stripping for us.
               TRAP: parse with DOMParser, never innerHTML on an element of this
               page: even detached, it loads <img src> and fires onerror. A
               DOMParser document is inert. */
            function excerpt(html) {
                var doc = new DOMParser().parseFromString(html || '', 'text/html');
                var text = ((doc.body && doc.body.textContent) || '').replace(/\s+/g, ' ').trim();
                return text.length > 140 ? text.slice(0, 140) + '…' : text;
            }

            /* ---- the full-screen panel (kept from #1187, now single-field) -- */
            var barTitle = document.createElement('span');
            barTitle.className = 'cm-fs-title';
            var closeBtn = document.createElement('button');
            closeBtn.type = 'button';
            closeBtn.className = 'ms-close';
            closeBtn.textContent = closeLabel;
            var bar = document.createElement('div');
            bar.className = 'cm-fs-bar';
            bar.appendChild(barTitle);
            bar.appendChild(closeBtn);

            var list = document.createElement('div');
            list.className = 'cm-rt-cards';

            /* Both go INSIDE the widget. `refreshFormLayout()` re-parents it
               with `host.appendChild(richTextWidget)` so it follows the anchor
               section, and hides it outright when no section anchors it —
               anything left outside would be stranded in the old section, or
               left offering an editor for a widget that is `display: none`. */
            widget.insertBefore(bar, widget.firstChild);
            widget.insertBefore(list, bar.nextSibling);

            var openKey = null;

            /**
             * Rebuilds the phone cards for the Change Management rich-text fields - name, plain-text excerpt and
             * Edit - skipping fields whose tab is hidden.
             */
            function renderCards() {
                list.innerHTML = '';
                panels().forEach(function (panel) {
                    var key = panel.dataset.fieldKey;
                    var tab = tabFor(key);
                    /* Respect the module's own per-field visibility. A field
                       switched off in Form fields settings hides its TAB, and
                       that is the only place the flag is expressed. */
                    if (!tab || tab.style.display === 'none') return;
                    var area = areaFor(key);
                    if (!area) return;

                    var card = document.createElement('button');
                    card.type = 'button';                 // never submits the form
                    card.className = 'cm-rt-card';
                    card.dataset.fieldKey = key;

                    var head = document.createElement('span');
                    head.className = 'cm-rt-card-head';
                    var name = document.createElement('span');
                    name.className = 'cm-rt-card-name';
                    name.textContent = tab.textContent.trim();
                    var act = document.createElement('span');
                    act.className = 'cm-rt-card-edit';
                    act.textContent = editLabel;
                    head.appendChild(name);
                    head.appendChild(act);

                    var body = document.createElement('span');
                    var text = excerpt(currentValue(key));
                    body.className = 'cm-rt-card-body' + (text ? '' : ' cm-rt-card-empty');
                    body.textContent = text || emptyLabel;

                    card.appendChild(head);
                    card.appendChild(body);
                    /* The WHOLE card opens the field, not just the Edit word —
                       the same call made for the incident cards in LAYER 23. */
                    card.addEventListener('click', function () { openField(key); });
                    list.appendChild(card);
                });
            }

            /**
             * Returns a Change Management rich-text field's current HTML, from the live editor when one is open,
             * otherwise from its textarea.
             */
            function currentValue(key) {
                var area = areaFor(key);
                if (!area) return '';
                var ed = liveEditor(area.id);
                return ed ? ed.getContent() : area.value;
            }

            /**
             * Opens one Change Management rich-text field full screen on a phone and creates a TinyMCE editor for
             * that field only.
             */
            function openField(key) {
                var area = areaFor(key);
                if (!area) return;
                openKey = key;

                panels().forEach(function (p) { p.classList.toggle('active', p.dataset.fieldKey === key); });
                var tab = tabFor(key);
                barTitle.textContent = tab ? tab.textContent.trim() : '';

                document.body.classList.add('cm-editor-full');
                history.pushState({ cmFull: true }, '');

                /* One editor, created here and destroyed on the way out. The
                   init mirrors change-management.js's own so the phone gets
                   the same toolbar and the same dark-mode skin. */
                if (!liveEditor(area.id) && window.tinymce) {
                    var dark = (document.documentElement.getAttribute('data-theme-mode') || 'light') === 'dark';
                    window.tinymce.init({
                        // Plugins and skins load without the page's ?v=, so a browser could pair a new
                        // editor with old cached plugins after an update. TinyMCE's own version stamps them.
                        cache_suffix: '?v=' + window.tinymce.majorVersion + '.' + window.tinymce.minorVersion,
                        selector: '#' + area.id,
                        license_key: 'gpl',
                        menubar: false,
                        statusbar: false,
                        skin: dark ? 'oxide-dark' : 'oxide',
                        content_css: dark ? 'dark' : 'default',
                        plugins: ['advlist', 'autolink', 'lists', 'link', 'wordcount'],
                        toolbar: 'undo redo | bold italic underline | bullist numlist | link | removeformat',
                        content_style: 'body { font-family: "Segoe UI", Tahoma, Geneva, Verdana, sans-serif; font-size: 16px; }',
                        /**
                         * TinyMCE setup hook - loads the textarea's value into the editor once it is ready and fires a resize
                         * so it lays out.
                         */
                        setup: function (editor) {
                            editor.on('init', function () {
                                editor.setContent(area.value || '');
                                window.dispatchEvent(new Event('resize'));
                            });
                        }
                    });
                }
            }

            /**
             * Leaves the full-screen Change Management field, writing the editor's content back to the textarea
             * before removing the editor, then redraws the cards.
             */
            function closeField() {
                document.body.classList.remove('cm-editor-full');
                if (openKey) {
                    var area = areaFor(openKey);
                    var ed = area && liveEditor(area.id);
                    /* Write back BEFORE removing — `editor.remove()` is what
                       would otherwise be the last chance to read it. */
                    if (ed && area) { area.value = ed.getContent(); ed.remove(); }
                    openKey = null;
                }
                renderCards();
            }

            closeBtn.addEventListener('click', function () {
                if (history.state && history.state.cmFull) history.back();
                else closeField();
            });
            window.addEventListener('popstate', function () {
                if (document.body.classList.contains('cm-editor-full')) closeField();
            });

            /* ---- the four wrapped accessors ---------------------------------
               With no editors in the form, the textarea IS the field. */
            var _init = window.initEditors, _destroy = window.destroyEditors;
            var _set = window.setEditorContent, _get = window.getEditorContent;

            if (typeof _init === 'function') {
                /**
                 * Wraps Change Management's initEditors so a phone creates no editors and instead clears every field's
                 * textarea and redraws the cards.
                 */
                window.initEditors = function (callback) {
                    if (!mq.matches) return _init.apply(this, arguments);
                    /* 🔴 The create path clears through `tinymce.get(id)`
                       directly rather than through setEditorContent, so with
                       no editors it would clear NOTHING and a new change would
                       open pre-filled with the last one's text. Clearing here
                       covers both callers. */
                    panels().forEach(function (p) {
                        var a = p.querySelector('textarea');
                        if (a) { var e = liveEditor(a.id); if (e) e.remove(); a.value = ''; }
                    });
                    if (callback) callback();
                    renderCards();
                    return undefined;
                };
            }
            if (typeof _destroy === 'function') {
                /**
                 * Wraps Change Management's destroyEditors so a phone first closes any full-screen field before the
                 * original runs.
                 */
                window.destroyEditors = function () {
                    if (!mq.matches) return _destroy.apply(this, arguments);
                    if (document.body.classList.contains('cm-editor-full')) closeField();
                    return _destroy.apply(this, arguments);   // safe: it no-ops when nothing is live
                };
            }
            if (typeof _set === 'function') {
                /**
                 * Wraps Change Management's setEditorContent so a phone with no live editor writes into the textarea
                 * and redraws the cards.
                 */
                window.setEditorContent = function (id, content) {
                    if (!mq.matches || liveEditor(id)) return _set.apply(this, arguments);
                    var a = document.getElementById(id);
                    if (a) a.value = content || '';
                    renderCards();
                };
            }
            if (typeof _get === 'function') {
                /**
                 * Wraps Change Management's getEditorContent so it reads a live editor first, then the textarea on a
                 * phone - keeping Save from blanking fields.
                 */
                window.getEditorContent = function (id) {
                    var ed = liveEditor(id);
                    if (ed) return ed.getContent();          // mid-edit: the editor is ahead of the textarea
                    if (!mq.matches) return _get.apply(this, arguments);
                    var a = document.getElementById(id);
                    return a ? a.value : '';
                };
            }

            /* refreshFormLayout() decides which fields are visible and runs on
               every editor open, so the cards are rebuilt behind it. */
            var _refresh = window.refreshFormLayout;
            if (typeof _refresh === 'function') {
                /**
                 * Wraps Change Management's refreshFormLayout so the phone cards are rebuilt after field visibility
                 * changes.
                 */
                window.refreshFormLayout = function () {
                    var out = _refresh.apply(this, arguments);
                    if (mq.matches) renderCards();
                    return out;
                };
            }

            renderCards();
        }

        setPane('list');
        wireRichTextCards();
        /**
         * Clears the Change Management pane state and full-screen editor class when the viewport leaves phone
         * width.
         */
        var sync = function () {
            if (!mq.matches) {
                document.body.removeAttribute('data-cm-pane');
                document.body.classList.remove('cm-editor-full');   // never strand it on desktop
            }
        };
        if (mq.addEventListener) { mq.addEventListener('change', sync); }
        else if (mq.addListener) { mq.addListener(sync); }
    }

    /** Wires Problem Management for phones so the sidebar steps aside while a problem is open. */
    function initProblemsMobile() {
        /** Records the Problem Management view on body[data-pm-pane] at phone width, and clears it on desktop. */
        function setPane(name) {
            if (!mq.matches) { document.body.removeAttribute('data-pm-pane'); return; }
            document.body.setAttribute('data-pm-pane', name);
        }

        // Wrap, don't edit. Keep the original and call it, so every behaviour
        // the module already has — history, scroll reset, caching — is intact.
        var openDetail = window.pmOpenDetail;
        if (typeof openDetail === 'function') {
            /**
             * Wraps pmOpenDetail so the phone switches to the detail pane only once the problem has actually
             * loaded.
             */
            window.pmOpenDetail = function () {
                var out = openDetail.apply(this, arguments);
                // pmOpenDetail is async and bails on a failed fetch, so the pane
                // is only marked once it has actually resolved. Marking it up
                // front would strand the sidebar hidden behind an error toast.
                Promise.resolve(out).then(function () {
                    var dv = document.getElementById('pmDetailView');
                    if (dv && dv.style.display !== 'none') setPane('detail');
                    if (typeof window.__mPmDecorate === 'function') window.__mPmDecorate();   // another problem opened from one already open
                }).catch(function () { /* module already toasts */ });
                return out;
            };
        }

        var backToList = window.pmBackToList;
        if (typeof backToList === 'function') {
            /** Wraps pmBackToList so the phone returns to the list pane. */
            window.pmBackToList = function () {
                setPane('list');
                return backToList.apply(this, arguments);
            };
        }

        /* POLISH (2026-12-31, Ed: "when you view a problem can you put back, edit, link
           etc as buttons in the task bar"). An open problem gets ONE bottom bar of the
           shared kind, as an open asset or article has - Back, Edit, Link (Link incident,
           Link change in the small popup) and More actions (Draft root cause, Delete) -
           instead of the Back link in the heading, the two rows of boxed buttons and the
           list's Search / Filter bar beneath. Every item presses the page's own button
           (pmRenderDetail redraws them on each open, so they are found at the press),
           so nothing acts differently; mobile.css (LAYER 22, 22p) hides the old pieces
           only while body.m-pm-bar-on is set - a phone, a problem open. */
        /** A button's words without the arrow or emoji in front ("← Back", "🤖 Draft root cause"). */
        var pmBare = function (s) { return String(s || '').replace(/^[\s\u2190\u2039<\-]+/, '').replace(/^\p{Extended_Pictographic}\uFE0F?\s*/u, '').trim(); };
        var pmWord = function (key, fallback) {
            return pmBare(typeof window.pmT === 'function' ? window.pmT(key, fallback) : fallback) || fallback;
        };
        var commonWord = function (key, fallback) {
            var v = typeof window.tf === 'function' ? window.tf(key, fallback) : fallback;
            return (!v || v === key) ? fallback : v;
        };
        /** The open problem's own button whose onclick starts with fn, or null. */
        var pmOwn = function (fn) { return document.querySelector('#pmDetailView button[onclick^="' + fn + '"]'); };
        var pdBar = document.createElement('div');
        pdBar.setAttribute('role', 'toolbar');
        pdBar.className = 'mobile-taskbar m-pm-detail-bar';   // not -shared: nothing else may adopt it
        pdBar.hidden = true;
        document.body.appendChild(pdBar);
        var pdBtn = function (icon, label, onClick) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'mobile-taskbar-btn';
            b.setAttribute('aria-label', label);
            b.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + icon + '</svg><span class="mobile-taskbar-label"></span>';
            b.querySelector('.mobile-taskbar-label').textContent = label;
            b.addEventListener('click', onClick);
            pdBar.appendChild(b);
            return b;
        };
        /** Popup items for the page's own buttons that exist now (Link change is absent with Changes off). */
        var pdItems = function (fns) {
            return fns.map(pmOwn).filter(Boolean).map(function (b) {
                return { text: pmBare(b.textContent), current: false, pick: function () { b.click(); } };
            });
        };
        pdBtn('<polyline points="15 18 9 12 15 6"/>', pmWord('detail.back', 'Back'), function () {
            if (typeof window.pmBackToList === 'function') window.pmBackToList();
        });
        pdBtn('<path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4z"/>', pmWord('detail.edit', 'Edit'), function () {
            var b = pmOwn('pmEditCurrent'); if (b) b.click();
        });
        var pdLink = pdBtn('<path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/>', commonWord('common.ci_link.link', 'Link'), function () {});
        mPolishPopup(pdBar, pdLink, function () { return pdItems(['pmLinkIncident', 'pmLinkChange']); });
        var pdMore = pdBtn('<circle cx="5" cy="12" r="1"/><circle cx="12" cy="12" r="1"/><circle cx="19" cy="12" r="1"/>', commonWord('common.action_row.more', 'More actions'), function () {});
        // Ed, 2026-12-31: "Move the add notes button to the more actions thing in the task
        // bar and make the notes field full screen" - Add a note first, then the page's own.
        mPolishPopup(pdBar, pdMore, function () {
            var items = document.querySelector('#pmDetailView .pm-note-add') ? [{ text: pmWord('detail.note_ph', 'Add a note').replace(/[\u2026.]+$/, ''), current: false, pick: pmNoteOpen }] : [];
            return items.concat(pdItems(['pmAiRootCause', 'pmDelete']));
        });
        /** The note box as a full-screen sheet: Notes on top, the box filling the screen, Cancel and Add below. */
        function pmNoteOpen() {
            document.body.classList.add('m-pm-note-open');
            pmDecorate();
            var ta = document.getElementById('pmNoteInput');
            if (ta) ta.focus();
        }
        function pmNoteClose() { document.body.classList.remove('m-pm-note-open'); }
        /** The bar shows only on a phone with a problem open. */
        function syncPmBar() {
            var on = mq.matches && document.body.getAttribute('data-pm-pane') === 'detail';
            pdBar.hidden = !on;
            document.body.classList.toggle('m-pm-bar-on', on);
            pmDecorate();
        }
        /* Ed, 2026-12-31: "move the problem code up to replace where it says 10 problems
           and move the 'new' pill into the details panel". The number is mirrored into
           the action row title ("Problems - PRB-00228") in place of the count, which
           mobile.css hides while the bar is on; the status (and Known error) pills are
           copied into the Details panel as a Status field and hidden in the heading.
           Both are shown with an inline display, so a desktop width never sees them;
           the page redraws the panel on every open, so the field is added each time. */
        var pmNumSpan = null;
        function pmDecorate() {
            var on = mq.matches && document.body.getAttribute('data-pm-pane') === 'detail';
            var title = document.querySelector('body > .action-row .action-row-title');
            if (title && !pmNumSpan) {
                pmNumSpan = document.createElement('span');
                pmNumSpan.className = 'action-row-count m-pm-num';
                pmNumSpan.style.display = 'none';
                title.appendChild(document.createTextNode(' '));
                title.appendChild(pmNumSpan);
            }
            var num = document.querySelector('#pmDetailView .pm-detail-head .pm-num');
            if (pmNumSpan) {
                pmNumSpan.textContent = num ? (num.textContent || '').trim() : '';
                pmNumSpan.style.display = on && pmNumSpan.textContent ? '' : 'none';
            }
            var head = document.querySelector('#pmDetailView .pm-detail-head');
            var grid = document.querySelector('#pmDetailView .pm-section .pm-grid2');
            if (on && head && grid && !grid.querySelector('.m-pm-status')) {
                var pills = head.querySelectorAll('.pm-badge, .pm-ke');
                if (pills.length) {
                    var f = document.createElement('div');
                    f.className = 'm-pm-status';
                    f.innerHTML = '<div class="pm-field-label"></div><div class="pm-field-val"></div>';
                    f.firstChild.textContent = pmWord('list.status', 'Status');
                    Array.prototype.forEach.call(pills, function (p) { f.lastChild.appendChild(p.cloneNode(true)); });
                    grid.appendChild(f);
                }
            }
            var st = grid && grid.querySelector('.m-pm-status');
            if (st) st.style.display = on ? '' : 'none';
            // The note sheet's own pieces (a heading, Cancel beside Add), added to each new
            // render of the box. A redraw - after Add, or another problem - closes it.
            var box = document.querySelector('#pmDetailView .pm-note-add');
            if (!box || box.getAttribute('data-m-sheet') !== '1') pmNoteClose();
            if (on && box && box.getAttribute('data-m-sheet') !== '1') {
                box.setAttribute('data-m-sheet', '1');
                var h = document.createElement('div');
                h.className = 'm-pm-note-head';
                h.textContent = pmWord('detail.notes', 'Notes');
                box.insertBefore(h, box.firstChild);
                var acts = document.createElement('div');
                acts.className = 'm-pm-note-actions';
                var cancel = document.createElement('button');
                cancel.type = 'button';
                cancel.className = 'pm-btn';
                cancel.textContent = commonWord('common.cancel', 'Cancel');
                cancel.addEventListener('click', pmNoteClose);
                acts.appendChild(cancel);
                var add = box.querySelector('button[onclick^="pmAddNote"]');
                if (add) acts.appendChild(add);
                box.appendChild(acts);
            }
            if (box) Array.prototype.forEach.call(box.querySelectorAll('.m-pm-note-head, .m-pm-note-actions > button:first-child'), function (el) { el.style.display = on ? '' : 'none'; });
            if (!on) pmNoteClose();
        }
        window.__mPmDecorate = pmDecorate;
        if (window.MutationObserver) new MutationObserver(syncPmBar).observe(document.body, { attributes: true, attributeFilter: ['data-pm-pane'] });

        setPane('list');
        // Rotating to a desktop width must not leave the sidebar hidden.
        var sync = function () { if (!mq.matches) document.body.removeAttribute('data-pm-pane'); syncPmBar(); };
        if (mq.addEventListener) { mq.addEventListener('change', sync); }
        else if (mq.addListener) { mq.addListener(sync); }
    }

    /**
     * Wires the Service Status board for phones - a Services/Incidents switcher and whole-card taps that
     * open an incident.
     */
    function initStatusMobile() {
        var layout = document.querySelector('.status-layout');
        if (!layout) return;

        /**
         * Translates a key for the Service Status phone switcher, falling back to the given English when the
         * key is missing.
         */
        function tr(key, fallback) {
            if (typeof window.t !== 'function') return fallback;
            var v = window.t(key);
            return (!v || v === key) ? fallback : v;
        }

        /* The services heading and grid are siblings with nothing wrapping
           them, so they are MARKED rather than restructured — CSS can then
           hide them as a unit. Marking beats `:first-of-type` here: a heading
           added above would silently re-point a positional selector, whereas
           a class says which nodes are meant. */
        var grid = layout.querySelector('.service-grid');
        var firstTitle = layout.querySelector('.section-title');
        if (grid) grid.classList.add('ss-services-part');
        if (firstTitle) firstTitle.classList.add('ss-services-part');

        /* Mobile polish round 2 (Ed: "run skill on status module"): Services /
           Incidents switch between two lists, so they ARE the task bar (Style
           Guide rule 3) - the shared one's classes, a div never a nav (Code
           traps) - instead of a segmented control across the top. Their two
           headings only repeated the lit button and go on a phone; the services
           count moves beside the title (rule 13). */
        var switcher = document.createElement('div');
        switcher.setAttribute('role', 'toolbar');
        switcher.className = 'mobile-taskbar mobile-taskbar-shared';
        switcher.hidden = true;
        var SSI = {
            services: '<path d="M22 12h-4l-3 9L9 3l-3 9H2"/>',
            incidents: '<path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/>'
        };
        [['services', tr('service-status.board.services', 'Services')], ['incidents', tr('service-status.board.incidents', 'Incidents')]].forEach(function (d) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'mobile-taskbar-btn';
            b.setAttribute('data-ss', d[0]);
            b.setAttribute('aria-label', d[1]);
            b.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + SSI[d[0]] + '</svg><span class="mobile-taskbar-label"></span>';
            b.querySelector('.mobile-taskbar-label').textContent = d[1];
            switcher.appendChild(b);
        });
        var btns = switcher.querySelectorAll('button');
        document.body.appendChild(switcher);

        // The services count beside the title, mirrored (the page keeps writing #serviceCount).
        var ssCount = document.getElementById('serviceCount');
        var arTitle = document.querySelector('body > .action-row .action-row-title');
        var ssSpan = null;
        if (ssCount && arTitle && !arTitle.querySelector('.action-row-count')) {
            ssSpan = document.createElement('span');
            ssSpan.className = 'action-row-count m-title-count';
            arTitle.appendChild(document.createTextNode(' '));
            arTitle.appendChild(ssSpan);
            var ssMirror = function () {
                ssSpan.textContent = document.body.getAttribute('data-ss-tab') === 'incidents' ? '' : (ssCount.textContent || '').trim();
            };
            if (window.MutationObserver) new MutationObserver(ssMirror).observe(ssCount, { childList: true, characterData: true, subtree: true });
        }

        /**
         * Shows the Services or Incidents half of the Service Status board on a phone and marks the matching
         * switcher button.
         */
        function setTab(name) {
            document.body.setAttribute('data-ss-tab', name);
            if (ssSpan) ssMirror();
            btns.forEach(function (b) {
                var on = b.dataset.ss === name;
                b.classList.toggle('is-on', on);
                b.setAttribute('aria-pressed', on ? 'true' : 'false');
            });
            layout.scrollTop = 0;
        }
        btns.forEach(function (b) {
            b.addEventListener('click', function () { setTab(b.dataset.ss); });
        });

        /* Tap anywhere on an incident card. Delegated, because the rows are
           re-rendered on every poll. It CLICKS THE TITLE rather than calling
           editIncident(id) directly: the id lives only in that element's
           inline handler, so going through it means there is still exactly
           one place that knows how to open an incident. */
        document.addEventListener('click', function (e) {
            if (!mq.matches) return;
            var row = e.target.closest && e.target.closest('#incidentList tr');
            if (!row) return;
            // The title has its own handler — let it do its job, don't double-fire.
            if (e.target.closest('.incident-title')) return;
            var title = row.querySelector('.incident-title');
            if (title) title.click();
        });

        /**
         * Shows the Service Status switcher only at phone width, defaulting to Services, and clears the tab on
         * desktop so both halves show.
         */
        function syncStatusBar() {
            var on = mq.matches;
            switcher.hidden = !on;
            document.body.classList.toggle('has-polish-taskbar', on);
            var vb = document.querySelector('.mobile-views-btn');
            if (vb) vb.style.display = on ? '' : 'none';
            if (on) {
                if (!document.body.getAttribute('data-ss-tab')) setTab('services');
            } else {
                document.body.classList.remove('mobile-views-open');
                // Desktop shows both halves — never leave one hidden.
                document.body.removeAttribute('data-ss-tab');
            }
        }
        syncStatusBar();
        if (mq.addEventListener) { mq.addEventListener('change', syncStatusBar); }
        else if (mq.addListener) { mq.addListener(syncStatusBar); }
    }

    /* ==================================================================
       KNOWLEDGE (#1000)

       Paired with mobile.css LAYER 17. knowledge.js is not edited here — the
       one change it needed (16px inside the TinyMCE iframe, which CSS cannot
       reach) is a `@media (pointer: coarse)` block in its `content_style`,
       the same single justified edit inbox.js took in #766.

       Three pieces:
         1. the search box, MOVED into the sub-bar — on a phone the primary
            action in a knowledge base is finding one article, so it must not
            be behind a button. The tag filters and the two buttons go into a
            sheet; search does not.
         2. showView() mirrored onto body[data-kb-view] so CSS can react.
         3. the editor pop-out neutralised — a localStorage desktop mode, the
            exact shape of the #762 tickets bug.
       ================================================================== */
    function initKnowledgeMobile() {
        var container = document.querySelector('.knowledge-container');
        if (!container) return;

        /**
         * Translates a key for the Knowledge phone controls, falling back to the given English when the key is
         * missing.
         */
        function tr(key, fallback) {
            if (typeof window.t !== 'function') return fallback;
            var v = window.t(key);
            return (!v || v === key) ? fallback : v;
        }
        var tagsLabel = tr('knowledge.editor.field_tags', 'Tags');

        // ---- sub-bar: the real search input + the sheet button ----
        var bar = document.createElement('div');
        bar.className = 'mobile-subbar';
        bar.style.display = 'none';          // @media CSS can't hide injected chrome
        bar.innerHTML = '<button type="button" class="msb-kbopts">☰ <span></span></button>';
        bar.querySelector('.msb-kbopts span').textContent = tagsLabel;
        bar.querySelector('.msb-kbopts').setAttribute('aria-label', tagsLabel);
        container.parentNode.insertBefore(bar, container);

        // ---- sheet chrome (LAYER 7's .mobile-sheet) ----
        var sheet = document.createElement('div');
        sheet.className = 'mobile-sheet mobile-sheet-kbopts';
        sheet.style.display = 'none';
        sheet.innerHTML =
            '<div class="ms-head"><span class="ms-title"></span>' +
            '<button type="button" class="ms-close"></button></div>' +
            '<div class="ms-body"></div>';
        sheet.querySelector('.ms-title').textContent = tagsLabel;
        sheet.querySelector('.ms-close').textContent = tr('knowledge.modal.close', tr('common.close', 'Close'));
        sheet.querySelector('.ms-close').addEventListener('click', closeSheet);
        document.body.appendChild(sheet);

        /** Opens the Knowledge tags sheet and pushes a history entry so the device Back button closes it. */
        function openSheet() {
            sheet.style.display = 'flex';
            history.pushState({ kbSheet: true }, '');
        }
        /** Hides the Knowledge tags sheet without touching history. */
        function hideSheet() { sheet.style.display = 'none'; }
        /** Closes the Knowledge tags sheet, popping its history entry when there is one. */
        function closeSheet() {
            if (history.state && history.state.kbSheet) history.back();
            else hideSheet();
        }
        window.addEventListener('popstate', function () { hideSheet(); });

        /* The search box is MOVED, not copied — `#articleSearch` keeps its id
           and its inline `onkeyup="debounceSearch(event)"`, so the module's own
           search keeps working with no rewiring. Its now-empty section in the
           sidebar is marked rather than found by position. */
        function sidebarIntoPlace() {
            var sb = container.querySelector('.knowledge-sidebar');
            if (!sb) return;                                  // already moved
            var box = sb.querySelector('.search-box');
            if (box) {
                var sec = box.closest('.sidebar-section');
                if (sec) sec.classList.add('kb-dup');          // heading with nothing under it
                bar.insertBefore(box, bar.firstChild);
            }
            sheet.querySelector('.ms-body').appendChild(sb);
        }
        /** Puts the Knowledge sidebar and its search box back where they were on desktop. */
        function sidebarBackToPage() {
            var sb = sheet.querySelector('.knowledge-sidebar');
            if (!sb) return;
            var box = bar.querySelector('.search-box');
            var sec = sb.querySelector('.sidebar-section.kb-dup');
            if (box && sec) { sec.classList.remove('kb-dup'); sec.appendChild(box); }
            container.insertBefore(sb, container.firstChild);
        }

        bar.querySelector('.msb-kbopts').addEventListener('click', function () {
            sidebarIntoPlace();
            openSheet();
        });

        /* ---- mobile polish round 2: the tags sheet behind a Filter icon on the
           shared task bar (Style Guide rules 3, 4, 9) - the search box keeps the
           sub-bar to itself, at full width, and "☰ Tags" leaves it (mobile.css
           hides .msb-kbopts on a phone). The count is how many tags are chosen.
           A div, never a nav (style.css gives nav a display - Code traps). Only
           on the list: an article and the editor have bars of their own. ---- */
        var kbTb = document.createElement('div');
        kbTb.setAttribute('role', 'toolbar');
        kbTb.className = 'mobile-taskbar mobile-taskbar-shared kb-taskbar';
        kbTb.hidden = true;
        var kbFl = tr('common.filter', 'Filter');
        kbTb.innerHTML = '<button type="button" class="mobile-taskbar-btn">'
            + '<svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"/></svg>'
            + '<span class="mobile-taskbar-label"></span><span class="mobile-taskbar-badge" hidden></span></button>';
        kbTb.querySelector('.mobile-taskbar-label').textContent = kbFl;
        kbTb.querySelector('button').setAttribute('aria-label', kbFl);
        kbTb.querySelector('button').addEventListener('click', function () {
            // The sheet is opened by Filter, so it says Filter (it holds the
            // folders as well as the tags).
            var st = sheet.querySelector('.ms-title');
            if (st) st.textContent = kbFl;
            sidebarIntoPlace(); openSheet();
        });
        /* View (Ed, round 2): List / Cards / Tree / Details were four bare icons on
           the heading line; on a phone they are one "View" button on the bar - its
           icon is the current view's - opening a small list with each view's NAME
           (the buttons' own translated tooltips). The page's buttons stay where they
           are, hidden on a phone, and are clicked, so setLayout() runs as on desktop. */
        var kbViewBtns = Array.prototype.slice.call(document.querySelectorAll('.kb-layout-toggle .kb-layout-btn'));
        if (kbViewBtns.length) {
            var vLabel = tr('common.settings_view.view', 'View');
            var vb = document.createElement('button');
            vb.type = 'button';
            vb.className = 'mobile-taskbar-btn kb-view-btn';
            vb.setAttribute('aria-label', vLabel);
            // A layout icon, not the current view's glyph: List's is a ☰, which
            // would read as the module's menu.
            vb.innerHTML = mIconView() + '<span class="mobile-taskbar-label"></span>';
            vb.querySelector('.mobile-taskbar-label').textContent = vLabel;
            kbTb.appendChild(vb);
            // The shared bar popup (as the calendars' View): each view's glyph and NAME.
            mPolishPopup(kbTb, vb, function () {
                return kbViewBtns.map(function (b) {
                    return { glyph: b.textContent.trim(), text: b.getAttribute('title') || '',
                             current: b.classList.contains('active'), pick: function () { b.click(); } };
                });
            });
        }
        document.body.appendChild(kbTb);
        function kbTagCount() {
            var n = document.querySelectorAll('.tag-filter.active').length;
            var b = kbTb.querySelector('.mobile-taskbar-badge');
            b.textContent = n ? String(n) : '';
            b.hidden = !n;
        }
        document.addEventListener('click', function () { setTimeout(kbTagCount, 0); }, true);
        // Picking a tag filters the list behind the sheet; close it so you can
        // see what you just did.
        sheet.addEventListener('click', function (e) {
            if (e.target.closest('.tag-filter, .btn-full')) closeSheet();
        });

        /* ---- "Back to list" -> "Back" ----
           Four buttons share one row on a phone, and the long label is what
           stops them fitting. `common.back` was added for this and harvested
           from each locale's existing translation of the same word, so no
           locale falls back to English. The desktop label is restored when
           the viewport leaves mobile — the element is shared, not duplicated. */
        var backLink = document.querySelector('.article-detail-header > .btn');
        var backLong = backLink ? backLink.textContent.trim() : '';
        var backShort = tr('common.back', backLong);
        /**
         * Shortens the Knowledge article Back to list button to Back on a phone and restores the long label on
         * desktop.
         */
        function syncBackLabel() {
            if (!backLink) return;
            backLink.textContent = mq.matches ? backShort : backLong;
        }

        /* ---- the collapsible meta block (Gmail-style) ----
           The whole meta row is the control: a bigger target than a chevron,
           and its accessible name is the visible "Modified: …" text, so the
           toggle needs no label string in 24 languages. The reading pane is
           rebuilt on every article open, so this re-runs after each render
           and is idempotent. */
        function wireMetaToggle() {
            if (!mq.matches) return;
            var head = document.querySelector('.article-content-header');
            var meta = head && head.querySelector('.article-content-meta');
            if (!meta || meta.dataset.kbToggle) return;      // idempotent
            meta.dataset.kbToggle = '1';
            meta.setAttribute('role', 'button');
            meta.setAttribute('tabindex', '0');
            meta.setAttribute('aria-expanded', 'false');
            /** Expands or collapses the Knowledge article meta block on a phone. */
            function toggle() {
                var open = head.classList.toggle('kb-meta-open');
                meta.setAttribute('aria-expanded', open ? 'true' : 'false');
            }
            meta.addEventListener('click', toggle);
            meta.addEventListener('keydown', function (e) {
                if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); toggle(); }
            });
        }

        if (typeof window.renderArticleDetail === 'function') {
            var _renderArticleDetail = window.renderArticleDetail;
            /**
             * Wraps Knowledge's renderArticleDetail so the collapsible meta block is wired after each article
             * renders.
             */
            window.renderArticleDetail = function () {
                var r = _renderArticleDetail.apply(this, arguments);
                wireMetaToggle();
                return r;
            };
        }
        wireMetaToggle();          // an article opened straight from a ?article= URL

        /* ---- full-screen text editing ----
           An "expand" control above the editor, and a Close bar inside it.
           Both labels reuse existing translated keys, so no new strings:
           `knowledge.editor.popout_title` already reads "Toggle full-screen
           view" in all 24 locales (it labels the desktop pop-out button,
           which is hidden on mobile), and the sheets' Close does the rest.
           Built after the editor exists, and idempotently — the editor view
           is not re-rendered, but syncKnowledgeBar can run again on resize. */
        function wireFullScreenEditor() {
            if (!mq.matches) return;
            var content = document.querySelector('.editor-content');
            if (!content || content.dataset.kbFs) return;
            content.dataset.kbFs = '1';

            var label = tr('knowledge.editor.popout_title', 'Full screen');
            var closeLabel = tr('knowledge.modal.close', tr('common.close', 'Close'));

            var openBtn = document.createElement('button');
            openBtn.type = 'button';
            openBtn.className = 'kb-fs-open';
            openBtn.textContent = '⤢  ' + label;

            /* The bar shows the ARTICLE's title rather than repeating the
               button's label — once you are in full screen, "Toggle
               full-screen view" tells you nothing you don't know, whereas
               what you are editing is genuinely useful. Read live from the
               Title field, so it is right for a new article too, and it
               needs no string of its own. */
            var barTitle = document.createElement('span');
            barTitle.className = 'kb-fs-title';
            var closeBtn = document.createElement('button');
            closeBtn.type = 'button';
            closeBtn.className = 'ms-close';
            closeBtn.textContent = closeLabel;
            var bar = document.createElement('div');
            bar.className = 'kb-fs-bar';
            bar.appendChild(barTitle);
            bar.appendChild(closeBtn);

            content.insertBefore(bar, content.firstChild);
            content.insertBefore(openBtn, bar);

            /**
             * Turns the Knowledge editor's full-screen mode on or off, showing the article's title in its bar and
             * nudging TinyMCE to re-measure.
             */
            function setFull(on) {
                if (on) {
                    var titleField = document.getElementById('articleTitle');
                    var t = titleField && titleField.value.trim();
                    barTitle.textContent = t || label;
                }
                document.body.classList.toggle('kb-editor-full', on);
                openBtn.setAttribute('aria-expanded', on ? 'true' : 'false');
                /* TinyMCE lays the iframe out to a pixel height it worked out
                   when the container was small. Nudge it after the class flip
                   so it re-measures against the new box — without this the
                   editor is full-screen but the typing area is still 200px. */
                var ed = window.tinymce && window.tinymce.get('articleBody');
                if (ed) { setTimeout(function () { try { ed.execCommand('mceAutoResize'); } catch (e) {} window.dispatchEvent(new Event('resize')); }, 30); }
            }
            openBtn.addEventListener('click', function () {
                setFull(true);
                history.pushState({ kbFull: true }, '');
            });
            closeBtn.addEventListener('click', function () {
                if (history.state && history.state.kbFull) history.back();
                else setFull(false);
            });
            window.addEventListener('popstate', function () { setFull(false); });
        }

        // ---- mirror the current view onto <body> for CSS ----
        /** Works out which Knowledge view (list, detail or editor) is showing from the views' inline display styles. */
        function readView() {
            var d = document.getElementById('articleDetailView');
            var e = document.getElementById('articleEditorView');
            if (e && e.style.display !== 'none' && e.style.display !== '') return 'editor';
            if (d && d.style.display !== 'none' && d.style.display !== '') return 'detail';
            return 'list';
        }
        // Named setKbView, not setView: the inbox branch has a top-level
        // setView-alike (`setPane`) and a plain `setView` here would read as
        // the calendar module's view toggle.
        function setKbView(v) { document.body.setAttribute('data-kb-view', v); }

        /* POLISH (2026-12-31, Ed: "When viewing a knowledge article should the back
           button be in task bar" - yes, as on an open asset). The article gets ONE
           bottom bar of the shared kind - Back, Share (its three ways, in the small
           popup), Publish when it shows, Edit and More (the page's own menu items that
           are showing, Delete last) - instead of the Back row at the top and the
           strip of filled emoji boxes. Every item presses the page's own button or
           link, so nothing acts differently; mobile.css hides the old pieces only
           while body.m-kb-bar-on is set (a phone, an article). */
        var kdBar = document.createElement('div');
        kdBar.setAttribute('role', 'toolbar');
        kdBar.className = 'mobile-taskbar m-kb-detail-bar';   // not -shared: nothing else may adopt it
        kdBar.hidden = true;
        document.body.appendChild(kdBar);
        var kdSvg = function (inner) {
            return '<svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + inner + '</svg>';
        };
        var kdBtn = function (icon, label, onClick) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'mobile-taskbar-btn';
            b.setAttribute('aria-label', label);
            b.innerHTML = kdSvg(icon) + '<span class="mobile-taskbar-label"></span>';
            b.querySelector('.mobile-taskbar-label').textContent = label;
            b.addEventListener('click', onClick);
            kdBar.appendChild(b);
            return b;
        };
        var kdWords = function (el) {
            var c = el.cloneNode(true);
            Array.prototype.forEach.call(c.querySelectorAll('[aria-hidden="true"], svg'), function (n) { n.remove(); });
            return (c.textContent || '').replace(/\s+/g, ' ').trim();
        };
        /** The page's own items in a menu that are showing now (inline display:none ones are not). */
        var kdItems = function (sel) {
            return Array.prototype.filter.call(document.querySelectorAll(sel), function (a) { return a.style.display !== 'none'; })
                .map(function (a) { return { text: kdWords(a), current: false, pick: function () { a.click(); } }; });
        };
        var kdBackSrc = document.querySelector('.article-detail-header > a.btn');
        if (kdBackSrc) kdBtn('<polyline points="15 18 9 12 15 6"/>', backShort || kdWords(kdBackSrc), function () { kdBackSrc.click(); });
        var shareBtn = kdBtn('<circle cx="18" cy="5" r="3"/><circle cx="6" cy="12" r="3"/><circle cx="18" cy="19" r="3"/><line x1="8.59" y1="13.51" x2="15.42" y2="17.49"/><line x1="15.41" y1="6.51" x2="8.59" y2="10.49"/>',
            tr('knowledge.detail.share', 'Share'), function () {});
        mPolishPopup(kdBar, shareBtn, function () { return kdItems('#shareDropdownMenu > a'); });
        var pubSrc = document.getElementById('kbArticlePublishBtn');
        var pubBtn = pubSrc ? kdBtn('<path d="M3 11l18-8v18l-18-8z"/><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"/>', tr('knowledge.detail.publish', 'Publish'), function () { pubSrc.click(); }) : null;
        var editSrc = document.querySelector('#articleActions button[onclick^="editCurrentArticle"]');
        if (editSrc) kdBtn('<path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4z"/>', tr('knowledge.detail.edit', 'Edit'), function () { editSrc.click(); });
        var moreBtn = kdBtn('<circle cx="5" cy="12" r="1"/><circle cx="12" cy="12" r="1"/><circle cx="19" cy="12" r="1"/>', tr('knowledge.detail.more', 'More'), function () {});
        mPolishPopup(kdBar, moreBtn, function () { return kdItems('#kbMoreMenu > a'); });
        /** Publish follows the page's own button (it shows only for a draft); the bar shows only on an article. */
        function syncKbDetailBar() {
            var on = mq.matches && document.body.getAttribute('data-kb-view') === 'detail';
            kdBar.hidden = !on;
            document.body.classList.toggle('m-kb-bar-on', on);
            if (pubBtn) pubBtn.hidden = !pubSrc || pubSrc.style.display === 'none';
        }
        if (window.MutationObserver) {
            new MutationObserver(syncKbDetailBar).observe(document.body, { attributes: true, attributeFilter: ['data-kb-view'] });
            if (pubSrc) new MutationObserver(syncKbDetailBar).observe(pubSrc, { attributes: true, attributeFilter: ['style'] });
        }
        if (mq.addEventListener) mq.addEventListener('change', syncKbDetailBar); else if (mq.addListener) mq.addListener(syncKbDetailBar);

        setKbView(readView());
        syncKbDetailBar();

        if (typeof window.showView === 'function') {
            var _showView = window.showView;
            /**
             * Wraps Knowledge's showView so body[data-kb-view] follows the view, the desktop pop-out is stripped
             * and the full-screen editor control is wired.
             */
            window.showView = function (view) {
                var r = _showView.apply(this, arguments);
                setKbView(view || readView());
                stripEditorPopout();
                wireFullScreenEditor();
                // Leaving the editor must not strand the page in the overlay.
                if (view !== 'editor') document.body.classList.remove('kb-editor-full');
                return r;
            };
        }

        /* ⚠️ The #762 trap, second sighting. `applyEditorPopoutFromPref()`
           reads localStorage on every edit and re-applies `.editor-popout`,
           which gives the form a FIXED 340px property panel — the whole screen
           at 360px, leaving the editor itself nothing. Neutralise at the
           source (the CSS in 17d is only the backstop), and leave the stored
           preference alone so the desktop behaviour is unchanged. */
        function stripEditorPopout() {
            if (mq.matches) container.classList.remove('editor-popout');
        }
        ['applyEditorPopoutFromPref', 'toggleEditorPopout'].forEach(function (fn) {
            if (typeof window[fn] !== 'function') return;
            var _orig = window[fn];
            window[fn] = function () {
                var r = _orig.apply(this, arguments);
                stripEditorPopout();
                return r;
            };
        });
        stripEditorPopout();

        /**
         * Shows the Knowledge sub-bar at phone width and wires the phone controls, or on desktop undoes every
         * phone-only state and puts the sidebar back.
         */
        function syncKnowledgeBar() {
            var on = mq.matches;
            bar.style.display = on ? 'flex' : 'none';
            kbTb.hidden = !on;
            document.body.classList.toggle('has-polish-taskbar', on);
            kbTagCount();
            var vb = document.querySelector('.mobile-views-btn');
            if (vb) vb.style.display = on ? '' : 'none';
            syncBackLabel();
            if (on) { sidebarIntoPlace(); wireMetaToggle(); wireFullScreenEditor(); }
            else {
                // Leaving mobile: neither the meta block nor the full-screen
                // editor may be left in a mobile-only state on a desktop page.
                var head = document.querySelector('.article-content-header');
                if (head) head.classList.remove('kb-meta-open');
                document.body.classList.remove('kb-editor-full');
                document.body.classList.remove('mobile-views-open');
                hideSheet();
                sidebarBackToPage();
                document.body.removeAttribute('data-kb-view');
            }
        }
        syncKnowledgeBar();
        if (mq.addEventListener) { mq.addEventListener('change', syncKnowledgeBar); }
        else if (mq.addListener) { mq.addListener(syncKnowledgeBar); }
    }

    // ---- pane state, mirrored on <body> so CSS ancestor selectors can react ----
    /** Records the tickets inbox pane (list, folders or reading) on body[data-mobile-pane] for the CSS. */
    function setPane(p) { document.body.setAttribute('data-mobile-pane', p); }
    /** Returns the current tickets inbox pane, defaulting to the list. */
    function currentPane() { return document.body.getAttribute('data-mobile-pane') || 'list'; }

    // Navigate INTO a pane, pushing a history entry so the device Back button
    // (and our Back chevron) pops back out of it.
    function pushPane(p) {
        setPane(p);
        if (mq.matches) history.pushState({ nmPane: p }, '');
    }

    setPane('list');

    window.addEventListener('popstate', function (e) {
        if (!mq.matches) return;
        setPane((e.state && e.state.nmPane) ? e.state.nmPane : 'list');
    });

    // ---- wrap the globals inbox.js already exposes (don't edit inbox.js) ----
    if (typeof window.selectEmail === 'function') {
        var _selectEmail = window.selectEmail;
        /**
         * Wraps the inbox's selectEmail so opening a ticket on a phone slides to the reading pane and applies
         * the phone refinements once it renders.
         */
        window.selectEmail = function () {
            var r = _selectEmail.apply(this, arguments);
            // Push only when genuinely navigating list -> ticket. selectEmail is
            // also called to REFRESH an already-open ticket; those must not stack.
            if (mq.matches && currentPane() !== 'reading') pushPane('reading');
            // Once the ticket has rendered, move the link strips + properties
            // into their own sheets and apply the reading-pane refinements
            // (mobile only — see afterTicketRender).
            if (r && typeof r.then === 'function') r.then(afterTicketRender);
            else afterTicketRender();
            return r;
        };
    }

    // The other way a ticket opens: by id. The ?ticket_id= deep link (Users ->
    // a user's ticket, notifications, Calendar's "Open in inbox") and the
    // linked-ticket pills all call loadTicketById, which renders via
    // displayEmail and never touches selectEmail - so on a phone the ticket
    // loaded behind the list and you were left looking at the inbox. Same
    // treatment as selectEmail: show the reading pane, then the refinements.
    if (typeof window.loadTicketById === 'function') {
        var _loadTicketById = window.loadTicketById;
        /**
         * Wraps the inbox's loadTicketById so a ticket opened by id (deep links, linked-ticket pills) also
         * shows the reading pane on a phone.
         */
        window.loadTicketById = function () {
            if (mq.matches && currentPane() !== 'reading') pushPane('reading');
            var r = _loadTicketById.apply(this, arguments);
            if (r && typeof r.then === 'function') r.then(afterTicketRender);
            else afterTicketRender();
            return r;
        };
    }

    if (typeof window.selectFolder === 'function') {
        var _selectFolder = window.selectFolder;
        /** Wraps the inbox's selectFolder so picking a folder on a phone pops the folders pane back to the list. */
        window.selectFolder = function () {
            var r = _selectFolder.apply(this, arguments);
            // Picking a folder drops back to the list; pop the folders entry so
            // Back doesn't reopen the folder drawer.
            if (mq.matches && currentPane() === 'folders') history.back();
            return r;
        };
    }

    // The desktop "pop-out" (full-screen reading pane) mode is meaningless on a
    // phone — the reading pane is already full-screen via the master-detail
    // stack — and body.ticket-popout HIDES the email list (breaking Back) and
    // pads the reading pane by 340px. inbox.js re-applies it on every ticket
    // open when the saved pref is on, so strip it right after each sync here.
    if (typeof window.syncPopoutToTicketState === 'function') {
        var _syncPopout = window.syncPopoutToTicketState;
        /** Wraps the inbox's syncPopoutToTicketState so the desktop pop-out mode is stripped again on a phone. */
        window.syncPopoutToTicketState = function () {
            var r = _syncPopout.apply(this, arguments);
            if (mq.matches) document.body.classList.remove('ticket-popout');
            return r;
        };
    }

    // Attachments load async after the ticket renders; when the info bar is
    // (re)rendered, refresh the compact mobile badge that replaces it.
    if (typeof window.renderAttachmentInfoBar === 'function') {
        var _renderAttach = window.renderAttachmentInfoBar;
        /**
         * Wraps the inbox's renderAttachmentInfoBar so the compact phone attachment badge is refreshed when
         * attachments arrive.
         */
        window.renderAttachmentInfoBar = function () {
            var r = _renderAttach.apply(this, arguments);
            if (mq.matches) syncAttachBadge();
            return r;
        };
    }

    // ---- inject the sub-bar (Back / Folders), sitting above the pane area ----
    var bar = document.createElement('div');
    bar.className = 'mobile-subbar';
    bar.innerHTML =
        '<button type="button" class="msb-back" aria-label="Back">‹ Back</button>' +
        '<button type="button" class="msb-folders" aria-label="Folders">☰ Folders</button>' +
        '<span class="msb-ref" aria-label="Ticket reference"></span>';
    translateSubBar(bar);
    mc.parentNode.insertBefore(bar, mc);

    bar.querySelector('.msb-back').addEventListener('click', function () {
        if (currentPane() === 'list') return;
        // Force the list pane directly (guaranteed regardless of the history
        // stack), then pop the entry we pushed so the device Back button stays
        // in sync. Leading with setPane makes Back reliable even if history.back
        // has nothing to pop.
        setPane('list');
        if (history.state && history.state.nmPane) history.back();
    });
    bar.querySelector('.msb-folders').addEventListener('click', function () { pushPane('folders'); });

    // ---- The list's task bar + New on the title row (mobile polish, 2026-12-30) ----
    // Ed: New and Folders each took a whole row, so a third of the phone was
    // gone before the first ticket; "there should always be a task bar with
    // icons", and "New ... as prominent as possible near top right". So, on a
    // phone, in the Messages list (LAYER 2b in mobile.css):
    //   - the action row and the Folders sub-bar are hidden;
    //   - a New button sits at the right of the list's own title row;
    //   - a bottom task bar carries Folders, Search, Filter, Refresh and the
    //     Messages / Table switch.
    // TRAP: every button here PROXIES a control the page already has (it clicks
    // it, or calls the function it calls) and owns no behaviour of its own -
    // copy a handler instead and the phone drifts from the desktop. Labels are
    // read from those controls too, so there are no new strings to translate.
    // Desktop never sees either piece: inbox.css hides them at source and only
    // mobile.css reveals them.
    (function buildListTaskbar() {
        var header = document.querySelector('.email-list-header');
        var actions = header && header.querySelector('.email-list-actions');
        var arNew = document.querySelector('.action-row .action-row-btn-primary');
        if (!header || !actions || document.querySelector('.mobile-taskbar')) return;

        var svg = function (inner) {
            return '<svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + inner + '</svg>';
        };
        var labelOf = function (el, fallback) {
            return (el && (el.getAttribute('aria-label') || el.getAttribute('title') || el.textContent.trim())) || fallback;
        };

        // New, at the right of the title row.
        if (arNew) {
            var nb = document.createElement('button');
            nb.type = 'button';
            nb.className = 'mobile-list-new';
            nb.textContent = arNew.textContent.trim();
            nb.setAttribute('aria-label', labelOf(arNew, nb.textContent));
            nb.addEventListener('click', function () { arNew.click(); });
            header.appendChild(nb);
        }

        var tb = document.createElement('nav');
        tb.className = 'mobile-taskbar';
        tb.setAttribute('aria-label', labelOf(document.getElementById('emailListTitle'), ''));

        function addBtn(icon, label, onClick) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'mobile-taskbar-btn';
            b.setAttribute('aria-label', label);
            b.innerHTML = icon + '<span class="mobile-taskbar-label"></span>';
            b.querySelector('.mobile-taskbar-label').textContent = label;
            b.addEventListener('click', onClick);
            tb.appendChild(b);
            return b;
        }

        var folderH = document.querySelector('.folder-header h2');
        addBtn(svg('<line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/>'),
            labelOf(folderH, 'Folders'), function () { pushPane('folders'); });

        // The header's own icon buttons, in their order: search, filter, refresh.
        Array.prototype.forEach.call(actions.querySelectorAll('.icon-btn'), function (orig) {
            var icon = orig.querySelector('svg');
            var b = addBtn(icon ? icon.outerHTML : '', labelOf(orig, ''), function (e) {
                // The filter menu closes on any document click outside its wrap -
                // which this tap is - so stop it here or it shuts as it opens.
                e.stopPropagation();
                orig.click();
            });
            var bi = b.querySelector('svg');
            if (bi) { bi.setAttribute('width', '22'); bi.setAttribute('height', '22'); }
        });

        // Messages / Table: the action row's picker, which this layer hides.
        var sel = document.getElementById('ticketListSelect');
        if (sel && sel.options.length > 1) {
            var lbl = document.querySelector('label[for="ticketListSelect"]');
            addBtn(svg('<rect x="3" y="3" width="18" height="18" rx="2"/><line x1="3" y1="9" x2="21" y2="9"/><line x1="9" y1="9" x2="9" y2="21"/>'),
                labelOf(lbl, 'View'), function () {
                    var next = (sel.selectedIndex + 1) % sel.options.length;
                    sel.selectedIndex = next;
                    sel.dispatchEvent(new Event('change', { bubbles: true }));
                });
        }

        mc.parentNode.insertBefore(tb, mc.nextSibling);
        document.body.classList.add('has-mobile-taskbar');
    })();

    // The views hamburger (top-right -> right drawer) and the company switcher
    // move are part of the shared shell now (#937) — see the top of the file.

    // ---- Gmail-style collapsible ticket header ----
    // The reading pane re-renders on each open, so delegate off the document.
    // The header starts collapsed (CSS default on mobile); tapping the subject
    // row toggles the full From / To / Date / Cc meta block.
    document.addEventListener('click', function (e) {
        if (!mq.matches || !e.target.closest) return;
        var line = e.target.closest('.email-subject-line');
        if (!line || e.target.closest('.ticket-popout-toggle')) return;
        var header = line.closest('.email-header');
        if (header) header.classList.toggle('meta-open');
    });

    // ---- Section sheets: crowded reading-pane sections get their own panel ----
    // On a phone, sections that don't fit (problem/change links, properties,
    // time entries, affected CMDB objects) are moved out of the ticket into a
    // full-screen sheet, each opened by a button added to the action toolbar.
    // Each sheet lives in the DOM (display:none until opened); on desktop nothing
    // is relocated or shown (relocateSections is mq-gated), so desktop is intact.
    var SECTIONS = [
        { cls: 'links', title: 'Links',            icon: '🔗', label: 'Links',      sel: '.problem-strip',             all: true  },
        { cls: 'props', title: 'Properties',       icon: '⚙',  label: 'Properties', sel: '#ticketPropertiesContainer', all: false },
        { cls: 'time',  title: 'Time',             icon: '⏱',  label: 'Time',       sel: '#timeEntriesContainer',      all: false },
        { cls: 'cmdb',  title: 'Objects',          icon: '🖥', label: 'Objects',    sel: '#cmdbObjectsContainer',      all: false }
    ];
    // No Time sheet while Time tracking is switched off for the install (GH #217).
    if ((window.TICKETS_MODULE_ON || {})['time-tracking'] === false) {
        SECTIONS = SECTIONS.filter(function (def) { return def.cls !== 'time'; });
    }
    SECTIONS.forEach(function (def) {
        var sheet = document.createElement('div');
        sheet.className = 'mobile-sheet mobile-sheet-' + def.cls;
        sheet.style.display = 'none';
        sheet.innerHTML =
            '<div class="ms-head"><span>' + def.title + '</span>' +
            '<button type="button" class="ms-close" aria-label="Close">Close</button></div>' +
            '<div class="ms-body"></div>';
        document.body.appendChild(sheet);
        def.sheet = sheet;
        def.body = sheet.querySelector('.ms-body');
        sheet.querySelector('.ms-close').addEventListener('click', function () { sheet.style.display = 'none'; });
    });

    // Move each section's node(s) into its sheet and add its toolbar button.
    // Runs after every ticket render (the reading pane is rebuilt each time).
    // Time/CMDB containers may still be empty (populated async) — relocating the
    // container node is fine, its async loader finds it again by id.
    function relocateSections() {
        if (!mq.matches) return;
        var rp = document.getElementById('readingPane');
        if (rp && rp.classList.contains('ticket-workspace')) return;
        if (!rp) return;
        var toolbar = rp.querySelector('.action-toolbar');
        if (!toolbar) return;
        SECTIONS.forEach(function (def) {
            var one = def.all ? null : rp.querySelector(def.sel);
            var nodes = def.all ? rp.querySelectorAll(def.sel) : (one ? [one] : []);
            if (!nodes.length) return;
            def.body.innerHTML = '';
            Array.prototype.forEach.call(nodes, function (n) { def.body.appendChild(n); });
            if (!toolbar.querySelector('.mobile-sheet-btn-' + def.cls)) {
                var btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'action-btn mobile-sheet-btn mobile-sheet-btn-' + def.cls;
                btn.innerHTML = '<span class="action-btn-icon">' + def.icon + '</span><span class="msb-label">' + def.label + '</span>';
                btn.addEventListener('click', function () { def.sheet.style.display = 'flex'; });
                toolbar.appendChild(btn);
            }
        });
        syncLinksCount();
    }

    // "Links (2)" on the Links button. The word only shows in the "…" panel
    // (the bar is icon-only), but the count is set either way. Equipment, CMDB,
    // domain and task pills arrive by their own fetches AFTER the strip is drawn,
    // and unlinking redraws a group in place, so a one-off count at relocate time
    // would be wrong - the observer recounts whenever the strip's pills change.
    // Every pill in the strip, early or late, is an `a.pm-ticket-badge`.
    var linksDef = SECTIONS[0];
    /** Sets the ticket Links sheet button's label to show how many linked items the sheet holds. */
    function syncLinksCount() {
        var btn = document.querySelector('.mobile-sheet-btn-links .msb-label');
        if (!btn) return;
        var n = linksDef.body.querySelectorAll('.links-strip .pm-ticket-badge').length;
        btn.textContent = n ? linksDef.label + ' (' + n + ')' : linksDef.label;
    }
    new MutationObserver(syncLinksCount).observe(linksDef.body, { childList: true, subtree: true });

    // ---- Opened-ticket refinements ----------------------------------------
    // Run after every ticket render: relocate the section sheets, then apply
    // the reading-pane tidy-ups (subject-only heading + reference in the sub-bar,
    // attachment badge, single-row action bar with a "…" overflow).
    function afterTicketRender() {
        relocateSections();
        decorateReadingPane();
    }

    // inbox.js keeps the open ticket in the top-level `currentEmail` binding
    // (shared across classic scripts). Read it defensively.
    function getCurrentEmail() {
        return (typeof currentEmail !== 'undefined') ? currentEmail : null;
    }

    /**
     * Tidies an opened ticket on a phone - bare subject heading, ticket reference in the sub-bar,
     * attachment badge and a single-row action bar.
     */
    function decorateReadingPane() {
        if (!mq.matches) return;
        var rp = document.getElementById('readingPane');
        if (!rp) return;
        var email = getCurrentEmail();

        // (1) Drop the "Ticket <ref> - " prefix from the heading (leave the bare
        //     subject) and pin the reference to the right of the sub-bar.
        var subj = rp.querySelector('.email-subject-text');
        if (subj && email) subj.textContent = email.subject || '';
        var ref = bar.querySelector('.msb-ref');
        if (ref) ref.textContent = email ? (email.ticket_number || '') : '';

        // (2) Attachment badge (also refreshed async once attachments arrive).
        syncAttachBadge();

        // (3) Collapse the action bar to five icons + a "…" overflow.
        buildToolbarOverflow();
    }

    // Compact yellow attachment badge on the subject row, replacing the full
    // "…has N attachments" bar (hidden on mobile). Tapping it opens the list.
    function syncAttachBadge() {
        if (!mq.matches) return;
        var rp = document.getElementById('readingPane');
        if (!rp) return;
        var line = rp.querySelector('.email-subject-line');
        if (!line) return;
        var atts = (typeof ticketAttachments !== 'undefined' && ticketAttachments) ? ticketAttachments : [];
        var badge = line.querySelector('.mobile-attach-badge');
        if (!atts.length) { if (badge) badge.style.display = 'none'; return; }
        var regular = atts.filter(function (a) { return !a.is_inline; }).length;
        var count = regular > 0 ? regular : atts.length;
        if (!badge) {
            badge = document.createElement('button');
            badge.type = 'button';
            badge.className = 'mobile-attach-badge';
            badge.addEventListener('click', function (e) {
                e.stopPropagation();          // don't toggle the header meta
                if (typeof showAttachmentList === 'function') showAttachmentList();
            });
            line.appendChild(badge);          // last real child → rides on the right
        }
        badge.style.display = 'inline-flex';
        badge.innerHTML = '<span class="mab-clip">📎</span><span class="mab-count">' + count + '</span>';
        badge.setAttribute('aria-label', count + ' attachment' + (count === 1 ? '' : 's'));
        badge.title = count + ' attachment' + (count === 1 ? '' : 's');
    }

    // Keep the action bar to a single row: five icons + a "…" button whose panel
    // holds the rest (with their word labels). The toolbar is rebuilt on every
    // render, so this re-collapses each time.
    function buildToolbarOverflow() {
        if (!mq.matches) return;
        var rp = document.getElementById('readingPane');
        if (rp && rp.classList.contains('ticket-workspace')) return;
        if (!rp) return;
        var toolbar = rp.querySelector('.action-toolbar');
        if (!toolbar || toolbar.querySelector('.mobile-more-btn')) return;

        var btns = Array.prototype.filter.call(toolbar.children, function (el) {
            return el.classList && el.classList.contains('action-btn');
        });
        var KEEP = 5;
        if (btns.length <= KEEP + 1) return;   // already fits in one row

        var panel = document.createElement('div');
        panel.className = 'mobile-more-panel';
        panel.style.display = 'none';

        var moreBtn = document.createElement('button');
        moreBtn.type = 'button';
        moreBtn.className = 'action-btn mobile-more-btn';
        moreBtn.setAttribute('aria-label', 'More actions');
        moreBtn.innerHTML = '<span class="action-btn-icon">⋯</span>';
        moreBtn.addEventListener('click', function () {
            panel.style.display = (panel.style.display === 'none') ? 'flex' : 'none';
        });

        btns.slice(KEEP).forEach(function (b) {
            b.addEventListener('click', function () { panel.style.display = 'none'; });
            panel.appendChild(b);
        });

        toolbar.appendChild(moreBtn);
        toolbar.appendChild(panel);
        watchToolbarFit(toolbar, panel, moreBtn, KEEP);
    }

    // Mobile polish (2026-12-30, Ed's screenshot - a ninth button peeping at
    // the right edge): the overflow above is built ONCE, but some buttons
    // (Checklist, Watch, Forms) arrive after it from their own fetches and
    // landed in the bar beside "...", so it was 416px wide on a 390px phone and
    // "..." itself was cut off. Any action button that turns up later goes
    // behind "..." too, and then the bar is trimmed by MEASURE until it fits.
    // TRAP: moves only on a phone and only buttons that are direct children of
    // this toolbar; the observer ignores its own moves (busy flag).
    function watchToolbarFit(toolbar, panel, moreBtn, keep) {
        var busy = false;
        // Buttons moved later go BEFORE the ones moved at build time, so the
        // menu keeps the bar's own order (Forward, Schedule, Audit, Export...).
        var firstBuilt = panel.firstChild;
        var seq = 0;
        function fit() {
            if (busy || !mq.matches || !toolbar.isConnected) return;
            busy = true;
            var shown = Array.prototype.filter.call(toolbar.children, function (el) {
                return el.classList && el.classList.contains('action-btn') && el !== moreBtn;
            });
            // Each button's place in the bar, stamped the first time it is
            // seen, so the moved ones can be put back in that order below.
            shown.forEach(function (b) { if (!b.dataset.mOrd) b.dataset.mOrd = String(++seq); });
            // Late arrivals past the first `keep` go into the panel, in order.
            shown.slice(keep).forEach(function (b) {
                b.addEventListener('click', function () { panel.style.display = 'none'; });
                panel.insertBefore(b, firstBuilt && firstBuilt.parentNode === panel ? firstBuilt : null);
            });
            shown = shown.slice(0, keep);
            // Then by width: never wider than the screen.
            while (shown.length > 1 && toolbar.scrollWidth > toolbar.clientWidth + 1) {
                var last = shown.pop();
                last.addEventListener('click', function () { panel.style.display = 'none'; });
                panel.insertBefore(last, panel.firstChild);
            }
            // The moved ones, in the bar's order, ahead of the build-time ones.
            Array.prototype.filter.call(panel.children, function (el) { return !!el.dataset.mOrd; })
                .sort(function (a, b) { return a.dataset.mOrd - b.dataset.mOrd; })
                .forEach(function (b) { panel.insertBefore(b, firstBuilt && firstBuilt.parentNode === panel ? firstBuilt : null); });
            // The "..." and its panel stay last - moved ONLY when out of place,
            // because every move is a childList change this observer hears.
            if (toolbar.lastChild !== panel) toolbar.appendChild(panel);
            if (moreBtn.nextSibling !== panel) toolbar.insertBefore(moreBtn, panel);
            busy = false;
        }
        fit();
        if (window.MutationObserver) new MutationObserver(fit).observe(toolbar, { childList: true });
    }

    // ---- Audit history: its own full-screen sheet (LAYER 10) ---------------
    // The desktop path (showAuditHistory) builds a 5-column table in a centred
    // .modal-overlay. On a phone that table is wider than the screen, which on
    // iOS makes Safari widen the layout to a desktop width — and at that width
    // the max-width:768px rules switch off, so the modal falls back to the
    // centred desktop box (the same "spills wide → reflows to desktop" failure
    // seen with the reply modal). Rather than fight that, mobile routes audit
    // through the SAME .mobile-sheet mechanism the Links/Properties/Time/Objects
    // sheets use — a position:fixed; inset:0 panel that's always full-screen —
    // and fills it with the narrow day-grouped feed, which can never spill.
    // Audit history isn't in the reading pane to relocate, so it's fetched on
    // demand (the same endpoint inbox.js uses). Desktop is untouched.
    var auditSheet = document.createElement('div');
    auditSheet.className = 'mobile-sheet mobile-sheet-audit';
    auditSheet.style.display = 'none';
    auditSheet.innerHTML =
        '<div class="ms-head"><span>History</span>' +
        '<button type="button" class="ms-close" aria-label="Close">Close</button></div>' +
        '<div class="ms-body"></div>';
    document.body.appendChild(auditSheet);
    var auditBody = auditSheet.querySelector('.ms-body');
    auditSheet.querySelector('.ms-close').addEventListener('click', function () { auditSheet.style.display = 'none'; });

    // On mobile, intercept the audit action entirely: open our sheet instead of
    // letting inbox.js build the desktop table modal. Desktop calls straight
    // through, unchanged.
    if (typeof window.showAuditHistory === 'function') {
        var _showAudit = window.showAuditHistory;
        /**
         * Wraps the inbox's showAuditHistory so a phone opens the full-screen history sheet instead of the
         * desktop table modal.
         */
        window.showAuditHistory = function () {
            // The workspace already has an inline History panel, on phones too.
            if (mq.matches && arguments[0] !== true) { openAuditSheet(); return; }
            return _showAudit.apply(this, arguments);
        };
    }

    /**
     * Opens the ticket history sheet on a phone and loads the open ticket's audit trail into it from
     * get_ticket_audit.php.
     */
    function openAuditSheet() {
        var email = getCurrentEmail();
        if (!email || !email.ticket_id) return;
        auditBody.innerHTML = '<p class="ma-note">Loading…</p>';
        auditSheet.style.display = 'flex';
        var base = (typeof API_BASE !== 'undefined') ? API_BASE : 'api/';
        fetch(base + 'get_ticket_audit.php?ticket_id=' + encodeURIComponent(email.ticket_id))
            .then(function (r) { return r.json(); })
            .then(function (data) { renderAuditFeed((data && data.success && data.audit) ? data.audit : []); })
            .catch(function () { auditBody.innerHTML = '<p class="ma-note error">Failed to load history.</p>'; });
    }

    // Split "Mon, 14 Jul 2026 09:32 AM" (formatFullDateTime's shape) into the
    // day — said once, as a sticky heading — and the time, kept per entry. If
    // the format ever changes and the time can't be found, the whole stamp
    // rides in the time slot and the day headings simply don't appear.
    function splitStamp(text) {
        var m = /^(.*?)[\s,]*(\d{1,2}:\d{2}(?:\s?[AP]M)?)$/i.exec((text || '').trim());
        return m ? { day: m[1].trim(), time: m[2] } : { day: '', time: (text || '').trim() };
    }

    /** Creates a span with a class and text content, for the ticket history feed. */
    function span(cls, text) {
        var el = document.createElement('span');
        el.className = cls;
        el.textContent = text;         // textContent — safe, no manual escaping
        return el;
    }

    // Build the day-grouped card feed from the audit rows (newest first, as the
    // endpoint returns them). One card per change: field + time on top, old →
    // new beneath, who did it under that; the date is a sticky heading said
    // once per day.
    function renderAuditFeed(entries) {
        auditBody.innerHTML = '';
        if (!entries.length) {
            auditBody.appendChild(span('ma-note', 'No history for this ticket.'));
            return;
        }
        var lastDay = null;
        entries.forEach(function (e) {
            var stampText = (typeof formatFullDateTime === 'function')
                ? formatFullDateTime(e.created_datetime) : (e.created_datetime || '');
            var stamp = splitStamp(stampText);
            var field = (e.field_name || '').trim();
            var oldV  = (e.old_value || '').trim();
            var newV  = (e.new_value || '').trim();
            // Same three-way split the inbox uses: the endpoint says which case
            // an unresolved author is, so a workflow-written entry reads as
            // "System" rather than "Unknown" (GH #120).
            var who = (e.analyst_name
                || (typeof t === 'function'
                    ? t(e.author_kind === 'system' ? 'tickets.note_author.system'
                                                   : 'tickets.note_author.former')
                    : '')).trim();

            if (stamp.day && stamp.day !== lastDay) {
                lastDay = stamp.day;
                auditBody.appendChild(span('ma-day', stamp.day));
            }

            var entry = document.createElement('div');
            entry.className = 'ma-entry';

            var top = document.createElement('div');
            top.className = 'ma-top';
            top.appendChild(span('ma-field', field));
            top.appendChild(span('ma-time', stamp.time));
            entry.appendChild(top);

            // A first-time set (old value "-") reads better as just the new
            // value than as "- → Open".
            var vals = document.createElement('div');
            vals.className = 'ma-vals';
            if (oldV && oldV !== '-' && oldV !== '') {
                vals.appendChild(span('ma-old', oldV));
                vals.appendChild(span('ma-arrow', '→'));
            }
            vals.appendChild(span('ma-new', (newV && newV !== '-') ? newV : '—'));
            entry.appendChild(vals);

            entry.appendChild(span('ma-who', who));
            auditBody.appendChild(entry);
        });
    }

    // Close the overflow panel when tapping outside it (or its button).
    document.addEventListener('click', function (e) {
        if (!mq.matches || !e.target.closest) return;
        var panel = document.querySelector('.mobile-more-panel');
        if (!panel || panel.style.display === 'none') return;
        if (e.target.closest('.mobile-more-panel') || e.target.closest('.mobile-more-btn')) return;
        panel.style.display = 'none';
    });

    // Injected chrome (sub-bar + views hamburger) is mobile-only; keep it out of
    // desktop entirely (belt-and-suspenders alongside the @media-only styling).
    function syncBar() {
        var on = mq.matches;
        // '' on a phone, not 'flex': mobile.css already makes it a flex row, and
        // an inline display would beat LAYER 2b's rule that hides it on the
        // list pane (the task bar carries Folders there). Desktop: still 'none'.
        bar.style.display = on ? '' : 'none';
        var vb = document.querySelector('.mobile-views-btn');
        if (vb) vb.style.display = on ? '' : 'none';
        if (!on) document.body.classList.remove('mobile-views-open');   // reset on resize→desktop
    }
    syncBar();
    if (mq.addEventListener) { mq.addEventListener('change', syncBar); }
    else if (mq.addListener) { mq.addListener(syncBar); }

})();

/* ====================================================================
   TASKS — which board column am I on (#1205)

   A SEPARATE top-level IIFE, deliberately. The block above returns
   early on any page without an .email-list-container — it is the
   tickets inbox wiring — so anything appended inside it never runs
   anywhere else. The first version of this was written in there and
   simply did nothing: the dots were absent rather than broken, which
   is the quiet kind of failure. Its own IIFE, its own mq.
   ==================================================================== */
(function () {
    var mq = window.matchMedia('(max-width: 768px)');
    var board = document.getElementById('boardView');
    if (!board) return;                       // not the Tasks board page

    var dots = document.createElement('div');
    dots.className = 'tsk-board-dots';
    // ⚠️ Created hidden inline. mobile.css is @media-only, so it CANNOT
    // supply a desktop default of display:none — the element would show
    // on a wide screen. sync() below is what turns it on.
    dots.style.display = 'none';
    board.parentNode.insertBefore(dots, board.nextSibling);

    /** Returns the Tasks board's columns. */
    function columns() {
        return board.querySelectorAll('.board-column');
    }

    /**
     * Rebuilds the Tasks board position dots to match the column count, showing them only on a phone with
     * more than one column.
     */
    function build() {
        var n = columns().length;
        if (dots.childElementCount !== n) {
            dots.innerHTML = '';
            for (var i = 0; i < n; i++) {
                var d = document.createElement('span');
                d.className = 'tsk-board-dot';
                dots.appendChild(d);
            }
        }
        // One column is not a carousel — nothing to say, so say nothing.
        dots.style.display = (mq.matches && n > 1) ? 'flex' : 'none';
        mark();
    }

    /** Highlights the Tasks board dot for the column nearest the left edge of the scroller. */
    function mark() {
        var cols = columns();
        if (!cols.length) return;
        // Which column is nearest the left edge of the scroller. Derived
        // from scrollLeft rather than a stored index, so it stays right
        // whether the board was swiped, scrolled or jumped to.
        var step = board.scrollWidth / cols.length;
        var at   = Math.round(board.scrollLeft / step);
        if (at < 0) at = 0;
        if (at > cols.length - 1) at = cols.length - 1;
        for (var i = 0; i < dots.children.length; i++) {
            dots.children[i].classList.toggle('is-current', i === at);
        }
    }

    var tick = null;
    board.addEventListener('scroll', function () {
        if (tick) return;
        tick = requestAnimationFrame(function () { tick = null; mark(); });
    }, { passive: true });

    // Wrap the global tasks.js already exposes. Guarded: if the board page
    // ever stops defining it, the dots simply never rebuild rather than
    // the whole mobile bundle throwing on load.
    if (typeof window.renderBoard === 'function') {
        var realRenderBoard = window.renderBoard;
        /** Wraps the Tasks renderBoard so the position dots are rebuilt after each board render. */
        window.renderBoard = function () {
            var r = realRenderBoard.apply(this, arguments);
            build();
            return r;
        };
    }

    /** Rebuilds the Tasks board dots when the viewport crosses the phone breakpoint. */
    function sync() { build(); }
    sync();
    if (mq.addEventListener) { mq.addEventListener('change', sync); }
    else if (mq.addListener) { mq.addListener(sync); }
})();

/* ====================================================================
   FORMS — give a card feed its column labels back (#1289)

   ITS OWN top-level IIFE, for the reason the block above documents.

   Every card feed in this rollout so far has had to drop its column
   labels, because the only pure-CSS way to put one back is
   `td::before { content: "Submissions" }` — a hardcoded English string
   in a product that ships in 24 languages. So the rule became "reading
   order carries the meaning instead", which works when the values are
   self-describing (a name, a date, a status pill) and fails completely
   when they are not.

   The forms list is the case where it fails: two of its eight columns
   are BARE COUNTS, and "New Starter Request / v1 / Active / 7 / 10"
   tells you nothing about what 7 and 10 are.

   ⭐ But the labels are already on the page, already translated, in the
   `<thead>` the feed hides. So copy them onto the cells as a data
   attribute and let CSS print them with `attr()`. Zero invented
   strings, zero new locale keys, and it works for any table in any
   module — the same trick as harvesting `common.back` from a locale
   that already had the word, one level up.

   Desktop is untouched: the attribute is inert without the @media rule
   that prints it, and `thead` is only hidden below 768px.
   ==================================================================== */
(function () {
    var mq = window.matchMedia('(max-width: 768px)');

    /* Which columns get a label, per table. Deliberately a LIST rather
       than "all of them": a card whose every line is prefixed reads like
       a spreadsheet, and most of these columns are self-describing. Only
       the ones that are meaningless bare want one.

       Indexes are into the header row, zero-based:
         3 = the field count, 4 = the submission count. */
    var FEEDS = [
        { table: '#formsTable', columns: [3, 4] },

        /* ---- Tickets subsections (LAYER 38, #17xx) ----
           Two feeds, and in both cases the columns that cannot speak for
           themselves are the NAMES and the bare words.

           Triage: sender is an email and announces itself; subject is the
           headline. Domain ("acme.co.uk"), mailbox (a NAME sitting right
           under a person's name) and received (a bare date) do not. */
        { table: 'body[data-mobile-page="tickets-triage"] table.triage',
          columns: [1, 3, 4] },          /* domain, mailbox, received */

        /* Activity: from is an email, subject is the headline, and the
           datetime leads the card so it reads as the timestamp it is.
           Mailbox is the second name on the card; action ("Ignored",
           "Created") and reason are bare words that could be anything. */
        { table: 'body[data-mobile-page="tickets-activity"] .activity-main table',
          columns: [1, 4, 5] },          /* mailbox, action, reason */
        /* ---- Contracts (LAYER 28c, #1362) ----
           Six card feeds, and the list below is the whole argument for §21
           existing. Under §11 alone a seven-column contracts list was a
           marginal call and an EIGHT-column RFP list was not a feed at all;
           the only objection in both cases was that some columns cannot
           speak for themselves. These are those columns and no others.

           ⚠️ Two names in a row is the commonest case here, and it is not
           obvious from a column count. The contracts list puts Supplier
           beside Owner — a company and a person, both rendered as plain
           text — and the suppliers list puts Legal name beside Trading
           name, which are two names for the SAME organisation. Unlabelled,
           the second of each pair is unreadable. */
        { table: 'body[data-mobile-page="contracts-list"] .section-card table',
          columns: [2, 3, 4] },          /* supplier, owner, end date */
        { table: 'body[data-mobile-page="contracts-contacts"] .section-card table',
          columns: [4] },                /* supplier — an email and a mobile
                                            announce themselves by shape; a
                                            company name after a person's
                                            name does not */
        { table: 'body[data-mobile-page="contracts-suppliers"] .section-card table',
          columns: [1, 2, 4] },          /* trading name, type, city */
        { table: 'body[data-mobile-page="rfp-list"] .section-card table',
          columns: [2, 3, 4, 5, 6] },    /* three bare counts (docs, reqs,
                                            suppliers) and TWO bare dates —
                                            created and updated are
                                            indistinguishable side by side */
        { table: 'body[data-mobile-page="rfp-documents"] .page-wrap table',
          columns: [1, 4, 5] },          /* department, requirement count,
                                            uploaded. NOT size: "1.2 MB"
                                            says what it is */
        { table: 'body[data-mobile-page="rfp-extracted"] .page-wrap table',
          columns: [3] },                /* confidence. A bare "87%" is
                                            §21's own example of a figure
                                            that means nothing alone, while
                                            Department and Type read as the
                                            tags they are */

        /* ---- LMS (LAYER 29b, #1392; progress added #1401) ----
           FOUR feeds on one console, told apart by the tbody ids the page
           already gives them. Progress was a scroller until Ed asked for no
           sideways scrolling — see the note in mobile.css, and note it is by
           some way the hungriest for labels here: seven columns, of which two
           are names side by side and two are dates side by side. */
        { table: 'body[data-mobile-module="lms"] .lms-table:has(#coursesBody)',
          columns: [2] },                /* uploaded. A bare date. The version
                                            column beside it is a badge
                                            reading "Authored" or "SCORM 2004",
                                            which says what it is */
        { table: 'body[data-mobile-module="lms"] .lms-table:has(#groupsBody)',
          columns: [2] },                /* member count — a bare number */
        { table: 'body[data-mobile-module="lms"] .lms-table:has(#assignmentsBody)',
          columns: [1, 2, 3] },          /* group, deadline, assigned by.
                                            Course and Group are TWO NAMES
                                            side by side and "assigned by" a
                                            third — the contracts round's
                                            finding that a pair of names is
                                            unreadable unlabelled, whatever
                                            the column count says */
        { table: 'body[data-mobile-module="lms"] .lms-table:has(#progressBody)',
          columns: [1, 2, 4, 5, 6] }     /* course, group, score, deadline,
                                            last access. The analyst is the
                                            card's heading and the status is a
                                            pill, so those two speak for
                                            themselves; the other five are two
                                            names, a bare number and two dates
                                            — nothing a reader can place once
                                            the header row is gone */,
        /* ---- PROCESS MAPPER settings (LAYER 30e, #1415) ----
           Shape · Name · Colour · Order · Active · Actions. The swatch and
           the name speak for themselves; a bare `10` and a bare `Yes` do
           not, and the colour is a hex code that could be anything. */
        { table: 'body[data-mobile-module="process-mapper"] table:has(#pmsRows)',
          columns: [2, 3, 4] },

        /* ---- WORKFLOW (LAYER 32e / 32f, #1469) ----
           The list: Name · Trigger · Actions · Last run · Status · actions.
           Only two need a label. The Actions cell renders "3 runs", which
           says what it is, and Status is a pill — labelling either would be
           the spreadsheet effect §21 warns about, where every line is
           prefixed and the card stops reading like a card. */
        { table: 'body[data-mobile-page="wf-list"] table',
          columns: [1, 3] },             /* trigger — a bare `ticket.created`
                                            in a code font — and last run,
                                            which is a bare date AND is empty
                                            on a workflow that has never run,
                                            so the harvester's blank-cell
                                            guard is doing real work here */

        /* The execution log: Status · Workflow · Trigger · When · Took ·
           Detail. Three labels: the trigger slug again, a bare date, and a
           bare duration sitting directly beside that date — the pair §21
           exists for, since neither says which of the two it is. */
        { table: 'body[data-mobile-page="wf-executions"] table',
          columns: [2, 3, 4] },

        /* ---- SYSTEM: webhook deliveries (LAYER 33b, #1471) ----
           Nine columns, and SIX of them need a label — which is a lot, and
           is right: When, Format, URL, Attempts, Last code and Next retry
           are every one of them a bare value (a date, a one-word preset, a
           bare hostname, "1/5", "200", another date). Only three speak for
           themselves — the workflow name is the card's heading, the status
           is a pill and the actions are buttons.

           ⚠️ `table.wh` and not `table`, because the same page carries two
           `table.mini` summaries which stay tables: three columns of
           figures you genuinely do read down, and they already fit. */
        { table: 'body[data-mobile-page="webhooks"] table.wh',
          columns: [0, 2, 3, 5, 6, 7] },

        /* ---- REPORTING: system logs (LAYER 35e, #1482) ----
           🔴 THE FIRST TWO FEEDS WHOSE TABLE DOES NOT EXIST AT LOAD. Both
           log tabs render their whole `<table>` into `#logsTableContainer`
           from a fetch, so `querySelector` at load finds nothing — see the
           `watch` note where the observer is set up. Same for the Intune
           drill-down below.

           ⚠️ And they are two DIFFERENT tables sharing one class in one
           container, told apart by the `data-log-type` their own renderers
           now stamp: a selector had no other way to know which was on
           screen, and they do not want the same columns labelled.

           Login attempts — Date/time · Username · Status · IP · User agent.
           The username is the card's heading and the status is a pill, so
           the other three take labels: two of them are a bare timestamp and
           a bare dotted-quad sitting one above the other, and the third is
           a user agent, which without its heading is just a long string. */
        { table: 'body[data-mobile-page="rep-logs"] .logs-table[data-log-type="login"]',
          columns: [0, 3, 4],
          watch: '#logsTableContainer' },

        /* Email import — Date/time · From · Subject · Type · Attachments.
           Only two. The subject leads, the type is a pill, and From renders
           a name above an address, which says what it is. A bare date does
           not, and neither does a bare "None" under it — which is the
           attachments cell when there were none, and §21's own case. */
        { table: 'body[data-mobile-page="rep-logs"] .logs-table[data-log-type="email"]',
          columns: [0, 4],
          watch: '#logsTableContainer' },

        /* Background jobs (#182) — two more tables in the same container.
           Health: Job · Health · Last scheduled run · Last run · Expected · (Edit).
           The job (with what stops without it) leads and the health pill and
           its problems read on their own; the two times and the interval are
           bare values that need their headings. */
        { table: 'body[data-mobile-page="rep-logs"] .logs-table[data-log-type="jobs"]',
          columns: [2, 3, 4],
          watch: '#logsTableContainer' },

        /* Run history: Started · Job · Started by · Outcome · Took · Summary.
           The job and the outcome pill say what they are; a bare time, a bare
           "Schedule (command line)" and a bare "12 ms" do not. */
        { table: 'body[data-mobile-page="rep-logs"] .logs-table[data-log-type="job-runs"]',
          columns: [0, 2, 4],
          watch: '#logsTableContainer' },

        /* ---- REPORTING: the Intune drill-down (LAYER 35j, #1482) ----
           Device · User · OS · Compliance · Encrypted · Last sync. The
           device name is the heading and compliance is a pill; the other
           four are a bare person's name, a bare version string, a bare
           "Yes"/"No" and a bare date. Encrypted is the clearest example in
           the rollout of a cell that is meaningless without its heading —
           "Yes" on its own line answers a question the card never asked. */
        { table: 'body[data-mobile-page="rep-intune"] .drill-body table',
          columns: [1, 2, 4, 5],
          watch: '#drillBody' },

        /* ---- SYSTEM WIKI (LAYER 36, #1487) ----
           ⭐ NO `watch` ON ANY OF THESE THREE, and the difference from the
           Reporting entries above is worth being precise about, because
           getting it wrong is silent either way. Reporting's renderers
           replace their CONTAINER's innerHTML, so the `<table>` itself does
           not exist at load and the observer has to be given a box that
           does. The wiki's three tables are STATIC markup — `<table
           class="file-table">` with a `<tbody id="fileTableBody">` inside —
           and only the tbody's contents are replaced. The default (observe
           the table, subtree) therefore already sees every re-render.

           🔴 The first draft added `watch: '#tablesBody'` anyway. That id
           does not exist — it is `#tableBody`, singular — and a `watch`
           that resolves to null drops the feed from `watched` entirely, so
           the labels would have been applied once at load, against the
           loading row, and never again. A whole entry with precisely zero
           visible effect, which is LAYER 33b's `#deliveries` mistake for
           the second time. **Read the markup for the selector.**

           The file list — File · Type · Lines · Functions · Description.
           The file name is the card's heading, the type is a badge and the
           description is a whole sentence that does not need telling what
           it is. The two in the middle are bare numbers sitting next to
           each other, which is §21's own case: `1,284` and `17` say
           nothing about which is lines and which is functions. */
        { table: 'body[data-mobile-page="wiki-browse"] .file-table',
          columns: [2, 3] },

        /* Database tables — Name · Files · Total refs · SELECT · INSERT ·
           UPDATE · DELETE · JOIN. **Seven of eight**, which is the most
           this list has ever needed and is right: every column but the
           table's own name is a bare count, and `tickets / 96 / 412 / 268 /
           21 / 94 / 6 / 23` is unreadable without them. The colour on each
           operation badge distinguishes them for anyone who can see it;
           the label is what makes that true for everyone else. */
        { table: 'body[data-mobile-page="wiki-tables"] .tables-table',
          columns: [1, 2, 3, 4, 5, 6, 7] },

        /* Scan history — Date · Status · Duration · Files · Functions ·
           Classes · Scanned by. Four labels: the date leads, the status is
           a badge and the person's name reads as one, but a duration and
           three counts in a row are four bare figures.
           ⚠️ This table arrives with `thead { display: none }` ALREADY
           applied, from LAYER 15b's Assets card feed — `.history-table` is
           unscoped there (§15). The heading text is still in the DOM, which
           is all the harvester needs, and is exactly why hiding a head is
           not the same as removing it. */
        { table: 'body[data-mobile-page="wiki-scan"] .history-table',
          columns: [2, 3, 4, 5] },

        /* ---- Domains (LAYER 41) ----
           Register: the name, status and grade speak for themselves; the
           expiry countdown, renewal mode, registrar, protection, certificate
           and owner do not. The table is in the markup and only its tbody is
           replaced, so watching the table is enough. */
        { table: 'body[data-mobile-page="domains-register"] #domTable',
          columns: [3, 4, 5, 7, 8, 9] },
        /* Accounts: everything after the account's own name - a reference, a
           person, a bare domain count and a date mean nothing alone. */
        { table: 'body[data-mobile-page="domains-accounts"] .dom-table',
          columns: [1, 2, 3, 4, 5, 6] },

        /* ---- Assets > Users (LAYER 43c) ----
           A person's equipment: serial, asset tag and the date it was
           issued are three bare values side by side - two codes that look
           alike and a date that could mean anything. The table is rebuilt
           with the whole detail pane, so it does not exist at load: watch
           the pane. */
        { table: 'body[data-mobile-page="assets-users"] .au-table',
          columns: [3, 4, 5], watch: '#auDetail' },

        /* ---- LMS -> Tests (LAYER 29t) ----
           All three tables are built whole by lms-tests.js into a container,
           so each watches its container (the Reporting rule above).
           Tests: two bare counts - questions and candidates. */
        { table: 'body[data-mobile-page="lms-tests"] #testsList .lms-table',
          columns: [2, 3], watch: '#testsList' },
        /* Candidates, all tests: the test name (a second name under a
           person's), a bare score and two bare dates - sent and finished,
           which are indistinguishable unlabelled. Status is a pill. */
        { table: 'body[data-mobile-page="lms-tests"] #candList .lms-table',
          columns: [1, 3, 4, 5], watch: '#candList' },
        /* The same table in the builder, one test so no Test column. */
        { table: 'body[data-mobile-page="lms-tests-edit"] #sittings .lms-table',
          columns: [2, 3, 4], watch: '#sittings' }
    ];

    /**
     * Copies a table's header text onto the chosen columns' cells as data-mobile-label so the phone card
     * feed can print column labels, skipping empty cells and short placeholder rows.
     */
    function labelCardFeed(table, columns) {
        var head = table.tHead;
        if (!head || !head.rows.length) return;
        var headCells = head.rows[0].cells;
        var body = table.tBodies[0];
        if (!body) return;

        for (var r = 0; r < body.rows.length; r++) {
            var row = body.rows[r];
            for (var c = 0; c < columns.length; c++) {
                var i = columns[c];
                var cell = row.cells[i];
                if (!cell || !headCells[i]) continue;
                // ⚠️ The empty / loading / error row is a single
                // `<td colspan="8">`, so row.cells[3] on it is undefined
                // — but a two-cell variant would put the label on the
                // wrong thing. Skip any row that is not the full width.
                if (row.cells.length !== headCells.length) continue;

                // 🔴 An EMPTY cell must not be labelled. A progress row for
                // someone who has not started has no score, no deadline and
                // no last access, and a label on nothing renders as the word
                // "Score" followed by silence — a heading for a fact that is
                // not there. Every feed before this one happened to have no
                // empty labelled columns, which is why it never showed.
                if (!(cell.textContent || '').trim()) {
                    cell.removeAttribute('data-mobile-label');
                    continue;
                }

                // The header carries a sort-arrow span; take the text
                // nodes only so the arrow glyphs do not come with it.
                var text = '';
                var kids = headCells[i].childNodes;
                for (var k = 0; k < kids.length; k++) {
                    if (kids[k].nodeType === 3) text += kids[k].nodeValue;
                }
                text = text.replace(/\s+/g, ' ').trim();
                if (!text) continue;
                cell.setAttribute('data-mobile-label', text);
            }
        }
    }

    /** Labels every configured card-feed table on the page at phone width. */
    function apply() {
        if (!mq.matches) return;
        for (var i = 0; i < FEEDS.length; i++) {
            var t = document.querySelector(FEEDS[i].table);
            if (t) labelCardFeed(t, FEEDS[i].columns);
        }
    }

    // The list is re-rendered by the page's own renderForms() on load,
    // on search and on every sort, and it replaces the tbody's innerHTML
    // — so a one-shot pass at load would be undone by the first fetch
    // that resolves after it. Observing the table is cheaper and safer
    // than wrapping four call sites, and it cannot get out of step with
    // a renderer this file does not own.
    // 🔴 Observe the STABLE ANCESTOR, not the table, wherever the page names
    // one. Every feed up to LAYER 33 shipped its `<table>` in the markup and
    // filled the tbody from a fetch, so watching the table itself was both
    // correct and the tightest scope available. Reporting breaks that: both
    // log tabs and the Intune drill-down replace their container's entire
    // innerHTML, table and all, so at load `querySelector(FEEDS[i].table)`
    // finds nothing, `watched` comes out empty and this whole IIFE returns
    // before it has done anything — a feed that renders correctly forever
    // and never once gets a label, with nothing anywhere to say why.
    // `watch` names the box that IS there at load; without one the behaviour
    // is exactly as before.
    var watched = [];
    for (var i = 0; i < FEEDS.length; i++) {
        var el = FEEDS[i].watch ? document.querySelector(FEEDS[i].watch)
                                : document.querySelector(FEEDS[i].table);
        if (el && watched.indexOf(el) === -1) watched.push(el);
    }
    if (!watched.length) return;              // not a page with a labelled feed

    if (window.MutationObserver) {
        var obs = new MutationObserver(function () { apply(); });
        for (var j = 0; j < watched.length; j++) {
            obs.observe(watched[j], { childList: true, subtree: true });
        }
    }

    apply();
    if (mq.addEventListener) { mq.addEventListener('change', apply); }
    else if (mq.addListener) { mq.addListener(apply); }
})();

/* ====================================================================
   FORMS EDITOR — the four inspection tools join Save and Cancel in one
   bottom action bar, with a "…" overflow  (#1290, Ed's request)

   ITS OWN top-level IIFE, for the reason the blocks above document.

   On desktop the editor has two groups of controls: AI Assist / Versions
   / Save as new version / Properties in the top toolbar, and Cancel /
   Save in a sticky footer. That is a sound desktop split — inspection at
   the top, completion at the bottom. On a phone LAYER 27g stacked the
   top four into four full-width rows, which spent ~150px before a single
   form field. Ed asked for the tickets treatment instead: one row of
   icons at the bottom, and a "…" for whatever will not fit.

   What this does, and only when `mq.matches`:
     1. wraps each button's bare label text in a `.fm-label` span, so CSS
        can hide it on the bar and show it again in the overflow panel;
     2. moves the four toolbar buttons into the footer, before Save;
     3. measures, and pushes whatever does not fit into a
        `.mobile-more-panel` behind a "…" — LAYER 5's own class;
     4. puts every one of them back where it came from if the viewport
        goes wide again.

   Desktop is untouched: nothing runs, and step 4 makes a mid-session
   resize back to desktop exact rather than approximately right.
   ==================================================================== */
(function () {
    var mq = window.matchMedia('(max-width: 768px)');

    var footer = document.querySelector('.forms-edit-page .editor-footer');
    var toolbarActions = document.querySelector('.forms-edit-page .editor-toolbar-actions');
    if (!footer || !toolbarActions) return;          // not the form builder

    var saveBtn = footer.querySelector('.save-btn');

    // The four, in the order Ed asked for them. Each is looked up rather
    // than taken as "every child", because the toolbar also holds the
    // versions dropdown, which travels with its wrapper and must not be
    // treated as a button in its own right.
    var MOVERS = ['.btn-ai-assist', '#versionsWrap', '#newVersionBtn', '#propertiesBtn'];

    var moved = [];          // { el, parent, next } so the move is reversible

    // ---- 1. the label ---------------------------------------------------
    // ⚠️ These buttons carry their label as a BARE TEXT NODE beside an
    // <svg>, so `span:not(.action-btn-icon)` — LAYER 5's way of hiding a
    // label — has nothing to match. Wrap it once, idempotently.
    function wrapLabel(btn) {
        if (!btn || btn.querySelector('.fm-label')) return;
        var kids = Array.prototype.slice.call(btn.childNodes);
        var span = null;
        kids.forEach(function (n) {
            if (n.nodeType !== 3 || !n.nodeValue.trim()) return;
            if (!span) {
                span = document.createElement('span');
                span.className = 'fm-label';
                btn.insertBefore(span, n);
            }
            span.appendChild(n);          // moves the text node into the span
        });
        // Keep the accessible name intact: the label is now hidden by CSS on
        // the bar, so a button with no title would be an unlabelled icon.
        if (span && !btn.getAttribute('aria-label')) {
            btn.setAttribute('aria-label', span.textContent.trim());
        }
    }

    // ---- 3. the overflow -------------------------------------------------
    /** Removes the Forms editor footer's "…" overflow, putting its buttons back on the bar first. */
    function clearOverflow() {
        var panel = footer.querySelector('.mobile-more-panel');
        var btn = footer.querySelector('.mobile-more-btn');
        if (panel) {
            // Put its contents back on the bar before removing it, or they
            // would be destroyed along with it.
            while (panel.firstChild) footer.insertBefore(panel.firstChild, panel);
            panel.parentNode.removeChild(panel);
        }
        if (btn) btn.parentNode.removeChild(btn);
    }

    /**
     * Measures the Forms editor footer and moves whichever visible buttons do not fit into a "…"
     * overflow panel, always keeping Save on the bar.
     */
    function buildOverflow() {
        clearOverflow();

        // Only VISIBLE controls count. Versions is hidden for a brand-new
        // form and Save as new version for a frozen snapshot, and a hidden
        // button must not push a visible one into the overflow.
        var items = Array.prototype.filter.call(footer.children, function (el) {
            return el.offsetParent !== null && !el.classList.contains('mobile-more-panel');
        });
        if (items.length < 2) return;

        // Measure rather than assume a count: the bar's capacity depends on
        // the screen, and how many controls are showing depends on the form.
        var style = window.getComputedStyle(footer);
        var avail = footer.clientWidth
            - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
        var gap = parseFloat(style.columnGap || style.gap) || 6;

        var used = 0, overflow = [];
        for (var i = 0; i < items.length; i++) {
            var w = items[i].getBoundingClientRect().width;
            var next = used + (used ? gap : 0) + w;
            // Reserve room for the "…" itself from the moment one is needed.
            var budget = (i === items.length - 1 && !overflow.length) ? avail : avail - (46 + gap);
            if (next > budget && items[i] !== saveBtn) {
                overflow.push(items[i]);
            } else {
                used = next;
            }
        }
        if (!overflow.length) return;      // everything fits — no "…" at all

        var panel = document.createElement('div');
        panel.className = 'mobile-more-panel';
        // ⚠️ Inline `display:none`. mobile.css is @media-only, so it cannot
        // give an injected node a desktop default — the documented trap.
        panel.style.display = 'none';

        var moreBtn = document.createElement('button');
        moreBtn.type = 'button';
        moreBtn.className = 'btn btn-secondary mobile-more-btn';
        moreBtn.innerHTML = '<span class="action-btn-icon">⋯</span>';
        // English, deliberately: LAYER 5's tickets bar labels its own "…" the
        // same way, there is no translated "More" anywhere in lang/ to
        // harvest, and inventing a key here would put ONE English string in
        // 23 locale files. Matching the existing button keeps it to one thing
        // to fix if a key is ever added. It is an aria-label, never rendered.
        moreBtn.setAttribute('aria-label', 'More actions');
        moreBtn.title = 'More actions';
        moreBtn.addEventListener('click', function (e) {
            e.stopPropagation();
            panel.style.display = (panel.style.display === 'none') ? 'flex' : 'none';
        });

        overflow.forEach(function (el) {
            el.addEventListener('click', function () { panel.style.display = 'none'; });
            panel.appendChild(el);
        });

        // Before Save, so Save stays the rightmost thing on the bar.
        footer.insertBefore(moreBtn, saveBtn || null);
        footer.appendChild(panel);
    }

    // ⚠️ LAYER 5's tap-outside-to-close handler lives in the main IIFE,
    // which returns early on any page without an .email-list-container. It
    // never runs here, so this block needs its own — the failure would have
    // been silent, the panel opening happily and never closing.
    document.addEventListener('click', function (e) {
        if (!mq.matches || !e.target.closest) return;
        var panel = footer.querySelector('.mobile-more-panel');
        if (!panel || panel.style.display === 'none') return;
        if (e.target.closest('.mobile-more-panel') || e.target.closest('.mobile-more-btn')) return;
        panel.style.display = 'none';
    });

    // ---- 2 & 4. move in, and put back ------------------------------------
    // ⚠️ Cancel is the ONE control here with no <svg> — it is a plain
    // `<button>Cancel</button>` — so hiding its label leaves an empty grey
    // rectangle on the bar. It looked like a broken button, because that is
    // exactly what it was. Anything without an icon gets one.
    // 🔑 The general rule: **before hiding a label, check every button
    // actually has something left to show.**
    var GLYPHS = { cancelEdit: '✕' };          // ✕
    /**
     * Gives a Forms editor footer button with no SVG (Cancel) a text glyph so it is not left blank once
     * its label is hidden.
     */
    function ensureIcon(btn) {
        if (!btn || btn.querySelector('svg') || btn.querySelector('.fm-glyph')) return;
        var on = btn.getAttribute('onclick') || '';
        var glyph = null;
        Object.keys(GLYPHS).forEach(function (fn) { if (on.indexOf(fn) === 0) glyph = GLYPHS[fn]; });
        if (!glyph) return;
        var s = document.createElement('span');
        s.className = 'fm-glyph';
        s.textContent = glyph;
        btn.insertBefore(s, btn.firstChild);
    }

    /**
     * Moves the Forms editor's toolbar buttons into the footer before Cancel, in order, wrapping their
     * labels and adding missing icons.
     */
    function moveIn() {
        // The first original child is Cancel; everything moved in goes BEFORE
        // it, in the order MOVERS lists, so the bar reads left to right the
        // way Ed asked for it. Inserting each at `firstChild` instead — which
        // is what the first version did — silently REVERSES the list.
        var anchor = footer.firstElementChild;
        MOVERS.forEach(function (sel) {
            var el = document.querySelector('.forms-edit-page ' + sel);
            if (!el || el.parentNode === footer) return;
            moved.push({ el: el, parent: el.parentNode, next: el.nextSibling });
            wrapLabel(el.classList.contains('versions-wrap') ? el.querySelector('.btn') : el);
            footer.insertBefore(el, anchor);
        });
        // Cancel and Save carry labels too, and Save's accent is what
        // identifies it once the bar is icons.
        Array.prototype.forEach.call(footer.querySelectorAll('.btn'), function (b) {
            wrapLabel(b);
            ensureIcon(b);
        });
    }

    /** Puts the moved Forms editor toolbar buttons back where they came from and removes the overflow. */
    function moveOut() {
        clearOverflow();
        moved.forEach(function (m) {
            if (m.next && m.next.parentNode === m.parent) m.parent.insertBefore(m.el, m.next);
            else m.parent.appendChild(m.el);
        });
        moved = [];
        // The .fm-label spans are left in place deliberately: they are inert
        // (the hiding rule is inside the @media block) and removing them
        // would mean unwrapping text nodes the page's own renderer may since
        // have replaced.
    }

    /** Moves the Forms editor toolbar into the footer bar at phone width, or back out again on desktop. */
    function sync() {
        if (mq.matches) {
            if (!moved.length) moveIn();
            buildOverflow();
        } else if (moved.length) {
            moveOut();
        }
    }

    sync();
    if (mq.addEventListener) { mq.addEventListener('change', sync); }
    else if (mq.addListener) { mq.addListener(sync); }

    // The Versions and Save-as-new-version buttons are shown/hidden by the
    // page's own JS once the form has loaded, which changes how many controls
    // the bar is carrying. Re-measure when that happens rather than guessing
    // at load time, when both are still hidden.
    if (window.MutationObserver) {
        var reflow = null;
        new MutationObserver(function () {
            if (!mq.matches || reflow) return;
            reflow = setTimeout(function () { reflow = null; buildOverflow(); }, 60);
        }).observe(footer, { attributes: true, attributeFilter: ['style'], subtree: true });
    }
})();

/* ====================================================================
   CONTRACTS — name the icon-only actions in the bottom bar  (#1369)

   ITS OWN top-level IIFE, for the reason the blocks above document.

   LAYER 28j turns a contract's five actions into an icon bar pinned to
   the bottom of the screen and hides their text labels. `display: none`
   takes an element out of the ACCESSIBILITY TREE as well as off the
   screen, so at that point the buttons have no accessible name at all —
   five unlabelled controls to a screen reader.

   A `title` restores it, and this is where it belongs rather than in
   view.php's markup. It was in the markup first, and that put a hover
   tooltip on five desktop buttons that never had one — a small thing,
   but the rollout's one hard rule is that mobile work changes NOTHING on
   a desktop, and "small" is how a rule stops being a rule. Ed's point,
   and it is a good one: anything that leaks doubles the surface he has
   to re-check.

   ⭐ The label is harvested from the button's own `.cv-act-label`, so
   there are no invented strings and it is correct in all 24 locales —
   the same trick LAYER 27c uses to give a card feed its column headings
   back from the table's own <thead>.

   The card is rendered by view.php's own renderContract() after a fetch,
   and re-rendered whenever the contract is reloaded, so this observes the
   container rather than wrapping a function it does not own — the reason
   27c gives for preferring a MutationObserver to four wraps.
   ==================================================================== */
(function () {
    var host = document.getElementById('contractCard');
    if (!host) return;                       // not the contract detail page

    var mq = window.matchMedia('(max-width: 768px)');

    /** Gives each icon-only Contracts detail action button a title taken from its own label, at phone width only. */
    function apply() {
        if (!mq.matches) return;             // desktop: never write the attribute
        var btns = host.querySelectorAll('.contract-card-header .actions .btn');
        for (var i = 0; i < btns.length; i++) {
            if (btns[i].getAttribute('title')) continue;
            var label = btns[i].querySelector('.cv-act-label');
            var text  = label ? (label.textContent || '').replace(/\s+/g, ' ').trim() : '';
            if (text) btns[i].setAttribute('title', text);
        }
    }

    /* ⚠️ And take it away again when the viewport leaves mobile, so a
       desktop browser dragged wide is left exactly as it would have been
       had it never been narrow. The Calendar round set the precedent for
       restoring rather than one-way conversion (LAYER 16). It also means
       the desktop control can assert `[title]` finds nothing here, which
       is a stronger check than asserting a tooltip does not show. */
    function clear() {
        if (mq.matches) return;
        var btns = host.querySelectorAll('.contract-card-header .actions .btn[title]');
        for (var i = 0; i < btns.length; i++) {
            if (btns[i].querySelector('.cv-act-label')) btns[i].removeAttribute('title');
        }
    }

    if (window.MutationObserver) {
        new MutationObserver(function () { apply(); }).observe(host, { childList: true, subtree: true });
    }

    apply();
    /** Re-applies or clears the Contracts action button titles when the viewport crosses the phone breakpoint. */
    var onChange = function () { apply(); clear(); };
    if (mq.addEventListener) { mq.addEventListener('change', onChange); }
    else if (mq.addListener) { mq.addListener(onChange); }
})();

/* ====================================================================
   CONTRACTS — Overview / directory on the suppliers and contacts
   screens  (#1377, Ed's request; round 2 moved the switch to the shared
   task bar, the search to the top, and made the figures tappable - see
   the note inside the IIFE)

   ITS OWN top-level IIFE, for the reason the blocks above document.

   > "for suppliers and contacts screen I want there to be a dashboard
   >  view which has the key info and also a directory view which uses
   >  the full screen and has a search bar sticky at the bottom which
   >  searches just suppliers or just contacts."

   Two views over the same page, toggled by a two-button switch:

     OVERVIEW  — the figures at the top and the list below them, i.e.
                 what the page already was. The default, because
                 landing on a screen should tell you where you are.
     DIRECTORY — the strip goes, the list gets the whole screen, and a
                 search bar sits along the bottom filtering that page's
                 records and nothing else.

   ⭐ ZERO NEW TRANSLATION KEYS, and the labels came out better for it.
   The obvious pair is "Dashboard / Directory", neither of which exists
   in the locale files and both of which would have meant a fan-out to
   24 languages. What DOES exist is `contracts.list.overview` and the
   nav labels — so the switch reads **Overview | Suppliers** on one page
   and **Overview | Contacts** on the other, which names the thing you
   are about to browse instead of describing the layout. Same trick as
   the Calendar round, which shipped its agenda with no new keys at all.

   🔑 INJECTED, not shipped in the markup. Both pages would otherwise
   need the switch, the search bar and a `display: none` for each — and
   the hidden-at-source rule (§25) only pays for itself when the desktop
   NEEDS the element. Here it never does, so nothing is added to the
   page at all and there is no desktop render to re-check.
   ==================================================================== */
(function () {
    /* Mobile polish round 2 (Ed, 2026-12-30: "In contracts->suppliers there is
       no task bar and also you can't scroll or tap on any of the numbers"):
         - Overview / Suppliers (or Contacts) are the SHARED task bar at the
           bottom, not a switch across the top;
         - the search is a quick search box at the top of the list (Style
           Guide rule 9) - it was a bar pinned to the bottom (#1377, before
           rule 9), standing where every other module has its task bar;
         - each figure is TAPPABLE on a phone: it opens the list filtered to
           that group and status, with a chip saying so (x clears it), and
           "All" opens the whole list. The Overview shows only the figures
           (Ed, polish pass 2), so the figures had to lead somewhere.
       group/status: the cells a figure counts. A figure's words are the
       cell's words, except the "none" groups (Uncategorised, No status, No
       supplier), whose rows show "-". */
    var PAGES = {
        'contracts-suppliers': { list: 'suppliersList', label: 'contracts.nav.suppliers',
            group: 2, groupNone: 'contracts.suppliers.uncategorised',
            status: 3, statusNone: 'contracts.suppliers.no_status' },
        'contracts-contacts':  { list: 'contactsList',  label: 'contracts.nav.contacts',
            group: 4, groupNone: 'contracts.list.no_supplier',
            status: 5, statusNone: null }
    };

    var cfg = PAGES[document.body.getAttribute('data-mobile-page')];
    if (!cfg) return;                                   // not one of the two pages

    var tbody = document.getElementById(cfg.list);
    var main  = document.querySelector('.contracts-main');
    var side  = document.querySelector('.contracts-sidebar');
    if (!tbody || !main) return;

    var mq = window.matchMedia('(max-width: 768px)');

    /**
     * Translates a key for the Contracts suppliers/contacts phone views, falling back to the given
     * English when the key is missing.
     */
    function t(key, fallback) {
        if (typeof window.t !== 'function') return fallback;
        var got = window.t(key);
        return (got && got !== key) ? got : fallback;
    }
    function svg(p) {
        return '<svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + p + '</svg>';
    }

    /* ---- the task bar (the shared one's classes - a div, never a nav:
       style.css gives nav a display that beats [hidden], Code traps) ---- */
    var bar = document.createElement('div');
    bar.setAttribute('role', 'toolbar');
    bar.className = 'mobile-taskbar mobile-taskbar-shared';
    bar.hidden = true;
    function addBtn(icon, label, fn) {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'mobile-taskbar-btn';
        b.setAttribute('aria-label', label);
        b.innerHTML = svg(icon) + '<span class="mobile-taskbar-label"></span>';
        b.querySelector('.mobile-taskbar-label').textContent = label;
        b.addEventListener('click', fn);
        bar.appendChild(b);
        return b;
    }
    var bOverview = addBtn('<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>',
        t('contracts.list.overview', 'Overview'), function () { setView('overview'); });
    var bDirectory = addBtn('<line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><circle cx="4" cy="6" r="1"/><circle cx="4" cy="12" r="1"/><circle cx="4" cy="18" r="1"/>',
        t(cfg.label, 'Directory'), function () { setView('directory'); });
    document.body.appendChild(bar);

    /* ---- the quick search box, and the chip of a tapped figure ---- */
    var qs = document.createElement('div');
    qs.className = 'm-quick-search con-qs';
    qs.hidden = true;
    var input = document.createElement('input');
    input.type = 'search';
    input.setAttribute('autocomplete', 'off');
    input.placeholder = t('common.search', 'Search');
    input.setAttribute('aria-label', bDirectory.getAttribute('aria-label') + ' - ' + input.placeholder);
    qs.appendChild(input);
    /* New, beside the search box (Style Guide rule 2, People's shape): the
       page's "+ Add" link lives in a sidebar section hidden on a phone, and
       this page has no action row - so a phone could not add one at all. */
    var addLink = document.querySelector('.contracts-sidebar .sidebar-add-btn');
    if (addLink) {
        var nb = document.createElement('button');
        nb.type = 'button';
        nb.className = 'btn btn-primary con-qs-new';
        nb.textContent = t('common.action_row.new', 'New');
        nb.setAttribute('title', (addLink.textContent || '').replace(/^\s*\+\s*/, '').trim());
        nb.addEventListener('click', function () { addLink.click(); });
        qs.appendChild(nb);
    }
    var chip = document.createElement('button');
    chip.type = 'button';
    chip.className = 'con-fig-chip';
    chip.hidden = true;
    qs.appendChild(chip);
    main.insertBefore(qs, main.firstChild);

    /* ---- filtering -------------------------------------------------
       Reads the rendered rows rather than the data behind them, so it
       cannot get out of step with renderSuppliers()/renderContacts(). */
    var empty = null;
    var fig = null;                     // { group, status, text } of a tapped figure

    /** Tells a real Contracts supplier or contact row from the single-cell loading, empty or error row. */
    function rowIsRecord(tr) {
        // ⚠️ The loading / empty / error row is a single `<td colspan>`; hiding
        // it would leave a blank panel instead of the page's own message.
        return tr.cells.length > 1;
    }
    function cellIs(tr, col, word, noneKey) {
        var c = tr.cells[col];
        var v = c ? (c.textContent || '').trim() : '';
        if (v === word) return true;
        return v === '-' && !!noneKey && word === t(noneKey, '');
    }

    /** Filters the list by the search words and the tapped figure, with a no-results line. */
    function filter() {
        var q = (input.value || '').trim().toLowerCase();
        var rows = tbody.rows, shown = 0, any = false;
        for (var i = 0; i < rows.length; i++) {
            if (!rowIsRecord(rows[i])) continue;
            any = true;
            var hit = !q || (rows[i].textContent || '').toLowerCase().indexOf(q) !== -1;
            if (hit && fig) hit = cellIs(rows[i], cfg.group, fig.group, cfg.groupNone)
                               && cellIs(rows[i], cfg.status, fig.status, cfg.statusNone);
            rows[i].style.display = hit ? '' : 'none';
            if (hit) shown++;
        }
        if (!empty) {
            empty = document.createElement('div');
            empty.className = 'con-ds-empty';
            empty.textContent = t('contracts.list.no_results', 'No results found');
            tbody.parentNode.parentNode.appendChild(empty);
        }
        empty.style.display = (any && (q || fig) && shown === 0) ? 'block' : 'none';
    }

    /** Shows every row again and hides the no-results line. */
    function clearFilter() {
        var rows = tbody.rows;
        for (var i = 0; i < rows.length; i++) rows[i].style.display = '';
        if (empty) empty.style.display = 'none';
    }

    function setFig(f) {
        fig = f;
        chip.hidden = !f;
        if (f) chip.textContent = f.text + '  \u00d7';
        if (f) chip.setAttribute('aria-label', f.text + ' - ' + t('common.clear', 'Clear'));
    }
    chip.addEventListener('click', function () { setFig(null); filter(); });

    /* A tap on a figure: delegated, because renderOverview() rebuilds them. */
    if (side) side.addEventListener('click', function (e) {
        if (!mq.matches) return;
        if (e.target.closest('.sidebar-total')) { setFig(null); input.value = ''; setView('directory'); return; }
        var st = e.target.closest('.sidebar-stat');
        if (!st || !side.contains(st)) return;
        var h = st.previousElementSibling;
        while (h && h.tagName !== 'H4') h = h.previousElementSibling;
        var status = ((st.querySelector('span') || {}).textContent || '').trim();
        var group = h ? (h.textContent || '').trim() : '';
        input.value = '';
        setFig({ group: group, status: status, text: group + ' \u00b7 ' + status });
        setView('directory');
    });

    /* ---- view state ------------------------------------------------- */
    function setView(v) {
        document.body.setAttribute('data-contracts-view', v);
        [[bOverview, 'overview'], [bDirectory, 'directory']].forEach(function (p) {
            p[0].classList.toggle('is-on', v === p[1]);
            p[0].setAttribute('aria-pressed', v === p[1] ? 'true' : 'false');
        });
        if (v === 'directory') { filter(); main.scrollTop = 0; }
        else { clearFilter(); }
    }
    input.addEventListener('input', filter);

    /* The list is rebuilt by the page's own renderer after every fetch,
       which would undo the row-level `display` the filter sets. */
    if (window.MutationObserver) {
        new MutationObserver(function () {
            if (mq.matches && document.body.getAttribute('data-contracts-view') === 'directory') filter();
        }).observe(tbody, { childList: true, subtree: true });
    }

    /* ---- and it all goes away above 768px: the body attribute too, or a
       desktop resize would leave the page in a view whose CSS is gone. */
    function syncChrome() {
        var on = mq.matches;
        bar.hidden = !on;
        qs.hidden = !on;
        document.body.classList.toggle('has-polish-taskbar', on);
        if (on) {
            if (!document.body.getAttribute('data-contracts-view')) setView('overview');
        } else {
            document.body.removeAttribute('data-contracts-view');
            setFig(null);
            clearFilter();
        }
    }

    syncChrome();
    if (mq.addEventListener) { mq.addEventListener('change', syncChrome); }
    else if (mq.addListener) { mq.addListener(syncChrome); }
})();

/* ====================================================================
   LMS — give back the two panels lms.css deletes below 900px  (#1392)

   ITS OWN top-level IIFE, for the reason the blocks above document.

   `lms.css` carries a pre-rollout `@media (max-width: 900px)` that sets
   `.lms-editor-side, .lms-native-toc { display: none }`. Those are the
   editor's LESSON LIST (which is also where "Add lesson" lives) and the
   player's TABLE OF CONTENTS — primary navigation in both cases.

   LAYER 29d brings them back as a slide-in sheet. This is the control
   that opens it, and the scrim that closes it.

   ⭐ ZERO NEW TRANSLATION KEYS. The button's label is harvested from the
   panel's own heading — the editor's side panel is headed "Lessons" and
   the player's is the course contents — so it reads correctly in all 24
   languages and says the right thing on each of the two screens without
   this file knowing which is which. Same trick as §21's column headings.
   ==================================================================== */
(function () {
    var panel = document.querySelector('.lms-editor-side, .lms-native-toc');
    if (!panel) return;                       // not the editor or the player

    var mq = window.matchMedia('(max-width: 768px)');

    /* Where the button goes: the bar at the top of whichever screen this is.
       Both have one; neither has an id, so this takes the first thing that
       looks like the page's own header row rather than inventing markup. */
    var bar = document.querySelector('.lms-native-nav, .lms-editor-bar, .lms-editor-main');
    if (!bar) return;

    /* The panel's own heading is the honest label for the button that opens
       it — the editor's side panel is headed "Lessons" already, in whatever
       language the reader is using.
     *
     * ⚠️ THE PLAYER'S PANEL HAS NO HEADING (it is a bare `<nav id="toc">`), so
     * the fallback is not decoration — it is the label on one of the two
     * screens. The first version asked for `lms.player.contents`, which does
     * not exist, and the button rendered as the literal string
     * "☰ lms.player.contents".
     *
     * 🔑 A MISSING KEY RETURNS THE KEY, WHICH IS TRUTHY. `x || 'Contents'`
     * therefore never fired: the guard has to compare against the key itself,
     * which is the shape documents.js already uses. Caught by reading the
     * rendered button rather than trusting the fallback to be a fallback.
     *
     * `lms.editor.lessons` is used for both, and is accurate for both: a
     * course's contents IS its list of lessons. No new locale keys. */
    function tr(key, fallback) {
        if (typeof t !== 'function') return fallback;
        var got = t(key);
        return (got && got !== key) ? got : fallback;
    }
    /**
     * Returns the label for the LMS lessons/contents panel button - the panel's own heading, or the
     * Lessons translation when it has none.
     */
    function panelLabel() {
        var h = panel.querySelector('h1, h2, h3, h4, .lms-editor-side-head');
        var text = h ? (h.textContent || '').replace(/\s+/g, ' ').trim() : '';
        if (text) return text;
        return tr('lms.editor.lessons', 'Lessons');
    }

    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'lms-panel-btn';
    btn.textContent = '☰ ' + panelLabel();   // ☰ — the same glyph the views drawer uses
    btn.setAttribute('aria-expanded', 'false');
    btn.style.display = 'none';                   // injected chrome: hidden off-mobile
    bar.insertBefore(btn, bar.firstChild);

    var scrim = null;

    /** Opens the LMS lessons/contents panel as a phone sheet and shows the scrim that closes it. */
    function open() {
        document.body.setAttribute('data-lms-panel', 'open');
        btn.setAttribute('aria-expanded', 'true');
        if (!scrim) {
            scrim = document.createElement('div');
            scrim.className = 'lms-panel-scrim';
            scrim.addEventListener('click', close);
            document.body.appendChild(scrim);
        }
        scrim.style.display = '';
    }
    /** Closes the LMS lessons/contents phone sheet and hides its scrim. */
    function close() {
        document.body.removeAttribute('data-lms-panel');
        btn.setAttribute('aria-expanded', 'false');
        if (scrim) scrim.style.display = 'none';
    }
    btn.addEventListener('click', function () {
        if (document.body.getAttribute('data-lms-panel') === 'open') close(); else open();
    });

    /* Choosing a lesson should close the sheet — otherwise you tap a lesson
       and the panel stays over the thing you just asked to read. Delegated,
       because both panels rebuild their contents from a fetch and neither
       call site belongs to this file.

       The panel's two BUTTONS close it for the same reason (Ed: "when you
       click 'AI: draft an outline' can you make the panel close so you are
       then on the 'AI: draft an outline' screen"). Both of them take you
       somewhere else — one opens the outline dialogue, the other starts a new
       lesson in the pane behind — so leaving the panel up puts a sheet over
       the thing you just asked for. */
    panel.addEventListener('click', function (e) {
        if (!mq.matches) return;
        var hit = e.target.closest('a, .lms-toc-item, .lms-lesson-item, .lms-editor-side-actions .btn');
        // The delete button lives inside a lesson row; closing on it would
        // hide the list you are tidying up.
        if (hit && !e.target.closest('.lms-lesson-del')) close();
    });

    /* ⚠️ And it all goes away above 768px: the button hides and the state
       attribute is removed, or a desktop resize would leave the page with a
       panel pinned open over the content and the CSS that positions it gone.
       The Calendar round set the precedent for restoring rather than
       converting one way. */
    function sync() {
        if (mq.matches) {
            btn.style.display = '';
        } else {
            btn.style.display = 'none';
            close();
        }
    }
    sync();
    if (mq.addEventListener) { mq.addEventListener('change', sync); }
    else if (mq.addListener) { mq.addListener(sync); }
})();

/* ====================================================================
   LMS EDITOR — one lesson, two pages, and the actions along the bottom
   (#1396, Ed's request)

   ITS OWN top-level IIFE, for the reason the blocks above document.

   > "each lesson should have 1 page for the main text and one page for
   >  the questions ... and can we have course settings and preview and
   >  ai write this lesson as buttons at the bottom"

   On a desktop the lesson pane is one long column: title, editor, save,
   then the questions section under it. That is fine with 900px of height
   and unreadable with 400 — you scroll past a full rich-text editor to
   reach the questions, and back again.

   Two things happen here, both gated on `mq.matches`:

     1. the pane splits into TWO PAGES behind a switch — the lesson text,
        and its questions;
     2. Course settings / Preview / AI-write-this-lesson are RELOCATED
        into a bar pinned to the bottom of the screen. They are scattered
        across two rows on the desktop layout (the first two live in the
        top bar, the third inside the pane), which is why this moves the
        nodes rather than restyling them where they sit.

   ⭐ THE FIRST TAB IS LABELLED WITH THE LESSON'S OWN NAME, and that is a
   design decision rather than a way of dodging a translation. There is no
   existing key for "text"/"content", and adding one would mean a
   fan-out to 24 locales for a single word. But on a phone the lesson list
   is behind a sheet, so the screen otherwise never says WHICH lesson you
   are editing — putting the name in the tab answers that at the same
   time. `lms.editor.questions` supplies the other tab, already
   translated. Zero new keys, and a better bar than a generic one.
   ==================================================================== */
(function () {
    var pane = document.getElementById('lessonPane');
    if (!pane) return;                       // not the course editor

    var mq = window.matchMedia('(max-width: 768px)');
    var questions = pane.querySelector('.lms-questions');
    var titleEl   = document.getElementById('lessonTitle');
    if (!questions) return;

    /* ---- the two-page switch ---- */
    var tabs = document.createElement('div');
    tabs.className = 'lms-pane-tabs';
    tabs.style.display = 'none';             // injected chrome: hidden off-mobile
    var tText = document.createElement('button');
    var tQs   = document.createElement('button');
    tText.type = tQs.type = 'button';
    tText.className = 'lms-pane-tab active';
    tQs.className   = 'lms-pane-tab';
    tQs.textContent = (typeof t === 'function' ? t('lms.editor.questions') : '') || 'Questions';
    tabs.appendChild(tText);
    tabs.appendChild(tQs);
    pane.insertBefore(tabs, pane.firstChild);

    /* The lesson's name, kept in step with the field as it is typed and as
       another lesson is chosen. Truncated by CSS rather than here, so the
       full name is still the button's accessible label. */
    function syncTabName() {
        var name = (titleEl && titleEl.value || '').trim();
        tText.textContent = name || ((typeof t === 'function' ? t('lms.editor.lesson_title') : '') || 'Lesson');
        tText.title = tText.textContent;
    }
    syncTabName();
    if (titleEl) titleEl.addEventListener('input', syncTabName);
    /* selectLesson() rewrites the title field without firing `input`, so the
       field is observed rather than the call site wrapped — 27c's reasoning,
       and it cannot get out of step with a function this file does not own. */
    if (window.MutationObserver && titleEl) {
        new MutationObserver(syncTabName).observe(titleEl, { attributes: true, attributeFilter: ['value'] });
        // …and the value property does not mutate an attribute, so also poll
        // the one event that always follows a lesson change: the pane being
        // shown again.
        new MutationObserver(syncTabName).observe(pane, { attributes: true, attributeFilter: ['style'] });
    }

    /** Shows the lesson text or questions page of the LMS lesson editor on a phone and marks the matching tab. */
    function setPage(which) {
        pane.setAttribute('data-lms-page', which);
        tText.classList.toggle('active', which === 'text');
        tQs.classList.toggle('active', which === 'questions');
        tText.setAttribute('aria-pressed', which === 'text' ? 'true' : 'false');
        tQs.setAttribute('aria-pressed', which === 'questions' ? 'true' : 'false');
    }
    tText.addEventListener('click', function () { setPage('text'); });
    tQs.addEventListener('click', function () { setPage('questions'); });

    /* ---- the bottom bar ----
       The three controls Ed named, gathered from the two places the desktop
       layout keeps them. Each is remembered with its original parent and
       next sibling so it can be put back EXACTLY where it was — not merely
       back in the right container — when the viewport leaves mobile. */
    var bar = document.createElement('div');
    bar.className = 'lms-action-bar';
    bar.style.display = 'none';

    var moved = [];
    /** Moves an LMS editor control into the phone bottom bar, remembering where it came from. */
    function claim(el) {
        if (!el) return;
        moved.push({ el: el, parent: el.parentNode, next: el.nextSibling });
        bar.appendChild(el);
    }
    /** Puts every LMS editor control moved into the bottom bar back exactly where it was. */
    function restore() {
        for (var i = moved.length - 1; i >= 0; i--) {
            var m = moved[i];
            if (m.next && m.next.parentNode === m.parent) m.parent.insertBefore(m.el, m.next);
            else m.parent.appendChild(m.el);
        }
        moved = [];
    }

    /**
     * Moves Course settings, Preview and the AI write-this-lesson button into the LMS editor's phone
     * bottom bar, once.
     */
    function gather() {
        if (moved.length) return;            // already gathered
        var barActions = document.querySelector('.lms-editor-bar-actions');
        if (barActions) {
            // Course settings, then Preview — in the order they already read.
            Array.prototype.slice.call(barActions.children).forEach(claim);
        }
        claim(pane.querySelector('.lms-editor-tools .btn-ai'));
    }

    document.body.appendChild(bar);

    /* ---- and it all goes away above 768px ----
       The nodes go back where they came from and the page attribute is
       removed, or a desktop resize would leave half the lesson hidden with
       no switch to bring it back. */
    function sync() {
        if (mq.matches) {
            gather();
            tabs.style.display = '';
            bar.style.display = '';
            if (!pane.getAttribute('data-lms-page')) setPage('text');
        } else {
            restore();
            tabs.style.display = 'none';
            bar.style.display = 'none';
            pane.removeAttribute('data-lms-page');
        }
    }
    sync();
    if (mq.addEventListener) { mq.addEventListener('change', sync); }
    else if (mq.addListener) { mq.addListener(sync); }
})();

/* ====================================================================
   LMS PROGRESS — the filters behind one icon on a bottom bar
   (#1402, Ed's request)

   ITS OWN top-level IIFE, for the reason the blocks above document.

   > "at the bottom of the progress screen let's have a bar with icons -
   >  actually will only have one icon which will be a filter icon and
   >  then open a screen with the dropdowns"

   The Progress tab carries three `<select>`s — course, group, status —
   in the panel header. On a desktop they sit on one line beside the
   heading. At 360px they stack into three full-width rows and spend
   about 140px before a single result, which is most of the screen given
   to controls you touch once and then read past.

   So: the three selects are MOVED into a LAYER 7 sheet and the bar
   carries one icon to open it. Moved, not rebuilt — each select keeps
   its id and its inline `onchange="LMS.loadProgress()"`, so the page's
   own filtering keeps working with nothing rewired.

   ⭐ ZERO NEW LMS KEYS. The one word this needs is `common.filter`,
   added to all 25 locales in the same change — a generic word that
   belongs in `common` rather than a fourteenth private copy of "Filter"
   in a module namespace.

   ⚠️ The bar is shown only while the Progress TAB is the visible one.
   The four tabs are panels the page shows and hides by inline style, so
   the panel is observed rather than LMS.switchTab() being wrapped —
   27c's reasoning, and it cannot get out of step with a function this
   file does not own.
   ==================================================================== */
(function () {
    var panel = document.getElementById('panel-progress');
    if (!panel) return;                      // not the LMS console
    var filters = panel.querySelector('.lms-filters');
    if (!filters) return;

    var mq = window.matchMedia('(max-width: 768px)');

    /** Translates a key for the LMS Progress filter bar, falling back to the given English when the key is missing. */
    function tr(key, fallback) {
        if (typeof window.t !== 'function') return fallback;
        var v = window.t(key);
        return (!v || v === key) ? fallback : v;   // a missing key returns the KEY, which is truthy
    }
    var label = tr('common.filter', 'Filter');

    /* ---- the bar ---- */
    var bar = document.createElement('div');
    bar.className = 'lms-progress-bar';
    bar.style.display = 'none';              // injected chrome: @media CSS cannot hide it
    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'lms-filter-btn';
    btn.setAttribute('aria-label', label);
    btn.title = label;
    btn.innerHTML = '<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" ' +
        'stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' +
        '<polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"></polygon></svg>';
    bar.appendChild(btn);
    document.body.appendChild(bar);

    /* ---- the sheet (LAYER 7's .mobile-sheet chrome) ---- */
    var sheet = document.createElement('div');
    sheet.className = 'mobile-sheet mobile-sheet-lmsfilter';
    sheet.style.display = 'none';
    sheet.innerHTML =
        '<div class="ms-head"><span class="ms-title"></span>' +
        '<button type="button" class="ms-close"></button></div>' +
        '<div class="ms-body"></div>';
    sheet.querySelector('.ms-title').textContent = label;
    sheet.querySelector('.ms-close').textContent = tr('common.close', 'Close');
    document.body.appendChild(sheet);

    /* Where the selects came from, so they go back EXACTLY there. */
    var home = filters.parentNode, homeNext = filters.nextSibling;

    /** Moves the LMS Progress filter dropdowns into the phone filter sheet. */
    function filtersIntoSheet() {
        if (filters.parentNode !== sheet.querySelector('.ms-body')) {
            sheet.querySelector('.ms-body').appendChild(filters);
        }
    }
    /** Puts the LMS Progress filter dropdowns back where they were in the page. */
    function filtersBackToPage() {
        if (filters.parentNode === home) return;
        if (homeNext && homeNext.parentNode === home) home.insertBefore(filters, homeNext);
        else home.appendChild(filters);
    }

    /** Opens the LMS Progress filter sheet and pushes a history entry so the device Back button closes it. */
    function openSheet() {
        filtersIntoSheet();
        sheet.style.display = 'flex';
        history.pushState({ lmsFilter: true }, '');
    }
    /** Hides the LMS Progress filter sheet without touching history. */
    function hideSheet() { sheet.style.display = 'none'; }
    /** Closes the LMS Progress filter sheet, popping its history entry when there is one. */
    function closeSheet() {
        if (history.state && history.state.lmsFilter) history.back();
        else hideSheet();
    }
    btn.addEventListener('click', openSheet);
    sheet.querySelector('.ms-close').addEventListener('click', closeSheet);
    window.addEventListener('popstate', hideSheet);

    /* POLISH (2026-12-31, Ed: LMS's tabs on the task bar). The page now has the shared
       task bar (mobile.js PAGES, the tabs option), so Filter joins IT - one bar, never
       this older one beside it (Mobile Style Guide rule 3). The button moves into the
       shared bar the first time it is there, takes the bar's look and its word, and is
       shown only while Progress is the open tab; this file's own bar stays as the
       fallback for a page without the shared one. */
    var inShared = false;
    function placeBtn() {
        if (inShared) return true;
        var shared = document.querySelector('body > .mobile-taskbar-shared');
        if (!shared) return false;
        btn.className = 'mobile-taskbar-btn';
        btn.removeAttribute('title');
        btn.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"/></svg><span class="mobile-taskbar-label"></span>';
        btn.querySelector('.mobile-taskbar-label').textContent = label;
        shared.appendChild(btn);
        inShared = true;
        return true;
    }

    /* ---- shown only on the Progress tab, and only on a phone ---- */
    function progressVisible() {
        return panel.style.display !== 'none';
    }
    /**
     * Shows the LMS Progress filter bar only on a phone while the Progress tab is visible, and otherwise
     * puts the filters back in the page.
     */
    function sync() {
        var shared = placeBtn();
        if (mq.matches && progressVisible()) {
            filtersIntoSheet();
            btn.hidden = false;
            bar.style.display = shared ? 'none' : '';
            if (shared) document.body.removeAttribute('data-lms-progress-bar');
            else document.body.setAttribute('data-lms-progress-bar', 'on');
        } else {
            hideSheet();
            filtersBackToPage();
            btn.hidden = shared;
            bar.style.display = 'none';
            document.body.removeAttribute('data-lms-progress-bar');
        }
    }
    // The shared bar is built by the POLISH block, which may run after this one.
    setTimeout(sync, 0);
    document.addEventListener('DOMContentLoaded', sync);
    if (window.MutationObserver) {
        new MutationObserver(sync).observe(panel, { attributes: true, attributeFilter: ['style'] });
    }
    sync();
    if (mq.addEventListener) { mq.addEventListener('change', sync); }
    else if (mq.addListener) { mq.addListener(sync); }
})();

/* ====================================================================
   LMS - a learner's results for a course (Progress -> the eye): Close on a
   bar at the bottom (Ed, 2026-12-31: "remove the filter button and move the
   close button down to the task bar"). The dialog is the whole screen on a
   phone; the x in its header becomes a Close button on a task bar of the
   shared look along its foot, which presses the x, so it closes exactly as
   before. Built once, shown only at phone width (hidden attribute + the x's
   inline display put back on a desktop width).
   ==================================================================== */
(function () {
    var modal = document.getElementById('learnerDataModal');
    var content = modal && modal.querySelector('.modal-content');
    var x = modal && modal.querySelector('.modal-header > button');
    if (!content || !x) return;
    var mq = window.matchMedia('(max-width: 768px)');
    var word = 'Close';
    if (typeof window.t === 'function') { var v = window.t('common.close'); if (v && v !== 'common.close') word = v; }
    var bar = document.createElement('div');
    bar.setAttribute('role', 'toolbar');
    bar.className = 'mobile-taskbar m-dialog-bar';
    bar.hidden = true;
    var b = document.createElement('button');
    b.type = 'button';
    b.className = 'mobile-taskbar-btn';
    b.setAttribute('aria-label', word);
    b.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg><span class="mobile-taskbar-label"></span>';
    b.querySelector('.mobile-taskbar-label').textContent = word;
    b.addEventListener('click', function () { x.click(); });
    bar.appendChild(b);
    content.appendChild(bar);
    function sync() {
        bar.hidden = !mq.matches;
        x.style.display = mq.matches ? 'none' : '';
    }
    sync();
    if (mq.addEventListener) mq.addEventListener('change', sync); else if (mq.addListener) mq.addListener(sync);
})();

/* ====================================================================
   PROCESS MAPPER — the process list as a sheet (#1415)

   ITS OWN top-level IIFE, for the reason the blocks above document.

   `.pm-sidebar` is 260px fixed — width AND min-width — which is 72% of a
   360px screen, leaving about 100px of canvas. It becomes a slide-in
   sheet with a button, the same chrome as LAYER 4 and LAYER 29d.

   🔴 AND IT MAY ALREADY BE INVISIBLE. `sidebar-hover` is a stored
   per-analyst preference (Process Mapper → Settings → Left panel) that
   collapses the sidebar to a 16px strip which expands on HOVER. An
   analyst who set that at their desk arrives on a phone to a sliver that
   nothing can open — every process map in the system behind a control
   that a touch screen cannot operate. The CSS neutralises the effect and
   leaves the preference alone; this supplies the way in.

   ⚠️ The button is INJECTED rather than shipped hidden. §25 says hide at
   source, but that only pays when the desktop needs the element — here it
   never does, so nothing is added to the page.
   ==================================================================== */
(function () {
    var layout = document.querySelector('.pm-layout');
    var sidebar = document.getElementById('pmSidebar');
    var bar = document.querySelector('.pm-toolbar-left');
    if (!layout || !sidebar || !bar) return;          // not the mapper page

    var mq = window.matchMedia('(max-width: 768px)');

    /**
     * Translates a key for the Process Mapper process-list button, falling back to the given English when
     * the key is missing.
     */
    function tr(key, fallback) {
        if (typeof window.t !== 'function') return fallback;
        var v = window.t(key);
        return (!v || v === key) ? fallback : v;      // a missing key returns the KEY, which is truthy
    }
    /* `process-mapper.nav.processes` is the module's own name for this list,
       already translated wherever the namespace exists — so the sheet needs
       no new string. */
    var label = tr('process-mapper.nav.processes', 'Processes');

    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'pm-sidebar-btn';
    btn.textContent = '☰ ' + label;
    btn.setAttribute('aria-label', label);
    btn.setAttribute('aria-expanded', 'false');
    btn.style.display = 'none';                       // injected chrome: @media CSS cannot hide it
    bar.insertBefore(btn, bar.firstChild);

    var scrim = null;

    /** Opens the Process Mapper process list as a phone sheet and shows the scrim that closes it. */
    function open() {
        document.body.setAttribute('data-pm-sidebar', 'open');
        btn.setAttribute('aria-expanded', 'true');
        if (!scrim) {
            scrim = document.createElement('div');
            scrim.className = 'pm-sidebar-scrim';
            scrim.addEventListener('click', close);
            document.body.appendChild(scrim);
        }
        scrim.style.display = '';
    }
    /** Closes the Process Mapper process-list sheet and hides its scrim. */
    function close() {
        document.body.removeAttribute('data-pm-sidebar');
        btn.setAttribute('aria-expanded', 'false');
        if (scrim) scrim.style.display = 'none';
    }
    btn.addEventListener('click', function () {
        if (document.body.getAttribute('data-pm-sidebar') === 'open') close(); else open();
    });

    /* Choosing a process closes the sheet — otherwise you tap a map and the
       list stays over the thing you just asked to look at. Delegated,
       because the list is rebuilt from a fetch on every search keystroke and
       the call site does not belong to this file.

       ⚠️ NOT the search box and NOT "+ New": one filters the list you are
       reading and the other opens a dialogue that wants the sheet gone
       anyway but is handled by its own modal. Keying on the item class is
       narrower and cannot catch either. */
    sidebar.addEventListener('click', function (e) {
        if (!mq.matches) return;
        if (e.target.closest('.pm-process-item')) close();
    });

    /* ---- keep the selected item in view when the details sheet opens ----

       LAYER 30f turns `.pm-detail-panel` into a bottom sheet taking 58dvh, and
       Ed's whole point was that you must still be able to SEE what you
       selected. Measured without this: the sheet leaves 195px of canvas
       showing and the step you tapped was below it, so you got its details
       and lost the thing itself.

       The canvas is its own scroller, so the fix is arithmetic rather than
       `scrollIntoView` — which would centre the step in the FULL scrollport
       (609px) and drop it straight back behind the sheet. Aim for ~70px below
       the top of the strip that is still visible.

       ⚠️ Observed rather than wrapped: the panel is opened from five
       different places in process-mapper.js (step, group, lane, connector,
       annotation) and none of those call sites belongs to this file — 27c's
       reasoning, and it cannot get out of step with functions it does not own. */
    var detail = document.getElementById('detailPanel');
    var canvas = document.getElementById('pmCanvas');
    if (detail && canvas && window.MutationObserver) {
        new MutationObserver(function () {
            if (!mq.matches || !detail.classList.contains('open')) return;
            var sel = canvas.querySelector('.pm-step.selected, .pm-group.selected, .pm-lane.selected');
            if (!sel) return;
            var visible = detail.getBoundingClientRect().top - canvas.getBoundingClientRect().top;
            if (visible <= 0) return;
            var top  = sel.offsetTop  - Math.max(12, Math.min(70, visible - sel.offsetHeight - 12));
            var left = sel.offsetLeft - Math.max(12, (canvas.clientWidth - sel.offsetWidth) / 2);
            canvas.scrollTop  = Math.max(0, top);
            canvas.scrollLeft = Math.max(0, left);
        }).observe(detail, { attributes: true, attributeFilter: ['class'] });
    }
    /* ⚠️ And it all goes away above 768px, or a desktop resize leaves the
       page with a fixed panel over the canvas and a scrim across it. */
    function sync() {
        if (mq.matches) {
            btn.style.display = '';
        } else {
            close();
            btn.style.display = 'none';
        }
    }
    sync();
    if (mq.addEventListener) { mq.addEventListener('change', sync); }
    else if (mq.addListener) { mq.addListener(sync); }
})();

/* ====================================================================
   NETWORK MAPPER — the CMDB class palette as a sheet, and keeping the
   selected node in view (#1464)

   ITS OWN top-level IIFE, for the reason the blocks above document.

   `.nm-palette` is a fixed 240px column. Measured on the real page at
   360×740 that left `.nm-canvas` at 119px — two thirds of the screen
   spent on the palette and 119px for the diagram. LAYER 31e makes it a
   slide-in sheet; this supplies the way in and out.

   ⚠️ The button is INJECTED rather than shipped hidden. §25 says hide at
   source, but that only pays when the desktop needs the element — here it
   never does, so nothing is added to the page and there is nothing for a
   desktop render to get wrong.
   ==================================================================== */
(function () {
    var wrap    = document.querySelector('.nm-canvas-wrap');
    var palette = document.querySelector('.nm-palette');
    var titles  = document.querySelector('.nm-editor-title-area');
    if (!wrap || !palette || !titles) return;         // not the mapper page

    var mq = window.matchMedia('(max-width: 768px)');

    /**
     * Translates a key for the Network Mapper palette button, falling back to the given English when the
     * key is missing.
     */
    function tr(key, fallback) {
        if (typeof window.t !== 'function') return fallback;
        var v = window.t(key);
        return (!v || v === key) ? fallback : v;      // a missing key returns the KEY, which is truthy
    }
    /* `network-mapper.editor.palette_title` — "CMDB classes" — is the
       module's own name for this panel, already translated wherever the
       namespace exists. Zero new strings, right in every locale the page
       already works in. */
    var label = tr('network-mapper.editor.palette_title', 'CMDB classes');

    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'nm-palette-btn';
    btn.textContent = '☰ ' + label;
    btn.setAttribute('aria-label', label);
    btn.setAttribute('aria-expanded', 'false');
    btn.style.display = 'none';                       // injected chrome: @media CSS cannot set a desktop default
    titles.appendChild(btn);

    var scrim = null;

    /** Opens the Network Mapper CMDB class palette as a phone sheet and shows the scrim that closes it. */
    function open() {
        document.body.setAttribute('data-nm-palette', 'open');
        btn.setAttribute('aria-expanded', 'true');
        if (!scrim) {
            scrim = document.createElement('div');
            scrim.className = 'nm-palette-scrim';
            scrim.addEventListener('click', close);
            document.body.appendChild(scrim);
        }
        scrim.style.display = '';
    }
    /** Closes the Network Mapper palette sheet and hides its scrim. */
    function close() {
        document.body.removeAttribute('data-nm-palette');
        btn.setAttribute('aria-expanded', 'false');
        if (scrim) scrim.style.display = 'none';
    }
    btn.addEventListener('click', function () {
        if (document.body.getAttribute('data-nm-palette') === 'open') close(); else open();
    });

    /* ---- keep the selected node in view when the details sheet opens ----

       LAYER 31f puts `.nm-detail-panel` across the bottom at 58dvh, and the
       point of leaving the map visible above it is defeated if the node you
       just tapped is one of the ones now underneath it.

       The canvas is its own scroller, so this is arithmetic rather than
       `scrollIntoView` — which would centre the node in the FULL scrollport
       and drop it straight back behind the sheet. Aim for ~70px below the
       top of the strip that is still showing.

       ⚠️ Observed, not wrapped: `selectNode` is internal to the module's
       IIFE and the panel is opened from more than one path. A
       MutationObserver on the panel's own class cannot get out of step with
       call sites this file does not own (27c's reasoning, and 30f's).

       ⚠️ And it reads on the next tick. MutationObserver callbacks are
       microtasks, so measuring synchronously in the same task reports the
       layout as it was BEFORE the sheet took its height — LAYER 30f spent a
       round on exactly that and the answer was `check what you measured`,
       not a code change. */
    var detail = document.getElementById('nodeDetailPanel');
    var canvas = document.getElementById('canvas');
    if (detail && canvas && window.MutationObserver) {
        new MutationObserver(function () {
            if (!mq.matches || !detail.classList.contains('open')) return;
            /**
             * Scrolls the Network Mapper canvas on the next tick so the selected node sits in the strip still
             * visible above the details sheet.
             */
            setTimeout(function () {
                var sel = canvas.querySelector('.nm-node.selected');
                if (!sel) return;
                var visible = detail.getBoundingClientRect().top - canvas.getBoundingClientRect().top;
                if (visible <= 0) return;
                var top  = sel.offsetTop  - Math.max(12, Math.min(70, visible - sel.offsetHeight - 12));
                var left = sel.offsetLeft - Math.max(12, (canvas.clientWidth - sel.offsetWidth) / 2);
                canvas.scrollTop  = Math.max(0, top);
                canvas.scrollLeft = Math.max(0, left);
            }, 0);
        }).observe(detail, { attributes: true, attributeFilter: ['class'] });
    }

    /* Present mode hides the palette outright (the module's own
       `display: none !important`), so a sheet left open behind it would
       come back when you exit. Close it on the way in. */
    var present = document.getElementById('presentBtn');
    if (present) { present.addEventListener('click', close); }

    /* ⚠️ And it all goes away above 768px, or a desktop resize leaves the
       page with a scrim across it and the palette parked off-screen. */
    function sync() {
        if (mq.matches) {
            btn.style.display = '';
        } else {
            close();
            btn.style.display = 'none';
        }
    }
    sync();
    if (mq.addEventListener) { mq.addEventListener('change', sync); }
    else if (mq.addListener) { mq.addListener(sync); }
})();

/* ====================================================================
   HELP PAGES — the contents strip was tappable and inert (#1464)

   Found while opting Network Mapper's guide in, and it is NOT that
   module's bug: it is in every help page in the product, and has been
   since LAYER 16 brought the first one along.

   Each guide's own script does:

       helpMain.scrollTo({ top: … })          // the jump
       helpMain.addEventListener('scroll', …) // the active highlight

   which is right on a desktop, where `.help-main` is the scroller. Below
   900px `help.css` sets `.help-main { overflow-y: visible }` and hands the
   scroll to the document — and `inbox.css` clips <body>, so LAYER 16h gives
   the scroller role to `.help-container` instead. `scrollTo` on an element
   that does not scroll throws nothing and does nothing.

   🔴 So on a phone every numbered contents chip did nothing when tapped,
   and the highlight never moved off "1". §26's shape without the hover: a
   control that is present, looks live, and is not connected to anything —
   which reads as "this app just doesn't do that" rather than as a bug, so
   nobody reports it. Measured on network-mapper, cmdb and lms: identical
   on all three, `elementFromPoint` returning the same node before and
   after the tap (§13's check — the only one that asks whether anything a
   person can SEE moved).

   ⚠️ Fixed here rather than in seventeen page scripts, and gated on
   `mq.matches` so the desktop path is not touched at all. Delegated,
   because the strip is static markup but this file does not own the pages.
   ==================================================================== */
(function () {
    var container = document.querySelector('.help-container');
    var links = document.querySelectorAll('.help-nav-link');
    if (!container || !links.length) return;              // not a help page

    var mq = window.matchMedia('(max-width: 768px)');
    var strip = document.querySelector('.help-sidebar');

    /** Returns the help page section a contents link points at, from its data-section id. */
    function sectionOf(link) {
        return link.dataset ? document.getElementById(link.dataset.section) : null;
    }

    /* The jump. The page's own handler has already called preventDefault, so
       the anchor will not move either — both listeners run and only this one
       does anything below 768px. */
    document.addEventListener('click', function (e) {
        if (!mq.matches) return;
        var link = e.target && e.target.closest ? e.target.closest('.help-nav-link') : null;
        if (!link) return;
        var el = sectionOf(link);
        if (!el) return;
        var top = container.scrollTop
                + (el.getBoundingClientRect().top - container.getBoundingClientRect().top)
                - 12;
        container.scrollTo({ top: Math.max(0, top), behavior: 'smooth' });
    });

    /* The highlight. The page's spy is bound to a container that never
       scrolls here, so without this the strip stays on "1" for the whole
       guide — and the strip scrolls sideways, so an active chip that is not
       brought into view is no better than none. */
    var sections = [];
    [].slice.call(links).forEach(function (l) {
        var el = sectionOf(l);
        if (el) sections.push({ link: l, el: el });
    });

    var ticking = false;
    container.addEventListener('scroll', function () {
        if (!mq.matches || ticking) return;
        ticking = true;
        window.requestAnimationFrame(function () {
            ticking = false;
            var top = container.getBoundingClientRect().top;
            var current = sections[0];
            sections.forEach(function (s) {
                if (s.el.getBoundingClientRect().top - top <= 80) current = s;
            });
            if (!current || current.link.classList.contains('active')) return;
            [].slice.call(links).forEach(function (l) { l.classList.remove('active'); });
            current.link.classList.add('active');
            /* Bring the chip into the strip by arithmetic rather than
               `scrollIntoView`, which is free to scroll the ancestors too and
               would fight the scroll that triggered this. */
            if (strip) {
                var c = current.link;
                strip.scrollLeft = Math.max(0, c.offsetLeft - (strip.clientWidth - c.offsetWidth) / 2);
            }
        });
    });
})();

/* ====================================================================
   NETWORK MAPPER — placing, moving and deleting a node with a finger
   (#1468, Ed's request)

   LAYER 31 shipped read-only and said why: you could place a node and then
   never move it, so the missing half was the RECOVERY. Ed asked for the
   drag anyway. The objection still stands, so the answer is all three:

       place    long-press a class tile, drag onto the map, release
       move     long-press a node, drag it
       delete   the node's own sheet gets a Delete

   🔴 The second and third are not extras. `deleteSelectedNode()` is bound
   to Delete/Backspace and nothing else, and a phone has neither — so
   without them a node of the wrong class, or in the wrong place, was
   permanent. A feature whose undo needs a keyboard is a one-way door.

   ⭐ NOT ONE LINE OF network-mapper.js CHANGED. Every gesture ends by
   dispatching the event the module already listens for:

       place   -> a real `drop` DragEvent carrying a DataTransfer
       move    -> `mousedown` on the node, then `mousemove` / `mouseup`
       delete  -> `keydown` { key: 'Delete' }

   so snap-to-grid, the model-coordinate maths, the read-only guard, the
   dirty flag, the connector cleanup and autosave all run exactly as they
   do under a mouse — including guards this file would otherwise have had
   to duplicate and keep in step. §1's "wrap, don't edit", applied to a
   feature rather than a layout.

   ⚠️ §22 said the palette's own HTML5 drag would probably work on touch,
   and this deliberately does NOT use it. The palette is a sheet covering
   the canvas, so it has to get out of the way MID-GESTURE, which a native
   drag will not survive. A hand-rolled touch drag can close the sheet and
   carry on.

   ⚠️ Long press, not immediate drag, and the distinction matters: a short
   drag starting on the canvas is a PAN, and one starting on the palette is
   a SCROLL of the class list. Both stay exactly as they were — the gesture
   only becomes a drag after 320ms without the finger having travelled more
   than 10px, which is how the browser's own long-press drag behaves.
   ==================================================================== */
(function () {
    var canvas  = document.getElementById('canvas');
    var palette = document.querySelector('.nm-palette-body');
    if (!canvas || !palette) return;                  // not the mapper page

    var mq = window.matchMedia('(max-width: 768px)');

    var LONG_PRESS_MS  = 320;
    var CANCEL_MOVE_PX = 10;

    var timer   = null;    // the pending long press
    var start   = null;    // where the finger went down
    var mode    = null;    // null | 'place' | 'move'
    var ghost   = null;    // the tile following the finger, for 'place'
    var subject = null;    // the tile or the node the gesture is about

    /* Read-only versions: the module's own handlers bail on `is_current`, so
       a synthesised event is harmless — but a ghost that follows your finger
       and then does nothing is worse than no gesture at all. */
    function readOnly() {
        var b = document.getElementById('readonlyBanner');
        return !!(b && b.offsetParent !== null);
    }

    /** Gives a short vibration, where the device supports it, when a Network Mapper long press turns into a drag. */
    function buzz() {
        try { if (navigator.vibrate) navigator.vibrate(15); } catch (e) { /* not everywhere */ }
    }

    /** Cancels the pending Network Mapper long-press timer. */
    function clearTimer() {
        if (timer) { clearTimeout(timer); timer = null; }
    }

    /** Ends a Network Mapper touch gesture - cancels the timer, removes the drag ghost and resets the gesture state. */
    function cleanup() {
        clearTimer();
        if (ghost && ghost.parentNode) { ghost.parentNode.removeChild(ghost); }
        ghost = null;
        if (subject && subject.classList) { subject.classList.remove('nm-touch-drag'); }
        mode = null; start = null; subject = null;
    }

    /* ---- 1. place: a class tile onto the canvas ---------------------- */

    /**
     * Starts placing a Network Mapper class tile by touch - closes the palette sheet and shows a ghost
     * tile under the finger.
     */
    function beginPlace(tile, pt) {
        mode = 'place';
        subject = tile;
        buzz();
        /* The sheet covers the canvas, so it goes — and the gesture survives
           because touchmove/touchend are bound to `document`, not to the tile
           that has just slid off screen with its parent. */
        document.body.removeAttribute('data-nm-palette');
        var scrim = document.querySelector('.nm-palette-scrim');
        if (scrim) { scrim.style.display = 'none'; }
        var btn = document.querySelector('.nm-palette-btn');
        if (btn) { btn.setAttribute('aria-expanded', 'false'); }

        ghost = document.createElement('div');
        ghost.className = 'nm-drag-ghost';
        ghost.innerHTML = tile.innerHTML;
        ghost.style.left = pt.x + 'px';
        ghost.style.top  = pt.y + 'px';
        document.body.appendChild(ghost);
    }

    /**
     * Drops the dragged Network Mapper class tile onto the map by firing a real drop event at the canvas,
     * so the module's own handler places it.
     */
    function finishPlace(pt) {
        var over = document.elementFromPoint(pt.x, pt.y);
        if (!over || !canvas.contains(over)) { return; }   // released off the map

        var classId = parseInt(subject.dataset.classId, 10);
        if (!classId) { return; }

        /* Hand it to the module's own drop handler, which owns the coordinate
           maths (scroll offset, zoom, the half-icon centring, the grid snap)
           and the read-only guard. Rebuilding any of that here would be a
           second copy to keep in step. */
        var dt;
        try { dt = new DataTransfer(); } catch (e) { return; }
        dt.setData('text/plain', JSON.stringify({ kind: 'nm-class', class_id: classId }));
        canvas.dispatchEvent(new DragEvent('drop', {
            bubbles: true, cancelable: true, dataTransfer: dt,
            clientX: pt.x, clientY: pt.y
        }));
    }

    /* ---- 2. move: an existing node ----------------------------------- */

    /**
     * Starts moving a Network Mapper node by touch, firing a mousedown on it so the module's own drag
     * handling takes over.
     */
    function beginMove(node, pt) {
        mode = 'move';
        subject = node;
        buzz();
        node.classList.add('nm-touch-drag');
        /* `onNodeMouseDown` selects the node, records the grab offset and
           binds the module's own mousemove/mouseup to `document`. Everything
           after this is just feeding it coordinates. */
        node.dispatchEvent(new MouseEvent('mousedown', {
            bubbles: true, cancelable: true, button: 0,
            clientX: pt.x, clientY: pt.y
        }));
    }

    /** Fires a synthetic mouse event at the document at a touch point, feeding the Network Mapper's own node drag. */
    function relayMouse(type, pt) {
        if (!pt) { return; }
        document.dispatchEvent(new MouseEvent(type, {
            bubbles: true, cancelable: true, button: 0,
            clientX: pt.x, clientY: pt.y
        }));
    }

    /* ---- the gesture ------------------------------------------------- */

    /** Returns the client coordinates of the first touch in a touch event, or null. */
    function point(e) {
        var t = (e.touches && e.touches[0]) ? e.touches[0]
              : (e.changedTouches && e.changedTouches[0]);
        return t ? { x: t.clientX, y: t.clientY } : null;
    }

    document.addEventListener('touchstart', function (e) {
        if (!mq.matches || mode || readOnly()) { return; }
        if (!e.touches || e.touches.length !== 1) { return; }
        var pt = point(e);
        if (!pt || !e.target || !e.target.closest) { return; }

        /* An edge handle is the connector drag, which has no touch path and
           is not part of this. Left alone, so it still selects the node. */
        if (e.target.closest('.nm-edge-handle')) { return; }

        var tile = e.target.closest('.nm-palette-tile');
        var node = e.target.closest('.nm-node');
        if (!tile && !node) { return; }

        start = pt;
        timer = setTimeout(function () {
            timer = null;
            if (tile) { beginPlace(tile, start); } else { beginMove(node, start); }
        }, LONG_PRESS_MS);
    }, { passive: true });

    document.addEventListener('touchmove', function (e) {
        if (!mq.matches) { return; }
        var pt = point(e);
        if (!pt) { return; }

        /* Before the press has fired, travel means the user is panning the
           canvas or scrolling the class list. Give the gesture back. */
        if (timer) {
            if (Math.abs(pt.x - start.x) > CANCEL_MOVE_PX ||
                Math.abs(pt.y - start.y) > CANCEL_MOVE_PX) { clearTimer(); }
            return;
        }
        if (!mode) { return; }

        /* Non-passive, so this actually takes effect: it stops the canvas
           panning underneath the drag, and it is also what suppresses the
           compatibility mouse events the browser would otherwise synthesise
           at touchend — which would arrive after ours and re-select. */
        e.preventDefault();
        if (mode === 'place') {
            ghost.style.left = pt.x + 'px';
            ghost.style.top  = pt.y + 'px';
        } else {
            relayMouse('mousemove', pt);
        }
    }, { passive: false });

    document.addEventListener('touchend', function (e) {
        if (timer) { clearTimer(); start = null; return; }   // a tap: leave it alone
        if (!mode) { return; }
        var pt = point(e) || start;
        if (mode === 'place') { finishPlace(pt); } else { relayMouse('mouseup', pt); }
        cleanup();
    });

    document.addEventListener('touchcancel', function () {
        if (mode === 'move') { relayMouse('mouseup', start); }
        cleanup();
    });

    /* ---- 3. delete: the way back out --------------------------------- */

    var footer = document.querySelector('.nm-detail-footer');
    if (footer) {
        var label = 'Delete';
        if (typeof window.t === 'function') {
            var v = window.t('common.delete');
            if (v && v !== 'common.delete') { label = v; }   // a missing key returns the KEY
        }
        var del = document.createElement('button');
        del.type = 'button';
        del.className = 'nm-detail-delete';
        del.textContent = label;
        del.style.display = 'none';                          // injected chrome (§25)
        del.addEventListener('click', function () {
            /* The module's own keydown handler owns this: it drops the
               connectors touching the node first (or `save_diagram` rejects
               the payload as having dangling references), deselects through
               `selectNode(null)` so the sheet closes, re-renders and marks
               dirty. Reimplementing that here would be four chances to
               diverge from it.

               ⚠️ No extra confirmation, deliberately. The desktop deletes on
               a single keypress, and getting here is already three taps — the
               node, its sheet, this button. A phone-only confirmation would
               make the two behave differently AND need a new string in 24
               locales for the privilege. */
            document.dispatchEvent(new KeyboardEvent('keydown', {
                key: 'Delete', bubbles: true, cancelable: true
            }));
        });
        footer.appendChild(del);

        /** Shows the Network Mapper node sheet's injected Delete button only at phone width. */
        var syncDel = function () { del.style.display = mq.matches ? '' : 'none'; };
        syncDel();
        if (mq.addEventListener) { mq.addEventListener('change', syncDel); }
        else if (mq.addListener) { mq.addListener(syncDel); }
    }

    /* ⚠️ And a resize out of mobile mid-drag must not strand a ghost, a
       lifted node, or a drag the module still thinks is in progress. */
    function sync() {
        if (!mq.matches && mode) {
            if (mode === 'move') { relayMouse('mouseup', start); }
            cleanup();
        }
    }
    if (mq.addEventListener) { mq.addEventListener('change', sync); }
    else if (mq.addListener) { mq.addListener(sync); }
})();

/* ====================================================================
   WORKFLOW — keep the selected node in the map pane (#1469)

   ITS OWN top-level IIFE, for the reason the blocks above document.

   LAYER 32c turns `.wf-main` into a column: the map on top, the inspector
   underneath taking the larger share, because on this module the panel is
   where the work happens. That leaves about 200px of map — enough for the
   node you are editing and its neighbours, and NOT enough for a node four
   steps down a chain. Measured without this: tapping the second condition
   left it partly below the fold, so you got its fields and lost sight of
   which node they belonged to.

   ⭐ The whole of the rest of this module needed no JavaScript. Adding a
   node is a toolbar button, configuring it is the panel, deleting it is a
   real button — all of it already works by tap, which is why LAYER 32 is
   otherwise pure CSS. This is the one thing the page cannot express in CSS,
   so it gets wrapped: "not needing JS is not a virtue in itself".

   ⚠️ OBSERVED, NOT WRAPPED, and `#wfDetailTitle` is the observation point
   because it is the single funnel. Every path into the panel — tapping a
   node, tapping bare canvas, `+ Condition`, `+ Action`, applying an AI
   proposal — ends in `showBody(title, id)`, which sets that element's text.
   One observer covers all five and cannot get out of step with call sites
   this file does not own (27c's reasoning, and 30f's).

   ⚠️ And it only fires when a NODE is selected. Tapping bare canvas also
   changes the title (to the workflow's own settings) and must not yank the
   map around — there is nothing selected to bring into view.
   ==================================================================== */
(function () {
    var canvas = document.getElementById('wfCanvas');
    var title  = document.getElementById('wfDetailTitle');
    var wrap   = document.querySelector('.wf-canvas-wrap');
    if (!canvas || !title || !wrap || !window.MutationObserver) return;   // not the editor

    var mq = window.matchMedia('(max-width: 768px)');

    /** Scrolls the Workflow editor's map pane so the selected node sits in view above the inspector on a phone. */
    function reveal() {
        if (!mq.matches) return;
        var sel = canvas.querySelector('.wf-node.selected');
        if (!sel) return;                       // bare canvas — nothing to reveal

        /* The pane's height, not the viewport's: LAYER 32c splits by
           percentage precisely so no number here has to know what the
           toolbar above has wrapped to. */
        var pane = wrap.clientHeight;
        var top  = sel.offsetTop - Math.max(12, (pane - sel.offsetHeight) / 2);
        var left = sel.offsetLeft - Math.max(12, (canvas.clientWidth - sel.offsetWidth) / 2);
        canvas.scrollTop  = Math.max(0, top);
        canvas.scrollLeft = Math.max(0, left);
    }

    /* ⚠️ On the next tick, not synchronously. MutationObserver callbacks are
       microtasks, so reading the layout in the same task reports it as it was
       BEFORE the panel switched bodies and the pane settled — LAYER 30f spent
       a round on exactly that, and the answer was `check what you measured`
       rather than a code change. */
    new MutationObserver(function () {
        setTimeout(reveal, 0);
    }).observe(title, { childList: true, characterData: true, subtree: true });
})();

/* ====================================================================
   SYSTEM WIKI — the folder tree becomes a sheet (LAYER 36c, #1487)

   ITS OWN top-level IIFE, for the reason the blocks above document.

   The browse page is a 280px folder tree beside the file list, which on a
   360px screen leaves the list **80px** — and a 1110px table inside it,
   clipped by two ancestors that both say `overflow: hidden`, so nothing
   reported it.

   The tree cannot become a chip strip the way CMDB's flat class list did:
   the hierarchy IS the information, and `api` and `api/tickets` are
   different places only because the indentation says so. And it should not
   sit above the list either — Ed's own rule from the Contracts round
   (#1375) is that orientation you have already used should not keep taking
   room. So it goes where the Calendar sidebar went: a full-screen sheet
   behind one button, opened when you want to move folders and gone the
   rest of the time.

   What this does, and only when `mq.matches`:
     1. injects a sub-bar above the container with a single button, whose
        label is HARVESTED from the sidebar's own `.sidebar-title` — so
        there are no new translation keys and it is right in all 24
        locales;
     2. moves the REAL `.wiki-sidebar` into a `.mobile-sheet` (LAYER 7's
        chrome) rather than rebuilding it, so `#folderTree` keeps its id
        and the page's own `loadFolderTree()` and `selectFolder()` keep
        working untouched;
     3. closes the sheet when a folder is chosen, because choosing one is
        the whole reason the sheet was open;
     4. pushes a history entry so the DEVICE BACK BUTTON closes it;
     5. puts the sidebar back and removes the chrome if the viewport goes
        wide again — stricter than the tickets/assets one-way precedent,
        and necessary because 36c hides the sidebar inside the container,
        so without the restore a desktop resize strands the tree in a
        hidden sheet.

   Not one line of the page's own script changes.
   ==================================================================== */
(function () {
    var mq = window.matchMedia('(max-width: 768px)');

    var container = document.querySelector('[data-mobile-module="wiki"] .wiki-container');
    if (!container) return;                       // not the wiki browse page

    var sidebar = container.querySelector('.wiki-sidebar');
    if (!sidebar) return;

    /**
     * Translates a key for the System wiki folder-tree sheet, falling back to the given English when the
     * key is missing.
     */
    function tr(key, fallback) {
        if (typeof window.t !== 'function') return fallback;
        var v = window.t(key);
        return (!v || v === key) ? fallback : v;
    }

    /* ⭐ The button's label is the sidebar's own heading, read out of the
       DOM. The page already prints a translated "Folders" there, so there
       is nothing to add to 24 locale files and nothing to get wrong. */
    var titleEl = sidebar.querySelector('.sidebar-title');
    var treeLabel = (titleEl && (titleEl.textContent || '').trim()) || tr('system-wiki.index.folders', 'Folders');

    /* ---- the sub-bar (hidden inline, because @media CSS cannot hide a
            node this file injects — the LAYER 5 rule) ---- */
    var bar = document.createElement('div');
    bar.className = 'mobile-subbar';
    bar.style.display = 'none';
    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'msb-wikitree';
    btn.innerHTML = '📁 <span></span>';
    btn.querySelector('span').textContent = treeLabel;
    btn.setAttribute('aria-label', treeLabel);
    bar.appendChild(btn);
    container.parentNode.insertBefore(bar, container);

    /* ---- the sheet (LAYER 7's .mobile-sheet chrome) ---- */
    var sheet = document.createElement('div');
    sheet.className = 'mobile-sheet mobile-sheet-wikitree';
    sheet.style.display = 'none';
    sheet.innerHTML =
        '<div class="ms-head"><span class="ms-title"></span>' +
        '<button type="button" class="ms-close"></button></div>' +
        '<div class="ms-body"></div>';
    sheet.querySelector('.ms-title').textContent = treeLabel;
    sheet.querySelector('.ms-close').textContent = tr('common.close', 'Close');
    sheet.querySelector('.ms-close').addEventListener('click', close);
    document.body.appendChild(sheet);

    /**
     * Opens the System wiki folder tree as a phone sheet and pushes a history entry so the device Back
     * button closes it.
     */
    function open() {
        if (!mq.matches) return;
        treeIntoSheet();
        sheet.style.display = 'flex';
        history.pushState({ wikiTree: true }, '');
    }
    /** Hides the System wiki folder-tree sheet without touching history. */
    function hide() { sheet.style.display = 'none'; }
    /** Closes the System wiki folder-tree sheet, popping its history entry when there is one. */
    function close() {
        if (history.state && history.state.wikiTree) history.back();
        else hide();
    }
    window.addEventListener('popstate', hide);
    btn.addEventListener('click', open);

    /* Moved LAZILY on first open and moved BACK on the way to desktop.
       Relocating the real node rather than cloning it is what keeps
       `#folderTree` unique — a clone would give the page two elements with
       that id and `loadFolderTree()` would render into whichever came
       first. */
    function treeIntoSheet() {
        if (sheet.contains(sidebar)) return;
        sheet.querySelector('.ms-body').appendChild(sidebar);
    }
    /** Puts the System wiki folder tree back into the page container. */
    function treeBackToPage() {
        if (container.contains(sidebar)) return;
        container.insertBefore(sidebar, container.firstChild);
    }

    /* 3. Choosing a folder closes the sheet — but ONLY a folder that has
          nothing under it. Delegated on the sheet, and NOT
          `preventDefault`ed: the page's own `selectFolder()` is an inline
          `onclick` on the same element and must still run, because it is
          what reloads the list. This only reacts afterwards.

       🔴🔴 THE CONDITION IS THE WHOLE DESIGN, and closing on every tap was
          wrong in a way only driving it showed. `selectFolder()` **expands
          the tapped folder's children as well as selecting it** — that is
          the page's own behaviour, and it is why the tree opens collapsed.
          So a rule that closed the sheet on any row would shut it at the
          exact moment it had just revealed the next level down, and
          `api/tickets` would be **unreachable on a phone** however many
          times you tried: every tap on `api` would filter the list and
          throw away the thing you were navigating towards.

          A parent is a step; a leaf is an arrival. Tapping a parent expands
          it and the sheet stays, tapping a leaf closes it. `renderTree`
          only puts a chevron glyph in `.tree-toggle` when the node has
          children, so the markup already says which is which and nothing
          has to be inferred.

       ⚠️ The chevron itself is excluded separately. It expands a branch in
          place and calls `stopPropagation()` so the folder is not selected,
          so closing on it would be wrong for the same reason twice over. */
    sheet.addEventListener('click', function (e) {
        if (!e.target || !e.target.closest) return;
        if (e.target.closest('.tree-toggle')) return;
        var row = e.target.closest('.tree-item');
        if (!row) return;
        var toggle = row.querySelector('.tree-toggle');
        var hasChildren = !!(toggle && (toggle.textContent || '').trim());
        if (!hasChildren) close();
    });

    /* 5. …and it all goes away above 768px, or a desktop resize leaves the
          folder tree inside a hidden sheet with the page's own copy of it
          display:none in the container. */
    function sync() {
        if (mq.matches) {
            bar.style.display = '';
        } else {
            hide();
            treeBackToPage();
            bar.style.display = 'none';
        }
    }
    sync();
    if (mq.addEventListener) { mq.addEventListener('change', sync); }
    else if (mq.addListener) { mq.addListener(sync); }
})();

/* ============================================================================
   LAYER 37 - Tickets rota: three readings of one grid.

   The rota is a CSS grid of `160px repeat(N, 1fr)` - a name column and N days,
   so six columns at days-5. Section 11: a sideways scroller stops preserving a
   comparison past about four. Ed's decision: WHICH reading you want is a
   personal preference, so all three stay, flipped by a sticky footer.

   🔴 WHAT THE FIRST ATTEMPT GOT WRONG, because it is the whole reason this is
   built the way it is now. The chooser was the grid's own cells: tap a day
   heading to pick the day, tap a name to pick the analyst. But the rule that
   hid the other days ALSO hid the other day headings, and the rule that hid the
   other analysts ALSO hid their name cells. So each view showed exactly one
   choice and offered no way to reach another. Ed found both immediately.

   The probe did not, and could not: it counted visible cells, measured widths,
   confirmed the empty state survived and reported all three views working. It
   never asked "can you now change which day?" - the second tap again.

   🔑 So the chooser is no longer made of the things being filtered. A strip of
   chips sits above the grid, its labels HARVESTED from the cells' own text, so
   hiding cells cannot take the chooser with it and no new strings are invented.

   Copy / Paste week are RELOCATED into the footer, not cloned - rota.js talks
   to them by id and two #rotaCopyWeekBtn would be two bugs. Same move as the
   calendar's 16a: the real node goes, and comes back when the viewport leaves
   mobile.
   ========================================================================== */
(function () {
    'use strict';

    if (!document.body || document.body.getAttribute('data-mobile-page') !== 'tickets-rota') return;

    var mq = window.matchMedia('(max-width: 768px)');
    var grid = document.getElementById('rotaGrid');
    var container = document.querySelector('.rota-container');
    var header = document.querySelector('.rota-header');
    if (!grid || !container || !header) return;

    var STORE = 'freeitsm.rota.mobileView';
    var VIEWS = ['day', 'analyst', 'week'];
    var view = 'day';
    try {
        var saved = localStorage.getItem(STORE);
        if (VIEWS.indexOf(saved) !== -1) view = saved;
    } catch (e) { /* private mode: the default is fine */ }

    var chosenCol = null;      // which day, in day view
    var chosenRow = null;      // which analyst, in analyst view

    /* Prefer the module's own translations; fall back only if a key is
       missing, which can happen if a page exports fewer namespaces. */
    function tr(key, fallback) {
        if (typeof window.t !== 'function') return fallback;
        var v = window.t(key);
        return (!v || v === key) ? fallback : v;
    }

    /* Columns per row, read from the class rota.js sets on the grid. */
    function colCount() {
        var m = /\bdays-(\d+)\b/.exec(grid.className);
        return m ? (parseInt(m[1], 10) + 1) : 6;
    }

    var ICONS = {
        day: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="17" rx="2"/><path d="M3 10h18M8 2v4M16 2v4"/><rect x="7" y="13" width="5" height="4" rx="1" fill="currentColor" stroke="none"/></svg>',
        analyst: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 3.6-6 8-6s8 2 8 6"/></svg>',
        week: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="17" rx="2"/><path d="M3 10h18M9 10v11M15 10v11"/></svg>'
    };
    var LABELS = {
        /** Returns the translated label for the Tickets rota Day view. */
        day:     function () { return tr('common.view_day', 'Day'); },
        /** Returns the translated label for the Tickets rota Analyst view. */
        analyst: function () { return tr('tickets.group_analyst', 'Analyst'); },
        /** Returns the translated label for the Tickets rota Week view. */
        week:    function () { return tr('common.view_week', 'Week'); }
    };

    var bar = null, viewsWrap = null, actionsWrap = null, chooser = null;

    // ---- the sticky footer -------------------------------------------------
    /**
     * Builds the Tickets rota phone footer, with a slot for Copy/Paste week and the Day, Analyst and Week
     * view buttons, once.
     */
    function buildBar() {
        if (bar) return;
        bar = document.createElement('div');
        bar.className = 'rota-viewbar';

        actionsWrap = document.createElement('div');
        actionsWrap.className = 'rota-vb-actions';

        viewsWrap = document.createElement('div');
        viewsWrap.className = 'rota-vb-views';
        viewsWrap.setAttribute('role', 'group');
        VIEWS.forEach(function (v) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'rota-vb-btn';
            b.dataset.view = v;
            b.innerHTML = ICONS[v] + '<span>' + LABELS[v]() + '</span>';
            b.setAttribute('aria-label', LABELS[v]());
            b.addEventListener('click', function () { setView(v); });
            viewsWrap.appendChild(b);
        });

        bar.appendChild(actionsWrap);      // Copy / Paste, where Ed asked for them
        bar.appendChild(viewsWrap);        // the three readings
        document.body.appendChild(bar);
    }

    /* Move the real Copy / Paste buttons, never copies of them: rota.js finds
       them with getElementById and toggles Paste's display, so a clone would
       leave it talking to the one still in the header. */
    function placeActions(intoFooter) {
        var copyBtn = document.getElementById('rotaCopyWeekBtn');
        var pasteBtn = document.getElementById('rotaPasteWeekBtn');
        var home = document.querySelector('.rota-actions');
        if (!copyBtn || !home || !actionsWrap) return;
        var target = intoFooter ? actionsWrap : home;
        if (copyBtn.parentElement !== target) target.appendChild(copyBtn);
        if (pasteBtn && pasteBtn.parentElement !== target) target.appendChild(pasteBtn);
    }

    /** Marks the Tickets rota footer button for the current view as pressed. */
    function syncBarPressed() {
        if (!viewsWrap) return;
        Array.prototype.forEach.call(viewsWrap.querySelectorAll('.rota-vb-btn'), function (b) {
            b.setAttribute('aria-pressed', b.dataset.view === view ? 'true' : 'false');
        });
    }

    /* The footer's height is not a constant - it holds two rows, and Paste
       appears and disappears. Measure it and let the CSS reserve exactly that
       much, or the last analyst row hides behind it. */
    function reserveSpace() {
        if (!bar) return;
        var h = Math.ceil(bar.getBoundingClientRect().height);
        document.body.style.setProperty('--rota-bar-h', h + 'px');
    }

    // ---- the chooser strip -------------------------------------------------
    /** Builds the Tickets rota chooser strip under the header, whose chips pick the day or analyst to show, once. */
    function buildChooser() {
        if (chooser) return;
        chooser = document.createElement('div');
        chooser.className = 'rota-chooser';
        chooser.addEventListener('click', function (e) {
            var chip = e.target.closest ? e.target.closest('.rota-ch-btn') : null;
            if (!chip) return;
            if (view === 'day')     chosenCol = parseInt(chip.dataset.col, 10) || 0;
            if (view === 'analyst') chosenRow = parseInt(chip.dataset.row, 10) || 0;
            apply();
        });
        header.parentNode.insertBefore(chooser, header.nextSibling);
    }

    /* Labels harvested from the grid's own cells (section 21): the day chips
       read the day name and number the page already rendered, the analyst chips
       read the name. Nothing invented, so it is right in all 24 locales. */
    function renderChooser() {
        if (!chooser) return;
        chooser.innerHTML = '';
        if (view === 'week') return;

        if (view === 'day') {
            Array.prototype.forEach.call(
                grid.querySelectorAll('.rota-col-header.rota-line-head'), function (head) {
                    var name = head.querySelector('.day-name');
                    var date = head.querySelector('.day-date');
                    var chip = document.createElement('button');
                    chip.type = 'button';
                    chip.className = 'rota-ch-btn';
                    chip.dataset.col = head.dataset.col;
                    chip.innerHTML =
                        '<span class="rota-ch-top">' + (name ? name.textContent : '') + '</span>' +
                        '<span class="rota-ch-sub">' + (date ? date.textContent : '') + '</span>';
                    if (head.classList.contains('today')) chip.classList.add('rota-ch-today');
                    chooser.appendChild(chip);
                });
        } else {
            Array.prototype.forEach.call(
                grid.querySelectorAll('.rota-analyst-name'), function (cell) {
                    var chip = document.createElement('button');
                    chip.type = 'button';
                    chip.className = 'rota-ch-btn rota-ch-wide';
                    chip.dataset.row = cell.dataset.row;
                    chip.innerHTML = '<span class="rota-ch-top">' + cell.textContent.trim() + '</span>';
                    chooser.appendChild(chip);
                });
        }
        syncChooserPressed();
    }

    /** Marks the chosen day or analyst chip in the Tickets rota chooser and scrolls it into sight. */
    function syncChooserPressed() {
        if (!chooser) return;
        Array.prototype.forEach.call(chooser.querySelectorAll('.rota-ch-btn'), function (chip) {
            var on = (view === 'day')
                ? (parseInt(chip.dataset.col, 10) === chosenCol)
                : (parseInt(chip.dataset.row, 10) === chosenRow);
            chip.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
        var cur = chooser.querySelector('.rota-ch-btn[aria-pressed="true"]');
        if (cur && cur.scrollIntoView) {
            // Keep the chosen chip in sight when the week changes.
            cur.scrollIntoView({ block: 'nearest', inline: 'nearest' });
        }
    }

    /**
     * Switches the Tickets rota phone view (day, analyst or week), remembers it in localStorage and
     * re-applies the grid filtering.
     */
    function setView(v) {
        view = v;
        try { localStorage.setItem(STORE, v); } catch (e) { /* not essential */ }
        document.body.setAttribute('data-rota-view', v);
        syncBarPressed();
        apply();
    }

    /* Day defaults to today when this week holds it; analyst to the first row. */
    function defaults() {
        var cols = colCount();
        if (chosenCol === null) {
            var today = grid.querySelector('.rota-col-header.rota-line-head.today');
            chosenCol = today ? (parseInt(today.dataset.col, 10) || 0) : 0;
        }
        if (chosenRow === null) {
            var firstName = grid.querySelector('.rota-analyst-name');
            chosenRow = firstName ? (parseInt(firstName.dataset.row, 10) || 0) : 0;
        }
        if (chosenCol > cols - 2) chosenCol = 0;
    }

    /** Removes the phone hide class and date labels from every Tickets rota grid cell. */
    function clearTags() {
        Array.prototype.forEach.call(grid.children, function (el) {
            el.classList.remove('rota-m-hide');
            el.removeAttribute('data-mlabel');
        });
    }

    /* The analyst view labels each stacked cell with its date, and it must be
       the format the operator chose in preferences.

       🔴 fmtNaiveDate, NOT fmtDate. A rota day is a NAIVE calendar date - the
       third date kind - and fmtDate treats its argument as a UTC instant and
       converts it into the viewer's zone, which moves a date across midnight
       for anybody west of UTC. The label would be a day out for some people
       and right for everybody testing it in London. */
    function dayLabel(iso) {
        if (!iso) return '';
        if (typeof window.fmtNaiveDate === 'function') {
            var v = window.fmtNaiveDate(iso);
            if (v) return v;
        }
        return iso;                        // never leave the cell unlabelled
    }

    /**
     * Hides the Tickets rota grid cells outside the chosen day or analyst on a phone, labels stacked
     * analyst cells with their dates and redraws the chooser.
     */
    function apply() {
        if (!mq.matches) { clearTags(); return; }
        defaults();
        var cols = colCount();
        var kids = grid.children;

        clearTags();
        renderChooser();

        if (view !== 'week') {
            for (var i = 0; i < kids.length; i++) {
                var el = kids[i];

                /* Section 11: do not swallow the empty state. rota.js renders
                   "no analysts" as one div spanning `grid-column: 1 / -1`; it
                   sits at an arbitrary index and the modulo would hide it like
                   any other cell, deleting the only thing on screen that says
                   why the page is blank. */
                if (el.classList.contains('rota-empty')) continue;

                var col = i % cols;                 // 0 is the name column
                var row = Math.floor(i / cols);     // 0 is the heading row
                var show;

                if (view === 'day') {
                    // The headings live in the chooser now, so the whole
                    // heading row goes: name column plus the chosen day.
                    show = (row > 0) && (col === 0 || col === chosenCol + 1);
                } else {
                    // One analyst's days, stacked. The name is in the chooser,
                    // and each cell carries its own date as a label.
                    show = (row === chosenRow + 1) && (col > 0);
                    // Every cell gets the label, including an empty one: the
                    // date is the point of the row, so a blank day still has
                    // to say which day it is.
                    if (show && el.dataset.date) el.setAttribute('data-mlabel', dayLabel(el.dataset.date));
                }
                if (!show) el.classList.add('rota-m-hide');
            }
        }
        syncChooserPressed();
        reserveSpace();
    }

    /* rota.js replaces the grid's entire innerHTML on a week change, which
       throws the tags away AND replaces the cells the chooser was harvested
       from. Both have to be redone, or the view works until the first tap of
       the next-week arrow and then silently reverts. */
    var mo = new MutationObserver(function () {
        var cols = colCount();
        if (chosenCol !== null && chosenCol > cols - 2) chosenCol = 0;
        if (chosenRow !== null && !grid.querySelector('.rota-analyst-name[data-row="' + chosenRow + '"]')) {
            chosenRow = null;
        }
        apply();
    });
    mo.observe(grid, { childList: true });

    /* Paste appears only once a week has been copied, so the footer changes
       height after rota.js shows it. Re-measure when it does. */
    var pasteBtn = document.getElementById('rotaPasteWeekBtn');
    if (pasteBtn) {
        new MutationObserver(reserveSpace).observe(pasteBtn, { attributes: true, attributeFilter: ['style'] });
    }

    /* Today changed the week and left the chosen day alone, so on the current
       week it looked like a button that did nothing: the same column index was
       still selected. Wrap it - section 1, extend the page's JS from outside -
       and drop the choice so defaults() picks today again.
       mobile.js loads after rota.js, so the global is already there. */
    if (typeof window.goToThisWeek === 'function') {
        var rotaGoToThisWeek = window.goToThisWeek;
        /** Wraps the rota's goToThisWeek so on a phone the chosen day resets and defaults back to today. */
        window.goToThisWeek = function () {
            if (mq.matches) chosenCol = null;
            return rotaGoToThisWeek.apply(this, arguments);
        };
    }

    /**
     * Sets up the Tickets rota footer and chooser at phone width, or on desktop puts Copy/Paste back and
     * removes every phone-only change.
     */
    function sync() {
        if (mq.matches) {
            buildBar();
            buildChooser();
            placeActions(true);
            if (bar) bar.style.display = '';
            if (chooser) chooser.style.display = '';
            document.body.setAttribute('data-rota-view', view);
            syncBarPressed();
            apply();
        } else {
            // Desktop must look exactly as it did before this layer existed:
            // the buttons go home, the injected furniture is hidden, the
            // attribute and the measured variable come off.
            placeActions(false);
            if (bar) bar.style.display = 'none';
            if (chooser) { chooser.style.display = 'none'; chooser.innerHTML = ''; }
            document.body.removeAttribute('data-rota-view');
            document.body.style.removeProperty('--rota-bar-h');
            clearTags();
        }
    }
    sync();
    if (mq.addEventListener) { mq.addEventListener('change', sync); }
    else if (mq.addListener) { mq.addListener(sync); }
})();

/* ============================================================================
   LAYER 39a - a list-and-detail page as a pane stack: Tickets > Users, and
   (LAYER 43) Assets > Users, which is the same shape with assets in it.

   🔴 Tapping a user "did nothing", and so did tapping a group. Both were
   working perfectly: measured after a tap, `.user-detail-container` held 1748
   characters of freshly loaded detail. It is just that the pane is
   `flex: 1 1 0` beside a list that is `width: 400px; min-width: 300px`, so on
   a 360px screen the list takes the whole width and the detail is left
   ZERO PIXELS WIDE, parked at x=360.

   🔑 Nothing was broken, so nothing could be found by looking for a break.
   The fault is the oldest one in this rollout: a fixed-width pane beside a
   flexible one on a screen narrower than the fixed pane.

   ⭐ One block, a list of pages (extract on the second use - Mobile: Assets).
   Each entry names the two panes and the globals that open a record:
     page         the body's data-mobile-page
     list/detail  the two panes
     wraps        globals that open a record; wrapped, never edited (§1)
     deepLink     a query parameter that opens straight to a record. Assets
                  calls selectPerson() inline for ?user_id=, BEFORE this file
                  loads, so the wrap never sees it and the stack would sit on
                  the list with the person loaded out of sight.
   ========================================================================== */
(function () {
    'use strict';

    var STACKS = [
        /* Both users and groups render into the one detail container -
           selectGroup() redraws the whole pane - so one stack serves both. */
        { page: 'tickets-users', list: '.users-list-container',
          detail: '#userDetail, .user-detail-container',
          wraps: ['selectUser', 'selectGroup'], deepLink: 'user_id' },
        { page: 'assets-users', list: '.au-wrap > .au-panel:first-child',
          detail: '#auDetail',
          wraps: ['selectPerson'], deepLink: 'user_id' }
    ];

    var cfg = null;
    for (var i = 0; i < STACKS.length; i++) {
        if (document.body && document.body.getAttribute('data-mobile-page') === STACKS[i].page) { cfg = STACKS[i]; break; }
    }
    if (!cfg) return;

    var mq = window.matchMedia('(max-width: 768px)');
    var detail = document.querySelector(cfg.detail);
    var list = document.querySelector(cfg.list);
    if (!detail || !list) return;

    /**
     * Translates a key for the users pane-stack Back button, falling back to the given English when the
     * key is missing.
     */
    function tr(key, fallback) {
        if (typeof window.t !== 'function') return fallback;
        var v = window.t(key);
        return (!v || v === key) ? fallback : v;
    }

    var back = null;

    /* 🔴 The open-a-record functions REDRAW the detail pane wholesale, which
       throws this button away with everything else. Exactly the same fault as
       the rota chooser: anything injected into a pane a page re-renders has to
       be put back, and the only reliable trigger is watching the pane. */
    function buildBack() {
        if (back && back.isConnected) return;
        if (back) { detail.insertBefore(back, detail.firstChild); return; }
        back = document.createElement('button');
        back.type = 'button';
        back.className = 'users-mobile-back';
        /* The label is an existing, already-translated string. */
        back.innerHTML =
            '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" ' +
            'aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg>' +
            '<span>' + tr('common.back', 'Back') + '</span>';
        back.addEventListener('click', function () { showPane('list'); });
        detail.insertBefore(back, detail.firstChild);
    }

    /**
     * Shows the list or detail pane of a users pane stack (Tickets or Assets Users) on a phone, starting a
     * newly opened record at the top.
     */
    function showPane(which) {
        document.body.setAttribute('data-users-pane', which);
        if (which === 'detail') {
            // A new record starts at the top, not wherever the last one was read.
            detail.scrollTop = 0;
        }
    }

    /* Wrap rather than edit (§1). The pages call these globals from the row
       markup they generate, so wrapping catches every row including the ones
       drawn after a search or a re-render - which a listener bound to the rows
       would not. */
    cfg.wraps.forEach(function (name) {
        var orig = window[name];
        if (typeof orig !== 'function') return;
        window[name] = function () {
            var out = orig.apply(this, arguments);
            if (mq.matches) {
                // These are async and redraw the pane; switching now is still
                // correct because the pane is what we are revealing.
                showPane('detail');
            }
            return out;
        };
    });

    /* Put it back after every redraw of the pane. */
    new MutationObserver(function () {
        if (mq.matches) buildBack();
    }).observe(detail, { childList: true });

    var linked = false;
    if (cfg.deepLink) {
        try { linked = parseInt(new URLSearchParams(window.location.search).get(cfg.deepLink) || '', 10) > 0; } catch (e) {}
    }

    /**
     * Sets up the users pane stack's Back button and starting pane at phone width (the detail pane for a
     * user_id deep link), or removes it on desktop.
     */
    function sync() {
        if (mq.matches) {
            buildBack();
            if (back) back.style.display = '';
            if (!document.body.getAttribute('data-users-pane')) showPane(linked ? 'detail' : 'list');
        } else {
            // Desktop is a two-pane screen and must stay one.
            if (back) back.style.display = 'none';
            document.body.removeAttribute('data-users-pane');
        }
    }
    sync();
    if (mq.addEventListener) { mq.addEventListener('change', sync); }
    else if (mq.addListener) { mq.addListener(sync); }
})();

/* ============================================================================
   LAYER 39a2 - Tickets -> Users: a user's actions in a sticky footer (Ed)

   People / Edit / Manager access / Delete wrapped under the name and scrolled
   away with it. They move to a footer pinned to the bottom, as icons - the
   Domains 41i shape:

   - The REAL buttons move, never copies, and each one's words go into
     aria-label (an icon has no name).
   - selectUser() redraws #userDetail wholesale, so the footer is refilled on
     every redraw (watched, as the Back button is); the previous user's
     buttons simply go with the old markup.
   - A group (selectGroup draws into the same pane) has none of the four, so
     the footer hides. "Add to address book" stays in the header.
   - Above 768px the buttons go back where they were.
   ========================================================================== */
(function () {
    'use strict';

    if (!document.body || document.body.getAttribute('data-mobile-page') !== 'tickets-users') return;
    var detail = document.getElementById('userDetail');
    if (!detail) return;
    var mq = window.matchMedia('(max-width: 768px)');

    /** Wraps SVG path markup in a stroked 24px icon for the Tickets Users phone action footer. */
    var SVG = function (paths) {
        return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" ' +
               'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + paths + '</svg>';
    };
    // Matched by what each control does, not by its (translated) words.
    var ACTIONS = [
        { sel: 'a[href*="person"]',
          icon: SVG('<circle cx="12" cy="8" r="4"/><path d="M4 21v-1a7 7 0 0 1 16 0v1"/>') },
        { sel: 'button[onclick^="openUserModal"]',
          icon: SVG('<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/>') },
        { sel: 'a[href^="manager-access.php"]',
          icon: SVG('<path d="M12 2l8 4v6c0 5-3.5 8.5-8 10-4.5-1.5-8-5-8-10V6z"/><path d="M9 12l2 2 4-4"/>') },
        { sel: 'button[onclick^="deleteUser"]', danger: true,
          icon: SVG('<polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6M14 11v6"/><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/>') }
    ];

    var footer = document.createElement('div');
    footer.className = 'users-detail-bar';
    footer.style.display = 'none';
    document.body.appendChild(footer);
    var saved = [];

    /**
     * Puts the Tickets Users action buttons back into the user's header with their original text and
     * empties the phone footer.
     */
    function restore() {
        saved.forEach(function (s) {
            if (!s.parent.isConnected) return;          // that user's markup is gone
            s.el.innerHTML = s.html;
            s.el.removeAttribute('aria-label');
            s.el.removeAttribute('title');
            s.el.classList.remove('udb-btn', 'udb-danger');
            s.parent.insertBefore(s.el, s.next);
        });
        saved = [];
        footer.innerHTML = '';
    }

    /**
     * Moves the open user's People, Edit, Manager access and Delete buttons into the phone footer as
     * icons, hiding the footer when there are none (a group).
     */
    function fill() {
        restore();
        var actions = detail.querySelector('.user-detail-header > div > div:last-child');
        if (!actions) { footer.style.display = 'none'; document.body.classList.remove('has-users-bar'); return; }
        ACTIONS.forEach(function (a) {
            var el = actions.querySelector(a.sel);
            if (!el) return;
            saved.push({ el: el, html: el.innerHTML, parent: el.parentNode, next: el.nextSibling });
            var label = (el.textContent || '').replace(/\s+/g, ' ').trim();
            el.innerHTML = a.icon;
            if (label) { el.setAttribute('aria-label', label); el.title = label; }
            el.classList.add('udb-btn');
            if (a.danger) el.classList.add('udb-danger');
            footer.appendChild(el);
        });
        var any = footer.children.length > 0;
        footer.style.display = any ? '' : 'none';
        document.body.classList.toggle('has-users-bar', any);
    }

    var busy = false;
    new MutationObserver(function () {
        if (busy || !mq.matches) return;
        busy = true;
        try { fill(); } finally { busy = false; }
    }).observe(detail, { childList: true });

    /** Fills the Tickets Users action footer at phone width, or on desktop puts the buttons back and hides it. */
    function sync() {
        if (mq.matches) { fill(); }
        else {
            restore();
            footer.style.display = 'none';
            document.body.classList.remove('has-users-bar');
        }
    }
    sync();
    if (mq.addEventListener) { mq.addEventListener('change', sync); }
    else if (mq.addListener) { mq.addListener(sync); }
})();

/* ============================================================================
   LAYER 39b - the tickets calendar's ticket modal: icon buttons on a phone.

   Ed's request, and the footer is four controls wide: Close, Open in inbox,
   Clear schedule, Save. At 360px they wrap into a stack that pushes the modal
   body off the screen.

   ⚠️ The icons cannot come from CSS. `content:` on a pseudo-element could draw
   one, but the LABEL still has to go, and an icon-only button with no text has
   no accessible name. So the real text is harvested into `aria-label` and the
   button's markup is swapped - and put back, exactly as it was, the moment the
   viewport leaves mobile. That is the same rule that caught a `title`
   attribute leaking a hover tooltip onto five desktop buttons: an attribute
   cannot be set from a media query, so it has to be removed again by hand.
   ========================================================================== */
(function () {
    'use strict';

    if (!document.body || document.body.getAttribute('data-mobile-page') !== 'tickets-calendar') return;

    var mq = window.matchMedia('(max-width: 768px)');
    var footer = document.querySelector('#ticketModal .modal-footer');
    if (!footer) return;

    var ICONS = {
        close:    '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 6 6 18M6 6l12 12"/></svg>',
        inbox:    '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 12h5l2 3h4l2-3h5"/><path d="M5 5h14l2 7v5a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-5z"/></svg>',
        unschedule:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="17" rx="2"/><path d="M3 10h18M8 2v4M16 2v4"/><path d="M9 15l6 4M15 15l-6 4"/></svg>',
        save:     '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><path d="M17 21v-8H7v8M7 3v5h8"/></svg>'
    };

    /* Which icon belongs to which control, by the handler the page already
       wrote - not by position, which a future edit would quietly change. */
    function iconFor(el) {
        var on = (el.getAttribute('onclick') || '');
        if (el.id === 'ticketModalLink') return ICONS.inbox;
        if (/closeTicketModal/.test(on)) return ICONS.close;
        if (/unschedule/i.test(on)) return ICONS.unschedule;
        if (/save/i.test(on)) return ICONS.save;
        return null;
    }

    var swapped = [];

    /** Swaps the tickets calendar modal's footer buttons for icons, moving each label into aria-label. */
    function toIcons() {
        if (swapped.length) return;
        Array.prototype.forEach.call(footer.querySelectorAll('.btn'), function (el) {
            var icon = iconFor(el);
            if (!icon) return;
            var label = (el.textContent || '').trim();
            swapped.push({ el: el, html: el.innerHTML, hadAria: el.hasAttribute('aria-label') });
            el.innerHTML = icon;
            // display:none on a label removes it from the accessibility tree,
            // so the name has to be restated here.
            if (label) el.setAttribute('aria-label', label);
            el.classList.add('cal-btn-icon');
        });
    }

    /** Restores the tickets calendar modal's footer buttons to their original text. */
    function toText() {
        swapped.forEach(function (s) {
            s.el.innerHTML = s.html;
            if (!s.hadAria) s.el.removeAttribute('aria-label');
            s.el.classList.remove('cal-btn-icon');
        });
        swapped = [];
    }

    /** Shows the tickets calendar modal's footer buttons as icons at phone width and as text on desktop. */
    function sync() { if (mq.matches) toIcons(); else toText(); }
    sync();
    if (mq.addEventListener) { mq.addEventListener('change', sync); }
    else if (mq.addListener) { mq.addListener(sync); }
})();

/* ============================================================================
   LAYER 40c - Checklists editor: Back and Save move to a sticky footer.

   Ed's request. The editor's top bar carries Back, the title, an unsaved-changes
   flag and Save, which at 360px leaves the title almost nothing; and Save is the
   control you reach for after scrolling to the bottom of a long template, which
   is the far end of the page from where it lives.

   The REAL nodes are relocated, not cloned: `#edSave` has a click handler bound
   in the page's own script and `#edBack` is an <a> carrying the href, so a copy
   would be a button that does nothing next to an original that still works. They
   go home when the viewport leaves mobile.

   ⚠️ The icons cannot come from CSS. An icon-only control with no text has no
   accessible name, so each one's own already-translated label is harvested into
   `aria-label` and the markup is restored exactly on the way back - the same
   rule as the calendar modal in LAYER 39b.
   ========================================================================== */
(function () {
    'use strict';

    if (!document.body || document.body.getAttribute('data-mobile-page') !== 'checklists-edit') return;

    var mq = window.matchMedia('(max-width: 768px)');
    var back = document.getElementById('edBack');
    var save = document.getElementById('edSave');
    var bar = document.querySelector('.ed-bar');
    if (!back || !save || !bar) return;

    var ICONS = {
        edBack: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg>',
        edSave: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><path d="M17 21v-8H7v8M7 3v5h8"/></svg>'
    };

    var footer = null;
    var saved = [];          // original markup, so desktop gets it back exactly

    /** Creates the Checklists editor's phone footer bar, once. */
    function build() {
        if (footer) return;
        footer = document.createElement('div');
        footer.className = 'ed-mobile-bar';
        document.body.appendChild(footer);
    }

    /**
     * Moves the Checklists editor's Back and Save into the phone footer as icons, moving each label into
     * aria-label.
     */
    function toIcons() {
        if (saved.length) return;
        [back, save].forEach(function (el) {
            saved.push({ el: el, html: el.innerHTML, parent: el.parentNode, next: el.nextSibling,
                         hadAria: el.hasAttribute('aria-label') });
            var label = (el.textContent || '').trim();
            el.innerHTML = ICONS[el.id] || '';
            if (label) el.setAttribute('aria-label', label);
            el.classList.add('ed-mb-btn');
            footer.appendChild(el);
        });
    }

    /** Puts the Checklists editor's Back and Save back where they were, with their original text. */
    function toText() {
        saved.forEach(function (s) {
            s.el.innerHTML = s.html;
            if (!s.hadAria) s.el.removeAttribute('aria-label');
            s.el.classList.remove('ed-mb-btn');
            // Back exactly where it was, not merely back into the bar.
            s.parent.insertBefore(s.el, s.next);
        });
        saved = [];
    }

    /* The footer is fixed, so the editor needs to reserve its height or the last
       step sits behind it. Measured rather than assumed - the bar is one row
       here, but a constant is wrong in whichever state you did not measure. */
    function reserve() {
        if (!footer) return;
        document.body.style.setProperty('--ed-bar-h',
            Math.ceil(footer.getBoundingClientRect().height) + 'px');
    }

    /**
     * Shows the Checklists editor's Back/Save footer at phone width, or on desktop restores the buttons
     * and drops the reserved height.
     */
    function sync() {
        if (mq.matches) {
            build();
            footer.style.display = '';
            toIcons();
            reserve();
        } else {
            toText();
            if (footer) footer.style.display = 'none';
            document.body.style.removeProperty('--ed-bar-h');
        }
    }
    sync();
    if (mq.addEventListener) { mq.addEventListener('change', sync); }
    else if (mq.addListener) { mq.addListener(sync); }
})();

/* ============================================================================
   LAYER 40e - Checklists list: the scope panel becomes a sheet.

   Ed: "the top half of the screen which is used to set the scope - can this be
   moved to its own full screen panel which you access by an icon in a sticky
   footer". That is §4's section sheet, and the module is a good candidate: the
   sidebar is a New button, a search box and THREE filter groups (scope,
   categories, roles), which is most of a phone screen before a single template
   is shown.

   The REAL `.chk-sidebar` is relocated into the sheet, not cloned - the filter
   links call `setScopeFilter(..., this)` and friends with `this`, and the
   active-link bookkeeping is done by walking `.scope-link` / `.cat-link` /
   `.role-link`, so a second copy would leave two sets of links disagreeing
   about which one is active. It goes home when the viewport leaves mobile:
   the calendar's 16a move.

   🔑 The sheet closes when a FILTER is tapped, because that is an arrival -
   you have chosen, and the thing you chose is behind the sheet. It does NOT
   close on the search box or on "Manage", which are not arrivals. The System
   Wiki round is the reason that distinction is written down: closing on every
   tap there would have made a whole branch unreachable.
   ========================================================================== */
(function () {
    'use strict';

    if (!document.body || document.body.getAttribute('data-mobile-page') !== 'checklists') return;

    var mq = window.matchMedia('(max-width: 768px)');
    var sidebar = document.querySelector('.chk-sidebar');
    var layout = document.querySelector('.chk-layout');
    if (!sidebar || !layout) return;

    var home = { parent: sidebar.parentNode, next: sidebar.nextSibling };

    /**
     * Translates a key for the Checklists list filter sheet, falling back to the given English when the
     * key is missing.
     */
    function tr(key, fallback) {
        if (typeof window.t !== 'function') return fallback;
        var v = window.t(key);
        return (!v || v === key) ? fallback : v;
    }

    var ICONS = {
        filter: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M3 5h18M7 12h10M10 19h4"/></svg>',
        close:  '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>'
    };

    var sheet = null, sheetBody = null, bar = null;

    /**
     * Builds the Checklists list filter sheet and its Filters footer button, closing the sheet when a
     * filter link is tapped, once.
     */
    function build() {
        if (sheet) return;

        sheet = document.createElement('div');
        sheet.className = 'chk-sheet';
        sheet.setAttribute('role', 'dialog');
        sheet.setAttribute('aria-modal', 'true');

        var head = document.createElement('div');
        head.className = 'chk-sheet-head';
        var title = document.createElement('span');
        title.className = 'chk-sheet-title';
        title.textContent = tr('common.filter', 'Filters');
        var close = document.createElement('button');
        close.type = 'button';
        close.className = 'chk-sheet-close';
        close.innerHTML = ICONS.close;
        close.setAttribute('aria-label', tr('common.close', 'Close'));
        close.addEventListener('click', function () { setOpen(false); });
        head.appendChild(title);
        head.appendChild(close);

        sheetBody = document.createElement('div');
        sheetBody.className = 'chk-sheet-body';

        sheet.appendChild(head);
        sheet.appendChild(sheetBody);
        document.body.appendChild(sheet);

        bar = document.createElement('div');
        bar.className = 'chk-fbar';
        var open = document.createElement('button');
        open.type = 'button';
        open.className = 'chk-fbar-btn';
        open.innerHTML = ICONS.filter + '<span>' + tr('common.filter', 'Filters') + '</span>';
        open.setAttribute('aria-label', tr('common.filter', 'Filters'));
        open.addEventListener('click', function () { setOpen(true); });
        bar.appendChild(open);
        document.body.appendChild(bar);

        /* An arrival closes the sheet; a search keystroke or "Manage" does not.
           Delegated, because the category and role links are rendered from the
           page's own data and a listener per link would miss any redraw. */
        sheetBody.addEventListener('click', function (e) {
            var link = e.target.closest ? e.target.closest('.chk-filter-link') : null;
            if (link) setOpen(false);
        });
    }

    /** Opens or closes the Checklists list filter sheet via body[data-chk-sheet]. */
    function setOpen(open) {
        document.body.setAttribute('data-chk-sheet', open ? 'open' : 'closed');
        if (open && sheetBody) sheetBody.scrollTop = 0;
    }

    /** Moves the Checklists sidebar into the filter sheet, or back to its place in the page. */
    function place(intoSheet) {
        if (intoSheet) {
            if (sheetBody && sidebar.parentNode !== sheetBody) sheetBody.appendChild(sidebar);
        } else if (sidebar.parentNode !== home.parent) {
            home.parent.insertBefore(sidebar, home.next);
        }
    }

    /** Records the Checklists filter footer's height in --chk-bar-h so the list is not hidden behind it. */
    function reserve() {
        if (!bar) return;
        document.body.style.setProperty('--chk-bar-h',
            Math.ceil(bar.getBoundingClientRect().height) + 'px');
    }

    /** Moves the Checklists sidebar into a sheet with a footer button at phone width, or puts it back on desktop. */
    function sync() {
        if (mq.matches) {
            build();
            place(true);
            if (bar) bar.style.display = '';
            if (!document.body.getAttribute('data-chk-sheet')) setOpen(false);
            reserve();
        } else {
            place(false);
            if (bar) bar.style.display = 'none';
            if (sheet) sheet.style.display = 'none';
            document.body.removeAttribute('data-chk-sheet');
            document.body.style.removeProperty('--chk-bar-h');
        }
    }
    sync();
    if (mq.addEventListener) { mq.addEventListener('change', sync); }
    else if (mq.addListener) { mq.addListener(sync); }
})();

/* ==========================================================================
   LAYER 41 - Domains: the register's sidebar as a sheet (Techniques §4)

   Search, ten views and six filters stacked above the list on a phone, a
   screen and a half before the first domain. The REAL `.dom-sidebar` node
   moves into a full-screen sheet opened from a Filters bar at the bottom,
   and moves home again when the viewport leaves mobile - so every listener
   domains-register.js attached to it keeps working, and desktop never sees
   the sheet or the bar.

   🔑 The sheet closes when a VIEW is tapped - that is an arrival, and what
   you chose is behind the sheet. It stays open for the search box and the
   filter drop-downs, because you often set several (System Wiki's lesson:
   closing on every tap can make the next choice unreachable).

   The bar shows the current view beside "Filters", harvested from the
   view's own button, so the list's state is visible without opening the
   sheet and no string is invented.
   ========================================================================== */
(function () {
    'use strict';

    if (!document.body || document.body.getAttribute('data-mobile-page') !== 'domains-register') return;

    var mq = window.matchMedia('(max-width: 768px)');
    var sidebar = document.querySelector('.dom-sidebar');
    if (!sidebar) return;

    var home = { parent: sidebar.parentNode, next: sidebar.nextSibling };

    /**
     * Translates a key for the Domains register filter sheet, falling back to the given English when the
     * key is missing.
     */
    function tr(key, fallback) {
        if (typeof window.t !== 'function') return fallback;
        var v = window.t(key);
        return (!v || v === key) ? fallback : v;
    }

    var ICONS = {
        filter: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M3 5h18M7 12h10M10 19h4"/></svg>',
        close:  '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>'
    };

    var sheet = null, sheetBody = null, bar = null, viewLabel = null;

    /**
     * Builds the Domains register filter sheet and its Filters footer button, closing the sheet when a
     * view is tapped, once.
     */
    function build() {
        if (sheet) return;

        sheet = document.createElement('div');
        sheet.className = 'dom-sheet';
        sheet.setAttribute('role', 'dialog');
        sheet.setAttribute('aria-modal', 'true');

        var head = document.createElement('div');
        head.className = 'dom-sheet-head';
        var title = document.createElement('span');
        title.className = 'dom-sheet-title';
        title.textContent = tr('common.filter', 'Filters');
        var close = document.createElement('button');
        close.type = 'button';
        close.className = 'dom-sheet-close';
        close.innerHTML = ICONS.close;
        close.setAttribute('aria-label', tr('common.close', 'Close'));
        close.addEventListener('click', function () { setOpen(false); });
        head.appendChild(title);
        head.appendChild(close);

        sheetBody = document.createElement('div');
        sheetBody.className = 'dom-sheet-body';
        sheet.appendChild(head);
        sheet.appendChild(sheetBody);
        document.body.appendChild(sheet);

        /* Round 2 (Ed, 30 Dec): the SHARED task bar, not a bar of its own - the
           action row's Paste list and Import CSV join it (the ACTION ROW layer
           finds it by these classes), Filter one button among them. The
           current view's name stays in the button's accessible name; on a bar
           of icons it no longer fits as text (it was "Filter · All domains"). */
        bar = document.createElement('div');
        bar.setAttribute('role', 'toolbar');
        bar.className = 'mobile-taskbar mobile-taskbar-shared dom-fbar';
        var open = document.createElement('button');
        open.type = 'button';
        open.className = 'mobile-taskbar-btn dom-fbar-btn';
        open.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"/></svg><span class="mobile-taskbar-label">' + tr('common.filter', 'Filters') + '</span>';
        viewLabel = document.createElement('span');
        viewLabel.className = 'dom-fbar-view';
        viewLabel.hidden = true;
        open.appendChild(viewLabel);
        open.addEventListener('click', function () { setOpen(true); });
        bar.appendChild(open);
        document.body.appendChild(bar);

        /* A view is an arrival; delegated, because the page redraws the views
           on every render and a listener per button would miss the redraw.
           🔴 CAPTURE phase: the page's own click handler re-renders #domViews,
           so by the time a bubbling listener runs the tapped button has been
           replaced and `closest('#domViews button')` finds nothing - the list
           changed and the sheet stayed open over it. Capture runs first. */
        sheetBody.addEventListener('click', function (e) {
            var btn = e.target.closest ? e.target.closest('#domViews button') : null;
            if (btn) setOpen(false);
        }, true);

        /* Keep the bar's view label in step with the page's own redraws. */
        var views = document.getElementById('domViews');
        if (views && window.MutationObserver) {
            new MutationObserver(showView).observe(views, { childList: true, subtree: true, attributes: true, attributeFilter: ['class'] });
        }
        showView();
    }

    /**
     * Shows the active Domains register view's name beside Filters on the phone footer button, leaving its
     * count out.
     */
    function showView() {
        if (!viewLabel) return;
        var active = document.querySelector('#domViews button.active');
        var text = '';
        if (active) {
            // The button holds the view's name and a count; take the text
            // nodes and the first element only, so the count stays behind.
            for (var i = 0; i < active.childNodes.length; i++) {
                var n = active.childNodes[i];
                if (n.nodeType === 3) text += n.nodeValue;
                else if (n.nodeType === 1 && !n.classList.contains('count')) text += n.textContent;
            }
        }
        text = text.replace(/\s+/g, ' ').trim();
        viewLabel.textContent = text ? '· ' + text : '';
        if (bar) bar.querySelector('.dom-fbar-btn').setAttribute('aria-label', tr('common.filter', 'Filters') + (text ? ' - ' + text : ''));
    }

    /** Opens or closes the Domains register filter sheet via body[data-dom-sheet]. */
    function setOpen(open) {
        document.body.setAttribute('data-dom-sheet', open ? 'open' : 'closed');
        if (open && sheetBody) sheetBody.scrollTop = 0;
    }

    /** Moves the Domains register sidebar into the filter sheet, or back to its place in the page. */
    function place(intoSheet) {
        if (intoSheet) {
            if (sheetBody && sidebar.parentNode !== sheetBody) sheetBody.appendChild(sidebar);
        } else if (sidebar.parentNode !== home.parent) {
            home.parent.insertBefore(sidebar, home.next);
        }
    }

    /** Records the Domains register filter footer's height in --dom-bar-h so the list is not hidden behind it. */
    function reserve() {
        if (!bar) return;
        // The shared bar sits in the page's flow (sticky), not over the list.
        document.body.style.setProperty('--dom-bar-h', '0px');
    }

    /**
     * Moves the Domains register sidebar into a sheet with a footer button at phone width, or puts it back
     * on desktop.
     */
    function sync() {
        if (mq.matches) {
            build();
            place(true);
            bar.style.display = '';
            document.body.classList.add('has-polish-taskbar');
            sheet.style.display = '';
            if (!document.body.getAttribute('data-dom-sheet')) setOpen(false);
            reserve();
        } else {
            place(false);
            if (bar) bar.style.display = 'none';
            document.body.classList.remove('has-polish-taskbar');
            if (sheet) sheet.style.display = 'none';
            document.body.removeAttribute('data-dom-sheet');
            document.body.style.removeProperty('--dom-bar-h');
        }
    }
    sync();
    if (mq.addEventListener) { mq.addEventListener('change', sync); }
    else if (mq.addListener) { mq.addListener(sync); }
})();

/* ==========================================================================
   LAYER 41i - Domains: a domain's actions in a sticky footer (Ed)

   Refresh, Check now, Edit and Delete sat in a wrapping row under the hero,
   scrolled away as soon as you read down the page. They move to a footer
   pinned to the bottom, as icons - the Checklists editor's 40c, done the same
   way:

   - The REAL buttons move, never copies: domains-view.js binds each by id,
     so a clone would do nothing beside an original that still works.
   - Each button's own label goes into aria-label (an icon has no name), and
     Refresh and Check keep the icon they already carry; only Edit and Delete
     get one here.
   - busy() swaps a button's contents for "Working..." and back, saving what
     was there when clicked - so the icon is what comes back.
   - Above 768px everything returns exactly where it was, title text and all.
   ========================================================================== */
(function () {
    'use strict';

    if (!document.body || document.body.getAttribute('data-mobile-page') !== 'domains-view') return;

    var mq = window.matchMedia('(max-width: 768px)');
    // Back first, as in the Checklists editor's footer (Ed: "a proper back button").
    var ids = ['domBack', 'btnRefresh', 'btnCheck', 'btnEdit', 'btnDelete'];
    var btns = ids.map(function (id) { return document.getElementById(id); }).filter(Boolean);
    if (btns.length !== ids.length) return;

    var ICONS = {
        domBack:   '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg>',
        btnEdit:   '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/></svg>',
        btnDelete: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6M14 11v6"/><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/></svg>'
    };

    var footer = null;
    var saved = [];

    /** Creates the Domains detail page's phone action footer, once. */
    function build() {
        if (footer) return;
        footer = document.createElement('div');
        footer.className = 'dom-view-bar';
        document.body.appendChild(footer);
    }

    /**
     * Moves the Domains detail page's Back, Refresh, Check now, Edit and Delete buttons into the phone
     * footer as icons, moving each label into aria-label.
     */
    function toIcons() {
        if (saved.length) return;
        btns.forEach(function (el) {
            saved.push({ el: el, html: el.innerHTML, parent: el.parentNode, next: el.nextSibling,
                         hadAria: el.hasAttribute('aria-label') });
            // The back link reads "← All domains": the arrow is the icon now.
            var label = (el.textContent || '').replace(/\s+/g, ' ').replace(/^[\u2190<]+\s*/, '').trim();
            var own = el.querySelector('svg');
            el.innerHTML = ICONS[el.id] || (own ? own.outerHTML : '');
            if (label) el.setAttribute('aria-label', label);
            el.classList.add('dom-vb-btn');
            footer.appendChild(el);
        });
    }

    /** Puts the Domains detail page's action buttons back where they were, with their original content. */
    function toText() {
        saved.forEach(function (s) {
            s.el.innerHTML = s.html;
            if (!s.hadAria) s.el.removeAttribute('aria-label');
            s.el.classList.remove('dom-vb-btn');
            s.parent.insertBefore(s.el, s.next);      // exactly where it was
        });
        saved = [];
    }

    /* Reserve the footer's real height, so the last card is not behind it. */
    function reserve() {
        if (!footer) return;
        document.body.style.setProperty('--dom-vbar-h', Math.ceil(footer.getBoundingClientRect().height) + 'px');
    }

    /**
     * Shows the Domains detail action footer at phone width, or on desktop restores the buttons and drops
     * the reserved height.
     */
    function sync() {
        if (mq.matches) {
            build();
            footer.style.display = '';
            toIcons();
            reserve();
        } else {
            toText();
            if (footer) footer.style.display = 'none';
            document.body.style.removeProperty('--dom-vbar-h');
        }
    }
    sync();
    if (mq.addEventListener) { mq.addEventListener('change', sync); }
    else if (mq.addListener) { mq.addListener(sync); }
})();

/* ==========================================================================
   Contracts list on a phone: Overview / Contracts views + a sticky footer (Ed)

   The page is a sidebar (search, the five figures, quick links, New contract)
   stacked over the contract cards, so the cards started a screen and a half
   down. On a phone it becomes two views, switched from the shared task bar:

     Overview   the figures and quick links (the sidebar)
     Contracts  the list on its own - with a quick search box at its top and
                the shared Filter sheet (MOBILE POLISH PAGES), round 2

   Until round 2 this was a footer of its own with Search (a one-box panel, not
   an advanced search) and a Filter sheet that knew only the party drop-down.

   The view is ONE attribute on <body>; CSS does the hiding. Which view you
   were on is remembered per browser (a convenience, so wrapped in try).
   Zero new strings: every label already exists and is translated.
   ========================================================================== */
(function () {
    'use strict';

    if (!document.body || document.body.getAttribute('data-mobile-page') !== 'contracts-list') return;
    var mq = window.matchMedia('(max-width: 768px)');
    var select = document.getElementById('partyFilter');
    var KEY = 'freeitsm.contracts.mobileView';

    /**
     * Translates a key for the Contracts list phone footer, falling back to the given English when the key
     * is missing.
     */
    function tr(key, fallback) {
        if (typeof window.t !== 'function') return fallback;
        var v = window.t(key);
        return (!v || v === key) ? fallback : v;
    }
    /** Escapes a string for safe use in HTML text or a double-quoted attribute. */
    function esc(s) {
        return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/"/g, '&quot;');
    }
    /** Wraps SVG path markup in a stroked 24px icon for the Contracts list phone footer. */
    var SVG = function (p) {
        return '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" ' +
               'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + p + '</svg>';
    };
    /* Round 2 (Ed): Search and Filter left this layer - Search was one text box
       in a panel (no advanced search, Style Guide rule 9), so the list has a
       quick search box at the top; Filter is the shared sheet (MOBILE POLISH
       PAGES), which also takes the data-protection tick. Overview / Contracts
       are buttons on that SAME shared bar - no second bar of this page's own. */
    var ITEMS = [
        { id: 'overview', label: tr('contracts.list.overview', 'Overview'),
          icon: SVG('<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>') },
        { id: 'list', label: tr('contracts.nav.contracts', 'Contracts'),
          icon: SVG('<line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><circle cx="4" cy="6" r="1"/><circle cx="4" cy="12" r="1"/><circle cx="4" cy="18" r="1"/>') }
    ];
    var btns = {};
    ITEMS.forEach(function (it) {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'mobile-taskbar-btn';
        b.setAttribute('aria-label', it.label);
        b.innerHTML = it.icon + '<span class="mobile-taskbar-label">' + esc(it.label) + '</span>';
        b.addEventListener('click', function () { setView(it.id); });
        btns[it.id] = b;
    });

    /**
     * Switches the Contracts list phone view between Overview and Contracts, remembers it in localStorage
     * and scrolls back to the top.
     */
    function setView(v) {
        document.body.setAttribute('data-contracts-view', v);
        ['overview', 'list'].forEach(function (k) {
            btns[k].classList.toggle('is-on', v === k);
            btns[k].setAttribute('aria-pressed', v === k ? 'true' : 'false');
        });
        try { localStorage.setItem(KEY, v); } catch (e) {}
        window.scrollTo(0, 0);
        var lay = document.querySelector('.contracts-layout');
        if (lay) lay.scrollTop = 0;
    }

    // Picking a filter (in the shared sheet) shows the list it filtered.
    [select, document.getElementById('dpOpenFilter')].forEach(function (el) {
        if (el) el.addEventListener('change', function () { if (mq.matches) setView('list'); });
    });

    /**
     * Shows the Contracts views at phone width with the remembered one, or on desktop clears the view.
     */
    function sync() {
        if (mq.matches) {
            var v = 'overview';
            try { v = localStorage.getItem(KEY) || 'overview'; } catch (e) {}
            setView(v === 'list' ? 'list' : 'overview');
        } else {
            document.body.removeAttribute('data-contracts-view');
        }
    }
    // The shared bar is built by the MOBILE POLISH block further down this file,
    // so the two buttons go in once this script has finished running.
    setTimeout(function () {
        var bar = document.querySelector('body > .mobile-taskbar-shared');
        if (!bar) return;
        bar.insertBefore(btns.list, bar.firstChild);
        bar.insertBefore(btns.overview, btns.list);
        sync();
        if (mq.addEventListener) { mq.addEventListener('change', sync); }
        else if (mq.addListener) { mq.addListener(sync); }
    }, 0);
})();

/* ==========================================================================
   LAYER 29t - LMS -> Tests builder: the question count gets its heading back

   On a phone each skill row is a small card and the one row of column heads
   above them is hidden (it cannot label a stack). Difficulty and format are
   selects that say what they are; the count is a bare "5". Harvest the
   heading from the hidden head - already translated - onto each row as an
   attribute, and LAYER 29t prints it as the row ::before. Rows are added,
   removed and rebuilt by lms-tests.js, so the list is watched (§21).
   Phone only, and the attribute is removed again above 768px (§25).
   ========================================================================== */
(function () {
    'use strict';

    if (!document.body || document.body.getAttribute('data-mobile-page') !== 'lms-tests-edit') return;
    var list = document.getElementById('skills');
    var head = document.querySelector('.ct-skill-head');
    if (!list || !head) return;
    var mq = window.matchMedia('(max-width: 768px)');
    var ATTR = 'data-mobile-count-label';

    /** Returns the question-count column heading from the LMS Tests builder's hidden skill header. */
    function label() {
        var cell = head.children[2];
        return cell ? (cell.textContent || '').replace(/\s+/g, ' ').trim() : '';
    }
    /**
     * Stamps the question-count heading onto each LMS Tests builder skill row at phone width, and removes
     * it on desktop.
     */
    function apply() {
        var text = mq.matches ? label() : '';
        Array.prototype.forEach.call(list.querySelectorAll('.ct-skill'), function (row) {
            if (text) { if (row.getAttribute(ATTR) !== text) row.setAttribute(ATTR, text); }
            else row.removeAttribute(ATTR);
        });
    }
    new MutationObserver(apply).observe(list, { childList: true });
    apply();
    if (mq.addEventListener) { mq.addEventListener('change', apply); }
    else if (mq.addListener) { mq.addListener(apply); }
})();

/* ==========================================================================
   LAYER 44a - Projects portfolio: the sidebar as a sheet (Techniques §4)

   A 240px sidebar beside the cards left the card grid 120px wide on a phone.
   The Domains register's answer (LAYER 41), under this module's names: the
   REAL `.prj-sidebar` moves into a full-screen sheet opened from a Filters
   bar at the bottom, and moves home when the viewport leaves mobile - so
   every listener projects-portfolio.js attached keeps working, and desktop
   never builds the sheet or the bar.

   🔑 A view is an arrival: the sheet closes on it. The search box keeps it
   open while you type. The bar shows the current view, harvested from the
   view's own label, so no string is invented.
   ========================================================================== */
(function () {
    'use strict';

    if (!document.body || document.body.getAttribute('data-mobile-page') !== 'projects-portfolio') return;

    var mq = window.matchMedia('(max-width: 768px)');
    var sidebar = document.querySelector('.prj-sidebar');
    if (!sidebar) return;
    var home = { parent: sidebar.parentNode, next: sidebar.nextSibling };

    /**
     * Translates a key for the Projects portfolio filter sheet, falling back to the given English when the
     * key is missing.
     */
    function tr(key, fallback) {
        if (typeof window.t !== 'function') return fallback;
        var v = window.t(key);
        return (!v || v === key) ? fallback : v;
    }
    var ICONS = {
        filter: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M3 5h18M7 12h10M10 19h4"/></svg>',
        close:  '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>'
    };

    var sheet = null, sheetBody = null, bar = null, viewLabel = null;

    /**
     * Builds the Projects portfolio filter sheet and its Filter footer button, closing the sheet when a
     * view is tapped, once.
     */
    function build() {
        if (sheet) return;
        sheet = document.createElement('div');
        sheet.className = 'prj-msheet';
        sheet.setAttribute('role', 'dialog');
        sheet.setAttribute('aria-modal', 'true');
        var head = document.createElement('div');
        head.className = 'prj-msheet-head';
        var title = document.createElement('span');
        title.className = 'prj-msheet-title';
        title.textContent = tr('common.filter', 'Filter');
        var close = document.createElement('button');
        close.type = 'button';
        close.className = 'prj-msheet-close';
        close.innerHTML = ICONS.close;
        close.setAttribute('aria-label', tr('common.close', 'Close'));
        close.addEventListener('click', function () { setOpen(false); });
        head.appendChild(title);
        head.appendChild(close);
        sheetBody = document.createElement('div');
        sheetBody.className = 'prj-msheet-body';
        sheet.appendChild(head);
        sheet.appendChild(sheetBody);
        document.body.appendChild(sheet);

        bar = document.createElement('div');
        bar.className = 'prj-fbar';
        var open = document.createElement('button');
        open.type = 'button';
        open.className = 'prj-fbar-btn';
        open.innerHTML = ICONS.filter + '<span>' + tr('common.filter', 'Filter') + '</span>';
        viewLabel = document.createElement('span');
        viewLabel.className = 'prj-fbar-view';
        open.appendChild(viewLabel);
        open.addEventListener('click', function () { setOpen(true); });
        bar.appendChild(open);
        document.body.appendChild(bar);

        /* CAPTURE phase - the Domains lesson: a page that redraws what was
           tapped detaches it before a bubbling listener can ask where it was.
           This page only toggles classes today, but the capture costs
           nothing and survives the day it starts redrawing. */
        sheetBody.addEventListener('click', function (e) {
            var li = e.target.closest ? e.target.closest('#prjViews li[data-view]') : null;
            if (li) setOpen(false);
        }, true);

        var views = document.getElementById('prjViews');
        if (views && window.MutationObserver) {
            new MutationObserver(showView).observe(views, { subtree: true, attributes: true, attributeFilter: ['class'] });
        }
        showView();
    }

    /** Shows the active Projects portfolio view's name beside Filter on the phone footer button. */
    function showView() {
        if (!viewLabel) return;
        var active = document.querySelector('#prjViews li.active > span');
        var text = active ? (active.textContent || '').replace(/\s+/g, ' ').trim() : '';
        viewLabel.textContent = text ? '· ' + text : '';
        bar.querySelector('.prj-fbar-btn').setAttribute('aria-label', tr('common.filter', 'Filter') + (text ? ' - ' + text : ''));
    }

    /** Opens or closes the Projects portfolio filter sheet. */
    function setOpen(open) {
        if (!sheet) return;
        sheet.classList.toggle('open', !!open);
        if (open && sheetBody) sheetBody.scrollTop = 0;
    }

    /** Moves the Projects portfolio sidebar into the filter sheet, or back to its place in the page. */
    function place(intoSheet) {
        if (intoSheet) {
            if (sheetBody && sidebar.parentNode !== sheetBody) sheetBody.appendChild(sidebar);
        } else if (sidebar.parentNode !== home.parent) {
            home.parent.insertBefore(sidebar, home.next);
        }
    }

    /** Records the Projects portfolio filter footer's height in --prj-bar-h so the cards are not hidden behind it. */
    function reserve() {
        if (!bar) return;
        document.body.style.setProperty('--prj-bar-h', Math.ceil(bar.getBoundingClientRect().height) + 'px');
    }

    /**
     * Moves the Projects portfolio sidebar into a sheet with a footer button at phone width, or puts it
     * back on desktop.
     */
    function sync() {
        if (mq.matches) {
            build();
            place(true);
            bar.style.display = '';
            sheet.style.display = '';
            reserve();
        } else {
            place(false);
            setOpen(false);
            if (bar) bar.style.display = 'none';
            if (sheet) sheet.style.display = 'none';
            document.body.style.removeProperty('--prj-bar-h');
        }
    }
    sync();
    if (mq.addEventListener) { mq.addEventListener('change', sync); }
    else if (mq.addListener) { mq.addListener(sync); }
})();

/* ==========================================================================
   LAYER 44b - Projects: a project's actions in a sticky footer (41i's shape)

   "All projects" was a small grey text link, and Edit / Delete sat at the
   foot of the banner and scrolled away. On a phone all three live in a
   footer pinned to the bottom - Back as a chevron square, Edit and Delete as
   icons - done exactly as the Domains view (41i):

   - The REAL link and buttons move, never copies: projects-view.js binds
     #pvEdit and #pvDelete by id, so a clone would do nothing.
   - Each one's own label goes into aria-label (an icon has no name).
   - Above 768px everything returns exactly where it was.
   - Template (3.2.0, save as a template) is an icon square like Back, between
     Edit and Delete; it stays [hidden] for anyone without the permission.
   ========================================================================== */
(function () {
    'use strict';

    if (!document.body || document.body.getAttribute('data-mobile-page') !== 'projects-view') return;

    var mq = window.matchMedia('(max-width: 768px)');
    var btns = [document.querySelector('#prjPage > .prj-back'), document.getElementById('pvEdit'), document.getElementById('pvTemplate'), document.getElementById('pvDelete')];
    if (!btns[0] || !btns[1] || !btns[3]) return;
    btns = btns.filter(Boolean);

    var ICONS = {
        back:     '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg>',
        pvEdit:   '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/></svg>',
        pvTemplate: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>',
        pvDelete: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6M14 11v6"/><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/></svg>'
    };

    var footer = null;
    var saved = [];

    /** Creates the Projects detail page's phone action footer, once. */
    function build() {
        if (footer) return;
        footer = document.createElement('div');
        footer.className = 'prj-view-bar';
        document.body.appendChild(footer);
    }

    /**
     * Moves the project's Back link and Edit, Template and Delete buttons into the phone footer as icons,
     * moving each label into aria-label.
     */
    function toIcons() {
        if (saved.length) return;
        btns.forEach(function (el) {
            saved.push({ el: el, html: el.innerHTML, parent: el.parentNode, next: el.nextSibling,
                         hadAria: el.hasAttribute('aria-label') });
            // The back link reads "← All projects": the arrow becomes the icon.
            var label = (el.textContent || '').replace(/\s+/g, ' ').replace(/^[←<]+\s*/, '').trim();
            // Two actions leave room for their own words (one each, "Edit" /
            // "Delete"); Back is the square, as in the Domains footer.
            var word = document.createElement('span');
            word.textContent = label;
            el.innerHTML = ICONS[el.id] ? ICONS[el.id] + word.outerHTML : ICONS.back;
            if (label) el.setAttribute('aria-label', label);
            el.classList.add('prj-vb-btn');
            footer.appendChild(el);
        });
    }

    /** Puts the project's Back link and action buttons back where they were, with their original content. */
    function toText() {
        saved.forEach(function (s) {
            s.el.innerHTML = s.html;
            if (!s.hadAria) s.el.removeAttribute('aria-label');
            s.el.classList.remove('prj-vb-btn');
            s.parent.insertBefore(s.el, s.next);      // exactly where it was
        });
        saved = [];
    }

    /** Records the Projects detail footer's height in --prj-vbar-h so the page is not hidden behind it. */
    function reserve() {
        if (!footer) return;
        document.body.style.setProperty('--prj-vbar-h', Math.ceil(footer.getBoundingClientRect().height) + 'px');
    }

    /**
     * Shows the Projects detail action footer at phone width, or on desktop restores the buttons and drops
     * the reserved height.
     */
    function sync() {
        if (mq.matches) {
            build();
            footer.style.display = '';
            toIcons();
            reserve();
        } else {
            toText();
            if (footer) footer.style.display = 'none';
            document.body.style.removeProperty('--prj-vbar-h');
        }
    }
    sync();
    if (mq.addEventListener) { mq.addEventListener('change', sync); }
    else if (mq.addListener) { mq.addListener(sync); }
})();

/* ==========================================================================
   LAYER 44c - Projects plan: move a task to another phase without a drag

   On desktop a task is dragged between lanes (HTML5 drag-and-drop). §22
   says that kind of drag CAN fire on iOS from a long press - but here the
   grip only appears on :hover (§26), the row is mostly a link whose long
   press opens the link menu, and a 360px screen shows one lane at a time, so
   the lane you want is usually off-screen. A phone gets a picker instead: a
   small button on each row opens a sheet listing the plan's own lanes.

   🔑 Wrap, don't edit (§1), Network Mapper's way (LAYER 31): choosing a
   lane dispatches the SAME events the page already listens for - a
   `dragstart` on the row and a `drop` on the lane - so projects-view.js's own
   moveTask() does the API call and the redraw, and not one line of it
   changed. The events carry a stub dataTransfer, so no browser needs the
   DataTransfer constructor.

   Zero new strings: the lane names and kind chips come from the lanes'
   own headings, the sheet's title is the task's own title, and the button's
   name is the plan's own word for a lane ("Phase", "Stage", "Sprint").
   Rows are rebuilt on every change, so the plan is watched; nothing is
   injected above 768px, and everything injected is removed when the
   viewport leaves mobile.
   ========================================================================== */
(function () {
    'use strict';

    if (!document.body || document.body.getAttribute('data-mobile-page') !== 'projects-view') return;

    var mq = window.matchMedia('(max-width: 768px)');
    var plan = document.getElementById('pvPlan');
    if (!plan || !window.MutationObserver) return;

    /**
     * Translates a key for the Projects plan move-task sheet, falling back to the given English when the
     * key is missing.
     */
    function tr(key, fallback) {
        if (typeof window.t !== 'function') return fallback;
        var v = window.t(key);
        return (!v || v === key) ? fallback : v;
    }
    /**
     * Returns an element's text with whitespace collapsed, or an empty string - for the Projects plan
     * move-task picker.
     */
    function txt(el) { return el ? (el.textContent || '').replace(/\s+/g, ' ').trim() : ''; }
    var ICON_MOVE = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 4v16M3 16l4 4 4-4"/><path d="M17 20V4M13 8l4-4 4 4"/></svg>';
    var ICON_CLOSE = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>';

    var sheet = null, sheetTitle = null, sheetBody = null, current = null, pending = null;

    /** Builds the Projects plan move-task sheet, whose lane options move the chosen task, once. */
    function build() {
        if (sheet) return;
        sheet = document.createElement('div');
        sheet.className = 'prj-msheet prj-move-sheet';
        sheet.setAttribute('role', 'dialog');
        sheet.setAttribute('aria-modal', 'true');
        var head = document.createElement('div');
        head.className = 'prj-msheet-head';
        sheetTitle = document.createElement('span');
        sheetTitle.className = 'prj-msheet-title';
        var close = document.createElement('button');
        close.type = 'button';
        close.className = 'prj-msheet-close';
        close.innerHTML = ICON_CLOSE;
        close.setAttribute('aria-label', tr('common.close', 'Close'));
        close.addEventListener('click', function () { setOpen(false); });
        head.appendChild(sheetTitle);
        head.appendChild(close);
        sheetBody = document.createElement('div');
        sheetBody.className = 'prj-msheet-body';
        sheet.appendChild(head);
        sheet.appendChild(sheetBody);
        document.body.appendChild(sheet);
        // A tap on the dimmed plan above the choices closes the sheet.
        sheet.addEventListener('click', function (e) { if (e.target === sheet) setOpen(false); });
        sheetBody.addEventListener('click', function (e) {
            var nudge = e.target.closest ? e.target.closest('.prj-move-nudge-btn') : null;
            if (nudge) {
                if (nudge.disabled || !current) return;
                var id = current;
                setOpen(false);
                window.PrjPlan.nudgeTask(id, parseInt(nudge.getAttribute('data-nudge'), 10));
                return;
            }
            var opt = e.target.closest ? e.target.closest('.prj-move-opt') : null;
            if (!opt || opt.getAttribute('aria-current') === 'true') return;
            moveTo(opt.getAttribute('data-lane'));
        });
    }

    /** Opens or closes the Projects plan move-task sheet, forgetting the task when it closes. */
    function setOpen(open) {
        if (!sheet) return;
        sheet.classList.toggle('open', !!open);
        if (!open) current = null;
    }

    /** The plan's own word for a lane, from the first lane's kind chip. */
    function laneWord() {
        return txt(plan.querySelector('.prj-lane-kind'));
    }

    /**
     * Opens the Projects plan move-task sheet for a task row, listing every lane with the task's current
     * one marked.
     */
    function openFor(row) {
        build();
        current = row.getAttribute('data-task');
        var here = row.closest('.prj-lane');
        sheetTitle.textContent = txt(row.querySelector('.prj-task-title'));
        var html = '';
        // GH #184: Up / Down within its own lane, before the list of lanes. Done by
        // projects-view.js's own nudgeTask(), the same as the arrow keys on desktop.
        if (window.PrjPlan && window.PrjPlan.nudgeTask) {
            var rows = here ? here.querySelectorAll('.prj-task') : [];
            var at = Array.prototype.indexOf.call(rows, row);
            html += '<div class="prj-move-nudge">'
                + '<button type="button" class="prj-move-nudge-btn" data-nudge="-1"' + (at <= 0 ? ' disabled' : '') + '>&#8593; ' + tr('projects.plan.move_up', 'Up') + '</button>'
                + '<button type="button" class="prj-move-nudge-btn" data-nudge="1"' + (at < 0 || at >= rows.length - 1 ? ' disabled' : '') + '>&#8595; ' + tr('projects.plan.move_down', 'Down') + '</button>'
                + '</div>';
        }
        Array.prototype.forEach.call(plan.querySelectorAll('.prj-lane'), function (lane) {
            var id = lane.getAttribute('data-lane') || '';
            var kind = lane.querySelector('.prj-lane-kind');
            var name = txt(lane.querySelector('.prj-lane-head h3'));
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'prj-move-opt';
            b.setAttribute('data-lane', id);
            if (lane === here) b.setAttribute('aria-current', 'true');
            if (kind) {
                var k = document.createElement('span');
                k.className = 'prj-lane-kind';
                k.textContent = txt(kind);
                b.appendChild(k);
            }
            var n = document.createElement('span');
            n.textContent = name;
            b.appendChild(n);
            html += b.outerHTML;
        });
        sheetBody.innerHTML = html;
        setOpen(true);
    }

    /**
     * Dispatches a drag event with a stub dataTransfer carrying the chosen task id, so the Projects plan's
     * own drag handlers move it.
     */
    function fire(target, type) {
        var ev = new Event(type, { bubbles: true, cancelable: true });
        var dt = { effectAllowed: 'move', dropEffect: 'move', setData: function () {}, getData: function () { return current || ''; } };
        try { Object.defineProperty(ev, 'dataTransfer', { value: dt }); } catch (err) { /* very old engines */ }
        target.dispatchEvent(ev);
    }

    /**
     * Moves the chosen Projects plan task to a lane by firing dragstart, drop and dragend, so the page's
     * own moveTask() does the work.
     */
    function moveTo(laneId) {
        var row = current ? plan.querySelector('.prj-task[data-task="' + current + '"]') : null;
        var lane = plan.querySelector('.prj-lane[data-lane="' + laneId + '"]');
        if (!row || !lane) { setOpen(false); return; }
        pending = { task: current, lane: laneId };
        fire(row, 'dragstart');
        fire(lane.querySelector('.prj-lane-tasks') || lane, 'drop');
        fire(row, 'dragend');
        setOpen(false);
    }

    /**
     * Adds a move button to each Projects plan task row on a phone, and shows a Moved toast once a pending
     * move has been redrawn.
     */
    function decorate() {
        if (!mq.matches) return;
        var word = laneWord();
        // Nothing to move between until the plan has at least one lane besides
        // "not in a phase yet".
        var lanes = plan.querySelectorAll('.prj-lane').length;
        Array.prototype.forEach.call(plan.querySelectorAll('.prj-task'), function (row) {
            var btn = row.querySelector('.prj-move-btn');
            if (lanes < 2) { if (btn) btn.remove(); return; }
            if (btn) return;
            btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'prj-move-btn';
            btn.innerHTML = ICON_MOVE;
            if (word) btn.setAttribute('aria-label', word);
            var rm = row.querySelector('.prj-task-remove');
            row.insertBefore(btn, rm || null);
        });
        // A move finished: the page redrew the plan with the task in its new lane.
        if (pending) {
            var moved = plan.querySelector('.prj-lane[data-lane="' + pending.lane + '"] .prj-task[data-task="' + pending.task + '"]');
            if (moved) {
                pending = null;
                if (typeof window.showToast === 'function' && window.Prj && window.Prj.T) window.showToast(window.Prj.T('plan.moved'), 'success');
            }
        }
    }

    /** Removes the Projects plan move buttons and hides the move-task sheet. */
    function strip() {
        Array.prototype.forEach.call(plan.querySelectorAll('.prj-move-btn'), function (b) { b.remove(); });
        setOpen(false);
        if (sheet) sheet.style.display = 'none';
    }

    /* The picker button lives in the row, so a tap on it must not reach the
       row's link or the page's own click handler's other branches. */
    plan.addEventListener('click', function (e) {
        var btn = e.target.closest ? e.target.closest('.prj-move-btn') : null;
        if (!btn) return;
        e.preventDefault();
        e.stopPropagation();
        openFor(btn.closest('.prj-task'));
    }, true);

    new MutationObserver(decorate).observe(plan, { childList: true, subtree: true });

    /** Adds the Projects plan move buttons at phone width, or strips them on desktop. */
    function sync() {
        if (mq.matches) {
            if (sheet) sheet.style.display = '';
            decorate();
        } else {
            strip();
        }
    }
    sync();
    if (mq.addEventListener) { mq.addEventListener('change', sync); }
    else if (mq.addListener) { mq.addListener(sync); }
})();

/* ==========================================================================
   LAYER 44d - Projects scope: change a deliverable's priority without a drag

   On desktop a card is dragged between the MoSCoW columns. On a phone the
   board is one column per row (mobile.css 44k), so the column you want is a
   screen or more away and a drag would have to scroll the page mid-gesture
   - the same reasons as the plan's lanes (44c). So each card gets 44c's
   picker button, opening 44c's bottom sheet listing the five columns, the
   card's own one ticked and not choosable. (Tapping the card itself still
   opens its dialog, whose Priority field does the same thing with more
   taps; the picker is the one-tap move the drag is on desktop.)

   🔑 Wrap, don't edit (§1): choosing a column dispatches the events
   projects-tools.js already listens for - `dragstart` on the card,
   `dragover` on the column (its handler moves the card into the column, so
   the order it sends includes it), `drop`, `dragend` - and its own item_move
   call and redraw do the rest. Not one line of projects-tools.js changed.

   Zero new strings: the column names come from the columns' own headings
   (text nodes only, so the count badge stays behind), the sheet's title is
   the card's own title, the button's name is the dialog's own "Priority"
   label, and the toast is the plan's existing "Moved". Only cards the
   analyst may change carry draggable="true", so only they get a picker.
   ========================================================================== */
(function () {
    'use strict';

    if (!document.body || document.body.getAttribute('data-mobile-page') !== 'projects-view') return;

    var mq = window.matchMedia('(max-width: 768px)');
    var scope = document.getElementById('pvScope');
    if (!scope || !window.MutationObserver) return;

    /**
     * Translates a key for the Projects scope move sheet, falling back to the given English when the key
     * is missing.
     */
    function tr(key, fallback) {
        if (typeof window.t !== 'function') return fallback;
        var v = window.t(key);
        return (!v || v === key) ? fallback : v;
    }
    /**
     * Returns an element's text with whitespace collapsed, or an empty string - for the Projects scope
     * priority picker.
     */
    function txt(el) { return el ? (el.textContent || '').replace(/\s+/g, ' ').trim() : ''; }
    /** A column heading's own words - text nodes only, so the count badge
        beside them does not come along. */
    function headText(h) {
        if (!h) return '';
        var s = '';
        for (var i = 0; i < h.childNodes.length; i++) {
            if (h.childNodes[i].nodeType === 3) s += h.childNodes[i].nodeValue;
        }
        return s.replace(/\s+/g, ' ').trim();
    }
    var ICON_MOVE = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 4v16M3 16l4 4 4-4"/><path d="M17 20V4M13 8l4-4 4 4"/></svg>';
    var ICON_CLOSE = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>';

    var sheet = null, sheetTitle = null, sheetBody = null, current = null, pending = null;

    /** Builds the Projects scope priority sheet, whose MoSCoW column options move the chosen card, once. */
    function build() {
        if (sheet) return;
        sheet = document.createElement('div');
        sheet.className = 'prj-msheet prj-move-sheet';
        sheet.setAttribute('role', 'dialog');
        sheet.setAttribute('aria-modal', 'true');
        var head = document.createElement('div');
        head.className = 'prj-msheet-head';
        sheetTitle = document.createElement('span');
        sheetTitle.className = 'prj-msheet-title';
        var close = document.createElement('button');
        close.type = 'button';
        close.className = 'prj-msheet-close';
        close.innerHTML = ICON_CLOSE;
        close.setAttribute('aria-label', tr('common.close', 'Close'));
        close.addEventListener('click', function () { setOpen(false); });
        head.appendChild(sheetTitle);
        head.appendChild(close);
        sheetBody = document.createElement('div');
        sheetBody.className = 'prj-msheet-body';
        sheet.appendChild(head);
        sheet.appendChild(sheetBody);
        document.body.appendChild(sheet);
        sheet.addEventListener('click', function (e) { if (e.target === sheet) setOpen(false); });
        sheetBody.addEventListener('click', function (e) {
            var opt = e.target.closest ? e.target.closest('.prj-move-opt') : null;
            if (!opt || opt.getAttribute('aria-current') === 'true') return;
            moveTo(opt.getAttribute('data-moscow'));
        });
    }

    /** Opens or closes the Projects scope priority sheet, forgetting the card when it closes. */
    function setOpen(open) {
        if (!sheet) return;
        sheet.classList.toggle('open', !!open);
        if (!open) current = null;
    }

    /**
     * Opens the Projects scope priority sheet for a card, listing every MoSCoW column with the card's
     * current one marked.
     */
    function openFor(card) {
        build();
        current = card.getAttribute('data-item');
        var here = card.closest('.prj-moscow-col');
        sheetTitle.textContent = txt(card.querySelector('.prj-item-title'));
        sheetBody.innerHTML = '';
        Array.prototype.forEach.call(scope.querySelectorAll('.prj-moscow-col'), function (col) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'prj-move-opt';
            b.setAttribute('data-moscow', col.getAttribute('data-moscow') || '');
            if (col === here) b.setAttribute('aria-current', 'true');
            var n = document.createElement('span');
            n.textContent = headText(col.querySelector('header h4'));
            b.appendChild(n);
            sheetBody.appendChild(b);
        });
        setOpen(true);
    }

    /**
     * Dispatches a drag event with a stub dataTransfer carrying the chosen card id, so the Projects scope
     * board's own drag handlers move it.
     */
    function fire(target, type) {
        var ev = new Event(type, { bubbles: true, cancelable: true });
        var dt = { effectAllowed: 'move', dropEffect: 'move', setData: function () {}, getData: function () { return current || ''; } };
        try { Object.defineProperty(ev, 'dataTransfer', { value: dt }); } catch (err) { /* very old engines */ }
        target.dispatchEvent(ev);
    }

    /**
     * Moves the chosen Projects scope card to a MoSCoW column by firing dragstart, dragover, drop and
     * dragend, so the page's own handlers save it.
     */
    function moveTo(moscow) {
        var card = current ? scope.querySelector('.prj-item[data-item="' + current + '"]') : null;
        var col = scope.querySelector('.prj-moscow-col[data-moscow="' + moscow + '"]');
        var zone = col ? col.querySelector('.prj-moscow-cards') : null;
        if (!card || !zone) { setOpen(false); return; }
        pending = { item: current, moscow: moscow };
        fire(card, 'dragstart');
        fire(zone, 'dragover');     // the page moves the card into the column here
        fire(zone, 'drop');
        fire(card, 'dragend');
        setOpen(false);
    }

    /**
     * Adds a priority button to each movable Projects scope card on a phone, and shows a Moved toast once
     * a pending move has been redrawn.
     */
    function decorate() {
        if (!mq.matches) return;
        var label = txt(document.querySelector('label[for="piMoscow"]'));
        Array.prototype.forEach.call(scope.querySelectorAll('.prj-item[draggable="true"]'), function (card) {
            if (card.querySelector('.prj-move-btn')) return;
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'prj-move-btn';
            btn.innerHTML = ICON_MOVE;
            if (label) btn.setAttribute('aria-label', label);
            card.appendChild(btn);
        });
        // A move finished: the page redrew the board with the card in its new column.
        if (pending) {
            var moved = scope.querySelector('.prj-moscow-col[data-moscow="' + pending.moscow + '"] .prj-item[data-item="' + pending.item + '"]');
            if (moved && moved.querySelector('.prj-move-btn')) {
                pending = null;
                if (typeof window.showToast === 'function' && window.Prj && window.Prj.T) window.showToast(window.Prj.T('plan.moved'), 'success');
            }
        }
    }

    /** Removes the Projects scope priority buttons and hides the priority sheet. */
    function strip() {
        Array.prototype.forEach.call(scope.querySelectorAll('.prj-move-btn'), function (b) { b.remove(); });
        setOpen(false);
        if (sheet) sheet.style.display = 'none';
    }

    /* The picker sits inside the card, whose own click opens the dialog -
       capture, and stop the tap there. */
    scope.addEventListener('click', function (e) {
        var btn = e.target.closest ? e.target.closest('.prj-move-btn') : null;
        if (!btn) return;
        e.preventDefault();
        e.stopPropagation();
        openFor(btn.closest('.prj-item'));
    }, true);

    new MutationObserver(decorate).observe(scope, { childList: true, subtree: true });

    /** Adds the Projects scope priority buttons at phone width, or strips them on desktop. */
    function sync() {
        if (mq.matches) {
            if (sheet) sheet.style.display = '';
            decorate();
        } else {
            strip();
        }
    }
    sync();
    if (mq.addEventListener) { mq.addEventListener('change', sync); }
    else if (mq.addListener) { mq.addListener(sync); }
})();

/* ==========================================================================
   LAYER 44e - Projects RACI: each cell's member name, for the card feed

   mobile.css 44l turns the matrix into one card per deliverable with the
   header hidden, so each cell needs to say whose it is. The names are
   already on the page, translated, in the hidden header (§21) - but the
   shared FEEDS harvester cannot be used: it reads the header's text nodes
   (these headers are all spans) and, rightly for a report, refuses to label
   an empty cell - and here the empty cell is exactly where you tap to
   assign someone. So: the `.prj-raci-name` of the matching header, stamped
   on every cell, as data-prj-member (the shared data-mobile-label is
   printed BEFORE a cell by the §21 CSS; here the name follows the button).
   renderRaci() replaces the whole table on every change, so
   the panel is watched; phone only, and removed when leaving mobile.
   ========================================================================== */
(function () {
    'use strict';

    if (!document.body || document.body.getAttribute('data-mobile-page') !== 'projects-view') return;

    var mq = window.matchMedia('(max-width: 768px)');
    var box = document.getElementById('pvRaci');
    if (!box || !window.MutationObserver) return;

    /**
     * Stamps each Projects RACI cell with its member's name as data-prj-member at phone width, and removes
     * it on desktop.
     */
    function apply() {
        var table = box.querySelector('table.prj-raci');
        if (!table || !table.tHead || !table.tHead.rows.length || !table.tBodies[0]) return;
        var heads = table.tHead.rows[0].cells;
        Array.prototype.forEach.call(table.tBodies[0].rows, function (row) {
            if (row.cells.length !== heads.length) return;
            for (var i = 1; i < row.cells.length; i++) {
                var cell = row.cells[i];
                if (!mq.matches) { cell.removeAttribute('data-prj-member'); continue; }
                var name = heads[i].querySelector('.prj-raci-name');
                var text = name ? (name.textContent || '').replace(/\s+/g, ' ').trim() : '';
                if (text && cell.getAttribute('data-prj-member') !== text) cell.setAttribute('data-prj-member', text);
            }
        });
    }

    new MutationObserver(function () { if (mq.matches) apply(); }).observe(box, { childList: true, subtree: true });
    apply();
    if (mq.addEventListener) { mq.addEventListener('change', apply); }
    else if (mq.addListener) { mq.addListener(apply); }
})();

/* ==========================================================================
   LAYER 47 - A sidebar as a sheet: ONE helper (Techniques §4)

   Domains (41), Checklists (40) and Projects (44a) each built the same thing
   by hand: the page's REAL sidebar node moves into a full-screen sheet opened
   from a Filters bar pinned to the bottom, and moves home again when the
   viewport leaves mobile - so every listener the page attached keeps working
   and desktop never sees the sheet or the bar. This is that, once, as
   window.MobileSidebarSheet(opts). Tasks (25h, below) is its first user; the
   three older copies still work as they are and can move onto it when next
   touched.

   opts:
     page        body[data-mobile-page] it runs on
     sidebar     the sidebar element (moved, never cloned)
     key         a short name - body[data-m-sheet-<key>] = open | closed and
                 the --m-bar-h-<key> custom property
     closeOn     optional selector: a tap on it inside the sheet closes it
                 (an ARRIVAL, like a Domains view). Choices you set several of
                 at once should NOT close it - System Wiki's lesson.
     summary     optional function -> text shown beside "Filters" on the bar
     badge       optional function -> a number of narrowing filters in force
     watch       optional element whose changes refresh the bar's text
   ========================================================================== */
(function () {
    'use strict';

    /** Translates a common key, falling back to the given English when missing. */
    function tr(key, fallback) {
        if (typeof window.t !== 'function') return fallback;
        var v = window.t(key);
        return (!v || v === key) ? fallback : v;
    }

    var ICONS = {
        filter: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M3 5h18M7 12h10M10 19h4"/></svg>',
        close:  '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>'
    };

    /**
     * Puts a page's sidebar in a full-screen sheet behind a sticky Filters bar at phone width, and back in
     * the page at desktop width.
     */
    window.MobileSidebarSheet = function (opts) {
        if (!document.body || document.body.getAttribute('data-mobile-page') !== opts.page || !opts.sidebar) return;
        var mq = window.matchMedia('(max-width: 768px)');
        var sidebar = opts.sidebar;
        var home = { parent: sidebar.parentNode, next: sidebar.nextSibling };
        var attr = 'data-m-sheet-' + opts.key;
        var sheet = null, body = null, bar = null, btn = null, label = null, badge = null;

        function build() {
            if (sheet) return;
            sheet = document.createElement('div');
            sheet.className = 'm-fsheet';
            sheet.setAttribute('role', 'dialog');
            sheet.setAttribute('aria-modal', 'true');
            sheet.setAttribute('data-m-sheet', opts.key);
            var head = document.createElement('div');
            head.className = 'm-fsheet-head';
            var title = document.createElement('span');
            title.className = 'm-fsheet-title';
            title.textContent = tr('common.filter', 'Filters');
            var close = document.createElement('button');
            close.type = 'button';
            close.className = 'm-fsheet-close';
            close.innerHTML = ICONS.close;
            close.setAttribute('aria-label', tr('common.close', 'Close'));
            close.addEventListener('click', function () { setOpen(false); });
            head.appendChild(title);
            head.appendChild(close);
            body = document.createElement('div');
            body.className = 'm-fsheet-body';
            /* A big Close at the foot of the sheet too: after setting several
               filters the thumb is at the bottom, not at the top corner. */
            var foot = document.createElement('div');
            foot.className = 'm-fsheet-foot';
            var done = document.createElement('button');
            done.type = 'button';
            done.className = 'm-fsheet-done';
            done.textContent = tr('common.close', 'Close');
            done.addEventListener('click', function () { setOpen(false); });
            foot.appendChild(done);
            sheet.appendChild(head);
            sheet.appendChild(body);
            sheet.appendChild(foot);
            document.body.appendChild(sheet);

            bar = document.createElement('div');
            bar.className = 'm-fbar';
            bar.setAttribute('data-m-sheet', opts.key);
            btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'm-fbar-btn';
            btn.innerHTML = ICONS.filter + '<span>' + tr('common.filter', 'Filters') + '</span>';
            label = document.createElement('span');
            label.className = 'm-fbar-view';
            badge = document.createElement('span');
            badge.className = 'm-fbar-badge';
            btn.appendChild(label);
            btn.appendChild(badge);
            btn.addEventListener('click', function () { setOpen(true); });
            bar.appendChild(btn);
            document.body.appendChild(bar);

            if (opts.closeOn) {
                /* CAPTURE: a page that re-renders on click replaces the tapped
                   node before a bubbling listener could find it (Domains 41). */
                body.addEventListener('click', function (e) {
                    if (e.target.closest && e.target.closest(opts.closeOn)) setOpen(false);
                }, true);
            }
            /* The bar follows the page's own changes - clicks, typing, selects. */
            ['click', 'input', 'change'].forEach(function (ev) { body.addEventListener(ev, function () { setTimeout(refresh, 0); }); });
            if (opts.watch && window.MutationObserver) {
                new MutationObserver(refresh).observe(opts.watch, { childList: true, subtree: true, attributes: true, attributeFilter: ['class'] });
            }
            refresh();
            // Remembered filters (team, analyst...) are restored after the page loads.
            setTimeout(refresh, 1500);
        }

        /** Shows the current state beside Filters, and how many narrowing filters are on. */
        function refresh() {
            if (!label) return;
            var text = opts.summary ? String(opts.summary() || '').replace(/\s+/g, ' ').trim() : '';
            var n = opts.badge ? (+opts.badge() || 0) : 0;
            label.textContent = text ? '· ' + text : '';
            badge.textContent = n ? String(n) : '';
            badge.hidden = !n;
            btn.setAttribute('aria-label', tr('common.filter', 'Filters') + (text ? ' - ' + text : '') + (n ? ' (' + n + ')' : ''));
        }

        function setOpen(open) {
            document.body.setAttribute(attr, open ? 'open' : 'closed');
            if (sheet) sheet.classList.toggle('is-open', open);
            if (open && body) body.scrollTop = 0;
            if (!open) refresh();
        }

        function place(intoSheet) {
            if (intoSheet) {
                if (body && sidebar.parentNode !== body) body.appendChild(sidebar);
            } else if (sidebar.parentNode !== home.parent) {
                home.parent.insertBefore(sidebar, home.next);
            }
        }

        /** Records the bar's height so the page can keep its last row clear of it. */
        function reserve() {
            if (bar) document.body.style.setProperty('--m-bar-h-' + opts.key, Math.ceil(bar.getBoundingClientRect().height) + 'px');
        }

        function sync() {
            if (mq.matches) {
                build();
                place(true);
                bar.style.display = '';
                sheet.style.display = '';
                if (!document.body.getAttribute(attr)) setOpen(false);
                reserve();
            } else {
                place(false);
                if (bar) bar.style.display = 'none';
                if (sheet) sheet.style.display = 'none';
                document.body.removeAttribute(attr);
                document.body.style.removeProperty('--m-bar-h-' + opts.key);
            }
        }
        sync();
        if (mq.addEventListener) { mq.addEventListener('change', sync); }
        else if (mq.addListener) { mq.addListener(sync); }
        return { refresh: refresh, open: function () { setOpen(true); } };
    };
})();

/* ==========================================================================
   LAYER 25h - Tasks: the sidebar as a sheet (Ed, 2026-10-30)

   25g brought back only the Board / List, Status / Analyst, Manual / Due and
   All / Open / None switches, as a strip above the board - three segmented
   controls squeezed into one line, unreadable (Ed's screenshot) - and left
   search, My / All, Hide done, team, analyst, project, contractor and tag
   unreachable on a phone. Now the whole sidebar is in a sheet behind a
   Filters bar (LAYER 47), every control at full width.

   The bar says what the board is showing - "Board · My tasks" - harvested
   from the active buttons, so no string is invented, and counts the
   narrowing filters in force (search, team, analyst, project, contractor,
   tag). Nothing closes the sheet but Close: these are choices you set
   several of at once.
   ========================================================================== */
(function () {
    'use strict';
    if (!window.MobileSidebarSheet) return;
    var sidebar = document.querySelector('.tasks-container--views > .tasks-sidebar');
    if (!sidebar) return;

    /** The visible text of the active button in a section, without its icon. */
    function activeText(sel) {
        var b = sidebar.querySelector(sel);
        return b ? b.textContent.replace(/\s+/g, ' ').trim() : '';
    }

    window.MobileSidebarSheet({
        page: 'tasks-board',
        key: 'tasks',
        sidebar: sidebar,
        watch: sidebar,
        summary: function () {
            return [activeText('.view-btn.active[data-view]'), activeText('.filter-btn.active')].filter(Boolean).join(' · ');
        },
        badge: function () {
            var n = 0;
            var search = document.getElementById('taskSearch');
            if (search && search.value.trim() !== '') n++;
            ['teamFilter', 'analystFilter', 'projectFilter', 'contractorFilter', 'tagFilter'].forEach(function (id) {
                var s = document.getElementById(id);
                if (s && s.value) n++;
            });
            return n;
        }
    });
})();

/* ============================================================================
   MOBILE POLISH - the shared phone pieces (2026-12-30, the Mobile Style Guide)

   Three pieces every list page can switch on from the PAGES list below, so a
   module gets the same look as every other one instead of a copy of its own:

     taskbar  - a bottom task bar of icons (Style Guide section 3)
     filters  - every filter except search moves into a sheet opened by a
                Filter icon in the task bar, with a count when any are on (4)
     cards    - a wide table becomes one card per row, in the mockup's shape:
                reference + status pill, title, a two-column grid of
                label / value, then "Open ->" (5)

   🔴 Desktop never changes (the guide's first rule):
     - nothing happens unless matchMedia matches, and leaving phone width puts
       every moved control back where it was and takes every class off;
     - the bar and the sheet are hidden with the hidden attribute / an inline
       display, not by CSS, so a stale cached stylesheet cannot show them;
     - every label comes from the page itself or a common.* string that is
       already translated (common.filter, common.close, common.open).
   TRAP: the filter controls are MOVED, never copied - their ids, listeners
   and values stay theirs, so the page's own code keeps working untouched. A
   copy would need syncing both ways and would drift.
   ========================================================================== */
(function () {
    'use strict';
    var mq = window.matchMedia('(max-width: 768px)');

    // One entry per page. "on" is a selector only that page has.
    //   filters.from   the box the controls live in on desktop
    //   filters.move   the controls (or groups) that go into the sheet, in order
    //   filters.ignore controls that only qualify another (not counted as "on")
    //   cards.box      the element the page re-renders the table into
    //   cards.ref / title / status / fields   column indexes (header row, 0-based;
    //                  -1 = the table has none)
    //   cards.actions  the column of row buttons - kept, as a row along the bottom
    //   cards.open     the card opens the record (shows "Open ->"); tapOpens = and
    //                  this layer does the opening, by the row's first link
    var PAGES = [
        { on: '.po-wrap #poList',
          filters: { from: '.po-top', move: ['#poStatus', '#poDirection', '#poCostCentre', '.po-dates'], ignore: ['#poDateField'] },
          cards: { box: '#poList', table: 'table.po-table', ref: 0, title: 1, status: 5, fields: [2, 3, 4, 6], open: true } },
        // Logistics: the shipment's title rides in the reference cell, so no title column.
        { on: '.lg-wrap #lgList',
          filters: { from: '.lg-bar', move: ['#lgState', '#lgDirection', '.lg-check'] },
          cards: { box: '#lgList', table: 'table.lg-table', ref: 0, title: -1, status: 5, fields: [1, 2, 3, 4, 6, 7], tapOpens: true } },
        // News: no reference - the story's title leads, its state beside it.
        { on: '.nw-wrap #nwList',
          filters: { from: '.nw-bar', move: ['#nwState', '#nwTopic'] },
          cards: { box: '#nwList', table: 'table.nw-table', ref: -1, title: 0, status: 1, fields: [2, 3, 4, 5, 6], tapOpens: true } },
        { on: '.mi-wrap #miList',
          filters: { from: '.mi-bar', move: ['#miStatus'] },
          cards: { box: '#miList', table: 'table.mi-table', ref: 0, title: 1, status: 2, fields: [3, 4, 5], tapOpens: true } },
        // Access services: no reference and no status; the last column is the row's buttons.
        // Round 2: Starters & leavers - the Kind and Status lists (with their
        // headings) filled the whole first screen; the search box stays.
        { on: '.jml-layout #jmlKinds',
          filters: { from: '.jml-sidebar', move: ['.jml-sidebar > h3:nth-of-type(2)', '#jmlKinds', '.jml-sidebar > h3:nth-of-type(3)', '#jmlStatuses'] } },
        // Round 2: Changes - Search on a row of its own, then the status chips.
        // Search goes to the task bar, the statuses into the Filter sheet.
        { on: '.changes-container #statusFilterList',
          buttons: [{ icon: 'search', proxy: '.changes-sidebar .search-btn' }],
          quickSearch: { before: '#changeList', items: '#changeList .change-card', carry: '#searchChangeTitle' },
          titleCount: { heading: '.change-list-header', count: '#changeCount' },
          filters: { from: '.changes-sidebar', move: ['.changes-sidebar .sidebar-section:nth-child(2)'] },
          hide: ['.changes-sidebar'] },
        // Round 2: Problems - the same shape.
        { on: '.pm-container #pmStatusFilters',
          // Ed, 2026-12-31: "Please move detect problems to task bar" - and with it gone the
          // list's own head row holds nothing (its title and count are in the action row).
          buttons: [{ icon: 'search', proxy: '.pm-sidebar .search-btn' },
                    { icon: 'detect', proxy: '.pm-list-head button[onclick^="pmSuggest"]' }],
          quickSearch: { before: '#pmList', items: '#pmList .pm-card', carry: '#pmSearchTitle' },
          titleCount: { heading: '.pm-list-head h2', count: '#pmCount' },
          filters: { from: '.pm-sidebar', move: ['.pm-sidebar > h3', '#pmStatusFilters'] },
          hide: ['.pm-sidebar', '.pm-list-head'] },
        // Round 2: People - the Show / Company / Group drop-downs into the sheet,
        // and New from a row of its own to beside the search box.
        { on: '.ppl-layout #pplRows',
          filters: { from: '.ppl-sidebar', move: ['#pplStatus', '#pplCompany', '#pplGroupFind', '#pplGroup'] },
          pin: [{ el: '.ppl-list-head > .ppl-btn-primary', into: '.ppl-sidebar' }],
          hide: ['.ppl-list-head'] },
        // Round 2: Assets - Scan and Assign tags (jobs done with a phone in hand)
        // become task-bar icons; Show retired and Group by type go into the sheet.
        { on: '.assets-list-header #assetSearch',
          buttons: [{ icon: 'scan', proxy: '.asset-count-row a[href="scanner.php"]' },
                    { icon: 'tag', proxy: '.asset-count-row a[href="assign-tags.php"]' }],
          filters: { from: '.asset-count-row', move: ['.asset-count-row > label:nth-of-type(1)', '.asset-count-row > label:nth-of-type(2)'] },
          hide: ['.asset-count-row'] },
        // Round 2 (Ed: "consistency is key"): Morning checks - the date, Today and
        // Save to PDF on the task bar, All / Mine behind Filter; they used to sit in
        // the ☰ drawer, which holds the module's pages and nothing else.
        { on: '.date-display #checkDate',
          buttons: [{ icon: 'calendar', proxy: '#checkDate', labelFrom: 'label[for="checkDate"]' },
                    { icon: 'clock', proxy: '.date-selector-container .btn-today' },
                    { icon: 'pdf', proxy: '.date-selector-container .btn-pdf' }],
          filters: { from: '.date-selector-container', move: ['#mcFilter'] },
          hide: ['label[for="checkDate"]', '.date-selector-container .btn-today', '.date-selector-container .btn-pdf'],
          vh: ['#checkDate'] },
        // Round 2 (Ed: "a task bar to switch between applications, components etc"):
        // Software - Applications / Components / All switch between lists, so they
        // ARE the task bar (as the Folders pane's Department / Team / Analyst); the
        // strip, which wobbled 17px sideways, leaves the top. The count is in the title.
        // Round 2 (Ed: "repetition in heading and no quick search bar ... the search
        // button does not give advanced search"): Contracts. Its search was one text
        // box in a panel - no advanced search, so no Search icon (rule 9): a quick
        // search box at the top of the list instead. Both filters into the sheet (the
        // data-protection tick had no way in on a phone). Overview / Contracts join
        // this bar from the Contracts layer (they switch views, not lists).
        { on: '.contracts-main #contractsList',
          quickSearch: { before: '.contracts-main > .section-card', items: '#contractsList > tr', watch: '#contractsList' },
          filters: { from: '.contracts-main .section-header', move: ['#partyFilter', '.contracts-main .dp-filter'] } },
        // LMS (Ed, 2026-12-31: "In lms mobile can you move courses, groups etc to the task
        // bar") - four tabs, so four buttons, the one you are on lit, as Software's.
        { on: '.lms-container .lms-tabs',
          tabs: { from: '.lms-container .lms-tabs .lms-tab', icons: ['course', 'people', 'assign', 'progress'] },
          here: '.lms-container .lms-panel > .lms-panel-header > h2',
          hide: ['.lms-container .lms-tabs'] },
        // LMS -> My courses (Ed, 2026-12-31: "please add a task bar") - its one control,
        // the List / Cards layout switch, as two buttons with the current one lit.
        { on: '.myc-wrap .myc-layout-toggle',
          tabs: { from: '.myc-layout-toggle .myc-layout-btn', icons: ['list', 'cards'] },
          hide: ['.myc-layout-toggle'] },
        // LMS -> Tests (Ed, 2026-12-31: "please have a task bar and move tests, question
        // bank etc to it") - Tests, Question bank, Candidates, the same way.
        { on: '.ct-page .lms-tabs',
          tabs: { from: '.ct-page .lms-tabs .lms-tab', icons: ['assign', 'layers', 'people'] },
          hide: ['.ct-page .lms-tabs'] },
        { on: '.software-container .filter-tabs',
          tabs: { from: '.software-container .filter-tabs .filter-tab', icons: ['app', 'box', 'layers'] },
          hide: ['.software-container .filter-tabs'] },
        { on: '.access-container #asTable',
          cards: { box: '#asBody', table: '#asTable', ref: -1, title: 0, status: -1, fields: [1, 2, 3, 4], actions: 5, tapOpens: true } },
        // War Room (Ed, 2026-12-31: "as much room as possible for the chat"). The channel
        // chips, the presence line and Preferences took a third of the screen above the
        // messages: the channels are one Channels button (the shared popup, a count of
        // channels with something new), Search / Saved / Situation report join New message
        // on the bar, who is here sits beside the channel's name, and Preferences is the
        // waffle drawer's account row (rule 12) - on the page it said it twice.
        { on: '.wr-container #wrChannels',
          choose: { items: '#wrChannels .wr-channel', name: '.wr-channel-name', label: 'war-room.channel.heading', fallback: 'Channels',
                    icon: 'chat', badge: '.wr-unread, .wr-mention-badge' },
          buttons: [{ icon: 'search', proxy: '#wrSearchBtn' }, { icon: 'bookmark', proxy: '#wrSavedBtn' }, { icon: 'report', proxy: '#wrSitrepBtn' }],
          pin: [{ el: '#wrPresence', into: '.wr-title-wrap' }],
          hide: ['.wr-sidebar', '#wrSearchBtn', '#wrSavedBtn', '#wrSitrepBtn'] }
    ];

    var page = null;
    for (var i = 0; i < PAGES.length; i++) {
        if (document.querySelector(PAGES[i].on)) { page = PAGES[i]; break; }
    }
    if (!page) return;

    function tr(key, fallback) {
        if (typeof window.t !== 'function') return fallback;
        var v = window.t(key);
        return (!v || v === key) ? fallback : v;
    }
    function svg(inner) {
        return '<svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + inner + '</svg>';
    }

    // ---- the task bar ----
    // TRAP: a div, never a nav - style.css's nav:not(.app-sidebar):not(.header-nav)
    // { display: flex } beats the hidden attribute: the bar showed on Morning checks'
    // DESKTOP (the pixel proof caught it). role=toolbar is what it is anyway.
    var bar = document.createElement('div');
    bar.setAttribute('role', 'toolbar');
    bar.className = 'mobile-taskbar mobile-taskbar-shared';
    bar.hidden = true;
    document.body.appendChild(bar);

    function addBtn(icon, label, onClick) {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'mobile-taskbar-btn';
        b.setAttribute('aria-label', label);
        b.innerHTML = icon + '<span class="mobile-taskbar-label"></span>';
        b.querySelector('.mobile-taskbar-label').textContent = label;
        b.addEventListener('click', onClick);
        bar.appendChild(b);
        return b;
    }

    // ---- task-bar icons that press one of the page's own buttons (round 2) ----
    //   buttons: [{ icon: 'search', proxy: '<selector of the page's button>' }]
    //   The label is the button's own words, so it is already translated.
    var ICONS = {
        search: '<circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>',
        scan: '<path d="M3 7V5a2 2 0 0 1 2-2h2"/><path d="M17 3h2a2 2 0 0 1 2 2v2"/><path d="M21 17v2a2 2 0 0 1-2 2h-2"/><path d="M7 21H5a2 2 0 0 1-2-2v-2"/><line x1="7" y1="12" x2="17" y2="12"/>',
        tag: '<path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/><line x1="7" y1="7" x2="7.01" y2="7"/>',
        calendar: '<rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/>',
        clock: '<circle cx="12" cy="12" r="9"/><polyline points="12 7 12 12 15 14"/>',
        pdf: '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="12" y1="18" x2="12" y2="12"/><polyline points="9 15 12 18 15 15"/>',
        app: '<rect x="3" y="4" width="18" height="16" rx="2"/><line x1="3" y1="9" x2="21" y2="9"/><line x1="7" y1="6.5" x2="7.01" y2="6.5"/><line x1="10" y1="6.5" x2="10.01" y2="6.5"/>',
        box: '<path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><polyline points="3.27 6.96 12 12.01 20.73 6.96"/><line x1="12" y1="22.08" x2="12" y2="12"/>',
        layers: '<polygon points="12 2 2 7 12 12 22 7 12 2"/><polyline points="2 17 12 22 22 17"/><polyline points="2 12 12 17 22 12"/>',
        // War Room (2026-12-31): its channels, Saved and the situation report.
        chat: '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>',
        bookmark: '<path d="M19 21l-7-5-7 5V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2z"/>',
        report: '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="8" y1="13" x2="16" y2="13"/><line x1="8" y1="17" x2="13" y2="17"/>',
        // LMS My courses (2026-12-31): its two layouts.
        list: '<line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18" x2="3.01" y2="18"/>',
        cards: '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>',
        // LMS (2026-12-31): its four tabs - Courses, Groups, Assignments, Progress.
        course: '<path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/>',
        people: '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
        assign: '<path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><rect x="8" y="2" width="8" height="4" rx="1" ry="1"/><polyline points="9 14 11 16 15 12"/>',
        progress: '<line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/>',
        // Problems (2026-12-31): Detect problems - a magnifier over a spark.
        detect: '<circle cx="11" cy="11" r="7"/><line x1="21" y1="21" x2="16.65" y2="16.65"/><path d="M11 7.5l1 2.5 2.5 1-2.5 1-1 2.5-1-2.5-2.5-1 2.5-1z"/>'
    };
    (page.buttons || []).forEach(function (bd) {
        var src = document.querySelector(bd.proxy);
        if (!src) return;
        var words = bd.labelFrom ? document.querySelector(bd.labelFrom) : src;
        addBtn(svg(ICONS[bd.icon] || ''), ((words && words.textContent) || '').replace(/[:\s]+$/, '').replace(/^\s*\p{Extended_Pictographic}\uFE0F?\s*/u, '').trim(), function () {   // line icons, never the page's emoji ("🤖 Detect problems")
            var el = document.querySelector(bd.proxy);
            if (!el) return;
            // A date box opens its own picker (it is kept rendered for this - "vh" below).
            if (el.matches('input[type="date"]') && typeof el.showPicker === 'function') {
                try { el.showPicker(); } catch (e) { el.focus(); }
            } else {
                el.click();
            }
            // Style Guide rule 9: what was typed in the quick search is already in
            // the advanced search when it opens - never typed twice.
            if (bd.icon === 'search' && qsInput && qsInput.value && page.quickSearch && page.quickSearch.carry) {
                var f = document.querySelector(page.quickSearch.carry);
                if (f && !f.value) { f.value = qsInput.value; f.dispatchEvent(new Event('input', { bubbles: true })); }
            }
        });
    });

    // ---- tabs on the task bar (round 2, Ed - Software) ----
    //   tabs: { from: '<each of the page's tab buttons>', icons: ['app', 'box', ...] }
    //   A strip that switches between LISTS (not a filter narrowing one list) is
    //   the bar itself: one button per tab, the current one lit, each clicking the
    //   page's own tab so its handler runs as on desktop. Hide the strip with
    //   `hide`. The label is the tab's own words, without its count badge.
    if (page.tabs) {
        var tabSrc = Array.prototype.slice.call(document.querySelectorAll(page.tabs.from));
        var tabSync = function () {
            tabBtns.forEach(function (b, i) {
                var on = tabSrc[i].classList.contains('active');
                b.classList.toggle('is-on', on);
                b.setAttribute('aria-pressed', on ? 'true' : 'false');
            });
        };
        var tabBtns = tabSrc.map(function (t, i) {
            // A tab that is only a glyph (My courses' ☰ / ▦) says its word in aria-label.
            var words = t.getAttribute('aria-label') || Array.prototype.filter.call(t.childNodes, function (n) { return n.nodeType === 3; })
                .map(function (n) { return n.textContent; }).join(' ').trim() || t.textContent.trim();
            return addBtn(svg(ICONS[(page.tabs.icons || [])[i]] || ''), words, function () { t.click(); tabSync(); });
        });
        tabSync();
        if (window.MutationObserver) tabSrc.forEach(function (t) {
            new MutationObserver(tabSync).observe(t, { attributes: true, attributeFilter: ['class'] });
        });
    }

    // ---- choose: one of many, from a popup (War Room's channels, 2026-12-31) ----
    //   choose: { items: '<each of the page's own choices>', name: '<its words, inside each>',
    //             label: '<lang key>', fallback: 'English', icon: '<ICONS key>', badge: '<marks something new>' }
    //   A row of choices too long for the bar (an analyst's channels) becomes ONE
    //   task-bar button with the shared small named popup (mPolishPopup), the
    //   current choice marked, each item clicking the page's own button so its
    //   handler runs as on desktop. The items are read every time it opens, so a
    //   channel added since is there. `badge` counts the items that carry it (unread
    //   or mentioned elsewhere) onto the button, so hiding the row hides nothing.
    if (page.choose) {
        var ch = page.choose;
        var chBtn = addBtn(svg(ICONS[ch.icon] || ''), tr(ch.label, ch.fallback), function () {});
        bar.insertBefore(chBtn, bar.firstChild);   // where you are comes first on the bar
        if (typeof window.mPolishPopup === 'function') window.mPolishPopup(bar, chBtn, function () {
            return Array.prototype.map.call(document.querySelectorAll(ch.items), function (it) {
                var nm = ch.name ? it.querySelector(ch.name) : null;
                var b = ch.badge ? it.querySelector(ch.badge) : null;
                var words = ((nm || it).textContent || '').trim();
                return { text: b ? words + ' \u00B7 ' + (b.textContent || '').trim() : words,
                         current: it.classList.contains('active'), pick: function () { it.click(); } };
            });
        });
        if (ch.badge) {
            var chBadge = document.createElement('span');
            chBadge.className = 'mobile-taskbar-badge';
            chBadge.hidden = true;
            chBtn.appendChild(chBadge);
            var chCount = function () {
                var n = Array.prototype.filter.call(document.querySelectorAll(ch.items), function (it) { return !!it.querySelector(ch.badge); }).length;
                chBadge.textContent = n ? String(n) : '';
                chBadge.hidden = !n;
            };
            chCount();
            var chBox = document.querySelector(ch.items) && document.querySelector(ch.items).parentNode;
            if (chBox && window.MutationObserver) new MutationObserver(chCount).observe(chBox, { childList: true, subtree: true });
        }
    }

    // ---- quick search (round 2, Style Guide rule 9) ----
    //   quickSearch: { before: '<the list>', items: '<each item>', carry: '<advanced search's field>' }
    //   For a list with no search box of its own (Changes, Problems): a box at the
    //   top that narrows the items already on screen by their words. Nothing new
    //   is asked of the server, and on desktop the box is hidden and every item
    //   shown again. The advanced search stays on the task bar's Search icon.
    var qsInput = null, qsWrap = null;
    function qsApply() {
        if (!page.quickSearch) return;
        var q = mq.matches && qsInput ? qsInput.value.trim().toLowerCase() : '';
        Array.prototype.forEach.call(document.querySelectorAll(page.quickSearch.items), function (it) {
            it.classList.toggle('m-qs-out', !!q && (it.textContent || '').toLowerCase().indexOf(q) === -1);
        });
    }
    if (page.quickSearch) {
        var qsBefore = document.querySelector(page.quickSearch.before);
        if (qsBefore) {
            qsWrap = document.createElement('div');
            qsWrap.className = 'm-quick-search';
            qsWrap.hidden = true;
            qsInput = document.createElement('input');
            qsInput.type = 'search';
            qsInput.autocomplete = 'off';
            qsInput.placeholder = tr('common.search', 'Search');
            qsInput.setAttribute('aria-label', qsInput.placeholder);
            qsInput.addEventListener('input', qsApply);
            qsWrap.appendChild(qsInput);
            qsBefore.parentNode.insertBefore(qsWrap, qsBefore);
            // The page redraws its list (a filter, a reload) - narrow the new one too.
            // watch: where the rows are redrawn, when that is not `before` itself (Contracts' tbody).
            var qsWatch = page.quickSearch.watch ? document.querySelector(page.quickSearch.watch) : qsBefore;
            if (window.MutationObserver && qsWatch) new MutationObserver(qsApply).observe(qsWatch, { childList: true });
        }
    }

    // ---- the filter sheet ----
    var sheet = null, moved = [], filterBtn = null, defaults = [];
    if (page.filters) {
        var fLabel = tr('common.filter', 'Filter');
        sheet = document.createElement('div');
        sheet.className = 'mobile-sheet mobile-sheet-filters';
        sheet.style.display = 'none';
        sheet.setAttribute('role', 'dialog');
        sheet.setAttribute('aria-label', fLabel);
        sheet.innerHTML = '<div class="ms-head"><span class="ms-title"></span><button type="button" class="ms-close"></button></div><div class="ms-body"></div>';
        sheet.querySelector('.ms-title').textContent = fLabel;
        sheet.querySelector('.ms-close').textContent = tr('common.close', 'Close');
        sheet.querySelector('.ms-close').addEventListener('click', closeSheet);
        document.body.appendChild(sheet);

        filterBtn = addBtn(svg('<polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"/>'), fLabel, function () {
            sheet.style.display = 'flex';
        });
        var badge = document.createElement('span');
        badge.className = 'mobile-taskbar-badge';
        badge.hidden = true;
        filterBtn.appendChild(badge);

        // What "off" looks like for each control, read once from the page, so
        // the count says how many filters are really narrowing the list.
        page.filters.move.forEach(function (sel) {
            var el = document.querySelector(sel);
            if (!el) return;
            // Round 2: a LIST of choices (Starters' Kind and Status - one item
            // carries .active) is "on" when another item is active than the one
            // the page first drew active.
            if (!el.matches('select, input') && el.querySelector(':scope > .active, :scope > .is-on')) {
                defaults.push({ list: el, off: pickSig(el) });
                return;
            }
            var ctls = el.matches('select, input') ? [el] : Array.prototype.slice.call(el.querySelectorAll('select, input'));
            ctls.forEach(function (c) {
                if (page.filters.ignore && page.filters.ignore.some(function (s) { return c.matches(s); })) return;
                // A tickbox is 'off' as the page first drew it (Logistics' Open only starts
                // ticked); a dropdown when on its first option; a box when empty.
                defaults.push({ el: c, box: c.type === 'checkbox', off: c.type === 'checkbox' ? c.checked : (c.tagName === 'SELECT' ? (c.options[0] ? c.options[0].value : '') : '') });
            });
        });
        document.addEventListener('change', syncCount, true);
        // A list item is chosen by a click, not a change; count after the page's own handler.
        if (defaults.some(function (d) { return d.list; })) {
            document.addEventListener('click', function () { setTimeout(syncCount, 0); }, true);
        }
        // A control the page shows or hides later (the hidden attribute).
        if (window.MutationObserver) page.filters.move.forEach(function (sel) {
            var el = document.querySelector(sel);
            if (el) new MutationObserver(syncCount).observe(el, { attributes: true, attributeFilter: ['hidden'] });
        });
    }
    function closeSheet() { if (sheet) sheet.style.display = 'none'; syncCount(); }
    /* Which item of a list is chosen, by its data-* values (or its words) - not the
       element itself, because Changes and Problems redraw their lists. */
    function pickSig(list) {
        var a = list.querySelector(':scope > .active, :scope > .is-on');
        if (!a) return '';
        var d = JSON.stringify(Object.assign({}, a.dataset));
        return d !== '{}' ? d : (a.textContent || '').trim();
    }
    function syncCount() {
        if (!filterBtn) return;
        var n = defaults.filter(function (d) {
            if (d.list) return pickSig(d.list) !== d.off;
            return d.box ? d.el.checked !== d.off : d.el.value !== d.off;
        }).length;
        // Nothing to filter (Morning checks hides All / Mine until a check is
        // routed to someone): no Filter icon, rather than an empty sheet.
        var els = page.filters.move.map(function (sel) { return document.querySelector(sel); }).filter(Boolean);
        filterBtn.hidden = !!els.length && els.every(function (el) { return el.hidden; });
        var b = filterBtn.querySelector('.mobile-taskbar-badge');
        b.textContent = n ? String(n) : '';
        b.hidden = !n;
    }

    // Move the controls into the sheet (phone) or back to where they were
    // (desktop), each one returning to its own placeholder.
    function placeFilters(phone) {
        if (!sheet) return;
        var body = sheet.querySelector('.ms-body');
        if (phone && !moved.length) {
            /* TRAP (round 2): find EVERY control before moving ANY. Positional
               selectors ("the third h3", "the second label") stop matching once an
               earlier sibling has gone - Starters kept its Status heading and Assets
               lost its second tick box. */
            page.filters.move.map(function (sel) { return document.querySelector(sel); }).forEach(function (el) {
                if (!el) return;
                var mark = document.createComment('mobile-filter');
                el.parentNode.insertBefore(mark, el);
                moved.push({ el: el, mark: mark });
                var row = document.createElement('div');
                row.className = 'mobile-filter-row';
                row.appendChild(el);
                body.appendChild(row);
            });
        } else if (!phone && moved.length) {
            moved.forEach(function (m) {
                var row = m.el.parentNode;
                m.mark.parentNode.insertBefore(m.el, m.mark);
                m.mark.parentNode.removeChild(m.mark);
                if (row && row.className === 'mobile-filter-row') row.parentNode.removeChild(row);
            });
            moved = [];
            sheet.style.display = 'none';
        }
        syncCount();
    }

    // ---- the cards ----
    function headText(th) {
        var text = '';
        for (var k = 0; k < th.childNodes.length; k++) {
            if (th.childNodes[k].nodeType === 3) text += th.childNodes[k].nodeValue;
            else if (th.childNodes[k].nodeType === 1 && !th.childNodes[k].matches('.sort-arrow, svg')) text += th.childNodes[k].textContent;
        }
        return text.replace(/\s+/g, ' ').trim();
    }
    function cardify() {
        var c = page.cards;
        if (!c) return;
        var box = document.querySelector(c.box);
        var table = box && box.querySelector(c.table);
        if (!box) return;
        box.classList.toggle('m-cards-box', !!table && mq.matches);
        if (!table) return;
        if (!mq.matches) {
            table.classList.remove('m-cards', 'm-cards-noref', 'm-cards-nostatus');
            return;
        }
        if (table.classList.contains('m-cards') && table.getAttribute('data-m-rows') === String(table.tBodies[0] ? table.tBodies[0].rows.length : 0)) return;
        var heads = table.tHead && table.tHead.rows[0] ? table.tHead.rows[0].cells : [];
        var open = tr('common.open', 'Open');
        table.classList.add('m-cards');
        table.classList.toggle('m-cards-noref', c.ref < 0);
        table.classList.toggle('m-cards-nostatus', c.status < 0);
        var rows = table.tBodies[0] ? table.tBodies[0].rows : [];
        for (var r = 0; r < rows.length; r++) {
            var row = rows[r];
            if (row.cells.length !== heads.length) continue;   // an empty / loading row
            if (c.open || c.tapOpens) row.setAttribute('data-m-open', open);
            for (var k = 0; k < row.cells.length; k++) {
                var cell = row.cells[k];
                var role = k === c.ref ? 'm-card-ref' : k === c.title ? 'm-card-title' : k === c.status ? 'm-card-status'
                         : k === c.actions ? 'm-card-actions'
                         : c.fields.indexOf(k) !== -1 ? 'm-card-field' : 'm-card-hide';
                cell.classList.add(role);
                if (role === 'm-card-field') {
                    // 🔴 never a label on an empty cell (Techniques 21)
                    if ((cell.textContent || '').trim()) cell.setAttribute('data-mobile-label', headText(heads[k]));
                    else cell.classList.add('m-card-empty');
                }
            }
        }
        table.setAttribute('data-m-rows', String(rows.length));
    }
    if (page.cards && window.MutationObserver) {
        var cbox = document.querySelector(page.cards.box);
        if (cbox) new MutationObserver(function () { cardify(); }).observe(cbox, { childList: true, subtree: true });
        // A card says "Open ->", so the whole card opens the record - by
        // clicking the row's own first link, for pages whose rows have no click
        // handler of their own (Purchase orders has one, so it is not set there).
        if (cbox && page.cards.tapOpens) cbox.addEventListener('click', function (e) {
            if (!mq.matches || e.target.closest('a, button, input, select, label')) return;
            var row = e.target.closest('table.m-cards > tbody > tr');
            var link = row && row.querySelector('a[href]');
            if (link) link.click();
        });
    }

    /* pin (round 2): one of the page's own buttons moved to another place on a
       phone - People's New, from a row of its own to beside the search box (the
       Style Guide's rule 2, New at the top right) - and put back, by its
       placeholder, at desktop width. MOVED, like the filters, never copied. */
    var pinned = [];
    function placePins(phone) {
        if (phone && !pinned.length) {
            (page.pin || []).forEach(function (pd) {
                var el = document.querySelector(pd.el), into = document.querySelector(pd.into);
                if (!el || !into) return;
                var mark = document.createComment('mobile-pin');
                el.parentNode.insertBefore(mark, el);
                into.appendChild(el);
                pinned.push({ el: el, mark: mark });
            });
        } else if (!phone && pinned.length) {
            pinned.forEach(function (m) { m.mark.parentNode.insertBefore(m.el, m.mark); m.mark.parentNode.removeChild(m.mark); });
            pinned = [];
        }
    }

    /* titleCount (round 2, Style Guide rule 13 - Ed: "do not duplicate text"):
       the list's own heading that only repeats the action row's title is hidden
       on a phone, and its count is shown beside the title in the action row -
       "Changes — 15 changes", the shape Domains and Starters already have.
         titleCount: { heading: '<the repeating heading>', count: '<the count>' }
       The count is mirrored, not moved: the page keeps writing to its own
       element. The span is hidden at source (action-row.css). */
    var tcSpan = null;
    function tcMirror() {
        var c = page.titleCount && document.querySelector(page.titleCount.count);
        if (tcSpan && c) tcSpan.textContent = (c.textContent || '').trim();
    }
    if (page.titleCount) {
        var arTitle = document.querySelector('body > .action-row .action-row-title');
        var tcSrc = document.querySelector(page.titleCount.count);
        if (arTitle && tcSrc && !arTitle.querySelector('.action-row-count')) {
            tcSpan = document.createElement('span');
            tcSpan.className = 'action-row-count m-title-count';
            arTitle.appendChild(document.createTextNode(' '));
            arTitle.appendChild(tcSpan);
            if (window.MutationObserver) new MutationObserver(tcMirror).observe(tcSrc, { childList: true, characterData: true, subtree: true });
            tcMirror();
        }
    }

    /* here (Ed, 2026-12-31: "move 'learning groups' up and replace the repeated LMS ...
       we should do on all other screens"): the blue header already names the module,
       so on a phone the action row's title says WHERE YOU ARE in it - the heading that is
       showing now - and that heading goes. One row saved on every screen that does it.
         here: '<the page's headings, one per tab or view>'
       The title's own text node is swapped and put back at desktop width; the heading's
       box goes too when the heading is all it holds. A tab switch is seen by watching
       the headings' panels (style / hidden / class), not by wrapping the page's code. */
    var hereNode = null, hereOrig = null;
    function hereSync() {
        if (!page.here || !hereNode) return;
        var phone = mq.matches;
        var heads = Array.prototype.slice.call(document.querySelectorAll(page.here));
        var shown = null;
        heads.forEach(function (h) {
            h.classList.remove('m-polish-hide');
            if (h.parentNode) h.parentNode.classList.remove('m-polish-hide');
            if (!shown && h.offsetParent !== null) shown = h;
        });
        hereNode.nodeValue = phone && shown ? (shown.textContent || '').trim() : hereOrig;
        if (!phone) return;
        heads.forEach(function (h) {
            h.classList.add('m-polish-hide');
            var box = h.parentNode;
            if (box && box.children.length === 1) box.classList.add('m-polish-hide');
        });
    }
    if (page.here) {
        var hereTitle = document.querySelector('body > .action-row .action-row-title');
        hereNode = hereTitle && Array.prototype.filter.call(hereTitle.childNodes, function (n) { return n.nodeType === 3 && n.nodeValue.trim(); })[0];
        if (hereNode) {
            hereOrig = hereNode.nodeValue;
            var firstHead = document.querySelector(page.here);
            var watchBox = firstHead && firstHead.closest('[id^="panel-"], .tab-panel, section');
            watchBox = watchBox && watchBox.parentNode;
            if (watchBox && window.MutationObserver) new MutationObserver(function () { hereSync(); })
                .observe(watchBox, { attributes: true, subtree: true, attributeFilter: ['style', 'hidden'] });
        }
    }

    function sync() {
        var phone = mq.matches;
        placePins(phone);
        if (page.titleCount) {
            [page.titleCount.heading, page.titleCount.count].forEach(function (sel) {
                var el = document.querySelector(sel);
                if (el) el.classList.toggle('m-polish-hide', phone && !!tcSpan);
            });
        }
        hereSync();
        // Boxes whose contents moved to the sheet or the bar (round 2) - the class
        // only means anything inside mobile.css's phone block, and comes off here.
        (page.hide || []).forEach(function (sel) {
            Array.prototype.forEach.call(document.querySelectorAll(sel), function (el) { el.classList.toggle('m-polish-hide', phone); });
        });
        // vh: worked from the bar but still rendered (a date box's picker only opens then).
        (page.vh || []).forEach(function (sel) {
            Array.prototype.forEach.call(document.querySelectorAll(sel), function (el) { el.classList.toggle('m-polish-vh', phone); });
        });
        bar.hidden = !phone || !bar.children.length;
        document.body.classList.toggle('has-polish-taskbar', phone && !bar.hidden);
        if (qsWrap) qsWrap.hidden = !phone;
        qsApply();
        placeFilters(phone);
        cardify();
    }
    sync();
    if (mq.addEventListener) mq.addEventListener('change', sync);
    else if (mq.addListener) mq.addListener(sync);
})();

/* ==========================================================================
   ACTION ROW - the row's other buttons go on the TASK BAR (mobile polish,
   round 2, 2026-12-30)

   On a phone the action row's buttons other than New (Domains' Paste list and
   Import CSV, LMS's Upload, Workflows' Run order and Templates, Service
   status's Plan, War room's New message) used to drop to a line of their own
   under the title (Style Guide rule 1: no single-button rows). They first
   went behind a "..." beside New; then Ed (asked, "Yes I think it should"):
   every screen has a task bar (rule 3) and the screen's tools live there
   (rule 10), so each one is a labelled button ON THE BAR - the page's own bar
   if it has one, the shared bar if not - and the action row is the title, its
   count and New. A bar of more than five buttons puts the rest behind a "..."
   on the bar itself.

   🔴 Desktop never changes: everything is built only while matchMedia
   matches; the class that hides the row's buttons is set only then and taken
   off when it stops; the original buttons are never moved - the bar CLICKS
   them, so their own handlers, links and disabled states stay theirs.
   TRAP: their hidden / disabled state is read live, not once - LMS shows and
   hides buttons as its tab changes (the hidden attribute).
   ========================================================================== */
(function () {
    'use strict';
    var mq = window.matchMedia('(max-width: 768px)');
    var row = document.querySelector('body > .action-row');
    if (!row) return;
    var actions = row.querySelector('.action-row-actions');
    if (!actions) return;
    var SEL = '.action-row-btn:not(.action-row-btn-primary)';
    var src = Array.prototype.slice.call(actions.querySelectorAll(SEL));
    if (!src.length) return;

    var MAX = 5;                                  // buttons on one bar before "..."
    var moreLabel = (window.t && window.t('common.action_row.more')) || 'More actions';
    if (moreLabel === 'common.action_row.more') moreLabel = 'More actions';

    /* An icon per job, matched on what the button DOES (its id, handler or
       link), never on its translated words. A new button gets the plain dot
       until it is given one here. */
    var ICONS = [
        [/AddMany|add_many|paste/i, '<line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="14" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="19" y1="15" x2="19" y2="21"/><line x1="16" y1="18" x2="22" y2="18"/>'],
        [/Import|Upload/i, '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/>'],
        [/Planned/i, '<rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/>'],
        [/NewDm|message/i, '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>'],
        [/openOrder/i, '<line x1="10" y1="6" x2="21" y2="6"/><line x1="10" y1="12" x2="21" y2="12"/><line x1="10" y1="18" x2="21" y2="18"/><path d="M4 6h1v4"/><path d="M4 10h2"/><path d="M6 18H4c0-1 2-2 2-3s-1-1.5-2-1"/>'],
        [/Templates/i, '<rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>']
    ];
    var DOT = '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="1.5"/>';
    function svg(p) {
        return '<svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + p + '</svg>';
    }
    function iconFor(b) {
        var key = (b.id || '') + ' ' + (b.getAttribute('onclick') || '') + ' ' + (b.getAttribute('href') || '');
        for (var i = 0; i < ICONS.length; i++) if (ICONS[i][0].test(key)) return ICONS[i][1];
        return DOT;
    }
    function words(b) { return (b.textContent || '').trim() || b.getAttribute('aria-label') || ''; }

    var bar = null, own = false, mine = [], moreBtn = null, panel = null;

    function closePanel() {
        if (panel && !panel.hidden) { panel.hidden = true; moreBtn.setAttribute('aria-expanded', 'false'); }
    }
    function build() {
        // The page's own task bar if it has one; the shared one otherwise
        // (a div, never a nav - style.css gives nav a display, Code traps).
        bar = document.querySelector('body > .mobile-taskbar-shared, body > .mobile-taskbar');
        if (!bar) {
            bar = document.createElement('div');
            bar.setAttribute('role', 'toolbar');
            bar.className = 'mobile-taskbar mobile-taskbar-shared';
            bar.hidden = true;
            document.body.appendChild(bar);
            own = true;
        }
        src.forEach(function (b) {
            var nb = document.createElement('button');
            nb.type = 'button';
            nb.className = 'mobile-taskbar-btn m-ar-btn';
            nb.setAttribute('aria-label', b.getAttribute('aria-label') || words(b));
            nb.innerHTML = svg(iconFor(b)) + '<span class="mobile-taskbar-label"></span>';
            nb.querySelector('.mobile-taskbar-label').textContent = words(b);
            nb.addEventListener('click', function () { b.click(); });
            bar.appendChild(nb);
            mine.push({ src: b, btn: nb });
        });
        moreBtn = document.createElement('button');
        moreBtn.type = 'button';
        moreBtn.className = 'mobile-taskbar-btn m-ar-more';
        moreBtn.setAttribute('aria-label', moreLabel);
        moreBtn.setAttribute('aria-haspopup', 'true');
        moreBtn.setAttribute('aria-expanded', 'false');
        moreBtn.innerHTML = svg('<circle cx="5" cy="12" r="1"/><circle cx="12" cy="12" r="1"/><circle cx="19" cy="12" r="1"/>') + '<span class="mobile-taskbar-label"></span>';
        moreBtn.querySelector('.mobile-taskbar-label').textContent = moreLabel;
        bar.appendChild(moreBtn);
        panel = document.createElement('div');
        panel.className = 'mobile-more-panel action-row-more-panel m-ar-panel';
        panel.hidden = true;
        bar.appendChild(panel);
        moreBtn.addEventListener('click', function (e) {
            e.stopPropagation();
            if (!panel.hidden) { closePanel(); return; }
            panel.innerHTML = '';
            mine.filter(function (m) { return m.over && !m.src.hidden; }).forEach(function (m) {
                var it = document.createElement('button');
                it.type = 'button';
                it.className = 'action-row-more-item';
                it.textContent = words(m.src);
                it.disabled = !!m.src.disabled;
                it.addEventListener('click', function () { closePanel(); m.src.click(); });
                panel.appendChild(it);
            });
            panel.hidden = false;
            moreBtn.setAttribute('aria-expanded', 'true');
        });
        document.addEventListener('click', function (e) { if (panel && !panel.hidden && !e.target.closest('.m-ar-panel')) closePanel(); });
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closePanel(); });
        if (window.MutationObserver) new MutationObserver(place).observe(actions, { attributes: true, subtree: true, attributeFilter: ['hidden', 'disabled'] });
    }
    /** Mirrors hidden / disabled, and splits the buttons between the bar and its "...". */
    function place() {
        if (!bar) return;
        var phone = mq.matches;
        var others = Array.prototype.filter.call(bar.children, function (c) {
            return c.classList.contains('mobile-taskbar-btn') && !c.classList.contains('m-ar-btn') && !c.classList.contains('m-ar-more') && !c.hidden;
        }).length;
        var live = mine.filter(function (m) { return !m.src.hidden; });
        var room = MAX - others;
        var fit = live.length <= room ? live.length : Math.max(room - 1, 0);
        mine.forEach(function (m) {
            var i = live.indexOf(m);
            m.over = i >= fit;
            m.btn.hidden = !phone || i === -1 || m.over;
            m.btn.disabled = !!m.src.disabled;
        });
        moreBtn.hidden = !phone || live.length <= fit;
        if (moreBtn.hidden) closePanel();
    }
    function sync() {
        var phone = mq.matches;
        if (phone && !bar) build();
        if (!bar) return;
        row.classList.toggle('has-more', phone);
        if (own) {
            bar.hidden = !phone;
            document.body.classList.toggle('has-polish-taskbar', phone);
        }
        place();
        if (!phone) closePanel();
    }
    // After this script has run: some pages' own bars are built further down.
    setTimeout(function () {
        sync();
        if (mq.addEventListener) mq.addEventListener('change', sync);
        else if (mq.addListener) mq.addListener(sync);
    }, 0);
})();

/* ==========================================================================
   SHORT DATES WHEN A LONG ONE WRAPS (mobile polish round 2, Style Guide rule 11)

   Ed: "if there is a long form date that wraps on to a second line then make
   it shorter - morning checks is a good example". Morning checks' heading,
   "Today's checks - Wednesday 30 December 2026", took two lines on a phone.
   When it wraps, it is rebuilt with the short form - "Wed 30 Dec 2026" -
   through the same formatter (tz.js: the person's own date format and
   language). Only when it wraps: a heading that fits keeps the long form.

   🔴 Desktop never changes: nothing runs unless matchMedia matches; leaving
   phone width re-runs the page's own dateChanged() text. The page's heading
   is set by its own code (PHP, then dateChanged()); this only rewrites it
   afterwards, so the page's logic is untouched.
   ========================================================================== */
(function () {
    'use strict';
    var h = document.getElementById('dateDisplayText');
    var box = document.getElementById('checkDate');
    if (!h || !box || typeof window.fmtNaiveWeekday !== 'function' || typeof window.fmtNaiveTemplate !== 'function') return;
    var mq = window.matchMedia('(max-width: 768px)');
    var busy = false;

    /** Does the element take more than one line? */
    function wraps(el) {
        var lh = parseFloat(window.getComputedStyle(el).lineHeight) || (parseFloat(window.getComputedStyle(el).fontSize) * 1.3);
        return el.getBoundingClientRect().height > lh * 1.5;
    }
    function shorten() {
        if (busy || !mq.matches || !wraps(h) || typeof window.t !== 'function') return;
        var v = box.value;
        if (!/^\d{4}-\d{2}-\d{2}$/.test(v)) return;
        var d = new Date(v + 'T00:00:00'), today = new Date();
        today.setHours(0, 0, 0, 0);
        var short = window.fmtNaiveWeekday(d, true) + ' ' + window.fmtNaiveTemplate(d, 'D MON YYYY');
        var key = d.getTime() === today.getTime() ? 'morning-checks.dashboard.todays_checks' : 'morning-checks.dashboard.checks_for';
        busy = true;
        h.textContent = window.t(key, { date: short });
        busy = false;
    }
    if (window.MutationObserver) new MutationObserver(shorten).observe(h, { childList: true, characterData: true, subtree: true });
    shorten();
    window.addEventListener('resize', shorten);
    // Leaving phone width: the long form again, exactly as the page writes it.
    function sync() {
        if (mq.matches) { shorten(); return; }
        var v = box.value;
        if (!/^\d{4}-\d{2}-\d{2}$/.test(v) || typeof window.t !== 'function') return;
        var d = new Date(v + 'T00:00:00'), today = new Date();
        today.setHours(0, 0, 0, 0);
        var key = d.getTime() === today.getTime() ? 'morning-checks.dashboard.todays_checks' : 'morning-checks.dashboard.checks_for';
        busy = true;
        h.textContent = window.t(key, { date: window.fmtNaiveWeekday(d) + ' ' + window.fmtNaiveTemplate(d, 'D MONTH YYYY') });
        busy = false;
    }
    if (mq.addEventListener) mq.addEventListener('change', sync);
})();

/* ==========================================================================
   TICKETS - the Folders pane's own task bar (mobile polish round 2, Ed)

   On a phone the Folders pane spent three rows before "All Tickets": "‹ Back",
   the "Folders" heading, and the Department / Team / Analyst switch. They are
   one bottom bar now - ‹ Back · Department · Team · Analyst - in the same place
   as the list's bar, so the Folders button that brought you here sits where
   Back takes you out (Ed's case, accepted: "if you keep back at the top does
   that not waste space"). The phone's own back works as before.

   The page's buttons stay where they are and are CLICKED, so setFolderGrouping()
   and the pane switch run exactly as before; the bar mirrors which grouping is
   on and whether Team exists (it is hidden until the install has teams).
   🔴 Desktop never changes: a div (not a nav - see Code traps), hidden unless
   mobile.css's phone block shows it on the folders pane.
   ========================================================================== */
(function () {
    'use strict';
    var groups = Array.prototype.slice.call(document.querySelectorAll('.folder-header .folder-group-btn'));
    var back = document.querySelector('.mobile-subbar .msb-back');
    if (!groups.length || !back) return;
    var svg = function (inner) {
        return '<svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + inner + '</svg>';
    };
    var ICON = {
        back: '<polyline points="15 18 9 12 15 6"/>',
        department: '<path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/>',
        team: '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
        analyst: '<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>'
    };
    var bar = document.createElement('div');
    bar.setAttribute('role', 'toolbar');
    bar.className = 'mobile-taskbar tk-folders-bar';
    var add = function (icon, label, onTap) {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'mobile-taskbar-btn';
        b.setAttribute('aria-label', label);
        b.innerHTML = svg(icon) + '<span class="mobile-taskbar-label"></span>';
        b.querySelector('.mobile-taskbar-label').textContent = label;
        b.addEventListener('click', onTap);
        bar.appendChild(b);
        return b;
    };
    var backWords = (back.textContent || '').replace(/^[\s‹<]+/, '').trim() || 'Back';
    add(ICON.back, backWords, function () { back.click(); });
    var mirrors = groups.map(function (g) {
        var m = add(ICON[g.getAttribute('data-group')] || ICON.department, (g.textContent || '').trim(), function () { g.click(); });
        return { src: g, btn: m };
    });
    function sync() {
        mirrors.forEach(function (m) {
            m.btn.hidden = m.src.hidden;
            m.btn.classList.toggle('is-on', m.src.classList.contains('active'));
            m.btn.setAttribute('aria-pressed', m.src.classList.contains('active') ? 'true' : 'false');
        });
    }
    sync();
    if (window.MutationObserver) groups.forEach(function (g) {
        new MutationObserver(sync).observe(g, { attributes: true, attributeFilter: ['class', 'hidden'] });
    });
    document.body.appendChild(bar);
})();
