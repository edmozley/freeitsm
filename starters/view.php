<?php
/**
 * Starters & leavers - one case (4.6.0).
 *
 * The person, the date, how far the work has got, and the four things a case
 * pulls together from other modules: its steps (Tasks), the kit the person holds
 * (Assets), their account (Users) and its documents (the shared documents panel).
 * Drawn by assets/js/starters-view.js from api/starters/get.php.
 */
session_start();
require_once '../config.php';
require_once '../includes/functions.php';
require_once '../includes/i18n.php';
require_once '../includes/theme.php';
require_once '../includes/timezone.php';
require_once '../includes/documents_panel.php';
I18n::initFromSession();
Tz::init();

requireModuleAccess('starters');

$current_page = 'cases';
$path_prefix = '../';
$translationNamespaces = ['common', 'starters'];
$caseId = (int)($_GET['id'] ?? 0);
$tt = fn(string $k) => htmlspecialchars(t('starters.' . $k));
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo BASE_URL; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('starters')); ?></title>
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <link rel="stylesheet" href="../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../assets/css/starters.css?v=9">
    <link rel="stylesheet" href="../assets/css/task-side-panel.css?v=1">
    <link rel="stylesheet" href="../assets/css/mobile.css?v=217">
</head>
<body data-mobile-module="starters" data-mobile-page="starters-case">
    <?php include 'includes/header.php'; ?>

    <div class="jml-shell">
        <div class="jml-shell-pad">
            <a class="jml-back" href="./"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M15 18l-6-6 6-6"/></svg><?php echo $tt('view.back'); ?></a>
            <div id="jmlCase" aria-live="polite"></div>
            <?php if ($caseId > 0 && analystCanAccessModule(connectToDatabase(), (int)$_SESSION['analyst_id'], 'logistics')): /* Logistics #554: the shipments linked to this record (linked from the shipment's own page) */ ?>
        <div id="jmlShipments" class="lg-linked-shipments"></div>
        <link rel="stylesheet" href="../assets/css/po-links.css?v=1">
        <script src="../assets/js/shipment-links.js?v=3"></script>
        <script>ShipmentLinks.mount(document.getElementById('jmlShipments'), { kind: 'jml_case', id: <?php echo (int)$caseId; ?>, base: '../', hideEmpty: true });</script>
        <?php endif; ?>
        </div>
    </div>

    <div class="modal jml-modal" id="jmlRecoverModal" role="dialog" aria-modal="true" aria-labelledby="jmlRecoverTitle">
        <div class="modal-content" style="max-width:480px">
            <div class="modal-header" id="jmlRecoverTitle"></div>
            <div class="modal-body">
                <p class="jml-muted" id="jmlRecoverBody" style="margin-top:0"></p>
                <div class="jml-field" id="jmlRecoverStatusField">
                    <label for="jmlRecoverStatus"><?php echo $tt('view.kit_recover_status'); ?></label>
                    <select id="jmlRecoverStatus"></select>
                </div>
                <div class="jml-error" id="jmlRecoverError" hidden></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close><?php echo $tt('new.cancel'); ?></button>
                <button type="button" class="btn btn-primary jml-btn primary" id="jmlRecoverGo"><?php echo $tt('view.kit_recover'); ?></button>
            </div>
        </div>
    </div>

    <?php /* GH #588: change the case's details after it was opened */ ?>
    <div class="modal jml-modal" id="jmlEditModal" role="dialog" aria-modal="true" aria-labelledby="jmlEditTitle">
        <div class="modal-content" style="max-width:560px">
            <div class="modal-header" id="jmlEditTitle"><?php echo $tt('view.edit_title'); ?></div>
            <div class="modal-body">
                <div id="jmlEditPerson">
                    <div class="jml-row">
                        <div class="jml-field"><label for="jmlEditName"><?php echo $tt('new.name'); ?></label><input type="text" id="jmlEditName" maxlength="255" autocomplete="off"></div>
                        <div class="jml-field"><label for="jmlEditEmail"><?php echo $tt('new.email'); ?></label><input type="email" id="jmlEditEmail" maxlength="255" autocomplete="off"></div>
                    </div>
                </div>
                <p class="jml-muted" id="jmlEditFromUsers" hidden style="margin-top:0"><?php echo $tt('view.edit_from_users'); ?></p>
                <div class="jml-field"><label for="jmlEditJob"><?php echo $tt('new.job_title'); ?></label><input type="text" id="jmlEditJob" maxlength="150" autocomplete="off"></div>
                <div class="jml-row">
                    <div class="jml-field"><label for="jmlEditDate" id="jmlEditDateLabel"></label><input type="date" id="jmlEditDate"></div>
                    <div class="jml-field"><label for="jmlEditOwner"><?php echo $tt('new.owner'); ?></label><select id="jmlEditOwner"></select></div>
                </div>
                <label class="jml-check" id="jmlEditMoveRow" hidden>
                    <input type="checkbox" id="jmlEditMove" checked>
                    <span><?php echo $tt('view.edit_move'); ?><span class="jml-hint" id="jmlEditMoveHint"></span></span>
                </label>
                <div class="jml-field"><label for="jmlEditNotes"><?php echo $tt('new.notes'); ?></label><textarea id="jmlEditNotes" maxlength="5000"></textarea></div>
                <div class="jml-error" id="jmlEditError" hidden></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close><?php echo $tt('new.cancel'); ?></button>
                <button type="button" class="btn btn-primary jml-btn primary" id="jmlEditSave"><?php echo $tt('view.edit_save'); ?></button>
            </div>
        </div>
    </div>

    <script>window.JML_CASE_ID = <?php echo $caseId; ?>;</script>
    <script src="../assets/js/starters.js?v=3"></script>
    <script src="../assets/js/task-side-panel.js?v=1"></script>
    <script src="../assets/js/starters-view.js?v=8"></script>
    <?php documentsPanelAssets('../'); ?>
    <script src="../assets/js/mobile.js?v=101"></script>
</body>
</html>
