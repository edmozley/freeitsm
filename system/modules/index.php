<?php
/**
 * System - Module Access Management (issue #30)
 * Team- and analyst-level module access: a module-centric summary, a per-module
 * edit modal, the most/least conflict-policy toggle, and an effective-access tool.
 * Backed by api/system/get_module_access.php + save_module_grants.php +
 * save_module_permission_mode.php + get_effective_module_access.php.
 */
session_start();
require_once '../../config.php';
require_once '../../includes/i18n.php';
require_once '../../includes/timezone.php';
require_once '../../includes/theme.php';
I18n::initFromSession();
Tz::init();

$current_page = 'modules';
require_once __DIR__ . '/../includes/page_gate.php';
$path_prefix = '../../';
$translationNamespaces = ['common', 'system'];
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('system', t('system.modules.title'))); ?></title>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=98">
    <style>
        /* System module accent (blue-grey). --on-accent is pinned too: in dark the
           accent is a LIGHT blue-grey, so text on it must go dark, not white. */
        body { --accent: var(--sys-accent, #546e7a); --accent-hover: var(--sys-accent-hover, #37474f); --on-accent: var(--sys-on-accent, #fff); }

        .main-container { flex: 1; background: var(--app-bg, #f5f7fa); overflow-y: auto; }
        /* Page layout, title and subtitle: assets/css/system-page.css (.sys-page). */
        .modules-container { flex: 1; min-width: 0; overflow-y: auto; }

        .panel { background: var(--surface, #fff); border: 1px solid var(--border, #e5e7eb); border-radius: var(--radius-xl, 10px); padding: 18px var(--space-5, 20px); margin-bottom: 18px; box-shadow: 0 1px 3px var(--shadow, rgba(0,0,0,0.05)); }
        .panel > h2 { font-size: var(--font-size-xl, 16px); margin: 0 0 var(--space-3, 12px); color: var(--text, #333); }

        .mode-opt { display: block; margin: var(--space-2, 8px) 0; cursor: pointer; color: var(--text, #333); }
        .mode-opt input { margin-right: var(--space-2, 8px); }
        .strict-explainer { margin-top: var(--space-3, 12px); padding: var(--space-3, 12px) 14px; border-radius: var(--radius-lg, 8px); background: #fff3e0; border: 1px solid #ffcc80; color: #7c2d12; font-size: var(--font-size-md, 13px); line-height: 1.55; }

        .eff-tool select { padding: var(--space-2, 8px) 10px; border: 1px solid var(--border, #ddd); border-radius: var(--radius-md, 6px); font-size: var(--font-size-lg, 14px); min-width: 260px; margin-left: var(--space-2, 8px); background: var(--surface, #fff); color: var(--text, #333); }
        .eff-head { margin: var(--space-3, 12px) 0 6px; font-size: var(--font-size-md, 13px); color: var(--text-muted, #666); }
        .eff-table { width: 100%; border-collapse: collapse; font-size: var(--font-size-md, 13px); }
        .eff-table td { padding: 6px 10px; border-bottom: 1px solid var(--border, #eee); vertical-align: top; color: var(--text, #333); }
        .eff-table td:first-child { font-weight: 600; width: 22%; }
        .eff-table .yes { color: #2e7d32; font-weight: 600; white-space: nowrap; }
        .eff-table .no  { color: #c62828; font-weight: 600; white-space: nowrap; }
        .eff-table .reason { color: var(--text-muted, #666); }

        table.access-table { width: 100%; border-collapse: collapse; background: var(--surface, #fff); border: 1px solid var(--border, #e5e7eb); border-radius: var(--radius-xl, 10px); overflow: hidden; box-shadow: 0 1px 3px var(--shadow, rgba(0,0,0,0.05)); }
        .access-table th { text-align: left; padding: var(--space-3, 12px) var(--space-4, 16px); background: var(--surface-3, #f8fafc); font-size: var(--font-size-sm, 12px); text-transform: uppercase; letter-spacing: 0.5px; color: var(--text-muted, #667); border-bottom: 1px solid var(--border, #e5e7eb); }
        .access-table td { padding: var(--space-3, 12px) var(--space-4, 16px); border-bottom: 1px solid var(--border, #f0f0f0); vertical-align: middle; color: var(--text, #333); }
        .mod-row { cursor: pointer; transition: background 0.12s; }
        .mod-row:hover { background: var(--surface-hover, #f5f8ff); }

        .pill { display: inline-block; padding: 3px 10px; margin: 2px; border-radius: 14px; font-size: var(--font-size-sm, 12px); background: #e8f0fe; color: #1565c0; }
        .pill-all { background: #ede7f6; color: #5e35b1; }
        .pill-more { background: var(--sys-accent-soft, #eceff1); color: var(--sys-accent, #546e7a); cursor: pointer; }
        .pill-none { color: var(--text-faint, #999); font-size: var(--font-size-sm, 12px); }
        .all-note { color: #5e35b1; }

        .chk-row { display: block; padding: 6px var(--space-1, 4px); cursor: pointer; border-bottom: 1px solid var(--border, #f2f2f2); color: var(--text, #333); }
        .chk-line { display: flex; align-items: center; gap: 10px; border-bottom: 1px solid var(--border, #f2f2f2); }
        .chk-line .chk-row { flex: 1; border-bottom: none; }
        .lvl-select { font-size: var(--font-size-sm, 12px); padding: 2px 6px; }
        .chk-row input { margin-right: var(--space-2, 8px); }
        #moduleModalBody h4 { margin: 14px 0 var(--space-1, 4px); font-size: var(--font-size-md, 13px); color: var(--text-muted, #667); text-transform: uppercase; letter-spacing: 0.4px; }

        .lvl-filter { width: 100%; max-width: 320px; padding: 7px 10px; border: 1px solid var(--border, #ddd); border-radius: var(--radius-md, 6px); font-size: var(--font-size-md, 13px); margin: var(--space-1, 4px) 0 14px; box-sizing: border-box; background: var(--surface, #fff); color: var(--text, #333); }
        .lvl-cols { display: flex; gap: var(--space-5, 20px); flex-wrap: wrap; }
        .lvl-col { flex: 1; min-width: 260px; }
        .lvl-col h4 { margin: 0 0 6px; font-size: var(--font-size-sm, 12px); color: var(--text-muted, #667); text-transform: uppercase; letter-spacing: 0.4px; }
        .lvl-list { max-height: 260px; overflow-y: auto; border: 1px solid var(--border, #eee); border-radius: var(--radius-lg, 8px); }
        .lvl-row { display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: var(--space-2, 8px) var(--space-3, 12px); border-bottom: 1px solid var(--border, #f2f2f2); }
        .lvl-row:last-child { border-bottom: none; }
        .lvl-name { font-size: var(--font-size-md, 13px); color: var(--text, #333); }
        .lvl-tag { font-size: var(--font-size-xs, 11px); color: #c62828; margin-left: 6px; }
        .lvl-empty { padding: 14px; text-align: center; color: var(--text-faint, #999); font-size: var(--font-size-md, 13px); }

        .loading-spinner { text-align: center; color: var(--text-muted, #666); padding: 30px; }

        /* Availability (GH #217). */
        .avail-intro { color: var(--text-muted, #666); font-size: var(--font-size-md, 13px); margin: 0 0 var(--space-3, 12px); line-height: 1.5; }
        .avail-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 6px 18px; }
        .avail-row { display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 6px 2px; border-bottom: 1px solid var(--border, #f2f2f2); }
        .avail-name { font-size: var(--font-size-md, 13px); color: var(--text, #333); }
        .avail-row.is-off .avail-name { color: var(--text-faint, #999); text-decoration: line-through; }
        .avail-lock { font-size: var(--font-size-xs, 11px); color: var(--text-muted, #666); }
        .avail-sub { font-size: var(--font-size-md, 13px); margin: 18px 0 var(--space-1, 4px); color: var(--text, #333); }
        .off-tag { display: inline-block; margin-left: 6px; padding: 1px 7px; border-radius: var(--radius-xl, 10px); font-size: var(--font-size-xs, 11px); font-weight: 600; background: var(--surface-3, #f1f5f9); color: var(--text-muted, #666); }
        .mod-row.is-off td { opacity: 0.6; }

        /* ---- Dark mode: pale washes and light-on-light text that can't be tokenised ---- */
        [data-theme-mode="dark"] .strict-explainer { background: #3a2e12; border-color: #5a4a1e; color: #fcd34d; }
        [data-theme-mode="dark"] .eff-table .yes { color: #86efac; }
        [data-theme-mode="dark"] .eff-table .no  { color: #fca5a5; }
        [data-theme-mode="dark"] .lvl-tag        { color: #fca5a5; }
        [data-theme-mode="dark"] .pill           { background: #1e2b3d; color: #93c5fd; }
        [data-theme-mode="dark"] .pill-all       { background: #2b2440; color: #c4b5fd; }
        [data-theme-mode="dark"] .all-note       { color: #c4b5fd; }
        /* The header is taller than the 48px inbox.css assumes (calc(100vh - 48px)), which put the
           bottom of this page below the window. As the tickets inbox does: the body is a column,
           the header takes its real height and the page fills the rest. Desktop only;
           mobile.css has its own layout. */
        @media (min-width: 769px) {
            body { display: flex; flex-direction: column; }
            body > .header { flex-shrink: 0; }
            body > .main-container { height: auto; flex: 1 1 auto; min-height: 0; }
        }
    </style>
    <!-- Mobile layer LAST, after this page's own <style> (Techniques §9). -->
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=214">
</head>
<body data-mobile-module="system" data-mobile-page="modules">
    <?php include '../includes/header.php'; ?>

    <div class="main-container">
        <div class="modules-container sys-page">
            <div class="sys-page-head"><div>
                <h1 class="sys-title"><?php echo htmlspecialchars(t('system.modules.title')); ?></h1>
                <p class="sys-subtitle">Control which modules teams and analysts can use. Grant a module to a whole team, or to individuals. (System access is separate — set the Administrator flag on the Analysts screen.)</p>
            </div></div>

            <!-- Availability (GH #217): switch a module off for the whole install -->
            <div class="panel">
                <h2 id="availability"><?php echo htmlspecialchars(t('system.interface_labels.availability'), ENT_QUOTES, 'UTF-8'); ?></h2>
                <p class="avail-intro"><?php echo strtr(htmlspecialchars(t('system.interface_labels.availability_help'), ENT_QUOTES, 'UTF-8'), ['&lt;strong&gt;' => '<strong>', '&lt;/strong&gt;' => '</strong>']); ?></p>
                <div class="avail-grid" id="availGrid"></div>
                <h3 class="avail-sub"><?php echo htmlspecialchars(t('system.interface_labels.ticket_features'), ENT_QUOTES, 'UTF-8'); ?></h3>
                <p class="avail-intro"><?php echo htmlspecialchars(t('system.interface_labels.parts_of_tickets_you_can_switch_off_on_their'), ENT_QUOTES, 'UTF-8'); ?></p>
                <div class="avail-grid" id="availFeatures"></div>
            </div>

            <!-- Conflict policy -->
            <div class="panel">
                <h2 id="conflicts"><?php echo htmlspecialchars(t('system.interface_labels.when_grants_conflict'), ENT_QUOTES, 'UTF-8'); ?></h2>
                <label class="mode-opt"><input type="radio" name="permMode" value="most" onchange="setMode('most')"> <strong><?php echo htmlspecialchars(t('system.interface_labels.most_permissive'), ENT_QUOTES, 'UTF-8'); ?></strong> &mdash; an analyst can use a module if <em><?php echo htmlspecialchars(t('system.interface_labels.any'), ENT_QUOTES, 'UTF-8'); ?></em> <?php echo htmlspecialchars(t('system.interface_labels.of_their_teams_or_their_own_access_grants_it'), ENT_QUOTES, 'UTF-8'); ?></label>
                <label class="mode-opt"><input type="radio" name="permMode" value="least" onchange="setMode('least')"> <strong><?php echo htmlspecialchars(t('system.interface_labels.least_permissive_strict'), ENT_QUOTES, 'UTF-8'); ?></strong> &mdash; an analyst can use a module only if their own access <em><?php echo htmlspecialchars(t('system.interface_labels.and_every_team_they_re_in'), ENT_QUOTES, 'UTF-8'); ?></em> <?php echo htmlspecialchars(t('system.interface_labels.grant_it'), ENT_QUOTES, 'UTF-8'); ?></label>
                <div id="strictExplainer" class="strict-explainer" style="display:none;">
                    <strong>&#9888; Strict mode is ON.</strong> An analyst can open a module <strong><?php echo htmlspecialchars(t('system.interface_labels.only_if_their_own_access_and_every_team_they'), ENT_QUOTES, 'UTF-8'); ?></strong>. Granting a module to a person will <strong><?php echo htmlspecialchars(t('system.interface_labels.not'), ENT_QUOTES, 'UTF-8'); ?></strong> give them access if any of their teams lacks it &mdash; and a team with <strong><?php echo htmlspecialchars(t('system.interface_labels.no_modules'), ENT_QUOTES, 'UTF-8'); ?></strong> granted removes access to <strong><?php echo htmlspecialchars(t('system.interface_labels.everything'), ENT_QUOTES, 'UTF-8'); ?></strong> for its members. Use the effective-access checker below to see exactly what anyone can reach.
                </div>
            </div>

            <!-- Access level: grant / revoke all-module access without leaving this screen -->
            <div class="panel">
                <h2 id="access-level"><?php echo htmlspecialchars(t('system.interface_labels.access_level'), ENT_QUOTES, 'UTF-8'); ?></h2>
                <p style="color:var(--text-muted,#666);font-size:var(--font-size-md, 13px);margin:0 0 var(--space-2, 8px);">Turn <strong><?php echo htmlspecialchars(t('system.interface_labels.all_modules'), ENT_QUOTES, 'UTF-8'); ?></strong> on or off for a team or analyst right here. <strong><?php echo htmlspecialchars(t('system.interface_labels.off'), ENT_QUOTES, 'UTF-8'); ?></strong> = restrict them to specific modules, which you then grant in the table below.</p>
                <input type="text" id="lvlFilter" class="lvl-filter" placeholder="Filter by name&hellip;" onkeyup="renderAccessLevels()">
                <div class="lvl-cols">
                    <div class="lvl-col">
                        <h4><?php echo htmlspecialchars(t('system.interface_labels.teams'), ENT_QUOTES, 'UTF-8'); ?></h4>
                        <div class="lvl-list" id="lvlTeams"></div>
                    </div>
                    <div class="lvl-col">
                        <h4>Analysts</h4>
                        <div class="lvl-list" id="lvlAnalysts"></div>
                    </div>
                </div>
            </div>

            <!-- Effective access checker -->
            <div class="panel eff-tool">
                <h2 id="checker">Effective access checker</h2>
                <label for="effAnalyst">Show what an analyst can actually reach, and why:</label>
                <select id="effAnalyst" onchange="loadEffective()"><option value="">&mdash; choose an analyst &mdash;</option></select>
                <div id="effResult"></div>
            </div>

            <div id="loading" class="loading-spinner">Loading&hellip;</div>
            <table class="access-table" id="summaryTable" style="display:none;">
                <thead><tr><th style="width:22%">Module</th><th>Teams with access</th><th>Analysts with access</th></tr></thead>
                <tbody id="summaryBody"></tbody>
            </table>
        </div>
    </div>

    <!-- Per-module edit modal — canonical 3-pane modal (header / body / footer) -->
    <div class="modal" id="moduleModal">
        <div class="modal-content sys-modal">
            <div class="modal-header sys-modal-head" id="moduleModalTitle"></div>
            <div class="modal-body sys-modal-body" id="moduleModalBody"></div>
            <div class="modal-footer sys-modal-foot">
                <button type="button" class="btn btn-secondary" onclick="closeModuleModal()">Cancel</button>
                <button type="button" class="btn btn-primary" onclick="saveModuleModal()">Save</button>
            </div>
        </div>
    </div>

    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../../assets/js/tz.js?v=5"></script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <script>
    const API = '../../api/system/';
    let DATA = { mode: 'most', modules: [], teams: [], analysts: [] };
    let editingModule = null;

    async function loadData() {
        try {
            const d = await (await fetch(API + 'get_module_access.php')).json();
            if (!d.success) throw new Error(d.error || 'load failed');
            DATA = d;
            const radio = document.querySelector(`input[name="permMode"][value="${d.mode}"]`);
            if (radio) radio.checked = true;
            document.getElementById('strictExplainer').style.display = d.mode === 'least' ? 'block' : 'none';
            document.getElementById('effAnalyst').innerHTML =
                '<option value="">— choose an analyst —</option>' +
                d.analysts.map(a => `<option value="${a.id}">${escapeHtml(a.name)}</option>`).join('');
            renderAccessLevels();
            renderAvailability();
            renderSummary();
            document.getElementById('loading').style.display = 'none';
            document.getElementById('summaryTable').style.display = '';
        } catch (e) {
            document.getElementById('loading').textContent = 'Failed to load: ' + e.message;
        }
    }

    function grantedBy(list, key) {
        return list.filter(e => e.all_modules || (e.modules || []).includes(key))
                   .map(e => Object.assign({}, e, { _read: !e.all_modules && e.levels && e.levels[key] === 'read' }));
    }

    // Access-level lists: an all-modules toggle per team / analyst, editable in place.
    function renderAccessLevels() {
        const q = (document.getElementById('lvlFilter').value || '').toLowerCase();
        const row = (e, kind) => {
            if (q && !(e.name || '').toLowerCase().includes(q)) return '';
            const restricted = !Number(e.all_modules);
            return `<div class="lvl-row">
                <span class="lvl-name">${escapeHtml(e.name)}${restricted ? ' <span class="lvl-tag">restricted</span>' : ''}</span>
                <label class="toggle-switch"><input type="checkbox" ${restricted ? '' : 'checked'} onchange="toggleAllAccess('${kind}', ${e.id}, this.checked)"><span class="toggle-slider"></span></label>
            </div>`;
        };
        const fill = (id, arr, kind, empty) => {
            const html = arr.map(e => row(e, kind)).join('');
            document.getElementById(id).innerHTML = arr.length
                ? (html || '<div class="lvl-empty">No matches</div>')
                : `<div class="lvl-empty">${empty}</div>`;
        };
        fill('lvlTeams', DATA.teams, 'team', 'No teams');
        fill('lvlAnalysts', DATA.analysts, 'analyst', 'No analysts');
    }

    async function toggleAllAccess(kind, id, checked) {
        const d = await (await fetch(API + 'set_module_all_access.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ kind, id, all_modules: checked })
        })).json();
        if (!d.success) { showToast('Failed: ' + (d.error || ''), 'error'); renderAccessLevels(); return; }
        const e = (kind === 'team' ? DATA.teams : DATA.analysts).find(x => Number(x.id) === Number(id));
        if (e) e.all_modules = checked ? 1 : 0;
        renderSummary();
        renderAccessLevels();
        if (document.getElementById('effAnalyst').value) loadEffective();
        showToast(checked ? 'Granted all modules' : 'Restricted — grant modules in the table below', 'success');
    }

    function pills(items) {
        if (!items.length) return '<span class="pill-none">None</span>';
        const shown = items.slice(0, 3), extra = items.length - 3;
        let html = shown.map(e => `<span class="pill ${e.all_modules ? 'pill-all' : ''}"${e.all_modules ? ' title="Has all modules"' : ''}>${escapeHtml(e.name)}${e.all_modules ? ' &#10022;' : ''}${e._read ? ' (read only)' : ''}</span>`).join('');
        if (extra > 0) html += `<span class="pill pill-more">+${extra}</span>`;
        return html;
    }

    // Availability (GH #217): one switch per module. Tickets and System are locked on.
    const isOff = key => (DATA.disabled || []).includes(key);
    function renderAvailability() {
        const locked = DATA.always_on || [];
        const row = m => {
            const off = isOff(m.key);
            const control = locked.includes(m.key)
                ? '<span class="avail-lock">Always on</span>'
                : `<label class="toggle-switch" title="${off ? 'Switched off' : 'On'}"><input type="checkbox" ${off ? '' : 'checked'} onchange="setAvailability('${m.key}', this)"><span class="toggle-slider"></span></label>`;
            return `<div class="avail-row${off ? ' is-off' : ''}"><span class="avail-name">${escapeHtml(m.name)}</span>${control}</div>`;
        };
        document.getElementById('availGrid').innerHTML = DATA.modules.map(row).join('');
        document.getElementById('availFeatures').innerHTML = (DATA.features || []).map(row).join('');
    }

    // What switching off says, per Tickets feature (the modules share one sentence).
    const FEATURE_OFF_TEXT = {
        csat: 'No surveys are sent, the CSAT page and Request feedback button go, and old survey links say feedback is no longer being collected.',
        sla: 'Clocks, breach warnings and notifications, the SLA settings and sla.* workflow triggers stop. SLA calendars stay editable - web chat uses them for its opening hours.',
        'time-tracking': 'Recording time goes from every ticket, the REST API and the settings. Entries already logged are kept.',
        rota: 'The duty rota page and its settings go, the War Room bot stops answering who is on call, and project capacity stops counting rota shifts.'
    };

    async function setAvailability(key, box) {
        const m = DATA.modules.find(x => x.key === key) || (DATA.features || []).find(x => x.key === key);
        const enabled = box.checked;
        let sendMissed = false;
        if (!enabled) {
            const ok = await showConfirm({
                title: 'Switch off ' + m.name + '?',
                message: (FEATURE_OFF_TEXT[key] ? FEATURE_OFF_TEXT[key] + ' Nothing is deleted - switch it back on and it returns as it was.' : m.name + ' will disappear for everyone, including you: menus, buttons in other modules, the REST API, workflows and scheduled jobs. Nothing is deleted - switch it back on and it returns as it was.')
                    // A project's plan is made of task rows and belongs to Projects, so it stays (GH #217).
                    + (key === 'tasks' ? ' Project plans keep working inside Projects.' : ''),
                okLabel: 'Switch off', okClass: 'danger'
            });
            if (!ok) { box.checked = true; return; }
        } else if (key === 'sla') {
            // SLA back on: the one choice here. Tickets that crossed a warning or a
            // breach while it was off are either announced now, all together, or
            // recorded as announced and left quiet (the default - GH #217).
            sendMissed = await showConfirm({
                title: 'Send what was missed?',
                message: 'Some tickets may have passed an SLA warning or breach while SLA was off. Send those notifications and workflow triggers now, all at once, or skip them? Either way, everything from now on is sent as normal.',
                okLabel: 'Send', cancelLabel: 'Skip'
            });
        }
        const d = await (await fetch(API + 'save_module_availability.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ module_key: key, enabled, send_missed: sendMissed })
        })).json();
        if (!d.success) { showToast('Failed: ' + (d.error || ''), 'error'); box.checked = !enabled; return; }
        DATA.disabled = d.disabled;
        renderAvailability();
        renderSummary();
        if (document.getElementById('effAnalyst').value) loadEffective();
        showToast(enabled ? m.name + ' is on' : m.name + ' is switched off', 'success');
    }

    function renderSummary() {
        document.getElementById('summaryBody').innerHTML = DATA.modules.map(m => `
            <tr class="mod-row${isOff(m.key) ? ' is-off' : ''}" onclick="openModuleModal('${m.key}')">
                <td><strong>${escapeHtml(m.name)}</strong>${isOff(m.key) ? '<span class="off-tag">Switched off</span>' : ''}</td>
                <td>${pills(grantedBy(DATA.teams, m.key))}</td>
                <td>${pills(grantedBy(DATA.analysts, m.key))}</td>
            </tr>`).join('');
    }

    async function setMode(mode) {
        const d = await (await fetch(API + 'save_module_permission_mode.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ mode })
        })).json();
        if (d.success) {
            DATA.mode = d.mode;
            document.getElementById('strictExplainer').style.display = d.mode === 'least' ? 'block' : 'none';
            showToast('Conflict policy updated', 'success');
            if (document.getElementById('effAnalyst').value) loadEffective();
        } else showToast('Failed: ' + (d.error || ''), 'error');
    }

    function openModuleModal(key) {
        editingModule = key;
        const m = DATA.modules.find(x => x.key === key);
        document.getElementById('moduleModalTitle').textContent = 'Who can use ' + m.name + '?';
        // A module that offers Read only (#180) shows Full / Read only beside each grant.
        const offersRead = !!m.read_only;
        const rows = (arr, kind) => (arr.length ? arr.map(e => {
            const has = e.all_modules || (e.modules || []).includes(key);
            const note = e.all_modules ? ' <span class="all-note">(all modules)</span>' : '';
            const lvl = (e.levels && e.levels[key]) === 'read' ? 'read' : 'full';
            const levelSel = offersRead && !e.all_modules
                ? `<select class="lvl-select" data-kind="${kind}" data-id="${e.id}"><option value="full"${lvl === 'full' ? ' selected' : ''}>Full</option><option value="read"${lvl === 'read' ? ' selected' : ''}>Read only</option></select>`
                : '';
            return `<div class="chk-line"><label class="chk-row"><input type="checkbox" data-kind="${kind}" data-id="${e.id}" ${has ? 'checked' : ''} ${e.all_modules ? 'disabled' : ''}> ${escapeHtml(e.name)}${note}</label>${levelSel}</div>`;
        }).join('') : '<p class="pill-none">None</p>');
        document.getElementById('moduleModalBody').innerHTML =
            `<p style="color:var(--text-muted,#666);font-size:var(--font-size-md, 13px);margin:0 0 6px;">Tick the teams and analysts that can use <strong>${escapeHtml(m.name)}</strong>. Anyone with <em>all modules</em> always has access &mdash; flip that with the <strong>Access level</strong> toggles above.</p>
             ${offersRead ? '<p style="color:var(--text-muted,#666);font-size:var(--font-size-md, 13px);margin:0 0 6px;"><strong>Read only</strong> lets them see everything here - records, history, exports - and change nothing. A named approver can still approve.</p>' : ''}
             <h4>Teams</h4>${rows(DATA.teams, 'team')}
             <h4>Analysts</h4>${rows(DATA.analysts, 'analyst')}`;
        document.getElementById('moduleModal').classList.add('active');
    }
    function closeModuleModal() { document.getElementById('moduleModal').classList.remove('active'); }

    async function saveModuleModal() {
        const team_ids = [], analyst_ids = [], levels = { team: {}, analyst: {} };
        document.querySelectorAll('#moduleModalBody input[type=checkbox]:not([disabled])').forEach(c => {
            if (c.checked) (c.dataset.kind === 'team' ? team_ids : analyst_ids).push(parseInt(c.dataset.id));
        });
        document.querySelectorAll('#moduleModalBody .lvl-select').forEach(s => {
            levels[s.dataset.kind][s.dataset.id] = s.value;
        });
        const d = await (await fetch(API + 'save_module_grants.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ module_key: editingModule, team_ids, analyst_ids, levels })
        })).json();
        if (d.success) { closeModuleModal(); showToast('Saved', 'success'); loadData(); }
        else showToast('Failed: ' + (d.error || ''), 'error');
    }

    async function loadEffective() {
        const id = document.getElementById('effAnalyst').value;
        const box = document.getElementById('effResult');
        if (!id) { box.innerHTML = ''; return; }
        box.innerHTML = '<div class="eff-head">Loading…</div>';
        const d = await (await fetch(API + 'get_effective_module_access.php?analyst_id=' + id)).json();
        if (!d.success) { box.innerHTML = 'Failed: ' + escapeHtml(d.error || ''); return; }
        box.innerHTML =
            `<div class="eff-head">Conflict policy: <strong>${d.mode === 'least' ? 'Least permissive (strict)' : 'Most permissive'}</strong></div>` +
            '<table class="eff-table">' + d.modules.map(m =>
                `<tr><td>${escapeHtml(m.name)}</td><td>${m.allowed ? (m.level === 'read' ? '<span class="yes">&#10003; Read only</span>' : '<span class="yes">&#10003; Access</span>') : '<span class="no">&#10007; No access</span>'}</td><td class="reason">${escapeHtml(m.reason)}</td></tr>`
            ).join('') + '</table>';
    }

    // showToast() is the global helper from assets/js/toast.js (loaded via the
    // waffle menu in the shared header), so toasts honour the user's configured
    // position/animation and match every other module.

    function escapeHtml(str) { const d = document.createElement('div'); d.textContent = str || ''; return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;'); }

    loadData();
    </script>
    <script src="../../assets/js/mobile.js?v=98"></script>
</body>
</html>
