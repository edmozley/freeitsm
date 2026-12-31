<?php
/**
 * Access -> Leavers (Access-Module-Design, stage 3), for Access managers.
 *
 * Everyone whose account is no longer active but who still has access - the finding
 * auditors raise most - with each service they still hold, and Remove all: every one taken
 * away through its service's normal removal (directory, workflow or a task), recorded on
 * each service's Changes tab. Drawn by assets/js/access-leavers.js from
 * api/forms/access_services.php (action=leavers / remove_all).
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

requireModuleAccess('access');
if (!analystHasCapability(connectToDatabase(), (int)$_SESSION['analyst_id'], Cap::ACCESS_SERVICES)) {
    header('Location: help.php');
    exit;
}

$current_page = 'leavers';
$path_prefix = '../';
$translationNamespaces = ['common', 'access'];
$L = fn(string $k, array $p = []) => htmlspecialchars(t('access.leavers.' . $k, $p));
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('access', t('access.nav.leavers'))); ?></title>
    <link rel="stylesheet" href="../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../assets/css/forms-access-services.css?v=4">
    <link rel="stylesheet" href="../assets/css/access.css?v=18">
    <link rel="stylesheet" href="../assets/css/mobile.css?v=222">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <script>window.ACCESS_ROOT = '../';</script>
    <script src="../assets/js/access-leavers.js?v=1"></script>
</head>
<body class="access-page" data-mobile-module="access">
    <?php include 'includes/header.php'; ?>
    <?php /* The action row carries the title; nothing is created here, so no New (UI-Style-Guide section 2). */
          require_once __DIR__ . '/../includes/action_row.php';
          renderActionRow(t('access.leavers.heading')); ?>

    <div class="container access-container">
        <div class="tab-content active" id="access_leavers-page">
            <p class="asv-intro"><?php echo $L('intro'); ?></p>
            <table class="settings-table" id="alvTable" hidden>
                <thead><tr>
                    <th><?php echo $L('c_person'); ?></th><th><?php echo $L('c_services'); ?></th><th></th>
                </tr></thead>
                <tbody id="alvRows"></tbody>
            </table>
            <div class="asv-empty" id="alvEmpty" hidden><?php echo $L('none'); ?></div>
        </div>
    </div>

    <script src="../assets/js/mobile.js?v=106"></script>
</body>
</html>
