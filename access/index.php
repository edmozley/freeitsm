<?php
/**
 * Access - the access services page (Access-Module-Design, stage 1).
 *
 * Access services (GH #505): something people can have access to, its owner and deputy,
 * the directory groups that give it, and who has it. This screen used to be the
 * "Access services" tab on Forms -> Settings; it moved here unchanged, reading the same
 * tables through the same service (includes/services/access_services.php) and endpoint
 * (api/forms/access_services.php). forms/settings/?tab=access_services forwards here.
 *
 * Module access opens the module; managing services needs Cap::ACCESS_SERVICES, which is
 * what the page checks. Someone with the module but not the permission lands on Help.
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

// GH #566: any of the five access grants opens it; what each may change is decided per
// service by api/forms/access_services.php (accessRights()), and the page hides the rest.
require_once __DIR__ . '/../includes/access_module.php';
$accessPageRights = accessRights(connectToDatabase(), (int)$_SESSION['analyst_id']);
if (!$accessPageRights['any']) {
    header('Location: help.php');
    exit;
}

// A link to one service (bell notifications, Watchtower, old bookmarks) opens its page.
if (($svc = (int)($_GET['service'] ?? 0)) > 0) {
    header('Location: service.php?id=' . $svc);
    exit;
}

$current_page = 'services';
$path_prefix = '../';
// The screen's strings stayed in the forms namespace (forms.svc.*) when it moved, so the
// translations that already exist in every language keep working.
$translationNamespaces = ['common', 'access', 'forms'];
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('access')); ?></title>
    <link rel="stylesheet" href="../assets/css/theme.css?v=31">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=98">
    <link rel="stylesheet" href="../assets/css/access.css?v=18">
    <link rel="stylesheet" href="../assets/css/forms-access-services.css?v=3">
    <!-- Mobile layer: linked AFTER this page's own CSS so its @media rules win on ties. -->
    <link rel="stylesheet" href="../assets/css/mobile.css?v=196">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <script>window.ACCESS_SERVICES_API = '../api/forms/access_services.php'; window.ACCESS_ROOT = '../'; window.ACCESS_RIGHTS = <?php echo json_encode($accessPageRights); ?>;</script>
    <script src="../assets/js/forms-access-services.js?v=19"></script>
</head>
<body class="access-page" data-mobile-module="access">
    <?php include 'includes/header.php'; ?>

    <div class="container access-container">
        <!-- Access services (GH #505): something people can have access to, its owner,
             and the group(s) that give it. Approving a request for a catalogue item that
             gives a service adds the requester to its groups. Moved here, unchanged, from
             Forms -> Settings (Access-Module-Design). -->
        <div class="tab-content active" id="access_services-tab">
            <div class="section-header">
                <h2><?php echo htmlspecialchars(t('forms.svc.heading')); ?></h2>
            </div>
            <p class="asv-intro"><?php echo htmlspecialchars(t('forms.svc.intro')); ?></p>
            <div class="asv-unavailable" id="asUnavailable" style="display:none">
                <strong><?php echo htmlspecialchars(t('forms.collections.unavailable')); ?></strong><br>
                <?php echo htmlspecialchars(t('forms.collections.unavailable_hint')); ?>
            </div>
            <div id="asBody" style="display:none">
                <div class="asv-toolbar">
                    <?php if ($accessPageRights['configure']): /* GH #566 */ ?><a class="btn btn-primary" href="service.php?new=1"><?php echo htmlspecialchars(t('forms.svc.new')); ?></a><?php endif; ?>
                    <input type="search" id="asSearch" placeholder="<?php echo htmlspecialchars(t('forms.svc.search')); ?>" aria-label="<?php echo htmlspecialchars(t('forms.svc.search')); ?>">
                </div>
                <table class="settings-table" id="asTable">
                    <thead>
                        <tr>
                            <th><?php echo htmlspecialchars(t('forms.svc.col_name')); ?></th>
                            <th><?php echo htmlspecialchars(t('forms.svc.col_owner')); ?></th>
                            <th><?php echo htmlspecialchars(t('forms.svc.col_groups')); ?></th>
                            <th><?php echo htmlspecialchars(t('forms.svc.col_members')); ?></th>
                            <th><?php echo htmlspecialchars(t('forms.svc.col_items')); ?></th>
                            <th class="coll-actions"></th>
                        </tr>
                    </thead>
                    <tbody id="asRows"></tbody>
                </table>
                <div class="asv-empty" id="asEmpty" style="display:none"><?php echo htmlspecialchars(t('forms.svc.empty')); ?></div>
            </div>
        </div>

    </div>

    <script src="../assets/js/mobile.js?v=87"></script>
</body>
</html>
