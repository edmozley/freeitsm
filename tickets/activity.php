<?php
/**
 * Mailbox Activity Log - Full screen view
 */
session_start();
require_once '../config.php';
require_once '../includes/functions.php';
require_once '../includes/i18n.php';
require_once '../includes/theme.php';
require_once '../includes/timezone.php';
I18n::initFromSession();
Tz::init();

if (!isset($_SESSION['analyst_id'])) {
    header('Location: ../auth/login.php');
    exit;
}
requireModuleAccess('tickets');

$analyst_name = $_SESSION['analyst_name'] ?? 'Analyst';
$current_page = 'settings';
$path_prefix = '../';
$translationNamespaces = ['common', 'tickets'];
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('tickets', t('tickets.activity.page_title'))); ?></title>
    <link rel="stylesheet" href="../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=99">
    <style>
        .activity-container {
            display: flex;
            height: calc(100vh - 48px);
            background: var(--surface-2);
        }

        /* Sidebar */
        .activity-sidebar {
            width: 280px;
            background: var(--surface);
            border-right: 1px solid var(--border);
            display: flex;
            flex-direction: column;
            overflow-y: auto;
        }

        .sidebar-header {
            padding: var(--space-5, 20px);
            border-bottom: 1px solid var(--border-soft);
        }

        .sidebar-header h3 {
            font-size: var(--font-size-lg, 14px);
            font-weight: 600;
            color: var(--text);
            margin: 0 0 var(--space-3, 12px) 0;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .sidebar-header .search-box input {
            width: 100%;
            padding: var(--space-2, 8px) var(--space-3, 12px);
            border: 1px solid var(--border); background: var(--surface); color: var(--text);
            border-radius: var(--radius-sm, 4px);
            font-size: var(--font-size-md, 13px);
            box-sizing: border-box;
        }

        .sidebar-header .search-box input:focus {
            outline: none;
            border-color: var(--accent);
        }

        .mailbox-list {
            flex: 1;
            padding: var(--space-2, 8px) 0;
        }

        .mailbox-item {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 10px var(--space-5, 20px);
            cursor: pointer;
            font-size: var(--font-size-lg, 14px);
            color: var(--text);
            transition: all 0.15s;
        }

        .mailbox-item:hover {
            background: var(--accent-soft);
        }

        .mailbox-item.active {
            background: var(--accent);
            color: white;
        }

        .mailbox-item .mailbox-name {
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            flex: 1;
        }

        .mailbox-item .mailbox-count {
            font-size: var(--font-size-sm, 12px);
            font-weight: 600;
            background: var(--shadow);
            padding: 2px var(--space-2, 8px);
            border-radius: var(--radius-xl, 10px);
            min-width: 24px;
            text-align: center;
            margin-left: var(--space-2, 8px);
        }

        .mailbox-item.active .mailbox-count {
            background: rgba(255,255,255,0.25);
        }

        .sidebar-footer {
            padding: 15px var(--space-5, 20px);
            border-top: 1px solid var(--border-soft);
        }

        .back-link {
            display: flex;
            align-items: center;
            gap: 6px;
            color: var(--accent);
            text-decoration: none;
            font-size: var(--font-size-md, 13px);
        }

        .back-link:hover {
            text-decoration: underline;
        }

        /* Main content */
        .activity-main {
            flex: 1;
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }

        .activity-header {
            padding: var(--space-5, 20px) 30px 0;
            background: var(--surface-2);
        }

        .activity-header h2 {
            margin: 0 0 15px 0;
            font-size: var(--font-size-3xl, 20px);
            color: var(--text);
        }

        .activity-header .search-row {
            display: flex;
            gap: 10px;
            margin-bottom: 15px;
        }

        .activity-header .search-row input {
            flex: 1;
            padding: var(--space-2, 8px) var(--space-3, 12px);
            border: 1px solid var(--border); background: var(--surface); color: var(--text);
            border-radius: var(--radius-sm, 4px);
            font-size: var(--font-size-md, 13px);
        }

        .activity-header .search-row input:focus {
            outline: none;
            border-color: var(--accent);
        }

        .activity-table-wrap {
            flex: 1;
            overflow-y: auto;
            padding: 0 30px;
        }

        .activity-table-wrap table {
            width: 100%;
            border-collapse: collapse;
            font-size: var(--font-size-md, 13px);
        }

        .activity-table-wrap thead th {
            position: sticky;
            top: 0;
            background: var(--surface-2);
            padding: 10px var(--space-3, 12px);
            text-align: left;
            font-weight: 600;
            color: var(--text-muted);
            border-bottom: 2px solid var(--border);
            white-space: nowrap;
        }

        .activity-table-wrap tbody tr {
            cursor: pointer;
            transition: background 0.1s;
        }

        .activity-table-wrap tbody tr:hover {
            background: var(--accent-soft);
        }

        .activity-table-wrap tbody tr.selected {
            background: var(--surface-hover);
        }

        .activity-table-wrap tbody td {
            padding: 10px var(--space-3, 12px);
            border-bottom: 1px solid var(--border-soft);
        }

        .activity-footer {
            padding: var(--space-3, 12px) 30px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            font-size: var(--font-size-md, 13px);
            color: var(--text-muted);
            border-top: 1px solid var(--border);
            background: var(--surface);
        }

        /* Processing log panel */
        .log-panel {
            border-top: 1px solid var(--border);
            background: var(--surface);
            max-height: 280px;
            display: flex;
            flex-direction: column;
        }

        .log-panel-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 10px 30px;
            border-bottom: 1px solid var(--border-soft);
        }

        .log-panel-header strong {
            font-size: var(--font-size-lg, 14px);
        }

        .log-panel-body {
            flex: 1;
            overflow-y: auto;
            padding: var(--space-3, 12px) 30px;
        }

        .log-panel-body pre {
            background: var(--surface-2);
            border: 1px solid var(--border);
            border-radius: var(--radius-sm, 4px);
            padding: var(--space-3, 12px);
            font-size: var(--font-size-sm, 12px);
            margin: 0;
            white-space: pre-wrap;
            word-break: break-word;
        }

        .badge-imported {
            display: inline-block;
            padding: 2px var(--space-2, 8px);
            background: var(--success-bg);
            color: var(--success-text);
            border-radius: var(--radius-xl, 10px);
            font-size: var(--font-size-xs, 11px);
        }

        .badge-rejected {
            display: inline-block;
            padding: 2px var(--space-2, 8px);
            background: var(--danger-bg);
            color: var(--danger-text);
            border-radius: var(--radius-xl, 10px);
            font-size: var(--font-size-xs, 11px);
        }

        .empty-state {
            text-align: center;
            padding: 60px var(--space-5, 20px);
            color: var(--text-faint);
        }

        .empty-state svg {
            width: 48px;
            height: 48px;
            margin-bottom: 15px;
            stroke: var(--text-faint);
        }
    </style>
    <link rel="stylesheet" href="../assets/css/mobile.css?v=216">
