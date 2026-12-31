<?php
/**
 * News - the stories (wiki News-Design, stage 1): every story this analyst may see, pinned and
 * newest first, with its state, who it is for, and how many have read and confirmed it.
 * New opens the template picker for someone allowed to write. Drawn by assets/js/news.js
 * (NW_PAGE 'list') from api/news/stories.php.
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

$current_page = 'list';
$path_prefix = '../';
$translationNamespaces = ['common', 'news'];
$L = function (string $k, array $p = []) { return htmlspecialchars(t('news.' . $k, $p)); };
$state = in_array($_GET['state'] ?? '', ['draft', 'scheduled', 'live', 'expired', 'withdrawn'], true) ? $_GET['state'] : '';
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('news')); ?></title>
    <link rel="stylesheet" href="../assets/css/theme.css?v=35">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../assets/css/news.css?v=3">
    <link rel="stylesheet" href="../assets/css/mobile.css?v=222">
    <link rel="stylesheet" href="../assets/css/page-shell.css?v=1">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <script>window.NW_API = '../api/news/stories.php'; window.NW_PAGE = 'list'; window.NW_STATE = <?php echo json_encode($state); ?>;</script>
</head>
<body class="page-shell" data-mobile-module="news">
    <?php include 'includes/header.php'; ?>
    <?php require_once __DIR__ . '/../includes/action_row.php';
          renderActionRow(t('news.nav.list'), $mayWrite ? [['label' => t('news.list.new'), 'title' => t('news.list.new_title'), 'primary' => true, 'id' => 'nwNew']] : [], ['accent' => 'news']); ?>
    <div class="nw-wrap page-shell-main">
<?php if (!$ready): ?>
        <div class="nw-empty"><?php echo $L('not_ready'); ?></div>
<?php else: ?>
        <div class="nw-bar">
            <input type="search" id="nwSearch" placeholder="<?php echo $L('list.search'); ?>" aria-label="<?php echo $L('list.search'); ?>" autocomplete="off">
            <select id="nwState" aria-label="<?php echo $L('list.col_state'); ?>">
                <option value=""><?php echo $L('list.all_states'); ?></option>
                <?php foreach (['live', 'scheduled', 'draft', 'expired', 'withdrawn'] as $s): ?>
                <option value="<?php echo $s; ?>"<?php echo $state === $s ? ' selected' : ''; ?>><?php echo $L('state.' . $s); ?></option>
                <?php endforeach; ?>
            </select>
            <select id="nwTopic" aria-label="<?php echo $L('list.col_topic'); ?>"><option value=""><?php echo $L('list.all_topics'); ?></option></select>
            <span class="nw-dim" id="nwCount"></span>
        </div>
        <div id="nwList"></div>
<?php endif; ?>
    </div>
<?php if ($ready): include __DIR__ . '/includes/new_dialog.php'; ?>
    <script src="../assets/js/news.js?v=2"></script>
<?php endif; ?>
    <script src="../assets/js/mobile.js?v=106"></script>
</body>
</html>
