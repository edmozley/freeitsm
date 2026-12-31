<?php
/**
 * Problem Management -> Settings: the Statuses, Priorities and Problem AI tabs.
 *
 * Needs the problems module; each tab is shown only to analysts with its
 * capability (settings_manifest.php). Statuses and priorities are listed, added,
 * edited and deleted through api/problem-management/; the AI tab is the shared
 * AI provider panel for "Draft root cause" and "Detect problems".
 */
session_start();
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/ai_settings_panel.php';
require_once __DIR__ . '/../../includes/theme.php';
require_once __DIR__ . '/../../includes/timezone.php';
require_once __DIR__ . '/../../includes/i18n.php';
I18n::initFromSession();
Tz::init();

require_once __DIR__ . '/../../includes/settings_manifest.php';
requireModuleAccess('problems');

// RBAC Layer 2: only the tabs this analyst may see are rendered.
$settingsManifest = settingsManifestFor('problems');
$visibleTabs      = settingsVisibleTabs(connectToDatabase(), (int) $_SESSION['analyst_id'], $settingsManifest);
$activeTabId      = settingsFirstTabId($visibleTabs);

$current_page = 'settings';
$path_prefix = '../../';
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(class_exists('I18n') ? I18n::getLocale() : 'en'); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <script>window.translations = <?php echo json_encode(I18n::exportForJs(['common', 'problem-management']), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;</script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('problems', 'Settings')); ?></title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/theme.css?v=33">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/inbox.css?v=99">
    <style>
        /* Pin the shared accent to the module red so the tabs, Add buttons,
           toggles, modal primary button and focus rings read on-brand. */
        body { --accent: var(--pm-accent, #dc2626); --accent-hover: var(--pm-accent-hover, #b91c1c); }
        /* Same shell pattern as tickets/settings: header pinned, .container scrolls,
           full width (no max-width cap). */
        .settings-shell { display: flex; flex-direction: column; height: 100vh; }
        /* margin:0 is essential: inbox.css gives .container `margin:30px auto`, and auto
           left/right margins on a flex item suppress the default stretch — so the
           container would shrink to content width and centre (only obvious with few tabs). */
        .container { flex: 1 1 auto; min-height: 0; overflow-y: auto; max-width: none; width: 100%; margin: 0; padding: var(--space-6, 24px) var(--space-8, 32px) 40px; box-sizing: border-box; }
        .container > h1 { font-size: 1.5rem; margin: 0 0 18px; }
        .tab-content > p { margin-bottom: 14px; }
        .pms-swatch { display: inline-block; width: 14px; height: 14px; border-radius: 3px; vertical-align: middle; margin-right: 6px; }
        .tab-content .table-action-btn svg { width: 15px; height: 15px; }
    </style>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/mobile.css?v=216">
    <?php echo Tz::scriptTag(); ?>
    <script src="<?php echo BASE_URL; ?>assets/js/tz.js?v=5"></script>
</head>
<body data-mobile-page="settings">
    <div class="settings-shell">
    <?php include __DIR__ . '/../includes/header.php'; ?>

    <div class="container">
        <h1><?php echo htmlspecialchars(t('problem-management.interface_labels.problem_management_settings'), ENT_QUOTES, 'UTF-8'); ?></h1>

        <?php renderSettingsTabBar($visibleTabs, $activeTabId, 'pmsTab'); ?>

        <?php if (settingsTabVisible($visibleTabs, 'statuses')): ?>
        <div class="tab-content<?php echo $activeTabId === 'statuses' ? ' active' : ''; ?>" id="tab-statuses" data-capability="<?php echo capKey(Cap::PROBLEMS_STATUSES); ?>">
            <div class="section-header"><h2><?php echo htmlspecialchars(t('problem-management.interface_labels.statuses'), ENT_QUOTES, 'UTF-8'); ?></h2><button class="add-btn" onclick="pmsOpen('status')"><?php echo htmlspecialchars(t('problem-management.interface_labels.add'), ENT_QUOTES, 'UTF-8'); ?></button></div>
            <table><thead><tr><th><?php echo htmlspecialchars(t('problem-management.interface_labels.name'), ENT_QUOTES, 'UTF-8'); ?></th><th><?php echo htmlspecialchars(t('problem-management.interface_labels.closed'), ENT_QUOTES, 'UTF-8'); ?></th><th><?php echo htmlspecialchars(t('problem-management.interface_labels.default'), ENT_QUOTES, 'UTF-8'); ?></th><th><?php echo htmlspecialchars(t('problem-management.interface_labels.active'), ENT_QUOTES, 'UTF-8'); ?></th><th><?php echo htmlspecialchars(t('problem-management.interface_labels.actions'), ENT_QUOTES, 'UTF-8'); ?></th></tr></thead>
            <tbody id="pmsStatusRows"><tr><td colspan="5"><?php echo htmlspecialchars(t('problem-management.interface_labels.loading'), ENT_QUOTES, 'UTF-8'); ?></td></tr></tbody></table>
        </div>

        <?php endif; ?>

        <?php if (settingsTabVisible($visibleTabs, 'priorities')): ?>
        <div class="tab-content<?php echo $activeTabId === 'priorities' ? ' active' : ''; ?>" id="tab-priorities" data-capability="<?php echo capKey(Cap::PROBLEMS_PRIORITIES); ?>">
            <div class="section-header"><h2><?php echo htmlspecialchars(t('problem-management.interface_labels.priorities'), ENT_QUOTES, 'UTF-8'); ?></h2><button class="add-btn" onclick="pmsOpen('priority')"><?php echo htmlspecialchars(t('problem-management.interface_labels.add'), ENT_QUOTES, 'UTF-8'); ?></button></div>
            <table><thead><tr><th><?php echo htmlspecialchars(t('problem-management.interface_labels.name'), ENT_QUOTES, 'UTF-8'); ?></th><th><?php echo htmlspecialchars(t('problem-management.interface_labels.default'), ENT_QUOTES, 'UTF-8'); ?></th><th><?php echo htmlspecialchars(t('problem-management.interface_labels.active'), ENT_QUOTES, 'UTF-8'); ?></th><th><?php echo htmlspecialchars(t('problem-management.interface_labels.actions'), ENT_QUOTES, 'UTF-8'); ?></th></tr></thead>
            <tbody id="pmsPriorityRows"><tr><td colspan="4"><?php echo htmlspecialchars(t('problem-management.interface_labels.loading'), ENT_QUOTES, 'UTF-8'); ?></td></tr></tbody></table>
        </div>

        <?php endif; ?>

        <?php if (settingsTabVisible($visibleTabs, 'ai')): ?>
        <div class="tab-content<?php echo $activeTabId === 'ai' ? ' active' : ''; ?>" id="tab-ai" data-capability="<?php echo capKey(Cap::PROBLEMS_AI); ?>">
            <h2 style="margin-top:0;"><?php echo htmlspecialchars(t('problem-management.interface_labels.problem_ai'), ENT_QUOTES, 'UTF-8'); ?></h2>
            <p style="color:var(--text-muted, #555);"><?php echo htmlspecialchars(t('problem-management.interface_labels.used_by_draft_root_cause_and_detect_problems'), ENT_QUOTES, 'UTF-8'); ?></p>
            <?php renderAiSettingsPanel('problem_ai'); ?>
        </div>
        <?php endif; ?>
    </div>
    </div><!-- /.settings-shell -->

    <!-- Add/edit modal (shared .modal primitives) -->
    <div class="modal" id="pmsModal">
        <div class="modal-content" style="max-width: 440px;">
            <div class="modal-header" id="pmsModalTitle"><?php echo htmlspecialchars(t('problem-management.interface_labels.add'), ENT_QUOTES, 'UTF-8'); ?></div>
            <div class="modal-body">
                <input type="hidden" id="pmsId"><input type="hidden" id="pmsKind">
                <div class="form-group"><label><?php echo htmlspecialchars(t('problem-management.interface_labels.name_more'), ENT_QUOTES, 'UTF-8'); ?></label><input type="text" id="pmsName"></div>
                <div class="form-group"><label><?php echo htmlspecialchars(t('problem-management.interface_labels.colour'), ENT_QUOTES, 'UTF-8'); ?></label><input type="text" id="pmsColour" placeholder="#6a1b9a"></div>
                <div class="form-group" id="pmsClosedRow"><label><input type="checkbox" id="pmsClosed"> <?php echo htmlspecialchars(t('problem-management.interface_labels.counts_as_closed'), ENT_QUOTES, 'UTF-8'); ?></label></div>
                <div class="form-group"><label><input type="checkbox" id="pmsDefault"> <?php echo htmlspecialchars(t('problem-management.interface_labels.default'), ENT_QUOTES, 'UTF-8'); ?></label></div>
                <div class="form-group"><label><input type="checkbox" id="pmsActive" checked> <?php echo htmlspecialchars(t('problem-management.interface_labels.active'), ENT_QUOTES, 'UTF-8'); ?></label></div>
                <div class="form-group"><label><?php echo htmlspecialchars(t('problem-management.interface_labels.display_order'), ENT_QUOTES, 'UTF-8'); ?></label><input type="number" id="pmsOrder" value="0"></div>
            </div>
            <div class="modal-footer">
                <button class="btn btn-secondary" onclick="pmsClose()"><?php echo htmlspecialchars(t('problem-management.interface_labels.cancel'), ENT_QUOTES, 'UTF-8'); ?></button>
                <button class="btn btn-primary" onclick="pmsSave()"><?php echo htmlspecialchars(t('problem-management.interface_labels.save'), ENT_QUOTES, 'UTF-8'); ?></button>
            </div>
        </div>
    </div>

    <script src="<?php echo BASE_URL; ?>assets/js/toast.js"></script>
    <script src="<?php echo BASE_URL; ?>assets/js/confirm.js?v=7"></script>
    <script src="<?php echo BASE_URL; ?>assets/js/ai-settings.js?v=6"></script>
    <script>
    const PMS_API = '../../api/problem-management/';
    function pmsEsc(s){return String(s==null?'':s).replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));}
    const PMS_EDIT_SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>';
    const PMS_DEL_SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>';
    function pmsActions(kind, id){
        return `<button class="table-action-btn" title="${pmsEsc(window.t('problem-management.interface_labels.edit'))}" onclick='pmsEdit("${kind}",${id})'>${PMS_EDIT_SVG}</button>
                <button class="table-action-btn delete" title="${pmsEsc(window.t('problem-management.interface_labels.delete'))}" onclick="pmsDel('${kind}',${id})">${PMS_DEL_SVG}</button>`;
    }
    function pmsBadge(active){ return active==1 ? '<span class="status-badge status-active">' + pmsEsc(window.t('problem-management.interface_labels.active')) + '</span>' : '<span class="status-badge status-inactive">' + pmsEsc(window.t('problem-management.interface_labels.inactive')) + '</span>'; }
    function pmsTab(name){
        document.querySelectorAll('.tab').forEach(t=>t.classList.toggle('active', t.dataset.tab===name));
        document.querySelectorAll('.tab-content').forEach(c=>c.classList.remove('active'));
        document.getElementById('tab-'+name).classList.add('active');
    }
    let pmsStatuses=[], pmsPriorities=[];
    async function pmsLoad(){
        const s=await fetch(PMS_API+'get_problem_statuses.php?manage=1').then(r=>r.json());
        pmsStatuses = s.success? s.statuses:[];
        document.getElementById('pmsStatusRows').innerHTML = pmsStatuses.map(x=>`<tr>
            <td><span class="pms-swatch" style="background:${pmsEsc(x.colour||'#ccc')}"></span>${pmsEsc(x.name)}</td>
            <td>${x.is_closed==1?pmsEsc(window.t('problem-management.interface_labels.yes')):'—'}</td><td>${x.is_default==1?'★':''}</td><td>${pmsBadge(x.is_active)}</td>
            <td>${pmsActions('status',x.id)}</td></tr>`).join('') || '<tr><td colspan="5">' + pmsEsc(window.t('problem-management.interface_labels.none_yet')) + '</td></tr>';
        const p=await fetch(PMS_API+'get_problem_priorities.php?manage=1').then(r=>r.json());
        pmsPriorities = p.success? p.priorities:[];
        document.getElementById('pmsPriorityRows').innerHTML = pmsPriorities.map(x=>`<tr>
            <td><span class="pms-swatch" style="background:${pmsEsc(x.colour||'#ccc')}"></span>${pmsEsc(x.name)}</td>
            <td>${x.is_default==1?'★':''}</td><td>${pmsBadge(x.is_active)}</td>
            <td>${pmsActions('priority',x.id)}</td></tr>`).join('') || '<tr><td colspan="4">' + pmsEsc(window.t('problem-management.interface_labels.none_yet')) + '</td></tr>';
    }
    function pmsOpen(kind, row){
        document.getElementById('pmsKind').value=kind;
        document.getElementById('pmsId').value=row?row.id:'';
        document.getElementById('pmsModalTitle').textContent=window.t('problem-management.interface_labels.' + (row ? 'edit_' : 'add_') + kind);
        document.getElementById('pmsName').value=row?row.name:'';
        document.getElementById('pmsColour').value=row?(row.colour||''):'';
        document.getElementById('pmsClosed').checked=row?row.is_closed==1:false;
        document.getElementById('pmsDefault').checked=row?row.is_default==1:false;
        document.getElementById('pmsActive').checked=row?row.is_active==1:true;
        document.getElementById('pmsOrder').value=row?row.display_order:0;
        document.getElementById('pmsClosedRow').style.display = kind==='status'?'':'none';
        document.getElementById('pmsModal').classList.add('active');
    }
    function pmsEdit(kind,id){ const arr=kind==='status'?pmsStatuses:pmsPriorities; pmsOpen(kind, arr.find(x=>x.id==id)); }
    function pmsClose(){ document.getElementById('pmsModal').classList.remove('active'); }
    async function pmsSave(){
        const kind=document.getElementById('pmsKind').value;
        const payload={ id:document.getElementById('pmsId').value||0, name:document.getElementById('pmsName').value.trim(),
            colour:document.getElementById('pmsColour').value.trim(), is_default:document.getElementById('pmsDefault').checked?1:0,
            is_active:document.getElementById('pmsActive').checked?1:0, display_order:parseInt(document.getElementById('pmsOrder').value||'0',10) };
        if(kind==='status') payload.is_closed=document.getElementById('pmsClosed').checked?1:0;
        if(!payload.name){ showToast(window.t('problem-management.interface_labels.name_is_required'),'error'); return; }
        const url=kind==='status'?'save_problem_status.php':'save_problem_priority.php';
        const r=await fetch(PMS_API+url,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(payload)}).then(r=>r.json());
        if(r.success){ pmsClose(); showToast(window.t('problem-management.interface_labels.' + kind + '_saved'),'success'); pmsLoad(); } else showToast(r.error||window.t('problem-management.interface_labels.save_failed'),'error');
    }
    async function pmsDel(kind,id){
        const ok = await showConfirm({ title: window.t('problem-management.interface_labels.delete_' + kind), message: window.t('problem-management.interface_labels.this_cannot_be_undone'), okLabel: window.t('problem-management.interface_labels.delete'), okClass: 'danger' });
        if(!ok) return;
        const url=kind==='status'?'delete_problem_status.php':'delete_problem_priority.php';
        const r=await fetch(PMS_API+url,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id})}).then(r=>r.json());
        if(r.success){ showToast(window.t('problem-management.interface_labels.' + kind + '_deleted'),'success'); pmsLoad(); } else showToast(r.error||window.t('problem-management.interface_labels.delete_failed'),'error');
    }
    pmsLoad();
    </script>
</body>
    <script src="<?php echo BASE_URL; ?>assets/js/mobile.js?v=100"></script>
</html>
