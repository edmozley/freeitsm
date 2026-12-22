<?php
/**
 * Logistics -> Settings (#554): Couriers' services, Purposes, States.
 *
 * Built the way every module's settings page is: the tab bar comes from the manifest
 * (renderSettingsTabBar), each tab is emitted only for someone holding its permission
 * (logistics/settings/manifest.php), and api/logistics/settings.php checks it again.
 * Each tab is a table whose rows are edited in place, with an Add row at the foot.
 * Drawn and saved by assets/js/logistics-settings.js.
 */
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/i18n.php';
require_once '../../includes/timezone.php';
require_once '../../includes/theme.php';
require_once '../../includes/rbac.php';
require_once '../../includes/settings_manifest.php';
require_once '../../includes/services/logistics.php';
I18n::initFromSession();
Tz::init();
requireModuleAccess('logistics');
$conn = connectToDatabase();
$settingsManifest = settingsManifestFor('logistics');
$visibleTabs = settingsVisibleTabs($conn, (int)$_SESSION['analyst_id'], $settingsManifest);
if (!$visibleTabs) { header('Location: ../'); exit; }
$activeTabId = settingsFirstTabId($visibleTabs);
if (!empty($_GET['tab']) && settingsTabVisible($visibleTabs, (string)$_GET['tab'])) $activeTabId = (string)$_GET['tab'];
$ready = LogisticsService::ready($conn);
$current_page = 'settings';
$path_prefix = '../../';
$translationNamespaces = ['common', 'logistics'];
$S = function (string $k, array $p = []) { return htmlspecialchars(t('logistics.settings.' . $k, $p)); };
$panel = function (string $id) use ($activeTabId) {
    return 'class="tab-content' . ($activeTabId === $id ? ' active' : '') . '" id="' . $id . '-tab"';
};
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('logistics', t('logistics.nav.settings'))); ?></title>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=32">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=98">
    <link rel="stylesheet" href="../../assets/css/logistics.css?v=1">
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=196">
    <link rel="stylesheet" href="../../assets/css/page-shell.css?v=1">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../../assets/js/tz.js?v=5"></script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <script>window.LG_SETTINGS_API = '../../api/logistics/settings.php';</script>
</head>
<body class="page-shell" data-mobile-page="settings">
    <?php include '../includes/header.php'; ?>
    <div class="page-shell-main container lg-settings">
        <?php renderSettingsTabBar($visibleTabs, $activeTabId); ?>
<?php if (!$ready): ?>
        <div class="lg-empty"><?php echo htmlspecialchars(t('logistics.not_ready')); ?></div>
<?php else: ?>
        <?php if (settingsTabVisible($visibleTabs, 'services')): ?>
        <div <?php echo $panel('services'); ?> data-capability="<?php echo capKey(Cap::LOGISTICS_SERVICES); ?>">
            <div class="section-header"><div><h2><?php echo $S('tab_services'); ?></h2><p class="lg-dim"><?php echo $S('services_intro'); ?></p></div></div>
            <table class="lg-table lg-set-table">
                <thead><tr><th><?php echo $S('col_courier'); ?></th><th><?php echo $S('col_service'); ?></th><th><?php echo $S('col_tracking'); ?></th>
                    <th><?php echo $S('col_default'); ?></th><th><?php echo $S('col_active'); ?></th><th><?php echo $S('col_actions'); ?></th></tr></thead>
                <tbody id="lsServices"></tbody>
            </table>
        </div>
        <?php endif; ?>
        <?php if (settingsTabVisible($visibleTabs, 'purposes')): ?>
        <div <?php echo $panel('purposes'); ?> data-capability="<?php echo capKey(Cap::LOGISTICS_PURPOSES); ?>">
            <div class="section-header"><div><h2><?php echo $S('tab_purposes'); ?></h2><p class="lg-dim"><?php echo $S('purposes_intro'); ?></p></div></div>
            <table class="lg-table lg-set-table">
                <thead><tr><th><?php echo $S('col_name'); ?></th><th><?php echo $S('col_direction'); ?></th><th><?php echo $S('col_ack'); ?></th>
                    <th><?php echo $S('col_active'); ?></th><th><?php echo $S('col_order'); ?></th><th><?php echo $S('col_actions'); ?></th></tr></thead>
                <tbody id="lsPurposes"></tbody>
            </table>
        </div>
        <?php endif; ?>
        <?php if (settingsTabVisible($visibleTabs, 'states')): ?>
        <div <?php echo $panel('states'); ?> data-capability="<?php echo capKey(Cap::LOGISTICS_STATES); ?>">
            <div class="section-header"><div><h2><?php echo $S('tab_states'); ?></h2><p class="lg-dim"><?php echo $S('states_intro'); ?></p></div></div>
            <table class="lg-table lg-set-table">
                <thead><tr><th><?php echo $S('col_name'); ?></th><th><?php echo $S('col_meaning'); ?></th><th><?php echo $S('col_asset_status'); ?></th>
                    <th><?php echo $S('colour'); ?></th><th><?php echo $S('col_active'); ?></th><th><?php echo $S('col_order'); ?></th><th><?php echo $S('col_actions'); ?></th></tr></thead>
                <tbody id="lsStates"></tbody>
            </table>
        </div>
        <?php endif; ?>
<?php endif; ?>
    </div>
<?php if ($ready): ?>
    <script src="../../assets/js/logistics-settings.js?v=1"></script>
<?php endif; ?>
    <script src="../../assets/js/mobile.js?v=87"></script>
</body>
</html>
