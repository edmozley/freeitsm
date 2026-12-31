<?php
/**
 * Users - View all users and their tickets
 */
session_start();
require_once '../config.php';
require_once '../includes/functions.php';
require_once '../includes/i18n.php';
require_once '../includes/theme.php';
require_once '../includes/timezone.php';
require_once '../includes/users.php';
require_once '../includes/person_editor.php';   // the shared person editor
I18n::initFromSession();
Tz::init();

requireModuleAccess('tickets');

$current_page = 'users';

// Namespaces the inline JS needs for translated strings (count / labels / table headers etc.)
$translationNamespaces = ['common', 'tickets'];
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('tickets', t('tickets.nav.users'))); ?></title>
    <link rel="stylesheet" href="../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../assets/css/help-q.css?v=1">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <script src="../assets/js/cmdb-ref-summary.js?v=1"></script>
    <script src="../assets/js/address-book-add.js?v=1"></script>
    <style>
        .users-container {
            display: flex;
            flex: 1;
            overflow: hidden;
            gap: 1px;
            background-color: var(--border, #e0e0e0);
        }

        .users-list-container {
            width: 400px;
            min-width: 300px;
            background-color: var(--surface, #fff);
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }

        .users-list-header {
            padding: 15px;
            border-bottom: 1px solid var(--border, #e0e0e0);
            background-color: var(--surface-3, #f8f9fa);
        }

        .users-list-header h3 {
            margin: 0 0 10px 0;
            font-size: var(--font-size-xl, 16px);
            color: var(--text, #333);
        }

        .search-box {
            width: 100%;
            padding: 10px var(--space-3, 12px);
            border: 1px solid var(--border, #ddd);
            border-radius: var(--radius-sm, 4px);
            font-size: var(--font-size-lg, 14px);
            box-sizing: border-box;
        }

        .search-box:focus {
            outline: none;
            border-color: var(--accent, #0078d4);
            box-shadow: 0 0 0 2px rgba(0, 120, 212, 0.1);
        }

        .users-list {
            flex: 1;
            overflow-y: auto;
        }

        .user-item {
            padding: var(--space-3, 12px) 15px;
            border-bottom: 1px solid var(--border-soft, #eee);
            cursor: pointer;
            transition: background-color 0.15s;
        }

        .user-item:hover {
            background-color: var(--surface-2, #f5f5f5);
        }

        .user-item.selected {
            background-color: var(--accent-soft, #e8f4fc);
            border-left: 3px solid var(--accent, #0078d4);
        }

        .user-name {
            font-weight: 600;
            color: var(--text, #333);
            margin-bottom: var(--space-1, 4px);
        }

        .user-email {
            font-size: var(--font-size-md, 13px);
            color: var(--text-muted, #666);
            margin-bottom: var(--space-1, 4px);
        }

        .user-meta {
            font-size: var(--font-size-sm, 12px);
            color: var(--text-dim, #888);
            display: flex;
            gap: 15px;
        }

        .user-detail-container {
            flex: 1;
            background-color: var(--surface, #fff);
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }

        .user-detail-header {
            padding: var(--space-5, 20px);
            border-bottom: 1px solid var(--border, #e0e0e0);
            background-color: var(--surface-3, #f8f9fa);
        }

        .user-detail-name {
            font-size: var(--font-size-3xl, 20px);
            font-weight: 600;
            color: var(--text, #333);
            margin: 0 0 5px 0;
        }

        .user-detail-email {
            font-size: var(--font-size-lg, 14px);
            color: var(--text-muted, #666);
        }

        .user-info-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 15px;
            padding: var(--space-5, 20px);
            border-bottom: 1px solid var(--border, #e0e0e0);
        }

        .info-item {
            display: flex;
            flex-direction: column;
        }

        /* The person editor's styles live with it now: includes/person_editor.php. */

        .info-label {
            font-size: var(--font-size-sm, 12px);
            color: var(--text-dim, #888);
            margin-bottom: var(--space-1, 4px);
            text-transform: uppercase;
        }

        .info-value {
            font-size: var(--font-size-lg, 14px);
            color: var(--text, #333);
        }

        /* The Unlink beside "Signs in with" - a link-weight action, not a toolbar button. */
        .btn-link-inline {
            background: none; border: 0; padding: 0; margin-left: 6px;
            font: inherit; font-size: var(--font-size-md, 13px); color: var(--accent, #0078d4);
            cursor: pointer; text-decoration: underline;
        }
        .btn-link-inline:hover { color: var(--accent-hover, #005a9e); }

        .tickets-section {
            flex: 1;
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }

        /* :not(.header) - the module header bar is ALSO .tickets-header; this made it 7px taller on this page only (GH #303). */
        .tickets-header:not(.header) {
            padding: 15px var(--space-5, 20px);
            border-bottom: 1px solid var(--border, #e0e0e0);
            background-color: var(--surface-3, #f8f9fa);
            font-weight: 600;
            color: var(--text, #333);
        }

        .tickets-list {
            flex: 1;
            overflow-y: auto;
        }

        .ticket-row {
            display: grid;
            grid-template-columns: 130px 1fr 150px 80px 130px;
            padding: var(--space-3, 12px) var(--space-5, 20px);
            border-bottom: 1px solid var(--border-soft, #eee);
            cursor: pointer;
            transition: background-color 0.15s;
            align-items: center;
        }

        .ticket-row:hover {
            background-color: var(--surface-2, #f5f5f5);
        }

        .ticket-row-header {
            font-weight: 600;
            background-color: var(--surface-hover, #f0f0f0);
            font-size: var(--font-size-sm, 12px);
            color: var(--text-muted, #666);
            text-transform: uppercase;
        }

        .ticket-row-header:hover {
            background-color: var(--surface-hover, #f0f0f0);
            cursor: default;
        }

        .ticket-number {
            color: var(--accent, #0078d4);
            font-weight: 500;
            white-space: nowrap;
        }

        .ticket-subject {
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
            padding-right: 15px;
        }

        .ticket-status {
            display: inline-block;
            width: 138px;          /* uniform width for every status badge */
            box-sizing: border-box;
            padding: var(--space-1, 4px) var(--space-2, 8px);
            border-radius: var(--radius-sm, 4px);
            font-size: var(--font-size-sm, 12px);
            text-align: center;
            white-space: nowrap;   /* keep "Awaiting Response" on one line */
        }

        .ticket-priority {
            padding-left: 10px;
        }

        .ticket-priority {
            font-size: var(--font-size-md, 13px);
        }

        .ticket-date {
            font-size: var(--font-size-md, 13px);
            color: var(--text-muted, #666);
        }

        .empty-state {
            display: flex;
            align-items: center;
            justify-content: center;
            flex: 1;
            color: var(--text-dim, #888);
            font-size: var(--font-size-lg, 14px);
            padding: 40px;
            text-align: center;
        }

        .loading {
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 40px;
        }

        .spinner {
            width: 30px;
            height: 30px;
            border: 3px solid var(--border, #f3f3f3);
            border-top: 3px solid var(--accent, #0078d4);
            border-radius: 50%;
            animation: spin 1s linear infinite;
        }

        @keyframes spin {
            0% { transform: rotate(0deg); }
            100% { transform: rotate(360deg); }
        }

        .user-count {
            font-size: var(--font-size-sm, 12px);
            color: var(--text-dim, #888);
            margin-top: var(--space-2, 8px);
        }

        /* ⚠️ NO per-modal .modal-content override here any more.
           Both modals on this page use the canonical three-pane layout —
           modal-header + modal-body + modal-footer — which inbox.css already
           styles, including neutralising any page-level padding. This page held
           the ONLY `#xModal .modal-content` override in the codebase; the group
           modal drew attention to it by sitting beside it at the inherited 900px
           and looking like a different product. Set the width inline on the
           element, the way the other 40 pages that use this layout do. */

        /* Form fields follow the palette. */
    input, select, textarea { background: var(--surface, #fff); color: var(--text, #333); }

        /* ---- People / Groups ------------------------------------------------
           The left pane holds two lists now, so its heading becomes a tab strip.
           Same two-pane page either way: pick something on the left, read it on
           the right. */
        .pane-tabs { display: flex; gap: var(--space-1, 4px); }

        .pane-tab {
            background: none;
            border: none;
            border-bottom: 2px solid transparent;
            border-radius: 0;
            padding: 6px 10px;
            font-size: var(--font-size-xl, 16px);
            font-weight: 600;
            color: var(--text-muted, #666);
            cursor: pointer;
        }

        .pane-tab.active {
            color: var(--accent, #0078d4);
            border-bottom-color: var(--accent, #0078d4);
        }

        .group-item {
            padding: var(--space-3, 12px) 15px;
            border-bottom: 1px solid var(--border-soft, #eee);
            cursor: pointer;
            transition: background-color 0.15s;
        }

        .group-item:hover { background-color: var(--surface-2, #f5f5f5); }

        .group-item.selected {
            background-color: var(--accent-soft, #e8f4fc);
            border-left: 3px solid var(--accent, #0078d4);
        }

        .group-name { font-weight: 600; color: var(--text, #333); margin-bottom: var(--space-1, 4px); }
        .group-desc { font-size: var(--font-size-md, 13px); color: var(--text-muted, #666); margin-bottom: var(--space-1, 4px); }
        .group-meta { font-size: var(--font-size-sm, 12px); color: var(--text-dim, #888); display: flex; gap: 15px; }

        .member-row {
            display: grid;
            grid-template-columns: 1fr 130px 160px 90px;
            gap: 10px;
            align-items: center;
            padding: var(--space-3, 12px) var(--space-5, 20px);
            border-bottom: 1px solid var(--border-soft, #eee);
        }

        .member-row-header {
            font-weight: 600;
            background-color: var(--surface-hover, #f0f0f0);
            font-size: var(--font-size-sm, 12px);
            color: var(--text-muted, #666);
            text-transform: uppercase;
        }

        .member-name { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .member-secondary { font-size: var(--font-size-sm, 12px); color: var(--text-dim, #888); }

        .member-kind {
            display: inline-block;
            padding: 3px var(--space-2, 8px);
            border-radius: var(--radius-sm, 4px);
            font-size: var(--font-size-sm, 12px);
            background-color: var(--surface-3, #f8f9fa);
            border: 1px solid var(--border, #e0e0e0);
            color: var(--text-muted, #666);
        }

        /* An expired membership is still a ROW — the clock is applied when access
           is checked, not when it lapses — so it stays on screen and says so.
           --danger-text, not --danger: the latter does not exist in theme.css. */
        .member-expired { color: var(--danger-text, #c0392b); }
        /* #659 follow-up: directory groups inside a People group, and the members they bring. */
        .member-from-dir { color: var(--text-dim, #888); }   /* the same look as "No end date" beside it */
        .dir-groups { display: flex; flex-wrap: wrap; gap: var(--space-2, 8px); padding: var(--space-3, 12px) var(--space-4, 16px) 0; }
        .dir-pill {
            display: inline-flex;
            align-items: center;
            gap: var(--space-2, 8px);
            padding: var(--space-1, 4px) var(--space-3, 12px);
            border-radius: var(--radius-pill, 999px);
            border: thin solid var(--border, #e0e0e0);
            background-color: var(--surface-3, #f8f9fa);
            font-size: var(--font-size-md, 13px);
        }
        .dir-pill.is-gone { color: var(--text-muted, #666); text-decoration: line-through; }
        .dir-pill-meta { color: var(--text-muted, #666); font-size: var(--font-size-sm, 12px); }
        .dir-pill-x { border: 0; background: none; color: var(--text-muted, #666); cursor: pointer; font-size: var(--font-size-lg, 14px); line-height: 1; padding: 0; }
        .dir-pill-x:hover { color: var(--danger-text, #c0392b); }
        .dir-none { color: var(--text-muted, #666); font-size: var(--font-size-md, 13px); }
        .dir-section { flex: 0 0 auto; overflow: visible; position: relative; z-index: 5; }   /* .tickets-section grows and clips - only the members list should; the search results must show */
        .member-add-search.dir-add { flex: 0 0 auto; margin: var(--space-3, 12px) var(--space-4, 16px) 0; max-width: 420px; }   /* margin, not padding: the results list sits under the box itself */   /* (.member-add-search alone grows - flex: 1) */
        .dir-help { padding: var(--space-2, 8px) var(--space-4, 16px) var(--space-3, 12px); color: var(--text-muted, #666); font-size: var(--font-size-sm, 12px); }

        .member-add {
            display: flex;
            gap: 10px;
            align-items: flex-start;
            flex-wrap: wrap;
            padding: 15px var(--space-5, 20px);
            border-bottom: 1px solid var(--border, #e0e0e0);
            background-color: var(--surface-3, #f8f9fa);
        }

        .member-add-search { position: relative; flex: 1; min-width: 220px; }

        .member-results {
            position: absolute;
            top: 100%;
            left: 0;
            right: 0;
            z-index: 20;
            display: none;
            max-height: 260px;
            overflow-y: auto;
            background-color: var(--surface, #fff);
            border: 1px solid var(--border, #e0e0e0);
            border-top: none;
            box-shadow: var(--shadow, 0 2px 8px rgba(0,0,0,0.12));
        }

        .member-results.open { display: block; }

        .member-result {
            padding: 10px var(--space-3, 12px);
            cursor: pointer;
            border-bottom: 1px solid var(--border-soft, #eee);
        }

        .member-result:hover { background-color: var(--surface-2, #f5f5f5); }
        .member-result-name { font-weight: 500; color: var(--text, #333); }
        .member-result-meta { font-size: var(--font-size-sm, 12px); color: var(--text-dim, #888); }

        .member-add-until { display: flex; flex-direction: column; gap: var(--space-1, 4px); }
        .member-add-until label { font-size: var(--font-size-sm, 12px); color: var(--text-muted, #666); }

        /* Members this analyst's company filter removed. Said out loud rather
           than silently dropped — an access list you cannot see all of is worth
           knowing about. */
        .hidden-note {
            padding: 10px var(--space-5, 20px);
            font-size: var(--font-size-md, 13px);
            color: var(--text-muted, #666);
            background-color: var(--surface-3, #f8f9fa);
            border-bottom: 1px solid var(--border, #e0e0e0);
        }
    </style>
    <link rel="stylesheet" href="../assets/css/mobile.css?v=222">
</head>
<body data-mobile-page="tickets-users">
    <?php include 'includes/header.php'; ?>

    <div class="main-container users-container">
        <!-- Users List -->
        <div class="users-list-container">
            <div class="users-list-header">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px;">
                    <div class="pane-tabs" role="tablist">
                        <button type="button" class="pane-tab active" id="tabPeople" role="tab" aria-selected="true"
                                onclick="setPaneTab('people')"><?php echo htmlspecialchars(t('tickets.users.tabs.people')); ?></button>
                        <button type="button" class="pane-tab" id="tabGroups" role="tab" aria-selected="false"
                                onclick="setPaneTab('groups')"><?php echo htmlspecialchars(t('tickets.users.tabs.groups')); ?></button>
                    </div>
                    <?php /* One Add button for both lists — it adds whatever the active tab is showing.
                             Group management is administrator-only (see api/tickets/user_groups.php), so
                             on the Groups tab it is hidden for everyone else rather than offered and refused. */ ?>
                    <button class="add-btn" id="paneAddBtn" onclick="paneAdd()"><?php echo htmlspecialchars(t('common.add')); ?></button>
                </div>
                <input type="text" class="search-box" id="userSearch" placeholder="<?php echo htmlspecialchars(t('tickets.users.search_placeholder')); ?>" oninput="searchUsers()">
                <?php /* Where people's details come from. Hidden until at least one
                         person is linked to a directory or address book - on an
                         install with none, every option would show everybody. */ ?>
                <select class="search-box" id="userSource" style="margin-top:var(--space-2, 8px);" hidden
                        onchange="loadUsers(document.getElementById('userSearch').value)">
                    <option value=""><?php echo htmlspecialchars(t('tickets.users.source_all')); ?></option>
                </select>
                <div class="user-count" id="userCount"></div>
            </div>
            <div class="users-list" id="usersList">
                <div class="loading">
                    <div class="spinner"></div>
                </div>
            </div>
        </div>

        <!-- User Detail -->
        <div class="user-detail-container" id="userDetail">
            <div class="empty-state">
                <?php echo htmlspecialchars(t('tickets.users.select_user')); ?>
            </div>
        </div>
    </div>

    <?php /* The person editor - shared with Assets -> Users (discussion #62). */ ?>
    <?php personEditorRender(); ?>

    <!-- Group Modal -->
    <div class="modal" id="groupModal">
        <div class="modal-content" style="max-width: 560px;">
            <div class="modal-header" id="groupModalTitle"><?php echo htmlspecialchars(t('tickets.users.groups.modal.add_title')); ?></div>
            <form id="groupForm" autocomplete="off">
                <div class="modal-body">
                <input type="hidden" id="groupId">

                <div class="form-group">
                    <label for="groupNameField"><?php echo htmlspecialchars(t('tickets.users.groups.modal.name')); ?></label>
                    <input type="text" id="groupNameField" autocomplete="off" placeholder="<?php echo htmlspecialchars(t('tickets.users.groups.modal.name_placeholder')); ?>" maxlength="100" required>
                </div>

                <div class="form-group">
                    <label for="groupDescField"><?php echo htmlspecialchars(t('tickets.users.groups.modal.description')); ?></label>
                    <input type="text" id="groupDescField" autocomplete="off" placeholder="<?php echo htmlspecialchars(t('tickets.users.groups.modal.description_placeholder')); ?>" maxlength="500">
                    <small style="color: var(--text-muted, #666); display: block; margin-top: var(--space-1, 4px);"><?php echo htmlspecialchars(t('tickets.users.groups.modal.description_help')); ?></small>
                </div>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" onclick="closeGroupModal()"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
                    <button type="submit" class="btn btn-primary"><?php echo htmlspecialchars(t('common.save')); ?></button>
                </div>
            </form>
        </div>
    </div>

    <script>
        const API_BASE = '../api/tickets/';
        // Everything about this person, from every module (#153) - for analysts who can open People.
        const PERSON_PAGE = <?php echo json_encode(analystCanAccessModule(connectToDatabase(), (int)$_SESSION['analyst_id'], 'people') ? BASE_URL . 'people/person.php?id=' : null); ?>;
        let users = [];
        let selectedUserId = null;
        let searchTimeout = null;

        // ---- People / Groups -------------------------------------------------
        // Which list the left pane is showing. The right pane follows it: a
        // person shows their tickets, a group shows its members.
        let paneTab = 'people';
        let groups = [];
        let selectedGroupId = null;
        // Whether this analyst may CHANGE groups. Answered by the server on every
        // load rather than guessed from the session — the page only uses it to
        // decide what to draw, and every write is re-checked server-side.
        let canManageGroups = false;
        let memberSearchTimeout = null;

        // Companies, for the modal's picker. Loaded once; stays empty (and the
        // picker stays hidden) on a single-company install.
        let userCompanies = [];


        // Initialize on page load
        document.addEventListener('DOMContentLoaded', function() {
            // Deep link: ?user_id=N opens that person - the same spelling Assets ->
            // Users uses, so Manager access can send you back to who you were on.
            const deepLink = parseInt(new URLSearchParams(window.location.search).get('user_id') || '', 10);
            // GH #397: ?email= - from an address in a ticket's header. Searches for it and
            // opens the person if exactly that address is found; otherwise the search
            // stays filled in, so you can see there is nobody with it.
            const deepEmail = (new URLSearchParams(window.location.search).get('email') || '').trim();
            if (deepEmail && !(deepLink > 0)) {
                const box = document.getElementById('userSearch');
                if (box) box.value = deepEmail;
                loadUsers(deepEmail).then(() => {
                    const hit = users.find(u => String(u.email || '').toLowerCase() === deepEmail.toLowerCase());
                    if (hit) selectUser(hit.id);
                });
            } else {
                loadUsers().then(() => { if (deepLink > 0) selectUser(deepLink); });
            }
            // GH #397: ?new=1 (People -> New) opens the Add dialog, once the company
            // picker it needs has loaded.
            const wantNew = new URLSearchParams(window.location.search).get('new') === '1';
            loadUserCompanies().then(() => { if (wantNew) openUserModal(); });
            // Loaded up front rather than when the tab is first opened: the answer
            // carries `can_manage`, which decides whether the Add button is drawn
            // at all, and a button that appears a moment later reads as a glitch.
            loadGroups();
        });

        // Only the companies THIS analyst can reach — the picker must never offer
        // to file someone somewhere they can't see. (save_user.php re-checks; the
        // dropdown is a convenience, not the guard.)
        async function loadUserCompanies() {
            try {
                const r = await fetch('../api/system/get_tenants.php?accessible=1');
                const d = await r.json();
                userCompanies = d.success ? d.companies : [];
            } catch (e) {
                userCompanies = [];
            }
        }


        /** "Baikal (address book)" - a source by name and by what kind it is. */
        function userSourceLabel(name, protocol) {
            return t('tickets.users.info.source_named', {
                name: name,
                kind: t('tickets.users.info.kind_' + (protocol || 'ldap'))
            });
        }

        /**
         * The Source filter's options, kept in step with what exists. The
         * current choice survives a refresh; a source that has gone (its last
         * person unlinked) falls back to everyone rather than a blank select.
         */
        function paintUserSources(sources) {
            const sel = document.getElementById('userSource');
            const keep = sel.value;
            sel.innerHTML = '';
            const add = (value, label) => {
                const o = document.createElement('option');
                o.value = value; o.textContent = label;
                sel.appendChild(o);
            };
            add('', t('tickets.users.source_all'));
            if (sources.length) {
                add('local', t('tickets.users.source_local'));
                sources.forEach(s => add(String(s.id), t('tickets.users.source_option', {
                    name: s.name, kind: t('tickets.users.info.kind_' + s.protocol), n: s.people
                })));
            }
            sel.value = Array.from(sel.options).some(o => o.value === keep) ? keep : '';
            sel.hidden = paneTab === 'groups' || (!sources.length && sel.value === '');
        }

        // Load users from API
        async function loadUsers(search = '') {
            try {
                const source = document.getElementById('userSource').value;
                const url = API_BASE + 'get_users.php?include_sources=1'
                          + (search ? '&search=' + encodeURIComponent(search) : '')
                          + (source ? '&source=' + encodeURIComponent(source) : '');
                const response = await fetch(url);
                const data = await response.json();

                if (data.success) {
                    users = data.users;
                    paintUserSources(data.sources || []);
                    renderUsersList();
                } else {
                    console.error('Error loading users:', data.error);
                }
            } catch (error) {
                console.error('Error loading users:', error);
            }
        }

        // Render users list
        function renderUsersList() {
            const container = document.getElementById('usersList');
            const countEl = document.getElementById('userCount');

            if (users.length === 0) {
                container.innerHTML = `<div class="empty-state">${escapeHtml(t('tickets.users.no_users'))}</div>`;
                countEl.textContent = t('tickets.users.count', { count: 0 });
                return;
            }

            countEl.textContent = t('tickets.users.count', { count: users.length });
            const unknownName = t('tickets.users.unknown_name');

            container.innerHTML = users.map(user => `
                <div class="user-item ${selectedUserId == user.id ? 'selected' : ''}" onclick="selectUser(${user.id})">
                    <div class="user-name">${escapeHtml(user.display_name || unknownName)}</div>
                    <div class="user-email">${escapeHtml(user.email || user.username || '')}</div>
                    <div class="user-meta">
                        <span>${escapeHtml(t('tickets.users.ticket_count', { count: user.ticket_count }))}</span>
                    </div>
                </div>
            `).join('');
        }

        // Search whichever list is showing. People are searched on the server
        // (there can be thousands); groups are filtered here, because an install
        // has a handful and a round trip per keystroke would be silly.
        function searchUsers() {
            if (paneTab === 'groups') {
                renderGroupsList();
                return;
            }
            clearTimeout(searchTimeout);
            searchTimeout = setTimeout(() => {
                const search = document.getElementById('userSearch').value;
                loadUsers(search);
            }, 300);
        }

        // Select a user and show their details
        // The person fields, for the detail pane.
        //
        // Empty ones are LEFT OUT rather than shown as "-": most installs fill in
        // two or three of the seven, and five rows of "-" bury the ones that were
        // actually answered. Directory sync's own preview screen makes the same
        // choice for the same reason.
        function renderUserPersonInfo(user) {
            const rows = [];
            // dialHref: the Call link get_users.php built for a phone field ('' = none).
            const add = (labelKey, value, dialHref) => {
                if (value === null || value === undefined || value === '') return;
                const call = dialHref
                    ? ` <a class="phone-dial" style="margin-left:6px;font-size:var(--font-size-sm, 12px);font-weight:600;white-space:nowrap" href="${escapeHtml(dialHref)}"`
                      + (/^https:/i.test(dialHref) ? ' target="_blank" rel="noopener"' : '')
                      + ` title="${escapeHtml(t('common.phone_dial.call_title', { number: String(value) }))}">${escapeHtml(t('common.phone_dial.call'))}</a>`
                    : '';
                rows.push(`
                    <div class="info-item">
                        <span class="info-label">${escapeHtml(t(labelKey))}</span>
                        <span class="info-value">${escapeHtml(String(value))}${call}</span>
                    </div>`);
            };

            // Shown only when it differs from the display name, which is the
            // only case where it tells an analyst anything. The point of
            // recording a preferred name is that somebody about to write to
            // this person knows to open with "Hi Edwardo" — and until now it
            // was collected in the portal and displayed to an analyst NOWHERE,
            // so the one job it has was the one thing it could not do.
            if (user.preferred_name && user.preferred_name !== user.display_name) {
                add('tickets.users.info.preferred_name', user.preferred_name);
            }
            add('tickets.users.info.job_title',   user.job_title);
            add('tickets.users.info.department',  user.department);
            add('tickets.users.info.office',      user.office);
            add('tickets.users.info.phone',       user.phone, user.phone_dial);
            add('tickets.users.info.mobile',      user.mobile, user.mobile_dial);
            add('tickets.users.info.employee_id', user.employee_id);

            // Resolved from the list this page already holds, which is tenant
            // scoped — deliberately not joined server-side, because manager_id is
            // not scoped and the join would hand over a name from another company.
            // A manager outside this analyst's reach simply does not show.
            if (user.manager_id) {
                const mgr = users.find(u => String(u.id) === String(user.manager_id));
                if (mgr) add('tickets.users.info.manager', mgr.display_name || mgr.email || mgr.username);
            }

            // Says WHO owns these values, so an analyst who finds the fields
            // greyed out in the editor already knows why before opening it.
            // By NAME: with two address books, "a directory" could not tell
            // them apart. A person linked but not imported (they only sign in
            // through it) says so differently.
            if (user.source_name && Number(user.is_managed) !== 1) {
                // Linked by signing in, not imported: an analyst can undo that.
                // An imported person has no Unlink - the next sync would re-link
                // them (unlink_user_signin.php refuses it too).
                rows.push(`
                    <div class="info-item">
                        <span class="info-label">${escapeHtml(t('tickets.users.info.signs_in_with'))}</span>
                        <span class="info-value">${escapeHtml(userSourceLabel(user.source_name, user.managed_protocol))}
                            <button type="button" class="btn-link-inline" onclick="unlinkUserSignin(${Number(user.id)})">${escapeHtml(t('tickets.users.info.unlink'))}</button></span>
                    </div>`);
            } else if (user.source_name) {
                add('tickets.users.info.source', userSourceLabel(user.source_name, user.managed_protocol));
            } else if (Number(user.is_managed) === 1) {
                rows.push(`
                    <div class="info-item">
                        <span class="info-label">${escapeHtml(t('tickets.users.info.source'))}</span>
                        <span class="info-value">${escapeHtml(t('tickets.users.info.source_directory'))}</span>
                    </div>`);
            }

            return rows.join('');
        }

        async function selectUser(userId) {
            selectedUserId = userId;
            renderUsersList();

            const user = users.find(u => u.id == userId);
            if (!user) return;

            const unknownName = t('tickets.users.unknown_name');
            const detailContainer = document.getElementById('userDetail');
            detailContainer.innerHTML = `
                <div class="user-detail-header">
                    <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: var(--space-4, 16px);">
                        <div>
                            <h2 class="user-detail-name">${escapeHtml(user.display_name || unknownName)}</h2>
                            <div class="user-detail-email">${escapeHtml(user.email || user.username || '')}</div>
                        </div>
                        <div style="display: flex; gap: var(--space-2, 8px); flex-shrink: 0; flex-wrap: wrap; justify-content: flex-end;">
                            <span id="addToBookHost" data-user-id="${user.id}" style="display:contents;"></span>
                            ${PERSON_PAGE ? `<a class="btn btn-secondary" href="${PERSON_PAGE}${user.id}">${escapeHtml(t('common.modules.people.name'))}</a>` : ''}
                            <button class="btn btn-secondary" onclick="openUserModal(${user.id})">${escapeHtml(t('common.edit'))}</button>
                            <a class="btn btn-secondary" href="manager-access.php?user_id=${user.id}">${escapeHtml(t('tickets.manager_access.button'))}</a>
                            ${Number(user.is_managed) === 1 && user.source_id
                                /* A directory that still exists owns this person: delete_user.php refuses, because its next import would create them again. */
                                ? `<button class="btn btn-secondary" disabled title="${escapeHtml(t('tickets.users.info.delete_managed'))}">${escapeHtml(t('common.delete'))}</button>`
                                : `<button class="btn btn-secondary" onclick="deleteUser(${user.id})">${escapeHtml(t('common.delete'))}</button>`}
                        </div>
                    </div>
                </div>
                <div class="user-info-grid">
                    <div class="info-item">
                        <span class="info-label">${escapeHtml(t('tickets.users.info.email'))}</span>
                        <span class="info-value">${escapeHtml(user.email || '-')}</span>
                    </div>
                    ${user.username ? `<div class="info-item">
                        <span class="info-label">${escapeHtml(t('tickets.users.info.username'))}</span>
                        <span class="info-value">${escapeHtml(user.username)}</span>
                    </div>` : ''}
                    <div class="info-item">
                        <span class="info-label">${escapeHtml(t('tickets.users.info.first_seen'))}</span>
                        <span class="info-value">${formatDate(user.created_at)}</span>
                    </div>
                    <div class="info-item">
                        <span class="info-label">${escapeHtml(t('tickets.users.info.total_tickets'))}</span>
                        <span class="info-value">${user.ticket_count}</span>
                    </div>
                    ${userCompanies.length < 2 ? '' : `
                    <div class="info-item">
                        <span class="info-label">${escapeHtml(t('tickets.users.info.company'))}</span>
                        <span class="info-value">${escapeHtml(user.tenant_name || t('tickets.users.info.company_none'))}</span>
                    </div>`}
                    ${renderUserPersonInfo(user)}
                </div>
                <div class="tickets-section">
                    <div class="tickets-header">${escapeHtml(t('tickets.users.tickets_section', { count: user.ticket_count }))}</div>
                    <div class="tickets-list" id="ticketsList">
                        <div class="loading"><div class="spinner"></div></div>
                    </div>
                </div>
            `;

            // Load user's tickets
            loadUserTickets(userId);

            // "Add to address book" - only asked for somebody linked to nothing;
            // the server decides whether anything is offered.
            if (!user.source_name && window.AddressBookAdd) {
                AddressBookAdd.mount(document.getElementById('addToBookHost'), user.id,
                    user.display_name || user.email || '', API_BASE, async () => {
                        await loadUsers(document.getElementById('userSearch').value);
                        selectUser(user.id);
                    });
            }
        }

        // Load tickets for selected user
        async function loadUserTickets(userId) {
            try {
                const response = await fetch(`${API_BASE}get_user_tickets.php?user_id=${userId}`);
                const data = await response.json();

                const container = document.getElementById('ticketsList');

                if (data.success) {
                    if (data.tickets.length === 0) {
                        container.innerHTML = `<div class="empty-state">${escapeHtml(t('tickets.users.no_tickets'))}</div>`;
                        return;
                    }

                    const statusFallback = t('tickets.users.status_new_fallback');
                    container.innerHTML = `
                        <div class="ticket-row ticket-row-header">
                            <span>${escapeHtml(t('tickets.users.table.ticket_number'))}</span>
                            <span>${escapeHtml(t('tickets.users.table.subject'))}</span>
                            <span>${escapeHtml(t('tickets.users.table.status'))}</span>
                            <span>${escapeHtml(t('tickets.users.table.priority'))}</span>
                            <span>${escapeHtml(t('tickets.users.table.created'))}</span>
                        </div>
                        ${data.tickets.map(ticket => {
                            const c = ticket.status_colour || '#0078d4';
                            const statusStyle = `background-color: ${c}1f; color: ${c}; border: 1px solid ${c}33;`;
                            return `
                            <div class="ticket-row" onclick="viewTicket(${ticket.id})">
                                <span class="ticket-number">${escapeHtml(ticket.ticket_number)}</span>
                                <span class="ticket-subject">${escapeHtml(ticket.subject)}</span>
                                <span class="ticket-status" style="${statusStyle}">${escapeHtml(ticket.status || statusFallback)}</span>
                                <span class="ticket-priority">${escapeHtml(ticket.priority || '-')}</span>
                                <span class="ticket-date">${formatDate(ticket.created_datetime)}</span>
                            </div>
                        `;}).join('')}
                    `;
                } else {
                    container.innerHTML = `<div class="empty-state">${escapeHtml(t('tickets.users.error_loading_tickets'))}</div>`;
                }
            } catch (error) {
                console.error('Error loading tickets:', error);
                document.getElementById('ticketsList').innerHTML = `<div class="empty-state">${escapeHtml(t('tickets.users.error_loading_tickets'))}</div>`;
            }
        }

        // View ticket in inbox
        function viewTicket(ticketId) {
            // Navigate to inbox with ticket selected
            window.location.href = `index.php?ticket_id=${ticketId}`;
        }

        // Escape HTML for safe display
        function escapeHtml(text) {
            if (!text) return '';
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }

        // Format date for display. Locale sourced from <html lang> so the date
        // matches the user's chosen interface language.
        const PAGE_LOCALE = document.documentElement.lang || 'en-GB';
        function formatDate(dateString) {
            if (!dateString) return '-';
            const date = new Date(dateString);
            return fmtDate(date);
        }

        // Create/edit a person: the ONE shared editor (includes/person_editor.php),
        // also opened from Assets -> Users. This page only says what to do after a
        // save - refresh its list and reselect the person.
        function openUserModal(userId) {
            PersonEditor.open(userId || null, {
                onSaved: async function (savedId) {
                    await loadUsers(document.getElementById('userSearch').value);
                    if (savedId) selectUser(savedId);
                }
            });
        }

        async function unlinkUserSignin(userId) {
            const user = users.find(u => u.id == userId);
            if (!user) return;
            const label = user.display_name || user.email || `#${userId}`;
            if (!(await showConfirm({
                title: t('tickets.users.unlink.title'),
                message: t('tickets.users.unlink.confirm', { name: label, provider: user.source_name }),
                okLabel: t('tickets.users.info.unlink'),
                okClass: 'primary'
            }))) return;

            try {
                const response = await fetch(`${API_BASE}unlink_user_signin.php`, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ id: userId })
                });
                const data = await response.json();
                if (!data.success) {
                    showToast(data.error || t('tickets.users.unlink.failed'), 'error');
                    return;
                }
                showToast(t('tickets.users.unlink.done', { name: label }), 'success');
                await loadUsers(document.getElementById('userSearch').value);
                selectUser(userId);
            } catch (err) {
                showToast(t('tickets.users.unlink.failed'), 'error');
            }
        }

        async function deleteUser(userId) {
            const user = users.find(u => u.id == userId);
            const label = user?.display_name || user?.email || `#${userId}`;
            // GH #312: say first which CMDB items point at this person.
            const cmdbNote = window.cmdbRefSummary ? await window.cmdbRefSummary('person', userId) : '';
            if (!(await showConfirm({ title: 'Confirm', message: t('tickets.users.modal.confirm_delete', { name: label }), detailHtml: cmdbNote, okLabel: 'OK', okClass: 'primary' }))) return;

            try {
                const response = await fetch(`${API_BASE}delete_user.php`, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ id: userId })
                });
                const data = await response.json();
                if (!data.success) {
                    showToast(data.error || 'Delete failed', 'error');
                    return;
                }
                selectedUserId = null;
                document.getElementById('userDetail').innerHTML = `<div class="empty-state">${escapeHtml(t('tickets.users.select_user'))}</div>`;
                await loadUsers(document.getElementById('userSearch').value);
            } catch (err) {
                showToast('Delete failed: ' + err.message, 'error');
            }
        }

        // =====================================================================
        // GROUPS
        //
        // A group is a named bag of analysts and portal users. Knowledge already
        // grants folder access to one; this is where they get made. See the
        // header of api/tickets/user_groups.php for why writes are admin-only.
        // =====================================================================

        const GROUPS_API = API_BASE + 'user_groups.php';

        function setPaneTab(tab) {
            paneTab = tab;
            document.getElementById('tabPeople').classList.toggle('active', tab === 'people');
            document.getElementById('tabGroups').classList.toggle('active', tab === 'groups');
            document.getElementById('tabPeople').setAttribute('aria-selected', tab === 'people');
            document.getElementById('tabGroups').setAttribute('aria-selected', tab === 'groups');

            const search = document.getElementById('userSearch');
            search.value = '';
            search.placeholder = tab === 'groups'
                ? t('tickets.users.groups.search_placeholder')
                : t('tickets.users.search_placeholder');

            // Hidden rather than disabled on the Groups tab for a non-admin: a
            // greyed button invites a click and then explains a refusal, which is
            // a worse answer than not offering it.
            const addBtn = document.getElementById('paneAddBtn');
            addBtn.style.display = (tab === 'groups' && !canManageGroups) ? 'none' : '';
            // People only; loadUsers() shows it again when there is anything to filter.
            if (tab === 'groups') document.getElementById('userSource').hidden = true;

            const detail = document.getElementById('userDetail');
            if (tab === 'groups') {
                selectedUserId = null;
                renderGroupsList();
                detail.innerHTML = `<div class="empty-state">${escapeHtml(t('tickets.users.groups.select_group'))}</div>`;
            } else {
                selectedGroupId = null;
                loadUsers();
                detail.innerHTML = `<div class="empty-state">${escapeHtml(t('tickets.users.select_user'))}</div>`;
            }
        }

        // The Add button belongs to whichever list is showing.
        function paneAdd() {
            if (paneTab === 'groups') openGroupModal();
            else openUserModal();
        }

        async function loadGroups() {
            try {
                const r = await fetch(`${GROUPS_API}?action=list`);
                const d = await r.json();
                if (!d.success) { console.error('Error loading groups:', d.error); return; }
                groups = d.groups || [];
                canManageGroups = !!d.can_manage;
                if (paneTab === 'groups') renderGroupsList();
            } catch (e) {
                console.error('Error loading groups:', e);
            }
        }

        function renderGroupsList() {
            const container = document.getElementById('usersList');
            const countEl = document.getElementById('userCount');
            const term = document.getElementById('userSearch').value.trim().toLowerCase();

            const shown = term
                ? groups.filter(g => (g.name || '').toLowerCase().includes(term)
                                  || (g.description || '').toLowerCase().includes(term))
                : groups;

            countEl.textContent = t('tickets.users.groups.count', { count: shown.length });

            if (shown.length === 0) {
                container.innerHTML = `<div class="empty-state">${escapeHtml(t('tickets.users.groups.none'))}</div>`;
                return;
            }

            container.innerHTML = shown.map(g => `
                <div class="group-item ${selectedGroupId == g.id ? 'selected' : ''}" onclick="selectGroup(${g.id})">
                    <div class="group-name">${escapeHtml(g.name)}</div>
                    ${g.description ? `<div class="group-desc">${escapeHtml(g.description)}</div>` : ''}
                    <div class="group-meta">
                        <span>${escapeHtml(t('tickets.users.groups.member_count', { count: g.member_count }))}</span>
                        ${g.expired_count ? `<span class="member-expired">${escapeHtml(t('tickets.users.groups.expired_count', { count: g.expired_count }))}</span>` : ''}
                    </div>
                </div>
            `).join('');
        }

        async function selectGroup(groupId) {
            selectedGroupId = groupId;
            renderGroupsList();

            const detail = document.getElementById('userDetail');
            detail.innerHTML = '<div class="loading"><div class="spinner"></div></div>';

            try {
                const r = await fetch(`${GROUPS_API}?action=get&id=${encodeURIComponent(groupId)}`);
                const d = await r.json();
                if (!d.success) {
                    detail.innerHTML = `<div class="empty-state">${escapeHtml(d.error || t('tickets.users.groups.load_failed'))}</div>`;
                    return;
                }
                renderGroupDetail(d);
            } catch (e) {
                detail.innerHTML = `<div class="empty-state">${escapeHtml(t('tickets.users.groups.load_failed'))}</div>`;
            }
        }

        function renderGroupDetail(data) {
            const g = data.group;
            const members = data.members || [];
            const canManage = !!data.can_manage;
            const dirs = data.directory_groups || [];   // #659 follow-up
            window.__groupDetail = data;                // the directory-group search leaves out those already in

            const kindLabels = {
                analyst: t('tickets.users.groups.kind_analyst'),
                user:    t('tickets.users.groups.kind_user')
            };

            const rows = members.map(m => {
                // An expired row is shown, struck through in words rather than
                // removed: the membership still exists, it has simply stopped
                // counting. Deleting it on expiry would erase the record of who
                // was given access and when.
                // ⚠️ fmtNaiveDate on `expires_on`, NOT formatDate on `expires_at`.
                // The server has already converted the instant back to the day it
                // was picked on; running that through a zone conversion again is
                // what made "until the 30th" read as "until the 1st". Measured —
                // the two disagreed by a day for eight months of the year.
                // #659 follow-up: a member copied from a directory group says which, and has
                // no Remove - the next directory import would only copy them back.
                const fromDir = m.from_directory_group || '';
                const until = fromDir
                    ? `<span class="member-from-dir">${escapeHtml(t('tickets.users.groups.from_directory', { name: fromDir }))}</span>`
                    : m.expires_on
                    ? `<span class="${m.is_expired ? 'member-expired' : ''}">${escapeHtml(
                        m.is_expired
                            ? t('tickets.users.groups.expired_on', { date: fmtNaiveDate(m.expires_on) })
                            : t('tickets.users.groups.expires_on', { date: fmtNaiveDate(m.expires_on) })
                      )}</span>`
                    : `<span style="color: var(--text-dim, #888);">${escapeHtml(t('tickets.users.groups.no_expiry'))}</span>`;

                return `
                    <div class="member-row">
                        <div class="member-name">
                            <div>${escapeHtml(m.name || t('tickets.users.unknown_name'))}</div>
                            ${m.secondary ? `<div class="member-secondary">${escapeHtml(m.secondary)}</div>` : ''}
                        </div>
                        <div><span class="member-kind">${escapeHtml(kindLabels[m.member_type] || m.member_type)}</span></div>
                        <div>${until}</div>
                        <div>${canManage && !fromDir ? `<button class="btn btn-secondary" onclick="removeMember(${jsArg(m.member_type)}, ${m.member_id})">${escapeHtml(t('common.remove'))}</button>` : ''}</div>
                    </div>
                `;
            }).join('');

            document.getElementById('userDetail').innerHTML = `
                <div class="user-detail-header">
                    <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: var(--space-4, 16px);">
                        <div>
                            <h2 class="user-detail-name">${escapeHtml(g.name)}</h2>
                            <div class="user-detail-email">${escapeHtml(g.description || t('tickets.users.groups.no_description'))}</div>
                        </div>
                        ${canManage ? `<div style="display: flex; gap: var(--space-2, 8px); flex-shrink: 0;">
                            <button class="btn btn-secondary" onclick="openGroupModal(${g.id})">${escapeHtml(t('common.edit'))}</button>
                            <button class="btn btn-secondary" onclick="deleteGroup(${g.id})">${escapeHtml(t('common.delete'))}</button>
                        </div>` : ''}
                    </div>
                </div>

                ${canManage ? `
                <div class="member-add">
                    <div class="member-add-search">
                        <input type="text" class="search-box" id="memberSearch" autocomplete="off"
                               placeholder="${escapeHtml(t('tickets.users.groups.add_placeholder'))}"
                               oninput="searchMembers()">
                        <div class="member-results" id="memberResults"></div>
                    </div>
                    <div class="member-add-until">
                        <label for="memberUntil">${escapeHtml(t('tickets.users.groups.access_until'))}</label>
                        <input type="date" id="memberUntil">
                    </div>
                </div>
                <div class="hidden-note" style="background: none; border: none; padding-top: var(--space-2, 8px); padding-bottom: 0;">
                    ${escapeHtml(t('tickets.users.groups.access_until_help'))}
                </div>` : ''}

                ${(dirs.length || (canManage && data.directory_available)) ? `
                <div class="tickets-section dir-section">
                    <div class="tickets-header">${escapeHtml(t('tickets.users.groups.dir_heading'))}<a class="help-q" href="help.php#groups-from-directory" target="_blank" rel="noopener" title="${escapeHtml(t('common.groups_help'))}" aria-label="${escapeHtml(t('common.groups_help'))}">?</a></div>
                    <div class="dir-groups">
                        ${dirs.length ? dirs.map(d => `
                            <span class="dir-pill${d.active ? '' : ' is-gone'}">
                                <span>${escapeHtml(d.name)}</span>
                                <span class="dir-pill-meta">${escapeHtml(d.active ? t('tickets.users.groups.dir_people', { count: d.members }) : t('tickets.users.groups.dir_gone'))}</span>
                                ${canManage ? `<button type="button" class="dir-pill-x" aria-label="${escapeHtml(t('common.remove'))}" title="${escapeHtml(t('common.remove'))}" onclick="removeDirGroup(${d.id}, ${jsArg(d.name)})">&times;</button>` : ''}
                            </span>`).join('')
                          : `<span class="dir-none">${escapeHtml(t('tickets.users.groups.dir_none'))}</span>`}
                    </div>
                    ${canManage ? `
                    <div class="member-add-search dir-add">
                        <input type="text" class="search-box" id="dirSearch" autocomplete="off"
                               placeholder="${escapeHtml(t('tickets.users.groups.dir_placeholder'))}"
                               oninput="searchDirGroups()">
                        <div class="member-results" id="dirResults"></div>
                    </div>` : ''}
                    <div class="dir-help">${escapeHtml(t('tickets.users.groups.dir_help'))}</div>
                </div>` : ''}

                ${data.hidden_count ? `<div class="hidden-note">${escapeHtml(t('tickets.users.groups.hidden_members', { count: data.hidden_count }))}</div>` : ''}

                <div class="tickets-section">
                    <div class="tickets-header">${escapeHtml(t('tickets.users.groups.members_section', { count: members.length }))}</div>
                    <div class="tickets-list">
                        ${members.length === 0
                            ? `<div class="empty-state">${escapeHtml(t('tickets.users.groups.no_members'))}</div>`
                            : `<div class="member-row member-row-header">
                                   <span>${escapeHtml(t('tickets.users.groups.table.name'))}</span>
                                   <span>${escapeHtml(t('tickets.users.groups.table.kind'))}</span>
                                   <span>${escapeHtml(t('tickets.users.groups.table.access'))}</span>
                                   <span></span>
                               </div>${rows}`}
                    </div>
                </div>
            `;
        }

        // ---- The member picker ----------------------------------------------

        function searchMembers() {
            clearTimeout(memberSearchTimeout);
            memberSearchTimeout = setTimeout(async () => {
                const box = document.getElementById('memberSearch');
                const results = document.getElementById('memberResults');
                if (!box || !results) return;

                const q = box.value.trim();
                if (q.length < 2) { results.classList.remove('open'); results.innerHTML = ''; return; }

                try {
                    const r = await fetch(`${GROUPS_API}?action=search&q=${encodeURIComponent(q)}`);
                    const d = await r.json();
                    if (!d.success || !d.results.length) {
                        results.innerHTML = `<div class="member-result" style="cursor: default;">${escapeHtml(t('tickets.users.groups.no_matches'))}</div>`;
                        results.classList.add('open');
                        return;
                    }
                    const kindLabels = {
                        analyst: t('tickets.users.groups.kind_analyst'),
                        user:    t('tickets.users.groups.kind_user')
                    };
                    results.innerHTML = d.results.map(p => `
                        <div class="member-result" onclick="addMember(${jsArg(p.member_type)}, ${p.member_id})">
                            <div class="member-result-name">${escapeHtml(p.name)}</div>
                            <div class="member-result-meta">${escapeHtml(kindLabels[p.member_type] || p.member_type)}${p.secondary ? ' · ' + escapeHtml(p.secondary) : ''}</div>
                        </div>
                    `).join('');
                    results.classList.add('open');
                } catch (e) {
                    results.classList.remove('open');
                }
            }, 300);
        }

        async function addMember(memberType, memberId) {
            const untilEl = document.getElementById('memberUntil');
            // Read it now, because the redraw below destroys the box it lives in.
            const keepUntil = untilEl ? untilEl.value : '';
            try {
                const r = await fetch(GROUPS_API, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        action: 'add_member',
                        id: selectedGroupId,
                        member_type: memberType,
                        member_id: memberId,
                        expires_on: keepUntil
                    })
                });
                const d = await r.json();
                if (!d.success) { showToast(d.error || t('tickets.users.groups.add_failed'), 'error'); return; }

                await selectGroup(selectedGroupId);
                await loadGroups();

                // ⚠️ PUT THE DATE BACK. selectGroup() redraws the whole detail pane,
                // so the search box and the date box are new elements — clearing the
                // old ones would have done nothing, and the date would silently
                // empty itself between one person and the next.
                //
                // 🔑 That is not cosmetic. Adding three contractors for the same
                // fortnight is the ordinary case, and a date box that resets after
                // the first one is exactly how the other two get PERMANENT access to
                // whatever this group opens. Caught by driving the real page: the
                // comment here used to claim the date was kept, and it was not.
                const boxAfter = document.getElementById('memberSearch');
                const untilAfter = document.getElementById('memberUntil');
                if (untilAfter) untilAfter.value = keepUntil;
                if (boxAfter) boxAfter.focus();
            } catch (e) {
                showToast(t('tickets.users.groups.add_failed'), 'error');
            }
        }

        async function removeMember(memberType, memberId) {
            if (!(await showConfirm({
                title: 'Confirm',
                message: t('tickets.users.groups.confirm_remove'),
                okLabel: 'OK',
                okClass: 'primary'
            }))) return;

            try {
                const r = await fetch(GROUPS_API, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ action: 'remove_member', id: selectedGroupId, member_type: memberType, member_id: memberId })
                });
                const d = await r.json();
                if (!d.success) { showToast(d.error || t('tickets.users.groups.remove_failed'), 'error'); return; }
                await selectGroup(selectedGroupId);
                await loadGroups();
            } catch (e) {
                showToast(t('tickets.users.groups.remove_failed'), 'error');
            }
        }

        // ---- Directory groups inside a People group (#659 follow-up) --------------
        // Their members are copied in now and after every directory import; see
        // includes/services/people_group_directory.php.

        let dirSearchTimeout = null;
        function searchDirGroups() {
            clearTimeout(dirSearchTimeout);
            dirSearchTimeout = setTimeout(async () => {
                const box = document.getElementById('dirSearch');
                const results = document.getElementById('dirResults');
                if (!box || !results) return;
                const q = box.value.trim();
                if (q.length < 2) { results.classList.remove('open'); results.innerHTML = ''; return; }
                try {
                    const r = await fetch(`${GROUPS_API}?action=search_directory_groups&q=${encodeURIComponent(q)}`);
                    const d = await r.json();
                    const have = new Set(((window.__groupDetail && window.__groupDetail.directory_groups) || []).map(g => g.id));
                    const list = (d.results || []).filter(g => !have.has(g.id));
                    results.innerHTML = list.length
                        ? list.map(g => `
                            <div class="member-result" onclick="addDirGroup(${g.id})">
                                <div class="member-result-name">${escapeHtml(g.name)}</div>
                                <div class="member-result-meta">${escapeHtml(t('tickets.users.groups.dir_people', { count: g.members }))}</div>
                            </div>`).join('')
                        : `<div class="member-result" style="cursor: default;">${escapeHtml(t('tickets.users.groups.no_matches'))}</div>`;
                    results.classList.add('open');
                } catch (e) {
                    results.classList.remove('open');
                }
            }, 300);
        }

        async function addDirGroup(dirId) {
            try {
                const r = await fetch(GROUPS_API, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ action: 'add_directory_group', id: selectedGroupId, directory_group_id: dirId })
                });
                const d = await r.json();
                if (!d.success) { showToast(d.error || t('tickets.users.groups.dir_failed'), 'error'); return; }
                showToast(t('tickets.users.groups.dir_added', { count: d.added }), 'success');
                await selectGroup(selectedGroupId);
                await loadGroups();
            } catch (e) {
                showToast(t('tickets.users.groups.dir_failed'), 'error');
            }
        }

        async function removeDirGroup(dirId, name) {
            if (!(await showConfirm({
                title: 'Confirm',
                message: t('tickets.users.groups.dir_confirm_remove', { name: name }),
                okLabel: 'OK',
                okClass: 'primary'
            }))) return;
            try {
                const r = await fetch(GROUPS_API, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ action: 'remove_directory_group', id: selectedGroupId, directory_group_id: dirId })
                });
                const d = await r.json();
                if (!d.success) { showToast(d.error || t('tickets.users.groups.dir_failed'), 'error'); return; }
                await selectGroup(selectedGroupId);
                await loadGroups();
            } catch (e) {
                showToast(t('tickets.users.groups.dir_failed'), 'error');
            }
        }

        // ---- The group form --------------------------------------------------

        function openGroupModal(groupId) {
            const modal = document.getElementById('groupModal');
            const title = document.getElementById('groupModalTitle');
            const idField = document.getElementById('groupId');
            const nameField = document.getElementById('groupNameField');
            const descField = document.getElementById('groupDescField');

            if (groupId) {
                const g = groups.find(x => x.id == groupId);
                title.textContent = t('tickets.users.groups.modal.edit_title');
                idField.value = groupId;
                nameField.value = g?.name || '';
                descField.value = g?.description || '';
            } else {
                title.textContent = t('tickets.users.groups.modal.add_title');
                idField.value = '';
                nameField.value = '';
                descField.value = '';
            }
            modal.classList.add('active');
            nameField.focus();
        }

        function closeGroupModal() {
            document.getElementById('groupModal').classList.remove('active');
        }

        document.getElementById('groupForm').addEventListener('submit', async function(e) {
            e.preventDefault();
            const id = document.getElementById('groupId').value;

            try {
                const response = await fetch(GROUPS_API, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        action: id ? 'update' : 'create',
                        id: id || null,
                        name: document.getElementById('groupNameField').value.trim(),
                        description: document.getElementById('groupDescField').value.trim()
                    })
                });
                const data = await response.json();
                if (!data.success) { showToast(data.error || 'Save failed', 'error'); return; }

                closeGroupModal();
                await loadGroups();
                selectGroup(id ? Number(id) : data.id);
            } catch (err) {
                showToast('Save failed: ' + err.message, 'error');
            }
        });

        async function deleteGroup(groupId) {
            const g = groups.find(x => x.id == groupId);
            const label = g?.name || `#${groupId}`;
            if (!(await showConfirm({
                title: 'Confirm',
                message: t('tickets.users.groups.confirm_delete', { name: label }),
                okLabel: 'OK',
                okClass: 'primary'
            }))) return;

            try {
                const response = await fetch(GROUPS_API, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ action: 'delete', id: groupId })
                });
                const data = await response.json();
                if (!data.success) { showToast(data.error || 'Delete failed', 'error'); return; }

                selectedGroupId = null;
                document.getElementById('userDetail').innerHTML =
                    `<div class="empty-state">${escapeHtml(t('tickets.users.groups.select_group'))}</div>`;
                await loadGroups();
            } catch (err) {
                showToast('Delete failed: ' + err.message, 'error');
            }
        }

        // Close the member picker when the pointer goes elsewhere. Without this it
        // stays open over the member list underneath it.
        document.addEventListener('click', function(e) {
            const results = document.getElementById('memberResults');
            if (!results || !results.classList.contains('open')) return;
            if (e.target.closest('.member-add-search')) return;
            results.classList.remove('open');
        });
    </script>
    <script src="../assets/js/mobile.js?v=106"></script>
</body>
</html>
