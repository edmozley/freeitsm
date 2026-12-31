<?php
/**
 * Purchase orders -> Budgets (7.0.0 stage 3, discussion #533 - wiki Purchase-Orders-Design,
 * "Stage 3").
 *
 * The budgets of a budget year - each one's approved amount, what is committed, spent and
 * left, below zero in red - and, with ?id=N, one budget with the purchase orders counted
 * against it. Everyone with the module sees them; New, Edit and Delete need
 * Cap::PURCHASE_ORDERS_BUDGETS (the endpoint checks it again).
 *
 * Drawn by assets/js/purchase-orders-budgets.js from api/purchase-orders/budgets.php.
 */
session_start();
require_once '../config.php';
require_once '../includes/functions.php';
require_once '../includes/money.php';   // the currency list (favourites, then every current currency) - assets/js/money.js
require_once '../includes/i18n.php';
require_once '../includes/timezone.php';
require_once '../includes/theme.php';
require_once '../includes/rbac.php';
I18n::initFromSession();
Tz::init();

requireModuleAccess('purchase-orders');

$current_page = 'budgets';
$path_prefix = '../';
$translationNamespaces = ['common', 'purchase-orders'];
$B = function (string $k, array $p = []) { return htmlspecialchars(t('purchase-orders.budgets.' . $k, $p)); };
$budgetId = (int)($_GET['id'] ?? 0);
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('purchase-orders', t('purchase-orders.nav.budgets'))); ?></title>
    <link rel="stylesheet" href="../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../assets/css/purchase-orders.css?v=32">
    <link rel="stylesheet" href="../assets/css/mobile.css?v=216">
    <link rel="stylesheet" href="../assets/css/page-shell.css?v=1">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <?php echo Money::scriptTag(); ?>
    <script src="../assets/js/money.js?v=1"></script>
    <script>window.PO_BUDGETS_API = '../api/purchase-orders/budgets.php'; window.PO_BUDGET_ID = <?php echo $budgetId; ?>; window.PO_ROOT = '../';</script>
</head>
<body class="page-shell">
    <?php include 'includes/header.php'; ?>
    <?php require_once __DIR__ . '/../includes/action_row.php';
          if (!$budgetId) renderActionRow(t('purchase-orders.nav.budgets'), [actionRowNew('', t('purchase-orders.budgets.new'), false, 'bdNew') + ['hidden' => true]]);   // purchase-orders-budgets.js unhides it for Cap::PURCHASE_ORDERS_BUDGETS ?>
    <div class="po-wrap page-shell-main">
        <?php if ($budgetId): ?>
        <a class="po-back" href="budgets.php">&larr; <?php echo htmlspecialchars(t('purchase-orders.nav.budgets')); ?></a>
        <div id="bdView"><div class="po-card"><div class="po-empty small">...</div></div></div>
        <?php else: ?>
        <div class="po-top">
            <select id="bdYear" aria-label="<?php echo $B('year'); ?>"></select>
            <input type="search" id="bdSearch" placeholder="<?php echo $B('search'); ?>" aria-label="<?php echo $B('search'); ?>">
            <span class="po-showing" id="bdShowing"></span>
        </div>
        <div id="bdTotals"></div>
        <div class="po-card" id="bdList"><div class="po-empty small">...</div></div>
        <?php endif; ?>
    </div>

    <!-- A budget -->
    <div class="modal" id="bdModal" aria-hidden="true">
        <div class="modal-content po-set-modal">
            <div class="modal-header" id="bmTitle"></div>
            <div class="modal-body">
                <input type="hidden" id="bmId">
                <div class="form-group"><label for="bmName"><?php echo $B('name'); ?></label><input type="text" id="bmName" maxlength="150" placeholder="<?php echo $B('name_ph'); ?>"></div>
                <div class="po-bd-grid">
                    <div class="form-group"><label for="bmYear"><?php echo $B('year'); ?></label><select id="bmYear"></select><p class="po-set-hint" id="bmYearHint"></p></div>
                    <div class="form-group"><label for="bmCurrency"><?php echo htmlspecialchars(t('purchase-orders.field.currency')); ?></label><select id="bmCurrency"></select></div>
                    <div class="form-group"><label for="bmAmount"><?php echo $B('amount'); ?></label><input type="number" id="bmAmount" min="0" step="0.01"></div>
                    <div class="form-group"><label for="bmCostCentre"><?php echo htmlspecialchars(t('purchase-orders.field.cost_centre')); ?></label><select id="bmCostCentre"><option value=""><?php echo htmlspecialchars(t('purchase-orders.field.none')); ?></option></select></div>
                    <div class="form-group"><label for="bmOwner"><?php echo $B('owner'); ?></label><select id="bmOwner"><option value=""><?php echo htmlspecialchars(t('purchase-orders.field.none')); ?></option></select></div>
                </div>
                <div id="bmNumbering" class="po-bd-grid"></div>
                <div class="form-group"><label for="bmNotes"><?php echo htmlspecialchars(t('purchase-orders.field.notes')); ?></label><textarea id="bmNotes" rows="3"></textarea></div>
                <label class="po-set-check"><input type="checkbox" id="bmActive" checked> <?php echo $B('open'); ?></label>
                <p class="po-set-hint"><?php echo $B('open_hint'); ?></p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary po-set-left" id="bmDelete" hidden><?php echo htmlspecialchars(t('common.delete')); ?></button>
                <button type="button" class="btn btn-secondary" data-po-close="bdModal"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
                <button type="button" class="btn btn-primary" id="bmSave"><?php echo htmlspecialchars(t('common.save')); ?></button>
            </div>
        </div>
    </div>

    <script src="../assets/js/purchase-orders-budgets.js?v=4"></script>
    <script src="../assets/js/mobile.js?v=100"></script>
</body>
</html>
