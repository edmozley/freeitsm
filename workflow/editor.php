<?php
/**
 * Workflows — editor (visual canvas builder).
 *
 * Stage 2 of the workflow module: the form-based editor (Stage 1) is gone;
 * everything happens on a Process Mapper-style dot-grid canvas. A workflow
 * is a graph of nodes (one trigger + N conditions + M actions) that the
 * engine reads as: trigger_event + ordered conditions array + ordered
 * actions array. Order is taken from each node's Y position at save time,
 * top-to-bottom — so the user just drags nodes around to reorder.
 *
 * The engine's contract is unchanged. We store x/y as extra fields on each
 * condition/action JSON object (the engine ignores them). The trigger is
 * always pinned to top-centre and isn't stored.
 */
session_start();
require_once '../config.php';
require_once '../includes/functions.php';
require_once '../includes/i18n.php';
require_once '../includes/theme.php';
require_once __DIR__ . '/includes/engine.php';
require_once '../includes/timezone.php';
I18n::initFromSession();
Tz::init();

requireModuleAccess('workflow');

$current_page = 'workflow';
$path_prefix = '../';

$translationNamespaces = ['common', 'workflow'];
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

// Catalogues sourced from the engine so the editor never drifts out of sync.
$triggers   = WorkflowEngine::availableTriggers();
$ops        = WorkflowEngine::availableOperators();
$actionDefs = WorkflowEngine::availableActions();
// GH #217. Only switched-on modules' triggers and actions are offered - except the
// ones this workflow already uses, so a workflow on a switched-off module still
// opens, shows what it was, and saves.
try {
    $edConn = connectToDatabase();
    $keepTrigger = null;
    $keepActions = [];
    if ($id > 0) {
        $own = $edConn->prepare('SELECT trigger_event, actions FROM workflows WHERE id = ?');
        $own->execute([$id]);
        if ($ownRow = $own->fetch(PDO::FETCH_ASSOC)) {
            $keepTrigger = $ownRow['trigger_event'];
            $keepActions = array_column(json_decode((string)$ownRow['actions'], true) ?: [], 'type');
        }
    }
    $allTriggers = $triggers;
    $allActions  = $actionDefs;
    $triggers   = WorkflowEngine::withoutSwitchedOff($edConn, $triggers, false);
    $actionDefs = WorkflowEngine::withoutSwitchedOff($edConn, $actionDefs, true);
    if ($keepTrigger !== null && isset($allTriggers[$keepTrigger])) $triggers[$keepTrigger] = $allTriggers[$keepTrigger];
    foreach ($keepActions as $k) {
        if (isset($allActions[$k])) $actionDefs[$k] = $allActions[$k];
    }
} catch (Throwable $e) { /* the full lists - the engine still refuses a switched-off module */ }
$fieldsByTrigger = [];
$varsByTrigger   = [];
$varPrefixesByTrigger = [];
foreach (array_keys($triggers) as $t) {
    $fieldsByTrigger[$t] = WorkflowEngine::availableFields($t);
    // The merge codes this trigger can actually resolve — drives the variable
    // picker, so a knowledge.published workflow is never offered {{ticket.subject}}.
    $varsByTrigger[$t]   = WorkflowEngine::availableVariables($t);
    $varPrefixesByTrigger[$t] = WorkflowEngine::variablePrefixes($t);
}

// Lookup values per normalised-id field — built once at page load and
// exported to JS. For free-text fields we get null back (the editor falls
// back to a plain text input). Keeps the dropdowns offline-capable without
// extra AJAX round-trips when the user picks a field.
$lookupValuesByField = [];
$fieldTypeByField    = [];
$_seenFields = [];
foreach ($fieldsByTrigger as $fields) {
    foreach ($fields as $field) {
        if (isset($_seenFields[$field])) continue;
        $_seenFields[$field] = true;
        $values = WorkflowEngine::availableValuesForField($field);
        if ($values !== null) {
            $lookupValuesByField[$field] = $values;
        }
        // Each field gets a type — 'lookup', 'numeric', or 'text' — driving
        // which operators the editor offers when that field is picked.
        $fieldTypeByField[$field] = WorkflowEngine::fieldType($field);
    }
}

