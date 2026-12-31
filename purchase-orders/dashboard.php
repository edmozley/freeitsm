<?php
/**
 * Purchase orders - the Dashboard (7.0.0, discussion #559).
 *
 * The tiles (@acelr22) moved here from the top of the list: each one opens the list already
 * filtered (index.php?tile=...). Under them, every PO at a glance - the same panel an
 * organisation gets when its name is clicked in the list (counts, value issued and received,
 * by month, by status), plus the busiest organisations of the last 12 months, each opening
 * its own panel. Drawn by assets/js/purchase-orders.js (PO_PAGE 'dashboard') from
 * api/purchase-orders/po.php (dashboard + overview). GH #614: a cost centre filter (?cost_centre_id=,
 * a cost centre's id or 'none') over all of it, and By cost centre - every cost centre's POs and value.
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

$current_page = 'dashboard';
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
    <link rel="stylesheet" href="../assets/css/mobile.css?v=217">
    <link rel="stylesheet" href="../assets/css/page-shell.css?v=1">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <?php echo Money::scriptTag(); ?>
    <script src="../assets/js/money.js?v=1"></script>
    <script>window.PO_API = '../api/purchase-orders/po.php'; window.PO_PAGE = 'dashboard'; window.PO_ROOT = '../';</script>
</head>
<body class="page-shell">
    <?php include 'includes/header.php'; ?>
    <?php require_once __DIR__ . '/../includes/action_row.php';
          renderActionRow(t('purchase-orders.nav.dashboard'), []); ?>
    <div class="po-wrap page-shell-main">
        <?php /* GH #614: one cost centre (a site, a department), the POs with none, or all of them -
                 the tiles, the charts and the list a tile opens all follow it. */ ?>
        <div class="po-top">
            <label for="poDashCc" class="po-dim"><?php echo htmlspecialchars(t('purchase-orders.field.cost_centre')); ?></label>
            <select id="poDashCc">
                <option value=""><?php echo htmlspecialchars(t('purchase-orders.list.all_cost_centres')); ?></option>
                <option value="none"><?php echo htmlspecialchars(t('purchase-orders.list.no_cost_centre')); ?></option>
            </select>
        </div>
        <div class="po-tiles" id="poTiles"></div>
        <div id="poParty"><div class="po-card"><div class="po-empty small">...</div></div></div>
        <div id="poByCc"></div>
    </div>
    <script src="../assets/js/purchase-orders.js?v=42"></script>
    <script src="../assets/js/mobile.js?v=101"></script>
</body>
</html>
