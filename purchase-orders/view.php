<?php
/**
 * Purchase orders - one PO (7.0.0, discussion #559): details, line items, documents (the
 * original locked), linked records and history. Drawn by assets/js/purchase-orders.js.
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
    <script>window.PO_API = '../api/purchase-orders/po.php'; window.PO_PAGE = 'view'; window.PO_ID = <?php echo $poId; ?>; window.PO_ROOT = '../';</script>
</head>
<body class="page-shell">
    <?php include 'includes/header.php'; ?>

    <!-- 7.0.0 stage 4: Ask AI on a PO - the same slide-in panel as the Projects and CMDB assistants
         (.ai-chat-* in inbox.css); behaviour in purchase-orders-assistant.js -->
    <div class="ai-chat-overlay" id="paOverlay"></div>
    <div class="ai-chat-panel po-pa" id="paPanel" role="dialog" aria-labelledby="paHeading">
        <div class="ai-chat-header">
            <div class="ai-chat-title" id="paHeading">
                <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path></svg>
                <?php echo htmlspecialchars(t('purchase-orders.assistant.title')); ?>
            </div>
            <button type="button" class="po-pa-clear" id="paClear" title="<?php echo htmlspecialchars(t('purchase-orders.assistant.clear_hint')); ?>"><?php echo htmlspecialchars(t('purchase-orders.assistant.clear')); ?></button>
            <button type="button" class="ai-chat-close" id="paClose" aria-label="<?php echo htmlspecialchars(t('common.close')); ?>">&times;</button>
        </div>
        <div class="po-pa-flags"><span id="paMemory" hidden><?php echo htmlspecialchars(t('purchase-orders.assistant.remembers')); ?></span><span id="paShared" hidden><?php echo htmlspecialchars(t('purchase-orders.assistant.shared')); ?></span></div>
        <div class="po-pa-checks" id="paChecks" hidden></div>
        <div class="ai-chat-messages" id="paMessages" aria-live="polite"></div>
        <div class="po-pa-chips" id="paChips"></div>
        <div class="ai-chat-input-area">
            <textarea id="paInput" rows="2" maxlength="4000" placeholder="<?php echo htmlspecialchars(t('purchase-orders.assistant.placeholder')); ?>" aria-label="<?php echo htmlspecialchars(t('purchase-orders.assistant.placeholder')); ?>"></textarea>
            <button type="button" class="ai-chat-send" id="paSend" aria-label="<?php echo htmlspecialchars(t('purchase-orders.assistant.send')); ?>">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="22" y1="2" x2="11" y2="13"></line><polygon points="22 2 15 22 11 13 2 9 22 2"></polygon></svg>
            </button>
        </div>
        <p class="po-pa-foot"><?php echo htmlspecialchars(t('purchase-orders.assistant.foot')); ?></p>
    </div>

    <div class="po-wrap page-shell-main">
        <a class="po-back" href="./">&larr; <?php echo htmlspecialchars(t('purchase-orders.view.back')); ?></a>
        <div id="poView"><div class="po-card"><div class="po-empty small">...</div></div></div>
        <?php if ($poId > 0 && analystCanAccessModule(connectToDatabase(), (int)$_SESSION['analyst_id'], 'logistics')): /* Logistics #554: the shipments linked to this record (linked from the shipment's own page) */ ?>
        <div id="poShipments" class="lg-linked-shipments"></div>
        <link rel="stylesheet" href="../assets/css/po-links.css?v=1">
        <script src="../assets/js/shipment-links.js?v=3"></script>
        <script>ShipmentLinks.mount(document.getElementById('poShipments'), { kind: 'purchase_order', id: <?php echo (int)$poId; ?>, base: '../', hideEmpty: true });</script>
        <?php endif; ?>
    </div>
    <script src="../assets/js/pdf-writer.js?v=4"></script><?php /* 7.0.0 slice 6: the signed approval PDF, made from the record's own data */ ?>
    <?php /* Discussion #603: the shared viewer, for opening a document in a floating window instead of downloading it. */ ?>
    <link rel="stylesheet" href="../assets/css/float-window.css?v=3">
    <script src="../assets/js/float-window.js?v=3"></script>
    <script src="../assets/js/files-icons.js?v=4"></script>
    <script src="../assets/js/files-viewer.js?v=13"></script>
    <script src="../assets/js/purchase-orders.js?v=42"></script>
    <script src="../assets/js/purchase-orders-assistant.js?v=2"></script>
    <script src="../assets/js/mobile.js?v=106"></script>
</body>
</html>