// Action-arg lookups — same idea as the condition lookups above, but keyed
// by lookup name (the value of an action arg's `lookup` spec). Built once
// here so the editor can populate <select> dropdowns offline.
$actionLookupValues = [];
foreach ($actionDefs as $actionKey => $def) {
    foreach (($def['args'] ?? []) as $argSpec) {
        // TRAP: any arg that names a lookup, not only type 'lookup' - the Attach SOP
        // checklists picker is type 'checklist_multiselect' and drew "No matching
        // checklists" when its values were never sent (GH #427).
        if (is_array($argSpec) && !empty($argSpec['lookup'])) {
            $lk = $argSpec['lookup'];
            if (!isset($actionLookupValues[$lk])) {
                $vals = WorkflowEngine::availableActionLookup($lk);
                $actionLookupValues[$lk] = $vals ?? [];
            }
        }
    }
}

// GH #209. Which company the workflow runs for - offered only once there are
// companies. "All companies" only for someone who can see every company:
// a shared workflow acts on all of them. A new workflow starts shared for
// them and in the switched-to company for anyone else, as save.php does.
$wfConn = connectToDatabase();
$wfCompanyPicker = workflowTenancyActive($wfConn);
$wfCompanies = [];
$wfCanShare = true;
$wfDefaultCompany = '';
if ($wfCompanyPicker) {
    $wfAid = (int)$_SESSION['analyst_id'];
    $wfCanShare = analystHasAllTenantAccess($wfConn, $wfAid);
    $wfMine = getAccessibleTenantIds($wfConn, $wfAid);
    foreach (getAllTenants($wfConn) as $tn) {
        if (in_array((int)$tn['id'], $wfMine, true)) $wfCompanies[] = ['id' => (int)$tn['id'], 'name' => (string)$tn['name']];
    }
    $wfDefaultCompany = $wfCanShare ? '' : (string)getActiveTenantId($wfConn, $wfAid);
}
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('workflow', $id ? t('workflow.editor.edit_title') : t('workflow.editor.new_title'))); ?></title>
    <link rel="stylesheet" href="../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../assets/css/workflow.css?v=15">
    <!-- Mobile layer LAST, after workflow.css (Techniques §9). -->
    <link rel="stylesheet" href="../assets/css/mobile.css?v=222">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
