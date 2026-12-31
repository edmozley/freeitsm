<?php
/**
 * Tasks Settings - Manage status / priority / tag lookups and module options
 */
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/i18n.php';
require_once '../../includes/theme.php';
require_once '../../includes/timezone.php';
I18n::initFromSession();
Tz::init();

if (!isset($_SESSION['analyst_id'])) {
    header('Location: ../../auth/login.php');
    exit;
}

require_once '../../includes/settings_manifest.php';
requireModuleAccess('tasks');

// RBAC Layer 2: only the tabs this analyst may see are rendered — a tab they lack is
// never emitted, so there is nothing to un-hide. Administrators hold everything.
$settingsManifest = settingsManifestFor('tasks');
$visibleTabs      = settingsVisibleTabs(connectToDatabase(), (int) $_SESSION['analyst_id'], $settingsManifest);
$activeTabId      = settingsFirstTabId($visibleTabs);

$analyst_name = $_SESSION['analyst_name'] ?? 'Analyst';
$current_page = 'settings';
$path_prefix = '../../';
$translationNamespaces = ['common', 'tasks'];
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('tasks', t('tasks.nav.settings'))); ?></title>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../../assets/css/tasks.css?v=68">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../../assets/js/tz.js?v=5"></script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <script src="../../assets/js/tasks-priority.js?v=1"></script>
    <script src="../../assets/js/company-overrides.js?v=1"></script>   <!-- GH #398: only the companies with their own setting -->
    <link rel="stylesheet" href="../../assets/css/company-overrides.css?v=1">
    <style>
        body { display: block; --accent: var(--tsk-accent, #7c3aed); }

        .container { height: calc(100vh - 48px); overflow-y: auto; max-width: none; margin: 0; padding: 30px; }

        /* Tasks-violet theme for tabs */
        .tab:hover { color: var(--tsk-accent, #7c3aed); }
        .tab.active { color: var(--tsk-accent, #7c3aed); border-bottom-color: var(--tsk-accent, #7c3aed); }

        .section-header h2 { margin: 0 0 var(--space-2, 8px); font-size: var(--font-size-2xl, 18px); color: var(--text, #333); }
        .section-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: var(--space-4, 16px); }

        .lookup-table { width: 100%; border-collapse: collapse; }
        .lookup-table th, .lookup-table td { padding: 10px var(--space-2, 8px); text-align: left; border-bottom: 1px solid var(--border-soft, #f0f0f0); font-size: var(--font-size-lg, 14px); }
        .lookup-table th { font-weight: 600; color: var(--text-muted, #666); background: var(--surface-2, #fafafa); }
        .badge-yes { display: inline-block; padding: 2px var(--space-2, 8px); border-radius: var(--radius-xl, 10px); background: #f3e8ff; color: #7e22ce; font-size: var(--font-size-xs, 11px); font-weight: 600; }
        .badge-no { color: var(--text-dim, #999); }
        /* Active/Inactive uses the shared .status-badge / .status-active / .status-inactive classes from inbox.css (canonical green/red). */
        .swatch { display: inline-block; width: 18px; height: 18px; border-radius: 3px; vertical-align: middle; border: 1px solid var(--border, #ddd); margin-right: 6px; }
        .action-btn { background: none; border: none; cursor: pointer; padding: var(--space-1, 4px); color: var(--text-muted, #666); }
        .action-btn:hover { color: var(--tsk-accent, #7c3aed); }
        .action-btn.delete:hover { color: var(--danger-accent, #c62828); }
        .actions-cell { white-space: nowrap; }
        .actions-cell .action-btn { display: inline-flex; vertical-align: middle; }
        .add-btn { background: var(--tsk-accent, #7c3aed); color: #fff; padding: var(--space-2, 8px) var(--space-4, 16px); border: none; border-radius: var(--radius-sm, 4px); font-size: var(--font-size-md, 13px); cursor: pointer; }
        .add-btn:hover { background: var(--tsk-accent-hover, #6d28d9); }

        /* Modal sizing — base modal / form CSS lives in inbox.css. */
        .modal-content { padding: var(--space-5, 20px); max-width: 500px; }
        .modal-header { padding: 0; border-bottom: none; margin-bottom: var(--space-5, 20px); font-size: var(--font-size-3xl, 20px); font-weight: 600; color: var(--text, #333); }
        .modal-actions { margin-top: var(--space-5, 20px); }
        .btn { padding: 10px var(--space-5, 20px); border-radius: var(--radius-sm, 4px); font-size: var(--font-size-lg, 14px); cursor: pointer; border: none; transition: all 0.2s; }
        .btn-primary { background: var(--tsk-accent, #7c3aed); color: #fff; }
        .btn-primary:hover { background: var(--tsk-accent-hover, #6d28d9); }
        .btn-secondary { background: var(--surface-3, #e0e0e0); color: var(--text, #333); }
        .btn-secondary:hover { background: var(--surface-hover, #bdbdbd); }

        /* Toast — dark pill, reads on both modes */
        .toast { position: fixed; bottom: 24px; left: 50%; transform: translateX(-50%); background: #333; color: #fff; padding: 10px 18px; border-radius: var(--radius-sm, 4px); font-size: var(--font-size-lg, 14px); opacity: 0; pointer-events: none; transition: opacity 0.3s; z-index: 1100; }
        .toast.show { opacity: 1; }
        .toast.toast-error { background: var(--danger-accent, #c62828); }

        /* Calendar span-mode options */
        .span-mode-options { display: flex; flex-direction: column; gap: 10px; max-width: 640px; }
        .span-mode-card { display: flex; gap: var(--space-3, 12px); padding: 14px var(--space-4, 16px); border: 1px solid var(--border, #ddd); border-radius: var(--radius-lg, 8px); cursor: pointer; transition: all 0.15s; }
        .span-mode-card:hover { border-color: var(--tsk-accent, #7c3aed); }
        .span-mode-card.selected { border-color: var(--tsk-accent, #7c3aed); background: #faf5ff; }
        .span-mode-card input { margin-top: 2px; accent-color: var(--tsk-accent, #7c3aed); width: 16px; height: 16px; cursor: pointer; }
        .span-mode-name { font-weight: 600; font-size: var(--font-size-lg, 14px); color: var(--text, #333); margin-bottom: 3px; }
        .span-mode-desc { font-size: var(--font-size-md, 13px); color: var(--text-muted, #777); line-height: 1.45; }

        /* Card field toggles */
        .card-field-options { display: flex; flex-direction: column; gap: 2px; max-width: 640px; }
        .card-field-row { display: flex; align-items: flex-start; gap: var(--space-3, 12px); padding: 11px 14px; border-radius: var(--radius-lg, 8px); cursor: pointer; transition: background 0.12s; }
        .card-field-row:hover { background: #faf5ff; }
        .card-field-row input { margin-top: 1px; accent-color: var(--tsk-accent, #7c3aed); width: 16px; height: 16px; cursor: pointer; flex-shrink: 0; }
        .card-field-row-static { cursor: default; }
        .card-field-row-static:hover { background: transparent; }
        .cp-options { display: flex; flex-wrap: wrap; gap: var(--space-2, 8px); margin-top: 10px; }
        .cp-option {
            display: inline-flex; align-items: center; gap: 6px;
            padding: 6px var(--space-3, 12px); border: 1px solid var(--border, #d5dbe1);
            border-radius: var(--radius-md, 6px); font-size: var(--font-size-md, 13px); cursor: pointer;
            background: var(--surface, #fff); transition: border-color .15s, background .15s;
        }
        .cp-option:hover { border-color: var(--tsk-accent, #7c3aed); }
        .cp-option:has(input:checked) { border-color: var(--tsk-accent, #7c3aed); background: #faf5ff; }
        .cp-option input { width: 14px; height: 14px; margin: 0; accent-color: var(--tsk-accent, #7c3aed); }
        .cp-preview-wrap { margin-top: 14px; }
        .cp-preview-label { font-size: var(--font-size-sm, 12px); color: var(--text-dim, #888); margin-bottom: 6px; }
        .cp-preview { background: var(--bg-subtle, #f4f5f7); border-radius: var(--radius-lg, 8px); padding: var(--space-3, 12px); max-width: 280px; }
        [data-theme-mode="dark"] .cp-option:has(input:checked) { background: #241b3d; }
        [data-theme-mode="dark"] .cp-preview { background: #1b1830; }
        .card-field-name { font-weight: 600; font-size: var(--font-size-lg, 14px); color: var(--text, #333); }
        .card-field-desc { font-size: var(--font-size-md, 13px); color: var(--text-dim, #888); margin-top: 2px; line-height: 1.4; }

        /* Dark-mode overrides for the pale-violet tints (yes-badge + selected/hover
           cards) — their light values differ from --tsk-accent-soft, so they stay
           hardcoded above and flip here to avoid glowing on the dark surface. */
        [data-theme-mode="dark"] .badge-yes { background: #2a2145; color: #c4b5fd; }
        [data-theme-mode="dark"] .span-mode-card.selected { background: #241b3d; }
        [data-theme-mode="dark"] .card-field-row:hover { background: #241b3d; }
    </style>
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=216">
</head>
<body data-mobile-page="settings">
    <?php include '../includes/header.php'; ?>

    <div class="container">
        <?php renderSettingsTabBar($visibleTabs, $activeTabId); ?>

        <!-- Statuses Tab -->
        <?php if (settingsTabVisible($visibleTabs, 'statuses')): ?>
        <div class="tab-content<?php echo $activeTabId === 'statuses' ? ' active' : ''; ?>" id="statuses-tab" data-capability="<?php echo capKey(Cap::TASKS_STATUSES); ?>">
            <div class="section-header">
                <h2><?php echo htmlspecialchars(t('tasks.settings.statuses_heading')); ?></h2>
                <button class="add-btn" onclick="openLookupModal('status')"><?php echo htmlspecialchars(t('tasks.settings.add')); ?></button>
            </div>
            <p style="color: var(--text-muted, #666); margin-bottom: var(--space-4, 16px);"><?php echo htmlspecialchars(t('tasks.settings.statuses_intro')); ?></p>
            <table class="lookup-table">
                <thead><tr>
                    <th><?php echo htmlspecialchars(t('tasks.settings.col_name')); ?></th>
                    <th><?php echo htmlspecialchars(t('tasks.settings.col_colour')); ?></th>
                    <th><?php echo htmlspecialchars(t('tasks.settings.col_closed')); ?></th>
                    <th><?php echo htmlspecialchars(t('tasks.settings.col_default')); ?></th>
                    <th><?php echo htmlspecialchars(t('tasks.settings.col_order')); ?></th>
                    <th><?php echo htmlspecialchars(t('tasks.settings.col_status')); ?></th>
                    <th><?php echo htmlspecialchars(t('tasks.settings.col_actions')); ?></th>
                </tr></thead>
                <tbody id="statuses-list"><tr><td colspan="7" style="text-align:center;"><?php echo htmlspecialchars(t('tasks.settings.loading')); ?></td></tr></tbody>
            </table>
            <!-- GH #495: which closed status one-click "complete" sets - the Work
                 view's Complete button and a subtask's tick box - so it no longer depends on the
                 order of the list above. -->
            <div class="card-field-row" style="display:block; margin-top: var(--space-5, 20px);">
                <label class="card-field-name" for="completeStatusId"><?php echo htmlspecialchars(t('tasks.settings.complete_status_name')); ?></label>
                <select id="completeStatusId" disabled onchange="saveCompleteStatus(this)" style="margin:6px 0;"></select>
                <div class="card-field-desc"><?php echo htmlspecialchars(t('tasks.settings.complete_status_desc')); ?></div>
            </div>
        </div>

        <!-- Priorities Tab -->
        <?php endif; ?>

        <?php if (settingsTabVisible($visibleTabs, 'priorities')): ?>
        <div class="tab-content<?php echo $activeTabId === 'priorities' ? ' active' : ''; ?>" id="priorities-tab" data-capability="<?php echo capKey(Cap::TASKS_PRIORITIES); ?>">
            <div class="section-header">
                <h2><?php echo htmlspecialchars(t('tasks.settings.priorities_heading')); ?></h2>
                <button class="add-btn" onclick="openLookupModal('priority')"><?php echo htmlspecialchars(t('tasks.settings.add')); ?></button>
            </div>
            <p style="color: var(--text-muted, #666); margin-bottom: var(--space-4, 16px);"><?php echo htmlspecialchars(t('tasks.settings.priorities_intro')); ?></p>
            <table class="lookup-table">
                <thead><tr>
                    <th><?php echo htmlspecialchars(t('tasks.settings.col_name')); ?></th>
                    <th><?php echo htmlspecialchars(t('tasks.settings.col_colour')); ?></th>
                    <th><?php echo htmlspecialchars(t('tasks.settings.col_default')); ?></th>
                    <th><?php echo htmlspecialchars(t('tasks.settings.col_order')); ?></th>
                    <th><?php echo htmlspecialchars(t('tasks.settings.col_status')); ?></th>
                    <th><?php echo htmlspecialchars(t('tasks.settings.col_actions')); ?></th>
                </tr></thead>
                <tbody id="priorities-list"><tr><td colspan="6" style="text-align:center;"><?php echo htmlspecialchars(t('tasks.settings.loading')); ?></td></tr></tbody>
            </table>
        </div>

        <!-- Calendar Tab -->
        <?php endif; ?>

        <?php if (settingsTabVisible($visibleTabs, 'calendar')): ?>
        <div class="tab-content<?php echo $activeTabId === 'calendar' ? ' active' : ''; ?>" id="calendar-tab" data-capability="<?php echo capKey(Cap::TASKS_CALENDAR); ?>">
            <div class="section-header">
                <h2><?php echo htmlspecialchars(t('tasks.settings.calendar_heading')); ?></h2>
            </div>
            <p style="color: var(--text-muted, #666); margin-bottom: var(--space-4, 16px);"><?php echo htmlspecialchars(t('tasks.settings.calendar_intro')); ?></p>
            <div class="span-mode-options">
                <label class="span-mode-card">
                    <input type="radio" name="spanMode" value="deadline" onchange="saveSpanMode(this.value)">
                    <div class="span-mode-body">
                        <div class="span-mode-name"><?php echo htmlspecialchars(t('tasks.settings.span_deadline_name')); ?></div>
                        <div class="span-mode-desc"><?php echo htmlspecialchars(t('tasks.settings.span_deadline_desc')); ?></div>
                    </div>
                </label>
                <label class="span-mode-card">
                    <input type="radio" name="spanMode" value="span" onchange="saveSpanMode(this.value)">
                    <div class="span-mode-body">
                        <div class="span-mode-name"><?php echo htmlspecialchars(t('tasks.settings.span_span_name')); ?></div>
                        <div class="span-mode-desc"><?php echo htmlspecialchars(t('tasks.settings.span_span_desc')); ?></div>
                    </div>
                </label>
                <label class="span-mode-card">
                    <input type="radio" name="spanMode" value="repeat" onchange="saveSpanMode(this.value)">
                    <div class="span-mode-body">
                        <div class="span-mode-name"><?php echo htmlspecialchars(t('tasks.settings.span_repeat_name')); ?></div>
                        <div class="span-mode-desc"><?php echo htmlspecialchars(t('tasks.settings.span_repeat_desc')); ?></div>
                    </div>
                </label>
            </div>
        </div>

        <?php endif; ?>

        <!-- Time Tab (GH #112) -->
        <?php if (settingsTabVisible($visibleTabs, 'time')): ?>
        <div class="tab-content<?php echo $activeTabId === 'time' ? ' active' : ''; ?>" id="time-tab" data-capability="<?php echo capKey(Cap::TASKS_TIME); ?>">
            <div class="section-header">
                <h2><?php echo htmlspecialchars(t('tasks.settings.time_heading')); ?></h2>
            </div>
            <p style="color: var(--text-muted, #666); margin-bottom: var(--space-4, 16px);"><?php echo htmlspecialchars(t('tasks.settings.time_desc')); ?></p>
            <div class="span-mode-options">
                <?php foreach ([
                    'both'     => 'tasks.settings.time_both',
                    'tasks'    => 'tasks.settings.time_tasks',
                    'subtasks' => 'tasks.settings.time_subtasks',
                    'off'      => 'tasks.settings.time_off',
                ] as $value => $labelKey): ?>
                <label class="span-mode-card">
                    <input type="radio" name="timeScope" value="<?php echo $value; ?>" onchange="saveTimeScope(this.value)">
                    <div class="span-mode-body">
                        <div class="span-mode-name"><?php echo htmlspecialchars(t($labelKey)); ?></div>
                    </div>
                </label>
                <?php endforeach; ?>
            </div>
            <!-- Said plainly, because "will this delete the hours my team logged?"
                 is the first thing anybody narrowing this will want to know. -->
            <p style="color: var(--text-muted, #666); margin-top: var(--space-4, 16px);"><?php echo htmlspecialchars(t('tasks.settings.time_note')); ?></p>
        </div>
        <?php endif; ?>

        <!-- Involved Tab — who else is on a task (GH #89) -->
        <?php if (settingsTabVisible($visibleTabs, 'involved')): ?>
        <div class="tab-content<?php echo $activeTabId === 'involved' ? ' active' : ''; ?>" id="involved-tab" data-capability="<?php echo capKey(Cap::TASKS_INVOLVED); ?>">
            <div class="section-header">
                <h2><?php echo htmlspecialchars(t('tasks.settings.involved_heading')); ?></h2>
            </div>
            <p style="color: var(--text-muted, #666); margin-bottom: var(--space-4, 16px);"><?php echo htmlspecialchars(t('tasks.settings.involved_desc')); ?></p>
            <label class="card-field-row">
                <input type="checkbox" id="collaboratorCompletion" onchange="saveCollaboratorCompletion(this.checked)">
                <div>
                    <div class="card-field-name"><?php echo htmlspecialchars(t('tasks.settings.involved_completion_name')); ?></div>
                    <div class="card-field-desc"><?php echo htmlspecialchars(t('tasks.settings.involved_completion_desc')); ?></div>
                </div>
            </label>
            <!-- Said plainly, because "does this stop me closing the task?" is the
                 first thing anybody switching it on will want to know. -->
            <p style="color: var(--text-muted, #666); margin-top: var(--space-4, 16px);"><?php echo htmlspecialchars(t('tasks.settings.involved_note')); ?></p>

            <!-- GH #441: a task waiting for an open task cannot be completed. Off by default. -->
            <h3 style="margin: 28px 0 6px;"><?php echo htmlspecialchars(t('tasks.settings.block_heading')); ?></h3>
            <label class="card-field-row">
                <input type="checkbox" id="blockCompletion" onchange="saveTasksBoolSetting('block_completion', this.checked)" disabled>
                <div>
                    <div class="card-field-name"><?php echo htmlspecialchars(t('tasks.settings.block_name')); ?></div>
                    <div class="card-field-desc"><?php echo htmlspecialchars(t('tasks.settings.block_desc')); ?></div>
                </div>
            </label>

            <!-- GH #218: the Contractor and Contact there pair. Saved on change, like the tick above. -->
            <h3 style="margin: 28px 0 6px;"><?php echo htmlspecialchars(t('tasks.settings.contractor_fields_heading')); ?></h3>
            <p style="color: var(--text-muted, #666); margin-bottom: var(--space-3, 12px);"><?php echo htmlspecialchars(t('tasks.settings.contractor_fields_desc')); ?></p>
            <select id="contractorFieldsDefault" class="settings-table-select" style="max-width: 320px;" disabled>
                <option value="1"><?php echo htmlspecialchars(t('tasks.settings.contractor_fields_show')); ?></option>
                <option value="0"><?php echo htmlspecialchars(t('tasks.settings.contractor_fields_hide')); ?></option>
            </select>
            <table class="settings-table" id="contractorFieldsCompanies" style="margin-top: 14px; max-width: 560px;" hidden>
                <thead><tr><th><?php echo htmlspecialchars(t('tasks.settings.contractor_fields_company')); ?></th><th><?php echo htmlspecialchars(t('tasks.settings.contractor_fields_heading')); ?></th></tr></thead>
                <tbody></tbody>
            </table>
        </div>
        <?php endif; ?>

        <!-- Checklists Tab — checklists on tasks (discussion #138) -->
        <?php if (settingsTabVisible($visibleTabs, 'checklists')): ?>
        <div class="tab-content<?php echo $activeTabId === 'checklists' ? ' active' : ''; ?>" id="checklists-tab" data-capability="<?php echo capKey(Cap::TASKS_CHECKLISTS); ?>">
            <div class="section-header">
                <h2><?php echo htmlspecialchars(t('tasks.settings.checklists_heading')); ?></h2>
            </div>
            <p style="color: var(--text-muted, #666); margin-bottom: var(--space-4, 16px);"><?php echo htmlspecialchars(t('tasks.settings.checklists_desc')); ?></p>
            <label class="card-field-row">
                <input type="checkbox" id="taskChecklistsEnabled" onchange="saveTaskChecklistsEnabled(this.checked)">
                <div>
                    <div class="card-field-name"><?php echo htmlspecialchars(t('tasks.settings.checklists_enabled_name')); ?></div>
                    <div class="card-field-desc"><?php echo htmlspecialchars(t('tasks.settings.checklists_enabled_desc')); ?></div>
                </div>
            </label>
            <!-- Said plainly, because "does this stop me completing a task?" and
                 "what happens if I switch it off again?" are the two questions. -->
            <p style="color: var(--text-muted, #666); margin-top: var(--space-4, 16px);"><?php echo htmlspecialchars(t('tasks.settings.checklists_note')); ?></p>

            <!-- Forms on tasks (GH #190): a task can need forms from the Forms module,
                 filled in for that occurrence and checked by the same completion gate. -->
            <label class="card-field-row" style="margin-top: var(--space-4, 16px);">
                <input type="checkbox" id="taskFormsEnabled" onchange="saveTaskFormsEnabled(this.checked)">
                <div>
                    <div class="card-field-name"><?php echo htmlspecialchars(t('tasks.settings.forms_enabled_name')); ?></div>
                    <div class="card-field-desc"><?php echo htmlspecialchars(t('tasks.settings.forms_enabled_desc')); ?></div>
                </div>
            </label>
            <label class="card-field-row" style="margin-top: var(--space-4, 16px);">
                <input type="checkbox" id="taskProceduresEnabled" onchange="saveTaskSwitch('procedures_enabled', this.checked)">
                <div>
                    <div class="card-field-name"><?php echo htmlspecialchars(t('tasks.settings.procedures_enabled_name')); ?></div>
                    <div class="card-field-desc"><?php echo htmlspecialchars(t('tasks.settings.procedures_enabled_desc')); ?></div>
                </div>
            </label>
        </div>
        <?php endif; ?>

        <!-- Evidence Tab — repeating task evidence (#181) -->
        <?php if (settingsTabVisible($visibleTabs, 'evidence')): ?>
        <div class="tab-content<?php echo $activeTabId === 'evidence' ? ' active' : ''; ?>" id="evidence-tab" data-capability="<?php echo capKey(Cap::TASKS_EVIDENCE); ?>">
            <div class="section-header">
                <h2><?php echo htmlspecialchars(t('tasks.settings.evidence_heading')); ?></h2>
            </div>
            <p style="color: var(--text-muted, #666); margin-bottom: var(--space-4, 16px);"><?php echo htmlspecialchars(t('tasks.settings.evidence_desc')); ?></p>
            <?php foreach ([
                ['evidence_completed_checklist', 'evidence_checklist', ['allow' => 'evidence_checklist_allow', 'refuse' => 'evidence_checklist_refuse']],
                ['evidence_delete_occurrence',   'evidence_delete',    ['allow' => 'evidence_delete_allow', 'refuse' => 'evidence_delete_refuse']],
                ['evidence_report_access',       'evidence_access',    ['anyone' => 'evidence_access_anyone', 'permission' => 'evidence_access_permission']],
                // GH #190 decision 5: open follow-ups at completion - allowed by default.
                ['evidence_open_followups',      'evidence_followups', ['allow' => 'evidence_followups_allow', 'warn' => 'evidence_followups_warn', 'block' => 'evidence_followups_block']],
            ] as [$evKey, $evLabel, $evOptions]): ?>
            <div class="card-field-row" style="display:block;">
                <label class="card-field-name" for="ev_<?php echo $evKey; ?>"><?php echo htmlspecialchars(t('tasks.settings.' . $evLabel . '_name')); ?></label>
                <select id="ev_<?php echo $evKey; ?>" class="ev-setting" data-key="<?php echo $evKey; ?>" disabled onchange="saveEvidenceSetting(this)" style="margin:6px 0;">
                    <?php foreach ($evOptions as $v => $k): ?>
                    <option value="<?php echo $v; ?>"><?php echo htmlspecialchars(t('tasks.settings.' . $k)); ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="card-field-desc"><?php echo htmlspecialchars(t('tasks.settings.' . $evLabel . '_desc')); ?></div>
            </div>
            <?php endforeach; ?>
            <div class="card-field-row" style="display:block;">
                <label class="card-field-name" for="ev_evidence_skip_status_id"><?php echo htmlspecialchars(t('tasks.settings.evidence_skip_status_name')); ?></label>
                <select id="ev_evidence_skip_status_id" class="ev-setting" data-key="evidence_skip_status_id" disabled onchange="saveEvidenceSetting(this)" style="margin:6px 0;"></select>
                <div class="card-field-desc"><?php echo htmlspecialchars(t('tasks.settings.evidence_skip_status_desc')); ?></div>
            </div>
        </div>
        <?php endif; ?>

        <!-- Card Tab -->
        <?php if (settingsTabVisible($visibleTabs, 'card')): ?>
        <div class="tab-content<?php echo $activeTabId === 'card' ? ' active' : ''; ?>" id="card-tab" data-capability="<?php echo capKey(Cap::TASKS_CARD); ?>">
            <div class="section-header">
                <h2><?php echo htmlspecialchars(t('tasks.settings.card_heading')); ?></h2>
            </div>
            <p style="color: var(--text-muted, #666); margin-bottom: var(--space-4, 16px);"><?php echo htmlspecialchars(t('tasks.settings.card_intro')); ?></p>
            <div class="card-field-options">
                <!-- Priority is a placement, not a tick (discussion #108 asked to
                     choose how it reads, not just whether it shows). The options are
                     generated from PRIORITY_STYLES so the form cannot offer a value
                     the server will refuse to store. -->
                <div class="card-field-row card-field-row-static">
                    <div style="width:100%">
                        <div class="card-field-name"><?php echo htmlspecialchars(t('tasks.settings.card_priority_name')); ?></div>
                        <div class="card-field-desc"><?php echo htmlspecialchars(t('tasks.settings.card_priority_desc')); ?></div>
                        <div class="cp-options" data-field="priority">
                            <?php foreach (['off', 'dot', 'pill', 'border'] as $cpStyle): ?>
                            <label class="cp-option">
                                <input type="radio" name="cp_priority"
                                       value="<?php echo htmlspecialchars($cpStyle); ?>"
                                       onchange="saveCardFields()">
                                <span><?php echo htmlspecialchars(t('tasks.settings.card_priority_style.' . $cpStyle)); ?></span>
                            </label>
                            <?php endforeach; ?>
                        </div>
                        <div class="cp-preview-wrap">
                            <div class="cp-preview-label"><?php echo htmlspecialchars(t('tasks.settings.card_preview')); ?></div>
                            <div class="cp-preview" id="cpPreview"></div>
                        </div>
                    </div>
                </div>
                <label class="card-field-row">
                    <input type="checkbox" data-field="assignee" onchange="saveCardFields()">
                    <div>
                        <div class="card-field-name"><?php echo htmlspecialchars(t('tasks.settings.card_assignee_name')); ?></div>
                        <div class="card-field-desc"><?php echo htmlspecialchars(t('tasks.settings.card_assignee_desc')); ?></div>
                    </div>
                </label>
                <label class="card-field-row">
                    <input type="checkbox" data-field="team" onchange="saveCardFields()">
                    <div>
                        <div class="card-field-name"><?php echo htmlspecialchars(t('tasks.settings.card_team_name')); ?></div>
                        <div class="card-field-desc"><?php echo htmlspecialchars(t('tasks.settings.card_team_desc')); ?></div>
                    </div>
                </label>
                <label class="card-field-row">
                    <input type="checkbox" data-field="start_date" onchange="saveCardFields()">
                    <div>
                        <div class="card-field-name"><?php echo htmlspecialchars(t('tasks.settings.card_start_name')); ?></div>
                        <div class="card-field-desc"><?php echo htmlspecialchars(t('tasks.settings.card_start_desc')); ?></div>
                    </div>
                </label>
                <label class="card-field-row">
                    <input type="checkbox" data-field="due_date" onchange="saveCardFields()">
                    <div>
                        <div class="card-field-name"><?php echo htmlspecialchars(t('tasks.settings.card_due_name')); ?></div>
                        <div class="card-field-desc"><?php echo htmlspecialchars(t('tasks.settings.card_due_desc')); ?></div>
                    </div>
                </label>
                <label class="card-field-row">
                    <input type="checkbox" data-field="description" onchange="saveCardFields()">
                    <div>
                        <div class="card-field-name"><?php echo htmlspecialchars(t('tasks.settings.card_desc_name')); ?></div>
                        <div class="card-field-desc"><?php echo htmlspecialchars(t('tasks.settings.card_desc_desc')); ?></div>
                    </div>
                </label>
                <label class="card-field-row">
                    <input type="checkbox" data-field="subtasks" onchange="saveCardFields()">
                    <div>
                        <div class="card-field-name"><?php echo htmlspecialchars(t('tasks.settings.card_subtasks_name')); ?></div>
                        <div class="card-field-desc"><?php echo htmlspecialchars(t('tasks.settings.card_subtasks_desc')); ?></div>
                    </div>
                </label>
                <label class="card-field-row">
                    <input type="checkbox" data-field="links" onchange="saveCardFields()">
                    <div>
                        <div class="card-field-name"><?php echo htmlspecialchars(t('tasks.settings.card_links_name')); ?></div>
                        <div class="card-field-desc"><?php echo htmlspecialchars(t('tasks.settings.card_links_desc')); ?></div>
                    </div>
                </label>
            </div>
        </div>

        <?php endif; ?>

        <!-- Archive Tab (GH #442) -->
        <?php if (settingsTabVisible($visibleTabs, 'archive')): ?>
        <div class="tab-content<?php echo $activeTabId === 'archive' ? ' active' : ''; ?>" id="archive-tab" data-capability="<?php echo capKey(Cap::TASKS_ARCHIVE); ?>">
            <div class="section-header">
                <h2><?php echo htmlspecialchars(t('tasks.settings.archive_heading')); ?></h2>
            </div>
            <p style="color: var(--text-muted, #666); margin-bottom: var(--space-4, 16px);"><?php echo htmlspecialchars(t('tasks.settings.archive_intro')); ?></p>
            <div class="card-field-row" style="display:block;">
                <label class="card-field-name" for="archiveAfterDays"><?php echo htmlspecialchars(t('tasks.settings.archive_after_name')); ?></label>
                <select id="archiveAfterDays" disabled onchange="saveArchiveAfterDays(this)" style="margin:6px 0;">
                    <option value="0"><?php echo htmlspecialchars(t('tasks.settings.archive_never')); ?></option>
                    <?php foreach ([7, 14, 30, 60, 90, 180, 365] as $__d): ?>
                    <option value="<?php echo $__d; ?>"><?php echo htmlspecialchars(t('tasks.settings.archive_days', ['days' => $__d])); ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="card-field-desc"><?php echo htmlspecialchars(t('tasks.settings.archive_after_desc')); ?></div>
            </div>
            <?php /* GH #460 */ ?>
            <div class="card-field-row" style="display:block;">
                <label class="card-field-name" for="hideDoneColumns"><?php echo htmlspecialchars(t('tasks.settings.hide_done_columns_name')); ?></label>
                <select id="hideDoneColumns" disabled onchange="saveHideDoneColumns(this)" style="margin:6px 0;">
                    <option value="keep"><?php echo htmlspecialchars(t('tasks.settings.hide_done_columns_keep')); ?></option>
                    <option value="drop"><?php echo htmlspecialchars(t('tasks.settings.hide_done_columns_drop')); ?></option>
                </select>
                <div class="card-field-desc"><?php echo htmlspecialchars(t('tasks.settings.hide_done_columns_desc')); ?></div>
            </div>
        </div>
        <?php endif; ?>

        <!-- Tags Tab -->

        <?php if (settingsTabVisible($visibleTabs, 'tags')): ?>
        <div class="tab-content<?php echo $activeTabId === 'tags' ? ' active' : ''; ?>" id="tags-tab" data-capability="<?php echo capKey(Cap::TASKS_TAGS); ?>">
            <div class="settings-group">
                <div class="section-header">
                    <h3><?php echo htmlspecialchars(t('tasks.settings.tags_heading')); ?></h3>
                    <button class="add-btn" onclick="openLookupModal('tag')"><?php echo htmlspecialchars(t('tasks.settings.add')); ?></button>
                </div>
                <p style="color: var(--text-muted, #666); margin-bottom: 14px;"><?php echo htmlspecialchars(t('tasks.settings.tags_intro')); ?></p>
                <table class="lookup-table">
                    <thead><tr>
                        <th><?php echo htmlspecialchars(t('tasks.settings.col_name')); ?></th>
                        <th><?php echo htmlspecialchars(t('tasks.settings.col_colour')); ?></th>
                        <th><?php echo htmlspecialchars(t('tasks.settings.col_order')); ?></th>
                        <th><?php echo htmlspecialchars(t('tasks.settings.col_actions')); ?></th>
                    </tr></thead>
                    <tbody id="tags-list"><tr><td colspan="4" style="text-align:center;"><?php echo htmlspecialchars(t('tasks.settings.loading')); ?></td></tr></tbody>
                </table>
            </div>

            <div class="settings-group">
                <h3><?php echo htmlspecialchars(t('tasks.settings.tags_display_heading')); ?></h3>
                <div class="card-field-options">
                    <label class="card-field-row">
                        <input type="checkbox" data-tagsetting="allow_create" onchange="saveTagSettings()">
                        <div>
                            <div class="card-field-name"><?php echo htmlspecialchars(t('tasks.settings.tag_allow_create_name')); ?></div>
                            <div class="card-field-desc"><?php echo htmlspecialchars(t('tasks.settings.tag_allow_create_desc')); ?></div>
                        </div>
                    </label>
                    <label class="card-field-row">
                        <input type="checkbox" data-tagsetting="surface_card" onchange="saveTagSettings()">
                        <div>
                            <div class="card-field-name"><?php echo htmlspecialchars(t('tasks.settings.tag_surface_card_name')); ?></div>
                            <div class="card-field-desc"><?php echo htmlspecialchars(t('tasks.settings.tag_surface_card_desc')); ?></div>
                        </div>
                    </label>
                    <label class="card-field-row">
                        <input type="checkbox" data-tagsetting="surface_filter" onchange="saveTagSettings()">
                        <div>
                            <div class="card-field-name"><?php echo htmlspecialchars(t('tasks.settings.tag_surface_filter_name')); ?></div>
                            <div class="card-field-desc"><?php echo htmlspecialchars(t('tasks.settings.tag_surface_filter_desc')); ?></div>
                        </div>
                    </label>
                    <label class="card-field-row">
                        <input type="checkbox" data-tagsetting="surface_search" onchange="saveTagSettings()">
                        <div>
                            <div class="card-field-name"><?php echo htmlspecialchars(t('tasks.settings.tag_surface_search_name')); ?></div>
                            <div class="card-field-desc"><?php echo htmlspecialchars(t('tasks.settings.tag_surface_search_desc')); ?></div>
                        </div>
                    </label>
                    <label class="card-field-row">
                        <input type="checkbox" data-tagsetting="surface_calendar" onchange="saveTagSettings()">
                        <div>
                            <div class="card-field-name"><?php echo htmlspecialchars(t('tasks.settings.tag_surface_calendar_name')); ?></div>
                            <div class="card-field-desc"><?php echo htmlspecialchars(t('tasks.settings.tag_surface_calendar_desc')); ?></div>
                        </div>
                    </label>
                </div>
            </div>
        </div>

        <!-- Left panel tab — per-analyst preference -->
        <?php endif; ?>

        <!-- Left panel — a per-analyst display preference; declares no capability. -->
        <div class="tab-content<?php echo $activeTabId === 'left-panel' ? ' active' : ''; ?>" id="left-panel-tab" data-capability="none">
            <div class="settings-group">
                <div class="section-header">
                    <h3><?php echo htmlspecialchars(t('common.left_panel.tab')); ?></h3>
                </div>
                <p style="color: var(--text-muted, #666); margin-bottom: 14px;"><?php echo htmlspecialchars(t('tasks.settings.left_panel_intro')); ?></p>
                <form id="leftPanelForm" autocomplete="off" onsubmit="event.preventDefault();">
                    <label style="display: block; margin-bottom: 10px; font-weight: 500; color: var(--text, #333);"><?php echo htmlspecialchars(t('common.left_panel.visibility')); ?></label>
                    <label style="display: block; padding: 10px 14px; border: 1px solid var(--border, #ddd); border-radius: var(--radius-md, 6px); margin-bottom: var(--space-2, 8px); cursor: pointer;">
                        <input type="radio" name="tasksSidebarMode" value="always" onchange="saveSidebarMode(this.value)">
                        <strong><?php echo htmlspecialchars(t('common.left_panel.always')); ?></strong>
                        <span style="display: block; font-size: var(--font-size-sm, 12px); color: var(--text-muted, #777); margin-top: var(--space-1, 4px); margin-left: 22px;">
                            <?php echo htmlspecialchars(t('tasks.settings.left_panel_always_desc')); ?>
                        </span>
                    </label>
                    <label style="display: block; padding: 10px 14px; border: 1px solid var(--border, #ddd); border-radius: var(--radius-md, 6px); cursor: pointer;">
                        <input type="radio" name="tasksSidebarMode" value="hover" onchange="saveSidebarMode(this.value)">
                        <strong><?php echo htmlspecialchars(t('common.left_panel.hover')); ?></strong>
                        <span style="display: block; font-size: var(--font-size-sm, 12px); color: var(--text-muted, #777); margin-top: var(--space-1, 4px); margin-left: 22px;">
                            <?php echo htmlspecialchars(t('tasks.settings.left_panel_hover_desc')); ?>
                        </span>
                    </label>
                </form>
            </div>
        </div>
    </div>

    <!-- Lookup edit modal -->
    <div class="modal" id="lookupModal">
        <div class="modal-content">
            <div class="modal-header" id="lookupModalTitle"></div>
            <form id="lookupForm" autocomplete="off">
                <input type="hidden" id="lookupItemKind">
                <input type="hidden" id="lookupItemId">

                <div class="form-group">
                    <label for="lookupItemName"><?php echo htmlspecialchars(t('tasks.settings.modal_name')); ?></label>
                    <input type="text" id="lookupItemName" autocomplete="off" required>
                </div>

                <div class="form-group">
                    <label for="lookupItemColour"><?php echo htmlspecialchars(t('tasks.settings.modal_colour')); ?></label>
                    <input type="color" id="lookupItemColour" value="#9333ea" style="width: 60px; height: 32px; padding: 2px;">
                    <span class="help"><?php echo htmlspecialchars(t('tasks.settings.modal_colour_help')); ?></span>
                </div>

                <div class="form-group" id="lookupItemClosedGroup" style="display: none;">
                    <label><input type="checkbox" id="lookupItemClosed"> <?php echo htmlspecialchars(t('tasks.settings.modal_closed')); ?></label>
                    <span class="help"><?php echo htmlspecialchars(t('tasks.settings.modal_closed_help')); ?></span>
                </div>

                <div class="form-group" id="lookupItemDefaultGroup">
                    <label><input type="checkbox" id="lookupItemDefault"> <?php echo htmlspecialchars(t('tasks.settings.modal_default')); ?></label>
                    <span class="help"><?php echo htmlspecialchars(t('tasks.settings.modal_default_help')); ?></span>
                </div>

                <div class="form-group">
                    <label for="lookupItemOrder"><?php echo htmlspecialchars(t('tasks.settings.modal_order')); ?></label>
                    <input type="number" id="lookupItemOrder" value="0">
                </div>

                <div class="form-group" id="lookupItemActiveGroup">
                    <label class="toggle-label">
                        <span class="toggle-switch">
                            <input type="checkbox" id="lookupItemActive" checked>
                            <span class="toggle-slider"></span>
                        </span>
                        <?php echo htmlspecialchars(t('tasks.settings.modal_active')); ?>
                    </label>
                </div>

                <div class="modal-actions">
                    <button type="button" class="btn btn-secondary" onclick="closeLookupModal()"><?php echo htmlspecialchars(t('tasks.settings.modal_cancel')); ?></button>
                    <button type="submit" class="btn btn-primary"><?php echo htmlspecialchars(t('tasks.settings.modal_save')); ?></button>
                </div>
            </form>
        </div>
    </div>


    <script>
        const API_BASE = '../../api/tasks/';

        function switchTab(tab) {
            document.querySelectorAll('.tab').forEach(t => t.classList.remove('active'));
            const btn = document.querySelector('.tab[data-tab="' + tab + '"]');
            if (btn) btn.classList.add('active');
            document.querySelectorAll('.tab-content').forEach(c => c.classList.remove('active'));
            document.getElementById(tab + '-tab').classList.add('active');
            if (tab === 'left-panel') loadSidebarMode();
        }

        // --- Left panel preference ------------------------------------
        // 'always' vs 'hover', stored per-analyst via user_preferences.
        // header.php reads the same key on every tasks page and toggles
        // .sidebar-hover on .tasks-container. Also editable under
        // System → Preferences.
        const SIDEBAR_MODE_KEY = 'tasks_sidebar_mode';
        let sidebarModeLoaded = false;
        async function loadSidebarMode() {
            if (sidebarModeLoaded) return;
            sidebarModeLoaded = true;
            try {
                const r = await fetch('../../api/system/get_user_preference.php?key=' + encodeURIComponent(SIDEBAR_MODE_KEY), { credentials: 'same-origin' });
                const d = await r.json();
                const mode = (d.success && (d.value === 'always' || d.value === 'hover')) ? d.value : 'always';
                document.querySelectorAll('input[name="tasksSidebarMode"]').forEach(i => { i.checked = (i.value === mode); });
            } catch (e) {
                const first = document.querySelector('input[name="tasksSidebarMode"][value="always"]');
                if (first) first.checked = true;
            }
        }
        async function saveSidebarMode(value) {
            if (value !== 'always' && value !== 'hover') return;
            try {
                const r = await fetch('../../api/system/set_user_preference.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ key: SIDEBAR_MODE_KEY, value: value })
                });
                const d = await r.json();
                if (d.success) showToast(t('tasks.toast.saved'), 'success');
            } catch (e) { /* no-op */ }
        }

        const LOOKUP_KINDS = {
            'status':   { get: 'get_task_statuses.php',   save: 'save_task_status.php',   del: 'delete_task_status.php',   listKey: 'statuses',   tableId: 'statuses-list',   colspan: 7, hasClosed: true,  hasDefault: true,  hasActive: true  },
            'priority': { get: 'get_task_priorities.php', save: 'save_task_priority.php', del: 'delete_task_priority.php', listKey: 'priorities', tableId: 'priorities-list', colspan: 6, hasClosed: false, hasDefault: true,  hasActive: true  },
            'tag':      { get: 'get_task_tags.php',       save: 'save_task_tag.php',      del: 'delete_task_tag.php',      listKey: 'tags',       tableId: 'tags-list',      colspan: 4, hasClosed: false, hasDefault: false, hasActive: false }
        };

        const lookupCache = { status: [], priority: [], tag: [] };

        // Localised display name for a lookup kind
        function kindLabel(kind) { return t('tasks.settings.kind_' + kind); }

        document.addEventListener('DOMContentLoaded', () => {
            for (const kind of Object.keys(LOOKUP_KINDS)) loadLookup(kind);
            loadSpanMode();
            loadTimeScope();
            loadCollaboratorCompletion();
            loadBlockCompletion();   // GH #441
            loadTaskChecklistsEnabled();
            loadEvidenceSettings();
            loadCompleteStatus();
            loadCardFields();
            loadTagSettings();
            loadArchiveAfterDays();
            const tabFromHash = location.hash.replace('#', '');
            if (['calendar', 'time', 'involved', 'checklists', 'evidence', 'card', 'archive', 'tags'].includes(tabFromHash)) switchTab(tabFromHash);
        });

        // Repeating task evidence (#181). Disabled until loaded - a select that
        // shows its first option before the saved value arrives reads as the
        // saved value, and one careless click would then save it.
        async function loadEvidenceSettings() {
            const boxes = document.querySelectorAll('.ev-setting');
            if (!boxes.length) return;
            try {
                const data = await fetch(API_BASE + 'get_settings.php').then(r => r.json());
                if (!data.success) return;
                const s = data.settings;
                const skip = document.getElementById('ev_evidence_skip_status_id');
                const effective = (s.evidence_closed_statuses || []).find(x => Number(x.id) === Number(s.evidence_skip_status_effective));
                skip.innerHTML = `<option value="">${escapeHtml(t('tasks.settings.evidence_skip_status_auto', { name: effective ? effective.name : '-' }))}</option>`
                    + (s.evidence_closed_statuses || []).map(x => `<option value="${Number(x.id)}">${escapeHtml(x.name)}</option>`).join('');
                boxes.forEach(b => { b.value = String(s[b.dataset.key] ?? ''); b.disabled = false; });
            } catch (e) { console.error(e); }
        }

        async function saveEvidenceSetting(box) {
            try {
                const res = await fetch(API_BASE + 'save_settings.php', {
                    method: 'POST', headers: {'Content-Type': 'application/json'},
                    body: JSON.stringify({ settings: { [box.dataset.key]: box.value } })
                });
                const data = await res.json();
                if (data.success) showToast(t('tasks.toast.saved'), 'success');
                else showToast(data.error || t('tasks.toast.save_failed'), 'error');
            } catch (e) { showToast(t('tasks.toast.save_failed'), 'error'); }
        }

        // GH #442: when done tasks archive themselves. Disabled until loaded, like the evidence boxes.
        async function loadArchiveAfterDays() {
            const box = document.getElementById('archiveAfterDays');
            if (!box) return;
            try {
                const data = await fetch(API_BASE + 'get_settings.php').then(r => r.json());
                if (!data.success) return;
                const v = String(data.settings.archive_after_days ?? '30');
                // A value set elsewhere (the API, an older release) that is not in the list is still shown.
                if (![...box.options].some(o => o.value === v)) box.add(new Option(t('tasks.settings.archive_days', { days: v }), v));
                box.value = v;
                box.disabled = false;
                // GH #460: same tab, same load.
                const cols = document.getElementById('hideDoneColumns');
                if (cols) { cols.value = data.settings.hide_done_columns === 'drop' ? 'drop' : 'keep'; cols.disabled = false; }
            } catch (e) { console.error(e); }
        }
        function saveArchiveAfterDays(box) { saveEvidenceSetting({ dataset: { key: 'archive_after_days' }, value: box.value }); }
        function saveHideDoneColumns(box) { saveEvidenceSetting({ dataset: { key: 'hide_done_columns' }, value: box.value }); }   // GH #460

        // ── Tag display settings ──
        const TAG_SETTINGS = ['allow_create', 'surface_card', 'surface_filter',
                              'surface_search', 'surface_calendar'];

        async function loadTagSettings() {
            try {
                const data = await fetch(API_BASE + 'get_settings.php').then(r => r.json());
                const ts = (data.success && data.settings.tag_settings) || {};
                TAG_SETTINGS.forEach(f => {
                    const cb = document.querySelector(`input[data-tagsetting="${f}"]`);
                    if (cb) cb.checked = !!ts[f];
                });
            } catch (e) { console.error(e); }
        }

        async function saveTagSettings() {
            const ts = {};
            TAG_SETTINGS.forEach(f => {
                const cb = document.querySelector(`input[data-tagsetting="${f}"]`);
                ts[f] = (cb && cb.checked) ? 1 : 0;
            });
            try {
                const res = await fetch(API_BASE + 'save_settings.php', {
                    method: 'POST', headers: {'Content-Type': 'application/json'},
                    body: JSON.stringify({ settings: { tag_settings: ts } })
                });
                const data = await res.json();
                if (data.success) showToast(t('tasks.toast.saved'), 'success');
                else showToast(data.error || t('tasks.toast.save_failed'), 'error');
            } catch (e) { showToast(t('tasks.toast.save_failed'), 'error'); }
        }

        // ── Calendar span mode ──
        async function loadSpanMode() {
            try {
                const data = await fetch(API_BASE + 'get_settings.php').then(r => r.json());
                const mode = (data.success && data.settings.calendar_span_mode) || 'deadline';
                const radio = document.querySelector(`input[name="spanMode"][value="${mode}"]`);
                if (radio) radio.checked = true;
            } catch (e) { console.error(e); }
            markSelectedCard();
        }

        async function saveSpanMode(value) {
            markSelectedCard();
            try {
                const res = await fetch(API_BASE + 'save_settings.php', {
                    method: 'POST', headers: {'Content-Type': 'application/json'},
                    body: JSON.stringify({ settings: { calendar_span_mode: value } })
                });
                const data = await res.json();
                if (data.success) showToast(t('tasks.toast.saved'), 'success');
                else showToast(data.error || t('tasks.toast.save_failed'), 'error');
            } catch (e) { showToast(t('tasks.toast.save_failed'), 'error'); }
        }

        function markSelectedCard() {
            document.querySelectorAll('.span-mode-card').forEach(card => {
                card.classList.toggle('selected', card.querySelector('input').checked);
            });
        }

        // ── Where time is recorded (GH #112) ──
        async function loadTimeScope() {
            try {
                const data = await fetch(API_BASE + 'get_settings.php').then(r => r.json());
                const scope = (data.success && data.settings.time_scope) || 'both';
                const radio = document.querySelector(`input[name="timeScope"][value="${scope}"]`);
                if (radio) radio.checked = true;
            } catch (e) { console.error(e); }
            markSelectedCard();
        }

        async function saveTimeScope(value) {
            markSelectedCard();
            try {
                const res = await fetch(API_BASE + 'save_settings.php', {
                    method: 'POST', headers: {'Content-Type': 'application/json'},
                    body: JSON.stringify({ settings: { time_scope: value } })
                });
                const data = await res.json();
                if (data.success) showToast(t('tasks.toast.saved'), 'success');
                else showToast(data.error || t('tasks.toast.save_failed'), 'error');
            } catch (e) { showToast(t('tasks.toast.save_failed'), 'error'); }
        }

        // ── Who else is on a task (GH #89) ──
        // ⚠️ An unloaded checkbox looks EXACTLY like an unticked one, and Save
        // would then write the guess back as fact. So the box starts disabled and
        // is only enabled once a real value has come back; a failed fetch leaves
        // it disabled rather than showing a confident "off".
        async function loadCollaboratorCompletion() {
            const box = document.getElementById('collaboratorCompletion');
            if (!box) return;
            box.disabled = true;
            try {
                const data = await fetch(API_BASE + 'get_settings.php').then(r => r.json());
                if (!data.success) return;
                box.checked  = String(data.settings.collaborator_completion || '0') === '1';
                box.disabled = false;
            } catch (e) { console.error(e); }
        }

        // Checklists on tasks (discussion #138). Same disabled-until-loaded rule
        // as the per-person tick above, for the same reason.
        async function loadTaskChecklistsEnabled() {
            const box = document.getElementById('taskChecklistsEnabled');
            if (!box) return;
            box.disabled = true;
            try {
                const data = await fetch(API_BASE + 'get_settings.php').then(r => r.json());
                if (!data.success) return;
                box.checked  = String(data.settings.checklists_enabled || '0') === '1';
                box.disabled = false;
                const forms = document.getElementById('taskFormsEnabled');
                if (forms) forms.checked = String(data.settings.forms_enabled || '0') === '1';
                const procs = document.getElementById('taskProceduresEnabled');
                if (procs) procs.checked = String(data.settings.procedures_enabled || '0') === '1';
            } catch (e) { console.error(e); }
        }

        async function saveTaskChecklistsEnabled(on) {
            try {
                const res = await fetch(API_BASE + 'save_settings.php', {
                    method: 'POST', headers: {'Content-Type': 'application/json'},
                    body: JSON.stringify({ settings: { checklists_enabled: on ? '1' : '0' } })
                });
                const data = await res.json();
                if (data.success) showToast(t('tasks.toast.saved'), 'success');
                else showToast(data.error || t('tasks.toast.save_failed'), 'error');
            } catch (e) { showToast(t('tasks.toast.save_failed'), 'error'); }
        }

        /** One of the Checklists tab's on/off switches (GH #190), saved on its own. */
        async function saveTaskSwitch(key, on) {
            try {
                const res = await fetch(API_BASE + 'save_settings.php', {
                    method: 'POST', headers: {'Content-Type': 'application/json'},
                    body: JSON.stringify({ settings: { [key]: on ? '1' : '0' } })
                });
                const data = await res.json();
                if (data.success) showToast(t('tasks.toast.saved'), 'success');
                else showToast(data.error || t('tasks.toast.save_failed'), 'error');
            } catch (e) { showToast(t('tasks.toast.save_failed'), 'error'); }
        }

        /** Forms on tasks (GH #190), saved on its own like the checklists switch. */
        async function saveTaskFormsEnabled(on) {
            try {
                const res = await fetch(API_BASE + 'save_settings.php', {
                    method: 'POST', headers: {'Content-Type': 'application/json'},
                    body: JSON.stringify({ settings: { forms_enabled: on ? '1' : '0' } })
                });
                const data = await res.json();
                if (data.success) showToast(t('tasks.toast.saved'), 'success');
                else showToast(data.error || t('tasks.toast.save_failed'), 'error');
            } catch (e) { showToast(t('tasks.toast.save_failed'), 'error'); }
        }

        // GH #441: disabled until the real value has loaded (an unloaded box looks like "off").
        async function loadBlockCompletion() {
            const box = document.getElementById('blockCompletion');
            if (!box) return;
            try {
                const data = await fetch(API_BASE + 'get_settings.php').then(r => r.json());
                if (!data.success) return;
                box.checked  = String(data.settings.block_completion || '0') === '1';
                box.disabled = false;
            } catch (e) { console.error(e); }
        }
        async function saveTasksBoolSetting(key, on) {
            try {
                const data = await (await fetch(API_BASE + 'save_settings.php', {
                    method: 'POST', headers: {'Content-Type': 'application/json'},
                    body: JSON.stringify({ settings: { [key]: on ? '1' : '0' } })
                })).json();
                if (data.success) showToast(t('tasks.toast.saved'), 'success');
                else showToast(data.error || t('tasks.toast.save_failed'), 'error');
            } catch (e) { showToast(t('tasks.toast.save_failed'), 'error'); }
        }

        async function saveCollaboratorCompletion(on) {
            try {
                const res = await fetch(API_BASE + 'save_settings.php', {
                    method: 'POST', headers: {'Content-Type': 'application/json'},
                    body: JSON.stringify({ settings: { collaborator_completion: on ? '1' : '0' } })
                });
                const data = await res.json();
                if (data.success) showToast(t('tasks.toast.saved'), 'success');
                else showToast(data.error || t('tasks.toast.save_failed'), 'error');
            } catch (e) { showToast(t('tasks.toast.save_failed'), 'error'); }
        }

        // ── Contractor fields on tasks, per company (GH #218) ──
        // A company row's '' = follow the install default (its answer is deleted).
        // TRAP: the default select stays disabled until the load succeeds, so a failed
        // fetch can never be read as "Show" and saved back as a decision.
        (function () {
            const def = document.getElementById('contractorFieldsDefault');
            const table = document.getElementById('contractorFieldsCompanies');
            if (!def || !table) return;
            const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const save = async body => {
                try {
                    const d = await (await fetch(API_BASE + 'contractor_fields.php', {
                        method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body)
                    })).json();
                    showToast(d.success ? t('tasks.toast.saved') : (d.error || t('tasks.toast.save_failed')), d.success ? 'success' : 'error');
                } catch (e) { showToast(t('tasks.toast.save_failed'), 'error'); }
            };
            fetch(API_BASE + 'contractor_fields.php').then(r => r.json()).then(d => {
                if (!d.success) return;
                def.value = d.default ? '1' : '0';
                def.disabled = false;
                if (d.multi_tenant && d.companies.length) {
                    const opt = (v, cur, label) => `<option value="${v}"${v === cur ? ' selected' : ''}>${esc(label)}</option>`;
                    table.querySelector('tbody').innerHTML = d.companies.map(c => {
                        const cur = c.value === null ? '' : (c.value ? '1' : '0');
                        return `<tr data-id="${c.id}"><td>${esc(c.name)}</td><td><select class="settings-table-select">
                            ${opt('', cur, t('tasks.settings.contractor_fields_follow'))}${opt('1', cur, t('tasks.settings.contractor_fields_show'))}${opt('0', cur, t('tasks.settings.contractor_fields_hide'))}
                        </select></td></tr>`;
                    }).join('');
                    table.hidden = false;
                    // GH #398: only the companies with their own setting are listed; Add and
                    // Remove manage them. Each change saves on its own, Remove included (the
                    // helper fires change on the select it resets).
                    if (window.CompanyOverrides) CompanyOverrides.attach(table.querySelector('tbody'));
                }
            }).catch(() => {});
            def.addEventListener('change', () => save({ default: def.value === '1' }));
            table.addEventListener('change', e => {
                const tr = e.target.closest('tr[data-id]');
                if (tr) save({ companies: [{ id: Number(tr.dataset.id), value: e.target.value === '' ? null : e.target.value === '1' }] });
            });
        })();

        // ── Card field toggles ──
        // priority is deliberately absent: it holds a placement, not a boolean,
        // and is read from / written to its own radio group.
        const CARD_FIELDS = ['assignee', 'team', 'start_date',
                             'due_date', 'description', 'subtasks', 'links'];

        function cpSelected() {
            const r = document.querySelector('input[name="cp_priority"]:checked');
            return r ? r.value : 'dot';
        }

        /**
         * The preview uses the REAL card markup, the REAL stylesheet and the REAL
         * TasksPriority renderer, so it cannot drift from the board the way a
         * hand-drawn mock-up would.
         *
         * It also previews the install's OWN default priority rather than the word
         * "High", which is the whole point of #108: a German site that renamed its
         * priorities sees "Hoch" here in its configured colour, and can tell at a
         * glance that the indicator now follows the name and the swatch they set.
         */
        function cpRenderPreview() {
            const el = document.getElementById('cpPreview');
            if (!el) return;
            const list = lookupCache.priority || [];
            const p = list.find(x => x.is_default && x.is_active)
                   || list.find(x => x.is_active)
                   || { name: 'High', colour: '#f59e0b' };
            const style = cpSelected();
            el.innerHTML =
                `<div class="task-card"${TasksPriority.accentAttrs(p.name, p.colour, style)}>
                    <div class="task-card-title">${escapeHtml(t('tasks.settings.card_preview_title'))}</div>
                    <div class="task-card-meta">
                        ${TasksPriority.markup(p.name, p.colour, style)}
                        <span class="assignee-badge">EM</span>
                    </div>
                </div>`;
        }

        async function loadCardFields() {
            try {
                const data = await fetch(API_BASE + 'get_settings.php').then(r => r.json());
                const cf = (data.success && data.settings.card_fields) || {};
                CARD_FIELDS.forEach(f => {
                    const cb = document.querySelector(`input[data-field="${f}"]`);
                    if (cb) cb.checked = !!cf[f];
                });
                const style = TasksPriority.normaliseStyle(cf.priority);
                const radio = document.querySelector(`input[name="cp_priority"][value="${style}"]`);
                if (radio) radio.checked = true;
                // The lookups populate the preview's name and colour; if that tab
                // has not been opened yet the cache is empty, so fetch it here too.
                if (!(lookupCache.priority || []).length) {
                    try {
                        const pd = await fetch(API_BASE + 'get_task_priorities.php').then(r => r.json());
                        if (pd.success) lookupCache.priority = pd.priorities || [];
                    } catch (e) { /* preview falls back to a sample */ }
                }
                cpRenderPreview();
            } catch (e) { console.error(e); }
        }

        async function saveCardFields() {
            cpRenderPreview();
            const cf = { priority: cpSelected() };
            CARD_FIELDS.forEach(f => {
                const cb = document.querySelector(`input[data-field="${f}"]`);
                cf[f] = (cb && cb.checked) ? 1 : 0;
            });
            try {
                const res = await fetch(API_BASE + 'save_settings.php', {
                    method: 'POST', headers: {'Content-Type': 'application/json'},
                    body: JSON.stringify({ settings: { card_fields: cf } })
                });
                const data = await res.json();
                if (data.success) showToast(t('tasks.toast.saved'), 'success');
                else showToast(data.error || t('tasks.toast.save_failed'), 'error');
            } catch (e) { showToast(t('tasks.toast.save_failed'), 'error'); }
        }

        async function loadLookup(kind) {
            const cfg = LOOKUP_KINDS[kind];
            try {
                const res = await fetch(API_BASE + cfg.get);
                const data = await res.json();
                if (data.success) {
                    lookupCache[kind] = data[cfg.listKey] || [];
                    renderLookup(kind);
                    if (kind === 'status') renderCompleteStatus();   // GH #495: its choices are the closed statuses
                }
            } catch (e) { console.error(e); }
        }

        // GH #495: which closed status "complete" sets. Saved as an id; empty = automatic, the
        // first closed status in the order above (today's behaviour), named in the option.
        let completeStatusSaved = null;
        async function loadCompleteStatus() {
            try {
                const d = await fetch(API_BASE + 'get_settings.php').then(r => r.json());
                if (d.success) completeStatusSaved = String(d.settings.complete_status_id || '');
            } catch (e) { console.error(e); }
            renderCompleteStatus();
        }
        function renderCompleteStatus() {
            const box = document.getElementById('completeStatusId');
            if (!box || completeStatusSaved === null) return;
            const closed = (lookupCache.status || []).filter(s => s.is_closed && s.is_active);
            // The status "Automatic" really uses - TasksService::completeStatusId() breaks a tie on
            // display_order by id, while the list is sorted by name, so take it the server's way.
            const first = closed.slice().sort((a, b) => (Number(a.display_order) - Number(b.display_order)) || (Number(a.id) - Number(b.id)))[0];
            box.innerHTML = `<option value="">${escapeHtml(t('tasks.settings.complete_status_auto', { name: first ? first.name : '-' }))}</option>`
                + closed.map(s => `<option value="${Number(s.id)}">${escapeHtml(s.name)}</option>`).join('');
            box.value = closed.some(s => String(s.id) === completeStatusSaved) ? completeStatusSaved : '';
            box.disabled = false;
        }
        async function saveCompleteStatus(box) {
            try {
                const res = await fetch(API_BASE + 'save_settings.php', {
                    method: 'POST', headers: {'Content-Type': 'application/json'},
                    body: JSON.stringify({ settings: { complete_status_id: box.value } })
                });
                const data = await res.json();
                if (data.success) { completeStatusSaved = box.value; showToast(t('tasks.toast.saved'), 'success'); }
                else showToast(data.error || t('tasks.toast.save_failed'), 'error');
            } catch (e) { showToast(t('tasks.toast.save_failed'), 'error'); }
        }

        function renderLookup(kind) {
            const cfg = LOOKUP_KINDS[kind];
            const rows = lookupCache[kind];
            const tbody = document.getElementById(cfg.tableId);
            if (!rows || rows.length === 0) {
                tbody.innerHTML = `<tr><td colspan="${cfg.colspan}" style="text-align:center;">${t('tasks.settings.no_items')}</td></tr>`;
                return;
            }
            const yes = `<span class="badge-yes">${t('tasks.settings.yes')}</span>`;
            const no  = `<span class="badge-no">${t('tasks.settings.no')}</span>`;
            tbody.innerHTML = rows.map(r => {
                const safeName = escapeHtml(r.name).replace(/'/g, "\\'");
                const swatch = r.colour
                    ? `<span class="swatch" style="background:${escapeHtml(r.colour)};"></span><code style="font-size:var(--font-size-sm, 12px);">${escapeHtml(r.colour)}</code>`
                    : '<span class="badge-no">—</span>';
                const closedCol = cfg.hasClosed
                    ? `<td>${r.is_closed ? yes : no}</td>`
                    : '';
                const defaultCol = cfg.hasDefault
                    ? `<td>${r.is_default ? yes : no}</td>`
                    : '';
                const activeCol = cfg.hasActive
                    ? `<td><span class="status-badge status-${r.is_active ? 'active' : 'inactive'}">${r.is_active ? t('tasks.settings.active') : t('tasks.settings.inactive')}</span></td>`
                    : '';
                return `
                <tr>
                    <td><strong>${escapeHtml(r.name)}</strong></td>
                    <td>${swatch}</td>
                    ${closedCol}
                    ${defaultCol}
                    <td>${r.display_order}</td>
                    ${activeCol}
                    <td class="actions-cell">
                        <button class="action-btn" onclick="editLookup('${kind}', ${r.id})" title="${t('tasks.settings.edit')}">
                            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>
                        </button>
                        <button class="action-btn delete" onclick="deleteLookup('${kind}', ${r.id}, '${safeName}')" title="${t('tasks.settings.delete')}">
                            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>
                        </button>
                    </td>
                </tr>`;
            }).join('');
        }

        function escapeHtml(text) {
            if (text == null) return '';
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }

        function openLookupModal(kind) {
            const cfg = LOOKUP_KINDS[kind];
            document.getElementById('lookupModalTitle').textContent = t('tasks.settings.modal_add', { kind: kindLabel(kind) });
            document.getElementById('lookupItemKind').value = kind;
            document.getElementById('lookupItemId').value = '';
            document.getElementById('lookupItemName').value = '';
            document.getElementById('lookupItemColour').value = '#9333ea';
            document.getElementById('lookupItemClosed').checked = false;
            document.getElementById('lookupItemDefault').checked = false;
            document.getElementById('lookupItemOrder').value = '0';
            document.getElementById('lookupItemActive').checked = true;
            document.getElementById('lookupItemClosedGroup').style.display = cfg.hasClosed ? '' : 'none';
            document.getElementById('lookupItemDefaultGroup').style.display = cfg.hasDefault ? '' : 'none';
            document.getElementById('lookupItemActiveGroup').style.display = cfg.hasActive ? '' : 'none';
            document.getElementById('lookupModal').classList.add('active');
        }

        function editLookup(kind, id) {
            const cfg = LOOKUP_KINDS[kind];
            const item = (lookupCache[kind] || []).find(r => r.id == id);
            if (!item) return;
            document.getElementById('lookupModalTitle').textContent = t('tasks.settings.modal_edit', { kind: kindLabel(kind) });
            document.getElementById('lookupItemKind').value = kind;
            document.getElementById('lookupItemId').value = item.id;
            document.getElementById('lookupItemName').value = item.name;
            document.getElementById('lookupItemColour').value = item.colour || '#9333ea';
            document.getElementById('lookupItemClosed').checked = !!item.is_closed;
            document.getElementById('lookupItemDefault').checked = !!item.is_default;
            document.getElementById('lookupItemOrder').value = item.display_order;
            document.getElementById('lookupItemActive').checked = !!item.is_active;
            document.getElementById('lookupItemClosedGroup').style.display = cfg.hasClosed ? '' : 'none';
            document.getElementById('lookupItemDefaultGroup').style.display = cfg.hasDefault ? '' : 'none';
            document.getElementById('lookupItemActiveGroup').style.display = cfg.hasActive ? '' : 'none';
            document.getElementById('lookupModal').classList.add('active');
        }

        function closeLookupModal() {
            document.getElementById('lookupModal').classList.remove('active');
        }

        async function deleteLookup(kind, id, name) {
            if (!(await showConfirm({ title: 'Delete', message: t('tasks.settings.delete_confirm', { name: name }), okLabel: 'Delete', okClass: 'danger' }))) return;
            const cfg = LOOKUP_KINDS[kind];
            try {
                const res = await fetch(API_BASE + cfg.del, {
                    method: 'POST', headers: {'Content-Type': 'application/json'},
                    body: JSON.stringify({id: id})
                });
                const data = await res.json();
                if (data.success) { showToast(t('tasks.toast.deleted'), 'success'); loadLookup(kind); }
                else { showToast(data.error || t('tasks.toast.delete_failed'), 'error'); }
            } catch (e) { showToast(t('tasks.toast.delete_failed'), 'error'); }
        }

        document.getElementById('lookupForm').addEventListener('submit', async function(e) {
            e.preventDefault();
            const kind = document.getElementById('lookupItemKind').value;
            const cfg = LOOKUP_KINDS[kind];
            const payload = {
                id: document.getElementById('lookupItemId').value || null,
                name: document.getElementById('lookupItemName').value,
                colour: document.getElementById('lookupItemColour').value,
                is_default: document.getElementById('lookupItemDefault').checked ? 1 : 0,
                display_order: parseInt(document.getElementById('lookupItemOrder').value || '0', 10),
                is_active: document.getElementById('lookupItemActive').checked ? 1 : 0
            };
            if (cfg.hasClosed) payload.is_closed = document.getElementById('lookupItemClosed').checked ? 1 : 0;

            try {
                const res = await fetch(API_BASE + cfg.save, {
                    method: 'POST', headers: {'Content-Type': 'application/json'},
                    body: JSON.stringify(payload)
                });
                const data = await res.json();
                if (data.success) {
                    closeLookupModal();
                    showToast(t('tasks.toast.saved'), 'success');
                    loadLookup(kind);
                } else {
                    showToast(data.error || t('tasks.toast.save_failed'), 'error');
                }
            } catch (e) { showToast(t('tasks.toast.save_failed'), 'error'); }
        });

    </script>
    <script src="../../assets/js/mobile.js?v=100"></script>
</body>
</html>
