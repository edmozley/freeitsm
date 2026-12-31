<?php
/**
 * Forms Module - Forms list (dashboard)
 *
 * Full-width table view. Editing happens on /forms/edit/ (#437) which
 * is also where AI Assist + versioning + the field builder all live.
 * This page is purely the list / dashboard now — click a row to edit,
 * or use the row icons for Fill / Submissions / Delete.
 */
session_start();
require_once '../config.php';
require_once '../includes/functions.php';
require_once '../includes/i18n.php';
require_once '../includes/theme.php';
require_once '../includes/timezone.php';
I18n::initFromSession();
Tz::init();

requireModuleAccess('forms');
// Read only access and "Design forms" (#180 Part 3): the list leaves out what the server
// would refuse. Comfort only - every write endpoint and FormsService check again.
require_once '../includes/rbac.php';
$fmConn       = connectToDatabase();
$formsLevel   = analystModuleLevel($fmConn, (int)$_SESSION['analyst_id'], 'forms');
$formsMayDesign = $formsLevel === 'full' && analystMayAct($fmConn, (int)$_SESSION['analyst_id'], Cap::FORMS_DESIGN);

$current_page = 'forms';
$path_prefix = '../';
$translationNamespaces = ['common', 'forms'];
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('forms')); ?></title>
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <script src="<?php echo BASE_URL; ?>assets/js/i18n.js?v=4"></script>
    <?php echo Tz::scriptTag(); ?>
    <script src="<?php echo BASE_URL; ?>assets/js/tz.js?v=5"></script>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/theme.css?v=33">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/forms.css?v=<?= time() ?>">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/forms-approval-steps.css?v=2">
    <script src="<?php echo BASE_URL; ?>assets/js/forms-approval-steps.js?v=7"></script>
    <style>
        /* Module accent (teal). */
        body { --accent: var(--forms-accent, #00897b); --accent-hover: var(--forms-accent-hover, #00695c); }

        /* Full-width forms dashboard — matches the canonical layout
           used by other modules' settings + reporting pages. */
        .forms-list-container {
            height: calc(100vh - 48px);
            display: flex;
            flex-direction: column;
            padding: var(--space-4, 16px) 30px 0;
            background: var(--app-bg, #f5f5f5);
        }
        .forms-list-toolbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: var(--space-4, 16px);
            gap: var(--space-4, 16px);
            flex-shrink: 0;
        }
        .forms-list-toolbar h1 {
            margin: 0;
            font-size: var(--font-size-4xl, 24px);
            color: var(--text, #333);
        }
        .forms-list-toolbar .toolbar-actions {
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .forms-list-search {
            padding: var(--space-2, 8px) var(--space-3, 12px);
            border: 1px solid var(--border, #ddd);
            border-radius: var(--radius-sm, 4px);
            font-size: var(--font-size-md, 13px);
            min-width: 260px;
            background: var(--surface, #fff);
            color: var(--text, #333);
        }
        .forms-list-search:focus { outline: none; border-color: var(--forms-accent, #00897b); }
        .new-form-btn {
            background: var(--forms-accent, #00897b);
            color: white;
            padding: 9px var(--space-4, 16px);
            border: none;
            border-radius: var(--radius-sm, 4px);
            font-size: var(--font-size-md, 13px);
            font-weight: 500;
            cursor: pointer;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .new-form-btn:hover { background: var(--forms-accent-hover, #00695c); color: white; }
        /* #180: no design rights - no New form, no per-form design actions. Read only - no
           filling in either (a submission is a record created). The server refuses all of
           these anyway; this is so they are not offered. */
        body.forms-no-design .new-form-btn,
        body.forms-no-design .col-actions button.ft-action-btn { display: none !important; }
        body.module-read-only .col-actions a[href*="forms/fill.php"] { display: none !important; }

        /* The table card itself — scrolls internally so the toolbar
           stays pinned at the top of the page. */
        .forms-table-card {
            flex: 1;
            min-height: 0;
            overflow-y: auto;
            background: var(--surface, #fff);
            border-radius: var(--radius-lg, 8px);
            box-shadow: 0 2px 4px var(--shadow, rgba(0,0,0,0.06));
            margin-bottom: var(--space-6, 24px);
        }
        .forms-table {
            width: 100%;
            border-collapse: collapse;
            font-size: var(--font-size-lg, 14px);
        }
        .forms-table thead th {
            position: sticky;
            top: 0;
            background: var(--surface-2, #fafafa);
            text-align: left;
            font-weight: 600;
            color: var(--text-muted, #666);
            padding: var(--space-3, 12px) 14px;
            border-bottom: 1px solid var(--border, #e0e0e0);
            font-size: var(--font-size-sm, 12px);
            text-transform: uppercase;
            letter-spacing: 0.3px;
            cursor: pointer;
            user-select: none;
            white-space: nowrap;
        }
        .forms-table thead th:hover { background: var(--surface-hover, #f0f0f0); }
        .forms-table thead th .sort-arrow {
            display: inline-block;
            margin-left: var(--space-1, 4px);
            opacity: 0.4;
            font-size: var(--font-size-xs, 11px);
        }
        .forms-table thead th.sort-asc .sort-arrow,
        .forms-table thead th.sort-desc .sort-arrow { opacity: 1; }
        .forms-table tbody td {
            padding: var(--space-3, 12px) 14px;
            border-bottom: 1px solid var(--border-soft, #f0f0f0);
            vertical-align: middle;
        }
        .forms-table tbody tr {
            cursor: pointer;
            transition: background 0.1s;
        }
        .forms-table tbody tr:hover { background: #f5fbfa; }
        /* Keep the pale light-mode hover as-is; give dark a glow-safe teal tint. */
        [data-theme-mode="dark"] .forms-table tbody tr:hover { background: var(--forms-accent-soft); }

        .forms-table td.col-title strong {
            display: block;
            color: var(--text, #111);
            font-size: var(--font-size-lg, 14px);
        }
        .forms-table td.col-title small {
            display: block;
            color: var(--text-dim, #888);
            font-size: var(--font-size-sm, 12px);
            margin-top: 2px;
            max-width: 480px;
            /* GH #597: width 0 + min-width 100% - the line takes the cell's width instead of
               setting it. Without this the no-wrap line made the title column at least
               480px wide, and an eighth row action (Duplicate) pushed Delete off the edge. */
            width: 0;
            min-width: 100%;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        /* The pill row under a form's title. `gap` rather than spaces between
           the spans, so an absent pill leaves no phantom gap - three of the
           four are conditional and most forms show two. */
        .forms-table td.col-title .ft-pills {
            display: flex;
            flex-wrap: wrap;
            gap: 5px;
            margin-top: 6px;
        }
        /* A collection name is a sentence, not a word. Let it stay on one line
           and cut it rather than wrap mid-name, with the full name on hover. */
        .forms-table td.col-title .ft-pills .ft-pill {
            max-width: 260px;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        .ft-pill {
            display: inline-block;
            padding: 2px var(--space-2, 8px);
            border-radius: var(--radius-xl, 10px);
            font-size: var(--font-size-xs, 11px);
            font-weight: 600;
        }
        .ft-pill.active    { background: var(--forms-accent-soft, #e0f2f1); color: var(--forms-accent-hover, #00695c); }
        .ft-pill.inactive  { background: var(--surface-2, #fafafa); color: var(--text-faint, #999); }
        .ft-pill.version   { background: var(--forms-accent, #00897b); color: white; font-size: var(--font-size-xs, 11px); }

        /* Icon-only row actions — matches the canonical settings table
           pattern from #401 / #403 / etc. */
        .forms-table td.col-actions {
            white-space: nowrap;
            width: 1%;
            text-align: right;
        }
        .ft-action-btn {
            background: none;
            border: none;
            padding: var(--space-1, 4px);
            margin-left: 2px;
            color: var(--text-muted, #666);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            vertical-align: middle;
            cursor: pointer;
            text-decoration: none;
            border-radius: var(--radius-sm, 4px);
        }
        .ft-action-btn:hover { background: var(--surface-hover, #f0f0f0); color: var(--forms-accent, #00897b); }
        .ft-action-btn.danger:hover { color: var(--danger-text, #c62828); }
        .ft-action-btn svg { width: 16px; height: 16px; }

        .forms-empty {
            padding: 60px 30px;
            text-align: center;
            color: var(--text-dim, #888);
        }
        .forms-empty svg { color: var(--border, #ccc); margin-bottom: 14px; }
        .forms-empty h3 {
            color: var(--text-muted, #555);
            font-weight: 600;
            margin: 0 0 6px;
            font-size: var(--font-size-xl, 16px);
        }
        .forms-empty p {
            margin: 0 0 var(--space-4, 16px);
            font-size: var(--font-size-md, 13px);
        }

        /* Delete confirmation overlay */
        .confirm-overlay {
            position: fixed; inset: 0;
            background: rgba(0,0,0,0.4);
            display: none;
            align-items: center;
            justify-content: center;
            z-index: 1000;
        }
        .confirm-overlay.open { display: flex; }
        .confirm-box {
            background: var(--surface, #fff);
            border-radius: var(--radius-lg, 8px);
            padding: var(--space-6, 24px) 26px;
            max-width: 420px;
            width: 90%;
            box-shadow: 0 10px 40px rgba(0,0,0,0.25);
        }
        .confirm-box h3 { margin: 0 0 var(--space-2, 8px); font-size: var(--font-size-2xl, 18px); color: var(--text, #333); }
        .confirm-box p { margin: 0 0 18px; color: var(--text-muted, #666); font-size: var(--font-size-lg, 14px); line-height: 1.5; }
        .confirm-actions { display: flex; justify-content: flex-end; gap: 10px; }
    </style>
    <!-- Mobile layer. Linked AFTER this page's inline <style> on purpose: the
         mobile rules must win on equal specificity, and a link placed above it
         would silently lose to the desktop block below (the load-order trap). -->
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/mobile.css?v=222">
</head>
<body class="<?php echo trim(($formsLevel === 'read' ? 'module-read-only ' : '') . ($formsMayDesign ? '' : 'forms-no-design')); ?>">    <?php include 'includes/header.php'; ?>
    <?php /* The action row (#185) is what was the list's toolbar: title, search,
             New. New only for someone who may design forms - Read only access
             or no Design forms permission gets the row without it. */
          require_once __DIR__ . '/../includes/action_row.php';
          // GH #672: Import beside New - both make a form, so both need Design forms.
          renderActionRow(t('forms.list.title'), $formsMayDesign ? [
              ['label' => t('forms.list.import'), 'title' => t('forms.list.import_title'), 'onclick' => 'chooseImportFile()', 'id' => 'importFormBtn'],
              actionRowNew(BASE_URL . 'forms/edit/', t('forms.list.new_form'), true),
          ] : [], [
              'accent' => 'forms',
              'extra' => '<input type="text" id="formSearch" class="forms-list-search action-row-search" placeholder="'
                       . htmlspecialchars(t('forms.list.search_placeholder')) . '" oninput="filterForms()">',
          ]); ?>

    <div class="forms-list-container">
        <div class="forms-table-card">
            <table class="forms-table" id="formsTable">
                <thead>
                    <tr>
                        <th data-sort="title"><?php echo htmlspecialchars(t('forms.list.col_title')); ?> <span class="sort-arrow">&#9650;&#9660;</span></th>
                        <th data-sort="version" style="width: 80px;"><?php echo htmlspecialchars(t('forms.list.col_version')); ?> <span class="sort-arrow">&#9650;&#9660;</span></th>
                        <th data-sort="fields" style="width: 80px; text-align: right;"><?php echo htmlspecialchars(t('forms.list.col_fields')); ?> <span class="sort-arrow">&#9650;&#9660;</span></th>
                        <th data-sort="submissions" style="width: 110px; text-align: right;"><?php echo htmlspecialchars(t('forms.list.col_submissions')); ?> <span class="sort-arrow">&#9650;&#9660;</span></th>
                        <th data-sort="modified" style="width: 200px;"><?php echo htmlspecialchars(t('forms.list.col_modified')); ?> <span class="sort-arrow">&#9650;&#9660;</span></th>
                        <th><?php echo htmlspecialchars(t('forms.list.col_modified_by')); ?></th>
                        <th></th>
                    </tr>
                </thead>
                <tbody id="formsTableBody">
                    <tr><td colspan="8" class="forms-empty"><?php echo htmlspecialchars(t('forms.list.loading')); ?></td></tr>
                </tbody>
            </table>
        </div>
    </div>

    <?php /* Catalogue-request approval settings (#928): per-item, opened from the
             shield button. Requires-approval + a single designated approver. */ ?>
    <style>
        .ca-modal-overlay { position: fixed; inset: 0; background: rgba(0,0,0,0.5); z-index: 2000; display: none; align-items: center; justify-content: center; }
        .ca-modal-box { background: var(--surface, #fff); color: var(--text, #333); border-radius: var(--radius-lg, 8px); width: 90%; max-width: 480px; box-shadow: 0 8px 30px rgba(0,0,0,0.2); overflow: hidden; }
        .ca-modal-header { padding: 18px 22px; border-bottom: 1px solid var(--border, #e0e0e0); font-size: var(--font-size-2xl, 18px); font-weight: 600; }
        .ca-modal-body { padding: var(--space-5, 20px) 22px; }
        .ca-modal-intro { margin: 0 0 var(--space-4, 16px); font-size: var(--font-size-md, 13px); color: var(--text-muted, #666); }
        .ca-check { display: flex; align-items: center; gap: 9px; font-size: var(--font-size-lg, 14px); font-weight: 500; cursor: pointer; }
        .ca-check input { width: auto; margin: 0; }
        .ca-field { margin-top: var(--space-4, 16px); }
        .ca-field label { display: block; margin-bottom: 6px; font-size: var(--font-size-md, 13px); font-weight: 500; }
        .ca-field select { width: 100%; padding: 9px 11px; border: 1px solid var(--border, #ddd); border-radius: 5px; font-size: var(--font-size-md, 13px); background: var(--surface, #fff); color: var(--text, #333); }
        .ca-hint { display: block; margin-top: 6px; font-size: var(--font-size-sm, 12px); color: var(--text-faint, #999); }
        /* Who decides (GH #220): the person / team choice, and the team's two numbers. */
        .ca-field .ca-check { display: flex; margin-bottom: 0; font-weight: 400; }
        .ca-mode { display: flex; gap: 22px; }
        .ca-numbers { display: flex; gap: 14px; margin-top: var(--space-3, 12px); }
        .ca-numbers label { flex: 1; }
        .ca-numbers input { width: 100%; box-sizing: border-box; margin-top: 6px; padding: var(--space-2, 8px) 10px; border: 1px solid var(--border, #ddd); border-radius: 5px; font-size: var(--font-size-md, 13px); background: var(--surface, #fff); color: var(--text, #333); }
        .ca-note { margin: 14px 0 0; padding: 9px var(--space-3, 12px); border-radius: var(--radius-md, 6px); font-size: var(--font-size-md, 13px); background: var(--warning-bg, #fef3c7); color: var(--warning-text, #92400e); }
        .ca-modal-footer { padding: 14px 22px; border-top: 1px solid var(--border, #e0e0e0); display: flex; gap: 10px; justify-content: flex-end; }
        .ca-btn { padding: 9px 18px; border: none; border-radius: 5px; cursor: pointer; font-size: var(--font-size-md, 13px); font-weight: 500; }
        .ca-btn-secondary { background: var(--surface-2, #eee); color: var(--text, #333); border: 1px solid var(--border, #ddd); }
        .ca-btn-primary { background: var(--accent, #0078d4); color: var(--on-accent, #fff); }
        .ca-btn:disabled { opacity: 0.5; cursor: not-allowed; }
        /* GH #160: the step list needs room - wider, and the body scrolls. */
        #approvalModal .ca-modal-box { max-width: 760px; display: flex; flex-direction: column; max-height: 92vh; }
        #approvalModal .ca-modal-body { overflow-y: auto; }
        /* GH #672: the list of things an imported form left behind. */
        .import-left-list { margin: 0; padding-left: var(--space-5, 20px); font-size: var(--font-size-md, 13px); }
        .import-left-list li { margin-bottom: var(--space-1, 4px); }
        /* Importing a file is a desk job, and on a phone the action row would give
           Import a whole row of its own (Mobile Style Guide: no single-button rows). */
        @media (max-width: 768px) { #importFormBtn { display: none !important; } }
    </style>
    <!-- Which collection this form's NEW submissions are filed under. Modelled
         on the approval modal above rather than invented afresh: same overlay,
         same footer, same save-and-reload. -->
    <div id="collectionModal" class="ca-modal-overlay" onclick="if(event.target===this)closeCollectionModal()">
        <div class="ca-modal-box">
            <div class="ca-modal-header"><?php echo htmlspecialchars(t('forms.pairing.title')); ?></div>
            <div class="ca-modal-body">
                <p class="ca-modal-intro"><?php echo htmlspecialchars(t('forms.pairing.help')); ?></p>
                <div class="ca-field">
                    <label for="collectionSelect"><?php echo htmlspecialchars(t('forms.pairing.label')); ?></label>
                    <select id="collectionSelect"></select>
                </div>
                <p class="ca-note" id="collectionClosedNote" style="display:none;"><?php echo htmlspecialchars(t('forms.pairing.closed_note')); ?></p>
                <p class="ca-note" id="collectionNoneNote" style="display:none;"><?php echo htmlspecialchars(t('forms.pairing.none_yet')); ?></p>
            </div>
            <div class="ca-modal-footer">
                <button class="ca-btn ca-btn-secondary" onclick="closeCollectionModal()"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
                <button class="ca-btn ca-btn-primary" id="collectionSaveBtn" onclick="saveCollectionPairing()"><?php echo htmlspecialchars(t('forms.collections.save')); ?></button>
            </div>
        </div>
    </div>
    <!-- GH #672: what an imported form could not bring with it. Shown only when there
         is something to set again; otherwise the import opens the editor straight away. -->
    <input type="file" id="importFormFile" accept=".json,application/json" hidden onchange="importFormFile(this)">
    <div id="importModal" class="ca-modal-overlay" onclick="if(event.target===this)closeImportModal()">
        <div class="ca-modal-box">
            <div class="ca-modal-header"><?php echo htmlspecialchars(t('forms.transfer.imported_title')); ?></div>
            <div class="ca-modal-body">
                <p class="ca-modal-intro" id="importIntro"></p>
                <ul class="import-left-list" id="importLeftList"></ul>
            </div>
            <div class="ca-modal-footer">
                <button class="ca-btn ca-btn-secondary" onclick="closeImportModal()"><?php echo htmlspecialchars(t('forms.transfer.close')); ?></button>
                <button class="ca-btn ca-btn-primary" id="importOpenBtn" onclick="openImported()"><?php echo htmlspecialchars(t('forms.transfer.open')); ?></button>
            </div>
        </div>
    </div>
    <div id="approvalModal" class="ca-modal-overlay" onclick="if(event.target===this)closeApprovalModal()">
        <div class="ca-modal-box">
            <div class="ca-modal-header"><?php echo htmlspecialchars(t('forms.approval.modal_title')); ?></div>
            <div class="ca-modal-body">
                <p class="ca-modal-intro"><?php echo htmlspecialchars(t('forms.approval.modal_intro')); ?></p>
                <label class="ca-check">
                    <input type="checkbox" id="approvalRequired" onchange="onApprovalRequiredChange()">
                    <span><?php echo htmlspecialchars(t('forms.approval.requires_label')); ?></span>
                </label>
                <?php /* GH #160 Part C1: approval is a list of steps (an existing form opens as
                         one step, set up as it was), or a named chain shared by many forms. */ ?>
                <div class="ca-field" id="approvalSourceField" style="display:none;">
                    <label><?php echo htmlspecialchars(t('forms.steps.source_label')); ?></label>
                    <div class="ca-mode">
                        <label class="ca-check"><input type="radio" name="approvalSource" value="own" onchange="onApprovalRequiredChange()" checked> <span><?php echo htmlspecialchars(t('forms.steps.source_own')); ?></span></label>
                        <label class="ca-check"><input type="radio" name="approvalSource" value="chain" onchange="onApprovalRequiredChange()"> <span><?php echo htmlspecialchars(t('forms.steps.source_chain')); ?></span></label>
                    </div>
                </div>
                <div class="ca-field" id="approvalChainField" style="display:none;">
                    <label for="approvalChainSelect"><?php echo htmlspecialchars(t('forms.steps.chain_label')); ?></label>
                    <select id="approvalChainSelect"></select>
                    <small class="ca-hint" id="approvalChainHint"></small>
                </div>
                <div class="ca-field" id="approvalStepsField" style="display:none;">
                    <small class="ca-hint" style="margin:0 0 10px;"><?php echo htmlspecialchars(t('forms.steps.intro')); ?></small>
                    <div id="approvalStepsEditor"></div>
                </div>
                <p class="ca-note" id="approvalPortalNote" style="display:none;"><?php echo htmlspecialchars(t('forms.approval.not_portal_note')); ?></p>
            </div>
            <div class="ca-modal-footer">
                <button class="ca-btn ca-btn-secondary" onclick="closeApprovalModal()"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
                <button class="ca-btn ca-btn-primary" id="approvalSaveBtn" onclick="saveApproval()"><?php echo htmlspecialchars(t('forms.approval.save')); ?></button>
            </div>
        </div>
    </div>

    <!-- Who may request this form from the catalogue (GH #145). Deliberately
         beside the approval settings and the catalogue toggle: all three answer
         questions about the PORTAL, and a customer-facing setting hidden inside
         the form builder is one nobody finds. -->
    <div id="audienceModal" class="ca-modal-overlay" onclick="if(event.target===this)closeAudienceModal()">
        <div class="ca-modal-box">
            <div class="ca-modal-header"><?php echo htmlspecialchars(t('forms.audience.modal_title')); ?></div>
            <div class="ca-modal-body">
                <p class="ca-modal-intro"><?php echo htmlspecialchars(t('forms.audience.modal_intro')); ?></p>
                <label class="ca-check">
                    <input type="checkbox" id="audienceRestricted" onchange="onAudienceRestrictedChange()">
                    <span><?php echo htmlspecialchars(t('forms.audience.restrict_label')); ?></span>
                </label>
                <!-- GH #648: the groups ticked in both lists, in one line, so nobody has to
                     scroll two lists to find out what the form is restricted to. -->
                <p class="aud-chosen" id="audienceChosen" style="display:none;"></p>
                <div class="ca-field" id="audienceGroupsField" style="display:none;">
                    <label for="audienceGroupFilter"><?php echo htmlspecialchars(t('forms.audience.groups_label')); ?></label>
                    <input type="search" id="audienceGroupFilter" class="aud-filter" placeholder="<?php echo htmlspecialchars(t('forms.audience.dir_filter')); ?>" oninput="filterAudienceList('audienceGroupFilter', 'audienceGroupList')" hidden>
                    <div id="audienceGroupList" class="aud-list"></div>
                    <small class="ca-hint"><?php echo htmlspecialchars(t('forms.audience.groups_hint')); ?></small>
                </div>
                <!-- GH #547: groups imported from Entra ID / Active Directory. Shown only
                     when an import has brought some in (or one is already chosen). -->
                <div class="ca-field" id="audienceDirField" style="display:none;">
                    <label for="audienceDirFilter"><?php echo htmlspecialchars(t('forms.audience.dir_label')); ?></label>
                    <input type="search" id="audienceDirFilter" class="aud-filter" placeholder="<?php echo htmlspecialchars(t('forms.audience.dir_filter')); ?>" oninput="filterAudienceList('audienceDirFilter', 'audienceDirList')" hidden>
                    <div id="audienceDirList" class="aud-list"></div>
                    <small class="ca-hint"><?php echo htmlspecialchars(t('forms.audience.dir_hint')); ?></small>
                </div>
                <p class="ca-note" id="audiencePortalNote" style="display:none;"><?php echo htmlspecialchars(t('forms.audience.not_portal_note')); ?></p>
            </div>
            <div class="ca-modal-footer">
                <button class="ca-btn ca-btn-secondary" onclick="closeAudienceModal()"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
                <button class="ca-btn ca-btn-primary" id="audienceSaveBtn" onclick="saveAudience()"><?php echo htmlspecialchars(t('forms.audience.save')); ?></button>
            </div>
        </div>
    </div>


    <script>
        const API_BASE = '<?php echo BASE_URL; ?>api/forms/';
        const EDIT_BASE = '<?php echo BASE_URL; ?>forms/edit/';
        const FORMS_MAY_DESIGN = <?php echo $formsMayDesign ? 'true' : 'false'; ?>;   // #180

        let allForms = [];
        let filteredForms = [];
        let sortKey = 'modified';
        let sortDir = 'desc';   // start with newest-modified at the top

        // SVG icons used in the action column
        const ICON_FILL    = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>';
        const ICON_SUBS    = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg>';
        const ICON_DELETE  = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>';
        // In the customer catalogue (filled globe) vs not (outline globe).
        const ICON_PORTAL_ON  = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><line x1="2" y1="12" x2="22" y2="12" stroke="#fff"></line><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z" fill="none" stroke="#fff"></path></svg>';
        const ICON_PORTAL_OFF = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><line x1="2" y1="12" x2="22" y2="12"></line><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"></path></svg>';
        // Shield-check: catalogue-request approval settings.
        // A folder: a collection is a place submissions are filed, which is the
        // nearest thing the icon set already has to what this means.
        // GH #597: duplicate - two overlapping pages.
        const ICON_DUPLICATE = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"></rect><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path></svg>';
        const ICON_EXPORT = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="7 10 12 15 17 10"></polyline><line x1="12" y1="15" x2="12" y2="3"></line></svg>';
        const ICON_COLLECTION ='<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"></path></svg>';
        const ICON_APPROVAL = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path><polyline points="9 12 11 14 15 10"></polyline></svg>';
        // Two people — "who is this for". Restricting a form is about an
        // AUDIENCE, not about locking it, so deliberately not a padlock.
        const ICON_AUDIENCE = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg>';

        document.addEventListener('DOMContentLoaded', function() {
            loadForms();

            // Wire column sorting
            document.querySelectorAll('.forms-table thead th[data-sort]').forEach(th => {
                th.addEventListener('click', () => {
                    const key = th.dataset.sort;
                    if (sortKey === key) {
                        sortDir = sortDir === 'asc' ? 'desc' : 'asc';
                    } else {
                        sortKey = key;
                        sortDir = 'asc';
                    }
                    render();
                });
            });
        });

        async function loadForms() {
            try {
                const res = await fetch(API_BASE + 'get_forms.php');
                const data = await res.json();
                if (data.success) {
                    allForms = data.forms || [];
                    filteredForms = allForms.slice();
                    render();
                } else {
                    document.getElementById('formsTableBody').innerHTML =
                        '<tr><td colspan="8" class="forms-empty">' + esc(window.t('forms.list.error_loading')) + '</td></tr>';
                }
            } catch (e) {
                document.getElementById('formsTableBody').innerHTML =
                    '<tr><td colspan="8" class="forms-empty">' + esc(window.t('forms.list.error_loading')) + '</td></tr>';
            }
        }

        function filterForms() {
            const q = document.getElementById('formSearch').value.trim().toLowerCase();
            if (!q) {
                filteredForms = allForms.slice();
            } else {
                filteredForms = allForms.filter(f =>
                    (f.title || '').toLowerCase().includes(q) ||
                    (f.description || '').toLowerCase().includes(q)
                );
            }
            render();
        }

        function render() {
            // Update sort indicator on the right column header
            document.querySelectorAll('.forms-table thead th').forEach(th => {
                th.classList.remove('sort-asc', 'sort-desc');
                if (th.dataset.sort === sortKey) {
                    th.classList.add(sortDir === 'asc' ? 'sort-asc' : 'sort-desc');
                    const arrow = th.querySelector('.sort-arrow');
                    if (arrow) arrow.textContent = sortDir === 'asc' ? '▲' : '▼';
                } else {
                    const arrow = th.querySelector('.sort-arrow');
                    if (arrow) arrow.textContent = '▲▼';
                }
            });

            // Sort
            const sorted = filteredForms.slice().sort((a, b) => {
                const va = sortValue(a, sortKey);
                const vb = sortValue(b, sortKey);
                if (va === vb) return 0;
                const cmp = va > vb ? 1 : -1;
                return sortDir === 'asc' ? cmp : -cmp;
            });

            const tbody = document.getElementById('formsTableBody');
            if (sorted.length === 0) {
                tbody.innerHTML = `<tr><td colspan="8"><div class="forms-empty">
                    <svg xmlns="http://www.w3.org/2000/svg" width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5">
                        <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                        <polyline points="14 2 14 8 20 8"></polyline>
                    </svg>
                    <h3>${allForms.length === 0 ? esc(window.t('forms.list.empty_none_title')) : esc(window.t('forms.list.empty_match_title'))}</h3>
                    <p>${allForms.length === 0
                        ? window.t('forms.list.empty_none_body')
                        : window.t('forms.list.empty_match_body')}</p>
                </div></td></tr>`;
                return;
            }

            tbody.innerHTML = sorted.map(f => {
                const desc = f.description ? `<small>${esc(f.description)}</small>` : '';
                const statusPill = f.is_active == 1
                    ? '<span class="ft-pill active">' + esc(window.t('forms.list.status_active')) + '</span>'
                    : '<span class="ft-pill inactive">' + esc(window.t('forms.list.status_inactive')) + '</span>';
                // A second, separate pill: being ACTIVE is the analyst-side on/off,
                // being in the CATALOGUE is a deliberate decision to offer the form
                // to customers. An internal new-starter form is active and should
                // not be on a customer's menu.
                const portalPill = f.is_portal_visible == 1
                    ? '<span class="ft-pill active" title="' + escAttr(window.t('forms.list.portal_on_title')) + '">'
                      + esc(window.t('forms.list.portal_on')) + '</span>'
                    : '';
                // Catalogue-request approval (#928): a distinct amber pill so it reads
                // as "gated", separate from being active or in the catalogue.
                // Approved by a team (GH #220) or a named person - the same pill, a different tooltip.
                const stepCount = Array.isArray(f.approval_steps) ? f.approval_steps.length : 0;
                const approvalPill = (f.requires_approval == 1 && (f.approver_id || f.approval_team_id || stepCount || f.approval_chain_id))
                    ? '<span class="ft-pill" style="background:var(--warning-bg,#fef3c7);color:var(--warning-text,#92400e);" title="'
                      + escAttr(f.approval_chain_id
                          ? window.t('forms.steps.list_chain_title', { name: f.approval_chain_name || '' })
                          : stepCount
                          ? window.t('forms.steps.list_steps_title', { n: stepCount })
                          : f.approval_team_id
                          ? window.t('forms.list.approval_team_title', { n: f.approvals_required || 1, team: f.approval_team_name || '' })
                          : window.t('forms.list.approval_on_title', { name: f.approver_name || '' })) + '">'
                      + esc(window.t('forms.list.approval_on')) + '</span>'
                    : '';

                /* Restricted to a group of people (GH #145). Its own pill rather
                   than only the row icon: whether customers can all see a form
                   is the kind of thing somebody needs to spot while scanning,
                   not find by clicking each row in turn. */
                const audiencePill = Number(f.audience_count) > 0
                    ? '<span class="ft-pill" style="background:var(--info-bg,#e0f2fe);color:var(--info-text,#075985);" title="'
                      + escAttr(window.t('forms.list.audience_on_title')) + '">'
                      + esc(window.t('forms.list.audience_on')) + '</span>'
                    : '';
                /* The collection, readable without opening anything. A closed one
                   is marked here too: otherwise the first person to learn the
                   form is not accepting submissions is whoever tried to fill it
                   in. `collection_name` is absent entirely on an install that
                   has not run DB Verification, so this renders nothing there. */
                const collectionClosed = !!f.collection_closed_datetime;
                const collectionPill = f.collection_name
                    ? '<span class="ft-pill" title="' + escAttr(f.collection_name) + '" style="'
                      + (collectionClosed
                          ? 'background:var(--surface-hover);color:var(--text-muted);'
                          : 'background:var(--forms-accent-soft);color:var(--forms-accent);')
                      + '">' + esc(f.collection_name)
                      + (collectionClosed ? ' · ' + esc(window.t('forms.collections.closed_badge')) : '')
                      + '</span>'
                    : '';
                /* Its price in the catalogue (GH #348): the state, readable while
                   scanning. The card itself is set in the editor's Catalogue tab. */
                const pricePill = f.catalogue_price_label
                    ? '<span class="ft-pill" style="background:var(--forms-accent-soft);color:var(--forms-accent);" title="'
                      + escAttr(window.t('forms.card.price_pill_title')) + '">' + esc(f.catalogue_price_label) + '</span>'
                    : '';
                return `<tr onclick="openEdit(${f.id})">
                    <td class="col-title">
                        <strong>${esc(f.title)}</strong>
                        ${desc}
                        <!-- The pills live here rather than in a 100px Status column:
                             a collection name is a sentence, and four pills in 100px
                             wrapped to one word per line. This column is the wide
                             one, and the pills describe the form. -->
                        <div class="ft-pills">${statusPill}${portalPill}${pricePill}${approvalPill}${audiencePill}${collectionPill}</div>
                    </td>
                    <td><span class="ft-pill version">v${f.version_number || 1}</span></td>
                    <td style="text-align: right;">${f.field_count}</td>
                    <td style="text-align: right;">${f.submission_count}</td>
                    <td title="${esc(fullLocalDate(f.modified_date))}">${esc(relativeDate(f.modified_date))}</td>
                    <td>${esc(f.modified_by_name || f.created_by_name || window.t('forms.list.unknown_user'))}</td>
                    <td class="col-actions" onclick="event.stopPropagation()">
                        <a class="ft-action-btn" href="<?php echo BASE_URL; ?>forms/fill.php?id=${f.id}" title="${escAttr(window.t('forms.list.fill_title'))}">${ICON_FILL}</a>
                        <a class="ft-action-btn" href="<?php echo BASE_URL; ?>forms/submissions.php?id=${f.id}" title="${escAttr(window.t('forms.list.subs_title'))}">${ICON_SUBS}</a>
                        <button class="ft-action-btn" onclick="togglePortal(${f.id}, ${f.is_portal_visible == 1 ? 0 : 1})" title="${escAttr(window.t(f.is_portal_visible == 1 ? 'forms.list.portal_remove_title' : 'forms.list.portal_add_title'))}">${f.is_portal_visible == 1 ? ICON_PORTAL_ON : ICON_PORTAL_OFF}</button>
                        <button class="ft-action-btn" onclick="openApprovalModal(${f.id})" title="${escAttr(window.t('forms.list.approval_title'))}">${ICON_APPROVAL}</button>
                        <button class="ft-action-btn${Number(f.audience_count) > 0 ? ' is-on' : ''}" onclick="openAudienceModal(${f.id})" title="${escAttr(window.t(Number(f.audience_count) > 0 ? 'forms.list.audience_on_title' : 'forms.list.audience_title'))}">${ICON_AUDIENCE}</button>
                        <button class="ft-action-btn" onclick="openCollectionModal(${f.id})" title="${escAttr(window.t('forms.pairing.title'))}">${ICON_COLLECTION}</button>
                        <button class="ft-action-btn" onclick="duplicateForm(${f.id})" title="${escAttr(window.t('forms.list.duplicate_title'))}">${ICON_DUPLICATE}</button>
                        <button class="ft-action-btn" onclick="exportForm(${f.id})" title="${escAttr(window.t('forms.list.export_title'))}">${ICON_EXPORT}</button>
                        <button class="ft-action-btn danger" onclick="confirmDelete(${f.id})" title="${escAttr(window.t('forms.list.delete_title'))}">${ICON_DELETE}</button>
                    </td>
                </tr>`;
            }).join('');
        }

        // Pick the value used for sorting. Strings normalised to
        // lowercase; counts and dates come back numeric/comparable.
        function sortValue(f, key) {
            switch (key) {
                case 'title':       return (f.title || '').toLowerCase();
                case 'version':     return Number(f.version_number) || 0;
                case 'fields':      return Number(f.field_count) || 0;
                case 'submissions': return Number(f.submission_count) || 0;
                case 'modified':    return f.modified_date || '';
                default:            return '';
            }
        }

        function openEdit(id) {
            // Somebody who may not design (#180) opens what they may read: the submissions.
            window.location.href = FORMS_MAY_DESIGN ? EDIT_BASE + '?id=' + id : '<?php echo BASE_URL; ?>forms/submissions.php?id=' + id;
        }

        // Friendly "5 minutes ago" / "2 days ago" — falls back to the
        // date once it's older than a week so dates stay readable.
        // modified_date is a server-stamped UTC timestamp (kind 1): parse
        // it as UTC and render the fallback date in the analyst's zone.
        function relativeDate(iso) {
            if (!iso) return '';
            const d = parseUTCDate(iso);
            if (!d || isNaN(d.getTime())) return iso;
            const now = new Date();
            const secs = Math.floor((now - d) / 1000);
            if (secs < 60)        return window.t('forms.list.relative_just_now');
            if (secs < 3600)      return window.t('forms.list.relative_min_ago', { n: Math.floor(secs / 60) });
            if (secs < 86400)     return window.t('forms.list.relative_hr_ago', { n: Math.floor(secs / 3600) });
            if (secs < 604800)    return window.t('forms.list.relative_days_ago', { n: Math.floor(secs / 86400) });
            return fmtDate(d);
        }

        // Full timestamp for the row's hover title — the UTC value (kind 1)
        // shown in the analyst's zone.
        function fullLocalDate(iso) {
            if (!iso) return '';
            const d = parseUTCDate(iso);
            if (!d || isNaN(d.getTime())) return iso;
            return fmtDateTime(d);
        }

        function esc(text) {
            if (text == null) return '';
            const div = document.createElement('div');
            div.textContent = String(text);
            return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }
        function escAttr(s) {
            return String(s == null ? '' : s)
                .replace(/&/g, '&amp;').replace(/"/g, '&quot;')
                .replace(/</g, '&lt;').replace(/>/g, '&gt;');
        }

        // ===== Delete =====
        /**
         * Offer a form in the portal's request catalogue, or withdraw it.
         *
         * Goes through the normal save endpoint with ONLY this field, which the
         * service treats as a partial update — nothing else about the form is
         * touched, and it can't accidentally reset a title or the fields.
         */
        async function togglePortal(id, makeVisible) {
            try {
                const response = await fetch(API_BASE + 'save_form.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ id: id, is_portal_visible: makeVisible ? 1 : 0 })
                });
                const data = await response.json();
                if (!data.success) {
                    showToast(data.error || window.t('forms.list.portal_failed'), 'error');
                    return;
                }
                showToast(window.t(makeVisible ? 'forms.list.portal_added' : 'forms.list.portal_removed'), 'success');
                loadForms();
            } catch (e) {
                showToast(window.t('forms.list.portal_failed'), 'error');
            }
        }

        // ===== Catalogue-request approval (#928) =====
        let approvalFormId = null;
        let approvalAnalysts = null;   // active analysts, fetched once and cached
        let approvalTeams = null;      // active teams with member counts (GH #220), fetched once

        async function ensureApprovalTeams() {
            if (approvalTeams) return approvalTeams;
            try {
                const data = await (await fetch(API_BASE + 'approval_teams.php')).json();
                approvalTeams = data.success ? data.teams : [];
            } catch (e) { approvalTeams = []; }
            return approvalTeams;
        }

        async function ensureApprovalAnalysts() {
            if (approvalAnalysts) return approvalAnalysts;
            try {
                const res = await fetch('<?php echo BASE_URL; ?>api/tickets/get_analysts.php');
                const data = await res.json();
                approvalAnalysts = (data.success ? data.analysts : []).filter(a => a.is_active);
            } catch (e) { approvalAnalysts = []; }
            return approvalAnalysts;
        }

        /* ══ Who may request this form (GH #145) ════════════════════════════
           Benjamin asked for it. The groups are PEOPLE groups, managed in
           Tickets → Users → Groups — the only group kind in this product that
           holds portal users as well as analysts, which is why they are the
           right thing to point at. */
        let audienceFormId = null;
        let audienceDirCount = 0;      // GH #547: directory groups offered (0 = none imported)
        let audienceDirLoaded = false; // only send dir_group_ids when the list really loaded

        async function openAudienceModal(id) {
            const form = allForms.find(f => f.id == id);
            if (!form) return;
            audienceFormId = id;

            const list = document.getElementById('audienceGroupList');
            list.innerHTML = '<div class="aud-loading">' + esc(window.t('forms.list.loading')) + '</div>';
            const dirList = document.getElementById('audienceDirList');
            dirList.innerHTML = '';
            audienceDirCount = 0; audienceDirLoaded = false;
            document.getElementById('audienceDirFilter').value = '';
            document.getElementById('audienceDirFilter').hidden = true;
            document.getElementById('audienceModal').style.display = 'flex';

            /* A restriction only bites on the CATALOGUE, so say so when the form
               is not in it — otherwise the setting is a silent no-op, which is
               the same trap the approval modal already guards against. */
            document.getElementById('audiencePortalNote').style.display =
                (form.is_portal_visible == 1) ? 'none' : '';

            try {
                const res  = await fetch(API_BASE + 'audience.php?form_id=' + id);
                const data = await res.json();
                if (!data.success) {
                    list.innerHTML = '<div class="aud-loading">' + esc(data.error || '') + '</div>';
                    return;
                }
                const chosen = new Set((data.selected || []).map(Number));
                const chosenDir = new Set((data.selected_dir || []).map(Number));
                document.getElementById('audienceRestricted').checked = chosen.size > 0 || chosenDir.size > 0;

                /* GH #547: directory groups, with where they come from and how many
                   people the import matched - a group of nobody restricts to nobody. */
                // GH #648: ticked groups first, so what the form is restricted to is
                // in view the moment the dialog opens (each list stays A-Z within that).
                const tickedFirst = (arr, set) => arr.slice().sort((a, b) => (set.has(b.id) ? 1 : 0) - (set.has(a.id) ? 1 : 0));
                const dirGroups = tickedFirst(data.directory_groups || [], chosenDir);
                audienceDirCount = dirGroups.length;
                audienceDirLoaded = true;
                dirList.innerHTML = dirGroups.map(g => `
                        <label class="aud-row" data-name="${escAttr((g.name + ' ' + (g.provider_name || '')).toLowerCase())}">
                            <input type="checkbox" value="${g.id}"${chosenDir.has(g.id) ? ' checked' : ''}>
                            <span class="aud-name">${esc(g.name)}<span class="aud-src">${esc(g.provider_name || '')}${g.is_active ? '' : ' - ' + esc(window.t('forms.audience.dir_gone'))}</span></span>
                            <span class="aud-count">${esc(window.t(
                                g.member_count === 1 ? 'forms.audience.one_person' : 'forms.audience.n_people',
                                { n: g.member_count }))}</span>
                        </label>`).join('');
                document.getElementById('audienceDirFilter').hidden = dirGroups.length <= 8;

                const peopleGroups = tickedFirst(data.groups || [], chosen);
                list.innerHTML = peopleGroups.length
                    ? peopleGroups.map(g => `
                        <label class="aud-row" data-name="${escAttr(String(g.name).toLowerCase())}">
                            <input type="checkbox" value="${g.id}"${chosen.has(g.id) ? ' checked' : ''}>
                            <span class="aud-name">${esc(g.name)}</span>
                            <span class="aud-count">${esc(window.t(
                                g.customer_count === 1 ? 'forms.audience.one_customer' : 'forms.audience.n_customers',
                                { n: g.customer_count }))}</span>
                        </label>`).join('')
                    : `<div class="aud-loading">${esc(window.t('forms.audience.no_groups'))}</div>`;

                document.getElementById('audienceGroupFilter').value = '';
                document.getElementById('audienceGroupFilter').hidden = peopleGroups.length <= 8;
                onAudienceRestrictedChange();
            } catch (e) {
                list.innerHTML = '<div class="aud-loading">' + esc(window.t('forms.audience.save_failed')) + '</div>';
            }
        }

        function onAudienceRestrictedChange() {
            const on = document.getElementById('audienceRestricted').checked;
            document.getElementById('audienceGroupsField').style.display = on ? '' : 'none';
            document.getElementById('audienceDirField').style.display = on && audienceDirCount > 0 ? '' : 'none';
            showAudienceChosen();
        }

        /** GH #648: one line naming every ticked group, in both lists, kept up to date as boxes are ticked. */
        function showAudienceChosen() {
            const p = document.getElementById('audienceChosen');
            const on = document.getElementById('audienceRestricted').checked;
            p.style.display = on ? '' : 'none';
            if (!on) return;
            const names = Array.from(document.querySelectorAll('#audienceGroupList input:checked, #audienceDirList input:checked'))
                .map(c => c.closest('.aud-row').querySelector('.aud-name').firstChild.textContent.trim());
            p.textContent = names.length ? window.t('forms.audience.chosen', { names: names.join(', ') }) : window.t('forms.audience.none_chosen');
        }
        document.getElementById('audienceModal').addEventListener('change', e => {
            if (e.target.matches('.aud-row input')) showAudienceChosen();
        });

        /** GH #547 / #648: narrows a group list as you type (a tenant can have hundreds).
         *  A ticked group is never hidden, so the filter cannot hide what the form is restricted to. */
        function filterAudienceList(inputId, listId) {
            const q = document.getElementById(inputId).value.trim().toLowerCase();
            document.querySelectorAll('#' + listId + ' .aud-row').forEach(r => {
                r.hidden = q !== '' && !r.dataset.name.includes(q) && !r.querySelector('input').checked;
            });
        }

        function closeAudienceModal() {
            document.getElementById('audienceModal').style.display = 'none';
            audienceFormId = null;
        }

        async function saveAudience() {
            if (!audienceFormId) return;
            const on  = document.getElementById('audienceRestricted').checked;
            /* Unticking "restrict" sends an EMPTY list, which is how the form
               goes back to everyone. It does not mean "leave it as it was". */
            const ids = on
                ? Array.from(document.querySelectorAll('#audienceGroupList input:checked')).map(c => Number(c.value))
                : [];
            const dirIds = on
                ? Array.from(document.querySelectorAll('#audienceDirList input:checked')).map(c => Number(c.value))
                : [];

            if (on && !ids.length && !dirIds.length) {
                showToast(window.t('forms.audience.need_group'), 'error');
                return;
            }

            const btn = document.getElementById('audienceSaveBtn');
            btn.disabled = true;
            try {
                const res = await fetch(API_BASE + 'audience.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    // dir_group_ids only when the list loaded - left out, the server keeps them.
                    body: JSON.stringify(audienceDirLoaded
                        ? { form_id: audienceFormId, group_ids: ids, dir_group_ids: dirIds }
                        : { form_id: audienceFormId, group_ids: ids })
                });
                const data = await res.json();
                if (!data.success) {
                    showToast(data.error || window.t('forms.audience.save_failed'), 'error');
                    btn.disabled = false;
                    return;
                }
                showToast(window.t(ids.length || dirIds.length ? 'forms.audience.saved_restricted' : 'forms.audience.saved_everyone'), 'success');
                closeAudienceModal();
                loadForms();
            } catch (e) {
                showToast(window.t('forms.audience.save_failed'), 'error');
            } finally {
                btn.disabled = false;
            }
        }

        let approvalChains = null;     // GH #160: named chains, fetched once
        let approvalEditor = null;     // the step list (assets/js/forms-approval-steps.js)
        let approvalPeople = false;    // GH #160 C2: manager / cost centre owner steps can be chosen
        async function ensureApprovalChains() {
            if (approvalChains) return approvalChains;
            try {
                const res = await fetch(API_BASE + 'approval_chains.php');
                const data = await res.json();
                approvalChains = data.success && data.available ? data.chains.filter(c => c.is_active) : [];
                approvalPeople = !!(data.success && data.people);
            } catch (e) { approvalChains = []; }
            return approvalChains;
        }

        async function openApprovalModal(id) {
            const form = allForms.find(f => f.id == id);
            if (!form) return;
            approvalFormId = id;

            const [analysts, teams, chains] = await Promise.all([ensureApprovalAnalysts(), ensureApprovalTeams(), ensureApprovalChains()]);
            // The questions an "Only when" can look at: this form's own, by label.
            let questions = [];
            let ccQuestions = [];   // GH #160 C2: cost-centre questions, for "The owner of a cost centre"
            try {
                const res = await fetch(API_BASE + 'get_form.php?id=' + encodeURIComponent(id));
                const data = await res.json();
                const answerable = ['text', 'textarea', 'email', 'number', 'checkbox', 'checkboxes', 'dropdown', 'radio', 'datetime', 'lookup'];
                questions = (data.success ? (data.form.fields || []) : [])
                    .filter(f => answerable.indexOf(f.field_type) !== -1 && String(f.label || '').trim())
                    .map(f => String(f.label).trim())
                    .filter((l, i, all) => all.indexOf(l) === i);
                ccQuestions = (data.success ? (data.form.fields || []) : [])
                    .filter(f => {
                        if (f.field_type !== 'lookup' || !String(f.label || '').trim()) return false;
                        try { return (JSON.parse(f.config || '{}') || {}).lookup_source === 'cost_centre'; } catch (x) { return false; }
                    })
                    .map(f => String(f.label).trim())
                    .filter((l, i, all) => all.indexOf(l) === i);
            } catch (e) { /* no questions to offer - conditions can still be removed */ }

            document.getElementById('approvalRequired').checked = (form.requires_approval == 1);
            // The form's own steps; a form from before steps opens as ONE step, set up
            // exactly as its person or team was, so saving it unchanged changes nothing.
            const steps = Array.isArray(form.approval_steps) && form.approval_steps.length
                ? form.approval_steps
                : [form.approval_team_id
                    ? { name: '', who: 'team', team_id: Number(form.approval_team_id), approvals_required: Number(form.approvals_required) || 1, rejections_required: Number(form.rejections_required) || 1, when: null, fallback: null }
                    : { name: '', who: 'person', approver_id: form.approver_id ? Number(form.approver_id) : null, exclude_requester: form.approval_exclude_requester == 1 ? 1 : 0, when: null, fallback: null }];
            approvalEditor = ApprovalSteps.mount(document.getElementById('approvalStepsEditor'), { steps, analysts, teams, questions, ccQuestions, people: approvalPeople });

            const csel = document.getElementById('approvalChainSelect');
            csel.innerHTML = '<option value="">' + esc(window.t('forms.steps.chain_none')) + '</option>'
                + chains.map(c => `<option value="${c.id}">${esc(c.name)} (${esc(window.t('forms.steps.chain_step_count', { n: c.steps.length }))})</option>`).join('');
            csel.value = form.approval_chain_id ? String(form.approval_chain_id) : '';
            document.querySelector(`input[name="approvalSource"][value="${form.approval_chain_id ? 'chain' : 'own'}"]`).checked = true;
            document.getElementById('approvalChainHint').textContent = window.t(chains.length ? 'forms.steps.chain_hint' : 'forms.steps.no_chains');
            // Approval only bites on catalogue (portal) submissions — flag it if this
            // form isn't offered in the catalogue, so the setting isn't a silent no-op.
            document.getElementById('approvalPortalNote').style.display = (form.is_portal_visible == 1) ? 'none' : '';

            onApprovalRequiredChange();
            document.getElementById('approvalModal').style.display = 'flex';
        }

        function onApprovalRequiredChange() {
            const on = document.getElementById('approvalRequired').checked;
            const chain = document.querySelector('input[name="approvalSource"]:checked')?.value === 'chain';
            document.getElementById('approvalSourceField').style.display = on ? '' : 'none';
            document.getElementById('approvalChainField').style.display = on && chain ? '' : 'none';
            document.getElementById('approvalStepsField').style.display = on && !chain ? '' : 'none';
        }

        function closeApprovalModal() {
            document.getElementById('approvalModal').style.display = 'none';
            approvalFormId = null;
        }

        async function saveApproval() {
            if (!approvalFormId) return;
            const required = document.getElementById('approvalRequired').checked;
            const chain = document.querySelector('input[name="approvalSource"]:checked')?.value === 'chain';
            const chainId = document.getElementById('approvalChainSelect').value;
            // Partial update - only the approval keys, so nothing else about the form is
            // touched (same contract as togglePortal).
            const body = { id: approvalFormId, requires_approval: required ? 1 : 0 };
            if (required && chain) {
                if (!chainId) { showToast(window.t('forms.steps.need_chain'), 'error'); return; }
                // The form's own steps are kept, so switching back restores them.
                body.approval_chain_id = Number(chainId);
            } else if (required) {
                const read = approvalEditor.read();
                if (read.error) { showToast(read.error, 'error'); return; }
                body.approval_chain_id = null;
                if (ApprovalSteps.isPlain(read.steps)) {
                    // One plain step is exactly the old setting: store it the old way, so
                    // a form saved without using steps is the form it always was.
                    const s = read.steps[0];
                    body.approval_steps = null;
                    if (s.who === 'team') {
                        Object.assign(body, { approval_team_id: s.team_id, approvals_required: s.approvals_required, rejections_required: s.rejections_required });
                    } else {
                        Object.assign(body, { approval_team_id: null, approver_id: s.approver_id, approval_exclude_requester: s.exclude_requester ? 1 : 0 });
                    }
                } else {
                    body.approval_steps = read.steps;
                }
            }
            const btn = document.getElementById('approvalSaveBtn');
            btn.disabled = true;
            try {
                const res = await fetch(API_BASE + 'save_form.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(body)
                });
                const data = await res.json();
                if (!data.success) { showToast(data.error || window.t('forms.approval.save_failed'), 'error'); btn.disabled = false; return; }
                showToast(window.t('forms.approval.saved'), 'success');
                closeApprovalModal();
                loadForms();
            } catch (e) {
                showToast(window.t('forms.approval.save_failed'), 'error');
            }
            btn.disabled = false;
        }

        // ---------------------------------------------------------------- //
        //  Collection pairing                                              //
        // ---------------------------------------------------------------- //

        let collectionFormId = 0;
        let collectionCache = null;     // fetched once per page, not per open

        async function openCollectionModal(id) {
            const form = allForms.find(f => f.id == id);
            if (!form) return;
            collectionFormId = id;

            if (collectionCache === null) {
                try {
                    const res = await fetch(API_BASE + 'get_collections.php');
                    const data = await res.json();
                    // `available` false means the schema is not there yet. An empty
                    // list is then the honest answer, and the note below says why.
                    collectionCache = (data.success && data.available) ? (data.collections || []) : [];
                } catch (e) {
                    collectionCache = [];
                }
            }

            const sel = document.getElementById('collectionSelect');
            /* "No collection" is a real choice, not an empty state - most forms
               belong to nothing, and it has to be selectable to UNPAIR one. */
            sel.innerHTML = `<option value="">${esc(window.t('forms.pairing.none'))}</option>` +
                collectionCache.map(c => {
                    const closed = c.closed_datetime
                        ? ' · ' + window.t('forms.collections.closed_badge') : '';
                    return `<option value="${c.id}">${esc(c.name)}${esc(closed)}</option>`;
                }).join('');
            sel.value = form.collection_id ? String(form.collection_id) : '';

            document.getElementById('collectionNoneNote').style.display = collectionCache.length ? 'none' : '';
            onCollectionChange();
            sel.onchange = onCollectionChange;
            document.getElementById('collectionModal').style.display = 'flex';
        }

        /* Say it while they are choosing, not after they have saved: picking a
           closed collection means this form stops taking submissions. */
        function onCollectionChange() {
            const id = document.getElementById('collectionSelect').value;
            const c = collectionCache && collectionCache.find(x => String(x.id) === String(id));
            document.getElementById('collectionClosedNote').style.display =
                (c && c.closed_datetime) ? '' : 'none';
        }

        function closeCollectionModal() {
            document.getElementById('collectionModal').style.display = 'none';
        }

        async function saveCollectionPairing() {
            if (!collectionFormId) return;
            const value = document.getElementById('collectionSelect').value;
            const btn = document.getElementById('collectionSaveBtn');
            btn.disabled = true;
            try {
                const res = await fetch(API_BASE + 'save_form.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    // Partial update — this key only, so nothing else about the form
                    // is touched. Same contract as togglePortal and saveApproval.
                    body: JSON.stringify({
                        id: collectionFormId,
                        collection_id: value === '' ? null : Number(value)
                    })
                });
                const data = await res.json();
                if (!data.success) { showToast(data.error || window.t('forms.pairing.save_failed'), 'error'); btn.disabled = false; return; }
                showToast(window.t('forms.pairing.saved'), 'success');
                closeCollectionModal();
                // The counts on the collection change too, so drop the cache.
                collectionCache = null;
                loadForms();
            } catch (e) {
                showToast(window.t('forms.pairing.save_failed'), 'error');
            }
            btn.disabled = false;
        }

        /**
         * GH #597: a new form copied from this one - questions, layout, conditions, approvals,
         * actions, audience, catalogue card. Not in the catalogue until published, in no
         * collection, no submissions. Named "Copy of ..." and opened in the editor to rename.
         */
        async function duplicateForm(id) {
            const src = (allForms || []).find(f => Number(f.id) === Number(id));
            const title = src ? window.t('forms.list.duplicate_name', { title: src.title }) : '';
            try {
                const res = await fetch(API_BASE + 'duplicate_form.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ form_id: id, title })
                });
                const data = await res.json();
                if (!data.success) { showToast(data.error || window.t('forms.toast.duplicate_failed'), 'error'); return; }
                showToast(window.t('forms.toast.form_duplicated', { title: data.title }), 'success');
                openEdit(data.id);
            } catch (e) {
                showToast(window.t('forms.toast.duplicate_failed'), 'error');
            }
        }

        /**
         * GH #672: download one form as a file. Fetched rather than followed as a link,
         * so a refusal shows as a message here instead of a page of JSON.
         */
        async function exportForm(id) {
            try {
                const res = await fetch(API_BASE + 'export_form.php?id=' + encodeURIComponent(id));
                if (!res.ok) {
                    const err = await res.json().catch(() => ({}));
                    showToast(err.error || window.t('forms.transfer.export_failed'), 'error');
                    return;
                }
                const blob = await res.blob();
                const m = /filename="([^"]+)"/.exec(res.headers.get('Content-Disposition') || '');
                const a = document.createElement('a');
                a.href = URL.createObjectURL(blob);
                a.download = m ? m[1] : 'form.json';
                document.body.appendChild(a);
                a.click();
                a.remove();
                setTimeout(() => URL.revokeObjectURL(a.href), 1000);
            } catch (e) {
                showToast(window.t('forms.transfer.export_failed'), 'error');
            }
        }

        /** GH #672: Import opens the file picker; the file is read and sent as it is. */
        function chooseImportFile() {
            const input = document.getElementById('importFormFile');
            input.value = '';
            input.click();
        }

        let importedFormId = 0;
        async function importFormFile(input) {
            const file = input.files && input.files[0];
            if (!file) return;
            let text;
            try { text = await file.text(); JSON.parse(text); }
            catch (e) { showToast(window.t('forms.transfer.not_json'), 'error'); return; }
            try {
                const res = await fetch(API_BASE + 'import_form.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: text
                });
                const data = await res.json();
                if (!data.success) {
                    showToast(window.t('forms.transfer.failed', { message: data.error || '' }), 'error');
                    return;
                }
                importedFormId = data.id;
                const left = data.left_out || [];
                if (!left.length) {
                    showToast(window.t('forms.transfer.imported_toast', { title: data.title }), 'success');
                    openEdit(data.id);
                    return;
                }
                // Something could not come across: say what, before the editor opens.
                document.getElementById('importIntro').textContent = window.t('forms.transfer.imported_intro', { title: data.title });
                document.getElementById('importLeftList').innerHTML = left.map(l =>
                    '<li>' + esc(window.t('forms.transfer.left_out.' + l.code, { field: l.field || '' })) + '</li>').join('');
                document.getElementById('importModal').style.display = 'flex';
                await loadForms();
                filterForms();   // keep whatever is typed in the search box
            } catch (e) {
                showToast(window.t('forms.transfer.failed', { message: '' }), 'error');
            }
        }
        function closeImportModal() { document.getElementById('importModal').style.display = 'none'; }
        function openImported() { if (importedFormId) openEdit(importedFormId); }

        async function confirmDelete(id) {
            const ok = await showConfirm({
                title: window.t('forms.delete.title'),
                message: window.t('forms.delete.message'),
                okLabel: window.t('forms.delete.ok'),
                okClass: 'danger'
            });
            if (!ok) return;
            try {
                const res = await fetch(API_BASE + 'delete_form.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ id })
                });
                const data = await res.json();
                if (data.success) {
                    await loadForms();
                    showToast(window.t('forms.toast.form_deleted'), 'success');
                } else {
                    showToast(data.error || window.t('forms.toast.delete_failed'), 'error');
                }
            } catch (e) {
                showToast(window.t('forms.toast.delete_failed'), 'error');
            }
        }
    </script>
    <!-- Mobile layer. Adds the views hamburger and the module drawer on a phone.
         Loaded last so it can wrap the page's own globals rather than edit them. -->
    <script src="<?php echo BASE_URL; ?>assets/js/mobile.js?v=106"></script>
</body>
</html>
