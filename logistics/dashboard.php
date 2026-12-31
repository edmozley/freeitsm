<?php
/**
 * Logistics - the Dashboard (22 Dec 2026, on the pattern of purchase-orders/dashboard.php).
 *
 * The tiles: one count each (LogisticsService::TILES - open, being prepared, in transit,
 * delivered but not received, exceptions, waiting for acknowledgement, overdue, closed lately),
 * each a link that opens the list already filtered (index.php?tile=...). Under them, Quick
 * Track - moved here from the top of the list so the list can use the whole screen.
 * Drawn by assets/js/logistics.js (LG_PAGE 'dashboard') from api/logistics/shipments.php.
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

$current_page = 'dashboard';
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
    <title><?php echo htmlspecialchars(pageTitle('logistics', t('logistics.nav.dashboard'))); ?></title>
    <link rel="stylesheet" href="../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../assets/css/logistics.css?v=8">
    <link rel="stylesheet" href="../assets/css/mobile.css?v=217">
    <link rel="stylesheet" href="../assets/css/page-shell.css?v=1">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <script>window.LG_API = '../api/logistics/shipments.php'; window.LG_PAGE = 'dashboard'; window.LG_SHIP = false;</script>
</head>
<body class="page-shell">
    <?php include 'includes/header.php'; ?>
    <?php require_once __DIR__ . '/../includes/action_row.php';
          renderActionRow(t('logistics.nav.dashboard'), []); ?>
    <div class="lg-wrap page-shell-main">
<?php if (!$ready): ?>
        <div class="lg-empty"><?php echo $L('not_ready'); ?></div>
<?php else: ?>
        <div class="lg-tiles" id="lgTiles"></div>
        <section class="lg-card lg-quick" aria-labelledby="lgQuickTitle">
            <h2 id="lgQuickTitle"><?php echo $L('quick.title'); ?></h2>
            <p class="lg-dim"><?php echo $L('quick.hint'); ?></p>
            <form id="lgQuickForm" class="lg-bar">
                <input type="search" id="lgQuickRef" maxlength="100" placeholder="<?php echo $L('quick.placeholder'); ?>" aria-label="<?php echo $L('quick.placeholder'); ?>" autocomplete="off">
                <button type="submit" class="btn btn-secondary"><?php echo $L('quick.go'); ?></button>
            </form>
            <div id="lgQuickOut"></div>
        </section>
<?php endif; ?>
    </div>
<?php if ($ready): ?>
    <script src="../assets/js/logistics.js?v=6"></script>
<?php endif; ?>
    <script src="../assets/js/mobile.js?v=101"></script>
</body>
</html>
