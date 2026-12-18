<?php
/**
 * Purchase orders -> Settings (6.10.0, discussion #559): General, Numbering, Statuses.
 * Each tab shows only to someone holding its permission (purchase-orders/settings/manifest.php),
 * and api/purchase-orders/settings.php checks it again.
 */
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/i18n.php';
require_once '../../includes/timezone.php';
require_once '../../includes/theme.php';
require_once '../../includes/rbac.php';
I18n::initFromSession();
Tz::init();

requireModuleAccess('purchase-orders');
$conn = connectToDatabase();
$me = (int)$_SESSION['analyst_id'];
$tabs = [];
if (analystHasCapability($conn, $me, Cap::PURCHASE_ORDERS_GENERAL))   $tabs[] = 'general';
if (analystHasCapability($conn, $me, Cap::PURCHASE_ORDERS_NUMBERING)) $tabs[] = 'numbering';
if (analystHasCapability($conn, $me, Cap::PURCHASE_ORDERS_STATUSES))  $tabs[] = 'statuses';
if (!$tabs) { header('Location: ../'); exit; }

$current_page = 'settings';
$path_prefix = '../../';
$translationNamespaces = ['common', 'purchase-orders'];
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('purchase-orders', t('purchase-orders.nav.settings'))); ?></title>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=31">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=98">
    <link rel="stylesheet" href="../../assets/css/purchase-orders.css?v=2">
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=196">
    <link rel="stylesheet" href="../../assets/css/page-shell.css?v=1">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../../assets/js/tz.js?v=5"></script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <script>window.PO_SETTINGS_API = '../../api/purchase-orders/settings.php'; window.PO_TABS = <?php echo json_encode($tabs); ?>;</script>
</head>
<body class="page-shell">
    <?php include '../includes/header.php'; ?>
    <div class="po-wrap page-shell-main">
        <div class="po-tabs" id="poTabs"></div>
        <div class="po-card"><div class="po-card-body" id="poTab">...</div></div>
    </div>
    <script src="../../assets/js/purchase-orders-settings.js?v=2"></script>
    <script src="../../assets/js/mobile.js?v=87"></script>
</body>
</html>