</head>
<body data-mobile-page="tickets-activity">
    <?php include 'includes/header.php'; ?>

    <div class="activity-container">
        <!-- Sidebar -->
        <div class="activity-sidebar">
            <div class="sidebar-header">
                <h3><?php echo htmlspecialchars(t('tickets.activity.sidebar_title')); ?></h3>
                <div class="search-box">
                    <input type="text" id="mailboxSearch" placeholder="<?php echo htmlspecialchars(t('tickets.activity.filter_placeholder')); ?>" oninput="filterMailboxList()">
                </div>
            </div>
            <div class="mailbox-list" id="mailboxList"></div>
            <div class="sidebar-footer">
                <a href="settings/" class="back-link">
                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="19" y1="12" x2="5" y2="12"></line><polyline points="12 19 5 12 12 5"></polyline></svg>
                    <?php echo htmlspecialchars(t('tickets.activity.back_to_settings')); ?>
                </a>
            </div>
        </div>

        <!-- Main content -->
        <div class="activity-main">
            <div class="activity-header">
                <h2 id="activityTitle"><?php echo htmlspecialchars(t('tickets.activity.all_activity')); ?></h2>
                <div class="search-row">
                    <input type="text" id="activitySearch" placeholder="<?php echo htmlspecialchars(t('tickets.activity.search_placeholder')); ?>" oninput="debounceSearch()">
                </div>
            </div>

            <div class="activity-table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th><?php echo htmlspecialchars(t('tickets.activity.col_datetime')); ?></th>
                            <th><?php echo htmlspecialchars(t('tickets.activity.col_mailbox')); ?></th>
                            <th><?php echo htmlspecialchars(t('tickets.activity.col_from')); ?></th>
                            <th><?php echo htmlspecialchars(t('tickets.activity.col_subject')); ?></th>
                            <th><?php echo htmlspecialchars(t('tickets.activity.col_action')); ?></th>
                            <th><?php echo htmlspecialchars(t('tickets.activity.col_reason')); ?></th>
                        </tr>
                    </thead>
                    <tbody id="activityBody">
                        <tr><td colspan="6" class="empty-state"><?php echo htmlspecialchars(t('tickets.activity.select_mailbox')); ?></td></tr>
                    </tbody>
                </table>
            </div>

            <div class="activity-footer" id="activityFooter">
                <span id="activityCount"></span>
                <div id="activityPagination"></div>
            </div>

            <div class="log-panel" id="logPanel" style="display: none;">
                <div class="log-panel-header">
                    <strong><?php echo htmlspecialchars(t('tickets.activity.processing_log')); ?></strong>
                    <button class="btn btn-secondary" style="padding: 3px 10px; font-size: var(--font-size-sm, 12px);" onclick="closeLogPanel()"><?php echo htmlspecialchars(t('common.close')); ?></button>
                </div>
                <div class="log-panel-body">
                    <pre id="logContent"></pre>
                </div>
            </div>
        </div>
    </div>

    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <script>
        const API_BASE = '../api/tickets/';
        let mailboxes = [];
        let selectedMailboxId = null;
        let currentPage = 1;
        let searchTimer = null;

        function escapeHtml(text) {
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }

        // Load mailboxes for sidebar
        async function loadMailboxes() {
            try {
                const res = await fetch(API_BASE + 'get_mailboxes.php');
                const data = await res.json();
                if (data.success) {
                    mailboxes = data.mailboxes;
                    renderMailboxList();
                    // Load counts for each mailbox
                    loadMailboxCounts();
                }
            } catch (err) {
                console.error('Failed to load mailboxes:', err);
            }
        }

        async function loadMailboxCounts() {
            for (const mb of mailboxes) {
                try {
                    const res = await fetch(API_BASE + 'get_mailbox_activity.php?mailbox_id=' + mb.id + '&page=1');
                    const data = await res.json();
                    if (data.success) {
                        mb._count = data.total;
                    }
                } catch (err) {
                    mb._count = 0;
                }
            }
            renderMailboxList();
        }

        function renderMailboxList() {
            const container = document.getElementById('mailboxList');
            const filter = document.getElementById('mailboxSearch').value.toLowerCase();

            const filtered = mailboxes.filter(mb =>
                !filter || mb.name.toLowerCase().includes(filter) || mb.target_mailbox.toLowerCase().includes(filter)
            );

            let html = `<div class="mailbox-item ${selectedMailboxId === null ? 'active' : ''}" onclick="selectMailbox(null)">
                <span class="mailbox-name">${escapeHtml(window.t('tickets.activity.all_mailboxes'))}</span>
            </div>`;

            html += filtered.map(mb => {
                const count = mb._count !== undefined ? mb._count : '';
                return `<div class="mailbox-item ${selectedMailboxId === mb.id ? 'active' : ''}" onclick="selectMailbox(${mb.id})">
                    <span class="mailbox-name">${escapeHtml(mb.name)}</span>
                    ${count !== '' ? '<span class="mailbox-count">' + count + '</span>' : ''}
                </div>`;
            }).join('');

            container.innerHTML = html;
        }

        function filterMailboxList() {
            renderMailboxList();
        }

        function selectMailbox(id) {
            selectedMailboxId = id;
            currentPage = 1;
            renderMailboxList();
            closeLogPanel();

            if (id === null) {
                document.getElementById('activityTitle').textContent = window.t('tickets.activity.all_activity');
            } else {
                const mb = mailboxes.find(m => m.id === id);
                document.getElementById('activityTitle').textContent = mb ? mb.name : window.t('tickets.activity.activity_fallback');
            }

            loadActivity();
        }

        function debounceSearch() {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(() => {
                currentPage = 1;
                loadActivity();
            }, 300);
        }

        async function loadActivity() {
            if (selectedMailboxId === null) {
                loadAllActivity();
                return;
            }

            const tbody = document.getElementById('activityBody');
            tbody.innerHTML = '<tr><td colspan="6" style="text-align: center; padding: 30px; color: var(--text-faint);">' + escapeHtml(window.t('tickets.activity.loading')) + '</td></tr>';

            const search = document.getElementById('activitySearch').value;

            try {
                let url = API_BASE + 'get_mailbox_activity.php?mailbox_id=' + selectedMailboxId + '&page=' + currentPage;
                if (search) url += '&search=' + encodeURIComponent(search);

                const res = await fetch(url);
                const data = await res.json();

                if (!data.success) {
                    tbody.innerHTML = '<tr><td colspan="6" style="text-align: center; color: red;">' + escapeHtml(data.error) + '</td></tr>';
                    return;
                }

                if (data.entries.length === 0) {
                    tbody.innerHTML = '<tr><td colspan="6" style="text-align: center; padding: 30px; color: var(--text-faint);">' + escapeHtml(window.t('tickets.activity.no_activity')) + '</td></tr>';
                    document.getElementById('activityCount').textContent = '';
                    document.getElementById('activityPagination').innerHTML = '';
                    return;
                }

                const mbName = (() => {
                    const mb = mailboxes.find(m => m.id === selectedMailboxId);
                    return mb ? mb.name : '';
                })();

                window._logs = data.entries.map(e => e.processing_log || null);

                tbody.innerHTML = data.entries.map((e, idx) => {
                    const dt = fmtDateTime(e.created_datetime);
                    const badge = e.action === 'imported'
                        ? '<span class="badge-imported">' + escapeHtml(window.t('tickets.activity.badge_imported')) + '</span>'
                        : '<span class="badge-rejected">' + escapeHtml(window.t('tickets.activity.badge_rejected')) + '</span>';
                    const fromAddr = (e.from_address || '').trim();
                    const fromNm   = (e.from_name || '').trim();
                    // A portal requester with no mailbox has a name and no address.
                    // Plain + concatenation would render the literal text "null" here,
                    // since this is not passed through escapeHtml first.
                    const from = escapeHtml(
                        fromNm && fromAddr ? fromNm + ' <' + fromAddr + '>' : (fromNm || fromAddr)
                    );
                    return `<tr onclick="showLog(${idx})">
                        <td style="white-space: nowrap;">${dt}</td>
                        <td>${escapeHtml(mbName)}</td>
                        <td>${from}</td>
                        <td>${escapeHtml(e.subject || '')}</td>
                        <td>${badge}</td>
                        <td>${escapeHtml(e.reason || '')}</td>
                    </tr>`;
                }).join('');

                renderPagination(data.total, data.per_page, currentPage);

            } catch (err) {
                tbody.innerHTML = '<tr><td colspan="6" style="text-align: center; color: red;">' + escapeHtml(window.t('tickets.activity.failed_load')) + '</td></tr>';
            }
        }

        async function loadAllActivity() {
            const tbody = document.getElementById('activityBody');
            tbody.innerHTML = '<tr><td colspan="6" style="text-align: center; padding: 30px; color: var(--text-faint);">' + escapeHtml(window.t('tickets.activity.loading')) + '</td></tr>';

            const search = document.getElementById('activitySearch').value;

            try {
                // Fetch from all mailboxes and merge
                const allEntries = [];
                for (const mb of mailboxes) {
                    let url = API_BASE + 'get_mailbox_activity.php?mailbox_id=' + mb.id + '&page=1';
                    if (search) url += '&search=' + encodeURIComponent(search);

                    const res = await fetch(url);
                    const data = await res.json();
                    if (data.success) {
                        data.entries.forEach(e => {
                            e._mailbox_name = mb.name;
                            allEntries.push(e);
                        });
                    }
                }

                // Sort by datetime desc
                allEntries.sort((a, b) => new Date(b.created_datetime) - new Date(a.created_datetime));

                // Limit to 100 most recent
                const entries = allEntries.slice(0, 100);

                if (entries.length === 0) {
                    tbody.innerHTML = '<tr><td colspan="6" style="text-align: center; padding: 30px; color: var(--text-faint);">' + escapeHtml(window.t('tickets.activity.no_activity')) + '</td></tr>';
                    document.getElementById('activityCount').textContent = '';
                    document.getElementById('activityPagination').innerHTML = '';
                    return;
                }

                window._logs = entries.map(e => e.processing_log || null);

                tbody.innerHTML = entries.map((e, idx) => {
                    const dt = fmtDateTime(e.created_datetime);
                    const badge = e.action === 'imported'
                        ? '<span class="badge-imported">' + escapeHtml(window.t('tickets.activity.badge_imported')) + '</span>'
                        : '<span class="badge-rejected">' + escapeHtml(window.t('tickets.activity.badge_rejected')) + '</span>';
                    const fromAddr = (e.from_address || '').trim();
                    const fromNm   = (e.from_name || '').trim();
                    // A portal requester with no mailbox has a name and no address.
                    // Plain + concatenation would render the literal text "null" here,
                    // since this is not passed through escapeHtml first.
                    const from = escapeHtml(
                        fromNm && fromAddr ? fromNm + ' <' + fromAddr + '>' : (fromNm || fromAddr)
                    );
                    return `<tr onclick="showLog(${idx})">
                        <td style="white-space: nowrap;">${dt}</td>
                        <td>${escapeHtml(e._mailbox_name || '')}</td>
                        <td>${from}</td>
                        <td>${escapeHtml(e.subject || '')}</td>
                        <td>${badge}</td>
                        <td>${escapeHtml(e.reason || '')}</td>
                    </tr>`;
                }).join('');

                document.getElementById('activityCount').textContent = window.t('tickets.activity.showing_recent', { count: entries.length });
                document.getElementById('activityPagination').innerHTML = '';

            } catch (err) {
                tbody.innerHTML = '<tr><td colspan="6" style="text-align: center; color: red;">' + escapeHtml(window.t('tickets.activity.failed_load')) + '</td></tr>';
            }
        }

        function renderPagination(total, perPage, page) {
            const totalPages = Math.ceil(total / perPage);
            document.getElementById('activityCount').textContent = window.t('tickets.activity.entries_count', { count: total });

            if (totalPages <= 1) {
                document.getElementById('activityPagination').innerHTML = '';
                return;
            }

            let html = '';
            if (page > 1) {
                html += `<button class="btn btn-secondary" style="padding: var(--space-1, 4px) 10px; font-size: var(--font-size-sm, 12px); margin-right: var(--space-1, 4px);" onclick="goToPage(${page - 1})">${escapeHtml(window.t('tickets.activity.prev'))}</button>`;
            }
            html += `<span style="margin: 0 var(--space-2, 8px);">${escapeHtml(window.t('tickets.activity.page_of', { page: page, total: totalPages }))}</span>`;
            if (page < totalPages) {
                html += `<button class="btn btn-secondary" style="padding: var(--space-1, 4px) 10px; font-size: var(--font-size-sm, 12px); margin-left: var(--space-1, 4px);" onclick="goToPage(${page + 1})">${escapeHtml(window.t('tickets.activity.next'))}</button>`;
            }
            document.getElementById('activityPagination').innerHTML = html;
        }

        function goToPage(page) {
            currentPage = page;
            closeLogPanel();
            loadActivity();
        }

        function showLog(idx) {
            const logJson = window._logs[idx];
            const panel = document.getElementById('logPanel');
            const content = document.getElementById('logContent');

            // Highlight selected row
            document.querySelectorAll('.activity-table-wrap tbody tr').forEach((tr, i) => {
                tr.classList.toggle('selected', i === idx);
            });

            if (!logJson) {
                content.textContent = window.t('tickets.activity.no_log');
            } else {
                try {
                    const parsed = typeof logJson === 'string' ? JSON.parse(logJson) : logJson;
                    content.textContent = JSON.stringify(parsed, null, 2);
                } catch (e) {
                    content.textContent = logJson;
                }
            }
            panel.style.display = '';
        }

        function closeLogPanel() {
            document.getElementById('logPanel').style.display = 'none';
            document.querySelectorAll('.activity-table-wrap tbody tr.selected').forEach(tr => tr.classList.remove('selected'));
        }

        // Check URL params for pre-selected mailbox
        function init() {
            const params = new URLSearchParams(window.location.search);
            const mbId = params.get('mailbox_id');
            if (mbId) {
                selectedMailboxId = parseInt(mbId);
            }

            loadMailboxes().then(() => {
                if (selectedMailboxId !== null) {
                    const mb = mailboxes.find(m => m.id === selectedMailboxId);
                    if (mb) {
                        document.getElementById('activityTitle').textContent = mb.name;
                    }
                    renderMailboxList();
                }
                loadActivity();
            });
        }

        init();
    </script>
    <script src="../assets/js/mobile.js?v=100"></script>
</body>
</html>