</head>
<body data-mobile-module="workflow" data-mobile-page="wf-editor">
    <?php include 'includes/header.php'; ?>

    <div class="wf-layout">
        <!-- Toolbar above the canvas -->
        <div class="wf-toolbar">
            <div class="wf-toolbar-left">
                <a class="wf-tool-btn" href="index.php" title="<?php echo htmlspecialchars(t('workflow.editor.back')); ?>">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 18 9 12 15 6"/></svg>
                    <span><?php echo htmlspecialchars(t('workflow.editor.back')); ?></span>
                </a>
                <div class="wf-tool-sep"></div>
                <button class="wf-tool-btn" onclick="WFE.addCondition()">
                    <svg width="16" height="16" viewBox="0 0 18 18"><polygon points="9,1 17,9 9,17 1,9" fill="none" stroke="currentColor" stroke-width="1.5"/></svg>
                    <span><?php echo htmlspecialchars(t('workflow.editor.add_condition')); ?></span>
                </button>
                <button class="wf-tool-btn" onclick="WFE.addAction()">
                    <svg width="16" height="16" viewBox="0 0 18 18"><rect x="1" y="3" width="16" height="12" rx="2" fill="none" stroke="currentColor" stroke-width="1.5"/></svg>
                    <span><?php echo htmlspecialchars(t('workflow.editor.add_action')); ?></span>
                </button>
                <!-- GH #364: If / Otherwise, or Choose by value. -->
                <div class="wf-branch-menu-wrap">
                    <button class="wf-tool-btn" type="button" onclick="WFE.toggleBranchMenu(event)" aria-haspopup="true">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="6" cy="5" r="2"/><circle cx="6" cy="19" r="2"/><circle cx="18" cy="12" r="2"/><path d="M6 7v10M6 12c0-3 3-4 6-4h4M6 12c0 3 3 4 6 4h4"/></svg>
                        <span><?php echo htmlspecialchars(t('workflow.branch.add_branch')); ?></span>
                    </button>
                    <div class="wf-branch-menu" id="wfBranchMenu" hidden>
                        <button type="button" onclick="WFE.addBranch('branch_if')"><strong><?php echo htmlspecialchars(t('workflow.branch.if_title')); ?></strong><span><?php echo htmlspecialchars(t('workflow.branch.if_menu')); ?></span></button>
                        <button type="button" onclick="WFE.addBranch('branch_switch')"><strong><?php echo htmlspecialchars(t('workflow.branch.switch_title')); ?></strong><span><?php echo htmlspecialchars(t('workflow.branch.switch_menu')); ?></span></button>
                    </div>
                </div>
                <div class="wf-tool-sep"></div>
                <button class="wf-tool-btn wf-tool-ai" onclick="WFE.openAiModal()">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2l1.7 4.6L18 8l-4.3 1.4L12 14l-1.7-4.6L6 8l4.3-1.4z"/><path d="M5 16l0.9 2.3L8 19l-2.1 0.7L5 22l-0.9-2.3L2 19l2.1-0.7z"/><path d="M19 14l0.9 2.3L22 17l-2.1 0.7L19 20l-0.9-2.3L16 17l2.1-0.7z"/></svg>
                    <span><?php echo htmlspecialchars(t('workflow.ai.btn')); ?></span>
                </button>
            </div>
            <div class="wf-toolbar-right">
                <span class="wf-status" id="wfStatus" aria-live="polite"></span>
                <button class="wf-tool-btn" id="dryRunBtn" onclick="WFE.dryRun()" title="<?php echo htmlspecialchars(t('workflow.editor.dry_run_hint')); ?>" disabled>
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7-11-7-11-7z"/><circle cx="12" cy="12" r="3"/></svg>
                    <span><?php echo htmlspecialchars(t('workflow.editor.dry_run')); ?></span>
                </button>
                <button class="wf-tool-btn" id="testFireBtn" onclick="WFE.testFire()" title="<?php echo htmlspecialchars(t('workflow.editor.test_fire_hint')); ?>" disabled>
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="5 3 19 12 5 21 5 3"/></svg>
                    <span><?php echo htmlspecialchars(t('workflow.editor.test_fire')); ?></span>
                </button>
                <button class="wf-tool-btn wf-tool-primary" id="wfSaveBtn" onclick="WFE.save()">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg>
                    <span><?php echo htmlspecialchars(t('common.save')); ?></span>
                </button>
            </div>
        </div>

        <div class="wf-main">
            <!-- Canvas — dot-grid, snap-to-grid, drag nodes, auto-routed connectors -->
            <div class="wf-canvas-wrap">
                <div class="wf-canvas" id="wfCanvas" tabindex="0">
                    <svg class="wf-connectors" id="wfConnectors"></svg>
                </div>
            </div>

            <!-- Detail panel — slides in from the right. Body swaps based on
                 what's selected: workflow (default) / trigger / condition / action. -->
            <aside class="wf-detail" id="wfDetail">
                <div class="wf-detail-header">
                    <h3 id="wfDetailTitle">Workflow</h3>
                </div>

                <!-- Workflow-level (default — shown when nothing is selected) -->
                <div class="wf-detail-body" id="wfBodyWorkflow">
                    <!-- Populated when a workflow is cloned from a starter template
                         and the template couldn't fill in every value for this install. -->
                    <div class="wf-needs-config" id="wfNeedsConfig" style="display: none;"></div>
                    <div class="form-group">
                        <label for="wfName"><?php echo htmlspecialchars(t('workflow.editor.name_label')); ?></label>
                        <input type="text" id="wfName" maxlength="255" autocomplete="off" placeholder="<?php echo htmlspecialchars(t('workflow.editor.name_placeholder')); ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="wfDescription"><?php echo htmlspecialchars(t('workflow.editor.description_label')); ?></label>
                        <textarea id="wfDescription" rows="3" autocomplete="off" placeholder="<?php echo htmlspecialchars(t('workflow.editor.description_placeholder')); ?>"></textarea>
                    </div>
                    <div class="form-group">
                        <label style="font-weight: normal;">
                            <input type="checkbox" id="wfActive" checked> <?php echo htmlspecialchars(t('workflow.editor.active_label')); ?>
                        </label>
                    </div>
                    <div class="form-group">
                        <label style="font-weight: normal;">
                            <input type="checkbox" id="wfStopAfter"> <?php echo htmlspecialchars(t('workflow.editor.stop_after_label')); ?>
                        </label>
                        <small style="display:block; color:var(--text-muted, #666); margin-top:6px; line-height:1.5;"><?php echo htmlspecialchars(t('workflow.editor.stop_after_help')); ?></small>
                    </div>
                    <?php if ($wfCompanyPicker): ?>
                    <div class="form-group">
                        <label for="wfCompany"><?php echo htmlspecialchars(t('workflow.editor.company_label')); ?></label>
                        <select id="wfCompany" class="form-input" data-default="<?php echo htmlspecialchars($wfDefaultCompany); ?>">
                            <?php if ($wfCanShare): ?><option value=""><?php echo htmlspecialchars(t('workflow.editor.company_shared')); ?></option><?php endif; ?>
                            <?php foreach ($wfCompanies as $c): ?>
                            <option value="<?php echo (int)$c['id']; ?>"><?php echo htmlspecialchars($c['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <small style="display:block; color:var(--text-muted, #666); margin-top:6px; line-height:1.5;"><?php echo htmlspecialchars(t('workflow.editor.company_help')); ?></small>
                    </div>
                    <?php endif; ?>
                    <div class="wf-needs-config" id="wfReadOnly" style="display: none;"></div>
                    <hr style="margin: var(--space-5, 20px) 0; border: none; border-top: 1px solid var(--border, #e0e0e0);">
                    <h4 style="margin: 0 0 var(--space-2, 8px); font-size: var(--font-size-sm, 12px); text-transform: uppercase; letter-spacing: 0.5px; color: var(--text-dim, #888);">Recent runs</h4>
                    <div id="execList" style="font-size: var(--font-size-md, 13px); color: var(--text-muted, #666);">
                        <em>Save the workflow first, then test-fire it to see runs here.</em>
                    </div>
                </div>

                <!-- Trigger node -->
                <div class="wf-detail-body" id="wfBodyTrigger" style="display: none;">
                    <div class="form-group">
                        <label for="wfTrigger"><?php echo htmlspecialchars(t('workflow.editor.trigger_label')); ?></label>
                        <input type="text" id="wfTriggerSearch" placeholder="Search triggers…" autocomplete="off"
                               oninput="WFTriggerFilter(this.value)"
                               style="width:100%; box-sizing:border-box; margin-bottom:6px; padding:6px var(--space-2, 8px); border:1px solid var(--border, #ccc); border-radius:var(--radius-md, 6px);">
                        <select id="wfTrigger" size="8" onchange="WFE.updateTriggerFromDetail()" style="width:100%;">
                            <?php foreach ($triggers as $k => $label): ?>
                            <option value="<?php echo htmlspecialchars($k); ?>"><?php echo htmlspecialchars($label); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <small style="display: block; color: var(--text-muted, #666); margin-top: var(--space-1, 4px);"><?php echo htmlspecialchars(t('workflow.editor.trigger_hint')); ?></small>
                    </div>
                </div>

                <!-- Condition node -->
                <div class="wf-detail-body" id="wfBodyCondition" style="display: none;">
                    <div class="form-group">
                        <label for="wfCondField"><?php echo htmlspecialchars(t('workflow.editor.condition_field')); ?></label>
                        <select id="wfCondField" onchange="WFE.updateConditionFromDetail()"></select>
                    </div>
                    <div class="form-group">
                        <label for="wfCondOp"><?php echo htmlspecialchars(t('workflow.editor.condition_op')); ?></label>
                        <select id="wfCondOp" onchange="WFE.updateConditionFromDetail()">
                            <?php foreach ($ops as $k => $label): ?>
                            <option value="<?php echo htmlspecialchars($k); ?>"><?php echo htmlspecialchars($label); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label><?php echo htmlspecialchars(t('workflow.editor.condition_value')); ?></label>
                        <!-- JS fills this with a dropdown / checkbox list /
                             text input depending on the chosen field + op.
                             For lookup fields like ticket.priority_id we
                             show the real labels from the joined table. -->
                        <div id="wfCondValueHost"></div>
                    </div>
                    <button class="wf-detail-delete" onclick="WFE.deleteSelected()">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                        <?php echo htmlspecialchars(t('workflow.editor.remove')); ?>
                    </button>
                </div>

                <!-- Action node -->
                <div class="wf-detail-body" id="wfBodyAction" style="display: none;">
                    <div class="form-group">
                        <label for="wfActType"><?php echo htmlspecialchars(t('workflow.editor.action_type')); ?></label>
                        <select id="wfActType" onchange="WFE.updateActionTypeFromDetail()">
                            <?php foreach ($actionDefs as $k => $def): ?>
                            <option value="<?php echo htmlspecialchars($k); ?>"><?php echo htmlspecialchars($def['label']); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <small id="wfActDesc" style="display: block; color: var(--text-muted, #666); margin-top: var(--space-1, 4px);"></small>
                    </div>
                    <!-- JS builds a per-arg form here based on
                         WF_ACTION_DEFS[type].args (text / textarea /
                         numeric / bool / lookup). Replaces the old single
                         JSON textarea so users don't need to hand-author
                         JSON to wire an action. -->
                    <div id="wfActArgsHost"></div>
                    <button class="wf-detail-delete" onclick="WFE.deleteSelected()">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                        <?php echo htmlspecialchars(t('workflow.editor.remove')); ?>
                    </button>
                </div>

                <!-- GH #364: a branch, or one of its paths. JS fills the host. -->
                <div class="wf-detail-body" id="wfBodyBranch" style="display: none;">
                    <div id="wfBranchHost"></div>
                    <button class="wf-detail-delete" onclick="WFE.deleteSelected()" style="margin-top: var(--space-4, 16px);">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                        <?php echo htmlspecialchars(t('workflow.editor.remove')); ?>
                    </button>
                </div>
            </aside>
        </div>
    </div>

    <!-- Big editor for any action arg that supports {{variables}} — a roomy
         writing surface plus a searchable list of the merge codes THIS trigger
         can actually resolve. Opened by the Expand button beside the field. -->
    <div class="modal" id="wfVarModal">
        <div class="modal-content wf-var-modal">
            <div class="modal-header" id="wfVarTitle"><?php echo htmlspecialchars(t('workflow.vars.title')); ?></div>
            <div class="modal-body wf-var-body">
                <div class="wf-var-editor">
                    <textarea id="wfVarText" spellcheck="true"></textarea>
                    <div class="wf-var-warn" id="wfVarWarn" style="display: none;"></div>
                    <div class="wf-var-preview-wrap">
                        <label><?php echo htmlspecialchars(t('workflow.vars.preview')); ?></label>
                        <div class="wf-var-preview" id="wfVarPreview"></div>
                    </div>
                </div>
                <aside class="wf-var-picker">
                    <label for="wfVarSearch"><?php echo htmlspecialchars(t('workflow.vars.picker_heading')); ?></label>
                    <p class="wf-var-picker-hint"><?php echo htmlspecialchars(t('workflow.vars.picker_hint')); ?></p>
                    <input type="text" id="wfVarSearch" autocomplete="off" placeholder="<?php echo htmlspecialchars(t('workflow.vars.search_placeholder')); ?>">
                    <div class="wf-var-list" id="wfVarList"></div>
                </aside>
            </div>
            <div class="modal-footer">
                <button class="btn btn-secondary" onclick="WFE.closeVarModal()"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
                <button class="btn btn-primary" onclick="WFE.applyVarModal()"><?php echo htmlspecialchars(t('common.save')); ?></button>
            </div>
        </div>
    </div>

    <!-- AI co-author modal — opened from the toolbar button -->
    <div class="modal" id="wfAiModal">
        <div class="modal-content wf-ai-modal">
            <div class="modal-header">
                <div style="display: flex; align-items: center; gap: 10px;">
                    <span class="wf-ai-spark" aria-hidden="true">
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="var(--wf-accent, #f59e0b)" stroke="none"><path d="M12 2l1.7 4.6L18 8l-4.3 1.4L12 14l-1.7-4.6L6 8l4.3-1.4z"/></svg>
                    </span>
                    <span><?php echo htmlspecialchars(t('workflow.ai.modal_title')); ?></span>
                </div>
            </div>
            <div style="padding: 22px 26px; overflow-y: auto;">
                <p style="margin: 0 0 var(--space-4, 16px); color: var(--text-muted, #555); line-height: 1.55;"><?php echo htmlspecialchars(t('workflow.ai.intro')); ?></p>

                <div class="form-group">
                    <label for="wfAiPrompt"><?php echo htmlspecialchars(t('workflow.ai.prompt_label')); ?></label>
                    <textarea id="wfAiPrompt" rows="4" autocomplete="off" placeholder="<?php echo htmlspecialchars(t('workflow.ai.prompt_placeholder')); ?>" style="width:100%; padding:10px var(--space-3, 12px); border:1px solid var(--border, #ddd); border-radius:5px; font-family: inherit; font-size: var(--font-size-lg, 14px); resize: vertical; box-sizing: border-box;"></textarea>
                    <small id="wfAiIterateHint" style="display: none; color: var(--text-muted, #6b7280); margin-top: 6px;"><?php echo htmlspecialchars(t('workflow.ai.iterate_hint')); ?></small>
                </div>

                <p style="font-size: var(--font-size-sm, 12px); color: var(--warning-text, #92400e); background: var(--wf-accent-soft, #fef3c7); padding: var(--space-2, 8px) var(--space-3, 12px); border-radius: var(--radius-sm, 4px); margin: 0 0 var(--space-4, 16px);">
                    <?php echo htmlspecialchars(t('workflow.ai.only_log_message')); ?>
                </p>

                <!-- Result region — populated after a successful Generate. -->
                <div id="wfAiResult" style="display: none;">
                    <hr style="margin: 14px 0; border: none; border-top: 1px solid var(--border, #e0e0e0);">

                    <div class="form-group">
                        <label><?php echo htmlspecialchars(t('workflow.ai.explanation_label')); ?></label>
                        <div id="wfAiExplanation" style="padding: var(--space-3, 12px) 14px; background: var(--surface-2, #f8fafc); border-left: 3px solid var(--wf-accent, #f59e0b); border-radius: var(--radius-sm, 4px); font-size: var(--font-size-md, 13px); line-height: 1.5; color: var(--text, #374151);"></div>
                    </div>

                    <div class="form-group">
                        <label><?php echo htmlspecialchars(t('workflow.ai.preview_label')); ?></label>
                        <div id="wfAiPreview" style="font-size: var(--font-size-md, 13px); color: var(--text, #374151);"></div>
                    </div>

                    <div id="wfAiWarnings" style="display: none;" class="form-group">
                        <label><?php echo htmlspecialchars(t('workflow.ai.warnings_label')); ?></label>
                        <ul id="wfAiWarningsList" style="font-size: var(--font-size-sm, 12px); color: var(--warning-text, #92400e); background: var(--warning-bg, #fef9c3); padding: var(--space-2, 8px) var(--space-3, 12px) var(--space-2, 8px) 28px; border-radius: var(--radius-sm, 4px); margin: 0;"></ul>
                    </div>
                </div>
            </div>
            <div class="modal-actions" style="padding: 14px 26px; border-top: 1px solid var(--border-soft, #eee);">
                <button type="button" class="btn btn-secondary" onclick="WFE.closeAiModal()"><?php echo htmlspecialchars(t('workflow.ai.close')); ?></button>
                <button type="button" class="btn btn-secondary" id="wfAiDiscardBtn" style="display: none;" onclick="WFE.aiDiscard()"><?php echo htmlspecialchars(t('workflow.ai.discard')); ?></button>
                <button type="button" class="btn btn-primary wf-ai-primary" id="wfAiGenerateBtn" onclick="WFE.aiGenerate()"><?php echo htmlspecialchars(t('workflow.ai.generate')); ?></button>
                <button type="button" class="btn btn-primary wf-ai-primary" id="wfAiApplyBtn" style="display: none;" onclick="WFE.aiApply()"><?php echo htmlspecialchars(t('workflow.ai.apply')); ?></button>
            </div>
        </div>
    </div>

    <script>
        // Catalogues from the engine, exported for the editor.
        window.WF_TRIGGERS       = <?php echo json_encode($triggers); ?>;
        window.WF_OPS            = <?php echo json_encode($ops); ?>;
        window.WF_ACTION_DEFS    = <?php echo json_encode($actionDefs); ?>;
        window.WF_FIELDS_BY_TRIG = <?php echo json_encode($fieldsByTrigger); ?>;
        // Merge codes ({{variables}}) per trigger — {path, label, note}. The
        // engine resolves an unknown path to an empty string, so the picker
        // only ever offers codes THIS trigger can actually fill in.
        window.WF_VARS_BY_TRIG   = <?php echo json_encode($varsByTrigger); ?>;
        // Open-ended prefixes (e.g. submission.fields.) — anything beneath one
        // is valid even though it can't be listed, so the unknown-variable
        // warning doesn't cry wolf over {{submission.fields.Start date}}.
        window.WF_VAR_PREFIXES   = <?php echo json_encode($varPrefixesByTrigger); ?>;
        // Normalised id fields → list of {id, label} pairs from their lookup
        // table. Drives the condition value control's dropdown / multi-select.
        // Fields not in this map are free-text and use a plain input.
        window.WF_LOOKUP_VALUES  = <?php echo json_encode($lookupValuesByField); ?>;
        // GH #298: does a category condition also match subcategories (Tickets -> Settings ->
        // Categories)? Drives the tip under a category condition.
        window.WF_CATEGORY_TREE  = <?php echo WorkflowEngine::categoryMatchIncludesSubcategories() ? 'true' : 'false'; ?>;
        // Field path → type ('lookup' / 'numeric' / 'text'). Drives which
        // operators the editor offers for each field — text fields don't
        // get gt/lt, numeric fields don't get contains/not_contains.
        window.WF_FIELD_TYPES    = <?php echo json_encode($fieldTypeByField); ?>;
        // Per-named-lookup {id, label} pairs for action-arg dropdowns
        // (status, priority, analyst, department, etc.). Mirrors
        // WF_LOOKUP_VALUES but keyed by lookup name rather than field path.
        window.WF_ACTION_LOOKUPS = <?php echo json_encode($actionLookupValues); ?>;
        // Webhook message formats — each carries a url_pattern (so we can warn when
        // the URL doesn't look like it belongs to the chosen platform: pasting a
        // Discord URL with the format on Slack is a 400 waiting to happen) and a
        // markdown_hint (Discord's **bold** vs Slack's *bold*), shown where you type.
        window.WF_FORMATS = <?php echo json_encode(WorkflowEngine::webhookFormats()); ?>;
        window.WF_ID             = <?php echo (int)$id; ?>;
        window.WF_API            = '../api/workflow/';
        // Full trigger catalogue {event: label} — drives the searchable picker.
        window.WF_TRIGGERS       = <?php echo json_encode($triggers); ?>;
        // Filter the trigger <select> down to matches as the user types. Keeps the
        // currently-selected option present so its value is never lost, and only
        // fires onchange when the selection actually changes.
        window.WFTriggerFilter = function (query) {
            var sel = document.getElementById('wfTrigger');
            if (!sel) return;
            var current = sel.value;
            var q = (query || '').trim().toLowerCase();
            sel.innerHTML = '';
            Object.keys(window.WF_TRIGGERS).forEach(function (key) {
                var label = window.WF_TRIGGERS[key];
                if (q && key.toLowerCase().indexOf(q) === -1 && String(label).toLowerCase().indexOf(q) === -1 && key !== current) {
                    return;
                }
                var opt = document.createElement('option');
                opt.value = key;
                opt.textContent = label;
                if (key === current) opt.selected = true;
                sel.appendChild(opt);
            });
        };
    </script>
    <script src="../checklists/search_scoring.js?v=1"></script>
    <script src="../assets/js/workflow-editor.js?v=34"></script>
    <script src="../assets/js/mobile.js?v=106"></script>
</body>
</html>
