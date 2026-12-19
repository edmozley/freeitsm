<?php
/**
 * Purchase orders - one PO (7.0.0, discussion #559): details, line items, documents (the
 * original locked), linked records and history. Drawn by assets/js/purchase-orders.js.
 */
session_start();
require_once '../config.php';
require_once '../includes/functions.php';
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
$poId = (int)($_GET['id'] ?? 0);
// Recently viewed (entityVisit never throws): only a PO this analyst may actually see.
if ($poId > 0) {
    require_once '../includes/recent_trail.php';
    require_once '../includes/services/purchase_orders.php';
    $conn = connectToDatabase();
    if (PurchaseOrdersService::canSee($conn, (int)$_SESSION['analyst_id'], $poId)) entityVisit('purchase_order', $poId, $conn);
}
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('purchase-orders')); ?></title>
    <link rel="stylesheet" href="../assets/css/theme.css?v=31">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=98">
    <link rel="stylesheet" href="../assets/css/purchase-orders.css?v=13">
    <link rel="stylesheet" href="../assets/css/mobile.css?v=196">
    <link rel="stylesheet" href="../assets/css/page-shell.css?v=1">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <script>window.PO_API = '../api/purchase-orders/po.php'; window.PO_PAGE = 'view'; window.PO_ID = <?php echo $poId; ?>; window.PO_ROOT = '../';</script>
</head>
<body class="page-shell">
    <?php include 'includes/header.php'; ?>
    <div class="po-wrap page-shell-main">
        <a class="po-back" href="./">&larr; <?php echo htmlspecialchars(t('purchase-orders.view.back')); ?></a>
        <div id="poView"><div class="po-card"><div class="po-empty small">...</div></div></div>
    </div>
    <script src="../assets/js/pdf-writer.js?v=4"></script><?php /* 7.0.0 slice 6: the signed approval PDF, made from the record's own data */ ?>
    <script src="../assets/js/purchase-orders.js?v=16"></script>
    <script src="../assets/js/mobile.js?v=87"></script>
</body>
</html>
