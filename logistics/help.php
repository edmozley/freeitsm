<?php
/**
 * Logistics - Help (#554). The journey of a shipment, in the order it happens.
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
requireModuleAccess('logistics');
$current_page = 'help';
$path_prefix = '../';
$translationNamespaces = ['common', 'logistics'];
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('logistics', t('logistics.nav.help'))); ?></title>
    <link rel="stylesheet" href="../assets/css/theme.css?v=32">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=98">
    <link rel="stylesheet" href="../assets/css/logistics.css?v=1">
    <link rel="stylesheet" href="../assets/css/mobile.css?v=196">
    <link rel="stylesheet" href="../assets/css/page-shell.css?v=1">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <script src="../assets/js/i18n.js?v=4"></script>
</head>
<body class="page-shell">
    <?php include 'includes/header.php'; ?>
    <div class="lg-wrap page-shell-main lg-help">
        <section class="lg-card">
            <h1><?php echo htmlspecialchars(t('logistics.help.heading')); ?></h1>
            <p><?php echo t('logistics.help.intro'); ?></p>
            <?php foreach ([1, 2, 3, 4, 5] as $n): ?>
            <h2><?php echo htmlspecialchars(t('logistics.help.step' . $n)); ?></h2>
            <p><?php echo t('logistics.help.p' . $n); ?></p>
            <?php endforeach; ?>
        </section>
    </div>
    <script src="../assets/js/mobile.js?v=87"></script>
</body>
</html>
