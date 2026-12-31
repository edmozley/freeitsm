<?php
/**
 * System - Teams
 *
 * Team management, promoted out of Tickets → Settings so it lives alongside the
 * other cross-module concerns. Teams are consumed by tickets, tasks, contracts
 * and the workflow engine, so they belong at the install level rather than
 * buried in one module's settings.
 *
 * This page owns team identity (name/description/order/active) and, via the
 * per-row "Manage departments" / "Manage members" pickers, the team side of the
 * department_teams and analyst_teams links. Those same links are also editable
 * from the other side (analyst→teams on System → Analysts, department→teams on
 * Tickets → Settings → Departments — departments are a ticket concept and stay
 * there); every side writes the same join tables.
 *
 * Teams are global (no tenant scoping) by design, so no company filter is
 * needed even on a multi-company install. The endpoints still live under
 * api/tickets/ (shared with the Departments team-picker) — moving the UI
 * doesn't require moving the API.
 */
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/i18n.php';
require_once '../../includes/theme.php';
I18n::initFromSession();

if (!isset($_SESSION['analyst_id'])) {
    header('Location: ../../auth/login.php');
    exit;
}

$current_page = 'teams';
require_once __DIR__ . '/../includes/page_gate.php';
$path_prefix = '../../';
$translationNamespaces = ['common', 'tickets'];
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('system', t('tickets.settings.headings.teams'))); ?></title>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=99">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <script src="../../assets/js/cmdb-ref-summary.js?v=1"></script>
    <style>
        /* Full-width scrolling shell — the canonical settings pattern
           (tickets/settings): a plain flex wrapper pins the header and lets the
           scroll region below fill the screen. Own class (NOT inbox.css's
           .container, whose max-width:1200px + margin:auto would centre and cap
           the page) so it fills the full width. */
        /* System's accent is blue-grey. Pin the generic accent trio to the module
           tokens so the shared inbox.css primitives (.add-btn, .btn-primary,
           focus rings, the action-icon hover) pick it up. --on-accent MUST be
           pinned too: in dark mode --sys-accent is a LIGHT blue-grey, so text on
           an accent fill has to go dark (--sys-on-accent: #263238), not white. */
        body {
            --accent: var(--sys-accent, #546e7a);
            --accent-hover: var(--sys-accent-hover, #37474f);
            --on-accent: var(--sys-on-accent, #fff);
        }
        .settings-shell { display: flex; flex-direction: column; height: 100vh; }
        /* Page layout, title and subtitle: assets/css/system-page.css (.sys-page). */
        .settings-scroll { flex: 1 1 auto; min-height: 0; overflow-y: auto; }
        table { width: 100%; border-collapse: collapse; font-size: var(--font-size-md, 13px); }
        thead th { text-align: left; color: var(--text-muted, #888); font-weight: 600; font-size: var(--font-size-sm, 12px); padding: var(--space-2, 8px) 10px; border-bottom: 1px solid var(--border-soft, #eee); }
        tbody td { padding: 10px; border-bottom: 1px solid var(--border-soft, #f2f2f2); color: var(--text, #444); vertical-align: middle; }
        tbody tr:last-child td { border-bottom: none; }
        /* Status + company-access pills are DATA — they encode meaning and read
           the same in both modes, so their colours stay hardcoded. */
        .status-badge.status-active { background: #e8f5e9; color: #2e7d32; }
        .status-badge.status-inactive { background: #f0f0f0; color: #999; }

        /* Compact table action icons — canonical tickets/settings style
           (inbox.css's bare .action-btn is a big block button, so scope a
           compact override here or the icons balloon). */
        .settings-scroll .action-btn {
            background: none;
            border: 1px solid var(--border, #ddd);
            color: var(--text-muted, #666);
            cursor: pointer;
            padding: 6px;
            margin-right: var(--space-1, 4px);
            border-radius: var(--radius-sm, 4px);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            transition: all 0.2s;
        }
        .settings-scroll .action-btn:hover { background: var(--surface-hover, #f0f0f0); border-color: var(--accent, #0078d4); color: var(--accent, #0078d4); }
        .settings-scroll .action-btn.delete { color: var(--danger-accent, #d13438); }
        .settings-scroll .action-btn.delete:hover { background: var(--danger-bg, #fdf3f3); border-color: var(--danger-accent, #d13438); color: var(--danger-text, #a00); }
        .settings-scroll .action-btn svg { width: 16px; height: 16px; }

        /* Every dialog on this page is the System modal (system-page.css):
           .sys-modal box, .sys-modal-head / -body / -foot. */

        /* Native controls don't inherit a theme — inbox.css sets only border/size,
           so without these the inputs stay white-on-black in dark mode. */
        .form-group input[type="text"],
        .form-group input[type="number"],
        .form-group select {
            background: var(--surface, #fff);
            color: var(--text, #333);
        }
        .form-group input::placeholder { color: var(--text-faint, #999); }
        .form-group input[type="checkbox"] { accent-color: var(--accent, #546e7a); }
    </style>
    <!-- Mobile layer LAST, after this page's own <style> (Techniques §9). -->
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=217">
</head>
<body data-mobile-module="system" data-mobile-page="settings" data-mobile-shell="own">
    <div class="settings-shell">
    <?php include '../includes/header.php'; ?>

    <div class="settings-scroll sys-page">
        <div class="sys-page-head">
            <div>
                <h1 class="sys-title"><?php echo htmlspecialchars(t('tickets.settings.headings.teams')); ?></h1>
                <p class="sys-subtitle"><?php echo t('tickets.settings.intros.teams'); ?></p>
            </div>
            <div class="sys-actions">
                <button class="add-btn" onclick="openTeamModal()"><?php echo htmlspecialchars(t('common.add')); ?></button>
            </div>
        </div>
        <div id="teamsNoDeptWarning" style="display:none; margin:0 0 15px; padding:var(--space-3, 12px) 15px; border-radius:var(--radius-md, 6px); background:var(--warning-bg, #fef3c7); color:var(--warning-text, #92400e); border:1px solid var(--warning-border, #f0d9a8); font-size:var(--font-size-md, 13px); line-height:1.5;"></div>
        <table>
            <thead>
                <tr>
                    <th><?php echo htmlspecialchars(t('tickets.settings.columns.name')); ?></th>
                    <th><?php echo htmlspecialchars(t('tickets.settings.columns.description')); ?></th>
                    <th><?php echo htmlspecialchars(t('tickets.settings.columns.departments')); ?></th>
                    <th><?php echo htmlspecialchars(t('tickets.settings.columns.analysts')); ?></th>
                    <th><?php echo htmlspecialchars(t('tickets.settings.columns.order')); ?></th>
                    <th><?php echo htmlspecialchars(t('tickets.settings.columns.status')); ?></th>
                    <th><?php echo htmlspecialchars(t('tickets.settings.columns.actions')); ?></th>
                </tr>
            </thead>
            <tbody id="teams-list">
                <tr><td colspan="7" style="text-align: center;"><?php echo htmlspecialchars(t('tickets.settings.loading')); ?></td></tr>
            </tbody>
        </table>
    </div>
    </div><!-- /.settings-shell -->

    <!-- Team add/edit modal -->
    <div class="modal" id="teamModal">
        <div class="modal-content sys-modal">
            <div class="modal-header sys-modal-head" id="teamModalTitle"><?php echo htmlspecialchars(t('tickets.settings.modals.lookup.add.team')); ?></div>
            <form id="teamForm" class="sys-modal-form">
                <div class="sys-modal-body">
                <input type="hidden" id="teamId">
                <div class="form-group">
                    <label for="teamName"><?php echo htmlspecialchars(t('tickets.settings.columns.name')); ?> *</label>
                    <input type="text" id="teamName" required>
                </div>
                <div class="form-group">
                    <label for="teamDescription"><?php echo htmlspecialchars(t('tickets.settings.columns.description')); ?></label>
                    <input type="text" id="teamDescription">
                </div>
                <div class="form-group">
                    <label for="teamOrder"><?php echo htmlspecialchars(t('tickets.settings.modals.lookup.display_order_label')); ?></label>
                    <input type="number" id="teamOrder" value="0">
                </div>
                <div class="form-group">
                    <label class="toggle-label">
                        <span class="toggle-switch">
                            <input type="checkbox" id="teamActive" checked>
                            <span class="toggle-slider"></span>
                        </span>
                        <?php echo htmlspecialchars(t('tickets.settings.modals.lookup.active_label')); ?>
                    </label>
                </div>
                <div class="form-group">
                    <label class="toggle-label">
                        <span class="toggle-switch">
                            <input type="checkbox" id="teamAllModules">
                            <span class="toggle-slider"></span>
                        </span>
                        <?php echo htmlspecialchars(t('tickets.settings.modals.analyst.all_modules')); ?>
                    </label>
                    <small style="display:block;color:var(--text-muted,#666);margin-top:var(--space-1, 4px);">On = members of this team can use every module (added to their own access). Off = only the modules granted on System → Modules.</small>
                </div>
                <div class="form-group">
                    <label for="teamAuthMethod"><?php echo htmlspecialchars(t('tickets.settings.analyst_extra.signin_method')); ?></label>
                    <select id="teamAuthMethod">
                        <option value=""><?php echo htmlspecialchars(t('tickets.settings.team_signin.not_set')); ?></option>
                        <option value="local"><?php echo htmlspecialchars(t('tickets.settings.team_signin.local')); ?></option>
                        <?php
                        // The same list System -> Analysts offers, so a team can set
                        // anything an analyst could have set on their own (GH #41).
                        try {
                            $apConn = connectToDatabase();
                            foreach ($apConn->query("SELECT id, display_name FROM auth_providers ORDER BY sort_order, display_name") as $ap) {
                                echo '<option value="' . (int)$ap['id'] . '">' . htmlspecialchars($ap['display_name']) . '</option>';
                            }
                        } catch (Exception $e) { /* table may not exist yet */ }
                        ?>
                    </select>
                    <small style="display:block;color:var(--text-muted,#666);margin-top:var(--space-1, 4px);"><?php echo htmlspecialchars(t('tickets.settings.team_signin.team_help')); ?></small>
                </div>
                </div>
                <div class="modal-actions sys-modal-foot">
                    <button type="button" class="btn btn-secondary" onclick="closeTeamModal()"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
                    <button type="submit" class="btn btn-primary"><?php echo htmlspecialchars(t('common.save')); ?></button>
                </div>
            </form>
        </div>
    </div>

    <!-- Team → departments / members assignment modal (shared by both pickers) -->
    <div class="modal" id="teamAssignModal">
        <div class="modal-content sys-modal">
            <div class="modal-header sys-modal-head" id="teamAssignTitle"></div>
            <form id="teamAssignForm" class="sys-modal-form">
                <div class="sys-modal-body">
                <input type="hidden" id="assignTeamId">
                <input type="hidden" id="assignKind">
                <p style="margin-bottom: 15px; color: var(--text-muted, #666);" id="teamAssignDesc"></p>
                <div id="teamAssignList" style="max-height: 320px; overflow-y: auto; border: 1px solid var(--border, #ddd); border-radius: var(--radius-sm, 4px);">
                    <div style="padding: 15px; text-align: center; color: var(--text-faint, #999);">Loading…</div>
                </div>
                </div>
                <div class="modal-actions sys-modal-foot">
                    <button type="button" class="btn btn-secondary" onclick="closeTeamAssign()"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
                    <button type="submit" class="btn btn-primary"><?php echo htmlspecialchars(t('common.save')); ?></button>
                </div>
            </form>
        </div>
    </div>

    <!-- Team company-access modal (multi-company installs only) -->
    <div class="modal" id="teamCompaniesModal">
        <div class="modal-content sys-modal">
            <div class="modal-header sys-modal-head" id="teamCompaniesTitle"><?php echo htmlspecialchars(t('system.interface_labels.company_access'), ENT_QUOTES, 'UTF-8'); ?></div>
            <form id="teamCompaniesForm" class="sys-modal-form">
                <div class="sys-modal-body">
                <input type="hidden" id="companiesTeamId">
                <p style="margin-bottom: 15px; color: var(--text-muted, #666);"><?php echo strtr(htmlspecialchars(t('system.interface_labels.company_access_help'), ENT_QUOTES, 'UTF-8'), ['&lt;strong&gt;' => '<strong>', '&lt;/strong&gt;' => '</strong>']); ?></p>
                <div class="form-group">
                    <label class="toggle-label">
                        <span class="toggle-switch">
                            <input type="checkbox" id="teamAllCompanies" onchange="syncTeamCompanies()">
                            <span class="toggle-slider"></span>
                        </span>
                        Access all companies
                    </label>
                    <small style="color: var(--text-muted, #666); display:block; margin-top:var(--space-1, 4px);">On = members can access every company (now and any added later). Off = only the companies you tick below.</small>
                </div>
                <div id="teamCompanyList" style="max-height: 260px; overflow-y: auto; border: 1px solid var(--border, #ddd); border-radius: var(--radius-md, 6px); padding: var(--space-2, 8px);"></div>
                </div>
                <div class="modal-actions sys-modal-foot">
                    <button type="button" class="btn btn-secondary" onclick="closeTeamCompanies()"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
                    <button type="submit" class="btn btn-primary"><?php echo htmlspecialchars(t('common.save')); ?></button>
                </div>
            </form>
        </div>
    </div>

    <script>
        // Endpoints stay under api/tickets/ — shared with the Departments team-picker.
        const API_BASE = '../../api/tickets/';
        const t = (window.t) || ((k) => k);
        function escapeHtml(text) {
            if (text === null || text === undefined) return '';
            const d = document.createElement('div');
            d.textContent = String(text);
            return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }

        let teams = [];
        let allCompanies = [];      // active companies, for the "Manage companies" picker
        let isMultiCompany = false; // company controls only appear when > 1 company

        async function loadCompanies() {
            try {
                const r = await fetch('../../api/system/get_tenants.php');
                const d = await r.json();
                allCompanies = (d.success ? d.companies : []).filter(c => c.is_active);
            } catch (e) { allCompanies = []; }
            isMultiCompany = allCompanies.length > 1;
        }

        // After a save that can move people between sign-in methods (GH #41):
        // say how many changed, and warn about anyone left waiting for a choice.
        function showSigninOutcome(signin) {
            if (!signin) return;
            if (signin.changed > 0) showToast(t('tickets.settings.team_signin.summary_changed', { count: signin.changed }), 'info', 6000);
            if (signin.conflict > 0) showToast(t('tickets.settings.team_signin.summary_conflict', { count: signin.conflict }), 'warning', 9000);
        }

        async function loadTeams() {
            const tbody = document.getElementById('teams-list');
            try {
                const response = await fetch(API_BASE + 'get_teams.php');
                const data = await response.json();
                if (data.success) {
                    teams = data.teams;
                    renderTeams(teams);
                } else {
                    tbody.innerHTML = '<tr><td colspan="7" style="text-align: center; color: red;">Error: ' + data.error + '</td></tr>';
                }
            } catch (error) {
                console.error('Error loading teams:', error);
                tbody.innerHTML = '<tr><td colspan="7" style="text-align: center; color: red;">' + escapeHtml(window.t('common.interface_labels.failed_to_load_teams')) + '</td></tr>';
            }
        }

        async function renderTeams(teamsList) {
            const tbody = document.getElementById('teams-list');
            if (teamsList.length === 0) {
                tbody.innerHTML = '<tr><td colspan="7" style="text-align: center;">No teams found. Click "Add" to create your first team.</td></tr>';
                return;
            }

            // Per-team department/analyst counts (and company grants on a
            // multi-company install), edited in place via the row actions.
            const teamsWithCounts = await Promise.all(teamsList.map(async (team) => {
                let deptCount = 0, analystCount = 0, companyChip = '';
                try {
                    const r = await fetch(`${API_BASE}get_team_departments.php?team_id=${team.id}`);
                    const d = await r.json();
                    deptCount = d.success ? d.departments.length : 0;
                } catch (e) { }
                try {
                    const r = await fetch(`${API_BASE}get_team_analysts.php?team_id=${team.id}`);
                    const d = await r.json();
                    analystCount = d.success ? d.analysts.length : 0;
                } catch (e) { }
                if (isMultiCompany) {
                    try {
                        const r = await fetch(`${API_BASE}get_team_companies.php?team_id=${team.id}`);
                        const d = await r.json();
                        if (d.success) {
                            if (Number(d.can_access_all_tenants)) {
                                companyChip = '<span class="status-badge" style="background:#fff3e0;color:#e65100;margin-left:var(--space-2, 8px);">All companies</span>';
                            } else if (d.tenant_ids.length) {
                                const n = d.tenant_ids.length;
                                companyChip = `<span class="status-badge" style="background:#fff3e0;color:#e65100;margin-left:var(--space-2, 8px);">${n} compan${n === 1 ? 'y' : 'ies'}</span>`;
                            }
                        }
                    } catch (e) { }
                }
                return { ...team, deptCount, analystCount, companyChip };
            }));

            // A team with members but no departments narrows those members' ticket
            // folders to tickets with no department. Fine on an install with no
            // departments yet; a surprise anywhere else - so say it, once, here.
            const noDept = teamsWithCounts.filter(tm => tm.deptCount === 0 && tm.analystCount > 0);
            const warn = document.getElementById('teamsNoDeptWarning');
            if (noDept.length) {
                // Every word from the translation files, escaped (GH #186) - wording in
                // this script once ended a string early and stopped the whole page.
                const TC = (k, p) => t('tickets.settings.team_counts.' + k, p);
                const link = '<a href="../../tickets/settings/#departments" style="color:inherit; font-weight:600;">' + escapeHtml(TC('warn_link')) + '</a>';
                warn.innerHTML = '<strong>' + escapeHtml(noDept.length === 1 ? TC('warn_one') : TC('warn_many', { count: noDept.length })) + '</strong> '
                    + noDept.map(tm => escapeHtml(tm.name)).join(', ') + '. '
                    + escapeHtml(TC('warn_body')) + ' '
                    + escapeHtml(TC('warn_none', { link: '\u0000' })).replace('\u0000', link);
                warn.style.display = 'block';
            } else {
                warn.style.display = 'none';
            }

            tbody.innerHTML = teamsWithCounts.map(team => `
                <tr>
                    <td><strong>${escapeHtml(team.name)}</strong>${team.companyChip}${signinChip(team)}</td>
                    <td>${escapeHtml(team.description || '')}</td>
                    <td>${escapeHtml(t('tickets.settings.team_counts.departments', { count: team.deptCount }))}${team.deptCount === 0 && team.analystCount > 0 ? ` <span class="status-badge" style="background:var(--warning-bg, #fef3c7);color:var(--warning-text, #92400e);margin-left:6px;" title="${escapeHtml(t('tickets.settings.team_counts.check_title'))}">${escapeHtml(t('tickets.settings.team_counts.check'))}</span>` : ''}</td>
                    <td>${escapeHtml(t('tickets.settings.team_counts.analysts', { count: team.analystCount }))}</td>
                    <td>${team.display_order}</td>
                    <td><span class="status-badge status-${team.is_active ? 'active' : 'inactive'}">${team.is_active ? 'Active' : 'Inactive'}</span></td>
                    <td>
                        <button class="action-btn" onclick="editTeam(${team.id})" title="${t('common.edit')}">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>
                        </button>
                        <button class="action-btn" onclick="openTeamAssign('departments', ${team.id}, ${jsArg(team.name)})" title="Manage departments">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 21h18"></path><path d="M5 21V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2v16"></path><path d="M9 7h1M9 11h1M14 7h1M14 11h1M9 15h6"></path></svg>
                        </button>
                        <button class="action-btn" onclick="openTeamAssign('analysts', ${team.id}, ${jsArg(team.name)})" title="Manage members">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg>
                        </button>
                        ${isMultiCompany ? `<button class="action-btn" onclick="openTeamCompanies(${team.id}, ${jsArg(team.name)})" title="Manage company access">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 21h18"></path><path d="M9 8h1M9 12h1M9 16h1M14 8h1M14 12h1M14 16h1"></path><path d="M5 21V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2v16"></path></svg>
                        </button>` : ''}
                        <button class="action-btn delete" onclick="deleteTeam(${team.id}, ${jsArg(team.name)})" title="${t('common.delete')}">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>
                        </button>
                    </td>
                </tr>
            `).join('');
        }

        // The team's sign-in method, and a warning when members who follow their
        // team are stuck because this team and another of theirs disagree.
        function signinChip(team) {
            let chip = '';
            if (team.auth_method === 'local') {
                chip = `<span class="status-badge" style="background:#eceff1;color:#455a64;margin-left:var(--space-2, 8px);">${escapeHtml(t('tickets.settings.team_signin.local'))}</span>`;
            } else if (team.auth_method === 'provider') {
                chip = `<span class="status-badge" style="background:#e3f2fd;color:#1565c0;margin-left:var(--space-2, 8px);">${escapeHtml(team.auth_provider_name || '')}</span>`;
            }
            if (team.signin_conflicts > 0) {
                chip += `<span class="status-badge" style="background:var(--warning-bg,#fff3e0);color:var(--warning-text,#e65100);margin-left:var(--space-2, 8px);" title="${escapeHtml(t('tickets.settings.team_signin.summary_conflict', { count: team.signin_conflicts }))}">${escapeHtml(team.signin_conflicts === 1 ? t('tickets.settings.team_signin.badge_team_conflict_one') : t('tickets.settings.team_signin.badge_team_conflicts', { count: team.signin_conflicts }))}</span>`;
            }
            return chip;
        }

        function openTeamModal(team = null) {
            document.getElementById('teamModalTitle').textContent = team
                ? t('tickets.settings.modals.lookup.edit.team')
                : t('tickets.settings.modals.lookup.add.team');
            document.getElementById('teamId').value = team ? team.id : '';
            document.getElementById('teamName').value = team ? team.name : '';
            document.getElementById('teamDescription').value = team ? (team.description || '') : '';
            document.getElementById('teamOrder').value = team ? (team.display_order || 0) : 0;
            document.getElementById('teamActive').checked = team ? !!Number(team.is_active) : true;
            document.getElementById('teamAllModules').checked = team ? !!Number(team.can_access_all_modules) : false;
            document.getElementById('teamAuthMethod').value = !team || !team.auth_method ? ''
                : (team.auth_method === 'local' ? 'local' : String(team.auth_provider_id));
            document.getElementById('teamModal').classList.add('active');
        }

        function closeTeamModal() {
            document.getElementById('teamModal').classList.remove('active');
        }

        // Team → departments / members picker. kind = 'departments' | 'analysts'.
        // Writes the team-keyed side of department_teams / analyst_teams; the
        // department and analyst pages edit the same links from their side.
        async function openTeamAssign(kind, teamId, teamName) {
            const isDept = kind === 'departments';
            document.getElementById('assignTeamId').value = teamId;
            document.getElementById('assignKind').value = kind;
            document.getElementById('teamAssignTitle').textContent = isDept
                ? `Departments for "${teamName}"` : `Members of "${teamName}"`;
            document.getElementById('teamAssignDesc').textContent = isDept
                ? 'Select which departments this team serves:'
                : 'Select which analysts belong to this team:';

            const list = document.getElementById('teamAssignList');
            list.innerHTML = '<div style="padding:15px;text-align:center;color:var(--text-faint,#999);">Loading…</div>';

            // All items + this team's current assignments (both fetched fresh).
            let items = [], currentIds = [];
            try {
                const r = await fetch(API_BASE + (isDept ? 'get_departments.php' : 'get_analysts.php'));
                const d = await r.json();
                items = d.success ? (isDept ? d.departments : d.analysts) : [];
            } catch (e) { }
            try {
                const r = await fetch(`${API_BASE}${isDept ? 'get_team_departments.php' : 'get_team_analysts.php'}?team_id=${teamId}`);
                const d = await r.json();
                const cur = d.success ? (isDept ? d.departments : d.analysts) : [];
                currentIds = cur.map(x => x.id);
            } catch (e) { }

            if (items.length === 0 && isDept) {
                list.innerHTML = '<div style="padding:15px;text-align:center;color:var(--text-muted,#666);line-height:1.5;">There are no departments yet. '
                    + 'Create them in <a href="../../tickets/settings/#departments" style="font-weight:600;">Tickets → Settings → Departments</a>, then come back here to link them to this team.</div>';
            } else if (items.length === 0) {
                list.innerHTML = `<div style="padding:15px;text-align:center;color:var(--text-faint,#999);">No analysts available.</div>`;
            } else {
                // Render ALL items (not just active) so an existing link to an
                // inactive department/analyst isn't silently dropped on save.
                list.innerHTML = items.map(it => {
                    const label = isDept ? it.name : (it.full_name || it.username);
                    const inactive = !Number(it.is_active);
                    const checked = currentIds.includes(it.id) ? 'checked' : '';
                    return `
                        <label style="display:flex; align-items:center; padding:var(--space-3, 12px) 15px; border-bottom:1px solid var(--border-soft,#eee); cursor:pointer; transition:background 0.2s;"
                               onmouseover="this.style.background='var(--surface-hover,#f5f5f5)'" onmouseout="this.style.background=''">
                            <input type="checkbox" name="assign_ids" value="${it.id}" ${checked} style="margin-right:var(--space-3, 12px); width:18px; height:18px;">
                            <div><strong>${escapeHtml(label)}</strong>${inactive ? ' <span style="color:var(--text-faint,#999); font-size:var(--font-size-sm, 12px);">(inactive)</span>' : ''}</div>
                        </label>`;
                }).join('');
            }
            document.getElementById('teamAssignModal').classList.add('active');
        }

        function closeTeamAssign() {
            document.getElementById('teamAssignModal').classList.remove('active');
        }

        document.getElementById('teamAssignForm').addEventListener('submit', async function(e) {
            e.preventDefault();
            const teamId = document.getElementById('assignTeamId').value;
            const isDept = document.getElementById('assignKind').value === 'departments';
            const ids = Array.from(document.querySelectorAll('#teamAssignList input[name="assign_ids"]:checked')).map(cb => parseInt(cb.value));
            const endpoint = isDept ? 'save_team_departments.php' : 'save_team_analysts.php';
            const payload = isDept ? { team_id: teamId, department_ids: ids } : { team_id: teamId, analyst_ids: ids };
            try {
                const r = await fetch(API_BASE + endpoint, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload)
                });
                const d = await r.json();
                if (d.success) {
                    closeTeamAssign();
                    showToast('Saved', 'success');
                    showSigninOutcome(d.signin);
                    loadTeams(); // refresh the counts
                } else {
                    showToast('Error saving: ' + d.error, 'error');
                }
            } catch (err) {
                console.error('Error:', err);
                showToast('Failed to save', 'error');
            }
        });

        // Team → company access picker (multi-company installs). Writes the team
        // side of company access; it's unioned with each member's own grants.
        function syncTeamCompanies() {
            const all = document.getElementById('teamAllCompanies').checked;
            document.getElementById('teamCompanyList').style.display = all ? 'none' : '';
        }

        async function openTeamCompanies(teamId, teamName) {
            document.getElementById('companiesTeamId').value = teamId;
            document.getElementById('teamCompaniesTitle').textContent = `Company access — "${teamName}"`;

            let allAccess = 0, granted = [];
            try {
                const r = await fetch(`${API_BASE}get_team_companies.php?team_id=${teamId}`);
                const d = await r.json();
                if (d.success) { allAccess = Number(d.can_access_all_tenants); granted = (d.tenant_ids || []).map(Number); }
            } catch (e) { }

            document.getElementById('teamAllCompanies').checked = !!allAccess;
            const grantedSet = new Set(granted);
            document.getElementById('teamCompanyList').innerHTML = allCompanies.map(c => `
                <label style="display:flex; align-items:center; gap:var(--space-2, 8px); padding:var(--space-1, 4px) 2px; font-size:var(--font-size-md, 13px); cursor:pointer;">
                    <input type="checkbox" class="team-company-cb" value="${c.id}" ${grantedSet.has(Number(c.id)) ? 'checked' : ''}>
                    ${escapeHtml(c.name)}
                </label>`).join('');
            // GH #358: a search box once there are many companies.
            if (window.FreeitsmSelectSearch) FreeitsmSelectSearch.filterList(document.getElementById('teamCompanyList'), 'label');
            syncTeamCompanies();
            document.getElementById('teamCompaniesModal').classList.add('active');
        }

        function closeTeamCompanies() {
            document.getElementById('teamCompaniesModal').classList.remove('active');
        }

        document.getElementById('teamCompaniesForm').addEventListener('submit', async function(e) {
            e.preventDefault();
            const teamId = document.getElementById('companiesTeamId').value;
            const allAccess = document.getElementById('teamAllCompanies').checked ? 1 : 0;
            const tenantIds = allAccess ? [] :
                Array.from(document.querySelectorAll('.team-company-cb:checked')).map(cb => parseInt(cb.value, 10));
            try {
                const r = await fetch(API_BASE + 'save_team_companies.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ team_id: teamId, can_access_all_tenants: allAccess, tenant_ids: tenantIds })
                });
                const d = await r.json();
                if (d.success) {
                    closeTeamCompanies();
                    showToast('Saved', 'success');
                    loadTeams(); // refresh the company chip
                } else {
                    showToast('Error saving: ' + d.error, 'error');
                }
            } catch (err) {
                console.error('Error:', err);
                showToast('Failed to save', 'error');
            }
        });

        function editTeam(id) {
            const team = teams.find(t => t.id == id);
            if (team) openTeamModal(team);
            else showToast('Team not found.', 'error');
        }

        async function deleteTeam(id, name) {
            // GH #312: say first which CMDB items point at this team.
            const cmdbNote = window.cmdbRefSummary ? await window.cmdbRefSummary('team', id) : '';
            const ok = await showConfirm({
                title: 'Delete team',
                message: `Are you sure you want to delete the team "${name}"?`,
                detailHtml: cmdbNote,
                okLabel: 'Delete',
                okClass: 'danger'
            });
            if (!ok) return;
            try {
                const response = await fetch(API_BASE + 'delete_team.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ id: id })
                });
                const data = await response.json();
                if (data.success) {
                    showToast('Team deleted', 'success');
                    showSigninOutcome(data.signin);
                    loadTeams();
                } else {
                    showToast('Error deleting team: ' + data.error, 'error');
                }
            } catch (error) {
                console.error('Error:', error);
                showToast('Failed to delete team', 'error');
            }
        }

        document.getElementById('teamForm').addEventListener('submit', async function(e) {
            e.preventDefault();
            const formData = {
                id: document.getElementById('teamId').value || null,
                name: document.getElementById('teamName').value,
                description: document.getElementById('teamDescription').value,
                display_order: parseInt(document.getElementById('teamOrder').value) || 0,
                is_active: document.getElementById('teamActive').checked ? 1 : 0,
                can_access_all_modules: document.getElementById('teamAllModules').checked ? 1 : 0,
                auth_method: document.getElementById('teamAuthMethod').value
            };
            try {
                const response = await fetch(API_BASE + 'save_team.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(formData)
                });
                const data = await response.json();
                if (data.success) {
                    closeTeamModal();
                    showToast('Saved', 'success');
                    showSigninOutcome(data.signin);
                    loadTeams();
                } else {
                    showToast('Error saving: ' + data.error, 'error');
                }
            } catch (error) {
                console.error('Error:', error);
                showToast('Failed to save', 'error');
            }
        });

        document.addEventListener('DOMContentLoaded', async function() {
            await loadCompanies();  // sets isMultiCompany before the first render
            loadTeams();
        });
    </script>
    <script src="../../assets/js/mobile.js?v=101"></script>
</body>
</html>
