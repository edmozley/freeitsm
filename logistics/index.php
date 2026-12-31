<?php
/**
 * Logistics - the shipments list (#554, wiki Asset-Logistics-Design). Full width: Quick Track and
 * the tiles live on the Dashboard (dashboard.php); a tile opens this list as index.php?tile=<key>.
 * Drawn by assets/js/logistics.js (LG_PAGE 'list') from api/logistics/shipments.php.
 */
session_start();
require_once '../config.php';
require_once '../includes/functions.php';
require_once '../includes/i18n.php';
require_once '../includes/timezone.php';
require_once '../includes/theme.php';
require_once '../includes/rbac.php';
require_once '../includes/services/logistics.php';
I18n::initFromSession();
Tz::init();

requireModuleAccess('logistics');
$conn = connectToDatabase();
$ready = LogisticsService::ready($conn);
$mayShip = analystHasCapability($conn, (int)$_SESSION['analyst_id'], Cap::LOGISTICS_SHIP);

$current_page = 'list';
$path_prefix = '../';
$translationNamespaces = ['common', 'logistics'];
$L = function (string $k, array $p = []) { return htmlspecialchars(t('logistics.' . $k, $p)); };
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('logistics')); ?></title>
    <link rel="stylesheet" href="../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../assets/css/logistics.css?v=8">
    <link rel="stylesheet" href="../assets/css/mobile.css?v=222">
    <link rel="stylesheet" href="../assets/css/page-shell.css?v=1">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <script>window.LG_API = '../api/logistics/shipments.php'; window.LG_PAGE = 'list'; window.LG_SHIP = <?php echo $mayShip ? 'true' : 'false'; ?>;</script>
</head>
<body class="page-shell">
    <?php include 'includes/header.php'; ?>
    <?php require_once __DIR__ . '/../includes/action_row.php';
          renderActionRow(t('logistics.nav.list'), $mayShip && $ready ? [actionRowNew('view.php?new=1', t('logistics.form.new_title'), true, 'lgNew')] : []); ?>
    <div class="lg-wrap page-shell-main">
<?php if (!$ready): ?>
        <div class="lg-empty"><?php echo $L('not_ready'); ?></div>
<?php else: ?>
        <div class="lg-bar">
            <input type="search" id="lgSearch" placeholder="<?php echo $L('list.search'); ?>" aria-label="<?php echo $L('list.search'); ?>">
            <select id="lgState" aria-label="<?php echo $L('view.state'); ?>"><option value=""><?php echo $L('list.all_states'); ?></option></select>
            <select id="lgDirection" aria-label="<?php echo $L('form.direction'); ?>">
                <option value=""><?php echo $L('list.all_directions'); ?></option>
                <option value="in"><?php echo $L('direction.in'); ?></option>
                <option value="out"><?php echo $L('direction.out'); ?></option>
                <option value="transfer"><?php echo $L('direction.transfer'); ?></option>
            </select>
            <label class="lg-check"><input type="checkbox" id="lgOpen" checked> <?php echo $L('list.open_only'); ?></label>
            <span class="lg-dim" id="lgCount"></span>
            <span class="lg-showing" id="lgShowing" hidden></span>
        </div>
        <div id="lgList"></div>
<?php endif; ?>
    </div>
<?php if ($ready): ?>
    <script src="../assets/js/logistics.js?v=6"></script>
<?php endif; ?>
    <script src="../assets/js/mobile.js?v=106"></script>
</body>
</html>
