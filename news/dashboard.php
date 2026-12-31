<?php
/**
 * News - the Dashboard (wiki News-Design, stage 1). The tiles (each opens the stories filtered),
 * the live stories still waiting for "I've read this" with how far along each is, and what is
 * live or scheduled. Drawn by assets/js/news.js (NW_PAGE 'dashboard') from
 * api/news/stories.php?action=dashboard.
 */
session_start();
require_once '../config.php';
require_once '../includes/functions.php';
require_once '../includes/i18n.php';
require_once '../includes/timezone.php';
require_once '../includes/theme.php';
require_once '../includes/rbac.php';
require_once '../includes/services/news.php';
I18n::initFromSession();
Tz::init();

requireModuleAccess('news');
$conn = connectToDatabase();
$ready = NewsService::ready($conn);
$mayWrite = $ready && NewsService::canWrite($conn, (int)$_SESSION['analyst_id']);

$current_page = 'dashboard';
$path_prefix = '../';
$translationNamespaces = ['common', 'news'];
$L = function (string $k, array $p = []) { return htmlspecialchars(t('news.' . $k, $p)); };
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('news', t('news.nav.dashboard'))); ?></title>
    <link rel="stylesheet" href="../assets/css/theme.css?v=35">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../assets/css/news.css?v=3">
    <link rel="stylesheet" href="../assets/css/mobile.css?v=219">
    <link rel="stylesheet" href="../assets/css/page-shell.css?v=1">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <script>window.NW_API = '../api/news/stories.php'; window.NW_PAGE = 'dashboard';</script>
</head>
<body class="page-shell" data-mobile-module="news">
    <?php include 'includes/header.php'; ?>
    <?php require_once __DIR__ . '/../includes/action_row.php';
          renderActionRow(t('news.nav.dashboard'), $mayWrite ? [['label' => t('news.list.new'), 'title' => t('news.list.new_title'), 'primary' => true, 'id' => 'nwNew']] : [], ['accent' => 'news']); ?>
    <div class="nw-wrap page-shell-main">
<?php if (!$ready): ?>
        <div class="nw-empty"><?php echo $L('not_ready'); ?></div>
<?php else: ?>
        <div class="nw-tiles" id="nwTiles"></div>
        <h2 class="nw-h2"><?php echo $L('dashboard.confirm_h'); ?></h2>
        <div class="nw-cards" id="nwConfirm"></div>
        <h2 class="nw-h2"><?php echo $L('dashboard.recent_h'); ?></h2>
        <div id="nwRecent"></div>
<?php endif; ?>
    </div>
<?php if ($ready): include __DIR__ . '/includes/new_dialog.php'; ?>
    <script src="../assets/js/news.js?v=2"></script>
<?php endif; ?>
    <script src="../assets/js/mobile.js?v=103"></script>
</body>
</html>
