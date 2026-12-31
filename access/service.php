<?php
/**
 * Access - one access service on its own page (Access-Module-Design, stage 1).
 *
 * A service outgrew the members window: a popular one has hundreds of members and a
 * change log that only grows, and access reviews (stage 2) add to the same service. So it
 * has a page with its own address - the bell, Watchtower and bookmarks open it - with the
 * service's facts at the top and tabs for Members (searchable, filterable), Changes and
 * Who had it before. Same endpoint and script as the list (api/forms/access_services.php,
 * assets/js/forms-access-services.js in its SERVICE_PAGE mode); the editor and the remove
 * dialog are shared (includes/service_modals.php).
 *
 * Gates as the list: the Access module, then Cap::ACCESS_SERVICES (otherwise Help).
 */
session_start();
require_once '../config.php';
require_once '../includes/functions.php';
require_once '../includes/i18n.php';
require_once '../includes/timezone.php';
require_once '../includes/theme.php';
require_once '../includes/rbac.php';
require_once '../includes/services/access_services.php';   // AccessServicesService::DEFAULT_DAYS in the editor (stage 4)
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
$serviceId = (int)($_GET['id'] ?? 0);
// ?new=1: a new service - the Details form on its own, landing on the service's page once saved.
$isNew = $serviceId <= 0 && !empty($_GET['new']);
if ($serviceId <= 0 && !$isNew) {
    header('Location: ./');
    exit;
}

$current_page = 'services';
$path_prefix = '../';
$translationNamespaces = ['common', 'access', 'forms'];
$A = fn(string $k) => htmlspecialchars(t('access.service.' . $k));
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('access')); ?></title>
    <link rel="stylesheet" href="../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../assets/css/access.css?v=18">
    <link rel="stylesheet" href="../assets/css/forms-access-services.css?v=4">
    <!-- Mobile layer: linked AFTER this page's own CSS so its @media rules win on ties. -->
    <link rel="stylesheet" href="../assets/css/mobile.css?v=219">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../assets/js/tz.js?v=5"></script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <script>window.ACCESS_SERVICES_API = '../api/forms/access_services.php'; window.ACCESS_ROOT = '../'; window.ACCESS_SERVICE_ID = <?php echo (int)$serviceId; ?>; window.ACCESS_NEW = <?php echo $isNew ? 'true' : 'false'; ?>; window.ACCESS_RIGHTS = <?php echo json_encode($accessPageRights); ?>;</script>
    <script src="../assets/js/forms-access-services.js?v=19"></script>
</head>
<body class="access-page" data-mobile-module="access">
    <?php include 'includes/header.php'; ?>

    <div class="container access-container">
        <div class="tab-content active" id="access_service-page">
            <div class="acc-svc-bar">
                <a class="acc-back" href="./">&larr; <?php echo $A('back'); ?></a>
                <?php if (!$isNew): ?>
                <span class="acc-svc-actions">
                    <button type="button" class="btn btn-secondary" onclick="AccessServices.showTab('details')"><?php echo $A('edit'); ?></button>
                    <button type="button" class="btn btn-danger" onclick="AccessServices.remove(<?php echo (int)$serviceId; ?>)"><?php echo htmlspecialchars(t('forms.svc.delete')); ?></button>
                </span>
                <?php endif; ?>
            </div>
            <div class="asv-unavailable" id="asUnavailable" style="display:none">
                <strong><?php echo htmlspecialchars(t('forms.collections.unavailable')); ?></strong><br>
                <?php echo htmlspecialchars(t('forms.collections.unavailable_hint')); ?>
            </div>
            <div id="asBody" style="display:none">
                <div id="asSvcHead"><p class="asv-small"><?php echo htmlspecialchars(t('forms.svc.loading')); ?></p></div>
                <div id="asSvcBody">
                    <div class="acc-tabs" role="tablist"<?php echo $isNew ? ' hidden' : ''; ?>>
                        <button type="button" class="acc-tab" data-tab="members" role="tab"><?php echo $A('tab_members'); ?> <span class="acc-tab-n" id="asTabMembersN"></span></button>
                        <button type="button" class="acc-tab" data-tab="changes" role="tab"><?php echo $A('tab_changes'); ?> <span class="acc-tab-n" id="asTabChangesN"></span></button>
                        <button type="button" class="acc-tab" data-tab="history" role="tab"><?php echo $A('tab_history'); ?> <span class="acc-tab-n" id="asTabHistoryN"></span></button>
                        <button type="button" class="acc-tab" data-tab="details" role="tab"><?php echo $A('tab_details'); ?></button>
                        <button type="button" class="acc-tab" data-tab="audit" role="tab"><?php echo $A('tab_audit'); ?></button>
                    </div>

                    <div class="acc-pane" data-pane="members">
                        <div class="acc-members-bar">
                            <input type="search" id="asMemberSearch" placeholder="<?php echo $A('search_members'); ?>" aria-label="<?php echo $A('search_members'); ?>">
                            <select id="asMemberState" aria-label="<?php echo $A('filter_state'); ?>">
                                <option value=""><?php echo $A('state_all'); ?></option>
                                <option value="active"><?php echo $A('state_active'); ?></option>
                                <option value="pending"><?php echo $A('state_pending'); ?></option>
                                <option value="failed"><?php echo $A('state_failed'); ?></option>
                            </select>
                            <div class="asv-add">
                                <div class="asv-pick" id="asAddPick"></div>
                                <?php /* Stage 4: an optional end date; empty = the service's "Access lasts". */ ?>
                                <input type="date" id="asAddUntil" class="asv-until" title="<?php echo $A('until_title'); ?>" aria-label="<?php echo $A('until_title'); ?>">
                                <?php /* GH #574: on a service whose adds need an approved request, a full Access
                                         administrator's add is an EMERGENCY add - the reason is required. */ ?>
                                <input type="text" id="asAddReason" class="asv-reason" maxlength="400" hidden placeholder="<?php echo $A('emergency_reason'); ?>" aria-label="<?php echo $A('emergency_reason'); ?>">
                                <button type="button" class="btn btn-primary" id="asAddBtn" onclick="AccessServices.addPerson()"><?php echo htmlspecialchars(t('forms.svc.m_add')); ?></button>
                            </div>
                        </div>
                        <p class="asv-note" id="asNeedsRequestNote" hidden></p>
                        <div id="asMembersPane"><div id="asMembersTable"><p class="asv-small"><?php echo htmlspecialchars(t('forms.svc.loading')); ?></p></div></div>
                    </div>
                    <div class="acc-pane" data-pane="changes" hidden><div id="asChangesPane"></div></div>
                    <div class="acc-pane" data-pane="history" hidden><div id="asHistoryPane"></div></div>
                    <div class="acc-pane" data-pane="audit" hidden><div id="asAuditPane"></div></div>
                    <div class="acc-pane" data-pane="details" hidden><?php include 'includes/service_editor.php'; ?></div>
                </div>
            </div>
        </div>

    <?php include 'includes/service_modals.php'; ?>
    </div>

    <script src="../assets/js/mobile.js?v=103"></script>
</body>
</html>
