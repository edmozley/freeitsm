<?php
/**
 * Purchase orders - register (no id) or edit a PO (7.0.0, discussion #559).
 * Needs Cap::PURCHASE_ORDERS_REGISTER; the endpoint checks it again on save.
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
if (!analystHasCapability(connectToDatabase(), (int)$_SESSION['analyst_id'], Cap::PURCHASE_ORDERS_REGISTER)) {
    header('Location: ./');
    exit;
}

$current_page = 'list';
$path_prefix = '../';
$translationNamespaces = ['common', 'purchase-orders'];
$poId = (int)($_GET['id'] ?? 0);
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
    <link rel="stylesheet" href="../assets/css/mobile.css?v=222">
    <link rel="stylesheet" href="../assets/css/page-shell.css?v=1">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <?php echo Money::scriptTag(); ?>
    <script src="../assets/js/money.js?v=1"></script>
    <script>window.PO_API = '../api/purchase-orders/po.php'; window.PO_PAGE = 'edit'; window.PO_ID = <?php echo $poId; ?>; window.PO_ROOT = '../';</script>
</head>
<body class="page-shell">
    <?php include 'includes/header.php'; ?>
    <div class="po-wrap page-shell-main">
        <a class="po-back" href="<?php echo $poId ? 'view.php?id=' . $poId : './'; ?>">&larr; <?php echo htmlspecialchars(t('purchase-orders.view.back')); ?></a>
        <div class="po-card po-form"><div class="po-card-head"><h2 id="poFormTitle"></h2></div><div class="po-card-body" id="poForm">...</div></div>
    </div>
    <script src="../assets/js/purchase-orders.js?v=42"></script>
    <script src="../assets/js/mobile.js?v=106"></script>
</body>
</html>
