<?php
// FIRST: this page loads an includes/ file before config.php, so the version guard
// must run before that file is read - see includes/php_version_guard.php.
require_once __DIR__ . '/../includes/php_version_guard.php';
/**
 * Self-Service Portal — Dashboard.
 *
 * Chrome (head, theme, header, nav, footer) comes from includes/header.php and
 * includes/footer.php; shared styling from assets/css/self-service.css. This
 * file is now just the dashboard itself.
 */
$pageTitleKey = "self-service.dashboard.title";   // a KEY: i18n starts in header.php
$activeNav    = "dashboard";

$pageScripts = <<<'JS'
document.addEventListener('DOMContentLoaded', loadDashboard);
document.addEventListener('DOMContentLoaded', loadTraining);

        /* ---- Outstanding training -------------------------------------------
         *
         * Its own fetch rather than a field on get_dashboard.php: the LMS is a
         * separate module that can be switched off entirely, and the dashboard
         * must not start failing because a module somebody does not use is
         * mid-upgrade. A failure here leaves the panel hidden and the rest of
         * the page exactly as it was.
         *
         * ⚠️ as=portal — the analyst app and the portal share one session, so an
         * administrator signed into both would otherwise be shown their ANALYST
         * courses on the portal's own dashboard (#1529).
         */
        async function loadTraining() {
            const section = document.getElementById('trainingSection');
            if (!section) return;

            let rows = [];
            try {
                const r = await fetch('../api/lms/my_courses.php?as=portal');
                const d = await r.json();
                if (!d.success) return;
                rows = d.data || [];
            } catch (e) { return; }

            // ONLY WHAT IS STILL TO DO. A dashboard panel is a prompt, not a
            // record — listing courses somebody has already passed would make it
            // permanent furniture that stops meaning anything.
            const todo = rows.filter(r => ['passed', 'completed'].indexOf(r.status) === -1);
            if (!todo.length) return;   // stays hidden; costs nothing for everyone else

            // Soonest first, and anything overdue ahead of that.
            todo.sort((a, b) => {
                if (a.is_overdue !== b.is_overdue) return a.is_overdue ? -1 : 1;
                if (!a.deadline) return 1;
                if (!b.deadline) return -1;
                return a.deadline < b.deadline ? -1 : 1;
            });

            // ⚠️ The singular is a separate key, not {count} with a plural "s".
            // The i18n layer does not pluralise at all, and ONE course is the
            // ordinary case — "You have 1 courses to complete" is what somebody
            // given a single piece of training would otherwise read.
            const overdue = todo.filter(r => r.is_overdue).length;
            const one = todo.length === 1;
            document.getElementById('trainingCount').textContent = overdue
                ? window.t(one ? 'self-service.dashboard.training_overdue_one' : 'self-service.dashboard.training_overdue',
                           { count: todo.length, overdue: overdue })
                : window.t(one ? 'self-service.dashboard.training_count_one' : 'self-service.dashboard.training_count',
                           { count: todo.length });

            // Capped at three. The point is to prompt, and the Training page is
            // one click away for the whole list.
            document.getElementById('trainingList').innerHTML = todo.slice(0, 3).map(r => {
                const [pill, pillText] = r.is_overdue
                    ? ['bad',     window.t('self-service.training.status.overdue')]
                    : r.status === 'incomplete'
                        ? ['warn',    window.t('self-service.training.status.in_progress')]
                        : ['neutral', window.t('self-service.training.status.not_started')];

                // A bar only where there is something honest to measure: a SCORM
                // package reports no lesson count, and a course NOBODY HAS
                // OPENED has no position — an empty bar reading "Lesson 0 of 3"
                // is a progress indicator for an absence of progress, and the
                // pill beside it already says "Not started".
                const bar = (r.lesson_count > 0 && r.lesson_position > 0)
                    ? `<div class="tr-dash-bar"><div class="tr-dash-bar-fill" style="width:${
                          Math.round((r.lesson_position / r.lesson_count) * 100)}%"></div></div>
                       <span class="tr-dash-step">${escapeHtml(window.t('self-service.training.step', {
                          current: r.lesson_position, total: r.lesson_count }))}</span>`
                    : '';

                // fmtNaiveDate: a deadline is a picked calendar day, never
                // converted between timezones on the way to the screen.
                const due = r.deadline
                    ? `<span class="tr-dash-due${r.is_overdue ? ' over' : ''}">${escapeHtml(
                          r.is_overdue
                              ? window.t('self-service.dashboard.training_was_due', { date: fmtNaiveDate(r.deadline) })
                              : window.t('self-service.dashboard.training_due',     { date: fmtNaiveDate(r.deadline) }))}</span>`
                    : '';

                return `<a class="tr-dash-card${r.is_overdue ? ' over' : ''}" href="course.php?id=${encodeURIComponent(r.id)}">
                    <span class="tr-dash-name">${escapeHtml(r.title)}</span>
                    ${bar}
                    <span class="tr-dash-meta">
                        <span class="tr-dash-pill ${pill}">${escapeHtml(pillText)}</span>
                        ${due}
                    </span>
                </a>`;
            }).join('');

            section.style.display = '';
        }

        async function loadDashboard() {
            try {
                const resp = await fetch(API_BASE + 'get_dashboard.php');
                const data = await resp.json();

                if (!data.success) {
                    if (data.error === 'Not authenticated') {
                        window.location.href = 'login.php';
                        return;
                    }
                    console.error('Dashboard error:', data.error);
                    return;
                }

                renderSummaryCards(data.ticket_summary);
                renderRequests(data.requests);
                renderRecentTickets(data.recent_tickets);
                renderServiceStatus(data.services, data.default_impact);
                renderStatusIncidents(data.incidents);
                renderStatusPlanned(data.planned);
            } catch (err) {
                console.error('Failed to load dashboard:', err);
            }

            // Separate call, deliberately not awaited above: knowledge is a nice
            // extra, and a slow or failing article fetch must not hold up the
            // tickets the page actually exists for.
            loadPopularArticles();
        }

        // Reuses the Help Centre's own endpoint with sort=popular — no second
        // article query, and therefore no second copy of the visibility rules.
        async function loadPopularArticles() {
            const container = document.getElementById('articlesContainer');
            if (!container) return;
            try {
                const resp = await fetch(API_BASE + 'get_knowledge_articles.php?sort=popular&limit=6');
                const data = await resp.json();
                const list = (data.success && Array.isArray(data.articles)) ? data.articles : [];

                if (list.length === 0) {
                    container.innerHTML = '<div class="empty-state">' + escapeHtml(window.t('self-service.dashboard.no_articles')) + '</div>';
                    return;
                }

                container.innerHTML = '<div class="article-grid">' + list.map(a => `
                    <a class="article-card" href="help-centre.php?id=${encodeURIComponent(a.id)}">
                        <div class="article-card-title">${escapeHtml(a.title)}</div>
                        <div class="article-card-preview">${escapeHtml(a.preview || '')}</div>
                    </a>
                `).join('') + '</div>';
            } catch (err) {
                console.error('Failed to load articles:', err);
                container.innerHTML = '';
            }
        }

        // Lookup map populated from the dashboard payload — used by recent-tickets
        // table to colour status badges without a hardcoded name → class mapping
        let statusColourMap = {};

        function renderTicketOverview(summary) {
            const container = document.getElementById('ticketOverviewBody');
            if (!container) return;

            const total = Math.max(0, Number(summary && summary.total) || 0);
            const resolved = Math.max(0, Math.min(total, Number(summary && summary.resolved) || 0));
            const percent = total ? Math.round((resolved / total) * 100) : 0;
            const statuses = Array.isArray(summary && summary.statuses) ? summary.statuses : [];
            const statusRows = [
                `<div class="ticket-overview-row"><span>${escapeHtml(window.t('self-service.dashboard.resolved'))}</span><strong>${resolved}</strong></div>`,
                ...statuses
                .filter(s => !s.is_closed)
                .map(s => `<div class="ticket-overview-row"><span>${escapeHtml(s.name)}</span><strong>${Number(s.count) || 0}</strong></div>`)
            ].join('');
            const totalText = total
                ? window.t('self-service.dashboard.resolved_of_total', { resolved, total })
                : window.t('self-service.dashboard.no_tickets_yet');

            container.innerHTML = `
                <div class="ticket-overview-layout">
                    <div class="resolution-donut" style="--resolved-pct:${percent}%" role="img" aria-label="${escapeHtml(totalText)}">
                        <div class="resolution-donut-center">
                            <strong>${percent}%</strong>
                            <span>${escapeHtml(window.t('self-service.dashboard.resolved'))}</span>
                        </div>
                    </div>
                    <div class="ticket-overview-detail">
                        <div class="ticket-overview-summary">${escapeHtml(totalText)}</div>
                        <div class="ticket-overview-statuses">${statusRows}</div>
                    </div>
                </div>`;
        }

        function renderSummaryCards(summary) {
            const list = summary && Array.isArray(summary.statuses) ? summary.statuses : [];
            // TRAP: the colour lookup and the overview come BEFORE the early return. A
            // design (GH #604) may leave the counts widget out - Cards does - and the
            // badges in the ticket list still need their colours, the ring its numbers.
            statusColourMap = {};
            list.forEach(s => { statusColourMap[s.name] = s.colour || '#0078d4'; });
            renderTicketOverview(summary);   // draws only where the overview widget is placed

            const container = document.getElementById('summaryCards');
            if (!container) return;

            // One card per non-closed active status, plus a Total card
            // Tiles (GH #604): the status name small, the count large, a line under it - your
            // own (the design's captions, by status id) or worked out from how the status
            // behaves. The status tickets start in is tinted while it has any.
            if (container.dataset.display === 'tiles') {
                let captions = {};
                try { captions = JSON.parse(container.dataset.captions || '{}') || {}; } catch (e) { captions = {}; }
                const line = s => captions[s.id] || window.t('self-service.dashboard.' + (s.is_default ? 'tile_needs_attention' : (s.pauses_sla ? 'tile_waiting' : 'tile_working')));
                const tile = (label, n, sub, hot) => `<div class="ss-tile${hot ? ' is-hot' : ''}"><div class="ss-tile-label">${escapeHtml(label)}</div><div class="ss-tile-value">${n}</div><div class="ss-tile-sub">${escapeHtml(sub)}</div></div>`;
                container.innerHTML = list.filter(s => !s.is_closed).map(s => tile(s.name, Number(s.count) || 0, line(s), s.is_default && Number(s.count) > 0)).join('')
                    + tile(window.t('self-service.dashboard.tile_all'), (summary && summary.total) || 0, window.t('self-service.dashboard.tile_across_all'), false);
                return;
            }

            const cards = list
                .filter(s => !s.is_closed)
                .map(s => {
                    const c = s.colour || '#0078d4';
                    return `
                        <div class="summary-card" style="border-left: 4px solid ${c};">
                            <div class="card-label">${escapeHtml(s.name)}</div>
                            <div class="card-value">${s.count}</div>
                        </div>
                    `;
                })
                .join('');

            const totalCard = `
                <div class="summary-card card-total">
                    <div class="card-label">${escapeHtml(window.t('self-service.dashboard.total'))}</div>
                    <div class="card-value">${(summary && summary.total) || 0}</div>
                </div>
            `;

            container.innerHTML = cards + totalCard;
        }

        // Catalogue requests awaiting / after approval (#928). Hidden entirely when
        // the user has none, so it never adds noise for people who only raise tickets.
        // ── Cancel a request (GH #348) ──────────────────────────────────────
        let cancelRequests = {};
        let cancelId = 0;
        function openCancelRequest(id) {
            const r = cancelRequests[id];
            if (!r) return;
            cancelId = id;
            document.getElementById('reqCancelWhat').textContent = window.t('self-service.dashboard.req_cancel_text', { what: r.form_title });
            document.getElementById('reqCancelReason').value = '';
            document.getElementById('reqCancelError').style.display = 'none';
            document.getElementById('reqCancelConfirm').disabled = false;
            const dlg = document.getElementById('reqCancelDialog');
            if (dlg.showModal) dlg.showModal(); else dlg.setAttribute('open', '');
            document.getElementById('reqCancelReason').focus();
        }
        function closeCancelRequest() {
            const dlg = document.getElementById('reqCancelDialog');
            if (dlg.close) dlg.close(); else dlg.removeAttribute('open');
            cancelId = 0;
        }
        async function confirmCancelRequest() {
            const reason = document.getElementById('reqCancelReason').value.trim();
            const err = document.getElementById('reqCancelError');
            if (!reason) {
                err.textContent = window.t('self-service.dashboard.req_cancel_need_reason');
                err.style.display = '';
                document.getElementById('reqCancelReason').focus();
                return;
            }
            const btn = document.getElementById('reqCancelConfirm');
            btn.disabled = true;
            try {
                const res = await fetch(API_BASE + 'cancel_request.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ submission_id: cancelId, reason: reason })
                });
                const data = await res.json();
                if (!data.success) {
                    err.textContent = data.error || window.t('self-service.dashboard.req_cancel_failed');
                    err.style.display = '';
                    btn.disabled = false;
                    return;
                }
                closeCancelRequest();
                loadDashboard();
            } catch (e) {
                err.textContent = window.t('self-service.dashboard.req_cancel_failed');
                err.style.display = '';
                btn.disabled = false;
            }
        }

        /** GH #160 C2: tell the approvers again. The server allows one a day per step. */
        async function remindRequest(id, btn) {
            btn.disabled = true;
            try {
                const res = await fetch(API_BASE + 'remind_request.php', {
                    method: 'POST', headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ submission_id: id })
                });
                const data = await res.json();
                if (!data.success) { showToast(data.error || window.t('self-service.dashboard.req_remind_failed'), 'error'); btn.disabled = false; return; }
                btn.textContent = window.t('self-service.dashboard.req_reminded');
                showToast(window.t('self-service.dashboard.req_reminded_toast'), 'success');
            } catch (e) {
                showToast(window.t('self-service.dashboard.req_remind_failed'), 'error');
                btn.disabled = false;
            }
        }

        function renderRequests(requests) {
            const section = document.getElementById('requestsSection');
            const container = document.getElementById('requestsContainer');
            if (!section || !container) return;

            const list = Array.isArray(requests) ? requests : [];
            // The widget's own limit (GH #604 design; Cards: 6), 0 = every request.
            const limit = parseInt(container.dataset.limit || '0', 10) || 0;
            cancelRequests = {};
            list.forEach(r => { cancelRequests[r.id] = r; });
            if (list.length === 0) { section.style.display = 'none'; return; }
            section.style.display = '';

            const rows = list.map((r, index) => {
                let statusCell;
                if (r.approval_status === 'approved') {
                    const link = r.ticket_number
                        ? ` <a href="tickets.php?id=${r.ticket_id}" class="ticket-link">${escapeHtml(r.ticket_number)}</a>` : '';
                    statusCell = `<span class="req-pill approved">${escapeHtml(window.t('self-service.dashboard.req_approved'))}</span>${link}`;
                } else if (r.approval_status === 'rejected') {
                    statusCell = `<span class="req-pill rejected">${escapeHtml(window.t('self-service.dashboard.req_rejected'))}</span>`;
                    // GH #160 C2: declined by a manager or a cost centre owner - with their reason.
                    if (r.approval_comment) statusCell += `<div class="ticket-date">${escapeHtml(window.t('self-service.dashboard.req_declined_reason', { reason: r.approval_comment }))}</div>`;
                } else if (r.approval_status === 'cancelled') {
                    // GH #348: cancelled by the requester - the reason on hover.
                    statusCell = `<span class="req-pill cancelled" title="${escapeHtml(r.approval_comment || '')}">${escapeHtml(window.t('self-service.dashboard.req_cancelled'))}</span>`;
                } else if (r.approval_status === 'not_required') {
                    // GH #348: a request with no approval - sent, and its ticket once there is one.
                    const link = r.ticket_number
                        ? ` <a href="tickets.php?id=${r.ticket_id}" class="ticket-link">${escapeHtml(r.ticket_number)}</a>` : '';
                    statusCell = `<span class="req-pill sent">${escapeHtml(window.t('self-service.dashboard.req_sent'))}</span>${link}`;
                } else {
                    statusCell = `<span class="req-pill pending">${escapeHtml(window.t('self-service.dashboard.req_pending'))}</span>`;
                    // GH #160: a request with approval steps says which one it is waiting on.
                    if (r.step && r.step.count > 1) {
                        statusCell += ` <span class="ticket-date">${escapeHtml(window.t(r.step.name ? 'self-service.dashboard.req_step_named' : 'self-service.dashboard.req_step', { name: r.step.name, p: r.step.position, n: r.step.count }))}</span>`;
                    }
                }
                // Cancel, while it can still be (GH #348) - in the state cell, so the
                // phone layout, which keys on the column, is unchanged.
                if (r.can_cancel) {
                    statusCell += `<button type="button" class="req-cancel" onclick="openCancelRequest(${Number(r.id)})">${escapeHtml(window.t('self-service.dashboard.req_cancel'))}</button>`;
                }
                // GH #160 C2: Remind the approvers - at most once a day per step.
                if (r.can_remind) {
                    statusCell += `<button type="button" class="req-cancel req-remind" onclick="remindRequest(${Number(r.id)}, this)" title="${escapeHtml(window.t('self-service.dashboard.req_remind_title'))}">${escapeHtml(window.t('self-service.dashboard.req_remind'))}</button>`;
                }
                // #298: answers the approver changed after it was sent - folded, one line each.
                const blank = window.t('self-service.dashboard.req_changed_blank');
                const changes = (r.changes || []).length
                    ? `<details class="ticket-date"><summary>${escapeHtml(window.t('self-service.dashboard.req_changed', { n: r.changes.length }))}</summary>`
                      + r.changes.map(c => `<div>${escapeHtml(window.t('self-service.dashboard.req_changed_line', { field: c.label, old: c.old || blank, new: c.new || blank }))} · ${formatDate(c.at)}</div>`).join('')
                      + `</details>` : '';
                return `<tr${limit && index >= limit ? ' hidden data-request-extra' : ''}>
                    <td>${escapeHtml(r.form_title)}${r.price_label ? `<div class="ticket-date">${escapeHtml(r.price_label)}</div>` : ''}${changes}</td>
                    <td>${statusCell}</td>
                    <td><span class="ticket-date">${formatDate(r.submitted_date)}</span></td>
                </tr>`;
            }).join('');

            /* `req-table` tells this table apart from the recent-tickets one
               below. Both are `.ticket-table`, but this has three columns
               (request, status, submitted) against that one's five — and the
               phone card layout keys on column INDEX, so without a hook the
               status cell here is styled as though it were a subject. The
               class carries no styling at any width, so the desktop table is
               unchanged. */
            container.innerHTML = `<table class="ticket-table req-table">
                <thead><tr>
                    <th>${escapeHtml(window.t('self-service.dashboard.req_col_request'))}</th>
                    <th>${escapeHtml(window.t('self-service.dashboard.req_col_status'))}</th>
                    <th>${escapeHtml(window.t('self-service.dashboard.req_col_submitted'))}</th>
                </tr></thead>
                <tbody>${rows}</tbody>
            </table>`;
            const moreButton = document.getElementById('requestsShowMore');
            if (moreButton) {
                moreButton.hidden = !(limit && list.length > limit);
                moreButton.onclick = () => {
                    container.querySelectorAll('tr[data-request-extra]').forEach(row => { row.hidden = false; });
                    moreButton.hidden = true;
                };
            }
        }

        function renderRecentTickets(tickets) {
            const container = document.getElementById('ticketsContainer');

            if (!tickets || tickets.length === 0) {
                container.innerHTML = '<div class="empty-state">' + escapeHtml(window.t('self-service.dashboard.no_tickets')) + ' <a href="new-ticket.php">' + escapeHtml(window.t('self-service.dashboard.create_first')) + '</a></div>';
                return;
            }

            // TRAP: the widget's own limit (Cards: 6) is applied HERE, never by shortening
            // the API's list - Classic shows all ten, and an install that never chose
            // Cards must not see a change (#619). The fixed column widths go with the look.
            const limit = parseInt(container.dataset.limit || '0', 10) || 0;
            if (limit) tickets = tickets.slice(0, limit);
            const cardsLayout = document.body.classList.contains('ss-dashboard-cards');

            let html = `<table class="ticket-table${cardsLayout ? ' dashboard-ticket-table' : ''}">
                ${cardsLayout ? '<colgroup><col style="width:22%"><col style="width:26%"><col style="width:17%"><col style="width:15%"><col style="width:20%"></colgroup>' : ''}
                <thead>
                    <tr>
                        <th>${escapeHtml(window.t('self-service.dashboard.col_ticket'))}</th>
                        <th>${escapeHtml(window.t('self-service.dashboard.col_subject'))}</th>
                        <th>${escapeHtml(window.t('self-service.dashboard.col_status'))}</th>
                        <th>${escapeHtml(window.t('self-service.dashboard.col_priority'))}</th>
                        <th>${escapeHtml(window.t('self-service.dashboard.col_updated'))}</th>
                    </tr>
                </thead>
                <tbody>`;

            tickets.forEach(t => {
                const statusStyle = buildStatusBadgeStyle(t.status_colour || statusColourMap[t.status]);
                const priorityClass = getPriorityClass(t.priority);
                const date = formatDate(t.updated_datetime || t.created_datetime);

                html += `<tr>
                    <td><a href="tickets.php?id=${t.id}" class="ticket-link"><span class="ticket-number">${escapeHtml(t.ticket_number)}</span></a></td>
                    <td><a href="tickets.php?id=${t.id}" class="ticket-link">${escapeHtml(t.subject)}</a></td>
                    <td><span class="status-badge" style="${statusStyle}">${escapeHtml(t.status)}</span></td>
                    <td><span class="priority-badge ${priorityClass}">${escapeHtml(t.priority || 'Normal')}</span></td>
                    <td><span class="ticket-date">${date}</span></td>
                </tr>`;
            });

            html += '</tbody></table>';
            container.innerHTML = html;
        }

        /**
         * Incidents behind an outage, and what has been said about them (#99).
         *
         * ⚠️ COLLAPSED by default, which the requester asked for and which is
         * right for a different reason too: most people looking at a status page
         * want to know whether something is wrong, not to read the whole history.
         * The updates are fetched when somebody opens one, so a portal nobody
         * expands costs nothing.
         *
         * The server sends only incidents that have at least one external
         * update, and only when an administrator has switched this on — so an
         * empty list here is the normal state, not a failure.
         */
        function renderStatusIncidents(incidents) {
            const box = document.getElementById('statusIncidents');
            if (!box) return;

            if (!incidents || !incidents.length) {
                box.innerHTML = '';
                box.hidden = true;
                return;
            }
            box.hidden = false;

            box.innerHTML = `<h3 class="inc-list-heading">${escapeHtml(window.t('self-service.status.incidents_heading'))}</h3>`
                + incidents.map(inc => {
                    const svcs = (inc.services || []).map(s =>
                        `<span class="inc-svc"${s.impact_colour ? ` style="background:${escapeHtml(s.impact_colour)};color:#fff;"` : ''}>${escapeHtml(s.service_name)}</span>`
                    ).join('');

                    // A resolved incident says so plainly. It is the most
                    // reassuring thing on the page for somebody who was hit by it.
                    const resolved = Number(inc.is_resolved) === 1;

                    return `
                    <div class="inc-card${resolved ? ' is-resolved' : ''}" data-incident="${inc.id}">
                        <div class="inc-card-head">
                            <span class="inc-card-title">${escapeHtml(inc.title || '')}</span>
                            <span class="inc-card-state">${escapeHtml(inc.status || '')}</span>
                        </div>
                        ${svcs ? `<div class="inc-card-svcs">${svcs}</div>` : ''}
                        <button type="button" class="inc-card-toggle" onclick="toggleStatusUpdates(${inc.id}, this)">
                            ${escapeHtml(window.t('self-service.status.show_updates', { n: inc.update_count }))}
                        </button>
                        <div class="inc-card-updates" id="incUpd${inc.id}" hidden></div>
                    </div>`;
                }).join('');
        }

        /**
         * Planned maintenance that has not started yet (3.2.0). The same cards
         * as the incidents, without updates to open: it is an announcement.
         * Empty unless an administrator shows incidents on the portal at all.
         */
        function renderStatusPlanned(planned) {
            const box = document.getElementById('statusPlanned');
            if (!box) return;
            if (!planned || !planned.length) { box.innerHTML = ''; box.hidden = true; return; }
            box.hidden = false;
            const when = p => {
                const s = fmtDateTime(p.start);
                return p.end ? window.t('self-service.status.planned_range', { start: s, end: fmtDateTime(p.end) })
                             : window.t('self-service.status.planned_open', { start: s });
            };
            box.innerHTML = `<h3 class="inc-list-heading">${escapeHtml(window.t('self-service.status.planned_heading'))}</h3>`
                + planned.map(p => {
                    const svcs = (p.services || []).map(s =>
                        `<span class="inc-svc"${s.colour ? ` style="background:${escapeHtml(s.colour)};color:#fff;"` : ''}>${escapeHtml(s.name)}</span>`).join('');
                    return `
                    <div class="inc-card">
                        <div class="inc-card-head">
                            <span class="inc-card-title">${escapeHtml(p.title || '')}</span>
                            <span class="inc-card-state">${escapeHtml(when(p))}</span>
                        </div>
                        ${p.comment ? `<div class="inc-card-note">${escapeHtml(p.comment)}</div>` : ''}
                        ${svcs ? `<div class="inc-card-svcs">${svcs}</div>` : ''}
                    </div>`;
                }).join('');
        }

        async function toggleStatusUpdates(incidentId, btn) {
            const box = document.getElementById('incUpd' + incidentId);
            if (!box) return;

            if (!box.hidden) {
                box.hidden = true;
                btn.textContent = btn.dataset.showLabel || window.t('self-service.status.show_updates', { n: '' });
                return;
            }

            // Remember the collapsed label before replacing it, so re-collapsing
            // puts back the count rather than a guess at it.
            if (!btn.dataset.showLabel) btn.dataset.showLabel = btn.textContent.trim();
            box.hidden = false;

            if (!box.dataset.loaded) {
                box.innerHTML = `<div class="inc-upd-loading">${escapeHtml(window.t('self-service.status.loading'))}</div>`;
                try {
                    const d = await fetch('../api/self-service/get_incident_updates.php?incident_id=' + incidentId)
                        .then(r => r.json());
                    const rows = (d.success && d.updates) ? d.updates : [];

                    // A table with timestamps, as asked for: what was said, when,
                    // oldest first, so it reads as the story of the outage.
                    box.innerHTML = rows.length
                        ? `<table class="inc-upd-table">${rows.map(u => `
                            <tr>
                                <td class="inc-upd-when">${escapeHtml(formatWhen(u.created_datetime))}</td>
                                <td class="inc-upd-body">
                                    ${u.status ? `<span class="inc-upd-status">${escapeHtml(u.status)}</span>` : ''}
                                    ${u.comment ? `<span class="inc-upd-text">${escapeHtml(u.comment)}</span>` : ''}
                                </td>
                            </tr>`).join('')}</table>`
                        : `<div class="inc-upd-loading">${escapeHtml(window.t('self-service.status.no_updates'))}</div>`;
                    box.dataset.loaded = '1';
                } catch (e) {
                    box.innerHTML = `<div class="inc-upd-loading">${escapeHtml(window.t('self-service.status.load_failed'))}</div>`;
                }
            }
            btn.textContent = window.t('self-service.status.hide_updates');
        }

        /** Stored UTC, shown in the reader's own zone — same as everything else here. */
        function formatWhen(dt) {
            try {
                const d = parseUTCDate(dt);
                return (!d || isNaN(d.getTime())) ? dt : fmtDateTime(d);
            } catch (e) { return dt; }
        }

        function renderServiceStatus(services, defaultImpact) {
            const container = document.getElementById('statusContainer');
            if (!container) return;   // Service Status switched off (GH #217)

            if (!services || services.length === 0) {
                container.innerHTML = '<div class="empty-state">' + escapeHtml(window.t('self-service.dashboard.no_services')) + '</div>';
                return;
            }

            // "All clear" = every service sitting at the configured default impact
            // level, whatever it is called. Testing against the literal 'Operational'
            // meant renaming the level silently hid this banner for good (GH #70).
            const okName = (defaultImpact && defaultImpact.name) || 'Operational';
            const allOk = services.every(s => s.current_status === okName);

            let html = '';
            if (allOk) {
                html += `<div class="all-operational">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#065f46" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
                        <polyline points="22 4 12 14.01 9 11.01"></polyline>
                    </svg>
                    ${escapeHtml(window.t('self-service.dashboard.all_operational'))}
                </div>`;
            }

            html += '<div class="service-list">';
            services.forEach(svc => {
                // Colour from the lookup row wins; the hardcoded class map is only a
                // fallback for a level with no colour set (GH #70 — a renamed level
                // matched nothing in that map and came out looking Operational).
                const colour = svc.current_status_colour;
                const badgeAttrs = colour
                    ? `class="impact-badge" style="${buildStatusBadgeStyle(colour)}"`
                    : `class="impact-badge ${getImpactClass(svc.current_status)}"`;
                html += `<div class="service-item">
                    <span class="svc-name">${escapeHtml(svc.name)}</span>
                    <span ${badgeAttrs}>${escapeHtml(svc.current_status)}</span>
                </div>`;
            });
            html += '</div>';

            container.innerHTML = html;
        }

        // Build inline style for a status badge from the lookup colour:
        // tinted background (~12% alpha) with the same colour for text — matches
        // the existing visual language of the legacy hardcoded badges
        function buildStatusBadgeStyle(colour) {
            const c = colour || '#0078d4';
            return `background-color: ${c}1f; color: ${c}; border: 1px solid ${c}33;`;
        }

        function getPriorityClass(priority) {
            const map = {
                'High': 'priority-high',
                'Normal': 'priority-normal',
                'Low': 'priority-low'
            };
            return map[priority] || 'priority-normal';
        }

        function getImpactClass(status) {
            const map = {
                'Operational': 'impact-operational',
                'Degraded': 'impact-degraded',
                'Partial Outage': 'impact-partial-outage',
                'Major Outage': 'impact-major-outage',
                'Maintenance': 'impact-maintenance'
            };
            return map[status] || 'impact-operational';
        }

        function formatDate(dateStr) {
            // `new Date(dateStr)` with no Z treated a UTC database value as browser
            // LOCAL time, so portal timestamps were showing the wrong instant, not
            // just the wrong shape. parseUTCDate (inside fmtDateTime) marks it UTC.
            if (!dateStr) return '';
            try {
                return fmtDateTime(dateStr);
            } catch (e) {
                return dateStr;
            }
        }

        function escapeHtml(text) {
            const div = document.createElement('div');
            div.textContent = text || '';
            return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }
