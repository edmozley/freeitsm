<?php
/**
 * Purchase orders - the list (7.0.0, discussion #559). The tiles are on the Dashboard (dashboard.php).
 *
 * Tiles (@acelr22): received, awaiting registration or documents, each approval status,
 * returned, overdue, fully approved - each one filters the list below. Drawn by
 * assets/js/purchase-orders.js from api/purchase-orders/po.php.
 */
session_start();
require_once '../config.php';
require_once '../includes/functions.php';
require_once '../includes/money.php';
require_once '../includes/i18n.php';
require_once '../includes/timezone.php';
require_once '../includes/theme.php';
require_once '../includes/rbac.php';
I18n::initFromSession();
Tz::init();

requireModuleAccess('purchase-orders');

$current_page = 'list';
$path_prefix = '../';
$translationNamespaces = ['common', 'purchase-orders'];
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('purchase-orders')); ?></title>
    <link rel="stylesheet" href="../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../assets/css/purchase-orders.css?v=32">
    <link rel="stylesheet" href="../assets/css/mobile.css?v=219">
    <link rel="stylesheet" href="../assets/css/page-shell.css?v=1">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <?php echo Money::scriptTag(); ?>
    <script src="../assets/js/money.js?v=1"></script>
    <script>window.PO_API = '../api/purchase-orders/po.php'; window.PO_PAGE = 'list'; window.PO_ROOT = '../';</script>
</head>
<body class="page-shell">
    <?php include 'includes/header.php'; ?>
    <?php /* The action row (UI-Style-Guide section 2): New on the far right, hidden until
             the list says this person may register (purchase-orders.js unhides #poRegister). */
          require_once __DIR__ . '/../includes/action_row.php';
          renderActionRow(t('purchase-orders.title'), [actionRowNew('edit.php', t('purchase-orders.form.register_title'), true, 'poRegister') + ['hidden' => true]]); ?>
    <div class="po-wrap page-shell-main">
        <?php /* 7.0.0: the tiles moved to the Dashboard (dashboard.php); a tile there opens this list as ?tile=... */ ?>
        <div class="po-top">
            <input type="search" id="poSearch" placeholder="<?php echo htmlspecialchars(t('purchase-orders.list.search')); ?>" aria-label="<?php echo htmlspecialchars(t('purchase-orders.list.search')); ?>">
            <select id="poStatus" aria-label="<?php echo htmlspecialchars(t('purchase-orders.field.status')); ?>"><option value=""><?php echo htmlspecialchars(t('purchase-orders.list.all_statuses')); ?></option></select>
            <select id="poDirection" aria-label="<?php echo htmlspecialchars(t('purchase-orders.field.direction')); ?>">
                <option value=""><?php echo htmlspecialchars(t('purchase-orders.list.all_directions')); ?></option>
                <option value="received"><?php echo htmlspecialchars(t('purchase-orders.direction.received')); ?></option>
                <option value="issued"><?php echo htmlspecialchars(t('purchase-orders.direction.issued')); ?></option>
            </select>
            <?php /* 7.1: one cost centre, or the POs with none (so they can be found and fixed) */ ?>
            <select id="poCostCentre" aria-label="<?php echo htmlspecialchars(t('purchase-orders.field.cost_centre')); ?>">
                <option value=""><?php echo htmlspecialchars(t('purchase-orders.list.all_cost_centres')); ?></option>
                <option value="none"><?php echo htmlspecialchars(t('purchase-orders.list.no_cost_centre')); ?></option>
            </select>
            <?php /* #637 (discussion): From / To on the date you choose - PO date unless another is picked */ ?>
            <span class="po-dates">
                <select id="poDateField" aria-label="<?php echo htmlspecialchars(t('purchase-orders.list.date_field')); ?>" title="<?php echo htmlspecialchars(t('purchase-orders.list.date_field')); ?>">
                    <option value="po_date"><?php echo htmlspecialchars(t('purchase-orders.field.po_date')); ?></option>
                    <option value="expected"><?php echo htmlspecialchars(t('purchase-orders.field.expected_delivery_date')); ?></option>
                    <option value="delivered"><?php echo htmlspecialchars(t('purchase-orders.field.delivered_date')); ?></option>
                    <option value="created"><?php echo htmlspecialchars(t('purchase-orders.list.date_created')); ?></option>
                </select>
                <label><?php echo htmlspecialchars(t('purchase-orders.list.date_from')); ?> <input type="date" id="poFrom"></label>
                <label><?php echo htmlspecialchars(t('purchase-orders.list.date_to')); ?> <input type="date" id="poTo"></label>
            </span>
            <span class="po-showing" id="poShowing"></span>
        </div>
        <div id="poParty"></div><?php /* 7.0.0: one organisation at a glance, when its name in From / to is clicked */ ?>
        <div class="po-card" id="poList"><div class="po-empty small">...</div></div>
    </div>
    <script src="../assets/js/purchase-orders.js?v=42"></script>
    <script src="../assets/js/mobile.js?v=103"></script>
</body>
</html>