JS;

require __DIR__ . "/includes/header.php";
?>
        <?php
        /* The home page is drawn from a DESIGN (includes/portal_designer.php, wiki
           Portal-Designer-Design, GH #604): sections with a column layout, widgets in
           the columns. header.php resolved it for this person's company and set the
           look's body class; with nothing stored it is the template System ->
           Self-service portal -> Appearance names (Classic, as 7.8.0, unless Cards).

           Each widget below is written ONCE and draws itself from its own options.
           TRAP: never copy a widget's markup into a second place - the page's script
           finds its containers by id (getElementById finds only the first), and
           tests/duplicate-element-ids.php fails a file that repeats one. The model
           refuses a design that uses a widget twice, and the loop at the bottom skips
           a repeat that somehow got stored. */
        require_once __DIR__ . '/../includes/portal_designer.php';
        $ssDesign = $ssHomeDesign ?? portalDesignTemplate('classic');
        $ssCardsLook = $ssDesign['look'] === 'cards';
        // A widget's heading: the name the design gives it, else the translated default.
        $ssHeading = function (array $w, string $key): string {
            return htmlspecialchars(($w['title'] ?? '') !== '' ? $w['title'] : t($key));
        };
        /* GH #643: the widgets with no heading of their own (action buttons, approvals, ticket
           counts) show the design's heading above them only when it gives one - empty keeps
           today's look, so no portal changes until someone types a heading.
           TRAP: every widget the designer offers a Heading for must use $ssHeading or this;
           tests/portal-designer-headings.php fails a widget that ignores it. */
        $ssOwnHeading = function (array $w): string {
            $t = trim((string)($w['title'] ?? ''));
            return $t === '' ? '' : '<h2 class="ss-w-heading">' . htmlspecialchars($t) . '</h2>';
        };

        $ssWidgets = [];
        $ssWidgets['welcome'] = function (array $w) use ($ss_user_name): void { ?>
        <div class="welcome-section">
            <h1><?php echo htmlspecialchars(($w['title'] ?? '') !== '' ? $w['title'] : t('self-service.dashboard.welcome', ['name' => $ss_user_name])); ?></h1>
            <?php /* GH #645: the design's own line under the greeting, else the translated default */ ?>
            <p><?php echo htmlspecialchars(($w['options']['tagline'] ?? '') !== '' ? $w['options']['tagline'] : t('self-service.dashboard.welcome_sub')); ?></p>
        </div>
        <?php };

        /* Requests waiting for THIS person's decision (managers, cost centre owners, access
           service owners). Shown only when there are some: an approver should not have to
           know to open the Approvals tab. Fails closed and quietly, like the nav's tabs. */
        $ssWidgets['approvals'] = function (array $w) use ($ss_user_id, $ssOwnHeading): void {
        $apWaiting = 0;
        if (portalModuleOn('forms')) {
            try {
                require_once __DIR__ . '/../includes/catalogue_approvals.php';
                $apConn = connectToDatabase();
                if (catalogueUserIsApprover($apConn, (int)$ss_user_id)) {
                    $apWaiting = (int)(catalogueUserApprovalsList($apConn, (int)$ss_user_id, 'mine')['counts']['mine'] ?? 0);
                }
            } catch (Throwable $e) {
                $apWaiting = 0;
            }
        }
        if (portalModuleOn('purchase-orders')) {   // 7.0.0 PO stage 2: purchase orders waiting on this person
            try {
                require_once __DIR__ . '/../includes/services/purchase_orders.php';
                $apWaiting += count(PurchaseOrdersService::portalApprovals(connectToDatabase(), (int)$ss_user_id));
            } catch (Throwable $e) { /* quietly, like the requests above */ }
        }
        if ($apWaiting > 0): ?>
        <style>
            .ap-waiting { display: flex; align-items: center; justify-content: space-between; gap: var(--space-3, 12px); flex-wrap: wrap;
                margin: 0 0 18px; padding: 14px 18px; border-radius: var(--radius-xl, 10px); text-decoration: none;
                background: var(--info-bg); color: var(--info-text); border-left: 4px solid var(--ss-accent, var(--accent)); }
            .ap-waiting:hover { filter: brightness(0.97); }
            .ap-waiting-text { font-size: var(--font-size-lg, 14px); }
            .ap-waiting-text strong { font-size: var(--font-size-xl, 16px); }
            .ap-waiting-go { font-weight: 600; font-size: var(--font-size-md, 13px); white-space: nowrap; }
        </style>
        <?php echo $ssOwnHeading($w); ?>
        <a class="ap-waiting" href="approvals.php">
            <span class="ap-waiting-text"><?php echo $apWaiting === 1
                ? t('self-service.dashboard.approvals_waiting_one', ['n' => '<strong>1</strong>'])
                : t('self-service.dashboard.approvals_waiting', ['n' => '<strong>' . $apWaiting . '</strong>']); ?></span>
            <span class="ap-waiting-go"><?php echo htmlspecialchars(t('self-service.dashboard.approvals_review')); ?> &rarr;</span>
        </a>
        <?php endif;
        };

        /* The two things people come here to do. Moved out of the nav bar: they are
           actions, not destinations. Its labels: the design's own (Cards: from
           Appearance), else the look's translated default. */
        $ssWidgets['actions'] = function (array $w) use ($ssCardsLook, $ssOwnHeading): void {
            $o = $w['options'];
            $primary = portalModuleOn('forms') ? $o['primary'] : ($o['primary'] === 'none' ? 'none' : 'help');
            $helpLabel = $o['help_label'] !== '' ? $o['help_label'] : t($ssCardsLook ? 'self-service.dashboard.cards_get_it_help' : 'self-service.dashboard.action_new_ticket');
            $helpTip   = $o['help_label'] !== '' || $ssCardsLook ? $helpLabel : t('self-service.dashboard.action_new_ticket_sub');
            $svcLabel  = $o['service_label'] !== '' ? $o['service_label'] : t($ssCardsLook ? 'self-service.dashboard.cards_request_service' : 'self-service.dashboard.action_catalogue');
            $svcTip    = $o['service_label'] !== '' || $ssCardsLook ? $svcLabel : t('self-service.dashboard.action_catalogue_sub'); ?>
        <?php echo $ssOwnHeading($w); ?>
        <div class="portal-actions">
            <!-- The explanatory line is a tooltip, not body text: it was the only
                 thing forcing these wider than a status card, and they line up
                 with the cards below because both use the same grid tracks. -->
            <a class="portal-action portal-action-help<?php echo $primary === 'help' ? ' is-primary' : ''; ?>" href="new-ticket.php"
               title="<?php echo htmlspecialchars($helpTip); ?>">
                <span class="portal-action-icon">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                </span>
                <span class="portal-action-title"><?php echo htmlspecialchars($helpLabel); ?></span>
            </a>
            <?php if (portalModuleOn('forms')): /* GH #217 */ ?>
            <a class="portal-action portal-action-service<?php echo $primary === 'service' ? ' is-primary' : ''; ?>" href="catalogue.php"
               title="<?php echo htmlspecialchars($svcTip); ?>">
                <span class="portal-action-icon">
                    <?php if ($ssCardsLook): /* #619: a clipboard for "Request a service"; Classic keeps its cart */ ?>
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="5" y="5" width="14" height="17" rx="2"/><path d="M9 5V3h6v2M9 11h6M9 15h6M9 19h3"/></svg>
                    <?php else: ?>
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/><path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/></svg>
                    <?php endif; ?>
                </span>
                <span class="portal-action-title"><?php echo htmlspecialchars($svcLabel); ?></span>
            </a>
            <?php endif; ?>
        </div>
        <?php };

        /* Outstanding training. In Classic ABOVE the ticket counts deliberately: this
           is the one thing on the dashboard that is asking something OF the person
           rather than telling them where their own requests are up to, and it is the
           reason they were emailed. Hidden entirely unless they have something to do,
           so it costs nothing for the majority of installs that never push training to
           the portal. */
        $ssWidgets['training'] = function (array $w): void { $trTitle = trim((string)($w['title'] ?? '')); ?>
        <style>
            #trainingSection { margin-bottom: 22px; }
            .tr-dash-head { display: flex; align-items: baseline; justify-content: space-between; gap: var(--space-3, 12px); flex-wrap: wrap; }
            .tr-dash-all { font-size: var(--font-size-md, 13px); font-weight: 600; text-decoration: none; color: var(--ss-accent, var(--accent, #0078d4)); }

            /* CARDS, not full-width rows. Three grids already run down this page
               — the actions, the ticket counts and the article list — and all of
               them use auto-fill tracks so they line up with each other. A row
               list here stretched a course title across the whole window and
               parked its due date a foot away from it. 240px matches
               .article-grid, the nearest thing in kind. */
            .tr-dash-grid {
                display: grid;
                grid-template-columns: repeat(auto-fill, minmax(240px, 1fr));
                gap: var(--space-3, 12px);
                padding: var(--space-4, 16px) var(--space-5, 20px);
            }

            .tr-dash-card {
                display: flex;
                flex-direction: column;
                gap: var(--space-2, 8px);
                padding: 14px var(--space-4, 16px);
                border: 1px solid var(--border, #e5e7eb);
                border-radius: var(--radius-lg, 8px);
                background: var(--surface, #fff);
                text-decoration: none;
                color: inherit;
            }
            .tr-dash-card:hover { border-color: var(--ss-accent, var(--accent, #0078d4)); }
            /* The one that is late gets a spine, so it is findable without
               reading — the same device the Contracts totals use for a warning. */
            .tr-dash-card.over { border-left: 3px solid var(--danger-text, #991b1b); }

            .tr-dash-name { font-weight: 600; color: var(--text, #333); line-height: 1.35; }

            .tr-dash-meta { display: flex; align-items: center; gap: var(--space-2, 8px); flex-wrap: wrap; margin-top: auto; }
            .tr-dash-pill {
                display: inline-block;
                padding: 2px 9px;
                border-radius: var(--radius-pill, 999px);
                font-size: var(--font-size-xs, 11px);
                font-weight: 700;
                border: 1px solid transparent;
            }
            .tr-dash-pill.bad     { background: var(--danger-bg, #fee2e2); color: var(--danger-text, #991b1b); border-color: var(--danger-border, #fca5a5); }
            .tr-dash-pill.warn    { background: var(--warning-bg, #fef3c7); color: var(--warning-text, #92400e); border-color: var(--warning-border, #fcd34d); }
            .tr-dash-pill.neutral { background: var(--surface-3, #f5f6f8); color: var(--text-muted, #666); border-color: var(--border, #e5e7eb); }

            .tr-dash-due  { font-size: var(--font-size-sm, 12px); color: var(--text-muted, #666); }
            .tr-dash-due.over { color: var(--danger-text, #991b1b); font-weight: 600; }

            .tr-dash-bar { height: 5px; border-radius: 3px; background: var(--surface-3, #eef0f3); overflow: hidden; }
            .tr-dash-bar-fill { height: 100%; background: var(--ss-accent, var(--accent, #0078d4)); }
            .tr-dash-step { font-size: var(--font-size-xs, 11px); color: var(--text-muted, #666); }

            @media (max-width: 640px) {
                .tr-dash-grid { grid-template-columns: 1fr; padding: 14px; }
            }
        </style>
        <div class="portal-section" id="trainingSection" style="display:none;">
            <div class="section-header tr-dash-head">
                <?php /* GH #643: a design's heading replaces the count as the heading, and the count
                         (filled in by the script) follows it in smaller type - one #trainingCount either way. */ ?>
                <h2><?php if ($trTitle !== ''): ?><span class="tr-dash-title"><?php echo htmlspecialchars($trTitle); ?></span> <?php endif; ?><span id="trainingCount"<?php echo $trTitle !== '' ? ' class="tr-dash-sub"' : ''; ?>></span></h2>
                <a class="tr-dash-all" href="training.php"><?php echo htmlspecialchars(t('self-service.dashboard.training_all')); ?></a>
            </div>
            <div class="tr-dash-grid" id="trainingList"></div>
        </div>
        <?php };

        // Summary Cards (rendered by the script from active ticket_statuses). Bars, as always,
        // or Tiles (GH #604): the script reads data-display and the design's own captions.
        $ssWidgets['counts'] = function (array $w) use ($ssOwnHeading): void {
            $o = $w['options'];
            // ONE element either way (the duplicate-id guard): only its attributes differ.
            $tiles = ($o['display'] ?? 'bars') === 'tiles'; ?>
        <?php echo $ssOwnHeading($w); ?>
        <div class="summary-cards<?php echo $tiles ? ' ss-tiles' : ''; ?>" id="summaryCards"<?php if ($tiles): ?> data-display="tiles" data-captions="<?php echo htmlspecialchars(json_encode((object)($o['captions'] ?? [])), ENT_QUOTES); ?>"<?php endif; ?>></div>
        <?php };

        /* Your requests (#928): catalogue requests awaiting or after approval. Hidden
           until the script finds at least one, so it costs nothing for ticket-only
           users. A pending request isn't a ticket yet, so this is the ONLY place the
           requester can see it. data-limit: how many before Show more (0 = all). */
        $ssWidgets['requests'] = function (array $w) use ($ssHeading): void { $o = $w['options']; ?>
        <style>
            /* Match the summary-cards bottom margin (22px) so this sits evenly between
               the cards above and the Recent Tickets grid below, rather than butting
               against it — .portal-section carries no margin of its own. */
            #requestsSection { margin-bottom: 22px; }
            .req-pill { display: inline-block; font-size: var(--font-size-sm, 12px); font-weight: 600; padding: 2px 10px; border-radius: 11px; }
            .req-pill.pending  { background: var(--warning-bg, #fef3c7); color: var(--warning-text, #92400e); }
            .req-pill.approved { background: var(--success-bg, #dcfce7); color: var(--success-text, #166534); }
            .req-pill.rejected { background: var(--danger-bg, #fee2e2);  color: var(--danger-text, #991b1b); }
            .req-pill.sent     { background: var(--info-bg, #e0f2fe);    color: var(--info-text, #075985); }
            .req-pill.cancelled { background: var(--surface-2, #f1f3f5);  color: var(--text-muted, #666); }
            /* Cancel (GH #348): quiet beside the state, a link rather than a button. */
            .req-cancel { margin-left: 10px; padding: 0; border: none; background: none; font: inherit; font-size: var(--font-size-md, 13px);
                color: var(--danger-text, #b91c1c); cursor: pointer; text-decoration: underline; }
            /* Remind (GH #160 C2): the same quiet link, not in the warning colour. */
            .req-cancel.req-remind { color: var(--ss-accent, #0f766e); }
            .req-cancel.req-remind:disabled { color: var(--text-muted, #666); text-decoration: none; cursor: default; }
            .req-dialog { margin: auto; border: none; border-radius: var(--radius-xl, 10px); padding: 0; width: min(440px, calc(100vw - 32px));
                background: var(--surface, #fff); color: var(--text, #333); box-shadow: 0 10px 40px rgba(0,0,0,0.25); }
            .req-dialog::backdrop { background: rgba(0,0,0,0.45); }
            .req-dialog h3 { margin: 0; padding: 18px var(--space-5, 20px) 6px; font-size: var(--font-size-2xl, 18px); }
            .req-dialog p { margin: 0; padding: 0 var(--space-5, 20px) var(--space-3, 12px); font-size: var(--font-size-lg, 14px); color: var(--text-muted, #666); }
            .req-dialog textarea { display: block; width: calc(100% - 40px); margin: 0 var(--space-5, 20px); min-height: 90px; padding: 10px; box-sizing: border-box;
                border: 1px solid var(--border, #d0d5da); border-radius: var(--radius-md, 6px); font: inherit; font-size: var(--font-size-lg, 14px); resize: vertical;
                background: var(--surface, #fff); color: var(--text, #333); }
            .req-dialog .req-dialog-error { color: var(--danger-text, #b91c1c); padding: 6px var(--space-5, 20px) 0; font-size: var(--font-size-md, 13px); }
            .req-dialog-actions { display: flex; justify-content: flex-end; gap: 10px; padding: var(--space-4, 16px) var(--space-5, 20px) 18px; }
            .req-dialog .req-danger { background: var(--danger, #dc2626); color: #fff; border: none; }
            .req-dialog .req-danger:disabled { opacity: 0.6; }
        </style>
        <?php /* Cancel a request (GH #348) - asked for by mistake, or no longer needed.
                 The reason is required: the approver reads it. */ ?>
        <dialog class="req-dialog" id="reqCancelDialog">
            <h3><?php echo htmlspecialchars(t('self-service.dashboard.req_cancel_title')); ?></h3>
            <p id="reqCancelWhat"></p>
            <textarea id="reqCancelReason" maxlength="1000" placeholder="<?php echo htmlspecialchars(t('self-service.dashboard.req_cancel_reason_ph')); ?>"
                      aria-label="<?php echo htmlspecialchars(t('self-service.dashboard.req_cancel_reason')); ?>"></textarea>
            <div class="req-dialog-error" id="reqCancelError" style="display:none;"></div>
            <div class="req-dialog-actions">
                <button type="button" class="btn btn-secondary" onclick="closeCancelRequest()"><?php echo htmlspecialchars(t('self-service.dashboard.req_cancel_keep')); ?></button>
                <button type="button" class="btn req-danger" id="reqCancelConfirm" onclick="confirmCancelRequest()"><?php echo htmlspecialchars(t('self-service.dashboard.req_cancel_confirm')); ?></button>
            </div>
        </dialog>
            <div class="portal-section" id="requestsSection" style="display:none;">
                <div class="section-header">
                    <h2><?php echo $ssHeading($w, 'self-service.dashboard.your_requests'); ?></h2>
                    <?php if ($o['show_more']): ?>
                    <button type="button" class="section-link dashboard-more" id="requestsShowMore" hidden><?php echo htmlspecialchars(t('self-service.dashboard.show_more_tickets')); ?></button>
                    <?php endif; ?>
                </div>
                <div id="requestsContainer" data-limit="<?php echo (int)$o['limit']; ?>"></div>
            </div>
        <?php };

        // Recent tickets. data-limit: how many to show (0 = all the API returns, ten).
        $ssWidgets['tickets'] = function (array $w) use ($ssHeading, $ssCardsLook): void { $o = $w['options']; ?>
            <div class="portal-section<?php echo $ssCardsLook ? ' dashboard-recent-tickets' : ''; ?>">
                <div class="section-header">
                    <h2><?php echo $ssHeading($w, 'self-service.dashboard.recent_tickets'); ?></h2>
                    <?php if ($o['show_more']): ?>
                    <a class="section-link dashboard-more" href="tickets.php"><?php echo htmlspecialchars(t('self-service.dashboard.show_more_tickets')); ?></a>
                    <?php endif; ?>
                </div>
                <div id="ticketsContainer" data-limit="<?php echo (int)$o['limit']; ?>">
                    <div class="loading-state"><?php echo htmlspecialchars(t('self-service.dashboard.loading_tickets')); ?></div>
                </div>
            </div>
        <?php };

        // System Status. Not drawn while Service Status is switched off (GH #217).
        $ssWidgets['status'] = function (array $w) use ($ssHeading, $ssCardsLook): void {
            if (!portalModuleOn('service-status')) return; ?>
            <div class="portal-section<?php echo $ssCardsLook ? ' dashboard-system-status' : ''; ?>">
                <div class="section-header">
                    <h2><?php echo $ssHeading($w, 'self-service.dashboard.system_status'); ?></h2>
                </div>
                <div id="statusContainer">
                    <div class="loading-state"><?php echo htmlspecialchars(t('self-service.dashboard.loading_status')); ?></div>
                </div>
                <?php /* Incidents behind an outage (#99). Hidden until there is
                         something to show, which on most installs is always -
                         it needs an administrator to switch it on AND somebody
                         to have written an external update. */ ?>
                <div id="statusIncidents" hidden></div>
                <?php /* Planned maintenance not yet started (3.2.0) - behind the
                         same switch as the incidents above. */ ?>
                <div id="statusPlanned" hidden></div>
            </div>
        <?php };

        /* Popular articles. Deflection: the answer someone came to raise a ticket
           about is often already written down. Links into the existing Knowledge
           reader (help-centre.php?id=) rather than rendering the article here -
           there is exactly one portal article viewer. Hidden with Knowledge off (GH #217). */
        $ssWidgets['articles'] = function (array $w) use ($ssHeading, $ssCardsLook): void {
            if (!portalModuleOn('knowledge')) return; ?>
            <div class="portal-section<?php echo $ssCardsLook ? ' dashboard-popular' : ''; ?>">
                <div class="section-header">
                    <h2><?php echo $ssHeading($w, 'self-service.dashboard.popular_articles'); ?></h2>
                    <a class="section-link" href="help-centre.php"><?php echo htmlspecialchars(t('self-service.dashboard.browse_knowledge')); ?></a>
                </div>
                <div id="articlesContainer">
                    <div class="loading-state"><?php echo htmlspecialchars(t('self-service.dashboard.loading_articles')); ?></div>
                </div>
            </div>
        <?php };

        /* News (wiki News-Design): Featured story (the pinned one, else the newest) and Latest
           news. Only this person's stories - NewsService::forUser() decides, on the server. When
           both blocks are on the page, Latest leaves out the featured story. Not drawn with News
           off, or with nothing for this person to read. */
        $ssNews = null;
        $ssNewsLoad = function () use (&$ssNews, $ss_user_id) {
            if ($ssNews !== null) return $ssNews;
            $ssNews = [];
            if (!portalModuleOn('news')) return $ssNews;
            try {
                require_once __DIR__ . '/../includes/services/news.php';
                $ssNews = NewsService::forUser(connectToDatabase(), (int)$ss_user_id, ['limit' => 9]);
            } catch (Throwable $e) { error_log('portal news: ' . $e->getMessage()); }
            return $ssNews;
        };
        $ssNewsCss = function () { static $done = false; if (!$done) { $done = true; echo '<link rel="stylesheet" href="../assets/css/news-portal.css?v=1">'; } };
        $ssNewsHasFeatured = false;
        foreach ($ssDesign['sections'] as $ssSec) foreach ($ssSec['columns'] as $ssCol) foreach ($ssCol as $ssWw) if (($ssWw['widget'] ?? '') === 'featured') $ssNewsHasFeatured = true;
        $ssWidgets['featured'] = function (array $w) use ($ssNewsLoad, $ssNewsCss): void {
            $list = $ssNewsLoad();
            if (!$list) return;
            $s = $list[0];
            $ssNewsCss();
            // The story's own colours (its headline block's Colour), else the portal's.
            $style = array_filter([NewsService::paletteStyle($s['palette'], $s['topic'])]);
            if ($s['image_id']) $style[] = "background-image: url('news-image.php?id=" . (int)$s['image_id'] . "')"; ?>
            <a class="nwh-featured<?php echo $s['image_id'] ? ' has-image' : ''; ?>" href="news.php?id=<?php echo (int)$s['id']; ?>"<?php echo $style ? ' style="' . htmlspecialchars(implode('; ', $style)) . '"' : ''; ?>>
                <div class="nwh-kicker"><?php echo htmlspecialchars($w['title'] !== '' ? $w['title'] : ($s['topic']['name'] ?? t('news.portal.featured'))); ?>
                    <?php if ($s['confirm_required'] && !$s['is_confirmed']): ?><span class="nwh-flag"><?php echo htmlspecialchars(t('news.portal.confirm_needed')); ?></span><?php endif; ?></div>
                <div class="nwh-title"><?php echo htmlspecialchars($s['title']); ?></div>
                <?php if ($s['summary']): ?><div class="nwh-sum"><?php echo htmlspecialchars($s['summary']); ?></div><?php endif; ?>
            </a>
        <?php };
        $ssWidgets['news'] = function (array $w) use ($ssHeading, $ssNewsLoad, $ssNewsCss, &$ssNewsHasFeatured): void {
            $list = $ssNewsLoad();
            if ($ssNewsHasFeatured) $list = array_slice($list, 1);
            $limit = (int)($w['options']['limit'] ?? 4);
            if ($limit > 0) $list = array_slice($list, 0, $limit);
            if (!$list) return;
            $ssNewsCss(); ?>
            <div class="portal-section nwh-latest">
                <div class="section-header">
                    <h2><?php echo $ssHeading($w, 'self-service.dashboard.latest_news'); ?></h2>
                    <a class="section-link" href="news.php"><?php echo htmlspecialchars(t('self-service.dashboard.all_news')); ?></a>
                </div>
                <div class="nwh-list">
                    <?php foreach ($list as $s): ?>
                    <a class="nwh-item" href="news.php?id=<?php echo (int)$s['id']; ?>">
                        <span class="nwh-thumb" style="<?php echo htmlspecialchars(NewsService::paletteStyle($s['palette'], $s['topic']) . ($s['image_id'] ? "; background-image:url('news-image.php?id=" . (int)$s['image_id'] . "')" : '')); ?>"></span>
                        <span class="nwh-text"><span class="nwh-item-title"><?php echo htmlspecialchars($s['title']); ?></span>
                            <span class="nwh-date"><?php echo htmlspecialchars($s['topic']['name'] ?? ''); ?>
                            <?php if ($s['confirm_required'] && !$s['is_confirmed']): ?><span class="nwh-new"><?php echo htmlspecialchars(t('news.portal.confirm_needed')); ?></span>
                            <?php elseif (!$s['is_read']): ?><span class="nwh-new"><?php echo htmlspecialchars(t('news.portal.unread')); ?></span><?php endif; ?></span></span>
                    </a>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php };

        // Discussion #599: this person's links (System -> Links) as small tiles, the first few, with All
        // links. appLinksForPortalUser() decides who sees which; nothing is drawn for someone with none.
        $ssWidgets['links'] = function (array $w) use ($ssHeading): void {
            require_once __DIR__ . '/../includes/app_links.php';
            // Stage 2: the person's own links first (no icon: their first letter), then the shared ones.
            $lkPage = appLinksPortalPage(connectToDatabase(), (int)($_SESSION['ss_user_id'] ?? 0));
            $mine = array_merge(array_map(fn($l) => $l + ['icon' => null, 'description' => ''], $lkPage['mine']), $lkPage['shared']);
            $limit = (int)($w['options']['limit'] ?? 8);
            if ($limit > 0) $mine = array_slice($mine, 0, $limit);
            if (!$mine) return; ?>
            <div class="portal-section dashboard-links">
                <div class="section-header">
                    <h2><?php echo $ssHeading($w, 'self-service.dashboard.links'); ?></h2>
                    <a class="section-link" href="links.php"><?php echo htmlspecialchars(t('self-service.dashboard.all_links')); ?></a>
                </div>
                <div class="dl-band">
                    <?php foreach ($mine as $l): $g = appLinkGradient($l['colour']); ?>
                    <a class="dl-band-item" href="<?php echo htmlspecialchars($l['url']); ?>" target="_blank" rel="noopener noreferrer"<?php echo $l['description'] !== '' ? ' title="' . htmlspecialchars($l['description']) . '"' : ''; ?>>
                        <span class="dl-band-tile" style="background: linear-gradient(135deg, <?php echo htmlspecialchars($g[0]); ?>, <?php echo htmlspecialchars($g[1]); ?>);">
                            <?php if ($l['icon'] !== null): ?><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><?php echo APP_LINK_ICONS[$l['icon']]; ?></svg>
                            <?php else: echo htmlspecialchars(mb_strtoupper(mb_substr(trim($l['name']), 0, 1))); endif; ?>
                        </span>
                        <span class="dl-band-name"><?php echo htmlspecialchars($l['name']); ?></span>
                    </a>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php };

        // The ticket overview (#619): the resolved ring and the count per open status.
        $ssWidgets['overview'] = function (array $w) use ($ssHeading): void { ?>
            <div class="portal-section dashboard-ticket-overview">
                <div class="section-header">
                    <h2><?php echo $ssHeading($w, 'self-service.dashboard.ticket_overview'); ?></h2>
                </div>
                <div class="ticket-overview-body" id="ticketOverviewBody">
                    <div class="loading-state"><?php echo htmlspecialchars(t('self-service.dashboard.loading_tickets')); ?></div>
                </div>
            </div>
        <?php };

        /* Draw the design. A section is a .pd-section with one .pd-col per column; the
           look decides the proportions (self-service.css "Portal designer layouts"). */
        $ssDrawn = [];
        foreach ($ssDesign['sections'] as $ssSection) {
            $ssWidths = PORTAL_DESIGN_LAYOUTS[$ssSection['layout']] ?? ['full'];
            echo '<div class="pd-section pd-' . htmlspecialchars($ssSection['layout']) . '">';
            foreach ($ssWidths as $ssCi => $ssWidth) {
                echo '<div class="pd-col pd-w-' . $ssWidth . '">';
                foreach ($ssSection['columns'][$ssCi] ?? [] as $ssW) {
                    $ssType = $ssW['widget'] ?? '';
                    if (isset($ssDrawn[$ssType]) || !isset($ssWidgets[$ssType])) continue;   // once each - see the TRAP above
                    $ssDrawn[$ssType] = true;
                    // A fixed height (GH #604): the block in a sized frame, its content
                    // scrolling inside. Automatic draws exactly as before - no frame.
                    $ssHeight = $ssW['options']['height'] ?? 'auto';
                    if ($ssHeight !== 'auto' && in_array($ssHeight, PORTAL_DESIGN_HEIGHTS, true)) {
                        echo '<div class="pd-h pd-h-' . $ssHeight . '">';
                        $ssWidgets[$ssType]($ssW);
                        echo '</div>';
                    } else {
                        $ssWidgets[$ssType]($ssW);
                    }
                }
                echo '</div>';
            }
            echo '</div>';
        }
        ?>
<?php require __DIR__ . "/includes/footer.php";
